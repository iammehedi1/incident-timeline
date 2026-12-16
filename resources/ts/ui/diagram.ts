// The incident as a line diagram: one row per evidence route, stations at entry times, milestones as
// interchanges across every row, and the four response durations as spans under the time axis.
import { s } from './dom.ts';
import { ROUTES, routeOf } from './routes.ts';
import { durations, type Snapshot } from '../core/incident.ts';
import { formatDuration, parseIso, zoned } from '../core/time.ts';

const MILESTONES: [keyof Snapshot['incident'], string][] = [
  ['started_at', 'Impact'], ['detected_at', 'Detected'], ['acknowledged_at', 'Ack'], ['mitigated_at', 'Mitigated'], ['resolved_at', 'Resolved'],
];
const STEPS = [1, 2, 5, 10, 15, 30, 60, 120, 180, 360, 720, 1440].map((m) => m * 60000);

export interface DiagramOptions { axisZone: string; onStation?: (id: number) => void }

export function renderDiagram(svgHost: HTMLElement, snap: Snapshot, opts: DiagramOptions) {
  const width = Math.max(300, Math.round(svgHost.clientWidth || 800));
  const narrow = width < 560;
  const gutter = narrow ? 30 : 64;
  const right = 16;
  const top = 40;
  const rowH = narrow ? 24 : 26;
  const i = snap.incident;
  const times = [
    ...snap.evidence.map((e) => parseIso(e.occurred_at)),
    ...MILESTONES.map(([k]) => i[k]).filter((t): t is string => typeof t === 'string').map(parseIso),
  ];
  const span0 = Math.min(...times);
  const span1 = Math.max(...times, span0 + 60000);
  const pad = (span1 - span0) * 0.03;
  const t0 = span0 - pad;
  const t1 = span1 + pad;
  const x = (t: number) => gutter + ((t - t0) / (t1 - t0)) * (width - gutter - right);
  const rows = ROUTES.filter((r) => snap.evidence.some((e) => routeOf(e.source).key === r.key));
  const plotBottom = top + Math.max(rows.length, 1) * rowH;
  const axisY = plotBottom + 8;
  const d = durations(i);
  const spans = (['ttd', 'tta', 'ttm', 'ttr'] as const).filter((k) => d[k] !== null);
  const height = axisY + 22 + spans.length * 20 + 4;
  const svg = s('svg', { class: 'diagram-svg', viewBox: `0 0 ${width} ${height}`, width, height, role: 'img', 'aria-labelledby': 'diagram-title diagram-desc' });
  svg.append(
    s('title', { id: 'diagram-title' }, `Line diagram of ${snap.evidence.length} evidence entries on ${rows.length} source lines`),
    s('desc', { id: 'diagram-desc' }, `Customer impact ${i.mitigated_at || i.resolved_at ? 'from impact start to mitigation' : 'ongoing'}. ${spans.map((k) => `${k.toUpperCase()} ${formatDuration(d[k]!)}`).join(', ')}. Each entry is also listed in the timeline below.`),
  );

  // Customer impact window.
  const impactEnd = i.mitigated_at ?? i.resolved_at;
  svg.append(s('rect', { x: x(parseIso(i.started_at)), y: top - 6, width: Math.max(2, x(impactEnd ? parseIso(impactEnd) : t1) - x(parseIso(i.started_at))), height: plotBottom - top + 12, fill: 'var(--impact-tint)' }));

  // Visible clock grid.
  const minPx = narrow ? 56 : 72;
  const step = STEPS.find((st) => ((width - gutter - right) * st) / (t1 - t0) >= minPx) ?? STEPS[STEPS.length - 1];
  const offsetMs = (t: number) => { const o = zoned(new Date(t).toISOString(), opts.axisZone).offset; return (o[0] === '-' ? -1 : 1) * (Number(o.slice(1, 3)) * 60 + Number(o.slice(4))) * 60000; };
  const off = offsetMs(t0);
  for (let t = Math.ceil((t0 + off) / step) * step - off; t <= t1; t += step) {
    const gx = x(t);
    svg.append(s('line', { x1: gx, x2: gx, y1: top - 6, y2: axisY, stroke: 'var(--line)', 'stroke-width': 1 }));
    svg.append(s('text', { x: gx, y: axisY + 14, 'text-anchor': 'middle', class: 'tick-label' }, zoned(new Date(t).toISOString(), opts.axisZone).wall.slice(11, 16)));
  }
  svg.append(s('line', { x1: gutter, x2: width - right, y1: axisY, y2: axisY, stroke: 'var(--ink)', 'stroke-width': 1 }));

  // Routes and stations. Stations closer than 6px on one line merge into one numbered station.
  rows.forEach((r, ri) => {
    const y = top + ri * rowH + rowH / 2;
    const entries = snap.evidence.filter((e) => routeOf(e.source).key === r.key).sort((a, b) => a.occurred_at.localeCompare(b.occurred_at) || a.id - b.id);
    const xs = entries.map((e) => x(parseIso(e.occurred_at)));
    svg.append(s('line', { x1: Math.min(...xs), x2: Math.max(...xs), y1: y, y2: y, stroke: r.color, 'stroke-width': 4, 'stroke-linecap': 'round' }));
    const g = s('g', { transform: `translate(${narrow ? 15 : 14}, ${y})` });
    g.append(s('circle', { r: 9, fill: r.color }), s('text', { 'text-anchor': 'middle', y: 4, style: 'fill:#fff;font-weight:700;font-size:11px' }, r.letter));
    svg.append(g);
    if (!narrow) svg.append(s('text', { x: 28, y: y + 4, style: 'font-size:11px' }, r.short));
    const groups: { x: number; ids: number[] }[] = [];
    entries.forEach((e, k) => {
      const last = groups[groups.length - 1];
      if (last && xs[k] - last.x < 6) last.ids.push(e.id);
      else groups.push({ x: xs[k], ids: [e.id] });
    });
    for (const grp of groups) {
      const st = s('g', { class: 'station', 'data-id': grp.ids[0] });
      const many = grp.ids.length > 1 || entries.find((e) => e.id === grp.ids[0])!.count > 1;
      st.append(s('title', {}, grp.ids.map((id) => `#${id}`).join(', ') + ` · ${r.label}`));
      st.append(s('circle', { cx: grp.x, cy: y, r: many ? 6.5 : 5, fill: many ? r.color : '#fff', stroke: many ? '#fff' : r.color, 'stroke-width': many ? 2 : 3 }));
      if (opts.onStation) st.addEventListener('click', () => opts.onStation!(grp.ids[0]));
      svg.append(st);
    }
  });

  // Milestones as interchanges across every line; labels alternate rows so close ones do not collide.
  MILESTONES.forEach(([k, label], n) => {
    const t = i[k];
    if (typeof t !== 'string') return;
    const mx = x(parseIso(t));
    svg.append(s('line', { x1: mx, x2: mx, y1: (n % 2 ? 22 : 10) + 4, y2: axisY, stroke: 'var(--ink)', 'stroke-width': 1.5, 'stroke-dasharray': '3 3' }));
    svg.append(s('text', { x: mx, y: n % 2 ? 22 : 10, 'text-anchor': mx > width - 60 ? 'end' : mx < gutter + 40 ? 'start' : 'middle', class: 'ms-label' }, narrow && label === 'Mitigated' ? 'Mitig.' : label));
  });

  // Response durations as spans under the axis.
  const META = { ttd: ['started_at', 'detected_at'], tta: ['detected_at', 'acknowledged_at'], ttm: ['started_at', 'mitigated_at'], ttr: ['started_at', 'resolved_at'] } as const;
  spans.forEach((k, n) => {
    const [a, b] = META[k];
    const xa = x(parseIso(i[a] as string));
    const xb = x(parseIso(i[b] as string));
    const y = axisY + 30 + n * 20;
    svg.append(s('line', { x1: xa, x2: Math.max(xb, xa + 2), y1: y, y2: y, stroke: 'var(--ink)', 'stroke-width': 3 }));
    svg.append(s('line', { x1: xa, x2: xa, y1: y - 5, y2: y + 5, stroke: 'var(--ink)', 'stroke-width': 1.5 }));
    svg.append(s('line', { x1: xb, x2: xb, y1: y - 5, y2: y + 5, stroke: 'var(--ink)', 'stroke-width': 1.5 }));
    const text = `${k.toUpperCase()} ${formatDuration(d[k]!)}`;
    const after = xb + 6 + text.length * 7 < width;
    svg.append(s('text', { x: after ? xb + 6 : xa - 6, y: y + 4, 'text-anchor': after ? 'start' : 'end', class: 'span-label' }, text));
  });

  svgHost.replaceChildren(svg);
  return rows;
}
