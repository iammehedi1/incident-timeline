// Time zone arithmetic shared by the import parser, metrics and exports.
// Mirrored in app/Support/Time.php; tests/fixtures checks both against the same expected output.

export const pad = (n: number, w = 2) => String(n).padStart(w, '0');

const formatters = new Map<string, Intl.DateTimeFormat>();
function formatter(tz: string) {
  let f = formatters.get(tz);
  if (!f) {
    f = new Intl.DateTimeFormat('en-US', {
      timeZone: tz, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit',
      hour: '2-digit', minute: '2-digit', second: '2-digit',
    });
    formatters.set(tz, f);
  }
  return f;
}

/** True when tz is an IANA zone name this runtime knows ("UTC" included). */
export function isZone(tz: string): boolean {
  // Area/Location names only (plus UTC): abbreviations such as CST mean different zones in different places.
  if (!/^(UTC|[A-Za-z_]+(\/[A-Za-z0-9_+-]+)+)$/.test(tz)) return false;
  try { formatter(tz); return true; } catch { return false; }
}

/** Wall-clock parts of an instant (epoch ms) in tz. */
function wallParts(ms: number, tz: string) {
  const p: Record<string, number> = {};
  for (const part of formatter(tz).formatToParts(new Date(ms))) {
    if (part.type !== 'literal') p[part.type] = Number(part.value);
  }
  return p as { year: number; month: number; day: number; hour: number; minute: number; second: number };
}

/** Epoch milliseconds for a UTC wall time; setUTCFullYear keeps years 1-99 from becoming 1900-1999. */
export function utcMs(y: number, mo: number, d: number, h = 0, mi = 0, s = 0): number {
  const date = new Date(0);
  date.setUTCFullYear(y, mo - 1, d);
  date.setUTCHours(h, mi, s, 0);
  return date.getTime();
}

/** UTC offset of tz at an instant, in minutes east of UTC. */
export function offsetMinutes(ms: number, tz: string): number {
  const p = wallParts(ms, tz);
  const asUtc = utcMs(p.year, p.month, p.day, p.hour, p.minute, p.second);
  return Math.round((asUtc - Math.floor(ms / 1000) * 1000) / 60000);
}

export function formatOffset(min: number): string {
  const abs = Math.abs(min);
  return `${min < 0 ? '-' : '+'}${pad(Math.floor(abs / 60))}:${pad(abs % 60)}`;
}

export const toIso = (ms: number) => new Date(Math.floor(ms / 1000) * 1000).toISOString().replace('.000Z', 'Z');
export const parseIso = (iso: string) => Date.parse(iso);

/** Wall time and offset of an ISO UTC instant in tz. */
export function zoned(iso: string, tz: string) {
  const ms = parseIso(iso);
  const p = wallParts(ms, tz);
  const wall = `${String(p.year).padStart(4, '0')}-${pad(p.month)}-${pad(p.day)} ${pad(p.hour)}:${pad(p.minute)}:${pad(p.second)}`;
  return { wall, offset: formatOffset(offsetMinutes(ms, tz)) };
}

/** "2026-11-12 14:02:00 UTC (2026-11-12 08:02:00 America/Chicago, UTC-06:00)" */
export function formatTime(iso: string, tz: string): string {
  const local = zoned(iso, tz);
  return `${zoned(iso, 'UTC').wall} UTC (${local.wall} ${tz}, UTC${local.offset})`;
}

export interface Wall { y: number; mo: number; d: number; h: number; mi: number; s: number }

export const wallString = (w: Wall) => `${String(w.y).padStart(4, '0')}-${pad(w.mo)}-${pad(w.d)} ${pad(w.h)}:${pad(w.mi)}:${pad(w.s)}`;

export function validWall(w: Wall): boolean {
  if (w.y < 1 || w.mo < 1 || w.mo > 12 || w.d < 1 || w.h > 23 || w.mi > 59 || w.s > 59) return false;
  const date = new Date(utcMs(w.y, w.mo, w.d));
  return date.getUTCFullYear() === w.y && date.getUTCMonth() === w.mo - 1 && date.getUTCDate() === w.d;
}

export type WallKind = 'exact' | 'ambiguous' | 'gap';
/** candidates: every instant that shows this wall time in tz (two during a DST fall-back). */
export interface WallResolution { ms: number; kind: WallKind; candidates: number[] }

const DAY = 86_400_000;

/**
 * Wall time in tz to an instant. Ambiguous wall times (DST ends) return both instants and pick the
 * earlier; wall times inside a DST gap move forward by the gap, as PHP and Carbon do.
 */
export function resolveWall(w: Wall, tz: string): WallResolution {
  const asUtc = utcMs(w.y, w.mo, w.d, w.h, w.mi, w.s);
  const before = offsetMinutes(asUtc - DAY, tz);
  const offsets = [...new Set([before, offsetMinutes(asUtc, tz), offsetMinutes(asUtc + DAY, tz)])];
  const candidates = [...new Set(offsets.map((o) => asUtc - o * 60000).filter((t) => offsetMinutes(t, tz) * 60000 === asUtc - t))]
    .sort((a, b) => a - b);
  if (candidates.length === 1) return { ms: candidates[0], kind: 'exact', candidates };
  if (candidates.length > 1) return { ms: candidates[0], kind: 'ambiguous', candidates };
  return { ms: asUtc - before * 60000, kind: 'gap', candidates };
}

/** "2026-11-12T08:02[:00]" read as wall time in tz, as ISO UTC; null when malformed or inside a DST gap. */
export function localToUtcIso(local: string, tz: string): string | null {
  const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/.exec(local);
  if (!m) return null;
  const [y, mo, d, h, mi, s] = m.slice(1).map((v) => Number(v ?? 0));
  const w = { y, mo, d, h, mi, s };
  if (!validWall(w)) return null;
  const r = resolveWall(w, tz);
  return r.kind === 'gap' ? null : toIso(r.ms);
}

/** "28m 00s", "1h 05m", "45s", "2d 03h". Negative input is shown with a minus sign. */
export function formatDuration(seconds: number): string {
  const sign = seconds < 0 ? '-' : '';
  let s = Math.abs(Math.round(seconds));
  const d = Math.floor(s / 86400); s -= d * 86400;
  const h = Math.floor(s / 3600); s -= h * 3600;
  const m = Math.floor(s / 60); s -= m * 60;
  if (d) return `${sign}${d}d ${pad(h)}h`;
  if (h) return `${sign}${h}h ${pad(m)}m`;
  if (m) return `${sign}${m}m ${pad(s)}s`;
  return `${sign}${s}s`;
}
