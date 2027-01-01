'use client';

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { CSSProperties } from 'react';
import { AlertTriangle, ChevronDown, ChevronUp, Loader2, RotateCw, ZoomIn, ZoomOut } from 'lucide-react';
import type { PDFDocumentProxy, RenderTask } from 'pdfjs-dist';
import { Button } from '@/components/ui/button';

/**
 * In-app PDF renderer built on PDF.js.
 *
 * The previous viewer dropped the signed URL into a native `<iframe>`, which
 * the browser refuses to render here: the file is served from a different
 * origin (`api.fahimni.me`) whose edge sends `X-Frame-Options: SAMEORIGIN`,
 * and the page CSP has `object-src 'none'` with `frame-src` that does not
 * include the API origin. Chrome then replaces the frame with
 * «هذا المحتوى محظور…» and the student sees only the watermark. Android
 * Chrome / Samsung Internet / iOS Safari additionally have no inline PDF
 * plugin for framed documents at all.
 *
 * PDF.js renders onto our own `<canvas>` — no plugin, no frame, no
 * cross-origin dependency — so it works on every supported browser. The bytes
 * are still fetched from the same short-lived, user-bound, HMAC-signed URL
 * (rewritten to our own origin so it satisfies `connect-src 'self'`); the
 * worker, standard fonts and CMaps are served from `/pdfjs/…` (same origin).
 */

/** Same-origin assets copied from pdfjs-dist by scripts/copy-pdfjs-assets.mjs. */
const WORKER_SRC = '/pdfjs/pdf.worker.min.mjs';
const CMAP_URL = '/pdfjs/cmaps/';
const STANDARD_FONT_URL = '/pdfjs/standard_fonts/';

const MIN_ZOOM = 0.5;
const MAX_ZOOM = 4;

/**
 * Corners the viewer-name tag drifts between, so a passive screenshot is still
 * attributable. Positions are relative to the document area (never the toolbar).
 */
const MARK_POSITIONS: CSSProperties[] = [
  { top: '6%', left: '6%' },
  { top: '6%', right: '6%' },
  { bottom: '6%', right: '6%' },
  { bottom: '6%', left: '6%' },
];

let workerConfigured = false;

async function loadPdfjs() {
  const pdfjs = await import('pdfjs-dist');
  if (!workerConfigured) {
    // Same-origin worker: satisfies `worker-src 'self' blob:` exactly.
    pdfjs.GlobalWorkerOptions.workerSrc = WORKER_SRC;
    workerConfigured = true;
  }
  return pdfjs;
}

/** True when a failed load is a rejected/expired signed URL, not a bad PDF. */
function isAuthFailure(err: unknown): boolean {
  const status =
    (err as { status?: number })?.status ??
    (err as { response?: { status?: number } })?.response?.status;
  return status === 401 || status === 403;
}

type Props = {
  /** Current short-lived signed inline URL (same-origin as the app). */
  url: string;
  /**
   * Stable identity of the document (the ticket path, without the token).
   * The document is loaded once per identity; token refreshes do NOT reload it.
   */
  docKey: string;
  fileName?: string | null;
  /** Personalized viewer tag shown over the document. */
  watermark: string;
  /** Obtains a fresh signed URL after an expiry/authorization failure. */
  renew: () => Promise<string | null>;
  t: (ar: string, en: string) => string;
  className?: string;
};

export default function PdfDocumentViewer({ url, docKey, fileName, watermark, renew, t, className = '' }: Props) {
  const scrollRef = useRef<HTMLDivElement>(null);
  const canvasBoxRef = useRef<HTMLDivElement>(null);

  const [pdf, setPdf] = useState<PDFDocumentProxy | null>(null);
  const [totalPages, setTotalPages] = useState(0);
  const [status, setStatus] = useState<'loading' | 'ready' | 'error'>('loading');
  const [progress, setProgress] = useState<number | null>(null);
  const [firstPageBase, setFirstPageBase] = useState<{ width: number; height: number } | null>(null);
  const [zoom, setZoom] = useState(1);
  const [fitScale, setFitScale] = useState(1);
  const [currentPage, setCurrentPage] = useState(1);
  const [mark, setMark] = useState(0);

  // Drift the viewer-name tag so a passive screenshot is still traceable.
  useEffect(() => {
    const id = setInterval(() => setMark((p) => (p + 1) % MARK_POSITIONS.length), 30000);
    return () => clearInterval(id);
  }, []);

  // Latest signed URL + renewal callback, read by the loader without making it
  // a dependency (a token refresh must not reload the document).
  const urlRef = useRef(url);
  urlRef.current = url;
  const renewRef = useRef(renew);
  renewRef.current = renew;
  const taskRef = useRef<ReturnType<Awaited<ReturnType<typeof loadPdfjs>>['getDocument']> | null>(null);

  const load = useCallback(
    async (attempt: number) => {
      setStatus('loading');
      setProgress(null);
      try {
        const pdfjs = await loadPdfjs();
        const next = urlRef.current;
        const task = pdfjs.getDocument({
          url: next,
          cMapUrl: CMAP_URL,
          cMapPacked: true,
          standardFontDataUrl: STANDARD_FONT_URL,
          withCredentials: false,
          // Progressive download + range requests where the server supports
          // them; falls back to a full fetch automatically otherwise.
          disableStream: false,
          disableAutoFetch: false,
        });
        taskRef.current = task;
        task.onProgress = ({ loaded, total }: { loaded: number; total: number }) => {
          setProgress(total > 0 ? Math.min(1, loaded / total) : null);
        };
        const doc = await task.promise;
        setPdf(doc);
        setTotalPages(doc.numPages);
        setStatus('ready');

        const page = await doc.getPage(1);
        const vp = page.getViewport({ scale: 1 });
        setFirstPageBase({ width: vp.width, height: vp.height });
      } catch (err) {
        if ((err as { name?: string })?.name === 'AbortException') return;
        // Expired / rejected token → renew once, transparently.
        if (attempt === 0 && isAuthFailure(err)) {
          const fresh = await renewRef.current();
          if (fresh) {
            urlRef.current = fresh;
            await load(1);
            return;
          }
        }
        setStatus('error');
      }
    },
    [],
  );

  // Load once per document identity; destroy on unmount / identity change.
  useEffect(() => {
    setPdf(null);
    setTotalPages(0);
    setFirstPageBase(null);
    setZoom(1);
    setCurrentPage(1);
    void load(0);

    return () => {
      const task = taskRef.current;
      taskRef.current = null;
      // Aborts in-flight network requests and tears down the worker.
      void task?.destroy().catch(() => {});
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [docKey]);

  // Responsive fit-width: recompute when the container resizes.
  useEffect(() => {
    const el = canvasBoxRef.current;
    if (!el || !firstPageBase) return;
    const measure = () => {
      const available = el.clientWidth - 24; // inner padding
      if (available > 0) setFitScale(Math.max(0.2, available / firstPageBase.width));
    };
    measure();
    if (typeof ResizeObserver === 'undefined') return;
    const ro = new ResizeObserver(measure);
    ro.observe(el);
    return () => ro.disconnect();
  }, [firstPageBase]);

  const scale = fitScale * zoom;

  // Track the top-most visible page for the page indicator.
  const onScroll = useCallback(() => {
    const box = canvasBoxRef.current;
    if (!box) return;
    const top = box.getBoundingClientRect().top;
    const pages = box.querySelectorAll<HTMLElement>('[data-pdf-page]');
    let best = 1;
    let bestDelta = Infinity;
    pages.forEach((p) => {
      const delta = Math.abs(p.getBoundingClientRect().top - top);
      if (delta < bestDelta) {
        bestDelta = delta;
        best = Number(p.dataset.pdfPage || '1');
      }
    });
    setCurrentPage(best);
  }, []);

  const jump = useCallback(
    (target: number, align: 'top' | 'bottom' = 'top') => {
      const box = canvasBoxRef.current;
      if (!box) return;
      const el = box.querySelector<HTMLElement>(`[data-pdf-page="${target}"]`);
      el?.scrollIntoView({ block: align === 'top' ? 'start' : 'end', behavior: 'smooth' });
    },
    [],
  );

  const retry = useCallback(() => {
    void load(0);
  }, [load]);

  const progressPct = useMemo(() => (progress === null ? null : Math.round(progress * 100)), [progress]);

  if (status === 'error') {
    return (
      <div className={`flex flex-col items-center justify-center gap-3 rounded-2xl border border-amber-200 bg-amber-50 p-8 text-center text-sm text-amber-800 ${className}`}>
        <AlertTriangle className="h-6 w-6" />
        <p className="max-w-sm leading-relaxed">
          {t(
            'تعذّر تحميل الملف داخل التطبيق. قد يكون الاتصال ضعيفاً أو انتهت صلاحية الرابط. جرّب مرة أخرى.',
            'Could not load the document in the app. Your connection may be weak or the link expired. Please try again.',
          )}
        </p>
        <Button variant="outline" onClick={retry} className="gap-2 rounded-full">
          <RotateCw className="h-4 w-4" />
          {t('إعادة المحاولة', 'Retry')}
        </Button>
      </div>
    );
  }

  return (
    <div className={`relative overflow-hidden rounded-2xl border bg-slate-100 ${className}`}>
      {/* ── Toolbar ── */}
      <div className="flex flex-wrap items-center justify-between gap-2 border-b bg-white/90 px-2 py-1.5 text-xs">
        <div className="flex items-center gap-1">
          <Button
            type="button"
            variant="ghost"
            size="icon"
            className="h-7 w-7"
            onClick={() => setZoom((z) => Math.max(MIN_ZOOM, +(z - 0.25).toFixed(2)))}
            disabled={status !== 'ready'}
            aria-label={t('تصغير', 'Zoom out')}
          >
            <ZoomOut className="h-4 w-4" />
          </Button>
          <Button
            type="button"
            variant="ghost"
            size="icon"
            className="h-7 w-7"
            onClick={() => setZoom((z) => Math.min(MAX_ZOOM, +(z + 0.25).toFixed(2)))}
            disabled={status !== 'ready'}
            aria-label={t('تكبير', 'Zoom in')}
          >
            <ZoomIn className="h-4 w-4" />
          </Button>
          <span dir="ltr" className="min-w-[3rem] text-center tabular-nums text-gray-500">{Math.round(zoom * 100)}%</span>
        </div>

        {status === 'ready' && totalPages > 1 && (
          <div className="flex items-center gap-1 text-gray-500">
            <Button type="button" variant="ghost" size="icon" className="h-7 w-7" onClick={() => jump(Math.max(1, currentPage - 1))} aria-label={t('الصفحة السابقة', 'Previous page')}>
              <ChevronUp className="h-4 w-4" />
            </Button>
            {/* dir=ltr: "1 / 3" would be bidi-reordered to "3 / 1" in an RTL page. */}
            <span dir="ltr" className="tabular-nums">
              {currentPage} / {totalPages}
            </span>
            <Button type="button" variant="ghost" size="icon" className="h-7 w-7" onClick={() => jump(Math.min(totalPages, currentPage + 1), 'bottom')} aria-label={t('الصفحة التالية', 'Next page')}>
              <ChevronDown className="h-4 w-4" />
            </Button>
          </div>
        )}

        <span className="truncate text-gray-400" dir="auto">{fileName}</span>
      </div>

      {/* ── Document ── */}
      <div className="relative">
        <div
          ref={scrollRef}
          onScroll={onScroll}
          className="relative max-h-[75vh] min-h-[60vh] overflow-auto overscroll-contain"
        >
          <div ref={canvasBoxRef} className="flex flex-col items-center gap-3 p-3">
            {status === 'loading' && (
              <div className="flex flex-col items-center gap-3 py-16 text-sm text-gray-500">
                <Loader2 className="h-6 w-6 animate-spin" />
                <span>
                  {progressPct === null
                    ? t('جارٍ تحميل الملف…', 'Loading the document…')
                    : t(`جارٍ تحميل الملف… ${progressPct}%`, `Loading the document… ${progressPct}%`)}
                </span>
              </div>
            )}

            {status === 'ready' &&
              pdf &&
              Array.from({ length: totalPages }, (_, i) => (
                <PdfPage key={i + 1} pdf={pdf} pageNumber={i + 1} scale={scale} onError={() => setStatus('error')} />
              ))}
          </div>
        </div>

        {/* Moving, viewer-bound name tag — traceability, not a content lock.
            Absolutely positioned over the scroller so it is ALWAYS on screen;
            it never scrolls away with the last page. */}
        <div
          aria-hidden
          className="pointer-events-none absolute z-20 select-none rounded-md bg-black/35 px-2 py-1 text-[11px] font-medium text-white/90 transition-all duration-[1200ms]"
          style={MARK_POSITIONS[mark]}
        >
          {watermark}
        </div>
      </div>
    </div>
  );
}

/** A single lazily-rendered page: only pages near the viewport are painted. */
function PdfPage({
  pdf,
  pageNumber,
  scale,
  onError,
}: {
  pdf: PDFDocumentProxy;
  pageNumber: number;
  scale: number;
  onError: () => void;
}) {
  const wrapRef = useRef<HTMLDivElement>(null);
  const canvasRef = useRef<HTMLCanvasElement>(null);
  const taskRef = useRef<RenderTask | null>(null);
  const renderedKey = useRef('');

  const [base, setBase] = useState<{ width: number; height: number } | null>(null);
  const [visible, setVisible] = useState(false);

  // Resolve the intrinsic page size once, to reserve layout space.
  useEffect(() => {
    let cancelled = false;
    pdf
      .getPage(pageNumber)
      .then((page) => {
        if (cancelled) return;
        const vp = page.getViewport({ scale: 1 });
        setBase({ width: vp.width, height: vp.height });
      })
      .catch(() => {});
    return () => {
      cancelled = true;
    };
  }, [pdf, pageNumber]);

  // Render only when the page is near the viewport.
  useEffect(() => {
    const el = wrapRef.current;
    if (!el) return;
    if (typeof IntersectionObserver === 'undefined') {
      setVisible(true);
      return;
    }
    const io = new IntersectionObserver(
      (entries) => {
        for (const entry of entries) {
          if (entry.isIntersecting) {
            setVisible(true);
            io.disconnect();
          }
        }
      },
      { rootMargin: '800px 0px' },
    );
    io.observe(el);
    return () => io.disconnect();
  }, []);

  useEffect(() => {
    if (!visible || !base) return;
    let cancelled = false;
    const canvas = canvasRef.current;
    if (!canvas) return;

    const key = `${pageNumber}@${scale.toFixed(3)}`;
    if (renderedKey.current === key) return;

    (async () => {
      try {
        const page = await pdf.getPage(pageNumber);
        if (cancelled) return;
        const dpr = Math.min(window.devicePixelRatio || 1, 2);
        const cssViewport = page.getViewport({ scale });
        const deviceViewport = page.getViewport({ scale: scale * dpr });
        const ctx = canvas.getContext('2d');
        if (!ctx) return;
        canvas.width = Math.max(1, Math.floor(deviceViewport.width));
        canvas.height = Math.max(1, Math.floor(deviceViewport.height));
        canvas.style.width = `${Math.floor(cssViewport.width)}px`;
        canvas.style.height = `${Math.floor(cssViewport.height)}px`;
        taskRef.current?.cancel();
        const task = page.render({ canvas, viewport: deviceViewport });
        taskRef.current = task;
        await task.promise;
        if (!cancelled) renderedKey.current = key;
      } catch (err) {
        if ((err as { name?: string })?.name === 'RenderingCancelledException') return;
        if (!cancelled) onError();
      }
    })();

    return () => {
      cancelled = true;
    };
  }, [visible, base, scale, pdf, pageNumber, onError]);

  return (
    <div
      ref={wrapRef}
      data-pdf-page={pageNumber}
      className="relative bg-white shadow-sm"
      style={base ? { width: Math.floor(base.width * scale), minHeight: Math.floor(base.height * scale) } : undefined}
    >
      <canvas ref={canvasRef} className="block" />
    </div>
  );
}
