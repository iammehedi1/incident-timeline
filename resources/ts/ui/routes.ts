// Evidence sources grouped into "routes": one colour and letter per family, like lines on a transit map.
import { h } from './dom.ts';

export interface Route { key: string; letter: string; short: string; label: string; color: string; test: RegExp }

export const ROUTES: Route[] = [
  { key: 'signals', letter: 'M', short: 'Monitoring', label: 'Monitoring and metrics', color: 'var(--r-signals)', test: /metric|monitor|uptime|alert|probe|grafana|apm/i },
  { key: 'web', letter: 'N', short: 'Web', label: 'Web server (nginx, Apache, access logs)', color: 'var(--r-web)', test: /nginx|apache|access log|edge|cdn|waf|proxy/i },
  { key: 'fpm', letter: 'F', short: 'PHP-FPM', label: 'PHP-FPM log and slow log', color: 'var(--r-fpm)', test: /php-fpm|fpm|slow log|pool/i },
  { key: 'app', letter: 'W', short: 'PHP / WP', label: 'WordPress and PHP errors', color: 'var(--r-app)', test: /php|wordpress|debug\.log|wp-|application log|woocommerce/i },
  { key: 'data', letter: 'D', short: 'Data', label: 'Database and cache', color: 'var(--r-data)', test: /mysql|mariadb|database|processlist|redis|memcache|db\b/i },
  { key: 'change', letter: 'C', short: 'Changes', label: 'Changes and deploys', color: 'var(--r-change)', test: /change|deploy|config|release|rollback/i },
  { key: 'comms', letter: 'S', short: 'Status', label: 'Status page and customers', color: 'var(--r-comms)', test: /status page|statuspage|customer update/i },
  { key: 'people', letter: 'P', short: 'People', label: 'People, tickets and notes', color: 'var(--r-people)', test: /./ },
];

export const routeOf = (source: string): Route => ROUTES.find((r) => r.test.test(source)) ?? ROUTES[ROUTES.length - 1];

export function bullet(route: Route, withLabel = false) {
  const b = h('span', { class: 'bullet', style: `--rc:${route.color}`, 'aria-hidden': 'true' }, route.letter);
  return withLabel ? h('span', { class: 'route' }, b, h('span', { class: 'visually-hidden' }, route.label)) : b;
}
