import { describe, it, expect, beforeEach, afterEach } from 'vitest';
import { getDeviceId, getDeviceName, parseRawHeaders } from './device';

/** The cookie helper the module writes with; jsdom keeps it as a plain string. */
function cookieValue(name: string): string {
  const row = document.cookie.split('; ').find((entry) => entry.startsWith(name + '='));
  return row ? decodeURIComponent(row.slice(name.length + 1)) : '';
}

beforeEach(() => {
  localStorage.clear();
  document.cookie = 'lms_device_id=; Max-Age=0; Path=/';
});

describe('getDeviceId — stable device identity', () => {
  it('returns the same id on repeated calls and mirrors it to a cookie', () => {
    const first = getDeviceId();
    expect(first).toMatch(/^dev-/);
    expect(getDeviceId()).toBe(first);
    expect(cookieValue('lms_device_id')).toBe(first);
  });

  it('recovers the same id from the cookie after localStorage is cleared', () => {
    const first = getDeviceId();
    localStorage.clear();
    expect(getDeviceId()).toBe(first);
  });

  it('reuses an id already present in localStorage without regenerating', () => {
    localStorage.setItem('lms_device_id', 'dev-existing');
    expect(getDeviceId()).toBe('dev-existing');
  });
});

/**
 * Regression: `line.split(': ')` produced a 3-element tuple whenever a header
 * value itself contained ': ', and `new Headers(...)` then threw
 * "Failed to construct 'Headers': Invalid value" (reported at /app).
 */
/**
 * Regression: the device label was built as "platform · vendor". HTTP header
 * values travel as Latin-1, so the "·" (U+00B7) was sent as the raw byte 0xB7,
 * which Postgres rejected as invalid UTF-8 and 500'd video playback. The label
 * must stay ASCII-only.
 */
describe('getDeviceName — header-safe label', () => {
  const originalPlatform = navigator.platform;
  const originalVendor = navigator.vendor;

  afterEach(() => {
    Object.defineProperty(navigator, 'platform', { value: originalPlatform, configurable: true });
    Object.defineProperty(navigator, 'vendor', { value: originalVendor, configurable: true });
  });

  it('joins platform and vendor with an ASCII separator', () => {
    Object.defineProperty(navigator, 'platform', { value: 'Win32', configurable: true });
    Object.defineProperty(navigator, 'vendor', { value: 'Google Inc.', configurable: true });

    expect(getDeviceName()).toBe('Win32 - Google Inc.');
  });

  it('strips non-ASCII characters so the header stays Latin-1 safe', () => {
    Object.defineProperty(navigator, 'platform', { value: 'Windows · x', configurable: true });
    Object.defineProperty(navigator, 'vendor', { value: 'Google Inc.', configurable: true });

    const name = getDeviceName();
    // eslint-disable-next-line no-control-regex
    expect(name).toMatch(/^[\x20-\x7E]*$/);
    expect(name).not.toContain('·');
  });
});

describe('parseRawHeaders', () => {
  it('parses ordinary CRLF/ LF response headers', () => {
    expect(parseRawHeaders('content-type: text/html\r\ncache-control: no-store')).toEqual([
      ['content-type', 'text/html'],
      ['cache-control', 'no-store'],
    ]);
  });

  it('keeps the full value when it contains a colon', () => {
    expect(parseRawHeaders('content-disposition: attachment; filename="a: b.pdf"')).toEqual([
      ['content-disposition', 'attachment; filename="a: b.pdf"'],
    ]);
  });

  it('drops blank and malformed lines instead of throwing', () => {
    expect(parseRawHeaders('\r\nnot-a-header\r\nx-ok: 1\r\n')).toEqual([['x-ok', '1']]);
  });

  it('never throws when fed to the Headers constructor', () => {
    const raw = 'date: Mon, 23 Nov 2026 22:30:05 GMT\r\nlink: </a>; rel="x: y"\r\nalt-svc: h3=":443"';
    expect(() => new Headers(parseRawHeaders(raw))).not.toThrow();
  });
});
