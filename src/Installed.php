<?php

namespace XeMarket;

/**
 * The phpxe-desktop apps on this computer, read from what `<app> --install` records: installed.json in
 * ~/.local/share/phpxe-desktop/apps/<id>/ (just you) or /opt/phpxe-desktop/<id>/ (everyone; on Windows
 * %LOCALAPPDATA%\phpxe-desktop\apps and Program Files, `Places::AppsDir`), with its .desktop entry for the name and
 * description and its icon (Windows: the record's name, the .ico). Whatever installed them (xe-market or by hand),
 * they show up here.
 */
final class Installed
{
    public function __construct(private ?string $userDir = null, private ?string $systemDir = null)
    {
        $this->userDir ??= self::UserDir();
        $this->systemDir ??= \Phpxe\Desktop\Places::AppsDir(true);
    }

    public static function UserDir(): string
    {
        return \Phpxe\Desktop\Places::AppsDir();
    }

    /** id => ['id', 'version', 'file', 'system', 'name', 'description', 'icon' (a file or ''), 'files', 'present', 'kind' (window|console), 'command', 'requires' (null = not recorded)] */
    public function All(): array
    {
        $out = [];
        foreach ([[$this->userDir, false], [$this->systemDir, true]] as [$dir, $system])
            foreach (glob($dir . '/*/installed.json') ?: [] as $json)
            {
                $app = self::Read($json, $system);
                if ($app !== null)
                    $out[$app['id']] ??= $app; // yours before everyone's, as phpxe-desktop does
            }
        uasort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $out;
    }

    public function Find(string $id): ?array
    {
        return $this->All()[$id] ?? null;
    }

    /** Older records' requirements, read from their files once per run (file|mtime => requires). */
    private static array $read = [];

    /** What an installed app needs (name => range): its record's, else its file's manifest (nothing when unreadable). */
    public function Requires(array $app): array
    {
        if ($app['requires'] !== null)
            return $app['requires'];
        if (!$app['present'])
            return [];
        $key = $app['file'] . '|' . @filemtime($app['file']);
        try
        {
            return self::$read[$key] ??= Market::Requires(Payload::Manifest($app['file'])['requires'] ?? null, $app['id']);
        }
        catch (\Throwable)
        {
            return self::$read[$key] = [];
        }
    }

    /**
     * Every installed app that needs $name ("phpxe-desktop" or an app id): [[id, name, range], …].
     */
    public function NeededBy(string $name, ?string $except = null): array
    {
        $out = [];
        foreach ($this->All() as $id => $app)
            if ($id !== $except && isset(($r = $this->Requires($app))[$name]))
                $out[] = ['id' => $id, 'name' => $app['name'], 'range' => $r[$name]];
        return $out;
    }

    private static function Read(string $json, bool $system): ?array
    {
        $r = json_decode((string)@file_get_contents($json), true);
        if (!is_array($r) || !is_string($r['id'] ?? null) || !is_string($r['file'] ?? null))
            return null;
        $files = array_values(array_filter(is_array($r['files'] ?? null) ? $r['files'] : [], 'is_string'));
        $kind = ($r['kind'] ?? 'window') === 'console' ? 'console' : 'window';
        $command = is_string($r['command'] ?? null) && preg_match('~^[A-Za-z0-9._\-]{1,64}$~', $r['command']) ? $r['command'] : '';
        // phpxe-desktop 0.5.7+ records the name (the only place it is on Windows); a .desktop entry overrides it.
        $name = is_string($r['name'] ?? null) && trim($r['name']) !== '' ? trim($r['name']) : $r['id'];
        $description = '';
        // A console app has no menu entry: its name and description come from the file's own manifest.
        if ($kind === 'console' && is_file($r['file']))
            try
            {
                $m = Payload::Manifest($r['file']);
                $name = is_string($m['name'] ?? null) && $m['name'] !== '' ? $m['name'] : $name;
                $description = is_string($m['description'] ?? null) ? $m['description'] : '';
            }
            catch (\Throwable) {}
        $icon = '';
        foreach ($files as $f)
        {
            if (str_ends_with($f, '.desktop') && is_file($f))
            {
                $entry = (string)@file_get_contents($f);
                if (preg_match('~^Name=(.+)$~m', $entry, $m))
                    $name = trim($m[1]);
                if (preg_match('~^Comment=(.+)$~m', $entry, $m))
                    $description = trim($m[1]);
            }
            elseif ((str_ends_with($f, '.png') && str_contains($f, '/icons/') || str_ends_with($f, '.ico')) && is_file($f))
                $icon = $f;
        }
        return [
            'id' => $r['id'],
            'version' => (string)($r['version'] ?? ''),
            'file' => $r['file'],
            'system' => (bool)($r['system'] ?? $system),
            'name' => $name,
            'description' => $description,
            'icon' => $icon,
            'files' => $files,
            'present' => is_file($r['file']),
            'kind' => $kind,
            'command' => $command !== '' ? $command : basename($r['file']),
            // What it needs (phpxe-desktop 0.5.7+ records it); null = an older record: Requires() reads its file.
            'requires' => is_array($r['requires'] ?? null) ? Market::Requires($r['requires'], $r['id']) : null,
        ];
    }
}
