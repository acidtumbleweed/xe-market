// xe-market's page: Discover (every listed app), Installed (every phpxe-desktop app here), Sources.
// Everything shown is built with textContent (listings are other people's text).

const $ = (s, el = document) => el.querySelector(s);
const $$ = (s, el = document) => [...el.querySelectorAll(s)];

function h(tag, attrs = {}, ...children) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === false || v == null) continue;
    if (k === 'class') el.className = v;
    else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
    else el.setAttribute(k, v === true ? '' : v);
  }
  for (const c of children.flat()) if (c != null && c !== false) el.append(c instanceof Node ? c : String(c));
  return el;
}

async function api(path, body) {
  const opts = body === undefined ? {} : { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Xe-Market': '1' }, body: JSON.stringify(body) };
  const res = await fetch(path, opts);
  const data = await res.json().catch(() => ({ error: `The app answered ${res.status}.` }));
  if (!res.ok || data.error) throw Object.assign(new Error(data.error || `The app answered ${res.status}.`), { data });
  return data;
}

let toastTimer;
function toast(text, bad = false) {
  const t = $('[data-toast]');
  t.textContent = text;
  t.classList.toggle('bad', bad);
  t.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => (t.hidden = true), bad ? 9000 : 4000);
}

const state = { data: null, tab: 'discover', category: '', system: localStorage.getItem('xe-market-system') || 'here', query: '', busy: new Set(), updates: {}, checking: true };

function size(bytes) {
  if (!bytes) return '';
  return bytes > 1e6 ? `${(bytes / 1e6).toFixed(1)} MB` : `${Math.round(bytes / 1e3)} KB`;
}

function icon(app) {
  const letter = h('span', { class: 'icon letter', 'aria-hidden': 'true' }, (app.name || '?').slice(0, 1).toUpperCase());
  if (!app.icon) return letter;
  const img = h('img', { class: 'icon', src: `/icon?id=${encodeURIComponent(app.id)}`, alt: '', loading: 'lazy' });
  img.addEventListener('error', () => img.replaceWith(letter));
  return img;
}

// The kinds of file an app can be released as (phpxe-desktop's build modes).
const BUILDS = {
  bundled: ['PHP inside', 'Carries its own PHP: the biggest download, runs on any computer.'],
  fetched: ['Shared PHP', 'No PHP inside: it uses a PHP already here that fits, else downloads one once and shares it with every app that fits it.'],
  system: ['This computer\'s PHP', 'Uses the PHP set up for phpxe-desktop here (phpxe-desktop runtime): the smallest, but this computer needs a PHP that fits.'],
};
const buildName = (k) => (BUILDS[k] || [k])[0];

// Installed as another kind of file than the one chosen: a switch is waiting.
function switchWaiting(app) {
  return !!app.installed?.present && !app.installed.system && !!app.installed.build && !!app.build && app.installed.build !== app.build
    && app.listed && app.state === 'available' && app.builds.some((b) => b.kind === app.build);
}

function hasUpdate(app) {
  return !!app.installed && (app.update || state.updates[app.id] === true);
}

function status(app) {
  if (app.installed?.system) return h('span', { class: 'tag' }, 'For everyone');
  if (app.held) return h('span', { class: 'tag', title: 'You went back to this version: no updates are offered until you let it update.' }, `Kept at ${app.held}`);
  if (hasUpdate(app)) return h('span', { class: 'tag warn' }, 'Update waiting');
  if (app.installed && app.builtin) return h('span', { class: 'tag good', title: 'It comes with phpxe-desktop: updated here, never removed' }, 'Comes with phpxe-desktop');
  if (app.installed) return h('span', { class: 'tag good' }, 'Installed');
  if (app.state === 'unsigned') return h('span', { class: 'tag bad' }, 'Not signed');
  if (app.state === 'key_changed') return h('span', { class: 'tag bad' }, 'Key changed');
  if (app.state === 'unavailable') return h('span', { class: 'tag' }, 'Not for this computer');
  return null;
}

// Open waits until we know whether there's an update, so nobody opens an old version by accident.
const CHECKING = 'Checking for an update first…';

function buttons(app, big = false) {
  const out = [];
  const busy = state.busy.has(app.id);
  if (busy) return [h('div', { class: 'progress', 'data-progress': app.id }, h('div', { class: 'progress-bar' }), h('span', {}, 'Starting…'))];
  if (app.installed?.present && app.installed.kind === 'console') {
    // A command-line app has no window to open: it's a command for the terminal.
    out.push(h('button', { type: 'button', class: 'open', disabled: state.checking, title: state.checking ? CHECKING : `Run ${app.installed.command} in a terminal`, onclick: () => copyCommand(app) }, 'Copy command'));
  } else if (app.installed?.present) out.push(h('button', { type: 'button', class: 'open', disabled: state.checking, title: state.checking ? CHECKING : null, onclick: () => open(app) }, 'Open'));
  if (app.listed && app.state === 'available' && !app.installed?.system) {
    if (!app.installed) out.push(h('button', { type: 'button', class: 'install', onclick: () => install(app) }, 'Install'));
    else if (switchWaiting(app) && big) out.push(h('button', { type: 'button', class: 'update', title: BUILDS[app.build]?.[1], onclick: () => install(app, app.held || undefined, app.build) }, `Switch to ${buildName(app.build)}`));
    else if (hasUpdate(app)) out.push(h('button', { type: 'button', class: 'update', onclick: () => install(app) }, 'Update'));
    else if (big) out.push(h('button', { type: 'button', onclick: () => install(app) }, 'Reinstall'));
  }
  if (app.held && big && !app.installed?.system) out.push(h('button', { type: 'button', class: 'update', onclick: () => unhold(app) }, 'Let it update'));
  if (app.state === 'key_changed' && big) out.push(h('button', { type: 'button', class: 'danger', onclick: () => trust(app) }, 'Trust the new keys…'));
  if (app.installed && !app.installed.system && !app.builtin && big) out.push(h('button', { type: 'button', class: 'danger', onclick: () => uninstall(app) }, 'Uninstall…'));
  return out;
}

function card(app) {
  return h('article', { class: 'card', tabindex: '0', onclick: (e) => { if (!e.target.closest('button')) details(app); }, onkeydown: (e) => { if (e.key === 'Enter' && e.target === e.currentTarget) details(app); } },
    h('div', { class: 'card-head' }, icon(app),
      h('div', { class: 'card-title' }, h('h3', {}, app.name), h('span', { class: 'muted' }, app.publisher || app.source || (app.installed ? 'Installed here' : '')))),
    h('p', { class: 'summary' }, app.summary || app.description || ''),
    h('div', { class: 'card-foot' }, status(app), !app.installed && app.size ? h('span', { class: 'muted small', title: 'Download size' }, size(app.size)) : null, app.kind === 'console' ? h('span', { class: 'tag', title: 'Runs in a terminal' }, 'Command-line') : null,
      h('span', { class: 'spacer' }), buttons(app)));
}

// The "Works on" filter: here = this computer (its system and processor), linux / windows = any build for that
// system, all = everything listed. An installed app always shows.
function worksOn(app, system) {
  if (system === 'all' || app.installed) return true;
  return system === 'here' ? app.forThis : app.systems.includes(system);
}

const SYSTEMS = { linux: 'Linux', windows: 'Windows' };

function visible(app) {
  const q = state.query.toLowerCase();
  if (q && !`${app.name} ${app.summary} ${app.description} ${app.publisher} ${app.categories.join(' ')}`.toLowerCase().includes(q)) return false;
  if (state.tab === 'discover') return app.listed && (!state.category || app.categories.includes(state.category)) && worksOn(app, state.system);
  return !!app.installed;
}

function render() {
  const d = state.data;
  if (!d) return;
  $$('[data-tab]').forEach((b) => b.classList.toggle('active', b.dataset.tab === state.tab));
  $$('[data-panel]').forEach((p) => (p.hidden = p.dataset.panel !== state.tab));
  const installed = d.apps.filter((a) => a.installed);
  const updates = installed.filter(hasUpdate).length;
  $('[data-installed-count]').textContent = updates ? `${updates} update${updates > 1 ? 's' : ''}` : installed.length || '';
  $('[data-installed-count]').classList.toggle('accent', updates > 0);

  const cats = [...new Set(d.apps.filter((a) => a.listed).flatMap((a) => a.categories))].sort();
  $('[data-categories]').replaceChildren(...(cats.length ? ['', ...cats] : []).map((c) =>
    h('button', { type: 'button', class: `pill${state.category === c ? ' active' : ''}`, onclick: () => { state.category = c; render(); } }, c || 'All')));

  const listed = d.apps.filter((a) => a.listed);
  const choices = [['here', 'This computer'], ['linux', 'Linux'], ['windows', 'Windows'], ['all', 'All']];
  $('[data-systems]').replaceChildren(h('span', { class: 'muted small' }, 'Works on'), ...choices.map(([key, label]) =>
    h('button', { type: 'button', class: `pill${state.system === key ? ' active' : ''}`, 'aria-pressed': String(state.system === key),
      onclick: () => { state.system = key; localStorage.setItem('xe-market-system', key); render(); } },
      `${label} ${listed.filter((a) => worksOn(a, key)).length}`)));

  for (const tab of ['discover', 'installed']) {
    const grid = $(`[data-grid="${tab}"]`);
    if (state.tab !== tab) continue;
    const apps = d.apps.filter(visible);
    if (tab === 'installed') apps.sort((a, b) => hasUpdate(b) - hasUpdate(a) || a.name.localeCompare(b.name));
    if (tab === 'installed') api('/api/storage').then((r) => { $('[data-storage-total]').textContent = r.total ? `They take ${size(r.total)} in all (files, the copies they run from, caches, data, and each shared PHP once).` : ''; }).catch(() => {});
    grid.replaceChildren(...(apps.length ? apps.map(card) : [h('p', { class: 'muted empty' },
      state.query ? 'Nothing matches that.' : tab === 'discover' && listed.length ? 'Nothing listed here works on that yet: choose All to see everything.' : tab === 'installed' ? 'No phpxe-desktop apps are installed yet.' : 'The sources list no apps (see Sources).')]));
  }
  renderSwitchAll(installed);
  renderUpdateAll();
  renderUpdateMode();
  renderBanner();
  renderSources();
  const open = $('[data-details]').dataset.id;
  if (open && !$('[data-details]').hidden) {
    const app = d.apps.find((a) => a.id === open);
    app ? details(app) : closeDetails();
  }
}

// Installed apps an Update button would update now (not kept at a version, not installed for everyone).
function updatable() {
  return state.data.apps.filter((a) => hasUpdate(a) && a.listed && a.state === 'available' && !a.installed?.system && !a.held);
}

function renderUpdateAll() {
  const b = $('[data-update-all]');
  const n = state.tab === 'installed' ? updatable().filter((a) => !state.busy.has(a.id)).length : 0;
  b.hidden = !state.updatingAll && n < 1;
  b.disabled = state.checking || state.updatingAll;
  b.textContent = state.updatingAll ? 'Updating…' : `Update all (${n})`;
}

// Every update out, one app at a time; a failure is said and the rest go on.
async function updateAll() {
  const apps = updatable();
  if (!apps.length) { toast('Everything is up to date.'); return; }
  if (!confirm(`Update ${apps.length} app${apps.length > 1 ? 's' : ''}?\n\n${apps.map((a) => `• ${a.name}${a.installed.version ? ` ${a.installed.version}` : ''}${a.version ? ` → ${a.version}` : ''}`).join('\n')}\n\nEach is checked like any install; their data stays.`)) return;
  state.updatingAll = true;
  renderUpdateAll();
  try {
    for (const a of apps) await install(a, undefined, undefined, true);
  } finally {
    state.updatingAll = false;
    await checkUpdates(true);
  }
}

// "Switch every app to …": only the kinds some installed app offers and doesn't have.
function renderSwitchAll(installed) {
  const box = $('[data-switch-all]');
  const kinds = Object.keys(BUILDS).filter((k) => installed.some((a) => a.installed.present && !a.installed.system && a.listed
    && a.state === 'available' && a.builds.some((b) => b.kind === k) && a.installed.build !== k));
  box.hidden = !kinds.length;
  if (!kinds.length) return;
  const pick = h('select', { 'aria-label': 'Kind of file' }, kinds.map((k) => h('option', { value: k, selected: k === 'fetched' }, buildName(k))));
  box.replaceChildren(h('span', { class: 'muted small' }, 'Switch every app to'), pick,
    h('button', { type: 'button', title: 'Install each again as that kind of file (their data stays)', onclick: () => switchAll(pick.value) }, 'Switch'));
}

function renderSources() {
  const d = state.data;
  $('[data-sources]').replaceChildren(...d.sources.map((s, i) => h('li', { class: 'source' },
    h('div', { class: 'source-main' },
      h('b', {}, s.name), ' ', h('span', { class: 'muted' }, `${s.count} app${s.count === 1 ? '' : 's'}`),
      h('div', { class: 'muted small url' }, s.url),
      s.description ? h('div', { class: 'small' }, s.description) : null,
      s.copy ? h('div', { class: 'small bad-text' }, `Showing the copy that came with xe-market: the list couldn't be read online. ${s.why || ''}`) : null,
      s.error && !s.copy ? h('div', { class: 'small bad-text' }, s.error) : null),
    h('div', { class: 'source-actions' },
      h('button', { type: 'button', title: 'Move up', disabled: i === 0, onclick: () => sourceAction('move', { url: s.url, by: -1 }) }, '↑'),
      h('button', { type: 'button', title: 'Move down', disabled: i === d.sources.length - 1, onclick: () => sourceAction('move', { url: s.url, by: 1 }) }, '↓'),
      h('button', { type: 'button', class: 'danger', onclick: () => sourceAction('remove', { url: s.url }) }, 'Remove')))));
  $('[data-reset-sources]').hidden = d.defaultSources;
}

async function sourceAction(what, body) {
  try {
    await api(`/api/sources/${what}`, body);
    await load();
  } catch (e) { toast(e.message, true); }
}

function details(app) {
  const pane = $('[data-details]');
  pane.dataset.id = app.id;
  const facts = [
    ['Version', app.installed ? `${app.installed.version || '?'} installed${app.version && app.version !== app.installed.version ? `, ${app.version} listed` : ''}` : app.version],
    ['Download', size(app.size)],
    ['PHP', app.installed?.build ? `${buildName(app.installed.build)}${switchWaiting(app) ? ` (switching to ${buildName(app.build)} is waiting)` : ''}` : ''],
    ['Publisher', app.publisher],
    ['License', app.license],
    ['Listed by', app.source],
    ['Id', app.id],
    ['Publisher keys', app.keys.map((k) => `${k.slice(0, 12)}…${k.slice(-6)}${app.pinned.includes(k) ? ' (trusted)' : ''}`).join('\n')],
    ['Command', app.installed?.kind === 'console' ? `${app.installed.command}  (run it in a terminal; ${app.installed.command} --help for more)` : ''],
    ['Kind', app.kind === 'console' ? 'Command-line app (no window)' : ''],
    ['Works on', (app.systems || []).map((s) => SYSTEMS[s]).join(', ')],
    ['Needs', needsText(app.requires)],
    ['Needed by', (app.neededBy || []).join(', ')],
    ['Installed at', app.installed?.file],
  ].filter(([, v]) => v);
  const links = [['Website', app.homepage], ['Source code', app.repository]].filter(([, u]) => u);
  pane.replaceChildren(h('div', { class: 'details-box', role: 'dialog', 'aria-label': app.name },
    h('button', { type: 'button', class: 'close', 'aria-label': 'Close', onclick: closeDetails }, '×'),
    h('div', { class: 'card-head' }, icon(app), h('div', { class: 'card-title' }, h('h2', {}, app.name), h('span', { class: 'muted' }, app.summary))),
    h('div', { class: 'actions' }, status(app), buttons(app, true)),
    app.why ? h('p', { class: 'note' }, app.why) : null,
    app.installed?.system ? h('p', { class: 'note' }, 'It\'s installed for everyone on this computer, so only an administrator can update or remove it.') : null,
    app.self && app.installed ? h('p', { class: 'muted small' }, 'This is xe-market itself: after an update, close it and open it again.') : null,
    app.blocked?.length ? h('p', { class: 'note' }, `${app.version} is out, but ${app.blocked.join(', ')} can't use it, so it isn't offered as the update. Versions shows the ones they can use.`) : null,
    whatsNew(app),
    buildBox(app),
    gallery(app),
    app.description ? h('p', { class: 'description' }, app.description) : null,
    h('dl', { class: 'facts' }, facts.flatMap(([k, v]) => [h('dt', {}, k), h('dd', {}, v)])),
    app.installed ? storageBox(app) : (app.size ? h('p', { class: 'muted small' }, `Takes about ${size(app.size)} to download. Installed, it keeps its file and a small unpacked copy; the PHP it runs with is unpacked once and shared with other apps built with the same one. Plus whatever it saves.`) : null),
    links.length ? h('p', { class: 'links' }, links.map(([k, u]) => h('a', { href: u, target: '_blank', rel: 'noopener' }, k))) : null,
    app.categories.length ? h('p', {}, app.categories.map((c) => h('span', { class: 'tag' }, c))) : null,
    app.listed && (app.state === 'available' || app.installed) && !app.installed?.system ? versionsBox(app) : null));
  pane.hidden = false;
}

// The kind of file to install, when its listing offers more than one: chosen here, remembered, and an installed app
// switches to it (the same version, its data kept) with Switch to….
function buildBox(app) {
  if (!app.listed || app.builds.length < 2 || app.installed?.system) return null;
  const choose = async (kind) => {
    try {
      await api('/api/build', { id: app.id, build: kind === app.defaultBuild ? '' : kind });
      await load();
    } catch (e) { toast(e.message, true); }
  };
  return h('fieldset', { class: 'builds' }, h('legend', {}, 'How it carries PHP'),
    app.builds.map((b) => h('label', { class: 'build' },
      h('input', { type: 'radio', name: `build-${app.id}`, value: b.kind, checked: b.kind === app.build, onchange: () => choose(b.kind) }),
      h('span', {}, h('strong', {}, buildName(b.kind)), b.size ? h('span', { class: 'muted small' }, ` ${size(b.size)}`) : null,
        b.kind === app.defaultBuild ? h('span', { class: 'muted small' }, ' (its publisher\'s choice)') : null,
        h('br'), h('span', { class: 'muted small' }, BUILDS[b.kind]?.[1] || '')))),
    switchWaiting(app) ? h('p', { class: 'note' }, `It's installed with ${buildName(app.installed.build)}. Switch to ${buildName(app.build)} installs the same app as that kind of file: your data stays.`) : null);
}

// Every installed app that offers $kind and isn't it yet: chosen and switched, one at a time.
async function switchAll(kind) {
  const apps = state.data.apps.filter((a) => a.installed?.present && !a.installed.system && a.listed && a.state === 'available'
    && a.builds.some((b) => b.kind === kind) && a.installed.build !== kind);
  if (!apps.length) { toast(`Every installed app that offers ${buildName(kind)} has it already.`); return; }
  if (!confirm(`Switch ${apps.length} app${apps.length > 1 ? 's' : ''} to ${buildName(kind)}?\n\n${apps.map((a) => `• ${a.name}`).join('\n')}\n\n${BUILDS[kind][1]}\nEach is installed again as that kind of file (checked like any install); their data stays.`)) return;
  for (const a of apps) {
    try { await api('/api/build', { id: a.id, build: kind === a.defaultBuild ? '' : kind }); }
    catch (e) { toast(`${a.name}: ${e.message}`, true); continue; }
    await install({ ...a, build: kind }, a.held || undefined, kind, true);
  }
}

// The shared PHP an app runs with: not counted in its own total, since other apps may use the same copy.
function phpNote(s, shared, id) {
  const others = (shared?.apps || []).filter((x) => x !== id).length;
  return `Plus its PHP, ${size(s.php)}, unpacked once for every app built with the same one${others ? ` (shared with ${others} other app${others === 1 ? '' : 's'} here)` : ''}.`;
}

// The room an installed app takes: its file, the copy it runs from, its cache and what it saved.
function storageBox(app) {
  const box = h('div', { class: 'storage' }, h('h4', {}, 'Space it uses'), h('p', { class: 'muted small' }, 'Measuring…'));
  api(`/api/storage?id=${encodeURIComponent(app.id)}`).then((r) => {
    const s = r.apps[app.id];
    if (!s) { box.remove(); return; }
    const parts = [['Its file', s.file], ['The copy it runs from', s.unpacked], ['Cache', s.cache], ['What it saved (data)', s.data]];
    box.replaceChildren(box.firstChild,
      h('div', { class: 'storage-bar', role: 'img', 'aria-label': `${size(s.total)} in all` }, ...parts.map(([k, b], i) => [k, b, i]).filter(([, b]) => b).map(([k, b, i]) => {
        const e = h('span', { class: `seg seg${i}`, title: `${k}: ${size(b)}` });
        e.style.flexGrow = String(b);
        return e;
      })),
      h('dl', { class: 'facts' }, ...parts.flatMap(([k, b], i) => [h('dt', {}, h('span', { class: `dot seg${i}` }), k), h('dd', {}, size(b) || 'nothing')]),
        h('dt', {}, h('b', {}, 'In all')), h('dd', {}, h('b', {}, size(s.total)))),
      ...(s.php ? [h('p', { class: 'muted small' }, phpNote(s, r.shared?.[s.phpId], app.id))] : []));
  }).catch(() => box.remove());
  return box;
}

// Screenshots: one big picture and a strip to choose another; a click on the big one opens the viewer. Pictures that
// can't be had (not an image, gone) drop out; with none left the gallery goes.
const shotUrl = (app, i) => `/screenshot?id=${encodeURIComponent(app.id)}&n=${i}`;

function gallery(app) {
  const shots = (app.screenshots || []).map((caption, i) => ({ caption, i }));
  if (!shots.length) return null;
  const main = h('img', { class: 'shot-main', alt: shots[0].caption || `${app.name}, screenshot`, src: shotUrl(app, 0) });
  const caption = h('figcaption', { class: 'muted small' }, shots[0].caption);
  let current = shots[0];
  const show = (s) => {
    current = s;
    main.src = shotUrl(app, s.i);
    main.alt = s.caption || `${app.name}, screenshot`;
    caption.textContent = s.caption;
    $$('.shot-thumb', box).forEach((b) => b.classList.toggle('active', b.dataset.n === String(s.i)));
  };
  const thumbs = shots.length > 1 ? h('div', { class: 'shot-strip' }, shots.map((s) => {
    const img = h('img', { src: shotUrl(app, s.i), alt: '', loading: 'lazy' });
    const b = h('button', { type: 'button', class: `shot-thumb${s.i === 0 ? ' active' : ''}`, 'data-n': s.i, title: s.caption || `Screenshot ${s.i + 1}`, onclick: () => show(s) }, img);
    img.addEventListener('error', () => { b.remove(); drop(s); });
    return b;
  })) : null;
  const drop = (s) => {
    shots.splice(shots.indexOf(s), 1);
    if (!shots.length) return box.remove();
    if (current === s) show(shots[0]);
  };
  main.addEventListener('error', () => drop(current));
  const box = h('figure', { class: 'gallery' },
    h('button', { type: 'button', class: 'shot-open', title: 'See it bigger', onclick: () => viewer(app, shots, shots.indexOf(current)) }, main),
    caption, thumbs);
  return box;
}

function viewer(app, shots, at) {
  const v = $('[data-viewer]');
  const img = h('img', { alt: '' });
  const caption = h('div', { class: 'viewer-caption' });
  const count = h('span', { class: 'muted small' });
  const go = (i) => {
    at = (i + shots.length) % shots.length;
    img.src = shotUrl(app, shots[at].i);
    img.alt = shots[at].caption || `${app.name}, screenshot ${at + 1}`;
    caption.replaceChildren(h('b', {}, app.name), shots[at].caption ? ` · ${shots[at].caption}` : '', ' ', count);
    count.textContent = shots.length > 1 ? `${at + 1} of ${shots.length}` : '';
  };
  const many = shots.length > 1;
  v.replaceChildren(h('div', { class: 'viewer-box', role: 'dialog', 'aria-label': `${app.name}: screenshots`, onclick: (e) => { if (e.target === e.currentTarget) closeViewer(); } },
    h('button', { type: 'button', class: 'close', 'aria-label': 'Close', onclick: closeViewer }, '×'),
    many ? h('button', { type: 'button', class: 'nav prev', 'aria-label': 'Previous', onclick: () => go(at - 1) }, '‹') : null,
    img,
    many ? h('button', { type: 'button', class: 'nav next', 'aria-label': 'Next', onclick: () => go(at + 1) }, '›') : null,
    caption));
  v.go = (d) => many && go(at + d);
  go(at);
  v.hidden = false;
  $('.close', v).focus();
}

function closeViewer() {
  const v = $('[data-viewer]');
  v.hidden = true;
  v.replaceChildren();
}

// What an app needs, by name where the list knows it: "phpxe-desktop >=0.5.7, xe-agent ^0.2".
function needsText(requires) {
  const names = Object.fromEntries((state.data?.apps || []).map((a) => [a.id, a.name]));
  return Object.entries(requires || {}).map(([id, range]) => `${names[id] || id} ${range}`).join(', ');
}

// A version's changes, as text (a listing is other people's words: never HTML).
function changesBlock(title, text) {
  return h('div', { class: 'changes' }, title ? h('h4', {}, title) : null, h('p', { class: 'changes-text' }, text));
}

// What's new: with an update, every version between the installed one and the new one (so fixes along the way show);
// otherwise the listed version's own changes.
function whatsNew(app) {
  if (!app.listed) return null;
  if (!hasUpdate(app) || !app.installed?.version) return app.changes ? h('details', { class: 'whats-new' }, h('summary', {}, `What's new in ${app.version}`), changesBlock('', app.changes)) : null;
  const box = h('details', { class: 'whats-new', open: true }, h('summary', {}, `What's new since ${app.installed.version}`), h('p', { class: 'muted small' }, 'Reading its versions…'));
  api(`/api/versions?id=${encodeURIComponent(app.id)}`).then((r) => {
    const newer = r.versions.filter((v) => cmp(v.version, app.installed.version) > 0 && (!app.version || cmp(v.version, app.version) <= 0) && !v.prerelease);
    const blocks = newer.sort((a, b) => cmp(b.version, a.version)).map((v, i) => versionChanges(v, i === 0));
    box.replaceChildren(box.firstChild, ...(blocks.length ? blocks : [h('p', { class: 'muted small' }, app.changes || 'Its publisher didn\'t say what changed.')]));
  }).catch(() => box.replaceChildren(box.firstChild, app.changes ? changesBlock('', app.changes) : h('p', { class: 'muted small' }, 'Its versions couldn\'t be read.')));
  return box;
}

// One version's changes, opened by clicking it (a patch with no notes says so).
function versionChanges(v, open = false) {
  return h('details', { class: 'version-changes', open },
    h('summary', {}, h('b', {}, v.version), v.published ? h('span', { class: 'muted small' }, ` · ${v.published}`) : null, v.changes ? null : h('span', { class: 'muted small' }, ' · no notes')),
    h('p', { class: 'changes-text' + (v.changes ? '' : ' muted small') }, v.changes || 'Its publisher didn\'t say what changed in this version.'));
}

// Older versions, to go back to one: the same checks as any install, and it's kept there until "Let it update".
function versionsBox(app) {
  const box = h('details', { class: 'versions' }, h('summary', {}, 'Versions'), h('p', { class: 'muted small' }, 'Reading its versions…'));
  let loaded = false;
  box.addEventListener('toggle', async () => {
    if (!box.open || loaded) return;
    loaded = true;
    try {
      const r = await api(`/api/versions?id=${encodeURIComponent(app.id)}`);
      const rows = r.versions.map((v) => h('li', { class: 'version' },
        h('b', {}, v.version), ' ',
        v.prerelease ? h('span', { class: 'tag' }, 'Pre-release') : null,
        v.here ? h('span', { class: 'tag good' }, 'Installed') : null,
        h('span', { class: 'muted small' }, [v.published, size(v.size)].filter(Boolean).join(' · ')),
        v.blocked?.length ? h('span', { class: 'tag bad', title: `${v.blocked.join(', ')} can't use this version` }, `Not for ${v.blocked.join(', ')}`) : null,
        h('span', { class: 'spacer' }),
        !v.signed ? h('span', { class: 'muted small' }, 'Not signed')
          : !v.forThis ? h('span', { class: 'muted small' }, 'Not for this computer')
          : v.here ? null
          : h('button', { type: 'button', onclick: () => installVersion(app, v.version) }, app.installed && cmp(v.version, app.installed.version) < 0 ? 'Go back to this' : 'Install this'),
        v.requires && Object.keys(v.requires).length ? h('div', { class: 'muted small version-needs' }, `Needs ${needsText(v.requires)}`) : null,
        h('details', { class: 'version-changes' }, h('summary', { class: 'small' }, v.changes ? 'What changed' : 'What changed (no notes)'),
          h('p', { class: 'changes-text' + (v.changes ? '' : ' muted small') }, v.changes || 'Its publisher didn\'t say what changed in this version.'))));
      box.replaceChildren(...[box.firstChild,
        r.error ? h('p', { class: 'muted small' }, r.error) : null,
        rows.length ? h('ul', { class: 'version-list' }, rows) : (r.error ? null : h('p', { class: 'muted small' }, 'No versions found.')),
        h('p', { class: 'muted small' }, 'An older version is checked like any install (its signature, its publisher\'s keys) and is kept until you choose "Let it update". Its data stays as the newer version left it: an app may not read data a newer version wrote.')].filter(Boolean));
    } catch (e) { box.replaceChildren(box.firstChild, h('p', { class: 'small bad-text' }, e.message)); }
  });
  return box;
}

function cmp(a, b) {
  const pa = String(a).split(/[.+-]/), pb = String(b).split(/[.+-]/);
  for (let i = 0; i < Math.max(pa.length, pb.length); i++) {
    const x = parseInt(pa[i] ?? '0', 10) || 0, y = parseInt(pb[i] ?? '0', 10) || 0;
    if (x !== y) return x - y;
  }
  return 0;
}

async function installVersion(app, version) {
  if (app.installed && cmp(version, app.installed.version) < 0
    && !confirm(`Go back to ${app.name} ${version}?\n\nIt replaces ${app.installed.version} and stays at ${version} until you choose "Let it update". Its data is kept.`)) return;
  await install(app, version);
}

async function unhold(app) {
  try {
    await api('/api/unhold', { id: app.id });
    toast(`${app.name} will be offered updates again.`);
    await load();
    checkUpdates(true);
  } catch (e) { toast(e.message, true); }
}

function closeDetails() {
  $('[data-details]').hidden = true;
  delete $('[data-details]').dataset.id;
}

const STAGES = { signature: 'Checking its signature…', download: 'Downloading', checking: 'Checking the download…', installing: 'Installing…', done: 'Done' };

const ACTIONS = { install: 'install', update: 'update to', downgrade: 'go back to' };

// What installing it would fetch first (its needs): nothing = straight on; problems = it can't; else asked.
async function planOk(app, version) {
  let plan;
  try {
    plan = await api(`/api/plan?id=${encodeURIComponent(app.id)}${version ? `&version=${encodeURIComponent(version)}` : ''}`);
  } catch (e) { toast(`${app.name}: ${e.message}`, true); return false; }
  if (plan.problems.length) {
    alert(`${app.name} can't be installed yet:\n\n${plan.problems.map((p) => `• ${p}`).join('\n')}`);
    return false;
  }
  if (!plan.steps.length) return true;
  const lines = plan.steps.map((s) => s.what === 'command'
    ? (s.action === 'keep'
      ? `• Download phpxe-desktop ${s.to} and keep it beside ${s.have} (your other apps keep ${s.have}; ${app.name} needs ${s.need})`
      : `• Update phpxe-desktop to ${s.to === 'newest' ? 'its newest release' : s.to} (${s.have} here; it needs ${s.need})`)
    : `• ${ACTIONS[s.action][0].toUpperCase()}${ACTIONS[s.action].slice(1)} ${s.name} ${s.to}${s.have ? ` (${s.have} here)` : ''}, for ${s.for}`);
  return confirm(`${app.name} ${plan.app.version} needs more first. xe-market will:\n\n${lines.join('\n')}\n\nEach is checked like any install. Go ahead?`);
}

async function install(app, version, build, quiet = false) {
  if (!quiet && !(await planOk(app, version))) return;
  state.busy.add(app.id);
  render();
  let polling = true;
  const poll = async () => {
    while (polling) {
      try {
        const p = await api(`/api/progress?id=${encodeURIComponent(app.id)}`);
        for (const el of $$(`[data-progress="${CSS.escape(app.id)}"]`)) {
          const pct = p.total ? Math.min(100, Math.round((p.done / p.total) * 100)) : null;
          $('.progress-bar', el).style.width = p.stage === 'download' ? `${pct ?? 30}%` : p.stage === 'done' || p.stage === 'installing' || p.stage === 'checking' ? '100%' : '5%';
          $('.progress-bar', el).classList.toggle('pulse', p.stage === 'download' && pct === null);
          $('span', el).textContent = p.stage === 'download' ? `Downloading ${pct !== null ? pct + '%' : size(p.done)}`
            : p.stage === 'needs' ? `Getting ${p.error.trim()} first…` : STAGES[p.stage] || 'Starting…';
        }
      } catch { /* the next poll */ }
      await new Promise((r) => setTimeout(r, 400));
    }
  };
  poll();
  try {
    const r = await api('/api/install', { id: app.id, ...(version ? { version } : {}), ...(build ? { build } : {}) });
    const fetched = (r.fetched || []).map(([n, v]) => `${n} ${v}`).join(', ');
    if (fetched) toast(`${r.name} ${r.version} is installed, with ${fetched}.`); else toast(r.self ? `${r.name} ${r.version} is installed: close xe-market and open it again to use it.` : r.kind === 'console' ? `${r.name} ${r.version} is installed: run ${r.command} in a terminal.` : `${r.name} ${r.version} is installed.`);
  } catch (e) {
    toast(`${app.name}: ${e.message}`, true);
  } finally {
    polling = false;
    state.busy.delete(app.id);
    delete state.updates[app.id];
    await load();
  }
}

async function uninstall(app) {
  const purge = confirm(`Remove ${app.name}?\n\nOK removes the app. You'll be asked next whether to keep its data.`)
    ? confirm(`Also delete ${app.name}'s own data (its settings and anything it saved in its data folder)?\n\nOK = delete it too, Cancel = keep it.`)
    : null;
  if (purge === null) return;
  state.busy.add(app.id);
  render();
  try {
    try {
      await api('/api/uninstall', { id: app.id, purge });
    } catch (e) {
      // Other apps need it: say which, and only go on when asked to.
      if (e.data?.kind !== 'needed' || !confirm(`${e.message}\n\nWithout it, ${e.data.details.map((d) => d.name).join(' and ')} may stop working.`)) throw e.data?.kind === 'needed' ? new Error(`${app.name} stays.`) : e;
      await api('/api/uninstall', { id: app.id, purge, evenIfNeeded: true });
    }
    toast(`${app.name} is uninstalled${purge ? ', with its data' : ''}.`);
  } catch (e) { toast(e.message, !e.message.endsWith('stays.')); }
  finally { state.busy.delete(app.id); await load(); }
}

async function copyCommand(app) {
  const cmd = app.installed.command;
  try {
    await navigator.clipboard.writeText(cmd);
    toast(`Copied \`${cmd}\`: paste it in a terminal to run ${app.name}.`);
  } catch {
    toast(`${app.name} runs in a terminal: type ${cmd}`);
  }
}

async function open(app) {
  try {
    await api('/api/open', { id: app.id });
    toast(`Opening ${app.name}…`);
  } catch (e) { toast(e.message, true); }
}

async function trust(app) {
  if (!confirm(`${app.name}'s listing names none of the publisher keys you installed it with.\n\nThat happens when a publisher loses every key they had, but also when someone else pretends to be them. Only trust them if the publisher said they changed their keys.\n\nNew keys:\n${app.keys.join('\n')}`)) return;
  try {
    await api('/api/trust', { id: app.id });
    toast('The new key is trusted.');
    await load();
  } catch (e) { toast(e.message, true); }
}

// Looks now: the sources are read afresh and every installed app asked (POST /api/updates), then the list is drawn
// again from what was just read. No separate Refresh needed.
async function checkUpdates(quiet = false) {
  const b = $('[data-check-updates]');
  b.disabled = true;
  state.checking = true;
  render();
  try {
    const r = await api('/api/updates', {});
    state.status = r.status;
    state.updates = r.updates || {};
    state.data = await api('/api/apps');
    render();
    const n = state.data.apps.filter(hasUpdate).length;
    const un = Object.values(r.status?.unchecked || {});
    if (quiet) return;
    // An app whose signature couldn't be read isn't "up to date": say which, and why.
    if (un.length) toast(`${n ? `${n} update${n > 1 ? 's' : ''} out. ` : ''}Couldn't check ${un.map((u) => u.name).join(', ')}: ${un[0].why}`, true);
    else toast(n ? `${n} update${n > 1 ? 's' : ''} out.` : 'Everything is up to date.');
  } catch (e) { if (!quiet) toast(e.message, true); }
  finally {
    b.disabled = false;
    state.checking = false;
    render();
  }
}

// What a look in the background found (the tray's, every few hours): shown without reloading anything else.
async function pollStatus() {
  if (document.hidden || state.checking || !state.data) return;
  try {
    const s = await api('/api/updates/status');
    const newer = !state.status || s.at > state.status.at;
    state.status = s;
    if (!newer) return;
    state.updates = Object.fromEntries(Object.keys(s.updates).map((id) => [id, true]));
    state.data = await api('/api/apps');
    render();
  } catch {}
}

const MODES = {
  off: ['Only when I ask', 'xe-market looks only when you press Check for updates.'],
  open: ['While xe-market is open', 'It looks when it opens and every few hours while it runs.'],
  always: ['Always, from the tray', 'It starts at login in the tray, looks every few hours and lets you know when an update is out. Closing the window keeps it in the tray (Quit there ends it).'],
};

function ago(t) {
  if (!t) return 'not yet';
  const m = Math.round((Date.now() / 1000 - t) / 60);
  return m < 1 ? 'just now' : m < 60 ? `${m} min ago` : m < 1440 ? `${Math.round(m / 60)} h ago` : `${Math.round(m / 1440)} d ago`;
}

function renderUpdateMode() {
  const box = $('[data-update-mode]');
  const s = state.status;
  if (!s) { box.replaceChildren(); return; }
  const pick = h('select', { 'aria-label': 'Look for updates' }, Object.entries(MODES).map(([k, [label]]) => h('option', { value: k, selected: k === s.mode }, label)));
  pick.onchange = async () => {
    pick.disabled = true;
    try {
      const r = await api('/api/updates/mode', { mode: pick.value });
      state.status = r.status;
      toast(r.note || MODES[r.mode][1], !!r.note);
    } catch (e) { toast(e.message, true); }
    pick.disabled = false;
    renderUpdateMode();
  };
  const un = Object.values(s.unchecked || {});
  const looked = s.error ? `Last look failed (${ago(s.at)}): ${s.error}`
    : un.length ? `Last looked ${ago(s.at)}; couldn't check ${un.map((u) => u.name).join(', ')}: ${un[0].why}`
    : `Last looked ${ago(s.at)}`;
  box.replaceChildren(h('span', { class: 'muted small' }, 'Look for updates'), pick,
    h('span', { class: `${s.error || un.length ? 'bad-text' : 'muted'} small`, title: MODES[s.mode][1] }, looked));
}

// A line under the header while updates are out: what, Update all, and a way to the Installed tab.
function renderBanner() {
  const b = $('[data-update-banner]');
  const apps = state.data ? updatable() : [];
  if (!apps.length || state.tab === 'installed' || state.bannerHidden === apps.map((a) => a.id).join()) { b.hidden = true; return; }
  const names = apps.map((a) => `${a.name}${a.version ? ` ${a.version}` : ''}`);
  b.hidden = false;
  b.replaceChildren(
    h('span', {}, h('b', {}, apps.length === 1 ? 'An update is out: ' : `${apps.length} updates are out: `), names.slice(0, 4).join(', '), names.length > 4 ? '…' : ''),
    h('span', { class: 'spacer' }),
    h('button', { type: 'button', class: 'update', onclick: () => updateAll() }, apps.length === 1 ? 'Update' : 'Update all'),
    h('button', { type: 'button', onclick: () => { state.tab = 'installed'; render(); } }, 'Show'),
    h('button', { type: 'button', class: 'plain', 'aria-label': 'Hide', onclick: () => { state.bannerHidden = apps.map((a) => a.id).join(); renderBanner(); } }, '✕'));
}

async function load(fresh = false) {
  try {
    state.data = await api(`/api/apps${fresh ? '?fresh=1' : ''}`);
    render();
    // Sizes the lists don't give come from the apps' releases, after the page is up.
    api('/api/sizes').then((r) => {
      let any = false;
      for (const a of state.data.apps) if (!a.size && r.sizes[a.id]) { a.size = r.sizes[a.id]; any = true; }
      if (any) render();
    }).catch(() => {});
  } catch (e) { toast(e.message, true); }
}

$$('[data-tab]').forEach((b) => b.addEventListener('click', () => { state.tab = b.dataset.tab; render(); }));
$('[data-search]').addEventListener('input', (e) => { state.query = e.target.value.trim(); render(); });
$('[data-refresh]').addEventListener('click', async (e) => {
  e.target.disabled = true;
  await checkUpdates(true);
  e.target.disabled = false;
});
$('[data-check-updates]').addEventListener('click', () => checkUpdates());
$('[data-update-all]').addEventListener('click', () => updateAll());
$('[data-add-source]').addEventListener('submit', async (e) => {
  e.preventDefault();
  const input = e.target.elements.url;
  try {
    const r = await api('/api/sources/add', { url: input.value });
    input.value = '';
    toast(`Added ${r.source.name}.`);
    await load();
  } catch (err) { toast(err.message, true); }
});
$('[data-reset-sources]').addEventListener('click', () => sourceAction('reset', {}));
$('[data-details]').addEventListener('click', (e) => { if (e.target === e.currentTarget) closeDetails(); });
document.addEventListener('keydown', (e) => {
  const v = $('[data-viewer]');
  if (!v.hidden) {
    if (e.key === 'Escape') closeViewer();
    else if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') v.go(e.key === 'ArrowLeft' ? -1 : 1);
    else return;
    e.preventDefault();
    return;
  }
  if (e.key === 'Escape') closeDetails();
});

// Every time it opens: what was read before at once; then (unless looking is off) the sources read again and every
// installed app asked in one go; with looking off, the sources only. Then a check made elsewhere (the tray) shows by itself.
await load();
state.status = await api('/api/updates/status').catch(() => null);
render();
$('[data-refresh]').disabled = true;
if (state.status?.mode !== 'off') await checkUpdates(true);
else {
  state.updates = Object.fromEntries(Object.keys(state.status?.updates || {}).map((id) => [id, true]));
  await load(true);
  state.checking = false;
  render();
}
$('[data-refresh]').disabled = false;
setInterval(pollStatus, 60_000);
document.addEventListener('visibilitychange', pollStatus);
window.addEventListener('focus', pollStatus);
