# Publishing apps from your own organisation

For a team that makes phpxe-desktop apps and wants people to get them through xe-market, with its own GitHub account
or organisation and **no access to acidtumbleweed's repositories**. Everything below reads acidtumbleweed's public
releases and files; nothing writes there. The one step that does go through acidtumbleweed, a pull request that
lists your app in the default market (section 5), is optional: a market of your own (section 4) needs none.

The whole path:

```
install.sh (phpxe-desktop, xe-market, xe-control, xe-widget)  →  xe-market installs xe-developer and xe-deploy
  └► xe-developer: New app → your own id; its release files and build.protect "pack" come with it
        └► Put it on GitHub… (your account or organisation/name, topic built-with-phpxe); xe-deploy: Signing keys → the secret on your repository
              └► xe-deploy: Release vX → the tag → GitHub builds and signs the files → the release
                    └► your apps.json (your keys, releases/latest links) at an https address → people: Sources → Add source
                          (or a pull request adding the entry to market/apps.json here)
```

## What you use of acidtumbleweed's

| | How | Access |
|---|---|---|
| phpxe-desktop, the launcher and the command | its public releases: `install.sh`, `phpxe-desktop update`; your release workflow downloads it the same way | read |
| xe-market, xe-control, xe-widget | installed by `install.sh` from their public releases | read |
| xe-developer, xe-deploy, xe-agent | installed from xe-market (the default list) | read |
| phpxe and phpxe-desktop's PHP library | Composer packages from the public repositories: an app requires `"acidtumbleweed/phpxe": "dev-main"` and `"acidtumbleweed/phpxe-desktop": "dev-main"`, with their `vcs` repositories in composer.json (the template has them) | read |
| Static PHP runtimes, what a bundled build carries | phpxe-desktop's "runtimes" release, or static-php.dev; `bin/release.sh` fetches one in CI | read |
| phpxe's shared update workflow, `update-phpxe.yml` | called from a workflow in your repository: a reusable workflow in a public repository can be called from any repository | read |
| The default lists: `market/apps.json` here, `marketplace/plugins.json` in xe-developer | read by everyone's xe-market and xe-developer; a pull request adds an entry | a pull request, optional |

Not needed: xe-developer's Runtimes page has **Start the workflow on GitHub** (phpxe-desktop's Static PHP workflow).
That runs in acidtumbleweed/phpxe-desktop, so only its owner can start it. The runtimes it makes are already
published, and static-php.dev is the other source; xe-developer takes either.

## 1. A computer to work on

```bash
curl -fsSL https://raw.githubusercontent.com/acidtumbleweed/phpxe-desktop/main/install.sh | bash -s -- --dev
```

phpxe-desktop, the libraries app windows need, xe-market, xe-control and xe-widget; with `--dev` also the build tools,
PHP with the extensions apps use, and Composer. Then, in xe-market, install **xe-developer** (making apps) and
**xe-deploy** (releasing them), and **xe-agent** if you want xe-developer's assistant or a keys vault on a drive.

GitHub's `gh`, signed in to **your** account (xe-developer's GitHub page does it: `gh auth login`). Everything
xe-developer and xe-deploy do on GitHub happens as you, on your repositories.

## 2. Make the app

xe-developer → **New app or site**, from a template. Yours to choose:

- **The id**: a reverse domain name of yours, `com.yourcompany.notes` (letters, digits, `-`, `_` and dots). Ids are
  how xe-market tells apps apart and remembers each one's keys, so never take someone else's.
- **In `phpxe-desktop.json`**: xe-developer sets `"build": { "protect": "pack" }` for you, so the file carries the
  code in one phar and no source is unpacked onto anyone's computer (the default market only installs packed apps,
  `"requires": ["packed"]`, and xe-deploy refuses to release an unpacked one). `"install": { "prompt": true }` makes a
  downloaded file offer to install itself.

**Put it on GitHub…** on the app's Git tab (after the first commit) creates the repository from the folder, on your
account or as `organisation/name`, pushes, and gives it the topic `built-with-phpxe`.

## 3. Release files that xe-market will install

Three files your repository needs. xe-developer writes them: a desktop app made there has them from the start, and
an app from before gets them with **Add release files** on its page (nothing already there is touched). They are the
same files every xe-* app has ([xe-vault](https://github.com/acidtumbleweed/xe-vault) is a small one to compare with).

- `bin/release.sh`: builds `<command>-linux-<arch>` (its own PHP inside), `<command>-fetched-linux-<arch>` and
  `<command>-system-linux-<arch>`, each with `.sha256` and, when signed, `.sig`, and on x86_64 the Windows files
  `<command>-windows-x86_64.exe` and `<command>-fetched-windows-x86_64.exe` (phpxe-desktop releases after 0.5.34 build them
  for Windows from Linux). Works on your own computer too.
- `.github/workflows/release.yml`: on a pushed tag `v<version>`, builds on an x86_64 and an aarch64 runner (it
  downloads phpxe-desktop's release, checks it and runs `bin/release.sh`) and attaches everything to a GitHub release.
  It needs the repository's own token and the secret below, nothing else. xe-developer also keeps `bin/release.sh`
  and `dist/` in `build.exclude`, so neither is shipped inside the app.
- `.github/workflows/phpxe-update.yml`: section 7.

**Keys.** xe-deploy → 🔑 **Signing keys**: make the main key (`~/.config/phpxe-desktop/signing.key`) and **Save the
main key** to a drive; **Make the backup key here** makes the backup straight on a drive, where it stays: never on a
working computer, never in CI. Then, for each repository, **Set the secret**: `PHPXE_SIGNING_KEY` on your repository
through `gh` (the key goes to gh on its input, never on a command line). **For your listings** shows the
`"keys": [main, backup]` line for section 4. If the main key is ever lost or leaked, **Replace the main key…**: the
backup vouches for the new key (and the repository variable `PHPXE_SIGNING_ENDORSEMENTS` is set), so every install
that pinned your keys accepts the new one with nobody doing anything. phpxe-desktop's README "Signing" and "A backup
key" has the commands behind it.

**Release.** The app's 🚀 Release in xe-developer opens xe-deploy. It asks for the version and the notes, then checks
(main branch, nothing uncommitted, not behind GitHub, version newer than the last, the workflow the tag will start
and whether it can see `PHPXE_SIGNING_KEY`: a missing secret, or an unpacked build, is refused), writes the version,
commits, tags `v<version>`, pushes, follows the GitHub build and puts your notes at the top of the release. xe-market
shows those notes as What's new.

## 4. Your own market: a list people add

A market is one JSON file over https; a file in a repository of yours works, by its raw address
(`https://raw.githubusercontent.com/<you>/<repo>/main/apps.json`). Every field is in the README, "Hosting a market";
the smallest useful entry for an app released on GitHub:

```json
{
    "format": "xe-market",
    "name": "Your Company",
    "requires": ["packed"],
    "apps": [
        {
            "id": "com.yourcompany.notes",
            "name": "Notes",
            "summary": "One line for the card.",
            "description": "A paragraph for the details.",
            "publisher": "Your Company",
            "keys": ["<main public key>", "<backup public key>"],
            "homepage": "https://github.com/yourcompany/notes",
            "repository": "https://github.com/yourcompany/notes",
            "icon": "https://raw.githubusercontent.com/yourcompany/notes/main/icon.png",
            "license": "MIT",
            "categories": ["Office"],
            "downloads": {
                "x86_64": { "url": "https://github.com/yourcompany/notes/releases/latest/download/notes-linux-x86_64" },
                "aarch64": { "url": "https://github.com/yourcompany/notes/releases/latest/download/notes-linux-aarch64" }
            },
            "builds": {
                "fetched": {
                    "x86_64": { "url": "https://github.com/yourcompany/notes/releases/latest/download/notes-fetched-linux-x86_64" },
                    "aarch64": { "url": "https://github.com/yourcompany/notes/releases/latest/download/notes-fetched-linux-aarch64" }
                },
                "system": {
                    "x86_64": { "url": "https://github.com/yourcompany/notes/releases/latest/download/notes-system-linux-x86_64" },
                    "aarch64": { "url": "https://github.com/yourcompany/notes/releases/latest/download/notes-system-linux-aarch64" }
                }
            }
        }
    ]
}
```

With `releases/latest/download/…` links the file never changes for a new release: xe-market asks each app's
signature whether a newer file is out, offers every release of the repository as a version to go back to, and shows
the release notes. The tools here work on any list: clone xe-market, `composer install`, then
`php bin/market.php check apps.json` (every app's signature against the list's keys), `php bin/market.php keys
apps.json --backup <public key>` (fills in the keys from the published `.sig` after a first signed release) and
`php bin/market.php builds apps.json` (adds the fetched and system files a latest release carries).

People add it in xe-market → **Sources** → the address → **Add source**. Sources are in order and the first that lists
an id wins; the first install of an app pins your keys for its id. From then on installs, updates, the kinds of file,
earlier versions and What's new all come from your releases, with nothing of yours to keep in step.

Reach: xe-market fetches over https with no sign-in, so the list, icons, screenshots and release files have to be
publicly reachable (a private repository's release files aren't). Software you sell is downloaded in the open and
asks for its licence itself. A list meant for your own computers only can sit on an internal https server: any https
address works.

## 5. Optional: the default market

Open a pull request here adding your entry to `market/apps.json` (README, "Adding an app to the default market"): a
phpxe-desktop app, signed, packed, `keys` the ones its releases are signed with (`php bin/market.php check` says).
That review is the only thing in this whole path that goes through acidtumbleweed.

## 6. A service other apps use

xe-agent, xe-widget and xe-cron are apps other apps talk to. Yours would be the same: `"localApi": ["/v1/"]` in the
manifest opens those paths to other programs of the same user (phpxe-desktop's README, "A local API"), a PHP client
class in your repository talks to it, and an app that uses it puts your id in its `requires`, so xe-market installs
or updates your app before it and warns before removing it (README, "How an install is checked").

Other developers add it from xe-developer through a **plugins list** of yours, a JSON file over https
(xe-developer's README, "Plugin marketplace", has the format): an entry with `"kind": "service"`, `name` = your app
id, `client` = the raw address of the client file, and a `constraint`. They add your list under Plugins → **Sources**;
**Add** then puts your id in their manifest's `requires` and the client into their `lib/`. Components and libraries
you make go in the same list as `components` or `library` entries (Composer packages: on Packagist, or `repository`
and `constraint`). xe-developer's default plugins list takes a pull request, like the market: optional.

## 7. Keeping up with phpxe

Each repository has `.github/workflows/phpxe-update.yml` (xe-developer wrote it), which calls phpxe's shared workflow:
it updates phpxe in `composer.lock`, runs your check and opens a pull request (phpxe's docs/UPDATES.md has the
inputs). When phpxe is released, its notify workflow wakes the repositories it knows with a `repository_dispatch`: the
ones in its consumer file and the ones **of its own account** carrying the topic `built-with-phpxe` (it lists
`user/repos`, and a dispatch needs write access to the repository it wakes). So your repositories aren't woken by it,
whatever their topics, which is why the file xe-developer writes also runs on a schedule; a run with nothing new ends
without doing anything. The file, in short:

```yaml
name: phpxe update

on:
  schedule:
    - cron: '17 6 * * 1'      # Mondays
  workflow_dispatch:

jobs:
  update:
    uses: acidtumbleweed/phpxe/.github/workflows/update-phpxe.yml@main
    permissions:
      contents: write
      pull-requests: write
    with:
      extensions: sodium, mbstring   # the manifest's php.extensions
      test: composer test            # composer build until composer.json has a test script
      merge: false                   # you look at the pull request before it goes in
```

Once per repository: Settings → Actions → General → Workflow permissions → **Allow GitHub Actions to create and
approve pull requests**. GitHub pauses scheduled workflows in a repository with no activity for 60 days; a push, or
a run by hand from the Actions tab, starts them again. After a round of merged updates, xe-deploy's **Release
several…** releases every app with something new, one after another.
