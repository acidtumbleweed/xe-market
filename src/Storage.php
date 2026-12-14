<?php

namespace XeMarket;

/**
 * How much room an installed app takes on this computer, in phpxe-desktop's places for it: its file, the copy it
 * unpacks to run from (<cache>/<id>/versions, one folder per version it has run), its other cache and its data
 * (<data>/<id>: what it saved). Only reads sizes; never changes anything. Folders are walked up to MAX_FILES.
 */
final class Storage
{
    public const MAX_FILES = 200_000;

    /** Tests set these instead of $XDG_CACHE_HOME / $XDG_DATA_HOME. */
    public static ?string $cacheRoot = null;
    public static ?string $dataRoot = null;

    /**
     * ['file', 'unpacked', 'cache', 'data', 'total', 'php', 'phpId'] in bytes for an installed app (Installed::Find).
     * 'php' = the bundled PHP it runs with, which phpxe-desktop unpacks once for every app built with the same one
     * (<cache>/phpxe-desktop/runtimes/<phpId>): not in 'total', since other apps share it (Shared() counts it once).
     */
    public static function Of(array $app): array
    {
        $root = self::CacheRoot();
        $cache = "$root/{$app['id']}";
        $data = self::DataRoot() . '/' . $app['id'];
        $file = is_file($app['file']) ? (int)filesize($app['file']) : 0;
        $unpacked = self::Folder("$cache/versions");
        $out = ['file' => $file, 'unpacked' => $unpacked, 'cache' => max(0, self::Folder($cache) - $unpacked), 'data' => self::Folder($data)];
        $phpId = self::RuntimeOf("$cache/versions");
        return $out + ['total' => array_sum($out), 'php' => $phpId === null ? 0 : self::Folder("$root/phpxe-desktop/runtimes/$phpId"), 'phpId' => $phpId];
    }

    /**
     * The shared PHPs of these installed apps (ids), each once: [phpId => ['bytes' => …, 'apps' => [ids]]].
     * Reads only each app's .runtime note and measures each PHP folder once.
     */
    public static function Shared(array $ids): array
    {
        $root = self::CacheRoot();
        $out = [];
        foreach ($ids as $id)
        {
            $php = self::RuntimeOf("$root/$id/versions");
            if ($php === null)
                continue;
            $out[$php] ??= ['bytes' => self::Folder("$root/phpxe-desktop/runtimes/$php"), 'apps' => []];
            $out[$php]['apps'][] = $id;
        }
        return $out;
    }

    /** Every shared PHP together (<cache>/phpxe-desktop/runtimes): what an uninstall's sweep may free. */
    public static function SharedTotal(): int
    {
        return self::Folder(self::CacheRoot() . '/phpxe-desktop/runtimes');
    }

    /** The shared runtime the newest unpacked version names in its .runtime (16 hex characters), or null. */
    private static function RuntimeOf(string $versions): ?string
    {
        $newest = null;
        foreach (glob("$versions/*/.runtime") ?: [] as $f)
            if ($newest === null || filemtime($f) > filemtime($newest))
                $newest = $f;
        $id = $newest === null ? '' : trim((string)@file_get_contents($newest));
        return preg_match('/^[0-9a-f]{16}$/', $id) ? $id : null;
    }

    private static function CacheRoot(): string
    {
        return self::$cacheRoot ?? (getenv('XDG_CACHE_HOME') ?: rtrim((string)getenv('HOME'), '/') . '/.cache');
    }

    private static function DataRoot(): string
    {
        return self::$dataRoot ?? (getenv('XDG_DATA_HOME') ?: rtrim((string)getenv('HOME'), '/') . '/.local/share');
    }

    /** A folder's size in bytes (links aren't followed; 0 when it isn't there). */
    public static function Folder(string $dir): int
    {
        if (!is_dir($dir) || is_link($dir))
            return 0;
        $sum = 0;
        $n = 0;
        try
        {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($it as $f)
            {
                if (!$f->isLink() && $f->isFile())
                    $sum += $f->getSize();
                if (++$n >= self::MAX_FILES)
                    break;
            }
        }
        catch (\UnexpectedValueException)
        {
        }
        return $sum;
    }
}
