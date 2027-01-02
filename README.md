# xe-market

Find, install, update and remove [phpxe-desktop](https://github.com/acidtumbleweed/phpxe-desktop) apps. xe-market is a
phpxe-desktop app itself: one file that carries its own PHP.

**Get it:** download `xe-market-linux-x86_64` (or `-aarch64`) from the
[latest release](https://github.com/acidtumbleweed/xe-market/releases/latest), make it executable and run it:

```bash
chmod +x xe-market-linux-x86_64 && ./xe-market-linux-x86_64
```

It offers to add itself to your applications.

![Discover: every app in your lists](docs/screenshots/discover.png)

| | |
|---|---|
| ![An app's page, with its pictures](docs/screenshots/details.jpg) | ![Pictures full size](docs/screenshots/viewer.jpg) |

## What it does

- **Discover**: every app the sources list, with search and categories. Click one for its details.
- **Installed**: every phpxe-desktop app on this computer, however it was installed (by xe-market, by hand with
  `<app> --install`, or for everyone with `--system`). Open, update, uninstall (with or without its data).
  xe-market, xe-control and xe-widget come with phpxe-desktop: they're updated here but never uninstalled from here.
  Every time xe-market opens it reads its sources again and checks for updates; **Open** stays greyed out until it
  knows whether there's one. **Check for updates** (and ↻ Refresh, which is the same now) reads the lists afresh and asks each app's
  signature whether a newer file is out, in one go, and **Update all (n)** then
  updates every app that has one, one at a time (apps kept at an older version and installs for everyone are left
  alone; a failure is said and the rest go on). A
  command-line app (phpxe-desktop's console apps) is installed as a command on your PATH: instead of Open it has
  **Copy command**, to run it in a terminal (greyed out the same way).
- **Looking for updates by itself** (Installed tab, *Look for updates*): **Only when I ask**; **While xe-market is
  open** (the default: when it opens and every 3 hours while it runs); **Always, from the tray** (xe-market starts at
  login in the tray, keeps running there when its window closes, looks every few hours and sends a notification once
  per new version; the tray icon asks for attention while updates are out; Quit in the tray ends it). A banner under
  the header names what's out with **Update all**, and a look made in the tray shows in an open window by itself.
  The launcher calls `/api/tick` at start (`background.onStart`) and every 30 minutes (`background.timer`, phpxe-desktop
  0.5.24 or newer); `Updates` decides whether it's time.
- **Versions** (in an app's details): every version of it, to go back to an older one when an update goes wrong.
  An older version goes through every check below, like any install, and is **kept** there (no updates offered)
  until you choose **Let it update**. Its data stays as the newer version left it.
- **What's new**: each version says what changed (its listing's `changes`, or its GitHub release notes). With an
  update waiting, an app's details show every version between yours and the new one, so the fixes along the way show
  too; Versions has each one's changes.
- **Space**: a card shows the download size (from its list, or else its GitHub release); an installed app's details show the room it
  takes (its file, the copy it runs from, its cache, what it saved), and Installed shows the total.
- **What apps need**: an app can need the `phpxe-desktop` command at some version and other apps (phpxe-desktop's
  manifest `requires`). Before an install xe-market works out what has to come first and asks once: updating
  phpxe-desktop (its own `update`), or, when your other apps need the version you have, downloading the one this app
  needs and keeping it beside it (`~/.local/share/phpxe-desktop/versions`: the app runs with it, the others keep theirs;
  the phpxe library needs nothing, every app carries its own), installing a needed app, or moving one to a version that fits. phpxe-desktop keeps
  one copy of each app, so a needed app goes to the newest version that fits **every** installed app needing it, which
  can be an older one (it's then kept there, and newer versions those apps can't use are shown, not offered). A version
  whose needs can't be met together with what's installed is refused before anything is downloaded. The downloaded
  app's own manifest is checked again before it installs (a listing may say less; what it adds is fetched first).
  Uninstalling an app others need asks first, naming them. Details list what an app needs and what needs it.
- **Sources**: the apps lists it reads. It starts with the default market (`market/apps.json` in this repository); add
  anyone's list by its https:// address, order them (the first one that lists an app wins), remove them, or go back to
  the default.

## How an install is checked

Nothing of an app runs until all of these pass:

1. The listing names the publisher's **Ed25519 public keys** (a main key and, ideally, a backup key kept offline). An
   app without any is shown as *Not signed* and can't be installed.
2. The first install of an app id **pins those keys**. Later, the file must be signed by a pinned key, or by a new key
   that a pinned key **vouches for** (an `endorsed-by` line in the `.sig`, made with `phpxe-desktop key endorse`).
   That's how a publisher replaces a lost or leaked main key without bothering anyone: the backup vouches for the new
   key, and xe-market then pins the new key and drops the one the listing no longer names. A listing alone can never
   add a key. If a listing names none of the pinned keys, the app shows *Key changed* and nothing installs until you
   choose to trust its new keys.
3. The download's SHA-256 must be the one signed (and the listing's `sha256`, when it gives one), and the Ed25519
   signature must verify.
4. The file must be a phpxe-desktop app (its payload is read without running it) whose `phpxe-desktop.json` has the
   listed id, and not older than the installed version (unless you chose that version: then it must be exactly it).
   A list that says `"requires": ["packed"]` (the default market does) only installs apps whose code is packed
   (`build.protect` `pack`: one compressed phar, no PHP source unpacked onto your computer).
5. Then `<file> --install`: phpxe-desktop's own installer adds the command, the menu entry, the icon and file types,
   and `--uninstall` takes exactly those away again.

Signatures are made by `phpxe-desktop sign` / `build --sign` (see phpxe-desktop's README "Signing"). Apps installed for
everyone (`/opt`) are listed, but only an administrator can change them.

## On Windows

Discover has a **Works on** filter: This computer (the default), Linux, Windows or All, with how many listed apps
each holds. An app's details say which systems it has builds for.

xe-market comes with phpxe-desktop's installer (`install.ps1`) and is in the Start Menu; it keeps running in the
notification area (right-click its icon → Quit). It offers the apps whose listing has a Windows file
(`x86_64-windows`) and says "no build for this computer" for the rest. Installs go to
`%LOCALAPPDATA%\phpxe-desktop\apps\<id>`, with a Start Menu entry and a `<command>.cmd` on your PATH; downloads are
written without Windows' "mark of the web", so Smart App Control doesn't refuse them.

**When nothing updates or downloads**: a firewall that decides per program (Bitdefender's, for one) can refuse
xe-market's PHP any connection. The signs: the Sources panel says "Showing the copy that came with xe-market: the list
couldn't be read online", followed by the system's reason ("An attempt was made to access a socket in a way forbidden
by its access permissions"), and Check for updates names the apps it couldn't check with the same reason in red. Allow
the `php.exe` under `%LOCALAPPDATA%\phpxe-desktop\runtimes` in the firewall; the steps, and the other ways security
software gets in the way, are in [phpxe-desktop's Windows guide](https://github.com/acidtumbleweed/phpxe-desktop/blob/main/docs/WINDOWS.md#security-software). A failed read is never
silent: the window always says why.

## Hosting a market

A market is one JSON file served over https:// (a GitHub repository's raw file works). Publishing apps from your own
organisation, start to finish (your own GitHub account, keys, releases with xe-deploy, a list of your own or this one,
services other apps use, phpxe updates), with no access to acidtumbleweed's repositories: [docs/PUBLISHING.md](docs/PUBLISHING.md).

```json
{
    "format": "xe-market",
    "name": "My apps",
    "description": "What this list is.",
    "homepage": "https://example.com",
    "requires": ["packed"],
    "apps": [
        {
            "id": "com.example.notes",
            "name": "Notes",
            "summary": "One line for the card.",
            "description": "A paragraph for the details.",
            "publisher": "Example",
            "keys": ["<main public key: phpxe-desktop key public>", "<backup public key>"],
            "homepage": "https://example.com/notes",
            "repository": "https://github.com/example/notes",
            "icon": "https://example.com/notes.png",
            "screenshots": [
                { "url": "https://example.com/notes-1.png", "caption": "Your notes, side by side" },
                "https://example.com/notes-2.png"
            ],
            "license": "MIT",
            "categories": ["Office"],
            "kind": "window",
            "version": "1.2.0",
            "changes": "- Fixed: notes with emoji in the title didn't save\n- Search finds words inside links",
            "requires": { "phpxe-desktop": ">=0.5.7", "com.example.agent": "^0.2" },
            "downloads": {
                "x86_64": { "url": "https://github.com/example/notes/releases/latest/download/notes-linux-x86_64" },
                "aarch64": { "url": "https://…", "sig": "https://…/notes-linux-aarch64.sig", "sha256": "…", "size": 41000000 }
            },
            "build": "bundled",
            "builds": {
                "fetched": { "x86_64": { "url": "https://github.com/example/notes/releases/latest/download/notes-fetched-linux-x86_64" } }
            }
        }
    ]
}
```

- Required: `format`, and per app `id` (the app's `phpxe-desktop.json` id), `name`, and at least one download with an
  https `url`, keyed by the computer it runs on: `x86_64` / `aarch64` are Linux (as the first listings were written),
  `x86_64-windows` (and `aarch64-windows`) Windows; xe-market takes the key for the computer it runs on and says "no
  build for this computer" otherwise. Windows files are named `<command>-windows-x86_64.exe` (`-fetched-`/`-system-`
  the same way); `php bin/market.php builds` adds the Windows download to a listing once the app's latest release
  carries it. Without `keys` it's listed but can't be installed (an older single `key` is read as a list of one).
- `sig` defaults to `<url>.sig`. `sha256`, `size` and `version` are optional: with a `releases/latest/download/…` URL
  and no `version`, the list never needs changing for a new release (the signature says whether an installed copy is
  current). With `version`, updates are seen without asking anything online.
- `icon`: PNG, JPEG or WebP over https.
- `screenshots` (optional): up to 8, each `{url, caption}` or just the URL; PNG, JPEG or WebP over https, at most 6 MB
  each. They're shown in the app's details (click one for the viewer). xe-market fetches them itself, so the page
  never loads anything from elsewhere; one that isn't an image is left out. About 1600–2400 px wide reads well.
- `kind` (optional): `console` for a command-line app (phpxe-desktop's `"kind": "console"`), shown as Command-line;
  anything else is a window app. Once installed, the file's own manifest and install record decide.
- **Kinds of file** (optional): an app can be released as more than one kind of file, which differ in how they carry
  PHP (phpxe-desktop's `build.mode`): `bundled` (PHP inside: the biggest, runs anywhere), `fetched` (no PHP inside: the
  newest PHP on the computer that fits, else one downloaded once and shared) and `system` (this computer's PHP).
  `build` says what `downloads` is (`bundled` when left out); `builds` lists the others, each like `downloads`. A
  `versions` entry takes `builds` too. People choose per app under "How it carries PHP" (remembered; until they do, the kind of the file
  already installed when the listing offers it, else the publisher's `build`); an installed app switches with **Switch to …** (the same app as the other kind of file: its
  data stays), and **Switch every app to …** on the Installed tab does that for every app that offers it. With GitHub
  links, older versions are found by the chosen kind's file names.
- `requires: ["packed"]` (optional, for the whole list): installs refuse an app whose file doesn't carry its code packed.
- **Versions**: with GitHub's `releases/latest/download/<file>` links, every release of that repository that has the
  same files (and their `.sig`) is offered as a version to go back to (asked from GitHub's API, once an hour). Elsewhere,
  list them: `"versions": [{ "version": "1.1.0", "published": "2026-11-01", "downloads": { "x86_64": { "url": "…" } } }]`
  (newest first, at most 30).
- `changes` (optional, per version): what changed, plain text up to 6000 characters; lines stay lines ("- Fixed: …"
  lists read well). Shown as text, never HTML. For GitHub releases the release notes are used.
- `requires` (optional, per version): what that version needs, as in its `phpxe-desktop.json`: `"phpxe-desktop"` and
  other apps' ids, each a version range (`>=0.5`, `^1.2`, `>=1 <2`, `a || b`). Listing it lets xe-market plan before
  downloading; the file's own manifest is checked either way.
- A `versions` entry takes `changes` and `requires` too; the top-level ones belong to the top-level `version`.
- Everything is cleaned: unknown keys are ignored, text is cut to size, links must be https, an entry that doesn't
  qualify is left out.

`php bin/market.php check [file]` reads every listed app's signature and checks it against the list's keys (and warns
about apps without a backup key); `php bin/market.php keys [file] [--backup <public key>]` fills in missing keys from the
published signatures and adds a backup key (do it once, after a publisher's first signed release, and confirm the keys
with them). `php bin/market.php builds [file]` adds the fetched and system files (`builds`) of every app whose latest
release carries them, signed, for each arch it lists; run it after releases that add them.

### Keys for publishers

Sign with a main key (`phpxe-desktop key new`, in CI as the secret `PHPXE_SIGNING_KEY`), and make a backup key once that
never leaves an offline place (`phpxe-desktop key new /media/usb/backup.key`). List both. If the main key is lost or
leaked: make a new main key, run `phpxe-desktop key endorse <new public key> /media/usb/backup.key`, put the printed line
in the repository variable `PHPXE_SIGNING_ENDORSEMENTS` (it isn't secret) and the new key in the secret, release, and
change the listing's keys to `[new, backup]`. See phpxe-desktop's README "A backup key".

### Adding an app to the default market

Open a pull request that adds an entry to `market/apps.json`. The app must be a phpxe-desktop app, released with
signed files whose code is packed (`"build": { "protect": "pack" }`), and its listing's key must be the one its releases are signed with (`php bin/market.php check` says).
It's the one step of [docs/PUBLISHING.md](docs/PUBLISHING.md) that goes through this repository; a market of your own needs none.

## Develop

```bash
composer install
composer build                      # pages/ → build/
composer test                       # php tests/run.php
php -S 127.0.0.1:8170 -t public      # in a browser (no router script)
phpxe-desktop run .                 # in a window
```

Env `XEMARKET_DATA` / `XEMARKET_CACHE` move its settings and cache when it runs in a browser (in the app they're
phpxe-desktop's data and cache folders).

| Path | What |
| --- | --- |
| `public/index.php` | The front controller: the page, `/api/*`, `/icon`, `/screenshot` |
| `public/js/market.js`, `public/app.css` | The page (Discover, Installed, Sources, details, progress) |
| `pages/`, `components/` | phpxe templates (`composer build` → `build/`) |
| `src/Market.php` | Sources, reading and cleaning lists (`Clean()`), the bundled copy |
| `src/Updates.php` | Looking for updates by itself: the setting, ticks, notifications, the tray |
| `src/Apps.php` | Install (every check above), uninstall, open, trust a new key, updates, progress, icons and screenshots |
| `src/Signature.php` | phpxe-desktop's `.sig` format, checked with sodium (sodium_compat when missing) |
| `src/Payload.php` | Reads an app file's `phpxe-desktop.json` without running it |
| `src/Installed.php` | The apps on this computer (phpxe-desktop's `installed.json` records) |
| `src/Http.php`, `src/Proc.php`, `src/Settings.php` | Downloads (https only), running apps (argv, clean env), settings |
| `market/apps.json` | The default market |
| `bin/market.php` | Checking a market list, filling in keys and kinds of file |
| `bin/release.sh`, `.github/workflows/release.yml` | Releases: one signed file per architecture on a `v*` tag |

## Releases

Push a tag `v<version>` (the same as `phpxe-desktop.json`'s `"version"`): GitHub Actions builds
`xe-market-linux-x86_64` and `-aarch64` with their own PHP and attaches them to a release. The code is packed
(`build.protect` = pack). With a repository secret `PHPXE_SIGNING_KEY` (the hex in
`~/.config/phpxe-desktop/signing.key`, made with `phpxe-desktop key new`) each file also gets a `.sig`, carrying the
endorsements in the repository variable `PHPXE_SIGNING_ENDORSEMENTS` when there are any.
