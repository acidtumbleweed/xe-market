<?php

/*
 * Looking after an apps list (market/apps.json or your own):
 *
 *   php bin/market.php check [file]   reads every app's signatures online: is each signed by the key the list names?
 *   php bin/market.php keys [file]    fills in the "key" of apps that have none, from their published .sig files
 *                                     (do this once, after a publisher's first signed release; check it with them)
 *
 * file defaults to market/apps.json. Exits 1 when check finds a problem.
 */

use XeMarket\Http;
use XeMarket\Market;
use XeMarket\Signature;

require __DIR__ . '/../vendor/autoload.php';

[, $cmd, $file] = $argv + [null, '', dirname(__DIR__) . '/market/apps.json'];
if (!in_array($cmd, ['check', 'keys'], true))
{
    fwrite(STDERR, "Usage: php bin/market.php check|keys [apps.json]\n");
    exit(2);
}
$data = json_decode((string)@file_get_contents($file), true);
if (!is_array($data) || ($data['format'] ?? '') !== 'xe-market' || !is_array($data['apps'] ?? null))
{
    fwrite(STDERR, "$file isn't an xe-market apps list.\n");
    exit(2);
}

$problems = 0;
$changed = false;
foreach ($data['apps'] as $n => $raw)
{
    $a = is_array($raw) ? Market::Clean($raw) : null;
    if ($a === null)
    {
        echo "✗ entry $n: left out (it needs an id, a name and an https download)\n";
        $problems++;
        continue;
    }
    $keys = [];
    foreach ($a['downloads'] as $arch => $d)
    {
        $text = Http::Get($d['sig'], Signature::MAX_BYTES);
        try
        {
            $sig = $text === null ? null : Signature::Parse($text);
        }
        catch (\RuntimeException $e)
        {
            $sig = null;
        }
        if ($sig === null)
        {
            echo "✗ {$a['name']} ($arch): no signature at {$d['sig']}\n";
            $problems++;
            continue;
        }
        $keys[$sig['key']] = true;
        if ($a['key'] !== '' && $sig['key'] !== $a['key'])
        {
            echo "✗ {$a['name']} ($arch): signed by {$sig['key']}, the list says {$a['key']}\n";
            $problems++;
        }
        elseif ($d['sha256'] !== '' && $d['sha256'] !== $sig['sha256'])
        {
            echo "✗ {$a['name']} ($arch): the list's sha256 isn't the signed file's (an old release?)\n";
            $problems++;
        }
        else
            echo "✓ {$a['name']} ($arch): signed" . ($a['key'] === '' ? " by {$sig['key']}" : '') . "\n";
    }
    if ($a['key'] === '')
    {
        if ($cmd === 'keys' && count($keys) === 1)
        {
            $data['apps'][$n]['key'] = array_key_first($keys);
            $changed = true;
            echo "  → key set for {$a['name']}\n";
        }
        else
        {
            echo "! {$a['name']}: no key in the list, so it can't be installed\n";
            $problems += $cmd === 'check' ? 1 : 0;
        }
    }
}
if ($changed)
{
    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    echo "Saved $file\n";
}
exit($problems ? 1 : 0);
