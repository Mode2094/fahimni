import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import ProtectedFileViewer, { toSameOrigin } from './protected-file-viewer';
import { useAuth } from '@/store';
import { useLocale } from '@/store/locale';

// The real PDF viewer needs a canvas + worker (browser-only). Stub it and
// assert the wiring: which document it is handed and that it carries the tag.
vi.mock('./pdf-document-viewer', () => ({
  default: ({ url, watermark, fileName }: { url: string; watermark: string; fileName?: string }) => (
    <div data-testid="pdf-document-viewer" data-url={url} data-file={fileName}>
      {watermark}
    </div>
  ),
}));

function ticket(body: Record<string, unknown>) {
  return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) } as any);
}

beforeEach(() => {
  useLocale.setState({ locale: 'ar' });
  useAuth.setState({ user: { id: 'u1', name: 'سارة' } as any });
  global.fetch = vi.fn(() => ticket({
    url: '/api/v1/lessons/l1/file?mode=inline&token=abc',
    preview_url: '/api/v1/lessons/l1/file?mode=inline&token=abc',
    download_url: null,
    previewable: true,
    is_downloadable: false,
  })) as any;
});

describe('ProtectedFileViewer', () => {
  it('renders the integrated PDF viewer (never a native/iframe PDF plugin) with the viewer tag', async () => {
    render(<ProtectedFileViewer file={{ name: 'notes.pdf', url: '/lessons/l1/file-ticket' }} />);

    const viewer = await screen.findByTestId('pdf-document-viewer');
    expect(viewer.getAttribute('data-url')).toContain('token=abc');
    expect(document.querySelector('iframe')).toBeNull();
    // Traceability tag carries the signed-in viewer's name.
    expect(screen.getByText(/سارة/)).toBeInTheDocument();
  });

  it('rewrites a cross-origin signed URL onto the app origin (CSP connect-src self)', async () => {
    global.fetch = vi.fn(() => ticket({
      url: 'https://api.fahimni.me/api/v1/library/files/f1/file?mode=inline&token=xyz',
      preview_url: 'https://api.fahimni.me/api/v1/library/files/f1/file?mode=inline&token=xyz',
      download_url: null,
      previewable: true,
      is_downloadable: false,
    })) as any;

    render(<ProtectedFileViewer file={{ name: 'answer.pdf', url: '/library/files/f1/ticket' }} />);

    const viewer = await screen.findByTestId('pdf-document-viewer');
    const url = viewer.getAttribute('data-url') as string;
    expect(url).not.toContain('api.fahimni.me');
    expect(url).toContain('/api/v1/library/files/f1/file');
    expect(url).toContain('token=xyz');
  });

  it('makes an honest statement instead of promising screen-record prevention', async () => {
    render(<ProtectedFileViewer file={{ name: 'notes.pdf', url: '/lessons/l1/file-ticket' }} />);

    await screen.findByTestId('pdf-document-viewer');

    const text = document.body.textContent || '';
    expect(text).toContain('علامة للمتابعة');
    expect(text).not.toMatch(/لا يمكن تصوير الشاشة|يمنع التصوير/);
  });

  it('still renders images inline (no PDF viewer)', async () => {
    global.fetch = vi.fn(() => ticket({
      url: '/api/v1/library/files/f2/file?mode=inline&token=img',
      preview_url: '/api/v1/library/files/f2/file?mode=inline&token=img',
      download_url: null,
      previewable: true,
      is_downloadable: false,
    })) as any;

    render(<ProtectedFileViewer file={{ name: 'scan.png', mime_type: 'image/png', url: '/library/files/f2/ticket' }} />);

    await waitFor(() => expect(document.querySelector('img')).toBeTruthy());
    expect(screen.queryByTestId('pdf-document-viewer')).toBeNull();
  });

  it('offers download only when the policy allows it', async () => {
    global.fetch = vi.fn(() => ticket({
      url: '/api/v1/lessons/l1/file?mode=attachment&token=abc',
      preview_url: null,
      download_url: '/api/v1/lessons/l1/file?mode=attachment&token=abc',
      previewable: false,
      is_downloadable: true,
    })) as any;

    render(<ProtectedFileViewer file={{ name: 'sheet.xlsx', url: '/lessons/l1/file-ticket' }} />);

    expect(await screen.findByRole('button', { name: /تحميل/ })).toBeInTheDocument();
    expect(screen.queryByTestId('pdf-document-viewer')).toBeNull();
  });

  it('explains a locked file when neither preview nor download is allowed', async () => {
    global.fetch = vi.fn(() => ticket({
      url: null,
      preview_url: null,
      download_url: null,
      previewable: false,
      is_downloadable: false,
    })) as any;

    render(<ProtectedFileViewer file={{ name: 'locked.docx', url: '/lessons/l1/file-ticket' }} />);

    expect(await screen.findByText(/لا يمكن معاينته/)).toBeInTheDocument();
  });
});

describe('toSameOrigin', () => {
  it('leaves a same-origin URL untouched', () => {
    expect(toSameOrigin('/api/v1/lessons/l1/file?token=a')).toBe('/api/v1/lessons/l1/file?token=a');
  });

  it('rewrites an absolute API URL onto the current origin', () => {
    expect(toSameOrigin('https://api.fahimni.me/api/v1/lessons/l1/file?token=a')).toBe('/api/v1/lessons/l1/file?token=a');
  });

  it('passes through null/empty', () => {
    expect(toSameOrigin(null)).toBeNull();
    expect(toSameOrigin('')).toBe('');
  });
});
