<?php

namespace XeMarket;

/**
 * Everything xe-market fetches: https:// only, redirects followed (GitHub's release downloads redirect). Tests set
 * $transport = fn(string $url): ?string to answer without a network.
 */
final class Http
{
    public static ?\Closure $transport = null;
    public const USER_AGENT = 'xe-market';
    /**
     * Why the last Get() or Download() brought nothing, in the system's words ('' after an answer): "An attempt was
     * made to access a socket in a way forbidden by its access permissions" (a firewall stopping php.exe), "certificate
     * verify failed", "getaddrinfo failed" (no network), "it answered 404". Shown wherever a read's failure is.
     */
    public static string $lastError = '';

    public static function Https(string $url): bool
    {
        return strlen($url) <= 1000 && (bool)preg_match('~^https://[a-z0-9.\-]+(:\d+)?/\S*$~i', $url);
    }

    /** A small thing (a list, a signature, an icon), at most $max bytes, or null. */
    public static function Get(string $url, int $max = 2_000_000, int $timeout = 20): ?string
    {
        if (self::$transport)
        {
            $body = (self::$transport)($url);
            self::$lastError = $body === null ? 'no answer' : '';
            return $body;
        }
        if (!self::Https($url))
        {
            self::$lastError = 'not an https:// address';
            return null;
        }
        $f = self::Open($url, $timeout);
        if ($f === null)
            return null;
        $body = stream_get_contents($f, $max + 1);
        fclose($f);
        if ($body === false || strlen($body) > $max)
        {
            self::$lastError = $body === false ? 'the answer was cut short' : 'the answer is too big';
            return null;
        }
        return $body;
    }

    /** The stream of a 200 answer, else null with $lastError = why (the system's words, or "it answered <status>"). */
    private static function Open(string $url, int $timeout)
    {
        $notes = [];
        set_error_handler(function (int $no, string $msg) use (&$notes): bool { $notes[] = $msg; return true; });
        try
        {
            $f = fopen($url, 'rb', false, self::Context($timeout));
        }
        finally
        {
            restore_error_handler();
        }
        if ($f === false)
        {
            self::$lastError = self::Reason($notes);
            return null;
        }
        $status = self::Status($f);
        if ($status !== 200)
        {
            fclose($f);
            self::$lastError = "it answered $status";
            return null;
        }
        self::$lastError = '';
        return $f;
    }

    /** PHP's warnings for one failed open as one line: without the "fopen(url): Failed to open stream:" preamble. */
    public static function Reason(array $notes): string
    {
        $out = [];
        foreach ($notes as $m)
        {
            $m = preg_replace('~^fopen\(.*?\): ~s', '', $m);
            $m = preg_replace('~^Failed to open stream: ~', '', $m);
            $m = trim(preg_replace('~\s+~', ' ', $m));
            if ($m !== '' && $m !== 'operation failed' && !in_array($m, $out, true))
                $out[] = $m;
        }
        $why = implode('; ', $out);
        return $why === '' ? 'it couldn\'t be reached' : (mb_strlen($why) > 300 ? mb_substr($why, 0, 299) . '…' : $why);
    }

    /**
     * Downloads $url into $to (by a .part name, renamed when complete). $progress(int $done, int $total) is called
     * as it goes ($total 0 = unknown). Throws with the reason.
     */
    public static function Download(string $url, string $to, ?callable $progress = null, int $max = 1_500_000_000): void
    {
        $part = $to . '.part';
        @unlink($part);
        if (self::$transport)
        {
            $body = (self::$transport)($url);
            if ($body === null)
                throw new \RuntimeException('The download couldn\'t be reached.');
            file_put_contents($part, $body);
            $progress && $progress(strlen($body), strlen($body));
            rename($part, $to);
            return;
        }
        if (!self::Https($url))
            throw new \RuntimeException('Downloads only come from https:// addresses.');
        $in = self::Open($url, 60);
        if ($in === null)
            throw new \RuntimeException('The download couldn\'t be reached (' . self::Host($url) . '): ' . self::$lastError . '.');
        $total = self::Length($in);
        $out = fopen($part, 'wb');
        $done = 0;
        $last = 0.0;
        while (!feof($in))
        {
            $chunk = fread($in, 256 * 1024);
            if ($chunk === false)
                break;
            fwrite($out, $chunk);
            $done += strlen($chunk);
            if ($done > $max)
                break;
            if ($progress && microtime(true) - $last > 0.25)
            {
                $progress($done, $total);
                $last = microtime(true);
            }
        }
        $timedOut = stream_get_meta_data($in)['timed_out'] ?? false;
        fclose($in);
        fclose($out);
        if ($done > $max || $timedOut || ($total > 0 && $done !== $total))
        {
            @unlink($part);
            throw new \RuntimeException($done > $max ? 'The download is too big.' : 'The download was cut short: try again.');
        }
        $progress && $progress($done, $total ?: $done);
        rename($part, $to);
    }

    private static function Context(int $timeout)
    {
        return stream_context_create(['http' => [
            'timeout' => $timeout,
            'follow_location' => 1,
            'max_redirects' => 8,
            'header' => 'User-Agent: ' . self::USER_AGENT . "\r\n",
            'ignore_errors' => true,
        ]]);
    }

    /** The last response's status (after redirects). */
    private static function Status($stream): int
    {
        $status = 0;
        foreach (stream_get_meta_data($stream)['wrapper_data'] ?? [] as $h)
            if (is_string($h) && preg_match('~^HTTP/\S+ (\d{3})~', $h, $m))
                $status = (int)$m[1];
        return $status;
    }

    private static function Length($stream): int
    {
        $len = 0;
        foreach (stream_get_meta_data($stream)['wrapper_data'] ?? [] as $h)
            if (is_string($h) && preg_match('~^HTTP/~', $h))
                $len = 0; // a new response (a redirect's target)
            elseif (is_string($h) && preg_match('~^Content-Length:\s*(\d+)~i', $h, $m))
                $len = (int)$m[1];
        return $len;
    }

    public static function Host(string $url): string
    {
        return (string)(parse_url($url, PHP_URL_HOST) ?: $url);
    }
}
