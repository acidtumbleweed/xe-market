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
    public const ARCHES = ['x86_64', 'aarch64'];
    public const MAX_KEYS = 4;

    public function __construct(private Settings $settings, private string $cacheDir)
    {
    }

    public static function Arch(): string
    {
        $m = strtolower(php_uname('m'));
        return match ($m) { 'arm64', 'aarch64' => 'aarch64', 'amd64', 'x86_64' => 'x86_64', default => $m };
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

    /** One source: ['url', 'name', 'description', 'homepage', 'apps', 'error', 'copy', 'at']. */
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
            $error = $out['error'] ?? 'It couldn\'t be reached.';
            if (in_array($url, self::DEFAULT_SOURCES, true) && is_file(self::Bundled()))
            {
                $out = self::Parse((string)file_get_contents(self::Bundled()), $url);
                $out['copy'] = true; // the list that comes with xe-market: there even offline
            }
            elseif (is_array($cached) && $cached['apps'])
            {
                $out = $cached;
                $out['error'] = "$error (showing what it listed before)";
            }
            else
                $out = ['url' => $url, 'name' => Http::Host($url), 'description' => '', 'homepage' => '', 'apps' => [], 'error' => $error, 'copy' => false];
        }
        $out['at'] = time();
        @mkdir($this->cacheDir, 0775, true);
        @file_put_contents($cache, json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $out;
    }

    public static function Parse(string $body, string $url): array
    {
        $base = ['url' => $url, 'name' => Http::Host($url), 'description' => '', 'homepage' => '', 'apps' => [], 'error' => '', 'copy' => false];
        if (strlen($body) > self::MAX_BYTES)
            return ['error' => 'That list is too big.'] + $base;
        $data = json_decode($body, true);
        if (!is_array($data) || ($data['format'] ?? '') !== 'xe-market' || !is_array($data['apps'] ?? null))
            return ['error' => 'That isn\'t an apps list (JSON with "format": "xe-market" and an "apps" list).'] + $base;
        $base['name'] = self::Text($data['name'] ?? '', 60) ?: Http::Host($url);
        $base['description'] = self::Text($data['description'] ?? '', 300);
        $base['homepage'] = self::Link($data['homepage'] ?? '');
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
        $downloads = [];
        foreach (is_array($a['downloads'] ?? null) ? $a['downloads'] : [] as $arch => $d)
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
        if (!$downloads)
            return null;
        // "keys": the publisher's keys (main + backup); an older single "key" counts as a list of one.
        $keys = [];
        foreach (is_array($a['keys'] ?? null) ? $a['keys'] : [$a['key'] ?? ''] as $k)
            if (is_string($k) && Signature::ValidKey($k = strtolower(trim($k))) && !in_array($k, $keys, true))
                $keys[] = $k;
        $tags = [];
        foreach (is_array($a['categories'] ?? null) ? $a['categories'] : [] as $t)
            if (is_string($t) && preg_match('~^[A-Za-z][A-Za-z0-9 \-]{0,24}$~', $t = trim($t)))
                $tags[] = $t;
        $version = self::Text($a['version'] ?? '', 30);
        return [
            'id' => $id,
            'name' => $name,
            'summary' => self::Text($a['summary'] ?? '', 140),
            'description' => self::Text($a['description'] ?? '', 1200),
            'publisher' => self::Text($a['publisher'] ?? '', 60),
            'keys' => array_slice($keys, 0, self::MAX_KEYS),
            'version' => preg_match('~^[0-9][0-9A-Za-z.\-+]*$~', $version) ? $version : '',
            'homepage' => self::Link($a['homepage'] ?? ''),
            'repository' => self::Link($a['repository'] ?? ''),
            'icon' => self::Link($a['icon'] ?? ''),
            'license' => self::Text($a['license'] ?? '', 30),
            'categories' => array_slice(array_values(array_unique($tags)), 0, 6),
            'downloads' => $downloads,
        ];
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
                $all[$a['id']] ??= $a + ['source' => $s['name'], 'sourceUrl' => $s['url']];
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
