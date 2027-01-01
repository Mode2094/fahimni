const DEVICE_COOKIE = 'lms_device_id';
const DEVICE_COOKIE_MAX_AGE = 60 * 60 * 24 * 365;

function readDeviceCookie(): string {
  if (typeof document === 'undefined') return '';
  const row = document.cookie.split('; ').find((entry) => entry.startsWith(DEVICE_COOKIE + '='));
  if (!row) return '';
  const raw = row.slice(DEVICE_COOKIE.length + 1);
  try {
    return decodeURIComponent(raw);
  } catch {
    return raw;
  }
}

function writeDeviceCookie(id: string): void {
  if (typeof document === 'undefined') return;
  // Only rewrite when the value actually changes — this runs before every
  // same-origin API call, so pointless writes would be wasteful.
  if (readDeviceCookie() === id) return;
  const secure = window.location.protocol === 'https:' ? '; Secure' : '';
  document.cookie = `${DEVICE_COOKIE}=${encodeURIComponent(id)}; Max-Age=${DEVICE_COOKIE_MAX_AGE}; Path=/; SameSite=Lax${secure}`;
}

/** A fresh, high-entropy device id. `crypto` is unavailable in some embedded
 *  webviews, so fall back to getRandomValues and finally to Math.random. */
function newDeviceId(): string {
  try {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
      return `dev-${crypto.randomUUID()}`;
    }
    if (typeof crypto !== 'undefined' && typeof crypto.getRandomValues === 'function') {
      const bytes = new Uint8Array(16);
      crypto.getRandomValues(bytes);
      return `dev-${Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')}`;
    }
  } catch {
    /* fall through to the legacy generator below */
  }
  return `dev-${Math.random().toString(36).slice(2, 10)}-${Date.now().toString(36)}`;
}

/**
 * The stable per-browser device id used for device-binding / login policy.
 *
 * Stored in localStorage AND mirrored to a first-party cookie: clearing site
 * data (or a private-mode tab) alone no longer mints a brand-new device, which
 * is the cheapest way someone used to dodge a device limit. This is a friction
 * raiser, not an identity guarantee — the value still originates client-side.
 */
export function getDeviceId(): string {
  if (typeof window === 'undefined') return '';
  let id = '';
  try {
    id = localStorage.getItem('lms_device_id') || '';
  } catch {
    /* storage may be blocked (third-party/private mode) */
  }
  if (!id) id = readDeviceCookie();
  if (!id) id = newDeviceId();
  try {
    localStorage.setItem('lms_device_id', id);
  } catch {
    /* ignore — the cookie mirror still carries the id */
  }
  writeDeviceCookie(id);
  return id;
}

export function getDeviceName(): string {
  if (typeof window === 'undefined') return '';
  const nav = navigator as any;
  const platform = String(nav.userAgentData?.platform || navigator.platform || '').trim();
  const vendor = String(navigator.vendor || '').trim();
  // HTTP header values are transmitted as Latin-1, so any non-ASCII character
  // (the previous "·" separator became the raw byte 0xB7) is rejected by the
  // database as invalid UTF-8 — which 500'd video playback. Keep the label
  // ASCII-only: join with " - " and drop anything outside printable ASCII.
  const label = [platform, vendor].filter(Boolean).join(' - ');
  return label.replace(/[^\x20-\x7E]/g, '').trim().slice(0, 180) || 'device';
}

function readCookie(name: string): string | null {
  const row = document.cookie.split('; ').find((entry) => entry.startsWith(name + '='));
  if (!row) return null;
  const raw = row.slice(name.length + 1);
  try {
    return decodeURIComponent(raw);
  } catch {
    return raw;
  }
}

let csrfInFlight: Promise<void> | null = null;

function ensureCsrfCookie(originalFetch: typeof fetch): Promise<void> {
  if (readCookie('XSRF-TOKEN')) return Promise.resolve();
  if (csrfInFlight) return csrfInFlight;

  csrfInFlight = originalFetch('/api/session/csrf', { credentials: 'same-origin', cache: 'no-store' })
    .then(() => undefined)
    .catch(() => undefined)
    .finally(() => {
      csrfInFlight = null;
    });

  return csrfInFlight;
}

function isSameOriginApi(input: RequestInfo | URL): boolean {
  try {
    const url = typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url;
    const resolved = new URL(url, window.location.origin);
    return resolved.origin === window.location.origin && resolved.pathname.startsWith('/api/');
  } catch {
    return false;
  }
}

function requestMethod(input: RequestInfo | URL, init?: RequestInit): string {
  return (init?.method || (input instanceof Request ? input.method : 'GET') || 'GET').toUpperCase();
}

/**
 * Attach the security headers every same-origin API call needs:
 *  - X-Device-Id (device binding for mobile-issued tokens + login policy)
 *  - X-XSRF-TOKEN on mutations (CSRF for the HttpOnly session cookie)
 *
 * Applied through a single window.fetch patch so the ~80 raw fetch call
 * sites do not need individual changes. Cookies are sent automatically for
 * same-origin requests.
 *
 * Anti-fraud extensions (e.g. FrameAnt) monkey-patch window.fetch and throw
 * "Failed to fetch" for requests they dislike — even same-origin ones. To
 * stay resilient we transparently retry through XMLHttpRequest (which
 * extensions do not patch) whenever the patched fetch throws.
 */
let patched = false;

/**
 * Parse `XMLHttpRequest.getAllResponseHeaders()` safely.
 *
 * `line.split(': ')` (the previous approach) splits on EVERY `': '`, so any
 * header whose value itself contains `': '` produced a 3-element tuple and
 * `new Headers(...)` threw `TypeError: Failed to construct 'Headers': Invalid
 * value`. Split only on the first colon and drop malformed lines.
 */
export function parseRawHeaders(raw: string): [string, string][] {
  const out: [string, string][] = [];
  for (const line of raw.split(/\r?\n/)) {
    const i = line.indexOf(':');
    if (i <= 0) continue;
    const name = line.slice(0, i).trim();
    const value = line.slice(i + 1).trim();
    if (name) out.push([name, value]);
  }
  return out;
}

function fetchViaXhr(input: RequestInfo | URL, init?: RequestInit): Promise<Response> {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    const url = typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url;
    const method = (init?.method || (input instanceof Request ? input.method : 'GET') || 'GET').toUpperCase();

    xhr.open(method, url);

    const headers = new Headers(init?.headers || (input instanceof Request ? input.headers : undefined));
    headers.forEach((value, key) => xhr.setRequestHeader(key, value));

    let body: any = null;
    if (init?.body) {
      body = init.body;
    } else if (input instanceof Request) {
      body = input.body;
    }

    xhr.onload = () => {
      let headers: Headers;
      try {
        headers = new Headers(parseRawHeaders(xhr.getAllResponseHeaders()));
      } catch {
        headers = new Headers();
      }
      resolve(new Response(xhr.response, {
        status: xhr.status,
        statusText: xhr.statusText,
        headers,
      }));
    };
    xhr.onerror = () => reject(new Error('Failed to fetch'));
    xhr.onabort = () => reject(new Error('Aborted'));
    xhr.send(body as any);
  });
}

export function patchFetchSecurity(): void {
  if (typeof window === 'undefined' || patched) return;
  patched = true;

  const originalFetch = window.fetch.bind(window);

  const buildInit = async (input: RequestInfo | URL, init?: RequestInit): Promise<RequestInit> => {
    const headers = new Headers(init?.headers || (input instanceof Request ? input.headers : undefined));
    const method = requestMethod(input, init);

    if (isSameOriginApi(input)) {
      const unsafe = method === 'POST' || method === 'PUT' || method === 'PATCH' || method === 'DELETE';

      if (unsafe && !readCookie('XSRF-TOKEN')) {
        await ensureCsrfCookie(originalFetch);
      }

      const xsrf = readCookie('XSRF-TOKEN');
      if (unsafe && xsrf && !headers.has('X-XSRF-TOKEN')) {
        headers.set('X-XSRF-TOKEN', xsrf);
      }

      if (!headers.has('X-Device-Id')) {
        headers.set('X-Device-Id', getDeviceId());
      }
      if (!headers.has('X-Device-Name')) {
        const name = getDeviceName();
        if (name) headers.set('X-Device-Name', name);
      }
    } else if (headers.has('Authorization') && !headers.has('X-Device-Id')) {
      // Legacy/non-API authenticated calls (kept for mobile-web style usage).
      headers.set('X-Device-Id', getDeviceId());
      const name = getDeviceName();
      if (name) headers.set('X-Device-Name', name);
    }

    return { ...init, headers, credentials: init?.credentials ?? 'same-origin' };
  };

  window.fetch = (input: RequestInfo | URL, init?: RequestInit) => {
    const run = async () => {
      const requestInit = await buildInit(input, init);

      try {
        const result = originalFetch(input, requestInit);

        // إضافات مثل FrameAnt ترمي "Failed to fetch" بشكل متزامن —
        // نلتقطها ونعيد عبر XHR.
        return await result.catch(() => fetchViaXhr(input, requestInit));
      } catch {
        return fetchViaXhr(input, requestInit);
      }
    };

    return run();
  };
}

/** @deprecated use patchFetchSecurity() */
export function patchFetchDeviceHeader(): void {
  patchFetchSecurity();
}
