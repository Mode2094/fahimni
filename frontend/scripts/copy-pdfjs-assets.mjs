// Copies the PDF.js runtime assets that must be served from our OWN origin
// into `public/pdfjs/`, so the in-app viewer never depends on the browser's
// native PDF plugin, a CDN, or a cross-origin frame.
//
// Why copy instead of a bundler import: the app runs under a strict, nonce'd
// Content-Security-Policy with `worker-src 'self' blob:` (see src/lib/csp.ts).
// A same-origin worker script satisfies that policy directly, is identical in
// dev, CI and the Docker image, and needs no bundler-specific asset handling.
//
// The files are generated (git-ignored) and refreshed on every install/build:
//   - build/pdf.worker.min.mjs  → the render worker
//   - standard_fonts/*          → metrics for PDFs that don't embed a font
//   - cmaps/*                   → predefined CMaps (CJK and other encodings)
//
// A missing source is a hard error: a silent skip would ship a viewer that
// fails only in production.

import { cpSync, existsSync, mkdirSync, rmSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const frontendRoot = join(here, '..');
const pkgRoot = join(frontendRoot, 'node_modules', 'pdfjs-dist');
const outRoot = join(frontendRoot, 'public', 'pdfjs');

const worker = join(pkgRoot, 'build', 'pdf.worker.min.mjs');

if (!existsSync(pkgRoot) || !existsSync(worker)) {
  console.error('[pdfjs] pdfjs-dist is not installed; cannot copy runtime assets.');
  process.exit(1);
}

rmSync(outRoot, { recursive: true, force: true });
mkdirSync(outRoot, { recursive: true });

// Worker
cpSync(worker, join(outRoot, 'pdf.worker.min.mjs'));

// Font metrics + CMaps (directories ship with the package).
for (const dir of ['standard_fonts', 'cmaps']) {
  const src = join(pkgRoot, dir);
  if (existsSync(src)) {
    cpSync(src, join(outRoot, dir), { recursive: true });
  }
}

console.log('[pdfjs] runtime assets copied to public/pdfjs/');
