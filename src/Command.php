<?php

namespace XeMarket;

/**
 * The installed `phpxe-desktop` command (what apps' `requires["phpxe-desktop"]` is about): where it is, its version,
 * and updating it with its own `update` (which downloads a release and checks it). Never a shell.
 */
final class Command
{
    /** Tests set these instead of finding and asking the real command. */
    public static ?string $path = null;
    public static ?string $version = null;

    private ?string $known = null;

    /** The command the shell would find, else the usual install places, or null. */
    public function Path(): ?string
    {
        if (self::$path !== null)
            return self::$path === '' ? null : self::$path;
        $home = rtrim((string)getenv('HOME'), '/');
        $dirs = [...explode(':', (string)getenv('PATH')), "$home/.local/bin", '/usr/local/bin'];
        foreach ($dirs as $d)
            if ($d !== '' && is_file($f = rtrim($d, '/') . '/' . Market::COMMAND) && is_executable($f))
                return $f;
        return null;
    }

    /** Its version ("0.5.7"), or null when it isn't installed or doesn't answer. */
    public function Version(): ?string
    {
        if (self::$version !== null)
            return self::$version === '' ? null : self::$version;
        if ($this->known !== null)
            return $this->known;
        $exe = $this->Path();
        if ($exe === null)
            return null;
        $r = Proc::Run([$exe, '--version'], 20);
        return $this->known = preg_match('~^phpxe-desktop\s+([0-9][0-9A-Za-z.\-+]*)~', trim($r['out']), $m) ? $m[1] : null;
    }

    /**
     * Updates it to the newest release, or to $version ("0.5.7"). Returns the version it has afterwards. Throws with
     * what it said when that didn't work.
     */
    public function Update(?string $version = null): string
    {
        $exe = $this->Path() ?? throw new \RuntimeException('phpxe-desktop isn\'t installed, so it can\'t be updated from here: install it first (its install.sh).');
        if ($version !== null && !Market::ValidVersion($version))
            throw new \RuntimeException("\"$version\" isn't a version.");
        $r = Proc::Run($version === null ? [$exe, 'update'] : [$exe, 'update', '--version', "v$version"], 600);
        if ($r['code'] !== 0)
            throw new \RuntimeException('phpxe-desktop didn\'t update: ' . ($r['out'] ?: "exit code {$r['code']}"));
        $this->known = null;
        return $this->Version() ?? throw new \RuntimeException('phpxe-desktop updated, but it doesn\'t say its version now.');
    }
}
