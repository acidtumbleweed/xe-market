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

    /** ['file', 'unpacked', 'cache', 'data', 'total'] in bytes for an installed app (Installed::Find). */
    public static function Of(array $app): array
    {
        $home = rtrim((string)getenv('HOME'), '/');
        $cache = (self::$cacheRoot ?? (getenv('XDG_CACHE_HOME') ?: "$home/.cache")) . '/' . $app['id'];
        $data = (self::$dataRoot ?? (getenv('XDG_DATA_HOME') ?: "$home/.local/share")) . '/' . $app['id'];
        $file = is_file($app['file']) ? (int)filesize($app['file']) : 0;
        $unpacked = self::Folder("$cache/versions");
        $out = ['file' => $file, 'unpacked' => $unpacked, 'cache' => max(0, self::Folder($cache) - $unpacked), 'data' => self::Folder($data)];
        return $out + ['total' => array_sum($out)];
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
