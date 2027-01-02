# xe-market: notes for Claude

A phpxe-desktop app that installs phpxe-desktop apps (README.md has the map). PHP 8.2+, phpxe templates (pages/,
components/ → build/ by `composer build`), plain JS in public/js/market.js, settings in a JSON file. No framework.

- **Nothing of an app runs before every check passes** (`Apps::Install`, in this order): listed keys; a pinned key among
  them (`keys` setting = id => keys); the .sig's signer acceptable (`Accepts`: pinned or vouched for by a pinned key;
  first install: listed); listing sha256 (if any) = the signed one; download; `Signature::Check` (sha256 + Ed25519 +
  `vouched` = signer + endorsers whose `endorsed-by` verifies) then `Accepts` again; `Payload::Manifest` id = listed,
  not older; `<file> --install`; pin `NextPinned()` (a listing never adds a key; a vouched-for rotation drops keys the
  listing dropped). `Trust()` = the listing's keys, only by the person. Keep the order and every refusal a test.
- **Needs** (`Needs`, `Command`, `Range`, `NeedsException`): apps' `requires` (phpxe-desktop manifest; listing
  `requires` per version, `Market::Requires`; installed ones from installed.json, else the file's manifest:
  `Installed::Requires/NeededBy`). `Needs::Plan` = steps (the command first: `Command::Update` = `phpxe-desktop update [--version]`, or `keep` = `Command::Keep` (`update --version v<x> --keep`) when the release this app needs can't serve the apps using the shared one; kept copies (`Kept`, `Serving`) count as met; `Releases()` from GitHub, unknown = update newest;
  then apps deepest first, each at the newest signed, non-prerelease version fitting EVERY installed app needing it, held
  when not the newest) + problems (any = refused before anything downloads). `Apps::InstallWithNeeds` runs a plan, then
  `Install`, which refuses a version breaking an installed app that needs it and throws NeedsException `unmet` when the
  downloaded manifest needs more (fetched, then installed again once). `Uninstall` throws `needed` unless
  `evenIfNeeded`. View: `requires`, `neededBy`, `blocked` (an update some app can't use: never `update`). Routes answer
  NeedsException as 409 with `kind`/`details`. `Range` = phpxe-desktop's version.rs rules: keep them alike. Keep the
  Needs test green.
- **Changes**: `Market::Changes` (plain text, lines kept, `MAX_CHANGES`) per version (listing `changes`, GitHub
  release `body`); `WithCurrent` lets the top-level version's requires/changes stand for that version. The page shows
  them with textContent in `white-space: pre-line` (What's new since the installed version, each version's Changes).
- **Packed lists**: a list with `"requires": ["packed"]` (market/apps.json has it) gives its apps `packed`; `Install`
  refuses a file that isn't `Payload::Packed` (app/app.phar + only the manifest and icon beside it).
- **Versions** = `Market::Versions` (the listing's `versions`, else GitHub releases of the repo its
  `releases/latest/download/<file>` links name, cached `FRESH` in releases-<sha1>.json; unsigned ones shown, not
  installable). `Install($id, …, $version)` = that version's files, every check, manifest version must equal it, and
  setting `held` (id => version) until `Release()`/a normal install/uninstall; held apps get no `update`/CheckUpdates.
- **Kinds of file** (`Market::BUILDS` bundled|fetched|system = phpxe-desktop's build.mode): listing `build` (what
  `downloads` is) + `builds` (kind => downloads, also per version) → `Clean` `builds` (default first), `defaultBuild`.
  `Market::Apps()` hands every app out as the person's choice (setting `build` id => kind, `Choose`/`Chosen`,
  POST /api/build, or `build` on POST /api/install) via `WithBuild` (its downloads and versions; GitHub versions by
  that kind's asset names), so Install/Needs/Versions/Sizes need nothing more. `Payload::Build` reads a file's kind
  (fetch.json / runtime/runtime.json); View: `build`, `builds` (kinds with a file here + sizes), `installed.build`;
  `from` records it. **Nothing chosen + an installed file of another listed kind (installed by hand, or before kinds
  existed) = that kind is adopted as the choice** (`Apps::AdoptKinds`, in View and CheckUpdates), so its updates are its
  own kind's and it never stands as a switch nobody asked for. Switching = installing the chosen kind over the installed one (same version; held stays held);
  `CheckUpdates` never calls a waiting switch an update. Page: "How it carries PHP" (`buildBox`), Switch to …,
  Installed tab's Switch every app to … (`switchAll`, one install at a time; Update all (`updateAll`) works the same over `updatable()`: `hasUpdate`, not held, not system). Keep the Builds test green.
- **Listings are other people's data**: every entry goes through `Market::Clean()` (ids like phpxe-desktop's, https
  links only, arches `ARCHES`, text cut to size); the page builds everything with textContent (`h()` in market.js),
  never innerHTML. Icons only PNG/JPEG/WebP by magic bytes (`Apps::ImageType`), failures remembered (`.miss`).
- **Apps that come with phpxe-desktop** = `Apps::SYSTEM` (xe-market, xe-control, xe-widget; install.sh installs them): updated like
  any app, `Uninstall` refuses them, View marks them `builtin` (no Uninstall button, tag "Comes with phpxe-desktop").
- **Installed apps** = phpxe-desktop's own records (`Installed`: $XDG_DATA_HOME/phpxe-desktop/apps/*/installed.json,
  /opt/phpxe-desktop/*; on Windows `%LOCALAPPDATA%\phpxe-desktop\apps`, Program Files: every folder through
  `Phpxe\Desktop\Places`, the record's `name` and its `.ico` stand in for the .desktop entry and the hicolor icon):
  keep it in step with phpxe-desktop's install.rs. **Both systems**: `Market::Arch()` = this computer's `downloads`
  key (`x86_64`/`aarch64` = Linux, `x86_64-windows`; `Market::ARCHES`), `Command::Path/Store/Kept` through `Places`
  (`Which`, `BinDir`, `VersionStore`, `Exe`, `Runs`), downloads are saved as `<id>.exe` on Windows, `Proc::Start`
  goes through `Desktop::Start` inside the app (the launcher starts it: a program PHP starts itself dies with the app
  on Windows) and `Proc::Null()` is `/dev/null` or `NUL`; bin/market.php's `builds` knows `-windows-<arch>.exe` names. Uninstall = `<file> --uninstall [--purge]` (console apps: `--phpxe-*`);
  a record whose file is gone is removed by its `files` list. System installs are never changed (sudo).
- **Programs** = `Proc` (argv, never a shell; `Env()` drops PHPXE_* and our bundled PHP's settings, so the app being
  installed finds its own). Opening = `setsid -f`.
- **Console apps** (phpxe-desktop `"kind": "console"`): their own options are `--phpxe-install`/`--phpxe-uninstall`/
  `--phpxe-purge` (every other argument is the app's), chosen from the manifest (Install) or the record's `kind`
  (Uninstall); `Installed` reads `kind`/`command` and, with no .desktop, the name from the file's manifest; `Open`
  refuses them (the page shows Copy command). Listing `kind` is only for the card before install.
- **Updates by themselves** = `Updates` (setting `updates` off|open|always, default open; <cache>/updates.json = at,
  updates, error, `told` (id@version already notified)): `Check()` = `ReadAll(true)` + `Apps::CheckUpdates` (POST
  /api/updates, the page's Check for updates and ↻ Refresh); `Tick($start)` from the launcher (manifest
  `background.onStart` /api/tick?start=1, `background.timer` /api/tick every 30 min: needs phpxe-desktop ≥ 0.5.24 to
  build) looks when due (`EVERY`), `Tell()` notifies once per version + tray tooltip/attention; `unchecked` (id => name/why: an installed app whose
  latest signature couldn't be read or isn't by its listing's keys; the page's Check for updates says so in red and
  the Installed tab's line shows it: an app the check couldn't judge is never called up to date); `SetMode` sets
  phpxe-desktop's `app.keepRunning` + `app.autostart` (always = on); everything reaches phpxe-desktop through
  `Desktop::Call` (the bundled library may be older); tests set `Updates::$desktop`. Install/uninstall `Forget($id)`.
  Page: `[data-update-mode]`, `[data-update-banner]`, `pollStatus()` (every minute + focus) redraws when `at` changes.
- **Space** = `Storage::Of` (an installed app's file + <cache>/<id>/versions (the copy it runs from; its shared PHP in <cache>/phpxe-desktop/runtimes is `php`, outside `total`, counted once via `Storage::Shared`) + the rest of its cache +
  <data>/<id>; read only, `MAX_FILES`), GET /api/storage[?id=]; cards show the download size before install (a listing's `size`, else `Apps::Sizes` from its GitHub release via `Market::Versions`, GET /api/sizes, fetched after the page is up).
- **HTTP** = `Http` (https only, redirects followed; tests set `Http::$transport`; `Http::$lastError` = why the last
  read brought nothing, in the system's words (`Reason()` joins PHP's warnings for one failed open: a firewall's "An
  attempt was made to access a socket in a way forbidden by its access permissions", a TLS failure, "it answered 404"),
  shown by `Market::Read`'s copy line (`why`), `Download`'s error and `CheckUpdates`' `unchecked`: a failed read is never
  silent). Installs are one long POST
  (`ignore_user_abort`, no time limit) while the page polls GET /api/progress (<cache>/progress/<sha1 id>.json).
- POSTs need header `X-Xe-Market: 1` and a local Host. The page has a CSP (self only).
- **The default market** = market/apps.json, read from this repo's raw main branch (`Market::DEFAULT_SOURCES`), the
  bundled copy when that can't be read. An app there needs `key` (bin/market.php keys/check; `builds` adds fetched/system files once a latest release has them). Format in the README.
  docs/PUBLISHING.md = how another organisation publishes with no access here (xe-developer writes release.yml,
  bin/release.sh and a scheduled phpxe-update.yml into every app → xe-deploy keys/release → a list of theirs or a PR
  here; phpxe's notify only reaches its own account's repositories): keep it true when any of those flows changes.
- Tests (must stay green): `composer test` on Linux and Windows (on Linux with phpxe-desktop on PATH or env
  PHPXE_DESKTOP it also builds, signs, installs and uninstalls a real app; HOME/XDG_* and, on Windows, USERPROFILE/
  APPDATA/LOCALAPPDATA/ProgramData/ProgramFiles point at a temp folder, and the run stops if `Places::AppsDir()` isn't
  under it: a test must never touch this computer's apps. The fake apps are shell scripts with a payload; Windows can't
  start those, so there `Proc::$runner` = `run_app()` does their install/uninstall in PHP, and anything that isn't a
  fake runs for real: use `run_app($argv)`, never `Proc::Run` with the runner nulled, when a test runs a fake itself). Browser: `php -S 127.0.0.1:8170 -t public`
  (no router script) with `XEMARKET_DATA`/`XEMARKET_CACHE`/`HOME` in a scratch folder + Playwright. A real window:
  `phpxe-desktop build . --mode system -o /tmp/x`, then xvfb-run with `.install-declined` in its data folder.
- **The phpxe-desktop PHP library comes from composer.lock**, not from the untracked vendor/ folder: a change that needs newer
  `php/src` code (`Places`, `Desktop::Start`…) needs `composer update acidtumbleweed/phpxe-desktop` and the lock committed
  before the release, else the built app throws "Class … not found" while the checkout works.
- **Works on filter** (Discover): `Market::Systems($downloads)` = linux and/or windows from the listing's keys; each app
  carries `systems` + `forThis`, the list `system`; market.js `worksOn(app, state.system)` (here | linux | windows |
  all, kept in localStorage `xe-market-system`; installed apps always show).
