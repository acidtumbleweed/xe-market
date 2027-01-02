<?php

namespace XeMarket;

/**
 * What xe-market does with apps. Every install is checked before anything of it runs:
 *
 *   1. the listing names the publisher's Ed25519 keys (main + backup), and at least one of the keys pinned for this
 *      app id is among them (none = "key changed", refused until you trust the listing's keys: Trust());
 *   2. the .sig is downloaded; the file is downloaded and its sha256 must match the signature (and the listing's
 *      sha256, when it gives one), and the signature must verify. The signing key must be trusted: pinned, or vouched
 *      for by a pinned key (an endorsement in the .sig: a backup key vouching for a new main key); on a first
 *      install, listed (or vouched for by a listed key) — see Accepts();
 *   3. the file must be a phpxe-desktop app whose phpxe-desktop.json has the listed id, and not be older than what's
 *      installed;
 *   4. only then `<file> --install` (phpxe-desktop's own install: the command, the menu entry, the icon).
 *
 * Uninstall = `<installed file> --uninstall` (--purge also removes the app's data). Settings: `keys` (id => pinned
 * keys), `from` (id => where it came from). Progress of a running install is in <cache>/progress/<id>.json.
 */
final class Apps
{
    /**
     * Apps that come with phpxe-desktop (its install.sh puts them there): updated here like any app, never uninstalled
     * from here (`phpxe-desktop`'s own --uninstall of the app still works in a terminal).
     */
    public const SYSTEM = ['com.acidtumbleweed.xemarket', 'com.acidtumbleweed.xecontrol', 'com.acidtumbleweed.xewidget'];

    public function __construct(
        private Market $market,
        private Installed $installed,
        private Settings $settings,
        private string $cacheDir,
        private string $selfId = 'com.acidtumbleweed.xemarket',
        private ?Needs $needs = null,
    ) {
    }

    /** What apps need and how to get it (requires): see Needs. */
    public function Needs(): Needs
    {
        return $this->needs ??= new Needs($this->market, $this->installed, new Command());
    }

    /** Every listed app with what's on this computer, plus installed apps no source lists. */
    public function View(bool $fresh = false): array
    {
        $sources = $this->market->ReadAll($fresh);
        $here = $this->installed->All();
        $listed = $this->AdoptKinds($this->market->Apps(false, $sources), $here, $sources);
        $arch = Market::Arch();
        $apps = [];
        foreach ($listed as $id => $a)
            $apps[] = $this->Describe($a, $here[$id] ?? null, $arch);
        foreach ($here as $id => $i)
            if (!isset($listed[$id]))
                $apps[] = $this->Describe(null, $i, $arch);
        return [
            'arch' => $arch,
            'system' => str_ends_with($arch, '-windows') ? 'windows' : 'linux',
            'apps' => $apps,
            'sources' => array_map(fn($s) => array_diff_key($s, ['apps' => 1]) + ['count' => count($s['apps'])], $sources),
            'defaultSources' => $this->market->Sources() === Market::DEFAULT_SOURCES,
        ];
    }

    /**
     * An installed file of a kind the person never chose here (installed by hand, or before kinds could be chosen)
     * counts as their choice when its listing offers that kind: updates then follow the kind they have, instead of
     * standing as a switch to the listing's default that nobody asked for. Returns the listings as the choices stand.
     */
    private function AdoptKinds(array $listed, array $here, ?array $sources = null): array
    {
        $adopted = false;
        foreach ($here as $id => $i)
        {
            $a = $listed[$id] ?? null;
            if ($a === null || !$i['present'] || $this->market->Chosen($id) !== null)
                continue;
            $kind = Payload::Build($i['file']);
            if ($kind !== null && $kind !== $a['build'] && isset($a['builds'][$kind]))
            {
                $this->market->Choose($id, $kind);
                $adopted = true;
            }
        }
        return $adopted ? $this->market->Apps(false, $sources) : $listed;
    }

    private function Describe(?array $a, ?array $i, string $arch): array
    {
        $id = $a['id'] ?? $i['id'];
        $pinned = $this->Pinned($id);
        $state = 'available';
        $why = '';
        if ($a !== null)
        {
            if (!$a['keys'])
                [$state, $why] = ['unsigned', 'Its publisher hasn\'t signed it, so xe-market won\'t install it.'];
            elseif (!isset($a['downloads'][$arch]))
                [$state, $why] = ['unavailable', "There's no build for this computer ($arch)."];
            elseif ($pinned && !array_intersect($pinned, $a['keys']))
                [$state, $why] = ['key_changed', 'None of the publisher keys it lists now is one it was installed with. Only trust them if the publisher said they changed their keys.'];
        }
        return [
            'id' => $id,
            'name' => $a['name'] ?? $i['name'],
            'summary' => $a['summary'] ?? '',
            'description' => $a['description'] ?? ($i['description'] ?? ''),
            'publisher' => $a['publisher'] ?? '',
            'homepage' => $a['homepage'] ?? '',
            'repository' => $a['repository'] ?? '',
            'license' => $a['license'] ?? '',
            'categories' => $a['categories'] ?? [],
            'kind' => $i['kind'] ?? ($a['kind'] ?? 'window'),
            'version' => $a['version'] ?? '',
            'size' => $a['downloads'][$arch]['size'] ?? 0,
            // The systems it has a build for (the store's "Works on" filter), and whether this computer is one.
            'systems' => $a === null ? [] : Market::Systems($a['downloads'] ?? []),
            'forThis' => $a === null || isset($a['downloads'][$arch]),
            // The kind of file it installs (Market::BUILDS) and the ones its listing offers for this computer.
            'build' => $a['build'] ?? null,
            'defaultBuild' => $a['defaultBuild'] ?? null,
            'builds' => $a === null ? [] : array_map(fn($k) => ['kind' => $k, 'size' => $a['builds'][$k][$arch]['size'] ?? 0],
                array_values(array_filter(array_keys($a['builds'] ?? []), fn($k) => isset($a['builds'][$k][$arch])))),
            'keys' => $a['keys'] ?? [],
            'pinned' => $pinned,
            'source' => $a['source'] ?? '',
            'listed' => $a !== null,
            'state' => $state,
            'why' => $why,
            'icon' => $i !== null && $i['icon'] !== '' || ($a['icon'] ?? '') !== '',
            // Captions only: the pictures come through /screenshot?id=&n= (the page loads nothing from elsewhere).
            'screenshots' => array_column($a['screenshots'] ?? [], 'caption'),
            'self' => $id === $this->selfId,
            'builtin' => in_array($id, self::SYSTEM, true),
            'installed' => $i === null ? null : [
                'version' => $i['version'],
                'system' => $i['system'],
                'file' => $i['file'],
                'present' => $i['present'],
                'kind' => $i['kind'],
                'command' => $i['command'],
                'build' => $i['present'] ? Payload::Build($i['file']) : null,
                'fromMarket' => $this->settings->GetIn('from', $id) !== null,
            ],
            'held' => $i !== null ? $this->Held($id) : null,
            'update' => $a !== null && $i !== null && $a['version'] !== '' && $i['version'] !== '' && $this->Held($id) === null
                && Range::Compare($a['version'], $i['version']) > 0 && !$this->Blocks($id, $a['version']),
            // A newer version some installed app can't use (it needs an older one): shown, not offered as the update.
            'blocked' => $a !== null && $i !== null && $a['version'] !== '' && Range::Compare($a['version'], $i['version']) > 0
                ? $this->Blocks($id, $a['version']) : [],
            'requires' => $a['requires'] ?? ($i !== null ? $this->installed->Requires($i) : []),
            'neededBy' => $i !== null ? array_column($this->installed->NeededBy($id, $id), 'name') : [],
            'changes' => $a['changes'] ?? '',
        ];
    }

    /**
     * Installs (or updates) a listed app. Returns ['name', 'version', 'file', 'out']. Throws with the reason; nothing
     * of the app runs unless every check passed. It doesn't fetch what the app needs: InstallWithNeeds() does, and
     * this refuses (NeedsException 'unmet') when the downloaded app needs something that isn't here. $hold = keep it at
     * this version (default: when a $version was chosen).
     */
    public function Install(string $id, bool $allowOlder = false, ?string $version = null, ?bool $hold = null): array
    {
        $a = $this->market->Apps()[$id] ?? null;
        if ($a === null)
            throw new \RuntimeException('No source lists that app.');
        $arch = Market::Arch();
        $d = $a['downloads'][$arch] ?? null;
        if ($version !== null)
        {
            // A chosen version (going back to an older one): the same checks, its own files, and it stays held there.
            $v = null;
            foreach ($this->market->Versions($a)['versions'] as $x)
                if ($x['version'] === $version)
                    $v = $x;
            if ($v === null)
                throw new \RuntimeException("{$a['name']} $version isn't one of its versions.");
            if (!$v['signed'])
                throw new \RuntimeException("{$a['name']} $version wasn't signed by its publisher, so it can't be installed from here.");
            $d = $v['downloads'][$arch] ?? null;
            $allowOlder = true;
        }
        if (!$a['keys'])
            throw new \RuntimeException("{$a['name']} isn't signed by its publisher, so it can't be installed from here.");
        if ($d === null)
            throw new \RuntimeException("{$a['name']} has no build for this computer ($arch)" . ($version !== null ? " in version $version." : '.'));
        $pinned = $this->Pinned($id);
        if ($pinned && !array_intersect($pinned, $a['keys']))
            throw new \RuntimeException("{$a['name']}'s publisher keys have changed since you installed it. Trust the new keys first, if you're sure.");

        $dir = $this->cacheDir . '/downloads';
        @mkdir($dir, 0700, true);
        // Windows runs a program by its .exe name.
        $file = $dir . '/' . preg_replace('~[^A-Za-z0-9._\-]~', '_', $id) . (\Phpxe\Desktop\Places::IsWindows() ? '.exe' : '');
        try
        {
            $this->Progress($id, 'signature');
            $sigText = Http::Get($d['sig'], Signature::MAX_BYTES);
            if ($sigText === null)
                throw new \RuntimeException('Its signature couldn\'t be downloaded (' . Http::Host($d['sig']) . ').');
            $sig = Signature::Parse($sigText);
            $this->Accepts($a['keys'], $pinned, [$sig['key'], ...array_column($sig['endorsements'], 0)]); // before the download
            if ($d['sha256'] !== '' && !hash_equals($d['sha256'], $sig['sha256']))
                throw new \RuntimeException('The listing and the signature disagree about the file: the listing may be out of date.');

            $this->Progress($id, 'download', 0, $d['size']);
            Http::Download($d['url'], $file, fn($done, $total) => $this->Progress($id, 'download', $done, $total));

            $this->Progress($id, 'checking');
            $checked = Signature::Check($sigText, hash_file('sha256', $file));
            $this->Accepts($a['keys'], $pinned, $checked['vouched']); // now with only the endorsements that verify
            $m = Payload::Manifest($file);
            if ($m['id'] !== $id)
                throw new \RuntimeException("The download is a different app ({$m['id']}), not $id.");
            if ($version !== null && $m['version'] !== $version)
                throw new \RuntimeException("The download is version {$m['version']}, not $version.");
            if ($a['packed'] && !Payload::Packed($file))
                throw new \RuntimeException("{$a['source']} only lists apps whose code is packed (build.protect \"pack\"), and this download isn't.");
            $here = $this->installed->Find($id);
            if ($here !== null && $here['system'])
                throw new \RuntimeException("{$a['name']} is installed for everyone: update it as an administrator (sudo <file> --install --system).");
            if ($here !== null && !$allowOlder && $here['version'] !== '' && version_compare($m['version'], $here['version'], '<'))
                throw new \RuntimeException("The download ({$m['version']}) is older than what's installed ({$here['version']}).");
            // Apps that need this one must still have what they need afterwards.
            foreach ($this->installed->NeededBy($id, $id) as $d)
                if (!Range::Allows($m['version'], $d['range']))
                    throw new \RuntimeException("{$d['name']} needs {$a['name']} {$d['range']}, and the download is {$m['version']}: choose a version that fits under Versions.");
            // What the file itself says it needs (the listing may not have said, or said less).
            $unmet = $this->Needs()->Unmet(Market::Requires($m['requires'] ?? null, $id));
            if ($unmet)
                throw new NeedsException("{$a['name']} {$m['version']} needs " . self::NeedList($unmet) . '.', 'unmet',
                    ['requires' => Market::Requires($m['requires'] ?? null, $id), 'unmet' => $unmet]);

            chmod($file, 0755);
            $this->Progress($id, 'installing');
            // A console app's own options all start with --phpxe- (every other argument is the app's).
            $console = ($m['kind'] ?? 'window') === 'console';
            $r = Proc::Run([$file, $console ? '--phpxe-install' : '--install']);
            if ($r['code'] !== 0)
                throw new \RuntimeException('Its install didn\'t finish: ' . ($r['out'] ?: "exit code {$r['code']}"));
            $now = $this->installed->Find($id);
            if ($now === null)
                throw new \RuntimeException('It said it installed, but it isn\'t in the installed apps.');

            $this->settings->SetIn('keys', $id, self::NextPinned($pinned, $a['keys'], $checked));
            $this->settings->SetIn('from', $id, ['source' => $a['sourceUrl'], 'sha256' => $sig['sha256'], 'version' => $m['version'], 'build' => Payload::Build($file) ?? $a['build'], 'at' => gmdate('Y-m-d H:i:s')]);
            $this->settings->SetIn('held', $id, ($hold ?? $version !== null) ? $m['version'] : null);
            $this->Progress($id, 'done');
            return ['name' => (string)($m['name'] ?? $a['name']), 'version' => $m['version'], 'file' => $now['file'], 'out' => $r['out'], 'self' => $id === $this->selfId,
                'kind' => $now['kind'], 'command' => $now['command']];
        }
        catch (\Throwable $e)
        {
            $this->Progress($id, 'failed', 0, 0, $e->getMessage());
            throw $e;
        }
        finally
        {
            @unlink($file);
            @unlink($file . '.part');
        }
    }

    /**
     * Installs $id after what it needs (Needs::Plan: the phpxe-desktop command updated, needed apps installed or moved to
     * a version every app needing them can use), each through every check of Install(). Refuses before anything when
     * the plan has problems. When the downloaded app turns out to need more than its listing said, that is fetched and
     * it's installed again (once). Returns Install()'s answer + 'fetched' => [[name, version]].
     */
    public function InstallWithNeeds(string $id, bool $allowOlder = false, ?string $version = null): array
    {
        $fetched = [];
        $requires = null;
        for ($try = 0; ; $try++)
        {
            $plan = $this->Needs()->Plan($id, $version, $requires);
            if ($plan['problems'])
                throw new \RuntimeException(implode(' ', $plan['problems']));
            foreach ($plan['steps'] as $step)
                $fetched[] = $this->Fetch($step, $id);
            try
            {
                return $this->Install($id, $allowOlder, $version) + ['fetched' => $fetched];
            }
            catch (NeedsException $e)
            {
                if ($e->kind !== 'unmet' || $try > 0)
                    throw $e;
                $requires = $e->details['requires'];
            }
        }
    }

    /** Carries out one step of a plan. Returns [name, version]. */
    private function Fetch(array $step, string $for): array
    {
        $this->Progress($for, 'needs', 0, 0, "{$step['name']} " . ($step['to'] === 'newest' ? '' : $step['to']));
        if ($step['what'] === 'command' && $step['action'] === 'keep')
            return ['phpxe-desktop ' . $step['to'] . ' (kept beside ' . ($step['have'] ?? 'it') . ')', $this->Needs()->Command()->Keep($step['to'])];
        if ($step['what'] === 'command')
        {
            $v = $this->Needs()->Command()->Update($step['to'] === 'newest' ? null : $step['to']);
            // Its newest release has to fit what this app and the installed ones need.
            $ranges = array_filter(array_map('trim', explode(',', $step['need'])));
            foreach ($this->installed->NeededBy(Market::COMMAND, $for) as $d)
                $ranges[] = $d['range'];
            if (!Range::AllowsAll($v, $ranges))
                throw new \RuntimeException("phpxe-desktop is $v now, which doesn't fit " . implode(', ', array_unique($ranges)) . ': choose its version with phpxe-desktop update --version.');
            return ['phpxe-desktop', $v];
        }
        $a = $this->market->Apps()[$step['id']];
        $listed = $step['to'] === $a['version'];
        // A needed app put at an older version than its newest stays there (held) until nothing needs that.
        $r = $this->Install($step['id'], true, $listed ? null : $step['to'], !$listed);
        return [$r['name'], $r['version']];
    }

    /** Installed apps that can't use $id at $version: their names. */
    public function Blocks(string $id, string $version): array
    {
        $out = [];
        foreach ($this->installed->NeededBy($id, $id) as $d)
            if (!Range::Allows($version, $d['range']))
                $out[] = "{$d['name']} ({$d['range']})";
        return $out;
    }

    /** "phpxe-desktop >=0.5.7 (0.5.6 here), xe-agent ^0.2 (not installed)" */
    public static function NeedList(array $unmet): string
    {
        $parts = [];
        foreach ($unmet as $name => $u)
            $parts[] = "$name {$u['need']} (" . ($u['have'] === null ? 'not installed' : "{$u['have']} here") . ')';
        return implode(', ', $parts);
    }

    /** The version an app was rolled back to and is kept at (no updates offered), or null. */
    public function Held(string $id): ?string
    {
        $v = $this->settings->GetIn('held', $id);
        return is_string($v) && $v !== '' ? $v : null;
    }

    /** Lets a held app take updates again. */
    public function Release(string $id): void
    {
        $this->settings->SetIn('held', $id, null);
    }

    /** A listed app's versions for the page: each with whether it's the one installed. */
    /**
     * Download sizes for this computer of listed apps whose listing gives none: the listed version's file in its
     * GitHub release (Market::Versions, cached FRESH). id => bytes; an app GitHub won't tell about is left out.
     */
    public function Sizes(): array
    {
        $arch = Market::Arch();
        $out = [];
        foreach ($this->market->Apps() as $id => $a)
        {
            if (($a['downloads'][$arch]['size'] ?? 0) > 0 || !isset($a['downloads'][$arch]))
                continue;
            $versions = $this->market->Versions($a)['versions'];
            $v = null;
            foreach ($versions as $x)
                if ($a['version'] !== '' ? $x['version'] === $a['version'] : empty($x['prerelease']))
                {
                    $v = $x;
                    break;
                }
            if (($size = $v['downloads'][$arch]['size'] ?? 0) > 0)
                $out[$id] = $size;
        }
        return $out;
    }

    public function Versions(string $id, bool $fresh = false): array
    {
        $a = $this->market->Apps()[$id] ?? null;
        if ($a === null)
            throw new \RuntimeException('No source lists that app.');
        $r = $this->market->Versions($a, $fresh);
        $here = $this->installed->Find($id)['version'] ?? null;
        $arch = Market::Arch();
        $r['versions'] = array_map(fn($v) => [
            'version' => $v['version'], 'published' => $v['published'], 'prerelease' => $v['prerelease'], 'signed' => $v['signed'],
            'here' => $v['version'] === $here, 'forThis' => isset($v['downloads'][$arch]), 'size' => $v['downloads'][$arch]['size'] ?? 0,
            'changes' => $v['changes'] ?? '', 'requires' => $v['requires'] ?? null, 'blocked' => $this->Blocks($id, $v['version']),
        ], $r['versions']);
        $r['held'] = $this->Held($id);
        return $r;
    }

    /** Takes an installed app away (its data too with $purge). Returns what it said. */
    public function Uninstall(string $id, bool $purge = false, bool $evenIfNeeded = false): string
    {
        $i = $this->installed->Find($id);
        if ($i === null)
            throw new \RuntimeException('That app isn\'t installed.');
        // Apps that need it would stop working: the page asks first ($evenIfNeeded).
        if (!$evenIfNeeded && ($by = $this->installed->NeededBy($id, $id)))
            throw new NeedsException(implode(', ', array_column($by, 'name')) . (count($by) > 1 ? ' need ' : ' needs ') . "{$i['name']}: remove it anyway?", 'needed', $by);
        if (in_array($id, self::SYSTEM, true))
            throw new \RuntimeException('It comes with phpxe-desktop, so it stays: xe-market keeps it up to date.');
        if ($i['system'])
            throw new \RuntimeException("It's installed for everyone: remove it as an administrator: sudo {$i['file']} " . ($i['kind'] === 'console' ? '--phpxe-uninstall' : '--uninstall'));
        if ($i['present'])
        {
            $flags = $i['kind'] === 'console' ? ['--phpxe-uninstall', '--phpxe-purge'] : ['--uninstall', '--purge'];
            $r = Proc::Run(array_merge([$i['file'], $flags[0]], $purge ? [$flags[1]] : []));
            if ($r['code'] !== 0)
                throw new \RuntimeException('It didn\'t uninstall: ' . ($r['out'] ?: "exit code {$r['code']}"));
            $out = $r['out'];
        }
        else
        {
            // Its file is gone, so it can't uninstall itself: remove what its install recorded.
            foreach ($i['files'] as $f)
                if (is_file($f) || is_link($f))
                    @unlink($f);
            $base = dirname($i['file']);
            foreach (glob($base . '/{,.}*', GLOB_BRACE) ?: [] as $f)
                if (is_file($f))
                    @unlink($f);
            @rmdir($base);
            $out = 'Its file was missing, so xe-market removed what its install had added.';
        }
        $this->settings->SetIn('from', $id, null);
        $this->settings->SetIn('held', $id, null);
        return $out;
    }

    public function Open(string $id): void
    {
        $i = $this->installed->Find($id);
        if ($i === null || !$i['present'])
            throw new \RuntimeException('That app isn\'t installed.');
        if ($i['kind'] === 'console')
            throw new \RuntimeException("{$i['name']} is a command-line app: run `{$i['command']}` in a terminal.");
        if (!Proc::Start($i['file']))
            throw new \RuntimeException('It couldn\'t be started.');
    }

    /** The keys pinned for an app (an older single key reads as a list of one). */
    public function Pinned(string $id): array
    {
        $p = $this->settings->GetIn('keys', $id, []);
        return array_values(array_filter(is_array($p) ? $p : [$p], fn($k) => is_string($k) && Signature::ValidKey($k)));
    }

    /**
     * Throws unless a file signed by the first of $vouched (endorsed by the rest) can be trusted: some key of
     * $vouched is pinned, or (first install: nothing pinned) is listed.
     */
    public function Accepts(array $listed, array $pinned, array $vouched): void
    {
        if ($pinned)
        {
            if (!array_intersect($vouched, $pinned))
                throw new \RuntimeException('It\'s signed by a key you haven\'t trusted for this app, and none you have vouches for it.');
            if (!array_intersect($vouched, $listed))
                throw new \RuntimeException('It\'s signed by a key its listing doesn\'t name: the listing may be out of date.');
            return;
        }
        if (!array_intersect($vouched, $listed))
            throw new \RuntimeException('It\'s signed by a key its listing doesn\'t name.');
    }

    /**
     * The keys to pin after an install. First install: the listed keys (+ the signer). Signed by a pinned key: those,
     * plus the signer. A new key a pinned one vouched for (the publisher replaced their main key): the pinned keys
     * the listing still names, the one that vouched, and the new key, so a dropped (lost or leaked) key goes.
     */
    public static function NextPinned(array $pinned, array $listed, array $sig): array
    {
        $signer = $sig['key'];
        if (!$pinned)
            $next = [...$listed, $signer];
        elseif (in_array($signer, $pinned, true))
            $next = $pinned;
        else
            $next = [...array_intersect($pinned, $listed), ...array_intersect($sig['vouched'], $pinned), $signer];
        return array_slice(array_values(array_unique($next)), 0, 8);
    }

    /** Trusts the keys the listing names now (after a publisher changed theirs without a pinned key vouching). */
    public function Trust(string $id): void
    {
        $a = $this->market->Apps()[$id] ?? null;
        if ($a === null || !$a['keys'])
            throw new \RuntimeException('No source lists keys for that app.');
        $this->settings->SetIn('keys', $id, $a['keys']);
    }

    /**
     * For installed, listed apps without a version in their listing: asks each one's signature (small) whether the
     * file it signs is the one installed. id => true (a new one is out) | false.
     */
    /** id => why, for the installed apps the last CheckUpdates() couldn't judge (a signature it couldn't read or trust). */
    public array $unchecked = [];

    public function CheckUpdates(): array
    {
        $out = [];
        $this->unchecked = [];
        $here = $this->installed->All();
        $listed = $this->AdoptKinds($this->market->Apps(), $here);
        $arch = Market::Arch();
        foreach ($here as $id => $i)
        {
            $a = $listed[$id] ?? null;
            $d = $a['downloads'][$arch] ?? null;
            if ($a === null || $d === null || !$a['keys'] || !$i['present'] || $this->Held($id) !== null)
                continue;
            if ($a['version'] !== '' && $i['version'] !== '')
            {
                $out[$id] = Range::Compare($a['version'], $i['version']) > 0 && !$this->Blocks($id, $a['version']);
                continue;
            }
            // Another kind of file than the one chosen (Market::BUILDS): that's a switch the person starts, not an update.
            if (($kind = Payload::Build($i['file'])) !== null && $kind !== $a['build'] && isset($a['builds'][$kind]))
                continue;
            $sigText = Http::Get($d['sig'], Signature::MAX_BYTES);
            if ($sigText === null)
            {
                $this->unchecked[$id] = 'its signature couldn\'t be read from ' . Http::Host($d['sig']) . ': ' . Http::$lastError;
                continue;
            }
            try
            {
                $sig = Signature::Parse($sigText);
            }
            catch (\RuntimeException $e)
            {
                $this->unchecked[$id] = 'its signature couldn\'t be read: ' . $e->getMessage();
                continue;
            }
            $trusted = $this->Pinned($id) ?: $a['keys'];
            if (!array_intersect(Signature::Vouched($sig), $trusted))
            {
                $this->unchecked[$id] = 'its latest file is signed by a key its listing doesn\'t name';
                continue;
            }
            $out[$id] = !hash_equals($sig['sha256'], $this->FileHash($i['file']));
        }
        return $out;
    }

    private function FileHash(string $file): string
    {
        $key = $file . '|' . @filesize($file) . '|' . @filemtime($file);
        $cache = $this->cacheDir . '/hashes.json';
        $known = json_decode((string)@file_get_contents($cache), true) ?: [];
        if (!isset($known[$key]))
        {
            $known[$key] = (string)@hash_file('sha256', $file);
            @file_put_contents($cache, json_encode(array_slice($known, -50, null, true)));
        }
        return $known[$key];
    }

    public function Progress(string $id, string $stage, int $done = 0, int $total = 0, string $error = ''): void
    {
        @mkdir($this->cacheDir . '/progress', 0775, true);
        @file_put_contents($this->ProgressFile($id), json_encode(['stage' => $stage, 'done' => $done, 'total' => $total, 'error' => $error, 'at' => time()]));
    }

    public function ReadProgress(string $id): ?array
    {
        $p = json_decode((string)@file_get_contents($this->ProgressFile($id)), true);
        return is_array($p) ? $p : null;
    }

    private function ProgressFile(string $id): string
    {
        return $this->cacheDir . '/progress/' . sha1($id) . '.json';
    }

    /** An icon file to show for an app: its installed icon, else the listing's (fetched once, PNG/JPEG/WebP only). */
    public function Icon(string $id): ?array
    {
        $i = $this->installed->Find($id);
        if ($i !== null && $i['icon'] !== '')
            return ['file' => $i['icon'], 'type' => str_ends_with($i['icon'], '.ico') ? 'image/x-icon' : 'image/png'];
        $a = $this->market->Apps()[$id] ?? null;
        return $a === null || $a['icon'] === '' ? null : $this->Image($a['icon'], 'icons', 1_000_000);
    }

    /** The listing's $n-th screenshot (fetched once, PNG/JPEG/WebP only, at most SCREENSHOT_BYTES). */
    public function Screenshot(string $id, int $n): ?array
    {
        $url = $this->market->Apps()[$id]['screenshots'][$n]['url'] ?? '';
        return $url === '' ? null : $this->Image($url, 'screenshots', self::SCREENSHOT_BYTES);
    }

    public const SCREENSHOT_BYTES = 6_000_000;

    /** A picture from a listing, kept in <cache>/<folder>; one that couldn't be had isn't asked for again for a while. */
    private function Image(string $url, string $folder, int $max): ?array
    {
        $file = $this->cacheDir . "/$folder/" . sha1($url);
        if (!is_file($file))
        {
            // Each try can wait for a timeout.
            if (time() - (int)@filemtime("$file.miss") < Market::FRESH)
                return null;
            @mkdir(dirname($file), 0775, true);
            $body = Http::Get($url, $max, $folder === 'icons' ? 8 : 20);
            if ($body === null || strlen($body) > $max || self::ImageType($body) === null)
            {
                @touch("$file.miss");
                return null;
            }
            file_put_contents("$file.tmp", $body);
            rename("$file.tmp", $file);
        }
        $type = self::ImageType((string)file_get_contents($file, false, null, 0, 16));
        return $type === null ? null : ['file' => $file, 'type' => $type];
    }

    public static function ImageType(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => 'image/png',
            str_starts_with($bytes, "\xff\xd8\xff") => 'image/jpeg',
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
    }
}
