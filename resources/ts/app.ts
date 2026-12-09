import { customerUpdate, postmortem, zoned, type Snapshot } from './export';
import { wireTabs } from './tabs';

// Viewer-local time, always labelled with the viewer's zone so nobody guesses.
const viewerTz = Intl.DateTimeFormat().resolvedOptions().timeZone;
for (const el of document.querySelectorAll<HTMLElement>('.viewer-time[data-utc]')) {
  const z = zoned(el.dataset.utc!, viewerTz);
  el.textContent = `You: ${z.wall.slice(11)} ${viewerTz} (UTC${z.offset})`;
  el.hidden = false;
}

const snapEl = document.getElementById('snapshot');
const form = document.getElementById('export-form') as HTMLFormElement | null;
if (snapEl && form) {
  const snap: Snapshot = JSON.parse(snapEl.textContent!);
  const selected = () => [...form.querySelectorAll<HTMLInputElement>('input[name="include[]"]:checked')].map((c) => Number(c.value));
  const tabs = wireTabs(document.querySelector('[data-preview]')!, (id) =>
    id === 'tab-postmortem' ? postmortem(snap) : customerUpdate(snap, selected()),
  );
  form.addEventListener('change', tabs.render);
}
