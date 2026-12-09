import '../resources/css/app.css';
import {
  customerUpdate, postmortem, sortedEvidence, zoned, localToUtcIso, STATUS_LABELS, DISPOSITION_LABELS,
  type Snapshot, type Disposition, type Visibility,
} from '../resources/ts/export';
import { wireTabs } from '../resources/ts/tabs';

const $ = <T extends HTMLElement = HTMLElement>(id: string) => document.getElementById(id) as T;
const viewerTz = Intl.DateTimeFormat().resolvedOptions().timeZone;

/** Element builder: text only, never innerHTML, so user input cannot become markup. */
function h(tag: string, attrs: Record<string, string> = {}, ...kids: (Node | string)[]) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, v);
  el.append(...kids);
  return el;
}

let original: Snapshot;
let snap: Snapshot;
const included = new Set<number>();
let filter = 'all';
let tabs: ReturnType<typeof wireTabs>;

function say(msg: string, error = false) {
  const s = $('status');
  s.textContent = msg;
  s.className = error ? 'flash flash-error' : 'flash';
  s.hidden = false;
}

function when(iso: string, tz: string) {
  const local = zoned(iso, tz);
  const mine = zoned(iso, viewerTz);
  return h('span', { class: 'when' },
    h('time', { class: 'utc', datetime: iso }, `${zoned(iso, 'UTC').wall} UTC`),
    h('span', {}, `${local.wall} ${tz} (UTC${local.offset})`),
    h('span', {}, `You: ${mine.wall.slice(11)} ${viewerTz} (UTC${mine.offset})`));
}

function renderHead() {
  const i = snap.incident;
  $('title').textContent = i.title;
  const row = (dt: string, dd: string, cls = '') => h('div', {}, h('dt', {}, dt), h('dd', { class: cls }, dd));
  $('meta').replaceChildren(
    row('Severity', i.severity.toUpperCase()),
    row('Status', STATUS_LABELS[i.status]),
    row('Started', `${zoned(i.started_at, 'UTC').wall} UTC`, 'num'),
    row('Resolved', i.resolved_at ? `${zoned(i.resolved_at, 'UTC').wall} UTC` : 'Not yet', i.resolved_at ? 'num' : ''),
    row('Display zone', `${i.timezone} (UTC${zoned(i.started_at, i.timezone).offset})`),
  );
  $('occurred-label').textContent = `Time in ${i.timezone}`;
}

function renderTimeline() {
  const all = sortedEvidence(snap);
  const shown = all.filter((e) => filter === 'all' || e.visibility === filter);
  $('count').textContent = `${shown.length} of ${all.length} entries, ordered by time, then entry number`;
  $('entries').replaceChildren(...(shown.length ? shown.map((e) => h('li', { class: 'entry' },
    when(e.occurred_at, snap.incident.timezone),
    h('div', { class: 'what' },
      h('div', { class: 'what-head' },
        h('span', { class: `badge badge-${e.visibility}` }, e.visibility === 'internal' ? 'Internal' : 'Customer-visible'),
        h('span', { class: 'source' }, e.source),
        h('span', { class: 'entry-no num' }, `#${e.id}`)),
      h('p', { class: 'body' }, e.body)))) : [h('li', { class: 'empty' }, 'No entries match this filter.')]));

  const internal = all.filter((e) => e.visibility === 'internal');
  $('include-list').replaceChildren(...internal.map((e) => {
    const box = h('input', { type: 'checkbox', value: String(e.id) }) as HTMLInputElement;
    box.checked = included.has(e.id);
    box.addEventListener('change', () => { box.checked ? included.add(e.id) : included.delete(e.id); tabs.render(); });
    const text = e.body.length > 90 ? `${e.body.slice(0, 89)}...` : e.body;
    return h('label', { class: 'check' }, box, h('span', {}, h('time', { datetime: e.occurred_at }, `#${e.id} · ${zoned(e.occurred_at, 'UTC').wall.slice(11)} UTC`), text));
  }));
}

function renderHypotheses() {
  $('hyp-count').textContent = String(snap.hypotheses.length);
  $('hyp-list').replaceChildren(...snap.hypotheses.map((hy) => {
    const select = h('select', { id: `disp-${hy.id}` }) as HTMLSelectElement;
    for (const d of Object.keys(DISPOSITION_LABELS) as Disposition[]) {
      const o = h('option', { value: d }, DISPOSITION_LABELS[d]) as HTMLOptionElement;
      o.selected = d === hy.disposition;
      select.append(o);
    }
    select.addEventListener('change', () => {
      hy.disposition = select.value as Disposition;
      renderHypotheses();
      tabs.render();
      say(`Hypothesis marked ${DISPOSITION_LABELS[hy.disposition].toLowerCase()}. The postmortem preview is updated.`);
      $(`disp-${hy.id}`).focus();
    });
    return h('li', { class: 'hyp' },
      h('span', {}, h('span', { class: `badge badge-${hy.disposition}` }, DISPOSITION_LABELS[hy.disposition])),
      h('p', {}, hy.statement),
      ...(hy.note ? [h('p', { class: 'note' }, hy.note)] : []),
      h('div', { class: 'field' }, h('label', { for: `disp-${hy.id}` }, 'Disposition'), select));
  }));
}

function render() { renderHead(); renderTimeline(); renderHypotheses(); tabs.render(); }

function fieldError(id: string, msg: string | null) {
  const input = $(id);
  const err = $(`${id}-error`);
  err.textContent = msg ?? '';
  err.hidden = !msg;
  if (msg) { input.setAttribute('aria-invalid', 'true'); input.setAttribute('aria-describedby', `${id}-error`); }
  else { input.removeAttribute('aria-invalid'); input.removeAttribute('aria-describedby'); }
  return !msg;
}

const nextId = (xs: { id: number }[]) => Math.max(0, ...xs.map((x) => x.id)) + 1;

function download(name: string, text: string) {
  const a = h('a', { href: URL.createObjectURL(new Blob([text], { type: 'text/markdown;charset=utf-8' })), download: name });
  document.body.append(a);
  a.click();
  setTimeout(() => { URL.revokeObjectURL(a.getAttribute('href')!); a.remove(); }, 0);
  say(`Downloaded ${name}.`);
}

async function main() {
  try {
    const res = await fetch('./incident.json');
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    original = await res.json();
  } catch (e) {
    $('title').textContent = 'Could not load the sample incident';
    say(`incident.json failed to load (${(e as Error).message}). Reload the page to try again.`, true);
    return;
  }
  snap = structuredClone(original);
  tabs = wireTabs(document.querySelector('[data-preview]')!, (id) =>
    id === 'tab-postmortem' ? postmortem(snap) : customerUpdate(snap, [...included]));
  render();

  $('filter').addEventListener('change', (e) => { filter = (e.target as HTMLInputElement).value; renderTimeline(); });

  $<HTMLFormElement>('evidence-form').addEventListener('submit', (e) => {
    e.preventDefault();
    const f = new FormData(e.target as HTMLFormElement);
    const wall = String(f.get('occurred_at') ?? '');
    const source = String(f.get('source') ?? '').trim();
    const body = String(f.get('body') ?? '').trim();
    const at = localToUtcIso(wall, snap.incident.timezone);
    const ok = [
      fieldError('occurred_at', at ? null : 'Enter a date and time, for example 2026-11-12 08:25:00.'),
      fieldError('source', source ? null : 'Enter where this came from.'),
      fieldError('body', body ? null : 'Describe what happened.'),
    ];
    if (ok.includes(false)) {
      say('Fix the highlighted fields to add this entry.', true);
      document.querySelector<HTMLElement>('#evidence-form [aria-invalid=true]')?.focus();
      return;
    }
    const id = nextId(snap.evidence);
    snap.evidence.push({ id, occurred_at: at!, visibility: f.get('visibility') as Visibility, source, body });
    renderTimeline();
    tabs.render();
    say(`Added entry #${id} at ${zoned(at!, 'UTC').wall} UTC. It is placed by time, not by when you added it.`);
  });

  $<HTMLFormElement>('hyp-form').addEventListener('submit', (e) => {
    e.preventDefault();
    const input = $<HTMLTextAreaElement>('statement');
    const statement = input.value.trim();
    if (!fieldError('statement', statement ? null : 'Write the hypothesis before recording it.')) { input.focus(); return; }
    snap.hypotheses.push({ id: nextId(snap.hypotheses), statement, disposition: 'open', note: null, recorded_at: new Date().toISOString().replace(/\.\d+Z$/, 'Z') });
    input.value = '';
    renderHypotheses();
    tabs.render();
    say('Hypothesis recorded as open.');
  });

  $('reset').addEventListener('click', () => {
    snap = structuredClone(original);
    included.clear();
    render();
    say('Sample data reset to the seeded incident.');
  });

  $('dl-customer').addEventListener('click', () => download('customer-update.md', customerUpdate(snap, [...included])));
  $('dl-postmortem').addEventListener('click', () => download('postmortem.md', postmortem(snap)));
}

main();
