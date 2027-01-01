<?php

namespace XeMarket;

use Phpxe\Desktop\Desktop;

/**
 * Looking for updates without being asked: setting `updates` = off (only the button) | open (while xe-market runs:
 * when it opens and every EVERY after) | always (in the tray from login: phpxe-desktop's autostart + keepRunning).
 * The launcher calls Tick() at start (background.onStart) and every half hour (background.timer); a check reads the
 * sources afresh, then asks about every installed app (Apps::CheckUpdates), keeps what it found in <cache>/updates.json
 * and says so once per new version: a notification and the tray icon asking for attention.
 */
final class Updates
{
    public const MODES = ['off', 'open', 'always'];
    public const DEFAULT = 'open';
    /** How often to look by itself. */
    public const EVERY = 3 * 3600;

    /** Tests replace what reaches phpxe-desktop (notify, tray, autostart, keepRunning): fn(string $what, array $args). */
    public static $desktop = null;

    public function __construct(private Apps $apps, private Market $market, private Installed $installed, private Settings $settings, private string $cacheDir)
    {
    }

    public function Mode(): string
    {
        $m = $this->settings->Get('updates');
        return in_array($m, self::MODES, true) ? $m : self::DEFAULT;
    }

    /** Changes the setting and what phpxe-desktop does about it (staying in the tray, starting at login). */
    public function SetMode(string $mode): array
    {
        if (!in_array($mode, self::MODES, true))
            throw new \InvalidArgumentException('Looking for updates is off, open or always.');
        $this->settings->Set('updates', $mode === self::DEFAULT ? null : $mode);
        $note = '';
        try
        {
            $this->Desktop('keepRunning', ['on' => $mode === 'always']);
            $this->Desktop('autostart', ['on' => $mode === 'always']);
        }
        catch (\Throwable $e)
        {
            if ($mode === 'always')
                $note = 'It looks while xe-market runs, but it couldn\'t be set to start at login: ' . $e->getMessage();
        }
        return ['mode' => $mode, 'note' => $note];
    }

    /**
     * Reads the sources afresh and asks about every installed app; keeps and returns what's out:
     * ['at' => time, 'updates' => [id => ['name', 'version' ('' = not named), 'from']], 'unchecked' => [id => ['name',
     * 'why']] (installed apps it couldn't judge: never called up to date), 'error' => ''].
     */
    public function Check(): array
    {
        $before = $this->Status();
        try
        {
            $this->market->ReadAll(true);
            $found = $this->apps->CheckUpdates();
            $listed = $this->market->Apps();
            $installed = $this->installed->All();
            $updates = [];
            foreach (array_keys(array_filter($found)) as $id)
                $updates[$id] = ['name' => $listed[$id]['name'] ?? $installed[$id]['name'] ?? $id, 'version' => (string)($listed[$id]['version'] ?? ''),
                    'from' => (string)($installed[$id]['version'] ?? '')];
            $unchecked = [];
            foreach ($this->apps->unchecked as $id => $why)
                $unchecked[$id] = ['name' => $listed[$id]['name'] ?? $installed[$id]['name'] ?? $id, 'why' => $why];
            $status = ['at' => time(), 'updates' => $updates, 'unchecked' => $unchecked, 'error' => '', 'told' => $before['told']];
        }
        catch (\Throwable $e)
        {
            $status = ['error' => $e->getMessage(), 'at' => time()] + $before;
        }
        $this->Save($status);
        return $this->Public($status);
    }

    /** What the last check found (the page asks now and then, so a check in the tray shows without reloading). */
    public function Status(): array
    {
        $s = json_decode((string)@file_get_contents($this->File()), true);
        $s = is_array($s) ? $s : [];
        return ['at' => (int)($s['at'] ?? 0), 'updates' => is_array($s['updates'] ?? null) ? $s['updates'] : [],
            'unchecked' => is_array($s['unchecked'] ?? null) ? $s['unchecked'] : [], 'error' => (string)($s['error'] ?? ''),
            'told' => is_array($s['told'] ?? null) ? $s['told'] : []];
    }

    public function Public(?array $s = null): array
    {
        $s ??= $this->Status();
        return ['at' => $s['at'], 'updates' => $s['updates'], 'unchecked' => $s['unchecked'], 'error' => $s['error'], 'mode' => $this->Mode(), 'every' => self::EVERY];
    }

    /**
     * From the launcher: at start ($start, background.onStart) and every half hour (background.timer). Looks when it's
     * time (at start: when the last look is over an hour old), then tells about what's new.
     */
    public function Tick(bool $start): void
    {
        $mode = $this->Mode();
        if ($start)
            try
            {
                $this->Desktop('keepRunning', ['on' => $mode === 'always']);
            }
            catch (\Throwable)
            {
            }
        if ($mode === 'off')
            return;
        $age = time() - $this->Status()['at'];
        if ($age >= ($start ? 3600 : self::EVERY))
            $this->Check();
        $this->Tell();
    }

    /** A notification for versions not told about before, and the tray icon asking for attention while any is out. */
    public function Tell(): void
    {
        $s = $this->Status();
        $new = [];
        foreach ($s['updates'] as $id => $u)
        {
            $key = $id . '@' . ($u['version'] ?: 'new');
            if (!in_array($key, $s['told'], true))
                $new[$key] = $u;
        }
        $n = count($s['updates']);
        try
        {
            $this->Desktop('tray', ['tooltip' => $n ? "xe-market: $n update" . ($n > 1 ? 's' : '') . ' out' : 'xe-market', 'attention' => $n > 0]);
            if ($new)
            {
                $names = array_map(fn($u) => $u['name'] . ($u['version'] !== '' ? ' ' . $u['version'] : ''), array_values($new));
                $title = count($new) === 1 ? 'An update is out' : count($new) . ' updates are out';
                $this->Desktop('notify', ['title' => $title, 'body' => implode(', ', array_slice($names, 0, 6)) . (count($names) > 6 ? '…' : '') . "\nOpen xe-market to update."]);
            }
        }
        catch (\Throwable)
        {
            return; // not in phpxe-desktop (a browser, tests): nothing to tell
        }
        if ($new)
        {
            $s['told'] = array_slice(array_values(array_unique([...$s['told'], ...array_keys($new)])), -200);
            $this->Save($s);
        }
    }

    /** After an install or uninstall: what's out again, from what's known (no network). */
    public function Forget(string $id): void
    {
        $s = $this->Status();
        if (isset($s['updates'][$id]))
        {
            unset($s['updates'][$id]);
            $this->Save($s);
            $this->Tell();
        }
    }

    private function Desktop(string $what, array $args): mixed
    {
        if (self::$desktop !== null)
            return (self::$desktop)($what, $args);
        if (!Desktop::IsDesktop())
            throw new \RuntimeException('Not in phpxe-desktop.');
        return match ($what) {
            // Through Call: the library bundled here may be older than the launcher that runs it.
            'keepRunning' => Desktop::Call('app.keepRunning', ['on' => $args['on']]),
            'autostart' => Desktop::Call('app.autostart', ['on' => $args['on']]),
            'tray' => Desktop::Call('tray.set', ['tooltip' => $args['tooltip'], 'attention' => $args['attention']]),
            'notify' => Desktop::Notify($args['title'], $args['body']),
        };
    }

    private function Save(array $s): void
    {
        @mkdir($this->cacheDir, 0775, true);
        $tmp = $this->File() . '.' . getmypid();
        @file_put_contents($tmp, json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        @rename($tmp, $this->File());
    }

    private function File(): string
    {
        return $this->cacheDir . '/updates.json';
    }
}
