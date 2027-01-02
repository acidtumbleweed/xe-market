<?php

namespace XeMarket;

/**
 * Where apps are found: lists anyone can host (https:// JSON in the "xe-market" format, see market/README.md). The
 * sources are the setting `sources` (DEFAULT_SOURCES while it's unset); what each said is cached in the cache folder
 * for FRESH seconds; the default list falls back to the copy in market/apps.json when it can't be read.
 * Every entry goes through Clean(): an app is listed only with a valid id, name and at least one https download.
 */
final class Market
{
    public const DEFAULT_SOURCES = ['https://raw.githubusercontent.com/acidtumbleweed/xe-market/main/market/apps.json'];
    public const MAX_SOURCES = 12;
    public const FRESH = 3600;
    public const MAX_BYTES = 2_000_000;
    /**
     * The keys a listing's `downloads` may have: a bare architecture = Linux (as the first listings were written), an
     * architecture with its system for the others. Arch() is this computer's.
     */
    public const ARCHES = ['x86_64', 'aarch64', 'x86_64-windows', 'aarch64-windows'];
    public const MAX_KEYS = 4;
    public const MAX_VERSIONS = 30;
    public const MAX_SCREENSHOTS = 8;
    /**
     * The ways a phpxe-desktop app file carries PHP (its build.mode): bundled = inside the file, fetched = none
     * inside (the newest on the computer that fits, else one downloaded once and shared), system = this computer's.
     */
    public const BUILDS = ['bundled', 'fetched', 'system'];

    public function __construct(private Settings $settings, private string $cacheDir)
    {
    }

    /**
     * The systems a listing's `downloads` cover, for the store's filter: "linux" (a bare architecture) and/or
     * "windows" (a key ending -windows), in that order.
     * @return list<string>
     */
    public static function Systems(array $downloads): array
    {
        $found = [];
        foreach (array_keys($downloads) as $key)
            if (in_array($key, self::ARCHES, true))
                $found[str_ends_with((string)$key, '-windows') ? 'windows' : 'linux'] = true;
        return array_values(array_filter(['linux', 'windows'], fn($s) => isset($found[$s])));
    }

    /** This computer's `downloads` key: x86_64 or aarch64 on Linux, x86_64-windows or aarch64-windows on Windows. */
    public static function Arch(): string
    {
        $arch = \Phpxe\Desktop\Places::Arch();
        return \Phpxe\Desktop\Places::IsWindows() ? "$arch-windows" : $arch;
    }

    public function Sources(): array
    {
        $s = $this->settings->Get('sources');
        return is_array($s) ? array_values(array_filter($s, 'is_string')) : self::DEFAULT_SOURCES;
    }

    public function AddSource(string $url): array
    {
        $url = trim($url);
        if (!Http::Https($url))
            throw new \InvalidArgumentException('A source is the https:// address of an apps list (JSON).');
        $sources = $this->Sources();
        if (in_array($url, $sources, true))
            throw new \InvalidArgumentException('That source is already on the list.');
        if (count($sources) >= self::MAX_SOURCES)
            throw new \InvalidArgumentException('That\'s the most sources there can be (' . self::MAX_SOURCES . '): remove one first.');
        $read = $this->Read($url, true);
        if ($read['error'] !== '')
            throw new \InvalidArgumentException($read['error']);
        $sources[] = $url;
        $this->settings->Set('sources', $sources);
        return $read;
    }

    public function RemoveSource(string $url): void
    {
        $this->settings->Set('sources', array_values(array_filter($this->Sources(), fn($s) => $s !== $url)));
    }

    public function MoveSource(string $url, int $by): void
    {
        $s = $this->Sources();
        $i = array_search($url, $s, true);
        if ($i === false)
            return;
        $j = max(0, min(count($s) - 1, $i + $by));
        array_splice($s, $i, 1);
        array_splice($s, $j, 0, [$url]);
        $this->settings->Set('sources', $s);
    }

    public function ResetSources(): void
    {
        $this->settings->Set('sources', null);
    }

    public static function Bundled(): string
    {
        return dirname(__DIR__) . '/market/apps.json';
    }

    /** One source: ['url', 'name', 'description', 'homepage', 'apps', 'error', 'copy' (+ 'why' it is shown), 'at']. */
    public function Read(string $url, bool $fresh = false): array
    {
        $cache = $this->cacheDir . '/source-' . sha1($url) . '.json';
        $cached = json_decode((string)@file_get_contents($cache), true);
        if (!$fresh && is_array($cached) && time() - (int)($cached['at'] ?? 0) < self::FRESH)
            return $cached;

        $body = Http::Get($url, self::MAX_BYTES);
        $out = $body === null ? null : self::Parse($body, $url);
        if ($out === null || $out['error'] !== '')
        {
            $error = $out['error'] ?? 'It couldn\'t be reached: ' . Http::$lastError . '.';
            if (in_array($url, self::DEFAULT_SOURCES, true) && is_file(self::Bundled()))
            {
                $out = self::Parse((string)file_get_contents(self::Bundled()), $url);
                $out['copy'] = true; // the list that comes with xe-market: there even offline
                $out['why'] = $error;
            }
            elseif (is_array($cached) && $cached['apps'])
            {
                $out = $cached;
                $out['error'] = "$error (showing what it listed before)";
            }
            else
                $out = ['url' => $url, 'name' => Http::Host($url), 'description' => '', 'homepage' => '', 'apps' => [], 'error' => $error, 'copy' => false, 'packed' => false];
        }
        $out['at'] = time();
        @mkdir($this->cacheDir, 0775, true);
        @file_put_contents($cache, json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $out;
    }

    public static function Parse(string $body, string $url): array
    {
        $base = ['url' => $url, 'name' => Http::Host($url), 'description' => '', 'homepage' => '', 'apps' => [], 'error' => '', 'copy' => false, 'packed' => false];
        if (strlen($body) > self::MAX_BYTES)
            return ['error' => 'That list is too big.'] + $base;
        $data = json_decode($body, true);
        if (!is_array($data) || ($data['format'] ?? '') !== 'xe-market' || !is_array($data['apps'] ?? null))
            return ['error' => 'That isn\'t an apps list (JSON with "format": "xe-market" and an "apps" list).'] + $base;
        $base['name'] = self::Text($data['name'] ?? '', 60) ?: Http::Host($url);
        $base['description'] = self::Text($data['description'] ?? '', 300);
        $base['homepage'] = self::Link($data['homepage'] ?? '');
        // "requires": ["packed"] = every app it lists must carry its code packed (build.protect "pack"): installs refuse one that doesn't.
        $base['packed'] = in_array('packed', is_array($data['requires'] ?? null) ? $data['requires'] : [], true);
        $seen = [];
        foreach ($data['apps'] as $a)
            if (is_array($a) && ($clean = self::Clean($a)) !== null && !isset($seen[$clean['id']]))
            {
                $seen[$clean['id']] = true;
                $base['apps'][] = $clean;
            }
        return $base;
    }

    public static function ValidId(string $id): bool
    {
        return strlen($id) <= 100 && (bool)preg_match('~^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*$~', $id);
    }

    /** One listed app, or null when it can't be installed from here. */
    public static function Clean(array $a): ?array
    {
        $id = trim((string)($a['id'] ?? ''));
        $name = self::Text($a['name'] ?? '', 60);
        if (!self::ValidId($id) || $name === '')
            return null;
        $downloads = self::Downloads($a['downloads'] ?? null);
        if (!$downloads)
            return null;
        // "build": what "downloads" is (bundled unless it says); "builds": the other kinds of file it's released as.
        $build = in_array($a['build'] ?? null, self::BUILDS, true) ? $a['build'] : 'bundled';
        // "versions": older releases people may go back to, newest first (else read from GitHub: Versions()).
        $versions = [];
        foreach (is_array($a['versions'] ?? null) ? array_slice($a['versions'], 0, self::MAX_VERSIONS) : [] as $v)
            if (is_array($v) && self::ValidVersion($vv = trim((string)($v['version'] ?? ''))) && ($vd = self::Downloads($v['downloads'] ?? null)))
                $versions[] = ['version' => $vv, 'published' => self::Text($v['published'] ?? '', 30), 'prerelease' => !empty($v['prerelease']), 'downloads' => $vd,
                    'builds' => self::Builds($v, $build, $vd),
                    'requires' => self::Requires($v['requires'] ?? null, $id), 'changes' => self::Changes($v['changes'] ?? '')];
        // "keys": the publisher's keys (main + backup); an older single "key" counts as a list of one.
        $keys = [];
        foreach (is_array($a['keys'] ?? null) ? $a['keys'] : [$a['key'] ?? ''] as $k)
            if (is_string($k) && Signature::ValidKey($k = strtolower(trim($k))) && !in_array($k, $keys, true))
                $keys[] = $k;
        $tags = [];
        foreach (is_array($a['categories'] ?? null) ? $a['categories'] : [] as $t)
            if (is_string($t) && preg_match('~^[A-Za-z][A-Za-z0-9 \-]{0,24}$~', $t = trim($t)))
                $tags[] = $t;
        // "screenshots": [{url, caption}] (or plain URLs), https only; fetched and checked like icons (Apps::Screenshot).
        $shots = [];
        foreach (is_array($a['screenshots'] ?? null) ? $a['screenshots'] : [] as $sh)
        {
            $url = self::Link(is_array($sh) ? ($sh['url'] ?? '') : $sh);
            if ($url !== '' && count($shots) < self::MAX_SCREENSHOTS)
                $shots[] = ['url' => $url, 'caption' => is_array($sh) ? self::Text($sh['caption'] ?? '', 140) : ''];
        }
        $version = self::Text($a['version'] ?? '', 30);
        return [
            'id' => $id,
            'name' => $name,
            'summary' => self::Text($a['summary'] ?? '', 140),
            'description' => self::Text($a['description'] ?? '', 1200),
            'publisher' => self::Text($a['publisher'] ?? '', 60),
            'keys' => array_slice($keys, 0, self::MAX_KEYS),
            'version' => self::ValidVersion($version) ? $version : '',
            'homepage' => self::Link($a['homepage'] ?? ''),
            'repository' => self::Link($a['repository'] ?? ''),
            'icon' => self::Link($a['icon'] ?? ''),
            'screenshots' => $shots,
            'license' => self::Text($a['license'] ?? '', 30),
            'categories' => array_slice(array_values(array_unique($tags)), 0, 6),
            'kind' => ($a['kind'] ?? 'window') === 'console' ? 'console' : 'window',
            'downloads' => $downloads,
            'build' => $build,
            'defaultBuild' => $build,
            'builds' => self::Builds($a, $build, $downloads),
            'versions' => $versions,
            // What this (the listed) version needs and what changed in it; each older version has its own.
            'requires' => self::Requires($a['requires'] ?? null, $id),
            'changes' => self::Changes($a['changes'] ?? ''),
        ];
    }

    /** The command a requirement can name besides app ids. */
    public const COMMAND = 'phpxe-desktop';

    public const MAX_REQUIRES = 12;
    public const MAX_CHANGES = 6000;

    /**
     * A listing's "requires" (name => version range, as in the app's manifest): "phpxe-desktop" or another app's id.
     * Anything else is dropped (the downloaded manifest is checked again anyway).
     */
    public static function Requires(mixed $r, string $self = ''): array
    {
        $out = [];
        foreach (is_array($r) ? $r : [] as $name => $range)
        {
            $name = (string)$name;
            $app = self::ValidId($name) && $name !== $self && !in_array($name, ['php', 'phpxe'], true); // as phpxe-desktop's manifest
            if (($name === self::COMMAND || $app) && is_string($range) && Range::Valid($range))
                $out[$name] = trim($range);
            if (count($out) >= self::MAX_REQUIRES)
                break;
        }
        return $out;
    }

    /**
     * What changed in a version: plain text whose lines stay lines (Markdown-ish lists read fine as they are). The page
     * shows it as text, never as HTML.
     */
    /** Where xe-deploy marks the author's notes in a GitHub release's text. */
    public const NOTES_START = '<!-- changes -->';
    public const NOTES_END = '<!-- /changes -->';

    /**
     * What a GitHub release's text says changed: the part xe-deploy marks (NOTES_START..NOTES_END), else the text
     * without the download help the release workflows add (from "**Download** the file for your computer" to the
     * next blank line after a WebKitGTK line) and GitHub's "**Full Changelog**: …" line.
     */
    public static function ReleaseNotes(string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $a = strpos($body, self::NOTES_START);
        $b = $a === false ? false : strpos($body, self::NOTES_END, $a);
        if ($a !== false && $b !== false)
            return trim(substr($body, $a + strlen(self::NOTES_START), $b - $a - strlen(self::NOTES_START)));
        $body = preg_replace('~^\*\*Download\*\* the file for your computer.*?WebKitGTK[^\n]*\n(?:[^\n]+\n)*~ms', '', $body . "\n") ?? $body;
        $body = preg_replace('~^\*\*Full Changelog\*\*:[^\n]*$~m', '', $body) ?? $body;
        return trim($body);
    }

    public static function Changes(mixed $text): string
    {
        $s = is_string($text) ? str_replace(["\r\n", "\r"], "\n", $text) : '';
        $s = preg_replace('~[\x00-\x08\x0b-\x1f\x7f]+~u', ' ', $s) ?? '';
        $s = trim(preg_replace("~\n{3,}~", "\n\n", $s) ?? '');
        return mb_strlen($s) > self::MAX_CHANGES ? mb_substr($s, 0, self::MAX_CHANGES - 1) . '…' : $s;
    }

    public static function ValidVersion(string $v): bool
    {
        return strlen($v) <= 30 && (bool)preg_match('~^[0-9][0-9A-Za-z.\-+]*$~', $v);
    }

    /** A listing's downloads (arch => url, sig, sha256, size), only https and known arches. */
    private static function Downloads(mixed $list): array
    {
        $downloads = [];
        foreach (is_array($list) ? $list : [] as $arch => $d)
        {
            if (!in_array($arch, self::ARCHES, true) || !is_array($d) || !Http::Https((string)($d['url'] ?? '')))
                continue;
            $sig = (string)($d['sig'] ?? '');
            $sha = strtolower((string)($d['sha256'] ?? ''));
            $downloads[$arch] = [
                'url' => $d['url'],
                'sig' => Http::Https($sig) ? $sig : $d['url'] . '.sig',
                'sha256' => preg_match('~^[0-9a-f]{64}$~', $sha) ? $sha : '',
                'size' => max(0, (int)($d['size'] ?? 0)),
            ];
        }
        return $downloads;
    }

    /** A listing's (or a version's) builds: kind => downloads, its default kind first, known kinds only. */
    private static function Builds(array $a, string $default, array $downloads): array
    {
        $out = [$default => $downloads];
        foreach (is_array($a['builds'] ?? null) ? $a['builds'] : [] as $kind => $list)
            if (in_array($kind, self::BUILDS, true) && !isset($out[$kind]) && ($d = self::Downloads($list)))
                $out[$kind] = $d;
        return $out;
    }

    /**
     * The app as the build $kind: its downloads, and its versions' (a listed version without that build is left
     * out; GitHub's are found by that build's file names). Unknown kinds = the app as it is.
     */
    public static function WithBuild(array $a, string $kind): array
    {
        if (!isset($a['builds'][$kind]) || $kind === $a['build'])
            return $a;
        $a['build'] = $kind;
        $a['downloads'] = $a['builds'][$kind];
        $versions = [];
        foreach ($a['versions'] as $v)
            if (isset($v['builds'][$kind]))
                $versions[] = ['downloads' => $v['builds'][$kind]] + $v;
        $a['versions'] = $versions;
        return $a;
    }

    /** The build the person chose for an app (setting `build`), when its listing offers it. */
    public function Chosen(string $id): ?string
    {
        $b = $this->settings->GetIn('build', $id);
        return is_string($b) && in_array($b, self::BUILDS, true) ? $b : null;
    }

    public function Choose(string $id, ?string $kind): void
    {
        if (!self::ValidId($id))
            throw new \RuntimeException("That isn't an app id.");
        if ($kind !== null && !in_array($kind, self::BUILDS, true))
            throw new \RuntimeException('A build is one of ' . implode(', ', self::BUILDS) . '.');
        $this->settings->SetIn('build', $id, $kind);
    }

    /**
     * Every version of a listed app people can install, newest first: the listing's own "versions", else, when its
     * downloads are GitHub's releases/latest/download/<file> links, every GitHub release of that repository that has
     * those files (asked once an hour). ['versions' => [[version, tag, published, prerelease, signed, downloads]], 'error'].
     */
    public function Versions(array $a, bool $fresh = false): array
    {
        if ($a['versions'])
            return ['versions' => self::WithCurrent($a, array_map(fn($v) => $v + ['tag' => $v['version'], 'signed' => true], $a['versions'])), 'error' => ''];
        $repo = null;
        $assets = [];
        foreach ($a['downloads'] as $arch => $d)
        {
            if (!preg_match('~^https://github\.com/([A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+)/releases/latest/download/([^/?#]+)$~', $d['url'], $m)
                || ($repo !== null && $repo !== $m[1]) || $d['sig'] !== $d['url'] . '.sig')
                return ['versions' => [], 'error' => 'Its listing doesn\'t name older versions.'];
            $repo = $m[1];
            $assets[$arch] = rawurldecode($m[2]);
        }
        if ($repo === null)
            return ['versions' => [], 'error' => 'Its listing doesn\'t name older versions.'];
        $cache = $this->cacheDir . '/releases-' . sha1($repo) . '.json';
        $data = json_decode((string)@file_get_contents($cache), true);
        if ($fresh || !is_array($data) || time() - (int)@filemtime($cache) >= self::FRESH)
        {
            $body = Http::Get("https://api.github.com/repos/$repo/releases?per_page=" . self::MAX_VERSIONS, 4_000_000);
            $got = $body === null ? null : json_decode($body, true);
            if (is_array($got) && array_is_list($got))
            {
                $data = $got;
                @mkdir($this->cacheDir, 0775, true);
                @file_put_contents($cache, json_encode($data, JSON_UNESCAPED_SLASHES));
            }
            elseif (!is_array($data))
                return ['versions' => [], 'error' => "GitHub didn't answer about $repo's releases (it allows 60 questions an hour without signing in): try again later."];
        }
        $out = [];
        foreach ($data as $r)
        {
            $tag = (string)($r['tag_name'] ?? '');
            $version = preg_replace('~^v~', '', $tag);
            if (!empty($r['draft']) || !self::ValidVersion($version) || !preg_match('~^[A-Za-z0-9._\-+]+$~', $tag))
                continue;
            $have = [];
            foreach ($r['assets'] ?? [] as $f)
                $have[(string)($f['name'] ?? '')] = (int)($f['size'] ?? 0);
            $downloads = [];
            $signed = true;
            foreach ($assets as $arch => $name)
            {
                if (!isset($have[$name]))
                    continue;
                $url = "https://github.com/$repo/releases/download/" . rawurlencode($tag) . '/' . rawurlencode($name);
                $downloads[$arch] = ['url' => $url, 'sig' => "$url.sig", 'sha256' => '', 'size' => $have[$name]];
                $signed = $signed && isset($have["$name.sig"]);
            }
            // A release's notes are its changes; what it requires is only known from its file (or a listing).
            if ($downloads)
                $out[] = ['version' => $version, 'tag' => $tag, 'published' => substr((string)($r['published_at'] ?? ''), 0, 10),
                    'prerelease' => !empty($r['prerelease']), 'signed' => $signed, 'downloads' => $downloads,
                    'requires' => null, 'changes' => self::Changes(self::ReleaseNotes((string)($r['body'] ?? '')))];
        }
        usort($out, fn($x, $y) => Range::Compare($y['version'], $x['version']));
        return ['versions' => self::WithCurrent($a, $out), 'error' => ''];
    }

    /**
     * The listing's own top-level version speaks for itself: its requires and changes fill in (or stand in for) that
     * version's entry, and it's added when the list doesn't have it yet.
     */
    private static function WithCurrent(array $a, array $versions): array
    {
        if ($a['version'] === '')
            return $versions;
        foreach ($versions as &$v)
            if ($v['version'] === $a['version'])
            {
                $v['requires'] = $a['requires'] ?: $v['requires'];
                $v['changes'] = $a['changes'] !== '' ? $a['changes'] : $v['changes'];
                return $versions;
            }
        unset($v);
        array_unshift($versions, ['version' => $a['version'], 'tag' => $a['version'], 'published' => '', 'prerelease' => false, 'signed' => true,
            'downloads' => $a['downloads'], 'requires' => $a['requires'], 'changes' => $a['changes']]);
        usort($versions, fn($x, $y) => Range::Compare($y['version'], $x['version']));
        return $versions;
    }

    public function ReadAll(bool $fresh = false): array
    {
        return array_map(fn($url) => $this->Read($url, $fresh), $this->Sources());
    }

    /** id => app (the first source that lists it wins), each with 'source' and 'sourceUrl'. */
    public function Apps(bool $fresh = false, ?array $sources = null): array
    {
        $all = [];
        foreach ($sources ?? $this->ReadAll($fresh) as $s)
            foreach ($s['apps'] as $a)
                $all[$a['id']] ??= $a + ['source' => $s['name'], 'sourceUrl' => $s['url'], 'packed' => !empty($s['packed'])];
        // Each app as the build the person chose (its listing's default until they choose).
        foreach ($all as $id => $a)
            if (($kind = $this->Chosen($id)) !== null)
                $all[$id] = self::WithBuild($a, $kind);
        return $all;
    }

    private static function Text(mixed $v, int $max): string
    {
        $s = trim(preg_replace('~[\x00-\x1f\x7f]+~u', ' ', is_string($v) ? $v : '') ?? '');
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
    }

    private static function Link(mixed $v): string
    {
        return is_string($v) && Http::Https($v) ? $v : '';
    }
}
