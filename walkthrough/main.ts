import '../resources/css/app.css';
import { customerUpdate, postmortem, sortedEvidence, statusPost } from '../resources/ts/core/export.ts';
import {
  ACTION_LABELS, DISPOSITION_LABELS, FACTOR_LABELS, METRICS, SEVERITIES, STATUS_LABELS,
  blamelessCheck, cadence, durations, milestoneProblems, portfolio,
  type ActionKind, type Disposition, type FactorCategory, type Milestones, type Snapshot, type Status, type Severity, type Visibility,
} from '../resources/ts/core/incident.ts';
import { parseLogs, timeNote, FORMAT_LABELS, LIMITS, type ImportResult, type LogFormat } from '../resources/ts/core/import.ts';
import { formatDuration, isZone, localToUtcIso, resolveWall, toIso, zoned } from '../resources/ts/core/time.ts';
import { $, h } from '../resources/ts/ui/dom.ts';
import { renderDiagram } from '../resources/ts/ui/diagram.ts';
import { ROUTES, bullet, routeOf } from '../resources/ts/ui/routes.ts';
import { wireTabs } from '../resources/ts/ui/tabs.ts';

const viewerTz = Intl.DateTimeFormat().resolvedOptions().timeZone;
let original: Snapshot;
let snap: Snapshot;
let history: { incidents: (Milestones & { id: number; title: string; severity: Severity })[] };
const included = new Set<number>();
let filter = 'all';
let routeFilter = '';
let axisZone = 'UTC';
let preview: ReturnType<typeof wireTabs>;
let lastImport: ImportResult | null = null;

function say(msg: string, kind: 'ok' | 'error' | 'warn' = 'ok') {
  const el = $('status');
  el.textContent = msg;
  el.className = kind === 'ok' ? 'flash' : `flash flash-${kind}`;
  el.hidden = false;
}

const utc = (iso: string) => `${zoned(iso, 'UTC').wall} UTC`;
const nextId = (xs: { id: number }[]) => Math.max(0, ...xs.map((x) => x.id)) + 1;
const nowIso = () => toIso(Date.now());

function when(iso: string, tz: string) {
  const local = zoned(iso, tz);
  const mine = zoned(iso, viewerTz);
  return h('span', { class: 'when' },
    h('time', { class: 'utc', datetime: iso }, utc(iso)),
    h('span', {}, `${local.wall.slice(11)} ${tz} (UTC${local.offset})`),
    h('span', {}, `You: ${mine.wall.slice(11)} ${viewerTz}`));
}

function fieldError(id: string, msg: string | null) {
  const input = $(id);
  const err = $(`${id}-error`);
  err.textContent = msg ?? '';
  err.hidden = !msg;
  if (msg) { input.setAttribute('aria-invalid', 'true'); input.setAttribute('aria-errormessage', `${id}-error`); }
  else { input.removeAttribute('aria-invalid'); input.removeAttribute('aria-errormessage'); }
  return !msg;
}

/* Header, metrics and diagram ------------------------------------------------------------------ */

function renderHead() {
  const i = snap.incident;
  $('title').textContent = i.title;
  const sev = $('sev');
  sev.textContent = SEVERITIES[i.severity].label;
  sev.className = `sev sev-${i.severity}`;
  sev.title = SEVERITIES[i.severity].meaning;
  $('status-tag').textContent = STATUS_LABELS[i.status];
  $('affected').textContent = i.affected_service;
  const row = (dt: string, dd: string, cls = '') => h('div', {}, h('dt', {}, dt), h('dd', { class: cls }, dd));
  $('meta').replaceChildren(
    row('Impact started', utc(i.started_at), 'num'),
    row('Resolved', i.resolved_at ? utc(i.resolved_at) : 'Not yet', i.resolved_at ? 'num' : ''),
    row('Incident zone', `${i.timezone} (UTC${zoned(i.started_at, i.timezone).offset})`),
    row('Your zone', viewerTz),
  );
  const d = durations(i);
  const c = cadence(snap);
  $('metrics').replaceChildren(
    ...METRICS.map((m) => h('div', { class: 'metric' },
      h('dt', {}, `${m.label} (${m.key.toUpperCase()})`),
      h('dd', {}, h('span', { class: d[m.key] === null ? 'value missing' : 'value' }, d[m.key] === null ? 'Not recorded' : formatDuration(d[m.key]!)),
        h('span', { class: 'def' }, m.definition)))),
    h('div', { class: 'metric' },
      h('dt', {}, 'Customer updates'),
      h('dd', {}, h('span', { class: 'value' }, String(c.updates)),
        h('span', { class: 'def' }, c.target_minutes === null ? 'Not required at this severity'
          : `${c.gaps.length ? `${c.gaps.length} gap${c.gaps.length > 1 ? 's' : ''} over` : 'No gap over'} the ${c.target_minutes}-minute policy`))),
  );
  const problems = milestoneProblems(i);
  $('problems').replaceChildren(...problems.map((p) => h('p', { class: 'flash flash-warn' }, `Check the milestones: ${p}`)));
}

function renderDiagramArea() {
  const rows = renderDiagram($('diagram'), snap, {
    axisZone,
    onStation: (id) => { selectWork('tab-timeline'); filter = 'all'; routeFilter = ''; syncFilters(); renderTimeline(); location.hash = `ev-${id}`; },
  });
  $('legend').replaceChildren(
    ...rows.map((r) => h('li', {}, bullet(r), r.label)),
    h('li', {}, h('span', { class: 'swatch', 'aria-hidden': 'true' }), 'Customer impact (start to mitigation)'),
  );
}

/* Timeline ------------------------------------------------------------------------------------- */

function syncFilters() {
  for (const r of document.querySelectorAll<HTMLInputElement>('input[name=filter]')) r.checked = r.value === filter;
  $<HTMLSelectElement>('route-filter').value = routeFilter;
}

function renderTimeline() {
  const all = sortedEvidence(snap);
  const shown = all.filter((e) => (filter === 'all' || e.visibility === filter) && (!routeFilter || routeOf(e.source).key === routeFilter));
  $('count').textContent = `${shown.length} of ${all.length} entries, by time then entry number`;
  $('n-timeline').textContent = String(all.length);
  const tz = snap.incident.timezone;
  $('entries').replaceChildren(...(shown.length ? shown.map((e) => {
    const route = routeOf(e.source);
    const isLog = !!e.time_note;
    return h('li', { class: 'entry', id: `ev-${e.id}`, tabindex: '-1' },
      when(e.occurred_at, tz),
      h('div', { class: 'what' },
        h('div', { class: 'what-head' },
          bullet(route), h('span', { class: 'source' }, e.source),
          h('span', { class: `tag tag-${e.visibility}` }, e.visibility === 'internal' ? 'Internal' : 'Customer-visible'),
          e.count > 1 && e.last_occurred_at ? h('span', { class: 'tag' }, `x${e.count} until ${zoned(e.last_occurred_at, 'UTC').wall.slice(11)} UTC`) : null,
          h('span', { class: 'entry-no num' }, `#${e.id}`)),
        h('p', { class: isLog ? 'body log' : 'body' }, e.body),
        e.time_note ? h('p', { class: 'time-note' }, `Time read from ${e.time_note}.`) : null));
  }) : [h('li', { class: 'empty' }, 'No entries match these filters. Choose All and Every line to see the whole timeline.')]));
}

/* Import --------------------------------------------------------------------------------------- */

function renderImport(res: ImportResult, ms: number) {
  const s = res.stats;
  const tz = snap.incident.timezone;
  $('parse-time').textContent = `Parsed ${s.lines} lines in ${ms < 1 ? ms.toFixed(2) : ms.toFixed(1)} ms in this browser.`;
  const formats = Object.entries(s.formats).filter(([, n]) => n > 0).map(([f, n]) => `${FORMAT_LABELS[f as LogFormat]} ${n}`).join(', ');
  const warnCodeClass = (code: string) => (code === 'assumed_zone' ? 'c-info' : '');
  const out: (Node | string)[] = [
    h('h3', { style: 'margin-top:1.5rem' }, 'Preview'),
    h('p', { class: 'import-stats' },
      h('span', {}, h('b', {}, String(s.entries)), ' entries'),
      h('span', {}, h('b', {}, String(s.collapsed)), ' repeats merged'),
      h('span', {}, h('b', {}, String(s.skipped_success)), ' 2xx/3xx skipped'),
      h('span', {}, h('b', {}, String(s.unparsed)), ' unparsed'),
      h('span', {}, h('b', {}, String(s.continuation)), ' continuation lines'),
      formats ? h('span', {}, `Formats: ${formats}`) : null),
  ];
  if (res.warnings.length) {
    out.push(h('ul', { class: 'warnings', 'aria-label': 'Parser warnings' },
      ...res.warnings.map((w) => h('li', {}, h('code', { class: warnCodeClass(w.code) }, w.code), h('span', {}, w.message)))));
  }
  if (!res.entries.length) {
    out.push(h('p', { class: 'empty' }, 'No entries to import. Check the warnings above, or paste lines from one of the supported formats.'));
  } else {
    const allBox = h('input', { type: 'checkbox', id: 'imp-all', checked: true, 'aria-label': 'Select all entries' }) as HTMLInputElement;
    const body = h('tbody', {}, ...res.entries.map((e) => h('tr', {},
      h('td', { class: 'cell-check' }, h('input', { type: 'checkbox', class: 'imp-row', value: String(e.line), checked: true, 'aria-label': `Import line ${e.line}` })),
      h('td', { class: 'num' }, h('time', { datetime: e.occurred_at }, utc(e.occurred_at)), h('br'), h('span', { class: 'hint' }, `${zoned(e.occurred_at, tz).wall.slice(11)} ${tz}`)),
      h('td', {}, h('span', { style: 'display:inline-flex;gap:0.375rem;align-items:center' }, bullet(routeOf(e.source)), e.source)),
      h('td', {}, h('span', { class: `tag tag-${e.level}` }, e.level)),
      h('td', { class: 'num' }, e.count > 1 ? `x${e.count}` : '1'),
      h('td', { class: 'log' }, e.body),
      h('td', { class: 'hint' }, timeNote(e)))));
    const commit = h('button', { class: 'btn', type: 'button', id: 'imp-commit' }, `Add ${res.entries.length} to timeline`);
    const update = () => {
      const n = body.querySelectorAll<HTMLInputElement>('.imp-row:checked').length;
      commit.textContent = n ? `Add ${n} to timeline` : 'Select entries to add';
      commit.toggleAttribute('disabled', n === 0);
      allBox.checked = n === res.entries.length;
      allBox.indeterminate = n > 0 && n < res.entries.length;
    };
    allBox.addEventListener('change', () => { for (const c of body.querySelectorAll<HTMLInputElement>('.imp-row')) c.checked = allBox.checked; update(); });
    body.addEventListener('change', update);
    commit.addEventListener('click', () => commitImport(res, new Set([...body.querySelectorAll<HTMLInputElement>('.imp-row:checked')].map((c) => Number(c.value)))));
    out.push(
      h('div', { class: 'table-wrap' }, h('table', { class: 'data' },
        h('caption', { class: 'visually-hidden' }, 'Parsed entries, ordered by time'),
        h('thead', {}, h('tr', {},
          h('th', { scope: 'col', class: 'cell-check' }, allBox),
          h('th', { scope: 'col' }, 'Time'), h('th', { scope: 'col' }, 'Source'), h('th', { scope: 'col' }, 'Level'),
          h('th', { scope: 'col', class: 'num' }, 'Count'), h('th', { scope: 'col' }, 'Entry'), h('th', { scope: 'col' }, 'How the time was read'))),
        body)),
      h('div', { class: 'actions', style: 'margin-top:1rem' }, commit, h('span', { class: 'hint' }, 'Imported entries are internal until you share them.')),
    );
  }
  if (s.unparsed) {
    const more = res.unparsed.length < s.unparsed ? ` (showing first ${res.unparsed.length})` : '';
    out.push(h('details', { style: 'margin-top:1rem' },
      h('summary', {}, `${s.unparsed} unparsed line${s.unparsed === 1 ? '' : 's'}${more}`),
      h('pre', { class: 'unparsed', tabindex: '0' }, res.unparsed.map((u) => `${String(u.line).padStart(5)}  ${u.text}`).join('\n'))));
  }
  $('import-result').replaceChildren(...out);
}

function commitImport(res: ImportResult, lines: Set<number>) {
  let id = nextId(snap.evidence);
  let added = 0;
  for (const e of res.entries) {
    if (!lines.has(e.line)) continue;
    snap.evidence.push({ id: id++, occurred_at: e.occurred_at, last_occurred_at: e.last_occurred_at, count: e.count, visibility: 'internal', source: e.source, time_note: timeNote(e), body: e.body });
    added++;
  }
  $('import-result').replaceChildren();
  $('parse-time').textContent = '';
  renderAll();
  say(`Added ${added} imported ${added === 1 ? 'entry' : 'entries'} to the timeline and the line diagram. They are internal.`);
  $('status').scrollIntoView({ block: 'nearest' });
}

/* Hypotheses ----------------------------------------------------------------------------------- */

function evidenceLabel(id: number) {
  const e = snap.evidence.find((x) => x.id === id);
  return e ? `#${id} ${e.source}` : `#${id}`;
}

function renderHypotheses() {
  $('n-hypotheses').textContent = String(snap.hypotheses.length);
  const tz = snap.incident.timezone;
  $('hyp-list').replaceChildren(...snap.hypotheses.map((hy) => {
    const select = h('select', { id: `disp-${hy.id}` }) as HTMLSelectElement;
    for (const d of Object.keys(DISPOSITION_LABELS) as Disposition[]) {
      select.append(h('option', { value: d, selected: d === hy.disposition }, DISPOSITION_LABELS[d]));
    }
    const boxes = sortedEvidence(snap).map((e) => h('label', { class: 'check' },
      h('input', { type: 'checkbox', value: String(e.id), checked: hy.evidence_ids.includes(e.id) }),
      h('span', {}, h('time', { datetime: e.occurred_at }, `#${e.id} · ${zoned(e.occurred_at, 'UTC').wall.slice(11)} UTC · ${e.source}`),
        e.body.length > 110 ? `${e.body.slice(0, 109)}...` : e.body)));
    const note = h('textarea', { id: `note-${hy.id}`, maxlength: 2000, rows: 3 }, hy.note ?? '') as HTMLTextAreaElement;
    const err = h('p', { class: 'error', id: `disp-${hy.id}-error`, hidden: true });
    const form = h('form', { class: 'form-grid', novalidate: true },
      h('div', { class: 'field' }, h('label', { for: `disp-${hy.id}` }, 'Disposition'), select),
      h('fieldset', {}, h('legend', {}, 'Evidence it rests on'), h('div', { class: 'check-list' }, ...boxes)),
      h('div', { class: 'field' }, h('label', { for: `note-${hy.id}` }, 'Why'), note),
      err,
      h('div', { class: 'actions' }, h('button', { class: 'btn btn-quiet', type: 'submit' }, 'Save')));
    form.addEventListener('submit', (ev) => {
      ev.preventDefault();
      const ids = [...form.querySelectorAll<HTMLInputElement>('input[type=checkbox]:checked')].map((c) => Number(c.value));
      const disp = select.value as Disposition;
      if (disp !== 'open' && !ids.length) {
        fieldError(`disp-${hy.id}`, 'Link at least one evidence entry before confirming or rejecting.');
        select.focus();
        return;
      }
      if (disp !== hy.disposition) hy.decided_at = disp === 'open' ? null : nowIso();
      hy.disposition = disp;
      hy.evidence_ids = ids.sort((a, b) => a - b);
      hy.note = note.value.trim() || null;
      renderHypotheses();
      preview.render();
      say(`Hypothesis marked ${DISPOSITION_LABELS[disp].toLowerCase()} with ${ids.length} linked ${ids.length === 1 ? 'entry' : 'entries'}. The postmortem is updated.`);
      document.getElementById(`hyp-${hy.id}`)?.focus();
    });
    return h('li', { class: `hyp is-${hy.disposition}`, id: `hyp-${hy.id}`, tabindex: '-1' },
      h('div', { class: 'what-head' },
        h('span', { class: `tag tag-${hy.disposition}` }, DISPOSITION_LABELS[hy.disposition]),
        h('span', { class: 'hint' }, `Recorded ${utc(hy.recorded_at)}${hy.decided_at ? `, decided ${zoned(hy.decided_at, 'UTC').wall.slice(11)} UTC` : ''}`)),
      h('p', { class: 'hyp-statement' }, hy.statement),
      hy.note ? h('p', { class: 'note' }, hy.note) : null,
      hy.evidence_ids.length
        ? h('div', { class: 'chips' }, ...hy.evidence_ids.map((id) => {
          const e = snap.evidence.find((x) => x.id === id);
          return h('a', { class: 'chip', href: `#ev-${id}`, 'data-ev': String(id) }, e ? bullet(routeOf(e.source)) : '', evidenceLabel(id));
        }))
        : h('p', { class: 'hint' }, 'No evidence linked yet.'),
      h('details', {}, h('summary', {}, 'Change disposition and evidence'), form),
      h('span', { class: 'visually-hidden' }, `Times in ${tz}`));
  }));
}

/* Postmortem ----------------------------------------------------------------------------------- */

function renderPostmortem() {
  const findings = blamelessCheck(snap);
  $('blameless').replaceChildren(findings.length
    ? h('div', { class: 'flash flash-warn', role: 'note' },
      h('p', {}, h('b', {}, `Blameless check: ${findings.length} phrase${findings.length === 1 ? '' : 's'} to rewrite`)),
      h('ul', { style: 'margin:0.5rem 0 0;padding-left:1.25rem' }, ...findings.map((f) => h('li', {}, `${f.field}: "${f.phrase}". ${f.advice}`))))
    : h('p', { class: 'flash' }, 'Blameless check: no blame or hindsight phrases in the summary, notes, factors or action items.'));
  $('factors').replaceChildren(...(snap.factors.length ? snap.factors.map((f) => h('tr', {},
    h('td', {}, FACTOR_LABELS[f.category]), h('td', {}, f.description))) : [h('tr', {}, h('td', { colspan: 2, class: 'empty' }, 'None yet. Start with the trigger, then the conditions that let it hurt.'))]));
  const today = new Date().toISOString().slice(0, 10);
  const actions = [...snap.actions].sort((a, b) => a.due_on.localeCompare(b.due_on) || a.id - b.id);
  const open = actions.filter((a) => !a.done).length;
  $('actions-count').textContent = `${open} open, ${actions.length - open} done`;
  $('actions').replaceChildren(...actions.map((a) => {
    const box = h('input', { type: 'checkbox', checked: a.done, 'aria-label': `Done: ${a.title}` }) as HTMLInputElement;
    box.addEventListener('change', () => { a.done = box.checked; renderPostmortem(); preview.render(); say(a.done ? 'Action item marked done.' : 'Action item reopened.'); });
    const overdue = !a.done && a.due_on < today;
    return h('tr', { class: a.done ? 'is-done' : '' },
      h('td', { class: 'cell-check' }, box), h('td', {}, a.title), h('td', {}, ACTION_LABELS[a.kind]), h('td', {}, a.owner),
      h('td', { class: 'num' }, a.due_on, overdue ? h('span', { class: 'tag tag-error', style: 'margin-left:0.375rem' }, 'overdue') : null));
  }));
}

/* Status updates ------------------------------------------------------------------------------- */

let postStatus: Status = 'investigating';
function regeneratePost() {
  const at = localToUtcIso($<HTMLInputElement>('post-at').value, snap.incident.timezone);
  if (!fieldError('post-at', at ? null : 'Enter a time that exists in the incident zone.')) return;
  const p = statusPost(snap, postStatus, at!);
  $('post-title').textContent = p.title;
  $<HTMLTextAreaElement>('post-body').value = p.body;
}

function renderStatus() {
  const c = cadence(snap);
  const i = snap.incident;
  $('cadence').replaceChildren(
    h('li', {}, c.target_minutes === null ? `${SEVERITIES[i.severity].label}: no customer updates required.` : `${SEVERITIES[i.severity].label}: at least every ${c.target_minutes} minutes until resolved.`),
    h('li', {}, `${c.updates} customer-visible update${c.updates === 1 ? '' : 's'}${c.first_update_seconds === null ? '' : `; the first came ${formatDuration(c.first_update_seconds)} after ${snap.incident.detected_at ? 'detection' : 'impact start'}`}.`),
    ...(c.gaps.length ? c.gaps.map((g) => h('li', {}, `Gap ${zoned(g.from, 'UTC').wall.slice(11, 16)} to ${zoned(g.to, 'UTC').wall.slice(11, 16)} UTC: ${formatDuration(g.seconds)}.`)) : [h('li', {}, 'No gap longer than the policy.')]),
  );
}

/* History -------------------------------------------------------------------------------------- */

function renderHistory() {
  const rows = history.incidents.map((x) => (x.id === snap.incident.id ? { ...x, ...snap.incident } : x));
  const p = portfolio(rows);
  const cell = (v: number | null) => h('td', { class: 'num' }, v === null ? 'n/a' : formatDuration(v));
  $('history').replaceChildren(...rows.map((x) => {
    const d = durations(x);
    return h('tr', {}, h('td', {}, x.title), h('td', {}, SEVERITIES[x.severity].label), cell(d.ttd), cell(d.tta), cell(d.ttm), cell(d.ttr));
  }));
  const keys = ['ttd', 'tta', 'ttm', 'ttr'] as const;
  $('history-foot').replaceChildren(
    h('tr', {}, h('td', { colspan: 2 }, 'Mean (MTTD, MTTA, MTTM, MTTR)'), ...keys.map((k) => cell(p[k].mean))),
    h('tr', {}, h('td', { colspan: 2 }, 'Median'), ...keys.map((k) => cell(p[k].median))),
    h('tr', {}, h('td', { colspan: 2 }, 'Incidents counted (n)'), ...keys.map((k) => h('td', { class: 'num' }, String(p[k].n)))),
  );
  $('history-note').textContent = `${rows.length} synthetic incidents; the open one updates as you edit its milestones`;
}

/* Export preview ------------------------------------------------------------------------------- */

function renderIncludeList() {
  $('include-list').replaceChildren(...sortedEvidence(snap).filter((e) => e.visibility === 'internal').map((e) => {
    const box = h('input', { type: 'checkbox', value: String(e.id), checked: included.has(e.id) }) as HTMLInputElement;
    box.addEventListener('change', () => { box.checked ? included.add(e.id) : included.delete(e.id); preview.render(); });
    return h('label', { class: 'check' }, box, h('span', {}, h('time', { datetime: e.occurred_at }, `#${e.id} · ${zoned(e.occurred_at, 'UTC').wall.slice(11)} UTC · ${e.source}`),
      e.body.length > 90 ? `${e.body.slice(0, 89)}...` : e.body));
  }));
}

function download(name: string, text: string, type = 'text/markdown') {
  const a = h('a', { href: URL.createObjectURL(new Blob([text], { type: `${type};charset=utf-8` })), download: name });
  document.body.append(a);
  a.click();
  setTimeout(() => { URL.revokeObjectURL(a.getAttribute('href')!); a.remove(); }, 0);
  say(`Downloaded ${name}.`);
}

function renderAll() {
  renderHead();
  renderDiagramArea();
  renderTimeline();
  renderHypotheses();
  renderPostmortem();
  renderStatus();
  renderHistory();
  renderIncludeList();
  preview.render();
}

/* Work-area tabs, synced with the URL hash so a panel can be linked. --------------------------- */

const workTabs = () => [...document.querySelectorAll<HTMLButtonElement>('#worktabs [role=tab]')];
function selectWork(id: string, focus = false) {
  for (const t of workTabs()) {
    const on = t.id === id;
    t.setAttribute('aria-selected', String(on));
    t.tabIndex = on ? 0 : -1;
    $(t.getAttribute('aria-controls')!).hidden = !on;
  }
  if (focus) $(id).focus();
}

function wireWorkTabs() {
  const tabs = workTabs();
  tabs.forEach((t, k) => {
    t.type = 'button';
    t.addEventListener('click', () => { selectWork(t.id); history_replace(t.id); });
    t.addEventListener('keydown', (e) => {
      const n = e.key === 'ArrowRight' ? k + 1 : e.key === 'ArrowLeft' ? k - 1 : e.key === 'Home' ? 0 : e.key === 'End' ? tabs.length - 1 : null;
      if (n === null) return;
      e.preventDefault();
      const next = tabs[(n + tabs.length) % tabs.length];
      selectWork(next.id, true);
      history_replace(next.id);
    });
  });
  const fromHash = () => {
    const hash = location.hash.slice(1);
    if (hash.startsWith('ev-')) { selectWork('tab-timeline'); requestAnimationFrame(() => document.getElementById(hash)?.focus()); return; }
    if (hash.startsWith('hyp-')) { selectWork('tab-hypotheses'); return; }
    if (tabs.some((t) => t.id === `tab-${hash}`)) selectWork(`tab-${hash}`);
  };
  addEventListener('hashchange', fromHash);
  fromHash();
}
const history_replace = (tabId: string) => window.history.replaceState(null, '', `#${tabId.slice(4)}`);

/* Boot ----------------------------------------------------------------------------------------- */

async function load<T>(path: string, text = false): Promise<T> {
  const res = await fetch(path);
  if (!res.ok) throw new Error(`${path}: HTTP ${res.status}`);
  return (text ? res.text() : res.json()) as Promise<T>;
}

async function main() {
  try {
    [original, history] = await Promise.all([load<Snapshot>('./incident.json'), load<typeof history>('./history.json')]);
  } catch (e) {
    $('title').textContent = 'Could not load the sample incident';
    say(`${(e as Error).message}. Reload the page to try again.`, 'error');
    return;
  }
  snap = structuredClone(original);
  axisZone = snap.incident.timezone;
  const zoneSel = $<HTMLSelectElement>('axis-zone');
  for (const z of [...new Set([snap.incident.timezone, 'UTC', viewerTz])]) zoneSel.append(h('option', { value: z, selected: z === axisZone }, z === viewerTz ? `${z} (yours)` : z === snap.incident.timezone ? `${z} (incident)` : z));
  zoneSel.addEventListener('change', () => { axisZone = zoneSel.value; renderDiagramArea(); });
  $('occurred-label').textContent = `Time in ${snap.incident.timezone}`;
  $('post-at-label').textContent = `Post time in ${snap.incident.timezone}`;
  const routeSel = $<HTMLSelectElement>('route-filter');
  for (const r of ROUTES) routeSel.append(h('option', { value: r.key }, r.label));
  routeSel.addEventListener('change', () => { routeFilter = routeSel.value; renderTimeline(); });
  const zl = $('zones');
  for (const z of (Intl as unknown as { supportedValuesOf?: (k: string) => string[] }).supportedValuesOf?.('timeZone') ?? ['UTC']) zl.append(h('option', { value: z }));
  for (const c of Object.keys(FACTOR_LABELS) as FactorCategory[]) $('f-category').append(h('option', { value: c }, FACTOR_LABELS[c]));
  for (const k of Object.keys(ACTION_LABELS) as ActionKind[]) $('a-kind').append(h('option', { value: k }, ACTION_LABELS[k]));
  $('policy').replaceChildren(...(Object.keys(SEVERITIES) as Severity[]).map((k) => h('tr', {},
    h('td', {}, h('span', { class: `sev sev-${k}` }, SEVERITIES[k].label)), h('td', {}, SEVERITIES[k].meaning),
    h('td', { class: 'num' }, SEVERITIES[k].updateMinutes === null ? 'none' : `${SEVERITIES[k].updateMinutes} min`))));
  $('metric-defs').replaceChildren(...METRICS.map((m) => h('li', {}, `${m.label} (${m.key.toUpperCase()}): ${m.definition.toLowerCase()}.`)));
  $('status-choices').replaceChildren(...(Object.keys(STATUS_LABELS) as Status[]).map((st) => {
    const r = h('input', { type: 'radio', name: 'post-status', value: st, checked: st === postStatus }) as HTMLInputElement;
    r.addEventListener('change', () => { postStatus = st; regeneratePost(); });
    return h('label', { class: 'choice' }, r, STATUS_LABELS[st]);
  }));

  preview = wireTabs(document.querySelector('[data-preview]')!, (id) => (id === 'tab-pm' ? postmortem(snap) : customerUpdate(snap, [...included])));
  wireWorkTabs();
  renderAll();
  regeneratePost();
  new ResizeObserver(() => renderDiagramArea()).observe($('diagram'));

  for (const r of document.querySelectorAll<HTMLInputElement>('input[name=filter]')) r.addEventListener('change', () => { filter = r.value; renderTimeline(); });

  $<HTMLFormElement>('evidence-form').addEventListener('submit', (e) => {
    e.preventDefault();
    const f = new FormData(e.target as HTMLFormElement);
    const wall = String(f.get('occurred_at') ?? '');
    const source = String(f.get('source') ?? '').trim();
    const body = String(f.get('body') ?? '').trim();
    const tz = snap.incident.timezone;
    const at = localToUtcIso(wall, tz);
    const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/.exec(wall);
    const gap = m && !at && resolveWall({ y: +m[1], mo: +m[2], d: +m[3], h: +m[4], mi: +m[5], s: +(m[6] ?? 0) }, tz).kind === 'gap';
    const ok = [
      fieldError('occurred_at', at ? null : gap ? `That time does not exist in ${tz}: clocks skip it when daylight saving starts.` : 'Enter a date and time, for example 2026-11-12 08:25:00.'),
      fieldError('source', source ? null : 'Enter where this came from.'),
      fieldError('body', body ? null : 'Describe what happened.'),
    ];
    if (ok.includes(false)) {
      say('Fix the highlighted fields to add this entry.', 'error');
      document.querySelector<HTMLElement>('#evidence-form [aria-invalid=true]')?.focus();
      return;
    }
    const id = nextId(snap.evidence);
    snap.evidence.push({ id, occurred_at: at!, last_occurred_at: null, count: 1, visibility: f.get('visibility') as Visibility, source, time_note: null, body });
    const amb = m && resolveWall({ y: +m[1], mo: +m[2], d: +m[3], h: +m[4], mi: +m[5], s: +(m[6] ?? 0) }, tz).kind === 'ambiguous';
    renderAll();
    say(`Added entry #${id} at ${utc(at!)}. It is placed by time, not by when you added it.${amb ? ' That wall time happens twice in this zone; the earlier one was used.' : ''}`, amb ? 'warn' : 'ok');
  });

  $<HTMLFormElement>('import-form').addEventListener('submit', (e) => {
    e.preventDefault();
    const text = $<HTMLTextAreaElement>('logs').value;
    const zone = $<HTMLInputElement>('zone').value.trim();
    const okText = fieldError('logs', !text.trim() ? 'Paste some log lines, or load the sample.' : new Blob([text]).size > LIMITS.maxInputBytes ? 'Paste at most 2 MB at a time.' : null);
    const okZone = fieldError('zone', isZone(zone) ? null : 'Use an Area/Location zone such as America/Chicago, or UTC. Abbreviations like CST mean more than one zone.');
    if (!okText || !okZone) { document.querySelector<HTMLElement>('#import-form [aria-invalid=true]')?.focus(); return; }
    const t0 = performance.now();
    lastImport = parseLogs(text, {
      assumeZone: zone,
      redact: $<HTMLInputElement>('redact').checked,
      includeSuccess: $<HTMLInputElement>('include-success').checked,
      collapseSeconds: Math.max(0, Math.min(3600, Number($<HTMLInputElement>('collapse').value) || 0)),
      window: { start: snap.incident.started_at, end: snap.incident.resolved_at },
    });
    renderImport(lastImport, performance.now() - t0);
  });
  $('load-sample').addEventListener('click', async () => {
    try {
      $<HTMLTextAreaElement>('logs').value = await load<string>('./sample.log', true);
      $<HTMLInputElement>('zone').value = snap.incident.timezone;
      fieldError('logs', null);
      $<HTMLTextAreaElement>('logs').focus();
      say('Loaded the sample logs: nginx and access logs, php-fpm and its slow log, and a debug.log fatal. Choose Parse.');
    } catch (err) { say(`Could not load sample.log (${(err as Error).message}).`, 'error'); }
  });

  $<HTMLFormElement>('hyp-form').addEventListener('submit', (e) => {
    e.preventDefault();
    const input = $<HTMLTextAreaElement>('statement');
    const statement = input.value.trim();
    if (!fieldError('statement', statement ? null : 'Write the hypothesis before recording it.')) { input.focus(); return; }
    snap.hypotheses.push({ id: nextId(snap.hypotheses), statement, disposition: 'open', note: null, recorded_at: nowIso(), decided_at: null, evidence_ids: [] });
    input.value = '';
    renderHypotheses();
    preview.render();
    say('Hypothesis recorded as open.');
  });

  $<HTMLFormElement>('factor-form').addEventListener('submit', (e) => {
    e.preventDefault();
    const d = $<HTMLInputElement>('f-description');
    if (!fieldError('f-description', d.value.trim() ? null : 'Describe the factor.')) { d.focus(); return; }
    snap.factors.push({ id: nextId(snap.factors), category: $<HTMLSelectElement>('f-category').value as FactorCategory, description: d.value.trim() });
    d.value = '';
    renderPostmortem();
    preview.render();
    say('Contributing factor added. The blameless check ran again.');
  });

  $<HTMLFormElement>('action-form').addEventListener('submit', (e) => {
    e.preventDefault();
    const title = $<HTMLInputElement>('a-title').value.trim();
    const owner = $<HTMLInputElement>('a-owner').value.trim();
    const due = $<HTMLInputElement>('a-due').value;
    const ok = [
      fieldError('a-title', title ? null : 'Describe the action.'),
      fieldError('a-owner', owner ? null : 'Every action needs an owner.'),
      fieldError('a-due', /^\d{4}-\d{2}-\d{2}$/.test(due) ? null : 'Every action needs a due date.'),
    ];
    if (ok.includes(false)) { document.querySelector<HTMLElement>('#action-form [aria-invalid=true]')?.focus(); return; }
    snap.actions.push({ id: nextId(snap.actions), title, kind: $<HTMLSelectElement>('a-kind').value as ActionKind, owner, due_on: due, done: false });
    $<HTMLInputElement>('a-title').value = '';
    renderPostmortem();
    preview.render();
    say('Action item added.');
  });

  $('post-at').addEventListener('change', regeneratePost);
  $('post-reset').addEventListener('click', regeneratePost);
  $<HTMLFormElement>('status-form').addEventListener('submit', (e) => {
    e.preventDefault();
    const at = localToUtcIso($<HTMLInputElement>('post-at').value, snap.incident.timezone);
    const body = $<HTMLTextAreaElement>('post-body').value.trim();
    if (!at || !body) { regeneratePost(); return; }
    const id = nextId(snap.evidence);
    snap.evidence.push({ id, occurred_at: at, last_occurred_at: null, count: 1, visibility: 'customer', source: 'Status page', time_note: null, body: `${STATUS_LABELS[postStatus]}: ${body}` });
    renderAll();
    say(`Posted as customer-visible entry #${id} at ${utc(at)}. The cadence check is updated.`);
  });

  $('reset').addEventListener('click', () => {
    snap = structuredClone(original);
    included.clear();
    renderAll();
    say('Sample data reset to the seeded incident.');
  });
  $('dl-customer').addEventListener('click', () => download('customer-update.md', customerUpdate(snap, [...included])));
  $('dl-postmortem').addEventListener('click', () => download('postmortem.md', postmortem(snap)));
  $('dl-json').addEventListener('click', () => download('incident.json', JSON.stringify(snap, null, 2) + '\n', 'application/json'));
  try {
    const bench = await load<{ node: { lines: number; ms: number }; php: { lines: number; ms: number }; run: string | null }>('./bench.json');
    const note = $('build-note');
    note.textContent = `Parser speed, median of 7 runs on the runner that built this page: ${bench.node.lines.toLocaleString('en-US')} nginx error lines in ${bench.node.ms} ms (TypeScript, Node) and ${bench.php.ms} ms (PHP). `;
    if (bench.run) note.append(h('a', { href: bench.run }, 'Build log'), '.');
  } catch { /* bench.json is optional */ }
}

main();
