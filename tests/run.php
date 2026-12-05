<?php

/*
 * xe-market's tests: php tests/run.php. No network: Http::$transport answers from memory. HOME and XDG_* point at a
 * temporary folder, so installs land there. With phpxe-desktop on PATH (or env PHPXE_DESKTOP) it also builds, signs,
 * installs and uninstalls a real app.
 */

use XeMarket\Apps;
use XeMarket\Http;
use XeMarket\Installed;
use XeMarket\Market;
use XeMarket\Payload;
use XeMarket\Settings;
use XeMarket\Signature;

require __DIR__ . '/../vendor/autoload.php';

$tmp = sys_get_temp_dir() . '/xe-market-tests-' . getmypid();
@mkdir($tmp, 0777, true);
$home = "$tmp/home";
@mkdir($home, 0777, true);
foreach (['HOME' => $home, 'XDG_DATA_HOME' => "$home/.local/share", 'XDG_CONFIG_HOME' => "$home/.config", 'XDG_CACHE_HOME' => "$home/.cache"] as $k => $v)
    putenv("$k=$v");

$passed = 0;
$failed = 0;
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try
    {
        $fn();
        echo "✓ $name\n";
        $passed++;
    }
    catch (\Throwable $e)
    {
        echo "✗ $name\n    {$e->getMessage()} (" . basename($e->getFile()) . ":{$e->getLine()})\n";
        $failed++;
    }
}
function ok(bool $cond, string $what = 'expected true'): void
{
    if (!$cond)
        throw new \RuntimeException($what);
}
function same(mixed $want, mixed $got, string $what = ''): void
{
    if ($want !== $got)
        throw new \RuntimeException(($what ? "$what: " : '') . 'expected ' . var_export($want, true) . ', got ' . var_export($got, true));
}
function throws(callable $fn, string $contains): void
{
    try
    {
        $fn();
    }
    catch (\Throwable $e)
    {
        if (!str_contains($e->getMessage(), $contains))
            throw new \RuntimeException("threw \"{$e->getMessage()}\", expected \"$contains\"");
        return;
    }
    throw new \RuntimeException("didn't throw (expected \"$contains\")");
}

/** A keypair: [secret, public hex]. */
function keypair(): array
{
    $kp = sodium_crypto_sign_keypair();
    return [sodium_crypto_sign_secretkey($kp), bin2hex(sodium_crypto_sign_publickey($kp))];
}

function sign_text(string $file, array $kp): string
{
    $sha = hash_file('sha256', $file);
    $sig = sodium_crypto_sign_detached(Signature::Message($sha), $kp[0]);
    return Signature::HEADER . "\nkey {$kp[1]}\nsha256 $sha\nsig " . bin2hex($sig) . "\n";
}

/**
 * A stand-in app file: a shell script that installs itself the way phpxe-desktop does (installed.json in
 * $XDG_DATA_HOME/phpxe-desktop/apps/<id>/), followed by a zip with app/phpxe-desktop.json and the trailer.
 */
function fake_app(string $file, string $id, string $version, string $name = 'Fake'): void
{
    $script = <<<SH
        #!/bin/sh
        base="\$XDG_DATA_HOME/phpxe-desktop/apps/$id"
        case "\$1" in
          --install) mkdir -p "\$base" "\$XDG_DATA_HOME/applications"; cp "\$0" "\$base/fake"; chmod 755 "\$base/fake"
            printf '[Desktop Entry]\\nName=$name\\nComment=A fake app\\n' > "\$XDG_DATA_HOME/applications/$id.desktop"
            printf '{"id":"$id","version":"$version","file":"%s","system":false,"files":["%s"]}' "\$base/fake" "\$XDG_DATA_HOME/applications/$id.desktop" > "\$base/installed.json"
            echo "$name is installed"; exit 0 ;;
          --uninstall) rm -f "\$XDG_DATA_HOME/applications/$id.desktop"; rm -rf "\$base"; echo "uninstalled \$2"; exit 0 ;;
        esac
        exit 0

        SH;
    $zipFile = $file . '.zip';
    @unlink($zipFile);
    $z = new ZipArchive();
    $z->open($zipFile, ZipArchive::CREATE);
    $z->addFromString('app/index.php', '<?php echo 1;');
    $z->addFromString('app/phpxe-desktop.json', json_encode(['id' => $id, 'name' => $name, 'version' => $version, 'pad' => str_repeat('x', 500)]));
    $z->close();
    $zip = file_get_contents($zipFile);
    unlink($zipFile);
    file_put_contents($file, $script . $zip . pack('P', strlen($zip)) . hash('sha256', $zip, true) . Payload::MAGIC);
    chmod($file, 0755);
}

// ---------------------------------------------------------------------------------------------------------------

test('Signature: a good signature passes; another key, a changed file and junk fail', function () use ($tmp) {
    $kp = keypair();
    $f = "$tmp/s.bin";
    file_put_contents($f, 'an app');
    $text = sign_text($f, $kp);
    $s = Signature::Check($text, $kp[1], hash_file('sha256', $f));
    same($kp[1], $s['key']);
    throws(fn() => Signature::Check($text, keypair()[1], hash_file('sha256', $f)), 'different key');
    throws(fn() => Signature::Check($text, $kp[1], hash('sha256', 'changed')), 'doesn\'t match');
    $forged = preg_replace('~^sig ([0-9a-f])~m', 'sig ' . ($text[strpos($text, "\nsig ") + 5] === '0' ? '1' : '0'), $text);
    throws(fn() => Signature::Check($forged, $kp[1], hash_file('sha256', $f)), 'isn\'t valid');
    throws(fn() => Signature::Parse("hello\n"), 'isn\'t a phpxe-desktop signature');
});

test('Payload: reads the manifest of an app file, refuses anything else', function () use ($tmp) {
    fake_app("$tmp/p.app", 'com.example.fake', '1.2.3');
    $m = Payload::Manifest("$tmp/p.app");
    same('com.example.fake', $m['id']);
    same('1.2.3', $m['version']);
    file_put_contents("$tmp/plain", str_repeat('x', 100));
    same(null, Payload::Find("$tmp/plain"));
    throws(fn() => Payload::Manifest("$tmp/plain"), 'isn\'t a phpxe-desktop app');
    // A trailer that claims more than the file has.
    file_put_contents("$tmp/bad", 'abc' . pack('P', 1000) . str_repeat("\0", 32) . Payload::MAGIC);
    same(null, Payload::Find("$tmp/bad"));
});

test('Market: lists are cleaned (ids, https only, arches, keys); the first source wins', function () {
    $list = json_encode(['format' => 'xe-market', 'name' => 'Test', 'apps' => [
        ['id' => 'com.example.a', 'name' => 'A', 'key' => str_repeat('ab', 32), 'downloads' => ['x86_64' => ['url' => 'https://e.com/a'], 'mips' => ['url' => 'https://e.com/m']]],
        ['id' => 'bad id', 'name' => 'B', 'downloads' => ['x86_64' => ['url' => 'https://e.com/b']]],
        ['id' => 'com.example.c', 'name' => 'C', 'downloads' => ['x86_64' => ['url' => 'http://e.com/c']]],
        ['id' => 'com.example.a', 'name' => 'A again', 'downloads' => ['x86_64' => ['url' => 'https://e.com/a2']]],
        ['id' => 'com.example.d', 'name' => 'D', 'key' => 'nothex', 'icon' => 'javascript:alert(1)', 'downloads' => ['aarch64' => ['url' => 'https://e.com/d', 'sha256' => 'zz']]],
    ]]);
    $s = Market::Parse($list, 'https://e.com/list.json');
    same('', $s['error']);
    same(['com.example.a', 'com.example.d'], array_column($s['apps'], 'id'));
    same(['x86_64'], array_keys($s['apps'][0]['downloads']));
    same('https://e.com/a.sig', $s['apps'][0]['downloads']['x86_64']['sig']);
    same('', $s['apps'][1]['key']);
    same('', $s['apps'][1]['icon']);
    same('', $s['apps'][1]['downloads']['aarch64']['sha256']);
    ok(Market::Parse('{"apps": []}', 'https://e.com/x')['error'] !== '', 'needs the format');
    $apps = (new Market(new Settings('/dev/null/none'), '/tmp'))->Apps(false, [$s, ['name' => 'Other', 'url' => 'u', 'apps' => [['id' => 'com.example.a', 'name' => 'Other A'] + $s['apps'][0]]]]);
    same('A', $apps['com.example.a']['name']);
    same('Test', $apps['com.example.a']['source']);
});

test('Settings and sources: add (read first), move, remove, reset', function () use ($tmp) {
    $settings = new Settings("$tmp/sources/settings.json");
    $market = new Market($settings, "$tmp/sources/cache");
    same(Market::DEFAULT_SOURCES, $market->Sources());
    Http::$transport = fn($url) => match ($url) {
        'https://one.example/apps.json' => json_encode(['format' => 'xe-market', 'name' => 'One', 'apps' => []]),
        default => null,
    };
    $market->AddSource('https://one.example/apps.json');
    same([...Market::DEFAULT_SOURCES, 'https://one.example/apps.json'], $market->Sources());
    throws(fn() => $market->AddSource('https://one.example/apps.json'), 'already');
    throws(fn() => $market->AddSource('http://one.example/apps.json'), 'https://');
    throws(fn() => $market->AddSource('https://two.example/apps.json'), 'couldn\'t be reached');
    $market->MoveSource('https://one.example/apps.json', -1);
    same('https://one.example/apps.json', $market->Sources()[0]);
    $market->RemoveSource('https://one.example/apps.json');
    same(Market::DEFAULT_SOURCES, $market->Sources());
    $market->ResetSources();
    same(null, $settings->Get('sources'));
    // The default list, unreachable, falls back to the copy that comes with xe-market.
    $read = $market->Read(Market::DEFAULT_SOURCES[0], true);
    ok($read['copy'], 'the bundled copy');
    ok(count($read['apps']) >= 3, 'lists the apps');
    Http::$transport = null;
});

/** A market of one app at https://m.example/apps.json, files served from $files (url => path or text). */
function market_with(array $app, array &$files): void
{
    $files['https://m.example/apps.json'] = json_encode(['format' => 'xe-market', 'name' => 'M', 'apps' => [$app]]);
    Http::$transport = function ($url) use (&$files) {
        $v = $files[$url] ?? null;
        return $v === null ? null : (is_file($v) ? file_get_contents($v) : $v);
    };
}

function apps_for(string $dir): array
{
    $settings = new Settings("$dir/settings.json");
    $settings->Set('sources', ['https://m.example/apps.json']);
    $market = new Market($settings, "$dir/cache");
    return [new Apps($market, new Installed(null, "$dir/none"), $settings, "$dir/cache"), $settings];
}

test('Install: checks the signature and the app, installs, pins the key; uninstall removes it', function () use ($tmp) {
    $kp = keypair();
    $arch = Market::Arch();
    fake_app("$tmp/f1", 'com.example.fake', '1.0.0', 'Fake App');
    $files = ['https://m.example/fake' => "$tmp/f1", 'https://m.example/fake.sig' => sign_text("$tmp/f1", $kp)];
    $app = ['id' => 'com.example.fake', 'name' => 'Fake App', 'key' => $kp[1], 'downloads' => [$arch => ['url' => 'https://m.example/fake']]];
    market_with($app, $files);
    [$apps, $settings] = apps_for("$tmp/i1");

    $view = $apps->View(true);
    same('available', $view['apps'][0]['state']);
    same(null, $view['apps'][0]['installed']);

    $r = $apps->Install('com.example.fake');
    same('1.0.0', $r['version']);
    ok(str_contains($r['out'], 'is installed'), 'it ran --install');
    same($kp[1], $settings->GetIn('keys', 'com.example.fake'));
    $v = $apps->View()['apps'][0];
    same('1.0.0', $v['installed']['version']);
    same('Fake App', $v['name']);
    same('done', $apps->ReadProgress('com.example.fake')['stage']);
    same([], glob("$tmp/i1/cache/downloads/*"), 'the download is removed');

    // Same file = no update; a new signed file = an update (no version in the listing: the signature tells).
    same(['com.example.fake' => false], $apps->CheckUpdates());
    fake_app("$tmp/f2", 'com.example.fake', '1.1.0', 'Fake App');
    $files['https://m.example/fake'] = "$tmp/f2";
    $files['https://m.example/fake.sig'] = sign_text("$tmp/f2", $kp);
    same(['com.example.fake' => true], $apps->CheckUpdates());
    same('1.1.0', $apps->Install('com.example.fake')['version']);

    // Older isn't installed over newer.
    $files['https://m.example/fake'] = "$tmp/f1";
    $files['https://m.example/fake.sig'] = sign_text("$tmp/f1", $kp);
    throws(fn() => $apps->Install('com.example.fake'), 'older');
    same('failed', $apps->ReadProgress('com.example.fake')['stage']);

    ok(str_contains($apps->Uninstall('com.example.fake', true), 'uninstalled --purge'), 'ran --uninstall --purge');
    same(null, (new Installed())->Find('com.example.fake'));
    Http::$transport = null;
});

test('Install refuses: unsigned, another key, a changed file, a different app, a changed publisher key', function () use ($tmp) {
    $kp = keypair();
    $other = keypair();
    $arch = Market::Arch();
    fake_app("$tmp/g1", 'com.example.good', '1.0.0');
    $files = ['https://m.example/g' => "$tmp/g1", 'https://m.example/g.sig' => sign_text("$tmp/g1", $kp)];
    $app = ['id' => 'com.example.good', 'name' => 'Good', 'key' => $kp[1], 'downloads' => [$arch => ['url' => 'https://m.example/g']]];
    $check = function (array $app, string $error) use (&$files, $tmp) {
        market_with($app, $files);
        [$apps] = apps_for("$tmp/r-" . md5($error));
        throws(fn() => $apps->Install('com.example.good'), $error);
        same(null, (new Installed())->Find('com.example.good'), 'nothing installed');
    };
    $check(['key' => ''] + $app, 'isn\'t signed');
    $check(['key' => $other[1]] + $app, 'different key');
    $files['https://m.example/g.sig'] = sign_text("$tmp/g1", $kp);
    $check(['downloads' => [$arch => ['url' => 'https://m.example/g', 'sha256' => str_repeat('0', 64)]]] + $app, 'disagree');
    fake_app("$tmp/g2", 'com.example.good', '1.0.1');
    $files['https://m.example/g'] = "$tmp/g2"; // swapped after signing
    $check($app, 'doesn\'t match');
    fake_app("$tmp/g3", 'com.example.evil', '1.0.0');
    $files['https://m.example/g'] = "$tmp/g3";
    $files['https://m.example/g.sig'] = sign_text("$tmp/g3", $kp);
    $check($app, 'different app');

    // A pinned key: the listing changing it is refused until trusted.
    $files['https://m.example/g'] = "$tmp/g1";
    $files['https://m.example/g.sig'] = sign_text("$tmp/g1", $other);
    market_with(['key' => $other[1]] + $app, $files);
    [$apps, $settings] = apps_for("$tmp/pin");
    $settings->SetIn('keys', 'com.example.good', $kp[1]);
    same('key_changed', $apps->View(true)['apps'][0]['state']);
    throws(fn() => $apps->Install('com.example.good'), 'key has changed');
    $apps->Trust('com.example.good');
    same('1.0.0', $apps->Install('com.example.good')['version']);
    $apps->Uninstall('com.example.good');
    Http::$transport = null;
});

test('Installed: lists apps installed by hand too; one whose file is gone is still removable', function () use ($tmp) {
    $dir = getenv('XDG_DATA_HOME') . '/phpxe-desktop/apps/com.example.hand';
    @mkdir($dir, 0777, true);
    $desktop = getenv('XDG_DATA_HOME') . '/applications/com.example.hand.desktop';
    @mkdir(dirname($desktop), 0777, true);
    file_put_contents($desktop, "[Desktop Entry]\nName=By Hand\n");
    file_put_contents("$dir/installed.json", json_encode(['id' => 'com.example.hand', 'version' => '2.0', 'file' => "$dir/gone", 'system' => false, 'files' => [$desktop]]));
    $i = (new Installed())->Find('com.example.hand');
    same('By Hand', $i['name']);
    same(false, $i['present']);
    Http::$transport = fn() => null;
    [$apps] = apps_for("$tmp/hand");
    $v = array_values(array_filter($apps->View()['apps'], fn($a) => $a['id'] === 'com.example.hand'))[0];
    same(false, $v['listed']);
    ok(str_contains($apps->Uninstall('com.example.hand'), 'missing'), 'removed by its record');
    ok(!is_file($desktop) && !is_dir($dir), 'its files are gone');
    Http::$transport = null;
});

test('Icons: only real images are kept', function () {
    same('image/png', Apps::ImageType("\x89PNG\r\n\x1a\nrest"));
    same(null, Apps::ImageType('<svg onload="x">'));
});

// A real app, built and signed by phpxe-desktop, installed and uninstalled.
$tool = getenv('PHPXE_DESKTOP') ?: trim((string)shell_exec('command -v phpxe-desktop 2>/dev/null'));
if ($tool !== '' && is_executable($tool) && str_contains((string)shell_exec(escapeshellarg($tool) . ' --help 2>&1'), 'sign'))
    test('A real phpxe-desktop app: build --protect pack --sign, install, uninstall', function () use ($tool, $tmp) {
        $src = "$tmp/real";
        @mkdir("$src/public", 0777, true);
        file_put_contents("$src/public/index.php", "<?php echo 'hi';");
        file_put_contents("$src/phpxe-desktop.json", json_encode(['id' => 'com.example.realtest', 'name' => 'Real Test', 'version' => '0.1.0', 'docroot' => 'public', 'entry' => 'public/index.php']));
        $m = json_decode(file_get_contents("$src/phpxe-desktop.json"), true);
        $id = $m['id'];
        exec(escapeshellarg($tool) . ' key new 2>&1', $o2, $c2);
        same(0, $c2, 'key new: ' . implode("\n", $o2));
        $built = "$tmp/real-built";
        exec(escapeshellarg($tool) . ' build ' . escapeshellarg($src) . ' --mode system --protect pack --sign -o ' . escapeshellarg($built) . ' 2>&1', $o3, $c3);
        same(0, $c3, 'build: ' . implode("\n", $o3));
        $sig = file_get_contents("$built.sig");
        $key = Signature::Parse($sig)['key'];
        same($id, Payload::Manifest($built)['id']);

        $files = ['https://m.example/real' => $built, 'https://m.example/real.sig' => $sig];
        market_with(['id' => $id, 'name' => 'Real Test', 'key' => $key, 'downloads' => [Market::Arch() => ['url' => 'https://m.example/real']]], $files);
        [$apps] = apps_for("$tmp/realm");
        $r = $apps->Install($id);
        ok(is_file($r['file']), 'the installed file');
        same($m['version'], (new Installed())->Find($id)['version']);
        $apps->Uninstall($id, true);
        same(null, (new Installed())->Find($id));
        Http::$transport = null;
    });
else
    echo "- (no phpxe-desktop with signing on PATH: the real-app test is skipped)\n";

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n$passed passed" . ($failed ? ", $failed failed" : '') . "\n";
exit($failed ? 1 : 0);
