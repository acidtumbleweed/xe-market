# xe-market: notes for Claude

A phpxe-desktop app that installs phpxe-desktop apps (README.md has the map). PHP 8.2+, phpxe templates (pages/,
components/ → build/ by `composer build`), plain JS in public/js/market.js, settings in a JSON file. No framework.

- **Nothing of an app runs before every check passes** (`Apps::Install`, in this order): a listed key; the pinned key
  (`keys` setting, set on the first install, changed only by `Trust()`); the .sig's key = the listing's; listing sha256
  (if any) = the signed one; download; `Signature::Check` (sha256 + Ed25519); `Payload::Manifest` id = the listed id,
  not older than installed; then `<file> --install`. Keep that order and keep every refusal a test in tests/run.php.
- **Listings are other people's data**: every entry goes through `Market::Clean()` (ids like phpxe-desktop's, https
  links only, arches `ARCHES`, text cut to size); the page builds everything with textContent (`h()` in market.js),
  never innerHTML. Icons only PNG/JPEG/WebP by magic bytes (`Apps::ImageType`), failures remembered (`.miss`).
- **Installed apps** = phpxe-desktop's own records (`Installed`: $XDG_DATA_HOME/phpxe-desktop/apps/*/installed.json,
  /opt/phpxe-desktop/*): keep it in step with phpxe-desktop's install.rs. Uninstall = `<file> --uninstall [--purge]`;
  a record whose file is gone is removed by its `files` list. System installs are never changed (sudo).
- **Programs** = `Proc` (argv, never a shell; `Env()` drops PHPXE_* and our bundled PHP's settings, so the app being
  installed finds its own). Opening = `setsid -f`.
- **HTTP** = `Http` (https only, redirects followed; tests set `Http::$transport`). Installs are one long POST
  (`ignore_user_abort`, no time limit) while the page polls GET /api/progress (<cache>/progress/<sha1 id>.json).
- POSTs need header `X-Xe-Market: 1` and a local Host. The page has a CSP (self only).
- **The default market** = market/apps.json, read from this repo's raw main branch (`Market::DEFAULT_SOURCES`), the
  bundled copy when that can't be read. An app there needs `key` (bin/market.php keys/check). Format in the README.
- Tests (must stay green): `composer test` (with phpxe-desktop on PATH or env PHPXE_DESKTOP it also builds, signs,
  installs and uninstalls a real app; HOME/XDG_* point at a temp folder). Browser: `php -S 127.0.0.1:8170 -t public`
  (no router script) with `XEMARKET_DATA`/`XEMARKET_CACHE`/`HOME` in a scratch folder + Playwright. A real window:
  `phpxe-desktop build . --mode system -o /tmp/x`, then xvfb-run with `.install-declined` in its data folder.
