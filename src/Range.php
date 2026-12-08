<?php

namespace XeMarket;

/**
 * Version ranges, the same rules as phpxe-desktop's version.rs (and xepress's plugin `requires`): ">=0.5", ">0.4 <1",
 * "^1.2" (up to the next major; for 0.x the next minor), "0.5" (= >=0.5), "a || b". Versions compare number by number
 * (0.5 = 0.5.0); a suffix like -beta comes before the version itself.
 */
final class Range
{
    private const OPS = ['>=', '<=', '>', '<', '=', '^'];

    public static function Valid(string $range): bool
    {
        $range = trim($range);
        if ($range === '' || strlen($range) > 100)
            return false;
        foreach (self::Alternatives($range) as $alt)
            foreach ($alt as $c)
                if (self::Parse($c) === null)
                    return false;
        return true;
    }

    /** Does $version fall in $range? An empty range allows anything; a broken one nothing. */
    public static function Allows(string $version, string $range): bool
    {
        if (trim($range) === '')
            return true;
        if (!self::Valid($range))
            return false;
        foreach (self::Alternatives($range) as $alt)
        {
            $all = true;
            foreach ($alt as $c)
                $all = $all && self::Holds($version, $c);
            if ($all)
                return true;
        }
        return false;
    }

    /** Does $version fall in every one of $ranges? */
    public static function AllowsAll(string $version, array $ranges): bool
    {
        foreach ($ranges as $r)
            if (!self::Allows($version, $r))
                return false;
        return true;
    }

    /** -1, 0, 1. */
    public static function Compare(string $a, string $b): int
    {
        [$an, $as] = self::Split($a);
        [$bn, $bs] = self::Split($b);
        for ($i = 0, $n = max(count($an), count($bn), 3); $i < $n; $i++)
        {
            $x = $an[$i] ?? 0;
            $y = $bn[$i] ?? 0;
            if ($x !== $y)
                return $x <=> $y;
        }
        if ($as === '' || $bs === '')
            return ($as === '' ? 1 : 0) <=> ($bs === '' ? 1 : 0);
        return strcmp($as, $bs) <=> 0;
    }

    private static function Split(string $v): array
    {
        $v = ltrim(trim($v), 'v');
        $end = strspn($v, '0123456789.');
        $nums = array_map('intval', array_values(array_filter(explode('.', substr($v, 0, $end)), fn($s) => $s !== '')));
        return [$nums, substr($v, $end)];
    }

    private static function Alternatives(string $range): array
    {
        $out = [];
        foreach (explode('||', $range) as $part)
        {
            $joined = trim($part);
            foreach (self::OPS as $op)
                $joined = str_replace("$op ", $op, $joined);
            $c = array_values(array_filter(preg_split('~[\s,]+~', $joined) ?: [], fn($s) => $s !== ''));
            $out[] = $c ?: [''];
        }
        return $out;
    }

    /** [op, version] or null. */
    private static function Parse(string $c): ?array
    {
        $op = '';
        foreach (self::OPS as $o)
            if (str_starts_with($c, $o))
            {
                $op = $o;
                break;
            }
        $version = substr($c, strlen($op));
        return preg_match('~^v?[0-9]+(\.[0-9]+){0,2}(-[A-Za-z0-9.]+)?$~', $version) ? [$op, $version] : null;
    }

    private static function Holds(string $version, string $c): bool
    {
        $p = self::Parse($c);
        if ($p === null)
            return false;
        [$op, $target] = $p;
        $cmp = self::Compare($version, $target);
        return match ($op) {
            '>' => $cmp > 0,
            '<' => $cmp < 0,
            '<=' => $cmp <= 0,
            '=' => $cmp === 0,
            '^' => $cmp >= 0 && self::Compare($version, self::Caret($target)) < 0,
            default => $cmp >= 0,
        };
    }

    /** The first version ^x.y.z no longer allows. */
    private static function Caret(string $v): string
    {
        [$n] = self::Split($v);
        [$a, $b, $c] = [$n[0] ?? 0, $n[1] ?? 0, $n[2] ?? 0];
        return $a > 0 ? ($a + 1) . '.0.0' : ($b > 0 ? '0.' . ($b + 1) . '.0' : '0.0.' . ($c + 1));
    }
}
