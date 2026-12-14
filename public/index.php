<?php

/*
 * xe-market's front controller: every request that isn't a file in public/ comes here.
 *
 *   GET  /                    the page (Discover, Installed, Sources; drawn by js/market.js)
 *   GET  /api/apps[?fresh=1]  every listed app with what's installed, and the sources
 *   GET  /api/sizes            download sizes the listings don't give (from the apps' GitHub releases, cached)
 *   GET  /api/storage[?id=]    room installed apps take (file, unpacked copy, cache, data)
 *   GET  /api/versions?id=    a listed app's versions (to go back to an older one), each with its changes and needs
 *   GET  /api/plan?id=[&version=]  what installing it would fetch first (Needs::Plan)
 *   GET  /api/progress?id=    how an install is going
 *   GET  /api/updates/status  what the last look for updates found (and the setting)
 *   GET  /api/tick[?start=1]  from the launcher (background.onStart / timer): look for updates when it's time, tell about new ones
 *   POST /api/updates         look now (the sources read afresh, then every installed app)
 *   POST /api/updates/mode {mode}   off | open | always (in the tray from login)
 *   GET  /icon?id=            an app's icon
 *   GET  /screenshot?id=&n=   a listed app's screenshot
 *   POST /api/install (version = a chosen one, held there; build = the kind of file, remembered; what it needs first)|build (choose the kind of
 *        file: bundled|fetched|system, "" = the listing's)|unhold|uninstall (evenIfNeeded)|open|trust|updates,
 *        /api/sources/add|remove|move|reset
 *
 * A refusal about needs answers 409 with `kind` (unmet|needed) and `details`, so the page can ask.
 *
 * POSTs need header X-Xe-Market: 1 and a local Host (another site can't send that without asking first).
 * It runs the same in phpxe-desktop and in a browser (php -S 127.0.0.1:8170 -t public).
 */

use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Acidtumbleweed\Phpxe\Assembly\Pipeline\Import\PhpImporter;
use Phpxe\Desktop\Desktop;
use XeMarket\Apps;
use XeMarket\Installed;
use XeMarket\Market;
use XeMarket\NeedsException;
use XeMarket\Settings;
use XeMarket\Updates;

require __DIR__ . '/../vendor/autoload.php';

$desktop = Desktop::IsDesktop();
$dataDir = $desktop ? Desktop::DataDir() : (getenv('XEMARKET_DATA') ?: __DIR__ . '/../storage/data');
$cacheDir = $desktop ? Desktop::CacheDir() : (getenv('XEMARKET_CACHE') ?: __DIR__ . '/../storage/cache');
@mkdir($dataDir, 0775, true);
@mkdir($cacheDir, 0775, true);

$settings = new Settings($dataDir . '/settings.json');
$market = new Market($settings, $cacheDir);
$installed = new Installed();
$apps = new Apps($market, $installed, $settings, $cacheDir);
$updates = new Updates($apps, $market, $installed, $settings, $cacheDir);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

function json_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function body(): array
{
    $data = json_decode((string)file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

function str_in(array $b, string $k): string
{
    return is_string($b[$k] ?? null) ? trim($b[$k]) : '';
}

if ($method === 'POST')
{
    $host = preg_replace('~:\d+$~', '', strtolower($_SERVER['HTTP_HOST'] ?? ''));
    if (($_SERVER['HTTP_X_XE_MARKET'] ?? '') !== '1' || !in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true))
        json_out(['error' => 'Not from xe-market.'], 403);
    $b = body();
    $id = str_in($b, 'id');
    // Installs take a while: the browser shouldn't hold the session, and closing the window shouldn't stop one halfway.
    ignore_user_abort(true);
    set_time_limit(0);
    try
    {
        match ($path) {
            '/api/install' => json_out(['ok' => true] + ((str_in($b, 'build') !== '' ? $market->Choose($id, str_in($b, 'build')) : null) ?? [])
                + $apps->InstallWithNeeds($id, !empty($b['allowOlder']), str_in($b, 'version') ?: null) + (($updates->Forget($id)) ?? [])),
            '/api/build' => json_out(['ok' => true] + ($market->Choose($id, str_in($b, 'build') ?: null) ?? [])),
            '/api/unhold' => json_out(['ok' => true] + ($apps->Release($id) ?? [])),
            '/api/uninstall' => json_out(['ok' => true, 'out' => $apps->Uninstall($id, !empty($b['purge']), !empty($b['evenIfNeeded']))] + (($updates->Forget($id)) ?? [])),
            '/api/open' => json_out(['ok' => true] + ($apps->Open($id) ?? [])),
            '/api/trust' => json_out(['ok' => true] + ($apps->Trust($id) ?? [])),
            '/api/updates' => json_out(['ok' => true, 'status' => $st = $updates->Check(), 'updates' => array_map(fn() => true, $st['updates'])]),
            '/api/updates/mode' => json_out(['ok' => true] + $updates->SetMode(str_in($b, 'mode')) + ['status' => $updates->Public()]),
            '/api/sources/add' => json_out(['ok' => true, 'source' => array_diff_key($market->AddSource(str_in($b, 'url')), ['apps' => 1])]),
            '/api/sources/remove' => json_out(['ok' => true] + ($market->RemoveSource(str_in($b, 'url')) ?? [])),
            '/api/sources/move' => json_out(['ok' => true] + ($market->MoveSource(str_in($b, 'url'), (int)($b['by'] ?? 0)) ?? [])),
            '/api/sources/reset' => json_out(['ok' => true] + ($market->ResetSources() ?? [])),
            default => json_out(['error' => 'Not found'], 404),
        };
    }
    catch (NeedsException $e)
    {
        json_out(['error' => $e->getMessage(), 'kind' => $e->kind, 'details' => $e->details], 409);
    }
    catch (\InvalidArgumentException | \RuntimeException $e)
    {
        json_out(['error' => $e->getMessage()], 422);
    }
}

if ($path === '/api/updates/status')
    json_out($updates->Public());

if ($path === '/api/tick')
{
    // The launcher's own GET (it carries the run's token like the windows do); nothing it answers matters.
    ignore_user_abort(true);
    set_time_limit(0);
    $updates->Tick(!empty($_GET['start']));
    json_out(['ok' => true]);
}

if ($path === '/api/apps')
    json_out($apps->View(!empty($_GET['fresh'])));

if ($path === '/api/sizes')
    json_out(['sizes' => $apps->Sizes()]);

if ($path === '/api/storage')
{
    // One app (?id=) or every installed one, with the total.
    $installed = new XeMarket\Installed();
    $list = isset($_GET['id']) ? array_filter([$installed->Find((string)$_GET['id'])]) : $installed->All();
    $out = [];
    foreach ($list as $a)
        $out[$a['id']] = XeMarket\Storage::Of($a);
    // Shared PHPs count once in the total; with ?id= the app's PHP says how many installed apps share it.
    $shared = XeMarket\Storage::Shared(array_column($installed->All(), 'id'));
    json_out(['apps' => $out, 'shared' => $shared, 'total' => array_sum(array_column($out, 'total')) + array_sum(array_column($shared, 'bytes'))]);
}

if ($path === '/api/versions')
{
    try
    {
        json_out($apps->Versions((string)($_GET['id'] ?? ''), !empty($_GET['fresh'])));
    }
    catch (\RuntimeException $e)
    {
        json_out(['error' => $e->getMessage()], 422);
    }
}

if ($path === '/api/plan')
{
    try
    {
        json_out($apps->Needs()->Plan((string)($_GET['id'] ?? ''), ((string)($_GET['version'] ?? '')) ?: null));
    }
    catch (\RuntimeException $e)
    {
        json_out(['error' => $e->getMessage()], 422);
    }
}

if ($path === '/api/progress')
    json_out($apps->ReadProgress((string)($_GET['id'] ?? '')) ?? ['stage' => '']);

if ($path === '/icon' || $path === '/screenshot')
{
    $id = (string)($_GET['id'] ?? '');
    $icon = $path === '/icon' ? $apps->Icon($id) : $apps->Screenshot($id, max(0, (int)($_GET['n'] ?? 0)));
    if ($icon === null)
    {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $icon['type']);
    header('Cache-Control: max-age=3600');
    header('X-Content-Type-Options: nosniff');
    readfile($icon['file']);
    exit;
}

if ($path === '/' || $path === '/index.php')
{
    $page = dirname(__DIR__) . '/build/index.php';
    if (!is_file($page))
    {
        http_response_code(500);
        echo 'Run composer build first.';
        exit;
    }
    header('Content-Security-Policy: default-src \'self\'; img-src \'self\' data:; style-src \'self\'; script-src \'self\'');
    (new AssemblyLoader(dirname(__DIR__) . '/build', new PhpImporter()))->Context('index')
        ->Set('arch', Market::Arch())
        ->Execute();
    exit;
}

http_response_code(404);
echo 'Not found';
