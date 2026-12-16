// Laravel pages: forms post to the server and work without JavaScript. This adds the viewer's own zone,
// the line diagram and the live export preview, using the same core as the static demo.
import { customerUpdate, postmortem } from './core/export.ts';
import type { Snapshot } from './core/incident.ts';
import { zoned } from './core/time.ts';
import { renderDiagram } from './ui/diagram.ts';
import { wireTabs } from './ui/tabs.ts';

const viewerTz = Intl.DateTimeFormat().resolvedOptions().timeZone;
for (const el of document.querySelectorAll<HTMLElement>('.viewer-time[data-utc]')) {
  const z = zoned(el.dataset.utc!, viewerTz);
  el.textContent = `You: ${z.wall.slice(11)} ${viewerTz}`;
  el.hidden = false;
}

const snapEl = document.getElementById('snapshot');
if (snapEl) {
  const snap: Snapshot = JSON.parse(snapEl.textContent!);
  const host = document.getElementById('diagram');
  if (host && snap.evidence.length) {
    const draw = () => renderDiagram(host, snap, { axisZone: snap.incident.timezone, onStation: (id) => { location.hash = `ev-${id}`; } });
    draw();
    new ResizeObserver(draw).observe(host);
  }
  const form = document.getElementById('export-form') as HTMLFormElement | null;
  const previewRoot = document.querySelector<HTMLElement>('[data-preview]');
  if (form && previewRoot) {
    const selected = () => [...form.querySelectorAll<HTMLInputElement>('input[name="include[]"]:checked')].map((c) => Number(c.value));
    const tabs = wireTabs(previewRoot, (id) => (id === 'tab-pm' ? postmortem(snap) : customerUpdate(snap, selected())));
    form.addEventListener('change', tabs.render);
  }
}
