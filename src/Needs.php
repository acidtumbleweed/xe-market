<?php

namespace XeMarket;

/**
 * What an app needs before it can be installed (its `requires`: the phpxe-desktop command and other apps, by version
 * range) and how to get there. phpxe-desktop keeps one copy of each app, so a needed app is put at the newest listed
 * version that fits EVERY installed app needing it (which may be an older one), and a version that can't fit them all
 * is a clash, refused before anything is fetched. The command is shared by every app the same way.
 *
 * Plan() = steps (deepest first, so each is installed before what needs it) + problems (any problem = no install).
 * Nothing here downloads an app; Apps::InstallWithNeeds() carries a plan out.
 */
final class Needs
{
    /** How deep needs of needs are followed. */
    public const MAX_DEPTH = 6;

    public function __construct(private Market $market, private Installed $installed, private Command $command)
    {
    }

    public function Command(): Command
    {
        return $this->command;
    }

    /**
     * The plan for installing $id (the listed version, or $version; $requires = what it needs, when known better than
     * its listing: its downloaded manifest's). ['app' => [id, name, version], 'requires' =>
     * the version's own needs, 'steps' => [[what (command|app), id, name, need (ranges joined), for (names), have,
     * to, action (install|update|downgrade)]], 'ok' => [the same for needs already met], 'problems' => [text]].
     */
    public function Plan(string $id, ?string $version = null, ?array $requires = null): array
    {
        $a = $this->market->Apps()[$id] ?? throw new \RuntimeException('No source lists that app.');
        $entry = $this->Entry($a, $version);
        // What its downloaded file says it needs, when that's known better than the listing.
        if ($requires !== null)
            $entry['requires'] = $requires;
        $target = $entry['version'];
        $problems = [];
        // What needs this app already: the version going in must fit them too.
        foreach ($this->installed->NeededBy($id, $id) as $d)
            if ($target !== '' && !Range::Allows($target, $d['range']))
                $problems[] = "{$d['name']} needs {$a['name']} {$d['range']}, and this is $target: choose a version that fits under Versions, or remove {$d['name']} first.";

        // Breadth first over needs, collecting every range asked of each name before it's decided.
        $wanted = [];      // name => [[range, by]]
        $queue = [];
        foreach ($entry['requires'] ?? [] as $name => $range)
            $queue[] = [$name, $range, $a['name'], 1];
        $order = [];
        $decided = [];
        while ($queue)
        {
            [$name, $range, $by, $depth] = array_shift($queue);
            if ($name === $id)
                continue; // a need of a need that points back: the app itself is decided above
            $wanted[$name][] = [$range, $by];
            if (array_key_exists($name, $decided))
            {
                $d = $decided[$name];
                $v = $d['to'] ?? $d['have'];
                if ($v !== null && $name !== Market::COMMAND && !Range::Allows($v, $range))
                    $problems[] = "$by needs {$d['name']} $range, but {$d['for']} needs " . $d['need'] . ': no version fits both.';
                continue;
            }
            $order[] = $name;
            $d = $decided[$name] = $name === Market::COMMAND ? $this->CommandStep($wanted[$name], $id, $problems) : $this->AppStep($name, $wanted[$name], $id, $problems);
            if ($d !== null && $depth < self::MAX_DEPTH)
                foreach ($d['requires'] as $n => $r)
                    $queue[] = [$n, $r, $d['name'], $depth + 1];
        }
        $steps = [];
        $ok = [];
        // The command first (installing an app may run it), then apps, each after what it needs.
        $apps = array_reverse(array_values(array_filter($order, fn($n) => $n !== Market::COMMAND)));
        foreach (in_array(Market::COMMAND, $order, true) ? [Market::COMMAND, ...$apps] : $apps as $name)
            if (($d = $decided[$name]) !== null)
            {
                unset($d['requires']);
                if ($d['action'] === null)
                    $ok[] = $d;
                else
                    $steps[] = $d;
            }
        return ['app' => ['id' => $id, 'name' => $a['name'], 'version' => $target], 'requires' => $entry['requires'],
            'steps' => $steps, 'ok' => $ok, 'problems' => array_values(array_unique($problems))];
    }

    /**
     * What of $requires isn't met on this computer now: [name => [need, have]] (have = null when it isn't there).
     * Checked again against the downloaded app's own manifest before it's installed.
     */
    public function Unmet(array $requires): array
    {
        $out = [];
        foreach ($requires as $name => $range)
        {
            $have = $name === Market::COMMAND ? ($this->command->Serving($range) ?? $this->command->Version()) : ($this->installed->Find($name)['version'] ?? null);
            if ($have === null || !Range::Allows($have, $range))
                $out[$name] = ['need' => $range, 'have' => $have];
        }
        return $out;
    }

    /** The version of $a to install ($version, else the listed one) with what it needs (null = not known until downloaded). */
    private function Entry(array $a, ?string $version): array
    {
        if ($version === null || $version === $a['version'])
            return ['version' => $a['version'], 'requires' => $a['requires']];
        foreach ($this->market->Versions($a)['versions'] as $v)
            if ($v['version'] === $version)
                return ['version' => $version, 'requires' => $v['requires']];
        throw new \RuntimeException("{$a['name']} $version isn't one of its versions.");
    }

    /** The command: met, an update, or a problem. */
    private function CommandStep(array $wanted, string $for, array &$problems): array
    {
        $ranges = array_column($wanted, 0);
        foreach ($this->installed->NeededBy(Market::COMMAND, $for) as $d)
            $wanted[] = [$d['range'], $d['name']];
        $all = array_column($wanted, 0);
        $have = $this->command->Version();
        $step = ['what' => 'command', 'id' => Market::COMMAND, 'name' => 'phpxe-desktop', 'need' => implode(', ', array_unique($ranges)),
            'for' => self::Names($wanted), 'have' => $have, 'to' => null, 'action' => null, 'requires' => []];
        if ($have === null)
        {
            $problems[] = 'It needs the phpxe-desktop command (' . $step['need'] . '), which isn\'t installed here: install it with its installer (install.sh; install.ps1 on Windows), then try again.';
            return $step;
        }
        if (Range::AllowsAll($have, $all))
            return $step;
        // A version kept beside it already serves this app: nothing to do.
        foreach (array_keys($this->command->Kept()) as $k)
            if (Range::AllowsAll($k, $ranges))
                return ['have' => $k] + $step;
        // Apps that use the shared command now must keep working with it: when the release this app needs can't serve
        // them too, that version is kept beside it instead (each app gets a version it was made for).
        $releases = $this->command->Releases();
        if ($releases)
        {
            $users = array_values(array_filter($all, fn($r) => Range::Allows($have, $r)));
            foreach ($releases as $v)
                if (Range::AllowsAll($v, $ranges) && Range::AllowsAll($v, $users) && Range::Compare($v, $have) > 0)
                    return ['action' => 'update', 'to' => $v] + $step;
            foreach ($releases as $v)
                if (Range::AllowsAll($v, $ranges))
                    return ['action' => 'keep', 'to' => $v] + $step;
            $problems[] = 'No release of phpxe-desktop fits ' . $step['need'] . '.';
            return $step;
        }
        // `update` gets the newest release, whose version isn't known until then: Apps::InstallWithNeeds checks every
        // range again afterwards and stops when one isn't met.
        $step['action'] = 'update';
        $step['to'] = 'newest';
        return $step;
    }

    /** An app it needs: met, installed/updated (to the newest version every app needing it can use), or a problem. */
    private function AppStep(string $name, array $wanted, string $for, array &$problems): ?array
    {
        $ranges = array_column($wanted, 0);
        foreach ($this->installed->NeededBy($name, $for) as $d)
            $wanted[] = [$d['range'], $d['name']];
        $all = array_column($wanted, 0);
        $here = $this->installed->Find($name);
        $a = $this->market->Apps()[$name] ?? null;
        $step = ['what' => 'app', 'id' => $name, 'name' => $a['name'] ?? ($here['name'] ?? $name), 'need' => implode(', ', array_unique($ranges)),
            'for' => self::Names($wanted), 'have' => $here['version'] ?? null, 'to' => null, 'action' => null, 'requires' => []];
        if ($here !== null && $here['version'] !== '' && Range::AllowsAll($here['version'], $all))
        {
            $step['requires'] = $this->installed->Requires($here);
            return $step;
        }
        if ($a === null)
        {
            $problems[] = "It needs $name ({$step['need']}), which no source lists: add the source that has it, or install it yourself.";
            return null;
        }
        if ($here !== null && $here['system'])
        {
            $problems[] = "It needs {$step['name']} {$step['need']}, which is installed for everyone ({$here['version']}): update it as an administrator.";
            return null;
        }
        if (!$a['keys'] || !isset($a['downloads'][Market::Arch()]))
        {
            $problems[] = "It needs {$step['name']}, which can't be installed from here (" . (!$a['keys'] ? 'unsigned' : 'no build for this computer') . ').';
            return null;
        }
        $fits = null;
        $versions = Range::AllowsAll($a['version'], $all) && $a['version'] !== ''
            ? [['version' => $a['version'], 'requires' => $a['requires'], 'signed' => true, 'downloads' => $a['downloads'], 'prerelease' => false]]
            : $this->market->Versions($a)['versions'];
        foreach ($versions as $v)
            if ($v['signed'] && empty($v['prerelease']) && isset($v['downloads'][Market::Arch()]) && Range::AllowsAll($v['version'], $all))
            {
                $fits = $v;
                break;
            }
        if ($fits === null)
        {
            $problems[] = "It needs {$step['name']} {$step['need']}" . (count($wanted) > count($ranges) ? ' (and ' . self::Names(array_slice($wanted, count($ranges))) . ' need ' . implode(', ', array_slice($all, count($ranges))) . ')' : '')
                . ', and no version of it that can be installed fits.';
            return null;
        }
        $step['to'] = $fits['version'];
        $step['action'] = $here === null ? 'install' : (Range::Compare($fits['version'], $here['version']) < 0 ? 'downgrade' : 'update');
        $step['requires'] = $fits['requires'] ?? [];
        return $step;
    }

    private static function Names(array $wanted): string
    {
        return implode(', ', array_unique(array_column($wanted, 1)));
    }
}
