# xe-market: notes for Claude

A phpxe-desktop app that installs phpxe-desktop apps (README.md has the map). PHP 8.2+, phpxe templates (pages/,
components/ → build/ by `composer build`), plain JS in public/js/market.js, settings in a JSON file. No framework.

- **Nothing of an app runs before every check passes** (`Apps::Install`, in this order): listed keys; a pinned key among
  them (`keys` setting = id => keys); the .sig's signer acceptable (`Accepts`: pinned or vouched for by a pinned key;
  first install: listed); listing sha256 (if any) = the signed one; download; `Signature::Check` (sha256 + Ed25519 +
  `vouched` = signer + endorsers whose `endorsed-by` verifies) then `Accepts` again; `Payload::Manifest` id = listed,
  not older; `<file> --install`; pin `NextPinned()` (a listing never adds a key; a vouched-for rotation drops keys the
  listing dropped). `Trust()` = the listing's keys, only by the person. Keep the order and every refusal a test.
- **Packed lists**: a list with `"requires": ["packed"]` (market/apps.json has it) gives its apps `packed`; `Install`
  refuses a file that isn't `Payload::Packed` (app/app.phar + only the manifest and icon beside it).
- **Versions** = `Market::Versions` (the listing's `versions`, else GitHub releases of the repo its
  `releases/latest/download/<file>` links name, cached `FRESH` in releases-<sha1>.json; unsigned ones shown, not
  installable). `Install($id, …, $version)` = that version's files, every check, manifest version must equal it, and
  setting `held` (id => version) until `Release()`/a normal install/uninstall; held apps get no `update`/CheckUpdates.
- **Listings are other people's data**: every entry goes through `Market::Clean()` (ids like phpxe-desktop's, https
  links only, arches `ARCHES`, text cut to size); the page builds everything with textContent (`h()` in market.js),
  never innerHTML. Icons only PNG/JPEG/WebP by magic bytes (`Apps::ImageType`), failures remembered (`.miss`).
- **Apps that come with phpxe-desktop** = `Apps::SYSTEM` (xe-market, xe-control; install.sh installs both): updated like
  any app, `Uninstall` refuses them, View marks them `builtin` (no Uninstall button, tag "Comes with phpxe-desktop").
- **Installed apps** = phpxe-desktop's own records (`Installed`: $XDG_DATA_HOME/phpxe-desktop/apps/*/installed.json,
  /opt/phpxe-desktop/*): keep it in step with phpxe-desktop's install.rs. Uninstall = `<file> --uninstall [--purge]` (console apps: `--phpxe-*`);
  a record whose file is gone is removed by its `files` list. System installs are never changed (sudo).
- **Programs** = `Proc` (argv, never a shell; `Env()` drops PHPXE_* and our bundled PHP's settings, so the app being
  installed finds its own). Opening = `setsid -f`.
- **Console apps** (phpxe-desktop `"kind": "console"`): their own options are `--phpxe-install`/`--phpxe-uninstall`/
  `--phpxe-purge` (every other argument is the app's), chosen from the manifest (Install) or the record's `kind`
  (Uninstall); `Installed` reads `kind`/`command` and, with no .desktop, the name from the file's manifest; `Open`
  refuses them (the page shows Copy command). Listing `kind` is only for the card before install.
- **HTTP** = `Http` (https only, redirects followed; tests set `Http::$transport`). Installs are one long POST
  (`ignore_user_abort`, no time limit) while the page polls GET /api/progress (<cache>/progress/<sha1 id>.json).
- POSTs need header `X-Xe-Market: 1` and a local Host. The page has a CSP (self only).
- **The default market** = market/apps.json, read from this repo's raw main branch (`Market::DEFAULT_SOURCES`), the
  bundled copy when that can't be read. An app there needs `key` (bin/market.php keys/check). Format in the README.
- Tests (must stay green): `composer test` (with phpxe-desktop on PATH or env PHPXE_DESKTOP it also builds, signs,
  installs and uninstalls a real app; HOME/XDG_* point at a temp folder). Browser: `php -S 127.0.0.1:8170 -t public`
  (no router script) with `XEMARKET_DATA`/`XEMARKET_CACHE`/`HOME` in a scratch folder + Playwright. A real window:
  `phpxe-desktop build . --mode system -o /tmp/x`, then xvfb-run with `.install-declined` in its data folder.
