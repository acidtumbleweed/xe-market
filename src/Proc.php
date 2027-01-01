<?php

namespace XeMarket;

/** Runs app files: always an argv list, never a shell, with the user's own environment (not the launcher's). */
final class Proc
{
    /** The empty file a process's input or output can go to (/dev/null; NUL on Windows). */
    private static function Null(): string
    {
        return \Phpxe\Desktop\Places::Null();
    }

    /** Tests replace this: fn(array $argv): array ['code', 'out']. */
    public static ?\Closure $runner = null;

    /** The environment for another app: the launcher's PHPXE_* and our bundled PHP's settings left out. */
    public static function Env(): array
    {
        $env = [];
        foreach (getenv() as $k => $v)
            if (!str_starts_with((string)$k, 'PHPXE_'))
                $env[$k] = $v;
        $rt = dirname(PHP_BINARY, 2);
        if (is_file("$rt/runtime.json"))
        {
            if (($env['PHP_INI_SCAN_DIR'] ?? null) === '')
                unset($env['PHP_INI_SCAN_DIR']);
            if (isset($env['LD_LIBRARY_PATH']))
            {
                $libs = array_filter(explode(':', $env['LD_LIBRARY_PATH']), fn($d) => $d !== '' && !str_starts_with($d, "$rt/"));
                if ($libs)
                    $env['LD_LIBRARY_PATH'] = implode(':', $libs);
                else
                    unset($env['LD_LIBRARY_PATH']);
            }
        }
        return $env;
    }

    /** Runs $argv to the end (at most $timeout seconds). ['code', 'out'] (stdout and stderr together). */
    public static function Run(array $argv, int $timeout = 300): array
    {
        if (self::$runner)
            return (self::$runner)($argv);
        $p = proc_open($argv, [0 => ['file', self::Null(), 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, self::Env());
        if (!is_resource($p))
            return ['code' => 127, 'out' => 'It couldn\'t be started.'];
        // Windows can't select() on a pipe: PHP's reads there wait for data on their own, a while at most.
        $select = !\Phpxe\Desktop\Places::IsWindows();
        if ($select)
            stream_set_blocking($pipes[1], false);
        $out = '';
        $until = time() + $timeout;
        while (true)
        {
            $read = [$pipes[1]];
            $w = $e = null;
            if (!$select || @stream_select($read, $w, $e, 1) > 0)
            {
                $chunk = fread($pipes[1], 65536);
                if (($chunk === '' || $chunk === false) && feof($pipes[1]))
                    break;
                $out .= (string)$chunk;
            }
            elseif (!proc_get_status($p)['running'])
            {
                $out .= (string)stream_get_contents($pipes[1]);
                break;
            }
            if (time() > $until)
            {
                proc_terminate($p);
                $out .= "\n(stopped: it took too long)";
                break;
            }
        }
        fclose($pipes[1]);
        $status = proc_get_status($p);
        $code = proc_close($p);
        if ($code === -1 && !$status['running'])
            $code = $status['exitcode'];
        return ['code' => $code, 'out' => trim(substr($out, -20000))];
    }

    /** Starts an app on its own (it outlives xe-market). */
    public static function Start(string $file): bool
    {
        if (self::$runner)
            return (self::$runner)(['start', $file])['code'] === 0;
        // Inside the app the launcher starts it (Desktop::Start): the program gets the computer's own environment and,
        // on Windows, isn't taken down with xe-market (a program PHP starts itself there is).
        if (\Phpxe\Desktop\Desktop::IsDesktop())
        {
            try
            {
                return \Phpxe\Desktop\Desktop::Start($file) > 0;
            }
            catch (\Phpxe\Desktop\DesktopException)
            {
                return false;
            }
        }
        $null = ['file', self::Null(), 'r+'];
        $argv = is_executable('/usr/bin/setsid') || is_executable('/bin/setsid') ? ['setsid', '-f', $file] : [$file];
        $p = @proc_open($argv, [0 => $null, 1 => ['file', self::Null(), 'w'], 2 => ['file', self::Null(), 'w']], $pipes, null, self::Env());
        if (!is_resource($p))
            return false;
        if ($argv[0] === 'setsid')
            proc_close($p);
        return true;
    }
}
