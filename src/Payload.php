<?php

namespace XeMarket;

/**
 * Reads a phpxe-desktop app file without running it: the launcher, then a zip, then a 48-byte trailer
 * [zip length u64 LE][sha256 of the zip][PHPXEAP1]. Manifest() pulls app/phpxe-desktop.json out of that zip with a
 * small reader of its own (stored or deflated entries), so no zip extension is needed.
 */
final class Payload
{
    public const MAGIC = 'PHPXEAP1';
    public const TRAILER = 48;
    private const MANIFEST = 'app/phpxe-desktop.json';
    private const MAX_MANIFEST = 1_000_000;

    /** ['start', 'len', 'hash'] of the app inside $file, or null when it isn't a phpxe-desktop app. */
    public static function Find(string $file): ?array
    {
        $size = @filesize($file);
        if ($size === false || $size < self::TRAILER)
            return null;
        $t = self::ReadAt($file, $size - self::TRAILER, self::TRAILER);
        if ($t === null || substr($t, 40, 8) !== self::MAGIC)
            return null;
        $len = unpack('P', substr($t, 0, 8))[1];
        if ($len <= 0 || $len > $size - self::TRAILER)
            return null;
        return ['start' => $size - self::TRAILER - $len, 'len' => $len, 'hash' => bin2hex(substr($t, 8, 32))];
    }

    /** The app's phpxe-desktop.json, decoded. Throws when the file isn't a readable app. */
    public static function Manifest(string $file): array
    {
        $p = self::Find($file);
        if ($p === null)
            throw new \RuntimeException('That isn\'t a phpxe-desktop app (it has no app inside).');
        $json = self::Entry($file, $p['start'], $p['len'], self::MANIFEST);
        $m = $json === null ? null : json_decode($json, true);
        if (!is_array($m) || !is_string($m['id'] ?? null) || !is_string($m['version'] ?? null))
            throw new \RuntimeException('The app inside has no readable phpxe-desktop.json.');
        return $m;
    }

    /** The names of every file in the app (app/…, runtime/…), or null when the zip can't be read. */
    public static function Names(string $file): ?array
    {
        $p = self::Find($file);
        $d = $p === null ? null : self::Directory($file, $p['start'], $p['len']);
        return $d === null ? null : array_keys($d);
    }

    /**
     * How the file carries PHP (phpxe-desktop's build.mode): "bundled" (runtime/ inside), "fetched" (fetch.json: a
     * runtime it downloads when the computer has none that fits) or "system"; null when it can't be read.
     */
    public static function Build(string $file): ?string
    {
        $names = self::Names($file);
        if ($names === null)
            return null;
        if (in_array('fetch.json', $names, true))
            return 'fetched';
        return in_array('runtime/runtime.json', $names, true) ? 'bundled' : 'system';
    }

    /**
     * Whether the app's code is packed (build.protect "pack"): one app/app.phar and no PHP source beside it, so
     * none is ever unpacked onto the computer. Only the manifest and the icon may sit next to the phar.
     */
    public static function Packed(string $file): bool
    {
        $names = self::Names($file);
        if ($names === null || !in_array('app/app.phar', $names, true))
            return false;
        foreach ($names as $n)
            if (str_starts_with($n, 'app/') && !str_ends_with($n, '/') && $n !== 'app/app.phar' && $n !== self::MANIFEST
                && !preg_match('~^app/[^/]+\.(png|svg|ico|jpe?g|webp)$~i', $n))
                return false;
        return true;
    }

    /** The zip's central directory: name => [method, comp, size, local]. */
    private static function Directory(string $file, int $start, int $len): ?array
    {
        $tailLen = min($len, 65_557); // the end record + the longest comment
        $tail = self::ReadAt($file, $start + $len - $tailLen, $tailLen);
        $at = $tail === null ? false : strrpos($tail, "PK\x05\x06");
        if ($at === false || strlen($tail) - $at < 22)
            return null;
        $end = unpack('vdisk/vcdDisk/vhere/ventries/VcdSize/VcdOffset', substr($tail, $at + 4, 16));
        if ($end['cdOffset'] === 0xFFFFFFFF || $end['cdOffset'] + $end['cdSize'] > $len)
            return null;
        $cd = self::ReadAt($file, $start + $end['cdOffset'], $end['cdSize']);
        if ($cd === null)
            return null;
        $out = [];
        for ($i = 0, $pos = 0; $i < $end['entries'] && $pos + 46 <= strlen($cd); $i++)
        {
            if (substr($cd, $pos, 4) !== "PK\x01\x02")
                return null;
            $h = unpack('vmethod', substr($cd, $pos + 10, 2)) + unpack('Vcomp/Vsize/vname/vextra/vcomment', substr($cd, $pos + 20, 14))
                + unpack('Vlocal', substr($cd, $pos + 42, 4));
            $out[substr($cd, $pos + 46, $h['name'])] = $h;
            $pos += 46 + $h['name'] + $h['extra'] + $h['comment'];
        }
        return $out;
    }

    /** One file from the zip at [$start, $start + $len) of $file. */
    private static function Entry(string $file, int $start, int $len, string $name): ?string
    {
        $h = self::Directory($file, $start, $len)[$name] ?? null;
        if ($h === null || $h['size'] > self::MAX_MANIFEST || $h['comp'] > self::MAX_MANIFEST || $h['local'] + 30 > $len)
            return null;
        $local = self::ReadAt($file, $start + $h['local'], 30);
        if ($local === null || substr($local, 0, 4) !== "PK\x03\x04")
            return null;
        $l = unpack('vname/vextra', substr($local, 26, 4));
        $data = $h['comp'] === 0 ? '' : self::ReadAt($file, $start + $h['local'] + 30 + $l['name'] + $l['extra'], $h['comp']);
        if ($data === null)
            return null;
        $out = match ($h['method']) {
            0 => $data,
            8 => @gzinflate($data, self::MAX_MANIFEST),
            default => false,
        };
        return $out === false || strlen($out) !== $h['size'] ? null : $out;
    }

    private static function ReadAt(string $file, int $offset, int $len): ?string
    {
        if ($offset < 0 || $len < 0)
            return null;
        $f = @fopen($file, 'rb');
        if ($f === false)
            return null;
        fseek($f, $offset);
        $data = $len === 0 ? '' : fread($f, $len);
        fclose($f);
        return $data !== false && strlen($data) === $len ? $data : null;
    }
}
