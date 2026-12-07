'use client';

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useAuth } from '@/store';
import { useLocale } from '@/store/locale';
import api, { getApiErrorMessage } from '@/services/api';
import { libraryApi, courses as coursesApi, type LibraryFileItem, type LibraryFolder } from '@/services/endpoints';
import ProtectedFileViewer from '@/components/file/protected-file-viewer';
import { Card, CardContent } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Progress } from '@/components/ui/progress';
import { Select } from '@/components/ui/select';
import { EmptyState } from '@/components/ui/empty-state';
import { CardSkeleton } from '@/components/ui/skeleton';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogFooter } from '@/components/ui/dialog';
import { confirmDialog } from '@/components/ui/confirm-dialog';
import { toast } from 'sonner';
import {
  Library, Upload, Search, Pencil, Trash2, Share2, Eye, Loader2, FileImage,
  FileText, X, RefreshCw, Download, AlertTriangle, FolderOpen, FolderPlus, Folder,
} from 'lucide-react';

type UploadItem = {
  id: string;
  file: File;
  title: string;
  progress: number;
  status: 'uploading' | 'done' | 'error';
  error?: string;
};

type GroupOption = { id: string; name: string };

const SUGGESTED_CATEGORIES = ['دوسيات', 'أوراق عمل', 'امتحانات تدريبية', 'إجابات نموذجية'];

function formatBytes(bytes: number): string {
  if (!bytes) return '';
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1048576) return `${(bytes / 1024).toFixed(1)} KB`;
  if (bytes < 1073741824) return `${(bytes / 1048576).toFixed(1)} MB`;
  return `${(bytes / 1073741824).toFixed(1)} GB`;
}

export default function LibraryClient() {
  const { user } = useAuth();
  const { locale } = useLocale();
  const t = useCallback((ar: string, en: string) => (locale === 'ar' ? ar : en), [locale]);

  const [files, setFiles] = useState<LibraryFileItem[]>([]);
  const [canManage, setCanManage] = useState(false);
  const [folders, setFolders] = useState<LibraryFolder[]>([]);
  const [loading, setLoading] = useState(true);
  const [q, setQ] = useState('');
  const [category, setCategory] = useState('');
  const [folderDialog, setFolderDialog] = useState<{ mode: 'create' | 'rename'; id?: string; value: string } | null>(null);
  const [folderBusy, setFolderBusy] = useState(false);
  const [sort, setSort] = useState('created_at');
  const [dir, setDir] = useState<'asc' | 'desc'>('desc');

  const [uploads, setUploads] = useState<UploadItem[]>([]);
  const [uploadCategory, setUploadCategory] = useState('');
  const fileInputRef = useRef<HTMLInputElement>(null);

  const [viewing, setViewing] = useState<LibraryFileItem | null>(null);
  const [editing, setEditing] = useState<LibraryFileItem | null>(null);
  const [editTitle, setEditTitle] = useState('');
  const [editCategory, setEditCategory] = useState('');
  const [editDownloadable, setEditDownloadable] = useState(false);
  const [sharing, setSharing] = useState<LibraryFileItem | null>(null);
  const [saving, setSaving] = useState(false);

  const headers = useMemo(() => ({ 'X-Tenant-Id': (typeof window !== 'undefined' && localStorage.getItem('tenant_id')) || '' }), [user?.id]);

  const load = useCallback(() => {
    setLoading(true);
    return libraryApi.list({ q: q || undefined, category: category || undefined, sort, dir })
      .then((data) => {
        setFiles(data.files || []);
        setCanManage(!!data.can_manage);
      })
      .catch(() => setFiles([]))
      .finally(() => setLoading(false));
  }, [q, category, sort, dir]);

  const loadFolders = useCallback(() => {
    libraryApi.folders().then(setFolders).catch(() => { /* keep previous */ });
  }, []);

  useEffect(() => { void load(); }, [load]);
  useEffect(() => { void loadFolders(); }, [loadFolders]);

  // Debounce the free-text search so we don't hit the API on every keystroke.
  const [queryInput, setQueryInput] = useState('');
  useEffect(() => {
    const id = setTimeout(() => setQ(queryInput.trim()), 350);
    return () => clearTimeout(id);
  }, [queryInput]);

  // Folder names drive the upload/edit pickers; the built-in suggestions stay
  // so a first-time teacher can still start from «دوسيات» / «أوراق عمل».
  const folderNames = useMemo(() => folders.map((f) => f.name), [folders]);
  const categoryOptions = useMemo(() => {
    const set = new Set([...folderNames, ...SUGGESTED_CATEGORIES]);
    return Array.from(set);
  }, [folderNames]);

  // ─── Uploads ────────────────────────────────────────────────────

  const uploadOne = useCallback(async (item: UploadItem) => {
    setUploads((prev) => prev.map((u) => (u.id === item.id ? { ...u, status: 'uploading', progress: 0, error: undefined } : u)));
    try {
      await libraryApi.upload(
        item.file,
        { title: item.title || undefined, category: uploadCategory || undefined },
        (percent) => setUploads((prev) => prev.map((u) => (u.id === item.id ? { ...u, progress: percent } : u))),
      );
      setUploads((prev) => prev.map((u) => (u.id === item.id ? { ...u, status: 'done', progress: 100 } : u)));
      void load();
      void loadFolders();
      // Remove the finished row shortly after, so the list stays tidy.
      setTimeout(() => setUploads((prev) => prev.filter((u) => u.id !== item.id)), 4000);
    } catch (err) {
      const msg = getApiErrorMessage(err, t('تعذر رفع الملف', 'Could not upload the file'));
      setUploads((prev) => prev.map((u) => (u.id === item.id ? { ...u, status: 'error', error: msg } : u)));
      toast.error(`${item.file.name}: ${msg}`);
    }
  }, [load, loadFolders, uploadCategory, t]);

  const onFilesSelected = (event: React.ChangeEvent<HTMLInputElement>) => {
    const selected = Array.from(event.target.files || []);
    event.target.value = '';
    if (selected.length === 0) return;

    const items: UploadItem[] = selected.map((file, index) => ({
      id: `${file.name}-${file.lastModified}-${index}-${Date.now()}`,
      file,
      title: file.name.replace(/\.[^.]+$/, ''),
      progress: 0,
      status: 'uploading',
    }));
    setUploads((prev) => [...items, ...prev]);
    items.forEach((item) => { void uploadOne(item); });
  };

  // ─── Management actions ─────────────────────────────────────────

  const openEdit = (file: LibraryFileItem) => {
    setEditing(file);
    setEditTitle(file.title);
    setEditCategory(file.category || '');
    setEditDownloadable(file.is_downloadable);
  };

  const saveEdit = async () => {
    if (!editing) return;
    setSaving(true);
    try {
      const updated = await libraryApi.update(editing.id, {
        title: editTitle.trim(),
        category: editCategory.trim() || null,
        is_downloadable: editDownloadable,
      });
      setFiles((prev) => prev.map((f) => (f.id === updated.id ? { ...f, ...updated } : f)));
      toast.success(t('تم الحفظ', 'Saved'));
      setEditing(null);
      void loadFolders();
    } catch (err) {
      toast.error(getApiErrorMessage(err, t('تعذر الحفظ', 'Could not save')));
    } finally {
      setSaving(false);
    }
  };

  const remove = async (file: LibraryFileItem) => {
    if (!(await confirmDialog({ description: t(`حذف «${file.title}»؟ سيُفكّ ارتباطه بكل دروسه وكورساته.`, `Delete “${file.title}”? It will be detached from every lesson and course.`) }))) return;
    try {
      await libraryApi.remove(file.id);
      setFiles((prev) => prev.filter((f) => f.id !== file.id));
      toast.success(t('تم الحذف', 'Deleted'));
    } catch (err) {
      toast.error(getApiErrorMessage(err, t('تعذر الحذف', 'Could not delete')));
    }
  };

  const saveFolder = async () => {
    if (!folderDialog) return;
    const name = folderDialog.value.trim();
    if (!name) { toast.error(t('اكتب اسم المجلد', 'Enter a folder name')); return; }
    setFolderBusy(true);
    try {
      if (folderDialog.mode === 'create') {
        await libraryApi.createFolder(name);
        toast.success(t('تم إنشاء المجلد', 'Folder created'));
      } else if (folderDialog.id) {
        const current = folders.find((f) => f.id === folderDialog.id);
        await libraryApi.updateFolder(folderDialog.id, name);
        if (current && category === current.name) setCategory(name);
        toast.success(t('تم تعديل المجلد', 'Folder renamed'));
      }
      setFolderDialog(null);
      void loadFolders();
      void load();
    } catch (err) {
      toast.error(getApiErrorMessage(err, t('تعذر حفظ المجلد', 'Could not save the folder')));
    } finally { setFolderBusy(false); }
  };

  const removeFolder = async (folder: LibraryFolder) => {
    if (!(await confirmDialog({ description: t(`حذف مجلد «${folder.name}»؟ لن تُحذف الملفات، ستصبح غير مصنّفة.`, `Delete the folder “${folder.name}”? Files are kept and become uncategorised.`) }))) return;
    try {
      await libraryApi.deleteFolder(folder.id);
      if (category === folder.name) setCategory('');
      toast.success(t('تم حذف المجلد', 'Folder deleted'));
      void loadFolders();
      void load();
    } catch (err) { toast.error(getApiErrorMessage(err, t('تعذر حذف المجلد', 'Could not delete the folder'))); }
  };

  const saveSharing = async (courseIds: string[], groupIds: string[]) => {
    if (!sharing) return;
    setSaving(true);
    try {
      const updated = await libraryApi.update(sharing.id, { course_ids: courseIds, group_ids: groupIds });
      setFiles((prev) => prev.map((f) => (f.id === updated.id ? { ...f, ...updated } : f)));
      toast.success(t('تم تحديث المشاركة', 'Sharing updated'));
      setSharing(null);
    } catch (err) {
      toast.error(getApiErrorMessage(err, t('تعذر تحديث المشاركة', 'Could not update sharing')));
    } finally {
      setSaving(false);
    }
  };

  const viewerFile = viewing
    ? {
        name: viewing.original_name || viewing.title,
        mime_type: viewing.mime_type,
        size_bytes: viewing.size_bytes,
        previewable: viewing.previewable,
        is_downloadable: viewing.is_downloadable,
        url: viewing.url,
      }
    : null;

  return (
    <div className="mx-auto max-w-6xl space-y-5">
      {/* ── Intro + upload ── */}
      <Card>
        <CardContent className="space-y-4 p-4 sm:p-5">
          <div className="flex items-start gap-3">
            <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-teal-50 text-teal-700">
              <Library className="h-5 w-5" />
            </span>
            <div className="min-w-0">
              <h2 className="text-base font-bold">{t('مكتبة الملفات', 'Document library')}</h2>
              <p className="text-xs text-gray-500">
                {t('ارفع ملفات PDF وصوراً مرة واحدة وأعد استخدامها في أي درس أو كورس أو شعبة دون تكرار المساحة.',
                   'Upload PDFs and images once, then reuse them across any lesson, course or group without duplicating storage.')}
              </p>
            </div>
          </div>

          {canManage && (
            <div className="flex flex-col gap-2 sm:flex-row sm:items-end">
              <div className="flex-1 space-y-1.5">
                <Label className="text-xs">{t('المجلد عند الرفع (اختياري)', 'Folder on upload (optional)')}</Label>
                <Input
                  list="library-category-suggestions"
                  value={uploadCategory}
                  onChange={(e) => setUploadCategory(e.target.value)}
                  placeholder={t('مثال: دوسيات', 'e.g. Worksheets')}
                  className="h-10"
                />
                <datalist id="library-category-suggestions">
                  {categoryOptions.map((c) => <option key={c} value={c} />)}
                </datalist>
              </div>
              <Button className="h-10 gap-2 rounded-full" onClick={() => fileInputRef.current?.click()}>
                <Upload className="h-4 w-4" />
                {t('رفع ملفات', 'Upload files')}
              </Button>
              <input
                ref={fileInputRef}
                type="file"
                multiple
                accept="application/pdf,.pdf,image/png,image/jpeg,image/webp"
                className="hidden"
                onChange={onFilesSelected}
              />
            </div>
          )}

          {/* Per-file upload progress with retry */}
          {uploads.length > 0 && (
            <ul className="space-y-2">
              {uploads.map((u) => (
                <li key={u.id} className="rounded-xl border bg-gray-50/60 p-2.5">
                  <div className="flex items-center gap-2">
                    <FileText className="h-4 w-4 shrink-0 text-gray-500" />
                    <span className="min-w-0 flex-1 truncate text-sm">{u.file.name}</span>
                    {u.status === 'done' && <span className="text-xs font-semibold text-emerald-600">{t('تم', 'Done')}</span>}
                    {u.status === 'error' && (
                      <Button variant="outline" size="sm" className="h-7 gap-1 rounded-full text-xs" onClick={() => { void uploadOne(u); }}>
                        <RefreshCw className="h-3 w-3" />{t('إعادة المحاولة', 'Retry')}
                      </Button>
                    )}
                    <button
                      type="button"
                      onClick={() => setUploads((prev) => prev.filter((item) => item.id !== u.id))}
                      className="flex h-7 w-7 items-center justify-center rounded-full text-gray-400 hover:bg-gray-200"
                      aria-label={t('إزالة', 'Dismiss')}
                    >
                      <X className="h-3.5 w-3.5" />
                    </button>
                  </div>
                  {u.status === 'uploading' && (
                    <div className="mt-2 flex items-center gap-2">
                      <Progress value={u.progress} className="flex-1" />
                      <span className="text-[11px] text-gray-400">{u.progress}%</span>
                    </div>
                  )}
                  {u.status === 'error' && (
                    <p className="mt-1.5 flex items-center gap-1.5 text-xs text-red-600">
                      <AlertTriangle className="h-3.5 w-3.5" />{u.error}
                    </p>
                  )}
                </li>
              ))}
            </ul>
          )}
        </CardContent>
      </Card>

      {/* ── Filters ── */}
      <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
        <div className="relative flex-1">
          <Search className="pointer-events-none absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
          <Input
            value={queryInput}
            onChange={(e) => setQueryInput(e.target.value)}
            placeholder={t('ابحث بالاسم أو التصنيف…', 'Search by name or category…')}
            className="h-10 ps-9"
          />
        </div>
        <Select
          value={`${sort}:${dir}`}
          onChange={(e) => { const [s, d] = e.target.value.split(':'); setSort(s); setDir(d as 'asc' | 'desc'); }}
          className="h-10 sm:w-44"
        >
          <option value="created_at:desc">{t('الأحدث أولاً', 'Newest first')}</option>
          <option value="created_at:asc">{t('الأقدم أولاً', 'Oldest first')}</option>
          <option value="title:asc">{t('الاسم (أ - ي)', 'Name (A–Z)')}</option>
          <option value="title:desc">{t('الاسم (ي - أ)', 'Name (Z–A)')}</option>
          <option value="size:desc">{t('الأكبر حجماً', 'Largest first')}</option>
        </Select>
      </div>

      {/* ── Folders (المجلدات) ── */}
      <div className="flex flex-wrap items-center gap-2">
        <button
          type="button"
          onClick={() => setCategory('')}
          className={`inline-flex items-center gap-1.5 rounded-full border px-3.5 py-1.5 text-xs font-semibold transition-colors ${category === '' ? 'border-teal-500 bg-teal-50 text-teal-700' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50'}`}
        >
          <Folder className="h-3.5 w-3.5" />{t('كل الملفات', 'All files')}
        </button>
        {folders.map((f) => {
          const active = category === f.name;
          return (
            <span key={f.id} className={`inline-flex items-center overflow-hidden rounded-full border text-xs font-semibold transition-colors ${active ? 'border-teal-500 bg-teal-50 text-teal-700' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50'}`}>
              <button type="button" onClick={() => setCategory(f.name)} className="inline-flex items-center gap-1.5 px-3.5 py-1.5">
                <FolderOpen className="h-3.5 w-3.5" />{f.name}
                {typeof f.files_count === 'number' && <span className={active ? 'text-teal-500' : 'text-gray-400'}>({f.files_count})</span>}
              </button>
              {canManage && (
                <>
                  <button type="button" onClick={() => setFolderDialog({ mode: 'rename', id: f.id, value: f.name })} className="px-1.5 py-1.5 text-gray-400 hover:text-teal-700" aria-label={t('إعادة تسمية المجلد', 'Rename folder')}>
                    <Pencil className="h-3 w-3" />
                  </button>
                  <button type="button" onClick={() => { void removeFolder(f); }} className="pe-2.5 ps-0.5 py-1.5 text-gray-400 hover:text-red-500" aria-label={t('حذف المجلد', 'Delete folder')}>
                    <Trash2 className="h-3 w-3" />
                  </button>
                </>
              )}
            </span>
          );
        })}
        {canManage && (
          <button
            type="button"
            onClick={() => setFolderDialog({ mode: 'create', value: '' })}
            className="inline-flex items-center gap-1.5 rounded-full border border-dashed border-teal-300 px-3.5 py-1.5 text-xs font-semibold text-teal-700 hover:bg-teal-50"
          >
            <FolderPlus className="h-3.5 w-3.5" />{t('مجلد جديد', 'New folder')}
          </button>
        )}
      </div>

      {/* ── Files ── */}
      {loading ? (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          <CardSkeleton /><CardSkeleton /><CardSkeleton />
        </div>
      ) : files.length === 0 ? (
        <EmptyState
          icon={FolderOpen}
          title={t('لا توجد ملفات بعد', 'No files yet')}
          description={canManage
            ? t('ارفع أول ملف PDF أو صورة لتظهر هنا ويمكنك مشاركتها.', 'Upload your first PDF or image to see it here and share it.')
            : t('لم يشارك معلمك أي ملفات مطابقة حتى الآن.', 'Your teacher has not shared any matching files yet.')}
        />
      ) : (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          {files.map((file) => {
            const isImage = (file.mime_type || '').startsWith('image/');
            return (
              <Card key={file.id} className="flex flex-col">
                <CardContent className="flex flex-1 flex-col gap-3 p-4">
                  <div className="flex items-start gap-3">
                    <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-slate-100 text-slate-600">
                      {isImage ? <FileImage className="h-5 w-5" /> : <FileText className="h-5 w-5" />}
                    </span>
                    <div className="min-w-0 flex-1">
                      <p className="truncate text-sm font-semibold" title={file.title}>{file.title}</p>
                      <p className="truncate text-[11px] text-gray-400" dir="ltr">{file.original_name}</p>
                    </div>
                  </div>

                  <div className="flex flex-wrap items-center gap-1.5">
                    {file.category && <Badge variant="secondary">{file.category}</Badge>}
                    <span className="text-[11px] text-gray-400">{formatBytes(file.size_bytes)}</span>
                    {file.is_downloadable && (
                      <Badge variant="outline" className="gap-1 text-[10px]"><Download className="h-3 w-3" />{t('قابل للتنزيل', 'Downloadable')}</Badge>
                    )}
                  </div>

                  {canManage && (
                    <p className="text-[11px] text-gray-400">
                      {file.courses && file.courses.length > 0
                        ? t(`مشترك مع ${file.courses.length} كورس`, `Shared with ${file.courses.length} course(s)`)
                        : file.groups && file.groups.length > 0
                          ? t(`مشترك مع ${file.groups.length} شعبة`, `Shared with ${file.groups.length} group(s)`)
                          : t('غير مشترك بعد', 'Not shared yet')}
                    </p>
                  )}

                  <div className="mt-auto flex flex-wrap items-center gap-1.5 pt-1">
                    <Button variant="outline" size="sm" className="h-8 gap-1.5 rounded-full text-xs" onClick={() => setViewing(file)}>
                      <Eye className="h-3.5 w-3.5" />{t('عرض', 'View')}
                    </Button>
                    {canManage && (
                      <>
                        <Button variant="ghost" size="icon" className="h-8 w-8 text-teal-700" onClick={() => openEdit(file)} aria-label={t('تعديل', 'Edit')}>
                          <Pencil className="h-3.5 w-3.5" />
                        </Button>
                        <Button variant="ghost" size="icon" className="h-8 w-8 text-indigo-600" onClick={() => setSharing(file)} aria-label={t('مشاركة', 'Share')}>
                          <Share2 className="h-3.5 w-3.5" />
                        </Button>
                        <Button variant="ghost" size="icon" className="h-8 w-8 text-red-500" onClick={() => { void remove(file); }} aria-label={t('حذف', 'Delete')}>
                          <Trash2 className="h-3.5 w-3.5" />
                        </Button>
                      </>
                    )}
                  </div>
                </CardContent>
              </Card>
            );
          })}
        </div>
      )}

      {/* ── Viewer ── */}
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
          {viewerFile && (
            <ProtectedFileViewer file={viewerFile} headers={headers} />
          )}
        </DialogContent>
      </Dialog>

      {/* ── Edit ── */}
      <Dialog open={!!editing} onOpenChange={(open) => !open && setEditing(null)}>
        <DialogContent>
          <DialogHeader><DialogTitle>{t('تعديل الملف', 'Edit file')}</DialogTitle></DialogHeader>
          <div className="space-y-3">
            <div className="space-y-1.5">
              <Label className="text-xs">{t('الاسم', 'Title')}</Label>
              <Input value={editTitle} onChange={(e) => setEditTitle(e.target.value)} className="h-10" />
            </div>
            <div className="space-y-1.5">
              <Label className="text-xs">{t('المجلد', 'Folder')}</Label>
              <Input list="library-category-suggestions-edit" value={editCategory} onChange={(e) => setEditCategory(e.target.value)} className="h-10" />
              <datalist id="library-category-suggestions-edit">
                {categoryOptions.map((c) => <option key={c} value={c} />)}
              </datalist>
            </div>
            <label className="flex items-center gap-2 rounded-xl border p-3 text-sm">
              <input type="checkbox" checked={editDownloadable} onChange={(e) => setEditDownloadable(e.target.checked)} className="h-4 w-4" />
              {t('السماح بالتنزيل (إن كان التنزيل مفعّلاً للحساب)', 'Allow download (when the account enables downloads)')}
            </label>
          </div>
          <DialogFooter>
            <Button variant="ghost" onClick={() => setEditing(null)}>{t('إلغاء', 'Cancel')}</Button>
            <Button onClick={saveEdit} disabled={saving} className="gap-2">
              {saving && <Loader2 className="h-4 w-4 animate-spin" />}{t('حفظ', 'Save')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* ── Folder create/rename ── */}
      <Dialog open={!!folderDialog} onOpenChange={(open) => !open && setFolderDialog(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{folderDialog?.mode === 'rename' ? t('إعادة تسمية المجلد', 'Rename folder') : t('مجلد جديد', 'New folder')}</DialogTitle>
          </DialogHeader>
          <div className="space-y-1.5">
            <Label className="text-xs">{t('اسم المجلد', 'Folder name')}</Label>
            <Input
              autoFocus
              value={folderDialog?.value ?? ''}
              onChange={(e) => setFolderDialog((prev) => (prev ? { ...prev, value: e.target.value } : prev))}
              onKeyDown={(e) => { if (e.key === 'Enter') void saveFolder(); }}
              placeholder={t('مثال: دوسيات', 'e.g. Worksheets')}
              className="h-10"
            />
          </div>
          <DialogFooter>
            <Button variant="ghost" onClick={() => setFolderDialog(null)}>{t('إلغاء', 'Cancel')}</Button>
            <Button onClick={saveFolder} disabled={folderBusy} className="gap-2">
              {folderBusy && <Loader2 className="h-4 w-4 animate-spin" />}{t('حفظ', 'Save')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* ── Share ── */}
      {sharing && (
        <ShareDialog
          file={sharing}
          t={t}
          saving={saving}
          onClose={() => setSharing(null)}
          onSave={saveSharing}
        />
      )}
    </div>
  );
}

/** Pick courses and (per course) student groups to share the file with. */
function ShareDialog({
  file, t, saving, onClose, onSave,
}: {
  file: LibraryFileItem;
  t: (ar: string, en: string) => string;
  saving: boolean;
  onClose: () => void;
  onSave: (courseIds: string[], groupIds: string[]) => void;
}) {
  const [courses, setCourses] = useState<{ id: string; title: string }[]>([]);
  const [courseIds, setCourseIds] = useState<string[]>(file.course_ids || []);
  const [groupIds, setGroupIds] = useState<string[]>(file.group_ids || []);
  const [groupsByCourse, setGroupsByCourse] = useState<Record<string, GroupOption[]>>({});
  const [loadingCourses, setLoadingCourses] = useState(true);

  useEffect(() => {
    coursesApi.list()
      .then((list) => setCourses(list.map((c: any) => ({ id: c.id, title: c.title }))))
      .catch(() => setCourses([]))
      .finally(() => setLoadingCourses(false));
  }, []);

  const loadGroups = useCallback((courseId: string) => {
    if (groupsByCourse[courseId]) return;
    api.get<{ groups: GroupOption[] }>(`/courses/${courseId}/groups`)
      .then((r) => setGroupsByCourse((prev) => ({ ...prev, [courseId]: (r.data.groups || []).map((g) => ({ id: g.id, name: g.name })) })))
      .catch(() => setGroupsByCourse((prev) => ({ ...prev, [courseId]: [] })));
  }, [groupsByCourse]);

  // Preload groups for already-shared courses so the checkboxes reflect reality.
  useEffect(() => {
    (file.course_ids || []).forEach((id) => loadGroups(id));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const toggleCourse = (id: string) => {
    setCourseIds((prev) => {
      const next = prev.includes(id) ? prev.filter((c) => c !== id) : [...prev, id];
      return next;
    });
    loadGroups(id);
  };

  const toggleGroup = (id: string) => {
    setGroupIds((prev) => (prev.includes(id) ? prev.filter((g) => g !== id) : [...prev, id]));
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()} className="max-w-lg">
      <DialogContent>
        <DialogHeader><DialogTitle>{t('مشاركة الملف', 'Share file')}</DialogTitle></DialogHeader>
        <p className="mb-2 text-xs text-gray-500">
          {t('اختر الكورسات (كل الطلاب المسجّلين يروونه) أو شعباً محددة (أعضاؤها فقط).', 'Pick courses (every enrolled student sees it) or specific groups (members only).')}
        </p>
        <div className="max-h-[55vh] space-y-2 overflow-y-auto">
          {loadingCourses ? (
            <div className="flex items-center gap-2 p-3 text-sm text-gray-400"><Loader2 className="h-4 w-4 animate-spin" />{t('جارٍ التحميل…', 'Loading…')}</div>
          ) : courses.length === 0 ? (
            <p className="p-3 text-sm text-gray-400">{t('لا توجد كورسات', 'No courses')}</p>
          ) : (
            courses.map((course) => {
              const checked = courseIds.includes(course.id);
              const groups = groupsByCourse[course.id];
              return (
                <div key={course.id} className="rounded-xl border">
                  <label className="flex items-center gap-2 p-3 text-sm font-medium">
                    <input type="checkbox" checked={checked} onChange={() => toggleCourse(course.id)} className="h-4 w-4" />
                    <span className="truncate">{course.title}</span>
                  </label>
                  {checked && (
                    <div className="space-y-1.5 border-t bg-gray-50/60 p-3">
                      {groups === undefined ? (
                        <div className="flex items-center gap-2 text-xs text-gray-400"><Loader2 className="h-3.5 w-3.5 animate-spin" />{t('جارٍ تحميل الشعب…', 'Loading groups…')}</div>
                      ) : groups.length === 0 ? (
                        <p className="text-xs text-gray-400">{t('لا توجد شعب في هذا الكورس — سيراه كل الطلاب المسجّلين.', 'No groups in this course — every enrolled student will see it.')}</p>
                      ) : (
                        groups.map((group) => (
                          <label key={group.id} className="flex items-center gap-2 ps-5 text-xs">
                            <input type="checkbox" checked={groupIds.includes(group.id)} onChange={() => toggleGroup(group.id)} className="h-3.5 w-3.5" />
                            <span className="truncate">{group.name}</span>
                          </label>
                        ))
                      )}
                    </div>
                  )}
                </div>
              );
            })
          )}
        </div>
        <DialogFooter>
          <Button variant="ghost" onClick={onClose}>{t('إلغاء', 'Cancel')}</Button>
          <Button onClick={() => onSave(courseIds, groupIds)} disabled={saving} className="gap-2">
            {saving && <Loader2 className="h-4 w-4 animate-spin" />}{t('حفظ المشاركة', 'Save sharing')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
