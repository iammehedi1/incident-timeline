/** Accessible tablist driving one preview panel (arrow keys, roving tabindex). */
export function wireTabs(root: HTMLElement, content: (tabId: string) => string) {
  const tabs = [...root.querySelectorAll<HTMLButtonElement>('[role=tab]')];
  const panel = root.querySelector<HTMLElement>('[role=tabpanel]')!;
  let current = tabs.find((t) => t.getAttribute('aria-selected') === 'true') ?? tabs[0];
  const render = () => { panel.textContent = content(current.id); };
  const select = (tab: HTMLButtonElement, focus = false) => {
    current = tab;
    for (const t of tabs) {
      t.setAttribute('aria-selected', String(t === tab));
      t.tabIndex = t === tab ? 0 : -1;
    }
    panel.setAttribute('aria-labelledby', tab.id);
    if (focus) tab.focus();
    render();
  };
  tabs.forEach((tab, i) => {
    tab.type = 'button';
    tab.addEventListener('click', () => select(tab));
    tab.addEventListener('keydown', (e) => {
      const step = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
      if (step) { e.preventDefault(); select(tabs[(i + step + tabs.length) % tabs.length], true); }
    });
  });
  render();
  return { render, current: () => current.id };
}
