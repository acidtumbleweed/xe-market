<?php

/*
 * Looking after an apps list (market/apps.json or your own):
 *
 *   php bin/market.php check [file]   reads every app's signatures online: is each signed by (or vouched for by) a
 *                                     key the list names? Warns about apps with one key only (no backup key).
 *   php bin/market.php keys [file] [--backup <public key>]
 *                                     fills in the "keys" of apps that have none, from their published .sig files
 *                                     (do this once, after a publisher's first signed release; check it with them),
 *                                     and adds --backup to every app whose signing key it fills in or already lists
 *
 *   php bin/market.php builds [file]  adds the Windows download (x86_64-windows: <command>-windows-x86_64.exe, signed)
 *                                     to apps whose latest release carries it, and "builds" (fetched, system) to apps whose latest release carries those files
 *                                     (<command>-fetched-linux-<arch>, <command>-system-linux-<arch>, signed, for every
 *                                     arch the app lists), so xe-market offers them; never lists a file that isn't there
 *
 * file defaults to market/apps.json. Exits 1 when check finds a problem.
 */

use XeMarket\Http;
use XeMarket\Market;
use XeMarket\Signature;

require __DIR__ . '/../vendor/autoload.php';

$args = array_slice($argv, 1);
$backup = '';
if (($i = array_search('--backup', $args, true)) !== false)
{
    $backup = strtolower((string)($args[$i + 1] ?? ''));
    array_splice($args, $i, 2);
    if (!Signature::ValidKey($backup))
    {
        fwrite(STDERR, "--backup takes a public key (64 hex characters: phpxe-desktop key public <backup key file>).\n");
        exit(2);
    }
}
[$cmd, $file] = $args + ['', dirname(__DIR__) . '/market/apps.json'];
if (!in_array($cmd, ['check', 'keys', 'builds'], true))
{
    fwrite(STDERR, "Usage: php bin/market.php check [apps.json] | keys [apps.json] [--backup <public key>] | builds [apps.json]\n");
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
if ($cmd === 'builds')
{
    foreach ($data['apps'] as $n => $raw)
    {
        $a = is_array($raw) ? Market::Clean($raw) : null;
        if ($a === null || ($a['defaultBuild'] ?? 'bundled') !== 'bundled')
            continue;
        // The Windows file of an app released for Linux x86_64: <command>-linux-x86_64 → <command>-windows-x86_64.exe.
        if (!isset($a['downloads']['x86_64-windows']) && isset($a['downloads']['x86_64'])
            && preg_match('~^(https://github\.com/[^/]+/[^/]+/releases/latest/download/)(.+)-linux-x86_64$~', $a['downloads']['x86_64']['url'], $m))
        {
            $url = "{$m[1]}{$m[2]}-windows-x86_64.exe";
            if (Http::Get("$url.sig", Signature::MAX_BYTES) !== null)
            {
                $a['downloads']['x86_64-windows'] = ['url' => $url];
                $data['apps'][$n]['downloads']['x86_64-windows'] = ['url' => $url];
                $changed = true;
                echo "  → {$a['name']}: Windows (x86_64-windows)\n";
            }
        }
        foreach (['fetched', 'system'] as $kind)
        {
            if (isset($raw['builds'][$kind]))
                continue;
            $downloads = [];
            foreach ($a['downloads'] as $arch => $d)
            {
                // …/releases/latest/download/<command>-linux-<arch> → <command>-<kind>-linux-<arch>
                // (Windows: <command>-windows-<arch>.exe → <command>-<kind>-windows-<arch>.exe)
                if (!preg_match('~^(https://github\.com/[^/]+/[^/]+/releases/latest/download/)(.+)-(linux|windows)-([a-z0-9_]+?)(\.exe)?$~', $d['url'], $m))
                    continue 2;
                $url = "{$m[1]}{$m[2]}-$kind-{$m[3]}-{$m[4]}" . ($m[5] ?? '');
                $text = Http::Get("$url.sig", Signature::MAX_BYTES);
                if ($text === null)
                    continue 2;
                $downloads[$arch] = ['url' => $url];
            }
            if (!$downloads)
                continue;
            $data['apps'][$n]['builds'][$kind] = $downloads;
            $changed = true;
            echo "  → {$a['name']}: $kind (" . implode(', ', array_keys($downloads)) . ")\n";
        }
    }
    if ($changed)
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    echo $changed ? "Saved $file\n" : "Nothing new to add.\n";
    exit(0);
}
foreach ($data['apps'] as $n => $raw)
{
    $a = is_array($raw) ? Market::Clean($raw) : null;
    if ($a === null)
    {
        echo "✗ entry $n: left out (it needs an id, a name and an https download)\n";
        $problems++;
        continue;
    }
    $signers = [];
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
        $signers[$sig['key']] = true;
        $vouched = Signature::Vouched($sig);
        if ($a['keys'] && !array_intersect($vouched, $a['keys']))
        {
            echo "✗ {$a['name']} ($arch): signed by {$sig['key']}, which no key in the list is or vouches for\n";
            $problems++;
        }
        elseif ($d['sha256'] !== '' && $d['sha256'] !== $sig['sha256'])
        {
            echo "✗ {$a['name']} ($arch): the list's sha256 isn't the signed file's (an old release?)\n";
            $problems++;
        }
        else
            echo "✓ {$a['name']} ($arch): signed by {$sig['key']}" . (count($vouched) > 1 ? ' (vouched for by ' . implode(', ', array_slice($vouched, 1)) . ')' : '') . "\n";
    }
    $keys = $a['keys'];
    if (!$keys && $cmd === 'keys' && count($signers) === 1)
        $keys = [array_key_first($signers)];
    if ($keys && $backup !== '' && $cmd === 'keys' && !in_array($backup, $keys, true))
        $keys[] = $backup;
    if ($keys !== $a['keys'])
    {
        unset($data['apps'][$n]['key']);
        $data['apps'][$n]['keys'] = $keys;
        $changed = true;
        echo "  → keys for {$a['name']}: " . implode(', ', $keys) . "\n";
    }
    if (!$keys)
    {
        echo "! {$a['name']}: no keys in the list, so it can't be installed\n";
        $problems += $cmd === 'check' ? 1 : 0;
    }
    elseif (count($keys) === 1)
        echo "! {$a['name']}: one key only: add a backup key (keys --backup <public key>) so a lost key can be replaced\n";
}
if ($changed)
{
    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    echo "Saved $file\n";
}
exit($problems ? 1 : 0);
