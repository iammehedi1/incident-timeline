// Paste-to-evidence: server log lines to timeline entries with UTC times.
// Mirrored in app/Support/LogImport.php. tests/fixtures/import/* holds the shared expected output.
import { formatOffset, isZone, offsetMinutes, resolveWall, toIso, utcMs, validWall, wallString, type Wall } from './time.ts';

export type LogFormat = 'access' | 'nginx_error' | 'apache_error' | 'php_fpm' | 'fpm_slowlog' | 'php_error' | 'iso';
export const FORMATS: LogFormat[] = ['access', 'nginx_error', 'apache_error', 'php_fpm', 'fpm_slowlog', 'php_error', 'iso'];
export const FORMAT_LABELS: Record<LogFormat, string> = {
  access: 'access log',
  nginx_error: 'nginx error log',
  apache_error: 'Apache error log',
  php_fpm: 'php-fpm log',
  fpm_slowlog: 'php-fpm slow log',
  php_error: 'PHP error log',
  iso: 'application log',
};

export type TimeBasis = 'offset' | 'zone_label' | 'assumed';
export type Level = 'error' | 'warn' | 'info';

export interface ImportOptions {
  /** IANA zone used for lines that carry no zone (nginx/Apache error logs, php-fpm). */
  assumeZone: string;
  redact?: boolean;
  /** Merge repeats of the same message within this many seconds of the previous repeat; 0 disables. */
  collapseSeconds?: number;
  /** Keep access-log lines with status below 400. */
  includeSuccess?: boolean;
  /** Incident start/end (ISO UTC) for the outside-window warning. */
  window?: { start: string; end: string | null } | null;
  maxEntries?: number;
}

export interface ImportedEntry {
  line: number;
  line_end: number;
  format: LogFormat;
  source: string;
  level: Level;
  occurred_at: string;
  last_occurred_at: string | null;
  count: number;
  time_basis: TimeBasis;
  zone: string;
  notes: string[];
  body: string;
}

export interface ImportWarning { code: string; line: number; message: string }

export interface ImportResult {
  entries: ImportedEntry[];
  unparsed: { line: number; text: string }[];
  warnings: ImportWarning[];
  stats: {
    lines: number; records: number; continuation: number; skipped_success: number;
    unparsed: number; collapsed: number; entries: number; formats: Record<LogFormat, number>;
  };
}

export const LIMITS = { maxInputBytes: 2_000_000, maxLineLength: 16_384, maxBody: 1_000, maxEntries: 500, maxUnparsed: 1000, maxWarnings: 1000 };

const MONTHS: Record<string, number> = { Jan: 1, Feb: 2, Mar: 3, Apr: 4, May: 5, Jun: 6, Jul: 7, Aug: 8, Sep: 9, Oct: 10, Nov: 11, Dec: 12 };

const RX = {
  access: /^(\S+) \S+ \S+ \[(\d{2})\/([A-Z][a-z]{2})\/(\d{4}):(\d{2}):(\d{2}):(\d{2}) ([+-])(\d{2})(\d{2})\] "([^"]*)" (\d{3}) (\S+)(.*)$/,
  nginx_error: /^(\d{4})\/(\d{2})\/(\d{2}) (\d{2}):(\d{2}):(\d{2}) \[(\w+)\] \d+#\d+: (?:\*\d+ )?(.*)$/,
  apache_error: /^\[[A-Z][a-z]{2} ([A-Z][a-z]{2}) +(\d{1,2}) (\d{2}):(\d{2}):(\d{2})(?:\.\d+)? (\d{4})\] \[(?:([\w-]+):)?(\w+)\](?: \[pid [^\]]+\])?(?: \[client [^\]]+\])? (.*)$/,
  fpm_slowlog: /^\[(\d{2})-([A-Z][a-z]{2})-(\d{4}) (\d{2}):(\d{2}):(\d{2})\] +\[pool ([^\]]+)\] pid (\d+)$/,
  php_fpm: /^\[(\d{2})-([A-Z][a-z]{2})-(\d{4}) (\d{2}):(\d{2}):(\d{2})(?:\.\d+)?\] ([A-Z]+): (.*)$/,
  php_error: /^\[(\d{2})-([A-Z][a-z]{2})-(\d{4}) (\d{2}):(\d{2}):(\d{2})(?: ([A-Za-z][A-Za-z0-9_\/+-]*))?\] (.*)$/,
  iso: /^\[?(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2}):(\d{2})(?:[.,]\d+)?(Z| ?UTC|[+-]\d{2}:?\d{2})?\]? +(.*)$/,
};
const CONTINUATION = /^(\s|#\d|Stack trace:|\[0x[0-9a-fA-F]+\]|script_filename = |thrown in|Next )/;

interface RawRecord {
  line: number;
  lineEnd: number;
  format: LogFormat;
  wall: Wall;
  /** Minutes east of UTC when the line states an offset. */
  offset: number | null;
  /** Zone name printed in the line (PHP error log). */
  label: string | null;
  level: Level;
  text: string;
  cont: string[];
}

function levelOf(token: string): Level {
  const t = token.toLowerCase();
  if (/emerg|alert|crit|fatal|parse|err/.test(t)) return 'error';
  if (/warn|deprecated/.test(t)) return 'warn';
  return 'info';
}

const num = (v: string) => Number(v);

/** Reads one line; null when it matches no header format. */
function readHeader(text: string, line: number): RawRecord | { invalid: true } | null {
  const rec = (format: LogFormat, wall: Wall, level: Level, body: string, offset: number | null = null, label: string | null = null): RawRecord | { invalid: true } =>
    validWall(wall) ? { line, lineEnd: line, format, wall, offset, label, level, text: body, cont: [] } : { invalid: true };
  let m: RegExpExecArray | null;
  if ((m = RX.access.exec(text))) {
    const mo = MONTHS[m[3]];
    if (!mo) return null;
    const off = (m[8] === '-' ? -1 : 1) * (num(m[9]) * 60 + num(m[10]));
    const status = num(m[12]);
    const req = /^(\S+) (\S+)/.exec(m[11]);
    const rt = /\s(\d+\.\d{3})\s*$/.exec(m[14]);
    const body = `${req ? `${req[1]} ${req[2]}` : `"${m[11]}"`} ${status}${rt ? ` in ${rt[1]} s` : ''}`;
    return rec('access', { y: num(m[4]), mo, d: num(m[2]), h: num(m[5]), mi: num(m[6]), s: num(m[7]) },
      status >= 500 ? 'error' : status >= 400 ? 'warn' : 'info', body, off);
  }
  if ((m = RX.nginx_error.exec(text))) {
    return rec('nginx_error', { y: num(m[1]), mo: num(m[2]), d: num(m[3]), h: num(m[4]), mi: num(m[5]), s: num(m[6]) }, levelOf(m[7]), m[8]);
  }
  if ((m = RX.apache_error.exec(text))) {
    const mo = MONTHS[m[1]];
    if (!mo) return null;
    const tag = m[7] ? `[${m[7]}:${m[8]}] ` : `[${m[8]}] `;
    return rec('apache_error', { y: num(m[6]), mo, d: num(m[2]), h: num(m[3]), mi: num(m[4]), s: num(m[5]) }, levelOf(m[8]), tag + m[9]);
  }
  if ((m = RX.fpm_slowlog.exec(text))) {
    const mo = MONTHS[m[2]];
    if (!mo) return null;
    return rec('fpm_slowlog', { y: num(m[3]), mo, d: num(m[1]), h: num(m[4]), mi: num(m[5]), s: num(m[6]) }, 'warn', `pool ${m[7]} pid ${m[8]}`);
  }
  if ((m = RX.php_fpm.exec(text))) {
    const mo = MONTHS[m[2]];
    if (!mo) return null;
    return rec('php_fpm', { y: num(m[3]), mo, d: num(m[1]), h: num(m[4]), mi: num(m[5]), s: num(m[6]) }, levelOf(m[7]), `${m[7]}: ${m[8]}`);
  }
  if ((m = RX.php_error.exec(text))) {
    const mo = MONTHS[m[2]];
    if (!mo) return null;
    const lv = /^PHP ([A-Za-z ]+?):/.exec(m[8]);
    return rec('php_error', { y: num(m[3]), mo, d: num(m[1]), h: num(m[4]), mi: num(m[5]), s: num(m[6]) },
      lv ? levelOf(lv[1]) : levelOf(m[8].slice(0, 40)), m[8], null, m[7] ?? null);
  }
  if ((m = RX.iso.exec(text))) {
    let off: number | null = null;
    const z = m[7]?.trim();
    if (z === 'Z' || z === 'UTC') off = 0;
    else if (z) off = (z[0] === '-' ? -1 : 1) * (num(z.slice(1, 3)) * 60 + num(z.slice(-2)));
    const lv = /^\S*?\b(emerg|alert|critical|crit|error|err|warning|warn|notice|info|debug)\b/i.exec(m[8]);
    return rec('iso', { y: num(m[1]), mo: num(m[2]), d: num(m[3]), h: num(m[4]), mi: num(m[5]), s: num(m[6]) },
      lv ? levelOf(lv[1]) : 'info', m[8], off);
  }
  return null;
}

/** Stable redaction tokens: the first IP seen becomes [ip-1] everywhere, so entries still correlate. */
function makeRedactor() {
  const ips = new Map<string, string>();
  const ipToken = (ip: string) => {
    let t = ips.get(ip);
    if (!t) { t = `[ip-${ips.size + 1}]`; ips.set(ip, t); }
    return t;
  };
  return (s: string) => s
    .replace(/(?<![A-Za-z0-9._%+-])[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/g, '[email]')
    .replace(/([?&;][^=&\s"]*(?:token|key|pass|secret|auth|session|nonce|sig|code)[^=&\s"]*=)[^&\s"]*/gi, '$1[redacted]')
    .replace(/(?<![\w.])(?:\d{1,3}\.){3}\d{1,3}(?![\w.])/g, ipToken)
    .replace(/(?<![\w:])(?:[0-9a-fA-F]{1,4}:){7}[0-9a-fA-F]{1,4}(?![\w:])|(?<![\w:])(?:[0-9a-fA-F]{1,4}:){1,6}:(?:[0-9a-fA-F]{1,4}(?::[0-9a-fA-F]{1,4}){0,5})?(?![\w:])|(?<![\w:])::(?:[0-9a-fA-F]{1,4}(?::[0-9a-fA-F]{1,4}){0,6})(?![\w:])/g, ipToken);
}

/** Message shape with volatile parts removed, used to merge repeats. */
function signature(format: LogFormat, body: string): string {
  const core = format === 'nginx_error' ? body.replace(/, client: .*$/, '')
    : format === 'fpm_slowlog' ? body.replace(/; (script .*|\d+ frames?)$/, '').replace(/; script .*$/, '') : body;
  return format + '|' + core
    .replace(/\[ip-\d+\]/g, '<ip>')
    .replace(/0x[0-9a-fA-F]+/g, '<hex>')
    .replace(/\d+(\.\d+)?/g, '<n>')
    .replace(/\?[^\s"]*/g, '?<q>');
}

function slowlogBody(r: RawRecord): string {
  const frames = r.cont.filter((c) => /^\[0x[0-9a-fA-F]+\]/.test(c));
  const script = r.cont.find((c) => c.startsWith('script_filename = '))?.slice(18).trim();
  const top = frames[0]?.replace(/^\[0x[0-9a-fA-F]+\]\s*/, '').trim();
  const pool = /^pool (\S+)/.exec(r.text)![1];
  return `Slow request in pool ${pool}: ${top ? `top frame ${top}` : 'no stack captured'}`
    + `${script ? `; script ${script}` : ''}; ${frames.length} frame${frames.length === 1 ? '' : 's'}`;
}

function bodyOf(r: RawRecord): string {
  if (r.format === 'fpm_slowlog') return slowlogBody(r);
  const stack = r.cont.find((c) => /^#0 /.test(c));
  const extra = r.cont.length ? `${stack ? `; stack #0 ${stack.slice(3).trim()}` : ''} (+${r.cont.length} line${r.cont.length === 1 ? '' : 's'})` : '';
  return r.text.trim() + extra;
}

const clip = (s: string) => (s.length > LIMITS.maxBody ? s.slice(0, LIMITS.maxBody) + '...' : s);

export function parseLogs(input: string, opts: ImportOptions): ImportResult {
  if (!isZone(opts.assumeZone)) throw new Error(`Unknown time zone: ${opts.assumeZone}`);
  const redact = opts.redact ?? true;
  const collapse = opts.collapseSeconds ?? 300;
  const maxEntries = opts.maxEntries ?? LIMITS.maxEntries;
  const warnings: ImportWarning[] = [];
  let warningsTotal = 0;
  let firstDroppedWarningLine: number | null = null;
  const warn = (code: string, line: number, message: string) => {
    warningsTotal++;
    if (warnings.length < LIMITS.maxWarnings - 1) warnings.push({ code, line, message });
    else if (firstDroppedWarningLine === null) firstDroppedWarningLine = line;
  };
  const formats = Object.fromEntries(FORMATS.map((f) => [f, 0])) as Record<LogFormat, number>;
  const unparsed: { line: number; text: string }[] = [];
  let unparsedTotal = 0;
  const addUnparsed = (line: number, text: string) => {
    unparsedTotal++;
    if (unparsed.length < LIMITS.maxUnparsed) unparsed.push({ line, text });
  };
  const records: RawRecord[] = [];
  let lines = 0;
  let continuation = 0;
  let current: RawRecord | null = null;
  let noMatch = 0;
  let firstNoMatch = 0;

  const rows = input.replace(/^﻿/, '').split('\n');
  rows.forEach((rawLine, i) => {
    const n = i + 1;
    const text = rawLine.replace(/\r$/, '');
    if (text.trim() === '') return;
    lines++;
    if (text.length > LIMITS.maxLineLength) {
      addUnparsed(n, text.slice(0, 200) + '...');
      warn('line_too_long', n, `Line ${n}: longer than ${LIMITS.maxLineLength} characters; skipped.`);
      current = null;
      return;
    }
    const head = readHeader(text, n);
    if (head && 'invalid' in head) {
      addUnparsed(n, text);
      warn('invalid_date', n, `Line ${n}: the date does not exist; line skipped.`);
      current = null;
      return;
    }
    if (head) {
      records.push(head);
      formats[head.format]++;
      current = head;
      return;
    }
    if (current && CONTINUATION.test(text)) {
      current.cont.push(text);
      current.lineEnd = n;
      continuation++;
      return;
    }
    addUnparsed(n, text);
    if (!noMatch++) firstNoMatch = n;
    current = null;
  });
  if (noMatch) warn('unparsed', firstNoMatch, `${noMatch} line${noMatch === 1 ? '' : 's'} matched no known format (first: line ${firstNoMatch}).`);

  // Resolve times in line order so a DST fall-back can be settled by the line before it.
  const redactor = makeRedactor();
  const lastMs: Partial<Record<LogFormat, number>> = {};
  let assumed = 0;
  let firstAssumed = 0;
  let mismatchWarned = false;
  let skippedSuccess = 0;
  type Built = ImportedEntry & { ms: number; lastMs: number; sig: string };
  const built: Built[] = [];

  for (const r of records) {
    const notes: string[] = [];
    let ms: number;
    let basis: TimeBasis;
    let zone: string;
    if (r.offset !== null) {
      basis = 'offset';
      zone = formatOffset(r.offset);
      ms = utcMs(r.wall.y, r.wall.mo, r.wall.d, r.wall.h, r.wall.mi, r.wall.s) - r.offset * 60000;
      const expected = offsetMinutes(ms, opts.assumeZone);
      if (!mismatchWarned && expected !== r.offset) {
        mismatchWarned = true;
        warn('zone_mismatch', r.line, `Line ${r.line}: the log says UTC${zone}, but ${opts.assumeZone} was UTC${formatOffset(expected)} at that time. Check the zone used for lines without one.`);
      }
    } else {
      let tz = opts.assumeZone;
      basis = 'assumed';
      if (r.label !== null) {
        const label = r.label === 'GMT' ? 'UTC' : r.label;
        if (isZone(label)) { tz = label; basis = 'zone_label'; }
        else if (/^[A-Z]{2,5}$/.test(label)) warn('ambiguous_zone', r.line, `Line ${r.line}: "${label}" is a zone abbreviation that can mean more than one zone; read as ${opts.assumeZone}.`);
        else warn('unknown_zone', r.line, `Line ${r.line}: unknown zone "${label}"; read as ${opts.assumeZone}.`);
      }
      if (basis === 'assumed') {
        assumed++;
        if (!firstAssumed) firstAssumed = r.line;
        notes.push('assumed_zone');
      }
      zone = tz;
      const res = resolveWall(r.wall, tz);
      ms = res.ms;
      if (res.kind === 'ambiguous') {
        const prev = lastMs[r.format];
        const later = prev !== undefined ? res.candidates.find((c) => c >= prev) : undefined;
        ms = later ?? res.candidates[0];
        notes.push('ambiguous_time');
        warn('ambiguous_time', r.line, `Line ${r.line}: ${wallString(r.wall)} happens twice in ${tz} (DST ends); chose ${toIso(ms)}, the ${ms === res.candidates[0] ? 'earlier occurrence' : 'later occurrence, which keeps the log in order'}.`);
      } else if (res.kind === 'gap') {
        notes.push('nonexistent_time');
        warn('nonexistent_time', r.line, `Line ${r.line}: ${wallString(r.wall)} does not exist in ${tz} (DST starts); moved forward to ${toIso(ms)}.`);
      }
    }
    lastMs[r.format] = ms;
    if (r.format === 'access' && r.level === 'info' && !opts.includeSuccess) { skippedSuccess++; continue; }
    let body = bodyOf(r);
    if (redact) body = redactor(body);
    if (body.length > LIMITS.maxBody) notes.push('truncated');
    body = clip(body);
    built.push({
      line: r.line, line_end: r.lineEnd, format: r.format, source: FORMAT_LABELS[r.format], level: r.level,
      occurred_at: toIso(ms), last_occurred_at: null, count: 1, time_basis: basis, zone, notes, body,
      ms, lastMs: ms, sig: signature(r.format, body),
    });
  }
  if (assumed) warn('assumed_zone', firstAssumed, `${assumed} line${assumed === 1 ? ' had no time zone and was' : 's had no time zone and were'} read as ${opts.assumeZone} (first: line ${firstAssumed}).`);

  built.sort((a, b) => a.ms - b.ms || a.line - b.line);
  const merged: Built[] = [];
  const open = new Map<string, Built>();
  let collapsed = 0;
  for (const e of built) {
    const g = collapse > 0 ? open.get(e.sig) : undefined;
    if (g && e.ms - g.lastMs <= collapse * 1000) {
      g.count++;
      g.lastMs = e.ms;
      g.last_occurred_at = toIso(e.ms);
      for (const note of e.notes) if (!g.notes.includes(note)) g.notes.push(note);
      collapsed++;
      continue;
    }
    merged.push(e);
    open.set(e.sig, e);
  }

  if (opts.window) {
    const start = Date.parse(opts.window.start) - DAY_MS;
    const end = opts.window.end ? Date.parse(opts.window.end) + DAY_MS : null;
    const outside = merged.filter((e) => e.ms < start || (end !== null && e.ms > end));
    for (const e of outside) e.notes.push('outside_window');
    if (outside.length) warn('outside_window', outside[0].line, `${outside.length} entr${outside.length === 1 ? 'y is' : 'ies are'} more than 24 h outside the incident window (first: line ${outside[0].line}).`);
  }

  let entries = merged;
  if (merged.length > maxEntries) {
    entries = merged.slice(0, maxEntries);
    warn('max_entries', merged[maxEntries].line, `Kept the first ${maxEntries} entries by time; ${merged.length - maxEntries} more were not imported.`);
  }

  const suppressed = warningsTotal - warnings.length;
  if (suppressed > 0 && firstDroppedWarningLine !== null) {
    warnings.push({
      code: 'warnings_truncated',
      line: firstDroppedWarningLine,
      message: `Suppressed ${suppressed} additional warning${suppressed === 1 ? '' : 's'} (first: line ${firstDroppedWarningLine}).`,
    });
  }

  return {
    entries: entries.map(({ ms: _ms, lastMs: _l, sig: _s, ...e }) => e),
    unparsed,
    warnings: warnings.sort((a, b) => a.line - b.line || (a.code < b.code ? -1 : a.code > b.code ? 1 : 0)),
    stats: {
      lines, records: records.length, continuation, skipped_success: skippedSuccess, unparsed: unparsedTotal,
      collapsed, entries: entries.length, formats,
    },
  };
}

const DAY_MS = 86_400_000;

/** One-line note stored with imported evidence so exports say how its time was read. */
export function timeNote(e: Pick<ImportedEntry, 'time_basis' | 'zone' | 'notes' | 'line' | 'line_end'>): string {
  const parts = [`pasted line${e.line_end > e.line ? `s ${e.line}-${e.line_end}` : ` ${e.line}`}`];
  parts.push(e.time_basis === 'offset' ? `offset UTC${e.zone} from log` : e.time_basis === 'zone_label' ? `zone ${e.zone} from log` : `zone assumed ${e.zone}`);
  if (e.notes.includes('ambiguous_time')) parts.push('ambiguous DST time');
  if (e.notes.includes('nonexistent_time')) parts.push('nonexistent DST time moved forward');
  return parts.join(', ');
}
