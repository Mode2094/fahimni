'use client';

import { useCallback, useEffect, useMemo, useState } from 'react';
import { getApiErrorMessage } from '@/services/api';
import { libraryApi, type LibraryFileItem } from '@/services/endpoints';
import { useLocale } from '@/store/locale';
import ProtectedFileViewer from '@/components/file/protected-file-viewer';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogFooter } from '@/components/ui/dialog';
import { toast } from 'sonner';
import { Library, Loader2, FileText, X, Plus, Eye, Search, AlertTriangle } from 'lucide-react';

/**
 * Lesson-side integration for the document library: attach many files from
 * «المكتبة» to a lesson without replacing what is already attached. The lesson
 * accumulates documents; the student player renders each one in the protected
 * viewer.
 */
export default function AttachLibraryFiles({ lessonId }: { lessonId: string }) {
  const { locale } = useLocale();
  const t = useCallback((ar: string, en: string) => (locale === 'ar' ? ar : en), [locale]);

  const [attached, setAttached] = useState<LibraryFileItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);
  const [pickerOpen, setPickerOpen] = useState(false);
  const [viewing, setViewing] = useState<LibraryFileItem | null>(null);

  const headers = useMemo(() => ({ 'X-Tenant-Id': (typeof window !== 'undefined' && localStorage.getItem('tenant_id')) || '' }), []);

  const load = useCallback(() => {
    setLoading(true);
    setFailed(false);
    libraryApi.lessonFiles(lessonId)
      .then(setAttached)
      .catch(() => setFailed(true))
      .finally(() => setLoading(false));
  }, [lessonId]);

  useEffect(() => { load(); }, [load]);

  const detach = async (fileId: string) => {
    try {
      await libraryApi.detachFromLesson(lessonId, fileId);
      setAttached((prev) => prev.filter((f) => f.id !== fileId));
    } catch (err) {
      toast.error(getApiErrorMessage(err, t('تعذر فصل الملف', 'Could not detach the file')));
    }
  };

  const viewerFile = viewing
    ? { name: viewing.original_name || viewing.title, mime_type: viewing.mime_type, size_bytes: viewing.size_bytes, previewable: viewing.previewable, is_downloadable: viewing.is_downloadable, url: viewing.url }
    : null;

  return (
    <div className="space-y-2 border-t pt-4">
      <div className="flex items-center gap-2">
        <Library className="h-4 w-4 text-teal-700" />
        <p className="text-sm font-bold">{t('ملفات من المكتبة', 'Files from the library')}</p>
      </div>
      <p className="text-[11px] text-gray-400">
        {t('أرفق عدة ملفات PDF داخل الدرس — يفتحها الطالب داخل المشغّل المحمي بالعلامة المائية. الملف غير المشترك مع كورس أو مجموعة يظهر لطلاب هذا الدرس.', 'Attach several PDFs to the lesson — students open them in the protected, watermarked viewer. A file not shared with a course or group is shown to this lesson’s students.')}
      </p>

      {loading ? (
        <div className="flex items-center gap-2 text-sm text-gray-400"><Loader2 className="h-4 w-4 animate-spin" />{t('جارٍ التحميل…', 'Loading…')}</div>
      ) : failed ? (
        <div className="flex items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-700">
          <span className="flex items-center gap-1.5"><AlertTriangle className="h-3.5 w-3.5" />{t('تعذّر تحميل الملفات المرفقة.', 'Could not load attached files.')}</span>
          <Button variant="outline" size="sm" className="h-7 rounded-full text-xs" onClick={load}>{t('إعادة', 'Retry')}</Button>
        </div>
      ) : (
        <>
          {attached.length === 0 ? (
            <p className="text-xs text-gray-400">{t('لا ملفات مرفقة بعد.', 'No files attached yet.')}</p>
          ) : (
            <ul className="space-y-2">
              {attached.map((file) => (
                <li key={file.id} className="flex items-center gap-2 rounded-xl border bg-gray-50/60 p-2.5">
                  <FileText className="h-4 w-4 shrink-0 text-gray-500" />
                  <span className="min-w-0 flex-1 truncate text-sm">{file.title}</span>
                  <Button variant="ghost" size="icon" className="h-7 w-7 text-teal-700" onClick={() => setViewing(file)} aria-label={t('عرض', 'View')}>
                    <Eye className="h-3.5 w-3.5" />
                  </Button>
                  <Button variant="ghost" size="icon" className="h-7 w-7 text-red-500" onClick={() => { void detach(file.id); }} aria-label={t('فصل', 'Detach')}>
                    <X className="h-3.5 w-3.5" />
                  </Button>
                </li>
              ))}
            </ul>
          )}
          <Button variant="outline" size="sm" className="gap-1.5 rounded-full text-xs" onClick={() => setPickerOpen(true)}>
            <Plus className="h-3.5 w-3.5" />{t('إرفاق من المكتبة', 'Attach from library')}
          </Button>
        </>
      )}

      {pickerOpen && (
        <LibraryPicker
          t={t}
          attachedIds={attached.map((f) => f.id)}
          onClose={() => setPickerOpen(false)}
          onAttached={(files) => {
            setAttached(files);
            setPickerOpen(false);
            toast.success(t('تم إرفاق الملفات', 'Files attached'));
          }}
          lessonId={lessonId}
        />
      )}

      <Dialog open={!!viewing} onOpenChange={(open) => !open && setViewing(null)} className="max-w-3xl">
        <DialogContent>
          <DialogHeader>
            <DialogTitle className="flex items-center justify-between gap-3">
              <span className="truncate">{viewing?.title}</span>
              <button type="button" onClick={() => setViewing(null)} className="flex h-8 w-8 items-center justify-center rounded-full text-gray-400 hover:bg-gray-100" aria-label={t('إغلاق', 'Close')}>
                <X className="h-4 w-4" />
              </button>
            </DialogTitle>
          </DialogHeader>
          {viewerFile && <ProtectedFileViewer file={viewerFile} headers={headers} />}
        </DialogContent>
      </Dialog>
    </div>
  );
}

function LibraryPicker({
  lessonId, attachedIds, onClose, onAttached, t,
}: {
  lessonId: string;
  attachedIds: string[];
  onClose: () => void;
  onAttached: (files: LibraryFileItem[]) => void;
  t: (ar: string, en: string) => string;
}) {
  const [files, setFiles] = useState<LibraryFileItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [q, setQ] = useState('');
  const [selected, setSelected] = useState<string[]>([]);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    libraryApi.list()
      .then((data) => setFiles(data.files || []))
      .catch(() => setFiles([]))
      .finally(() => setLoading(false));
  }, []);

  const visible = files.filter((f) => {
    if (!q.trim()) return true;
    const needle = q.trim().toLowerCase();
    return f.title.toLowerCase().includes(needle) || (f.category || '').toLowerCase().includes(needle);
  });

  const toggle = (id: string) => setSelected((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));

  const attach = async () => {
    if (selected.length === 0) return;
    setSaving(true);
    try {
      const merged = await libraryApi.attachToLesson(lessonId, selected);
      onAttached(merged);
    } catch (err) {
      toast.error(getApiErrorMessage(err, t('تعذر الإرفاق', 'Could not attach')));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()} className="max-w-lg">
      <DialogContent>
        <DialogHeader><DialogTitle>{t('إرفاق ملفات من المكتبة', 'Attach files from library')}</DialogTitle></DialogHeader>
        <div className="relative mb-2">
          <Search className="pointer-events-none absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
          <Input value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('ابحث…', 'Search…')} className="h-10 ps-9" />
        </div>
        <div className="max-h-[55vh] space-y-2 overflow-y-auto">
          {loading ? (
            <div className="flex items-center gap-2 p-3 text-sm text-gray-400"><Loader2 className="h-4 w-4 animate-spin" />{t('جارٍ التحميل…', 'Loading…')}</div>
          ) : visible.length === 0 ? (
            <p className="p-3 text-sm text-gray-400">{t('لا ملفات مطابقة.', 'No matching files.')}</p>
          ) : (
            visible.map((file) => {
              const already = attachedIds.includes(file.id);
              const shared = (file.course_ids?.length ?? 0) > 0 || (file.group_ids?.length ?? 0) > 0;
              return (
                <label key={file.id} className={`flex items-center gap-2 rounded-xl border p-3 text-sm ${already ? 'opacity-60' : ''}`}>
                  <input
                    type="checkbox"
                    checked={selected.includes(file.id) || already}
                    disabled={already}
                    onChange={() => toggle(file.id)}
                    className="h-4 w-4"
                  />
                  <FileText className="h-4 w-4 shrink-0 text-gray-500" />
                  <span className="min-w-0 flex-1 truncate">{file.title}</span>
                  <span className={`shrink-0 rounded-full px-2 py-0.5 text-[10px] ${shared ? 'bg-indigo-50 text-indigo-600' : 'bg-teal-50 text-teal-700'}`}>
                    {shared ? t('مشترك', 'Shared') : t('لطلاب الدرس', 'Lesson students')}
                  </span>
                  {file.category && <span className="shrink-0 text-[10px] text-gray-400">{file.category}</span>}
                </label>
              );
            })
          )}
        </div>
        <DialogFooter>
          <Button variant="ghost" onClick={onClose}>{t('إلغاء', 'Cancel')}</Button>
          <Button onClick={attach} disabled={saving || selected.length === 0} className="gap-2">
            {saving && <Loader2 className="h-4 w-4 animate-spin" />}{t('إرفاق', 'Attach')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
