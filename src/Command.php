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

    /** Tests set these: the kept versions' folder, and the command's releases (versions) instead of asking GitHub. */
    public static ?string $store = null;
    public static ?array $releases = null;

    /** Where phpxe-desktop's releases are. */
    public const REPO = 'acidtumbleweed/phpxe-desktop';

    private ?string $known = null;
    private ?array $released = null;

    /** Where versions of the command are kept side by side (phpxe-desktop's requires::versions_dir). */
    public function Store(): string
    {
        if (self::$store !== null)
            return self::$store;
        $data = getenv('XDG_DATA_HOME') ?: rtrim((string)getenv('HOME'), '/') . '/.local/share';
        return rtrim($data, '/') . '/phpxe-desktop/versions';
    }

    /** The kept versions: version => file, newest first. */
    public function Kept(): array
    {
        $out = [];
        foreach (glob($this->Store() . '/*/' . Market::COMMAND) ?: [] as $f)
            if (Market::ValidVersion($v = basename(dirname($f))) && is_executable($f))
                $out[$v] = $f;
        uksort($out, fn($a, $b) => Range::Compare($b, $a));
        return $out;
    }

    /** The version that serves an app needing $range: the shared one if it fits, else the newest kept one that does. */
    public function Serving(string $range): ?string
    {
        $v = $this->Version();
        if ($v !== null && Range::Allows($v, $range))
            return $v;
        foreach (array_keys($this->Kept()) as $k)
            if (Range::Allows($k, $range))
                return $k;
        return null;
    }

    /** Its released versions (no pre-releases), newest first; null when they can't be read. */
    public function Releases(): ?array
    {
        if (self::$releases !== null)
            return self::$releases;
        if ($this->released !== null)
            return $this->released;
        $body = Http::Get('https://api.github.com/repos/' . self::REPO . '/releases?per_page=60', 4_000_000);
        $list = $body === null ? null : json_decode($body, true);
        if (!is_array($list))
            return null;
        $out = [];
        foreach ($list as $r)
            if (is_array($r) && empty($r['prerelease']) && empty($r['draft']) && Market::ValidVersion($v = ltrim((string)($r['tag_name'] ?? ''), 'v')))
                $out[] = $v;
        usort($out, fn($a, $b) => Range::Compare($b, $a));
        return $this->released = $out;
    }

    /** Keeps $version beside the shared command (`update --version v<x> --keep`, checked like an update). */
    public function Keep(string $version): string
    {
        $exe = $this->Path() ?? throw new \RuntimeException('phpxe-desktop isn\'t installed: install it first (its install.sh).');
        if (!Market::ValidVersion($version))
            throw new \RuntimeException("\"$version\" isn't a version.");
        $r = Proc::Run([$exe, 'update', '--version', "v$version", '--keep'], 600);
        if ($r['code'] !== 0)
            throw new \RuntimeException("phpxe-desktop $version couldn't be kept: " . ($r['out'] ?: "exit code {$r['code']}"));
        return $version;
    }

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
