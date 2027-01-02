<?php

/*
 * xe-market's tests: php tests/run.php. No network: Http::$transport answers from memory. HOME and XDG_* point at a
 * temporary folder, so installs land there. With phpxe-desktop on PATH (or env PHPXE_DESKTOP) it also builds, signs,
 * installs and uninstalls a real app.
 */

use XeMarket\Apps;
use XeMarket\Command;
use XeMarket\Http;
use XeMarket\Storage;
use XeMarket\Installed;
use XeMarket\Market;
use XeMarket\NeedsException;
use XeMarket\Range;
use XeMarket\Payload;
use XeMarket\Proc;
use XeMarket\Settings;
use XeMarket\Signature;
use XeMarket\Updates;
use Phpxe\Desktop\Places;

require __DIR__ . '/../vendor/autoload.php';

$tmp = sys_get_temp_dir() . '/xe-market-tests-' . getmypid();
@mkdir($tmp, 0777, true);
$home = "$tmp/home";
@mkdir($home, 0777, true);
// Every folder the library reads is under $tmp: HOME and XDG_* (Linux), and on Windows the profile folders too.
$env = ['HOME' => $home, 'XDG_DATA_HOME' => "$home/.local/share", 'XDG_CONFIG_HOME' => "$home/.config", 'XDG_CACHE_HOME' => "$home/.cache"];
if (Places::IsWindows())
    $env += ['USERPROFILE' => $home, 'APPDATA' => "$home/AppData/Roaming", 'LOCALAPPDATA' => "$home/AppData/Local", 'ProgramData' => "$tmp/ProgramData", 'ProgramFiles' => "$tmp/Program Files"];
foreach ($env as $k => $v)
    putenv("$k=$v");
if (!str_starts_with(Places::AppsDir(), $tmp) || !str_starts_with(Places::ToolConfig(), $tmp))
{
    fwrite(STDERR, 'The tests would touch this computer\'s own phpxe-desktop folders (' . Places::AppsDir() . "): stopping.\n");
    exit(2);
}
// Windows can't start a shell script as a program: the fake apps' work is done in PHP there (run_app).
if (Places::IsWindows())
    Proc::$runner = run_app(...);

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

/** A .sig for $file by $kp, endorsed by each of $by (what `phpxe-desktop key endorse` makes). */
function sign_text(string $file, array $kp, array $by = []): string
{
    $sha = hash_file('sha256', $file);
    $sig = sodium_crypto_sign_detached(Signature::Message($sha), $kp[0]);
    $out = Signature::HEADER . "\nkey {$kp[1]}\nsha256 $sha\nsig " . bin2hex($sig) . "\n";
    foreach ($by as $e)
        $out .= "endorsed-by {$e[1]} " . bin2hex(sodium_crypto_sign_detached(Signature::EndorseMessage($kp[1]), $e[0])) . "\n";
    return $out;
}

/**
 * A stand-in app file: a shell script that installs itself the way phpxe-desktop does (installed.json in
 * $XDG_DATA_HOME/phpxe-desktop/apps/<id>/), followed by a zip with app/phpxe-desktop.json and the trailer.
 */
function fake_app(string $file, string $id, string $version, string $name = 'Fake', bool $packed = false, string $kind = 'window', array $requires = [], array $extra = []): void
{
    // A console app's own options are --phpxe-*, it has no .desktop entry and its record says kind/command.
    $p = $kind === 'console' ? '--phpxe-' : '--';
    $record = ($kind === 'console' ? ',"kind":"console","command":"fakecmd"' : '') . ($requires ? ',"requires":' . json_encode($requires) : '');
    $listed = $kind === 'console' ? '' : '"%s"';
    $entry = $kind === 'console' ? '/dev/null' : "\$XDG_DATA_HOME/applications/$id.desktop";
    $listedArg = $kind === 'console' ? '' : "\"$entry\"";
    $script = <<<SH
        #!/bin/sh
        base="\$XDG_DATA_HOME/phpxe-desktop/apps/$id"
        case "\$1" in
          {$p}install) mkdir -p "\$base" "\$XDG_DATA_HOME/applications"; cp "\$0" "\$base/fake"; chmod 755 "\$base/fake"
            printf '[Desktop Entry]\\nName=$name\\nComment=A fake app\\n' > "$entry"
            printf '{"id":"$id","version":"$version","file":"%s","system":false,"files":[$listed]$record}' "\$base/fake" $listedArg > "\$base/installed.json"
            echo "$name is installed"; exit 0 ;;
          {$p}uninstall) rm -f "\$XDG_DATA_HOME/applications/$id.desktop"; rm -rf "\$base"; echo "uninstalled \$2"; exit 0 ;;
        esac
        exit 0

        SH;
    $zipFile = $file . '.zip';
    @unlink($zipFile);
    $z = new ZipArchive();
    $z->open($zipFile, ZipArchive::CREATE);
    if ($packed)
    {
        $z->addFromString('app/app.phar', 'phar bytes');
        $z->addFromString('app/icon.png', 'png');
    }
    else
        $z->addFromString('app/index.php', '<?php echo 1;');
    foreach ($extra as $n => $body)
        $z->addFromString($n, $body);
    $z->addFromString('app/phpxe-desktop.json', json_encode(['id' => $id, 'name' => $name, 'version' => $version, 'kind' => $kind, 'description' => "$name does things", 'pad' => str_repeat('x', 500)] + ($requires ? ['requires' => $requires] : [])));
    $z->close();
    $zip = file_get_contents($zipFile);
    unlink($zipFile);
    file_put_contents($file, $script . $zip . pack('P', strlen($zip)) . hash('sha256', $zip, true) . Payload::MAGIC);
    chmod($file, 0755);
}

/** Removes a folder and everything in it (the tests' own temp folders; there's no rm -rf on Windows). */
function rm_rf(string $path): void
{
    if (is_link($path) || is_file($path))
    {
        @unlink($path);
        return;
    }
    if (!is_dir($path))
        return;
    foreach (scandir($path) ?: [] as $n)
        if ($n !== '.' && $n !== '..')
            rm_rf("$path/$n");
    @rmdir($path);
}

/**
 * Runs an app file the way Proc::Run does, except a fake app (fake_app) on Windows, where a shell script can't be
 * started as a program: what its script would do is done here instead (the same record in the same places).
 */
function run_app(array $argv): array
{
    $file = $argv[0];
    if (Places::IsWindows() && is_file($file) && str_starts_with((string)file_get_contents($file, false, null, 0, 9), '#!/bin/sh'))
    {
        $m = Payload::Manifest($file);
        $console = ($m['kind'] ?? 'window') === 'console';
        $base = Places::AppsDir() . '/' . $m['id'];
        $entry = Places::DataRoot() . "/applications/{$m['id']}.desktop";
        if (($argv[1] ?? '') === ($console ? '--phpxe-install' : '--install'))
        {
            @mkdir($base, 0777, true);
            @mkdir(dirname($entry), 0777, true);
            copy($file, "$base/fake");
            $record = ['id' => $m['id'], 'version' => $m['version'], 'file' => "$base/fake", 'system' => false, 'files' => []];
            if ($console)
                $record += ['kind' => 'console', 'command' => 'fakecmd'];
            else
            {
                file_put_contents($entry, "[Desktop Entry]\nName={$m['name']}\nComment=A fake app\n");
                $record['files'] = [$entry];
            }
            if (!empty($m['requires']))
                $record['requires'] = $m['requires'];
            file_put_contents("$base/installed.json", json_encode($record));
            return ['code' => 0, 'out' => "{$m['name']} is installed"];
        }
        if (($argv[1] ?? '') === ($console ? '--phpxe-uninstall' : '--uninstall'))
        {
            @unlink($entry);
            rm_rf($base);
            return ['code' => 0, 'out' => 'uninstalled ' . ($argv[2] ?? '')];
        }
        return ['code' => 0, 'out' => ''];
    }
    $runner = Proc::$runner;
    Proc::$runner = null;
    try
    {
        return Proc::Run($argv);
    }
    finally
    {
        Proc::$runner = $runner;
    }
}

// ---------------------------------------------------------------------------------------------------------------

test('Signature: a good signature passes; a changed file, a forged one and junk fail; endorsements', function () use ($tmp) {
    $kp = keypair();
    $f = "$tmp/s.bin";
    file_put_contents($f, 'an app');
    $text = sign_text($f, $kp);
    $s = Signature::Check($text, hash_file('sha256', $f));
    same([$kp[1]], $s['vouched']);
    throws(fn() => Signature::Check($text, hash('sha256', 'changed')), 'doesn\'t match');
    $forged = preg_replace('~^sig ([0-9a-f])~m', 'sig ' . ($text[strpos($text, "\nsig ") + 5] === '0' ? '1' : '0'), $text);
    throws(fn() => Signature::Check($forged, hash_file('sha256', $f)), 'isn\'t valid');
    throws(fn() => Signature::Parse("hello\n"), 'isn\'t a phpxe-desktop signature');
    // A backup key vouches for the signing key; an endorsement of another key, or a made-up one, counts for nothing.
    $backup = keypair();
    $stranger = keypair();
    $good = sign_text($f, $kp, [$backup]);
    same([$kp[1], $backup[1]], Signature::Check($good, hash_file('sha256', $f))['vouched']);
    $wrong = sign_text($f, $kp) . 'endorsed-by ' . $stranger[1] . ' ' . bin2hex(sodium_crypto_sign_detached(Signature::EndorseMessage($backup[1]), $stranger[0])) . "\n";
    same([$kp[1]], Signature::Check($wrong, hash_file('sha256', $f))['vouched']);
    $fake = sign_text($f, $kp) . 'endorsed-by ' . $stranger[1] . ' ' . str_repeat('ab', 64) . "\n";
    same([$kp[1]], Signature::Check($fake, hash_file('sha256', $f))['vouched']);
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
        ['id' => 'com.example.a', 'name' => 'A', 'keys' => [str_repeat('ab', 32), 'nothex', strtoupper(str_repeat('cd', 32)), str_repeat('ab', 32)], 'downloads' => ['x86_64' => ['url' => 'https://e.com/a'], 'mips' => ['url' => 'https://e.com/m']]],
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
    same([str_repeat('ab', 32), str_repeat('cd', 32)], $s['apps'][0]['keys']);
    same([], $s['apps'][1]['keys']);
    same([str_repeat('ef', 32)], Market::Clean(['id' => 'x.y', 'name' => 'Old', 'key' => str_repeat('ef', 32), 'downloads' => ['x86_64' => ['url' => 'https://e.com/o']]])['keys'], 'a single "key"');
    same('', $s['apps'][1]['icon']);
    same('', $s['apps'][1]['downloads']['aarch64']['sha256']);
    ok(Market::Parse('{"apps": []}', 'https://e.com/x')['error'] !== '', 'needs the format');
    $apps = (new Market(new Settings($GLOBALS['tmp'] . '/none/settings.json'), $GLOBALS['tmp'] . '/none/cache'))->Apps(false, [$s, ['name' => 'Other', 'url' => 'u', 'apps' => [['id' => 'com.example.a', 'name' => 'Other A'] + $s['apps'][0]]]]);
    same('A', $apps['com.example.a']['name']);
    same('Test', $apps['com.example.a']['source']);
});

test('Market: the systems a listing covers, for the Works on filter', function () {
    same(['linux'], Market::Systems(['x86_64' => [], 'aarch64' => []]));
    same(['linux', 'windows'], Market::Systems(['x86_64-windows' => [], 'x86_64' => []]));
    same(['windows'], Market::Systems(['aarch64-windows' => []]));
    same([], Market::Systems(['riscv' => []]));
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
function market_with(array $app, array &$files, array $list = []): void
{
    $files['https://m.example/apps.json'] = json_encode($list + ['format' => 'xe-market', 'name' => 'M', 'apps' => [$app]]);
    foreach (glob($GLOBALS['tmp'] . '/*/cache/releases-*.json') ?: [] as $cached)
        unlink($cached);
    foreach (glob($GLOBALS['tmp'] . '/*/cache/source-*.json') ?: [] as $cached)
        unlink($cached); // read the new listing, as a Refresh would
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
    $app = ['id' => 'com.example.fake', 'name' => 'Fake App', 'keys' => [$kp[1]], 'downloads' => [$arch => ['url' => 'https://m.example/fake']]];
    market_with($app, $files);
    [$apps, $settings] = apps_for("$tmp/i1");

    $view = $apps->View(true);
    same('available', $view['apps'][0]['state']);
    same(null, $view['apps'][0]['installed']);

    $r = $apps->Install('com.example.fake');
    same('1.0.0', $r['version']);
    ok(str_contains($r['out'], 'is installed'), 'it ran --install');
    same([$kp[1]], $settings->GetIn('keys', 'com.example.fake'));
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

test('Updates: looks by itself (off/open/always), says so once per version, forgets what was installed', function () use ($tmp) {
    $kp = keypair();
    $arch = Market::Arch();
    fake_app("$tmp/u1", 'com.example.upd', '1.0.0', 'Upd');
    $files = ['https://m.example/upd' => "$tmp/u1", 'https://m.example/upd.sig' => sign_text("$tmp/u1", $kp)];
    $app = ['id' => 'com.example.upd', 'name' => 'Upd', 'version' => '1.0.0', 'keys' => [$kp[1]], 'downloads' => [$arch => ['url' => 'https://m.example/upd']]];
    market_with($app, $files);
    [$apps, $settings] = apps_for("$tmp/u");
    $market = new Market($settings, "$tmp/u/cache");
    $apps->Install('com.example.upd');
    $calls = [];
    Updates::$desktop = function ($what, $args) use (&$calls) { $calls[] = [$what, $args]; return true; };
    $u = new Updates($apps, $market, new Installed(), $settings, "$tmp/u/cache");

    same('open', $u->Mode());
    same(['mode' => 'always', 'note' => ''], $u->SetMode('always'));
    same([['keepRunning', ['on' => true]], ['autostart', ['on' => true]]], $calls);
    same('always', $settings->Get('updates'));
    throws(fn() => $u->SetMode('sometimes'), 'off, open or always');

    // At start nothing was looked at yet: it looks; nothing out = no notification, the tray calm.
    $calls = [];
    $u->Tick(true);
    ok($u->Status()['at'] > 0, 'it looked');
    same([], $u->Status()['updates']);
    same([], array_filter($calls, fn($c) => $c[0] === 'notify'));

    // A new version in the listing: a timer tick isn't due yet (looked just now); a check finds it without a Refresh.
    fake_app("$tmp/u2", 'com.example.upd', '1.1.0', 'Upd');
    $files['https://m.example/upd'] = "$tmp/u2";
    $files['https://m.example/upd.sig'] = sign_text("$tmp/u2", $kp);
    $files['https://m.example/apps.json'] = json_encode(['format' => 'xe-market', 'name' => 'M', 'apps' => [['version' => '1.1.0'] + $app]]);
    $u->Tick(false);
    same([], $u->Status()['updates'], 'not due');
    $st = $u->Check();
    same(['com.example.upd' => ['name' => 'Upd', 'version' => '1.1.0', 'from' => '1.0.0']], $st['updates']);

    // Told once: a notification and the tray asking; the next tick says nothing new.
    $calls = [];
    $u->Tell();
    $notes = array_values(array_filter($calls, fn($c) => $c[0] === 'notify'));
    same(1, count($notes));
    ok(str_contains($notes[0][1]['body'], 'Upd 1.1.0'), 'names it');
    ok(in_array(['tray', ['tooltip' => 'xe-market: 1 update out', 'attention' => true]], $calls, true), 'the tray asks');
    $calls = [];
    $u->Tick(false);
    same([], array_filter($calls, fn($c) => $c[0] === 'notify'), 'told once');

    // Installing it forgets it (no network) and calms the tray.
    $calls = [];
    $apps->Install('com.example.upd');
    $u->Forget('com.example.upd');
    same([], $u->Status()['updates']);
    ok(in_array(['tray', ['tooltip' => 'xe-market', 'attention' => false]], $calls, true), 'the tray is calm');

    // A listing that names no version: the latest file's signature decides. One that can't be read isn't "up to date":
    // the check says which app it couldn't judge, and why.
    $files['https://m.example/apps.json'] = json_encode(['format' => 'xe-market', 'name' => 'M', 'apps' => [array_diff_key($app, ['version' => 1])]]);
    unset($files['https://m.example/upd.sig']);
    $st = $u->Check();
    same([], $st['updates']);
    same(['com.example.upd'], array_keys($st['unchecked']));
    same('Upd', $st['unchecked']['com.example.upd']['name']);
    ok(str_contains($st['unchecked']['com.example.upd']['why'], 'couldn\'t be read'), 'says why: ' . $st['unchecked']['com.example.upd']['why']);
    same(['com.example.upd'], array_keys($u->Status()['unchecked']), 'kept for the page');
    $files['https://m.example/upd.sig'] = sign_text("$tmp/u2", $kp);
    $st = $u->Check();
    same([], $st['unchecked'], 'readable again');
    same([], $st['updates'], 'the installed file is the latest');

    // Off: ticks never look.
    $u->SetMode('off');
    same('off', $settings->Get('updates'));
    @unlink("$tmp/u/cache/updates.json");
    $u->Tick(true);
    same(0, $u->Status()['at'], 'off never looks');
    $u->SetMode('open');
    same(null, $settings->Get('updates'), 'the default isn\'t written');
    Updates::$desktop = null;
    Http::$transport = null;
});

test('Apps that come with phpxe-desktop (xe-market, xe-control): updated here, never uninstalled from here', function () use ($tmp) {
    $kp = keypair();
    $arch = Market::Arch();
    $id = 'com.acidtumbleweed.xecontrol';
    fake_app("$tmp/c1", $id, '0.1.0', 'xe-control');
    $files = ['https://m.example/c' => "$tmp/c1", 'https://m.example/c.sig' => sign_text("$tmp/c1", $kp)];
    market_with(['id' => $id, 'name' => 'xe-control', 'keys' => [$kp[1]], 'downloads' => [$arch => ['url' => 'https://m.example/c']]], $files);
    [$apps] = apps_for("$tmp/sys1");
    $apps->Install($id);
    $v = $apps->View()['apps'][0];
    ok($v['builtin'], 'marked as coming with phpxe-desktop');
    fake_app("$tmp/c2", $id, '0.2.0', 'xe-control');
    $files['https://m.example/c'] = "$tmp/c2";
    $files['https://m.example/c.sig'] = sign_text("$tmp/c2", $kp);
    same('0.2.0', $apps->Install($id)['version'], 'updates still go in');
    throws(fn() => $apps->Uninstall($id), 'comes with phpxe-desktop');
    ok((new Installed())->Find($id) !== null, 'still installed');
    ok(in_array('com.acidtumbleweed.xemarket', Apps::SYSTEM, true));
    // Tidy up as phpxe-desktop would (the test's own temp HOME).
    Proc::Run([(new Installed())->Find($id)['file'], '--uninstall']);
    Http::$transport = null;
});

test('A command-line app: installed with --phpxe-install, a command instead of Open, removed with --phpxe-uninstall', function () use ($tmp) {
    $kp = keypair();
    fake_app("$tmp/c1", 'com.example.cli', '1.0.0', 'Cli Tool', false, 'console');
    $files = ['https://m.example/cli' => "$tmp/c1", 'https://m.example/cli.sig' => sign_text("$tmp/c1", $kp)];
    market_with(['id' => 'com.example.cli', 'name' => 'Cli Tool', 'kind' => 'console', 'keys' => [$kp[1]], 'downloads' => [Market::Arch() => ['url' => 'https://m.example/cli']]], $files);
    [$apps] = apps_for("$tmp/c1d");
    same('console', $apps->View(true)['apps'][0]['kind'], 'the listing says so');
    $r = $apps->Install('com.example.cli');
    same(['console', 'fakecmd'], [$r['kind'], $r['command']]);
    $i = (new Installed())->Find('com.example.cli');
    same(['Cli Tool', 'Cli Tool does things'], [$i['name'], $i['description']], 'name and description from its manifest');
    $v = $apps->View()['apps'][0];
    same(['console', 'fakecmd'], [$v['installed']['kind'], $v['installed']['command']]);
    throws(fn() => $apps->Open('com.example.cli'), 'fakecmd');
    ok(str_contains($apps->Uninstall('com.example.cli', true), 'uninstalled --phpxe-purge'), 'ran --phpxe-uninstall --phpxe-purge');
    same(null, (new Installed())->Find('com.example.cli'));
    Http::$transport = null;
});

test('Install refuses: unsigned, another key, a changed file, a different app, a changed publisher key', function () use ($tmp) {
    $kp = keypair();
    $other = keypair();
    $arch = Market::Arch();
    fake_app("$tmp/g1", 'com.example.good', '1.0.0');
    $files = ['https://m.example/g' => "$tmp/g1", 'https://m.example/g.sig' => sign_text("$tmp/g1", $kp)];
    $app = ['id' => 'com.example.good', 'name' => 'Good', 'keys' => [$kp[1]], 'downloads' => [$arch => ['url' => 'https://m.example/g']]];
    $check = function (array $app, string $error) use (&$files, $tmp) {
        market_with($app, $files);
        [$apps] = apps_for("$tmp/r-" . md5($error));
        throws(fn() => $apps->Install('com.example.good'), $error);
        same(null, (new Installed())->Find('com.example.good'), 'nothing installed');
    };
    $check(['keys' => []] + $app, 'isn\'t signed');
    $check(['keys' => [$other[1]]] + $app, 'listing doesn\'t name');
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
    market_with(['keys' => [$other[1]]] + $app, $files);
    [$apps, $settings] = apps_for("$tmp/pin");
    $settings->SetIn('keys', 'com.example.good', $kp[1]); // an older single pinned key reads as a list
    same('key_changed', $apps->View(true)['apps'][0]['state']);
    throws(fn() => $apps->Install('com.example.good'), 'keys have changed');
    $apps->Trust('com.example.good');
    same('1.0.0', $apps->Install('com.example.good')['version']);
    $apps->Uninstall('com.example.good');
    Http::$transport = null;
});

test('Packed: a list that requires packed code refuses an app whose code isn\'t, takes one that is', function () use ($tmp) {
    fake_app("$tmp/pk1", 'com.example.pk', '1.0.0', 'Pk', true);
    ok(Payload::Packed("$tmp/pk1"), 'packed');
    same(['app/app.phar', 'app/icon.png', 'app/phpxe-desktop.json'], Payload::Names("$tmp/pk1"));
    fake_app("$tmp/pk2", 'com.example.pk', '1.0.0', 'Pk');
    ok(!Payload::Packed("$tmp/pk2"), 'loose PHP isn\'t packed');
    file_put_contents("$tmp/plain2", str_repeat('x', 100));
    ok(!Payload::Packed("$tmp/plain2"));

    $kp = keypair();
    $app = ['id' => 'com.example.pk', 'name' => 'Pk', 'keys' => [$kp[1]], 'downloads' => [Market::Arch() => ['url' => 'https://m.example/pk']]];
    $files = ['https://m.example/pk' => "$tmp/pk2", 'https://m.example/pk.sig' => sign_text("$tmp/pk2", $kp)];
    market_with($app, $files, ['requires' => ['packed']]);
    [$apps] = apps_for("$tmp/pkm");
    throws(fn() => $apps->Install('com.example.pk'), 'packed');
    same(null, (new Installed())->Find('com.example.pk'), 'nothing installed');
    $files['https://m.example/pk'] = "$tmp/pk1";
    $files['https://m.example/pk.sig'] = sign_text("$tmp/pk1", $kp);
    market_with($app, $files, ['requires' => ['packed']]);
    same('1.0.0', $apps->Install('com.example.pk')['version']);
    $apps->Uninstall('com.example.pk', true);
    // A list without the rule takes either.
    $files['https://m.example/pk'] = "$tmp/pk2";
    $files['https://m.example/pk.sig'] = sign_text("$tmp/pk2", $kp);
    market_with($app, $files);
    same('1.0.0', $apps->Install('com.example.pk')['version']);
    $apps->Uninstall('com.example.pk', true);
    Http::$transport = null;
});

test('Versions: read from GitHub releases; going back installs a chosen one (checked) and keeps it there', function () use ($tmp) {
    $kp = keypair();
    $arch = Market::Arch();
    $gh = 'https://github.com/example/rb/releases';
    $files = [];
    foreach (['1.0.0', '1.1.0', '1.2.0'] as $v)
    {
        fake_app("$tmp/rb-$v", 'com.example.rb', $v, 'Rb');
        $files["$gh/download/v$v/rb-linux-$arch"] = "$tmp/rb-$v";
        $files["$gh/download/v$v/rb-linux-$arch.sig"] = sign_text("$tmp/rb-$v", $kp);
    }
    $files["$gh/latest/download/rb-linux-$arch"] = "$tmp/rb-1.2.0";
    $files["$gh/latest/download/rb-linux-$arch.sig"] = $files["$gh/download/v1.2.0/rb-linux-$arch.sig"];
    $asset = fn($v, $sig = true) => array_merge([['name' => "rb-linux-$arch", 'size' => 123]], $sig ? [['name' => "rb-linux-$arch.sig", 'size' => 300]] : []);
    $files['https://api.github.com/repos/example/rb/releases?per_page=' . Market::MAX_VERSIONS] = json_encode([
        ['tag_name' => 'v1.2.0', 'published_at' => '2026-12-01T00:00:00Z', 'assets' => $asset('1.2.0')],
        ['tag_name' => 'v1.1.5', 'draft' => true, 'assets' => $asset('1.1.5')],
        ['tag_name' => 'v1.1.0', 'published_at' => '2026-11-01T00:00:00Z', 'assets' => $asset('1.1.0')],
        ['tag_name' => 'v1.0.1', 'assets' => $asset('1.0.1', false)],
        ['tag_name' => 'v1.0.0', 'published_at' => '2026-10-01T00:00:00Z', 'assets' => $asset('1.0.0')],
        ['tag_name' => 'notes', 'assets' => []],
    ]);
    $app = ['id' => 'com.example.rb', 'name' => 'Rb', 'version' => '1.2.0', 'keys' => [$kp[1]], 'downloads' => [$arch => ['url' => "$gh/latest/download/rb-linux-$arch"]]];
    market_with($app, $files);
    [$apps, $settings] = apps_for("$tmp/rbm");
    same('1.2.0', $apps->Install('com.example.rb')['version']);

    same(['com.example.rb' => 123], $apps->Sizes(), 'its download size, from the listed version\'s release');
    $v = $apps->Versions('com.example.rb');
    same(['1.2.0', '1.1.0', '1.0.1', '1.0.0'], array_column($v['versions'], 'version'), 'no drafts, newest first');
    same([true, false, false, false], array_column($v['versions'], 'here'));
    same(false, $v['versions'][2]['signed']);
    same('2026-11-01', $v['versions'][1]['published']);

    throws(fn() => $apps->Install('com.example.rb', false, '1.0.1'), 'wasn\'t signed');
    throws(fn() => $apps->Install('com.example.rb', false, '0.9.0'), 'isn\'t one of its versions');
    // A file that isn't the version it claims to be.
    $files["$gh/download/v1.0.0/rb-linux-$arch"] = "$tmp/rb-1.1.0";
    $files["$gh/download/v1.0.0/rb-linux-$arch.sig"] = sign_text("$tmp/rb-1.1.0", $kp);
    throws(fn() => $apps->Install('com.example.rb', false, '1.0.0'), 'not 1.0.0');
    // Signed by someone else.
    $files["$gh/download/v1.0.0/rb-linux-$arch"] = "$tmp/rb-1.0.0";
    $files["$gh/download/v1.0.0/rb-linux-$arch.sig"] = sign_text("$tmp/rb-1.0.0", keypair());
    throws(fn() => $apps->Install('com.example.rb', false, '1.0.0'), 'key');
    same('1.2.0', (new Installed())->Find('com.example.rb')['version'], 'still the newest');

    $files["$gh/download/v1.0.0/rb-linux-$arch.sig"] = sign_text("$tmp/rb-1.0.0", $kp);
    same('1.1.0', $apps->Install('com.example.rb', false, '1.1.0')['version']);
    same('1.1.0', $apps->Held('com.example.rb'));
    $view = $apps->View()['apps'][0];
    same('1.1.0', $view['held']);
    same(false, $view['update'], 'no update offered while held');
    same([], $apps->CheckUpdates());
    same('1.0.0', $apps->Install('com.example.rb', false, '1.0.0')['version'], 'further back');
    $apps->Release('com.example.rb');
    same(null, $apps->Held('com.example.rb'));
    same(true, $apps->View()['apps'][0]['update']);
    same('1.2.0', $apps->Install('com.example.rb')['version']);
    same(null, $apps->Held('com.example.rb'), 'a normal install isn\'t held');
    $apps->Install('com.example.rb', false, '1.1.0');
    $apps->Uninstall('com.example.rb', true);
    same(null, $apps->Held('com.example.rb'), 'uninstalling forgets it');

    // A listing's own versions win; links that aren't GitHub's latest ones name none.
    $own = $app + ['versions' => [['version' => '1.1.0', 'downloads' => [$arch => ['url' => "$gh/download/v1.1.0/rb-linux-$arch"]]], ['version' => 'bad one', 'downloads' => []]]];
    market_with($own, $files);
    same(['1.2.0', '1.1.0'], array_column($apps->Versions('com.example.rb')['versions'], 'version'), 'the listed version is one of them too');
    market_with(['downloads' => [$arch => ['url' => 'https://m.example/rb']]] + $app, $files);
    ok($apps->Versions('com.example.rb')['error'] !== '', 'no versions without GitHub links');
    Http::$transport = null;
});

test('Builds: a listing offers kinds of file; the chosen one is installed, an installed app switches to it (same version)', function () use ($tmp) {
    $kp = keypair();
    $arch = Market::Arch();
    $gh = 'https://github.com/example/sw/releases';
    fake_app("$tmp/sw-bundled", 'com.example.sw', '1.0.0', 'Sw', false, 'window', [], ['runtime/runtime.json' => '{"version":"8.4.1"}']);
    fake_app("$tmp/sw-fetched", 'com.example.sw', '1.0.0', 'Sw', false, 'window', [], ['fetch.json' => '{"name":"php-8.4.28-b1"}']);
    same('bundled', Payload::Build("$tmp/sw-bundled"));
    same('fetched', Payload::Build("$tmp/sw-fetched"));
    $files = [];
    foreach (['bundled' => "sw-linux-$arch", 'fetched' => "sw-fetched-linux-$arch"] as $kind => $asset)
    {
        $files["$gh/latest/download/$asset"] = $files["$gh/download/v1.0.0/$asset"] = "$tmp/sw-$kind";
        $files["$gh/latest/download/$asset.sig"] = $files["$gh/download/v1.0.0/$asset.sig"] = sign_text("$tmp/sw-$kind", $kp);
    }
    $files['https://api.github.com/repos/example/sw/releases?per_page=' . Market::MAX_VERSIONS] = json_encode([
        ['tag_name' => 'v1.0.0', 'assets' => [['name' => "sw-linux-$arch", 'size' => 222], ['name' => "sw-linux-$arch.sig"],
            ['name' => "sw-fetched-linux-$arch", 'size' => 111], ['name' => "sw-fetched-linux-$arch.sig"]]],
    ]);
    $app = ['id' => 'com.example.sw', 'name' => 'Sw', 'version' => '1.0.0', 'keys' => [$kp[1]],
        'downloads' => [$arch => ['url' => "$gh/latest/download/sw-linux-$arch"]],
        'builds' => ['fetched' => [$arch => ['url' => "$gh/latest/download/sw-fetched-linux-$arch"]], 'weird' => [$arch => ['url' => 'https://x.example/w']],
            'system' => ['nowhere' => ['url' => 'https://x.example/s']]]];
    market_with($app, $files);
    [$apps, $settings] = apps_for("$tmp/swm");
    $market = new Market($settings, "$tmp/swm/cache");
    $view = fn() => $apps->View()['apps'][0];
    same('bundled', $view()['build'], 'the listing\'s default');
    same(['bundled', 'fetched'], array_column($view()['builds'], 'kind'), 'known kinds with a file for this computer');
    same('bundled', $apps->Install('com.example.sw')['version'] === '1.0.0' ? $view()['installed']['build'] : null);

    $market->Choose('com.example.sw', 'fetched');
    same('fetched', $view()['build']);
    same([111], array_map(fn($v) => $v['size'], $apps->Versions('com.example.sw')['versions']), 'its versions are the chosen kind\'s files');
    same(['com.example.sw' => false], $apps->CheckUpdates(), 'a waiting switch isn\'t an update');
    $apps->Install('com.example.sw');
    same('fetched', $view()['installed']['build'], 'switched, the same version');
    same('1.0.0', $view()['installed']['version']);
    same('fetched', $settings->GetIn('from', 'com.example.sw')['build']);

    throws(fn() => $market->Choose('com.example.sw', 'weird'), 'one of');
    throws(fn() => $market->Choose('../x', 'fetched'), 'app id');
    // Nothing chosen but a fetched file installed (by hand, or before kinds could be chosen): that kind is adopted as
    // the choice, so its updates are its own kind's, never a switch to the listing's default nobody asked for.
    $market->Choose('com.example.sw', null);
    market_with(array_diff_key($app, ['version' => 1]), $files); // no version listed: the signatures tell
    same('fetched', $view()['build'], 'the installed file\'s kind stands as the choice');
    same('fetched', $market->Chosen('com.example.sw'), 'recorded, so installs and versions follow it too');
    same(['com.example.sw' => false], $apps->CheckUpdates(), 'the same fetched file: no update');
    fake_app("$tmp/sw-fetched2", 'com.example.sw', '1.0.1', 'Sw', false, 'window', [], ['fetch.json' => '{"name":"php-8.4.28-b1"}']);
    $files["$gh/latest/download/sw-fetched-linux-$arch"] = "$tmp/sw-fetched2";
    $files["$gh/latest/download/sw-fetched-linux-$arch.sig"] = sign_text("$tmp/sw-fetched2", $kp);
    same(['com.example.sw' => true], $apps->CheckUpdates(), 'a newer fetched file is an update');
    same('1.0.1', $apps->Install('com.example.sw')['version']);
    same('fetched', $view()['installed']['build'], 'updated as the kind it was');
    $apps->Uninstall('com.example.sw', true);
    $market->Choose('com.example.sw', null);
    market_with($app, $files);
    same('bundled', $view()['build'], 'nothing installed: back to the listing\'s');
    Http::$transport = null;
});

test('Ranges: the same rules as phpxe-desktop (>=, <, ^, bare, ||, suffixes)', function () {
    ok(Range::Allows('0.5.7', '>=0.5.7'));
    ok(!Range::Allows('0.5.6', '>=0.5.7'));
    ok(Range::Allows('0.2.9', '^0.2') && !Range::Allows('0.3.0', '^0.2'));
    ok(Range::Allows('1.9.0', '^1.2') && !Range::Allows('2.0.0', '^1.2'));
    ok(Range::Allows('0.6.1', '0.6'), 'bare = at least');
    ok(Range::Allows('0.4.0', '^0.4 || >=1.0') && !Range::Allows('0.5.0', '^0.4 || >=1.0'));
    ok(!Range::Allows('1.0.0-beta', '>=1.0'), 'a suffix comes before');
    ok(Range::Allows('1.2', '>= 1.2.0 < 2'), 'spaces after operators');
    ok(!Range::Valid('newest') && !Range::Valid('>=') && !Range::Valid(''));
    same(0, Range::Compare('v1.2', '1.2.0'));
});

test('Listings: requires (the command or app ids, real ranges) and changes (text, lines kept) per version', function () {
    $arch = Market::Arch();
    $a = Market::Clean(['id' => 'com.example.r', 'name' => 'R', 'version' => '2.0.0', 'downloads' => [$arch => ['url' => 'https://e.com/r']],
        'requires' => ['phpxe-desktop' => '>=0.5.7', 'com.example.agent' => '^0.2', 'php' => '>=8.2', 'com.example.r' => '1', 'bad id' => '1', 'com.example.x' => 'newest', 'com.example.y' => ['>=1']],
        'changes' => "Fixed:\r\n- the <b>thing</b>\x07\n\n\n\n- another",
        'versions' => [['version' => '1.0.0', 'downloads' => [$arch => ['url' => 'https://e.com/r1']], 'requires' => ['com.example.agent' => '^0.1'], 'changes' => 'First.']]]);
    same(['phpxe-desktop' => '>=0.5.7', 'com.example.agent' => '^0.2'], $a['requires']);
    same("Fixed:\n- the <b>thing</b> \n\n- another", $a['changes'], 'text as text: the page never treats it as HTML');
    same(['com.example.agent' => '^0.1'], $a['versions'][0]['requires']);
    $v = (new Market(new Settings($GLOBALS['tmp'] . '/none/settings.json'), $GLOBALS['tmp'] . '/none/cache'))->Versions($a + ['source' => 'T', 'sourceUrl' => 'u', 'packed' => false]);
    same(['2.0.0', '1.0.0'], array_column($v['versions'], 'version'), 'the listed version joins its older ones');
    same(['Fixed:', 'First.'], array_map(fn($x) => strtok($x['changes'], "\n"), $v['versions']));
    same(str_repeat('x', Market::MAX_CHANGES - 1) . '…', Market::Changes(str_repeat('x', 9000)));
    $help = "**Download** the file for your computer (`x86_64` for most PCs),\nmake it executable and run it:\n\n```bash\nchmod +x a\n```\n\n"
        . "The first time it offers to add itself. It needs a Linux\ndesktop with WebKitGTK 4.1 (`libwebkit2gtk-4.1-0`).\n\n";
    $generated = "## What's Changed\n* Fix it by @someone\n\n**Full Changelog**: https://github.com/a/b/compare/v1...v2";
    same("- Fixed saving", Market::ReleaseNotes("<!-- changes -->\n- Fixed saving\n<!-- /changes -->\n\n" . $help . $generated), 'xe-deploy\'s marked notes');
    same("## What's Changed\n* Fix it by @someone", Market::ReleaseNotes($help . $generated), 'no marks: the download help and the changelog link go');
});

test('Needs: the command and needed apps come first, at versions every app can use; clashes and removals are refused', function () use ($tmp) {
    $kp = keypair();
    $arch = Market::Arch();
    $files = [];
    $add = function (string $id, string $v, string $name, array $requires = []) use (&$files, $tmp, $kp) {
        fake_app("$tmp/n-$id-$v", $id, $v, $name, false, 'window', $requires);
        $files["https://m.example/$id-$v"] = "$tmp/n-$id-$v";
        $files["https://m.example/$id-$v.sig"] = sign_text("$tmp/n-$id-$v", $kp);
    };
    foreach (['0.1.0', '0.2.0', '0.2.3', '1.0.0'] as $v)
        $add('com.example.agent', $v, 'Agent');
    $add('com.example.main', '1.0.0', 'Main', ['phpxe-desktop' => '>=0.5.7', 'com.example.agent' => '^0.2']);
    $add('com.example.late', '1.0.0', 'Late', ['phpxe-desktop' => '>=0.7']);          // its listing doesn't say
    $add('com.example.clash', '1.0.0', 'Clash', ['com.example.agent' => '^0.1']);
    $add('com.example.old', '1.0.0', 'Old', ['phpxe-desktop' => '<0.6']);
    $dl = fn($id, $v) => [$arch => ['url' => "https://m.example/$id-$v"]];
    $listing = fn($id, $name, $v, $req = [], $versions = []) => ['id' => $id, 'name' => $name, 'version' => $v, 'keys' => [$kp[1]],
        'downloads' => $dl($id, $v), 'requires' => $req, 'versions' => $versions];
    $agentVersions = array_map(fn($v) => ['version' => $v, 'downloads' => $dl('com.example.agent', $v), 'changes' => "Agent $v"], ['1.0.0', '0.2.3', '0.2.0', '0.1.0']);
    market_with([], $files, ['apps' => [
        $listing('com.example.agent', 'Agent', '1.0.0', [], $agentVersions),
        $listing('com.example.main', 'Main', '1.0.0', ['phpxe-desktop' => '>=0.5.7', 'com.example.agent' => '^0.2']),
        $listing('com.example.late', 'Late', '1.0.0'),
        $listing('com.example.clash', 'Clash', '1.0.0', ['com.example.agent' => '^0.1']),
        $listing('com.example.old', 'Old', '1.0.0', ['phpxe-desktop' => '<0.6']),
        $listing('com.example.lonely', 'Lonely', '1.0.0', ['com.example.nowhere' => '1']),
    ]]);
    [$apps, $settings] = apps_for("$tmp/needs");
    // The phpxe-desktop command: 0.5.6 here; `update` brings the newest release ($newest).
    Command::$path = '/usr/local/bin/phpxe-desktop';
    Command::$version = '0.5.6';
    $newest = '0.6.0';
    $updates = 0;
    Proc::$runner = function (array $argv) use (&$newest, &$updates) {
        if ($argv[0] === '/usr/local/bin/phpxe-desktop')
        {
            same(['/usr/local/bin/phpxe-desktop', 'update'], $argv);
            Command::$version = $newest;
            $updates++;
            return ['code' => 0, 'out' => "phpxe-desktop → $newest"];
        }
        return run_app($argv);
    };
    try
    {
        $plan = $apps->Needs()->Plan('com.example.main');
        same([], $plan['problems']);
        same([['command', 'update', 'newest'], ['app', 'install', '0.2.3']], array_map(fn($s) => [$s['what'], $s['action'], $s['to']], $plan['steps']),
            'the command, and the newest agent ^0.2 allows (not 1.0.0)');
        ok(str_contains($apps->Needs()->Plan('com.example.lonely')['problems'][0], 'no source lists'), 'an app nobody lists');

        $r = $apps->InstallWithNeeds('com.example.main');
        same('1.0.0', $r['version']);
        same([['phpxe-desktop', '0.6.0'], ['Agent', '0.2.3']], $r['fetched']);
        same('0.2.3', (new Installed())->Find('com.example.agent')['version']);
        same('0.2.3', $apps->Held('com.example.agent'), 'kept at the version Main can use');
        same(['phpxe-desktop' => '>=0.5.7', 'com.example.agent' => '^0.2'], (new Installed())->Find('com.example.main')['requires'], 'from its record');

        // Agent 1.0.0 is out, but Main can't use it: shown as blocked, not offered; installing it is refused.
        $settings->SetIn('held', 'com.example.agent', null);
        $agent = array_values(array_filter($apps->View()['apps'], fn($x) => $x['id'] === 'com.example.agent'))[0];
        same(false, $agent['update']);
        same(['Main (^0.2)'], $agent['blocked']);
        same(['Main'], $agent['neededBy']);
        same([], array_filter($apps->CheckUpdates()));
        throws(fn() => $apps->Install('com.example.agent'), 'Main needs Agent ^0.2');
        same(['Main (^0.2)'], array_values(array_filter($apps->Versions('com.example.agent')['versions'], fn($v) => $v['version'] === '1.0.0'))[0]['blocked']);
        same('Agent 1.0.0', $apps->Versions('com.example.agent')['versions'][0]['changes']);

        // A version that can't fit what's installed: refused before anything is fetched.
        $before = $updates;
        throws(fn() => $apps->InstallWithNeeds('com.example.clash'), 'no version of it that can be installed fits');
        same(null, (new Installed())->Find('com.example.clash'));
        same($before, $updates);

        // Its file needs more than its listing said: that's fetched, then it's installed again.
        $newest = '0.7.1';
        $r = $apps->InstallWithNeeds('com.example.late');
        same([['phpxe-desktop', '0.7.1']], $r['fetched']);
        same('1.0.0', (new Installed())->Find('com.example.late')['version']);
        // Without fetching, the same app is refused before it installs.
        $apps->Uninstall('com.example.late');
        Command::$version = '0.6.0';
        try
        {
            $apps->Install('com.example.late');
            throw new \RuntimeException('installed without what it needs');
        }
        catch (NeedsException $e)
        {
            same('unmet', $e->kind);
            same(['phpxe-desktop' => ['need' => '>=0.7', 'have' => '0.6.0']], $e->details['unmet']);
        }
        same(null, (new Installed())->Find('com.example.late'));

        // The newest command doesn't fit: it stops there, saying so.
        throws(fn() => $apps->InstallWithNeeds('com.example.old'), 'doesn\'t fit');
        same(null, (new Installed())->Find('com.example.old'));

        // Removing what others need asks first.
        try
        {
            $apps->Uninstall('com.example.agent');
            throw new \RuntimeException('removed what Main needs');
        }
        catch (NeedsException $e)
        {
            same('needed', $e->kind);
            same(['Main'], array_column($e->details, 'name'));
        }
        ok((new Installed())->Find('com.example.agent') !== null);
        $apps->Uninstall('com.example.agent', false, true);
        same(null, (new Installed())->Find('com.example.agent'));
        $apps->Uninstall('com.example.main');

        // Another version of the command, kept beside the shared one when the shared one must stay for others.
        Command::$version = '0.6.0';
        Command::$releases = ['0.6.0', '0.5.6', '0.4.9'];
        Command::$store = "$tmp/kept";
        $kept = [];
        Proc::$runner = function (array $argv) use (&$kept, $tmp) {
            same(['/usr/local/bin/phpxe-desktop', 'update', '--version', 'v0.5.6', '--keep'], $argv);
            @mkdir("$tmp/kept/0.5.6", 0777, true);
            file_put_contents("$tmp/kept/0.5.6/" . Places::Exe('phpxe-desktop'), "#!/bin/sh\n");
            chmod("$tmp/kept/0.5.6/" . Places::Exe('phpxe-desktop'), 0755);
            $kept[] = '0.5.6';
            return ['code' => 0, 'out' => 'Kept'];
        };
        $plan = $apps->Needs()->Plan('com.example.old');
        same([['command', 'keep', '0.5.6']], array_map(fn($s) => [$s['what'], $s['action'], $s['to']], $plan['steps']), 'the newest that fits, kept beside 0.6.0');
        // Nothing installed needs 0.6 now, so carrying it out keeps 0.5.6, and the next plan finds it there.
        $apps->Needs()->Command()->Keep('0.5.6');
        same(['0.5.6'], $kept);
        same(['0.5.6'], array_keys($apps->Needs()->Command()->Kept()));
        same('0.5.6', $apps->Needs()->Command()->Serving('<0.6'));
        same([], array_values(array_filter($apps->Needs()->Plan('com.example.old')['steps'], fn($s) => $s['action'] !== null)), 'already served');
        same([], $apps->Needs()->Unmet(['phpxe-desktop' => '<0.6']));
    }
    finally
    {
        Proc::$runner = null;
        Command::$path = Command::$version = null;
        Command::$releases = Command::$store = null;
    }
});

test('Backup keys: the backup vouches for a new main key; a stranger can\'t; a listing alone changes nothing', function () use ($tmp) {
    $main = keypair();
    $backup = keypair();
    $new = keypair();
    $thief = keypair();
    $arch = Market::Arch();
    $files = [];
    $release = function (string $version, array $kp, array $by = []) use (&$files, $tmp) {
        fake_app("$tmp/rot-$version", 'com.example.rot', $version);
        $files['https://m.example/rot'] = "$tmp/rot-$version";
        $files['https://m.example/rot.sig'] = sign_text("$tmp/rot-$version", $kp, $by);
    };
    $listing = fn(array $keys) => ['id' => 'com.example.rot', 'name' => 'Rot', 'keys' => $keys, 'downloads' => [$arch => ['url' => 'https://m.example/rot']]];

    // 1.0 signed by main, listed with main + backup: both pinned.
    $release('1.0.0', $main);
    market_with($listing([$main[1], $backup[1]]), $files);
    [$apps, $settings] = apps_for("$tmp/rot");
    $apps->Install('com.example.rot');
    same([$main[1], $backup[1]], $apps->Pinned('com.example.rot'));

    // The main key is lost: 1.1 is signed by a new key the backup vouches for, the listing names new + backup.
    $release('1.1.0', $new, [$backup]);
    market_with($listing([$new[1], $backup[1]]), $files);
    same('available', array_values(array_filter($apps->View(true)['apps'], fn($a) => $a['id'] === 'com.example.rot'))[0]['state']);
    same(['com.example.rot' => true], $apps->CheckUpdates());
    same('1.1.0', $apps->Install('com.example.rot')['version'], 'no prompt');
    same([$backup[1], $new[1]], $apps->Pinned('com.example.rot'), 'the lost key is dropped');

    // Someone with the old (leaked) key, or their own key, can't ship an update, even with a listing that names it.
    $release('1.2.0', $main);
    market_with($listing([$main[1], $backup[1]]), $files);
    throws(fn() => $apps->Install('com.example.rot'), 'haven\'t trusted');
    $release('1.2.0', $thief, [$thief]);
    market_with($listing([$thief[1], $backup[1]]), $files);
    throws(fn() => $apps->Install('com.example.rot'), 'haven\'t trusted');
    // A stranger's endorsement doesn't count either.
    $release('1.2.0', $thief, [$main]);
    throws(fn() => $apps->Install('com.example.rot'), 'haven\'t trusted');
    same('1.1.0', (new Installed())->Find('com.example.rot')['version']);

    // A listing whose keys are all new = "key changed": nothing installs until the person trusts them.
    market_with($listing([$thief[1]]), $files);
    same('key_changed', array_values(array_filter($apps->View(true)['apps'], fn($a) => $a['id'] === 'com.example.rot'))[0]['state']);
    throws(fn() => $apps->Install('com.example.rot'), 'keys have changed');

    // The new main key keeps working on its own afterwards.
    $release('1.3.0', $new);
    market_with($listing([$new[1], $backup[1]]), $files);
    same('1.3.0', $apps->Install('com.example.rot')['version']);
    $apps->Uninstall('com.example.rot');
    Http::$transport = null;
});

test('Pinning rules', function () {
    $sig = fn(string $key, array $vouched) => ['key' => $key, 'vouched' => $vouched];
    same(['a', 'b'], Apps::NextPinned([], ['a', 'b'], $sig('a', ['a'])), 'first install: the listed keys');
    same(['a', 'b'], Apps::NextPinned(['a', 'b'], ['a', 'b', 'x'], $sig('a', ['a'])), 'a listing can\'t add keys');
    same(['b', 'c'], Apps::NextPinned(['a', 'b'], ['c', 'b'], $sig('c', ['c', 'b'])), 'a rotation');
});

test('Proc: runs a program to the end and gathers what it prints (both streams) and its exit code', function () {
    $r = run_app([PHP_BINARY, '-r', "echo 'out'; fwrite(STDERR, 'err'); exit(3);"]);
    same(3, $r['code']);
    ok(str_contains($r['out'], 'out') && str_contains($r['out'], 'err'), 'stdout and stderr together: ' . $r['out']);
});

test('Installed: lists apps installed by hand too; one whose file is gone is still removable', function () use ($tmp) {
    $dir = Places::AppsDir() . '/com.example.hand';
    @mkdir($dir, 0777, true);
    $desktop = Places::DataRoot() . '/applications/com.example.hand.desktop';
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

test('Storage: an app\'s file, the copy it runs from, its cache and its data', function () use ($tmp) {
    $d = "$tmp/storage";
    @mkdir("$d/cache/com.example.s/versions/abc", 0777, true);
    @mkdir("$d/cache/com.example.s/webview", 0777, true);
    @mkdir("$d/data/com.example.s", 0777, true);
    file_put_contents("$d/app", str_repeat('a', 1000));
    file_put_contents("$d/cache/com.example.s/versions/abc/x", str_repeat('b', 300));
    file_put_contents("$d/cache/com.example.s/webview/y", str_repeat('c', 50));
    file_put_contents("$d/data/com.example.s/z", str_repeat('d', 7));
    Storage::$cacheRoot = "$d/cache";
    Storage::$dataRoot = "$d/data";
    try
    {
        same(['file' => 1000, 'unpacked' => 300, 'cache' => 50, 'data' => 7, 'total' => 1357, 'php' => 0, 'phpId' => null], Storage::Of(['id' => 'com.example.s', 'file' => "$d/app"]));
        same(['file' => 0, 'unpacked' => 0, 'cache' => 0, 'data' => 0, 'total' => 0, 'php' => 0, 'phpId' => null], Storage::Of(['id' => 'com.example.none', 'file' => "$d/missing"]));
        // A shared PHP (phpxe-desktop unpacks it once for every app built with it): reported apart, counted once.
        @mkdir("$d/cache/phpxe-desktop/runtimes/0123456789abcdef", 0777, true);
        file_put_contents("$d/cache/phpxe-desktop/runtimes/0123456789abcdef/php", str_repeat('p', 5000));
        file_put_contents("$d/cache/com.example.s/versions/abc/.runtime", '0123456789abcdef');
        @mkdir("$d/cache/com.example.t/versions/def", 0777, true);
        file_put_contents("$d/cache/com.example.t/versions/def/.runtime", '0123456789abcdef');
        $s = Storage::Of(['id' => 'com.example.s', 'file' => "$d/app"]);
        same([5000, '0123456789abcdef', 1373], [$s['php'], $s['phpId'], $s['total']]);
        $t = Storage::Of(['id' => 'com.example.t', 'file' => "$d/missing"]);
        same(['0123456789abcdef' => ['bytes' => 5000, 'apps' => ['com.example.s', 'com.example.t']]], Storage::Shared(['com.example.s', 'com.example.t', 'com.example.none']));
        file_put_contents("$d/cache/com.example.t/versions/def/.runtime", '../../etc');
        same(null, Storage::Of(['id' => 'com.example.t', 'file' => "$d/missing"])['phpId']);
    }
    finally
    {
        Storage::$cacheRoot = Storage::$dataRoot = null;
    }
});

test('Icons: only real images are kept', function () {
    same('image/png', Apps::ImageType("\x89PNG\r\n\x1a\nrest"));
    same(null, Apps::ImageType('<svg onload="x">'));
});

test('Screenshots: cleaned (https, captions, at most 8), only real images served, a miss remembered', function () use ($tmp) {
    $png = "\x89PNG\r\n\x1a\n" . str_repeat('x', 100);
    $clean = Market::Clean(['id' => 'com.example.s', 'name' => 'S', 'downloads' => ['x86_64' => ['url' => 'https://e.com/s']], 'screenshots' => [
        ['url' => 'https://e.com/1.png', 'caption' => str_repeat('c', 300)], 'https://e.com/2.png', ['url' => 'http://e.com/3.png'],
        'javascript:alert(1)', ['url' => 'https://e.com/svg', 'caption' => 'an svg'], ...array_fill(0, 10, 'https://e.com/more.png')]]);
    same(Market::MAX_SCREENSHOTS, count($clean['screenshots']));
    same(['https://e.com/1.png', 'https://e.com/2.png', 'https://e.com/svg'], array_slice(array_column($clean['screenshots'], 'url'), 0, 3));
    same(140, mb_strlen($clean['screenshots'][0]['caption']));
    same('', $clean['screenshots'][1]['caption']);
    same([], Market::Clean(['id' => 'a.b', 'name' => 'B', 'downloads' => ['x86_64' => ['url' => 'https://e.com/b']], 'screenshots' => 'https://e.com/1.png'])['screenshots']);

    $asked = [];
    $files = ['https://e.com/1.png' => $png, 'https://e.com/svg' => '<svg onload="x">'];
    market_with(['id' => 'com.example.s', 'name' => 'S', 'downloads' => ['x86_64' => ['url' => 'https://e.com/s']],
        'screenshots' => [['url' => 'https://e.com/1.png', 'caption' => 'One'], 'https://e.com/svg', 'https://e.com/gone.png']], $files);
    $inner = Http::$transport;
    Http::$transport = function ($url) use ($inner, &$asked) { $asked[] = $url; return $inner($url); };
    [$apps] = apps_for("$tmp/shots");
    $row = array_values(array_filter($apps->View()["apps"], fn($a) => $a['id'] === 'com.example.s'))[0];
    same(['One', '', ''], $row['screenshots'], 'the page gets captions, never the addresses');
    $one = $apps->Screenshot('com.example.s', 0);
    same('image/png', $one['type']);
    same($png, file_get_contents($one['file']));
    same(null, $apps->Screenshot('com.example.s', 1), 'not an image');
    same(null, $apps->Screenshot('com.example.s', 2), 'gone');
    same(null, $apps->Screenshot('com.example.s', 9), 'no such screenshot');
    same(null, $apps->Screenshot('com.example.none', 0), 'no such app');
    $asked = [];
    $apps->Screenshot('com.example.s', 0);
    $apps->Screenshot('com.example.s', 1);
    same([], array_values(array_filter($asked, fn($u) => !str_ends_with($u, 'apps.json'))), 'kept, and a miss isn\'t asked again');
    Http::$transport = null;
});

// A real app, built and signed by phpxe-desktop, installed and uninstalled.
// (Linux only: the launcher on Windows keeps its key and apps in the real profile folders, not the tests'.)
$tool = Places::IsWindows() ? '' : (getenv('PHPXE_DESKTOP') ?: trim((string)shell_exec('command -v phpxe-desktop 2>/dev/null')));
if ($tool !== '' && is_executable($tool) && str_contains((string)shell_exec(escapeshellarg($tool) . ' --help 2>&1'), 'sign'))
    test('A real phpxe-desktop app: build --protect pack --sign, install, a new main key vouched for by the backup, uninstall', function () use ($tool, $tmp) {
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
        ok(Payload::Packed($built), 'a --protect pack build reads as packed');

        $run = function (string $args) use ($tool) {
            exec(escapeshellarg($tool) . " $args 2>&1", $o, $c);
            same(0, $c, "$args: " . implode("\n", $o));
            return trim(implode("\n", $o));
        };
        $backupFile = "$tmp/backup.key";
        $run('key new ' . escapeshellarg($backupFile));
        $backup = $run('key public ' . escapeshellarg($backupFile));

        $files = ['https://m.example/real' => $built, 'https://m.example/real.sig' => $sig];
        $listing = fn(array $keys) => ['id' => $id, 'name' => 'Real Test', 'keys' => $keys, 'downloads' => [Market::Arch() => ['url' => 'https://m.example/real']]];
        market_with($listing([$key, $backup]), $files);
        [$apps] = apps_for("$tmp/realm");
        $r = $apps->Install($id);
        ok(is_file($r['file']), 'the installed file');
        same($m['version'], (new Installed())->Find($id)['version']);

        // The main key is "lost": a new one, vouched for by the backup with `key endorse`, signs 0.2.0.
        $keyFile = getenv('XDG_CONFIG_HOME') . '/phpxe-desktop/signing.key';
        rename($keyFile, "$keyFile.lost");
        $newKey = trim(explode("\n", explode('Its public key:', $run('key new'))[1])[0]);
        file_put_contents("$keyFile.endorsements", $run('key endorse ' . $newKey . ' ' . escapeshellarg($backupFile)) . "\n");
        $m['version'] = '0.2.0';
        file_put_contents("$src/phpxe-desktop.json", json_encode($m));
        $run('build ' . escapeshellarg($src) . ' --mode system --sign -o ' . escapeshellarg($built));
        ok(str_contains($run('verify ' . escapeshellarg($built) . ' --public ' . $backup), 'vouches for'), 'phpxe-desktop verify accepts it for the backup');
        $files['https://m.example/real.sig'] = file_get_contents("$built.sig");
        market_with($listing([$newKey, $backup]), $files);
        same('0.2.0', $apps->Install($id)['version']);
        same([$backup, $newKey], $apps->Pinned($id));
        $apps->Uninstall($id, true);
        same(null, (new Installed())->Find($id));
        Http::$transport = null;
    });
elseif (Places::IsWindows())
    echo "- (the real-app test is for Linux: the launcher on Windows wouldn't keep to the tests' folders)\n";
else
    echo "- (no phpxe-desktop with signing on PATH: the real-app test is skipped)\n";

test('HTTP: a read that brings nothing says why, in the system\'s words', function () {
    Http::$transport = null;
    same(null, Http::Get('https://127.0.0.1:1/nothing'));
    ok(Http::$lastError !== '' && Http::$lastError !== 'it couldn\'t be reached', 'the socket error is kept: ' . Http::$lastError);
    same(null, Http::Get('http://127.0.0.1:1/plain'));
    same('not an https:// address', Http::$lastError);
    same('An attempt was made to access a socket in a way forbidden by its access permissions', Http::Reason([
        'fopen(https://github.com/x/y.sig): Failed to open stream: An attempt was made to access a socket in a way forbidden by its access permissions']));
    same('SSL operation failed with code 1. OpenSSL Error messages: error:0A000086:SSL routines::certificate verify failed; Failed to enable crypto', Http::Reason([
        "fopen(): SSL operation failed with code 1. OpenSSL Error messages:\nerror:0A000086:SSL routines::certificate verify failed",
        'fopen(): Failed to enable crypto', 'fopen(https://a.example/b): Failed to open stream: operation failed']));
    same('it couldn\'t be reached', Http::Reason([]));
    $e = null;
    try
    {
        Http::Download('https://127.0.0.1:1/nothing', $GLOBALS['tmp'] . '/nothing');
    }
    catch (\RuntimeException $e)
    {
    }
    ok($e !== null && str_contains($e->getMessage(), '127.0.0.1') && str_contains($e->getMessage(), Http::$lastError), 'a download says the same: ' . ($e ? $e->getMessage() : 'no error'));
});

rm_rf($tmp);
echo "\n$passed passed" . ($failed ? ", $failed failed" : '') . "\n";
exit($failed ? 1 : 0);
