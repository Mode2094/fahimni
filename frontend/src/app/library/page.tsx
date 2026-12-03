'use client';

import LibraryClient from '@/components/library/library-client';

/**
 * «المكتبة» — ملفات المعلم القابلة لإعادة الاستخدام.
 *
 * نفس المسار يخدم المعلم (رفع وإدارة ومشاركة) والطالب (استعراض محمي فقط)؛
 * الخادم يقرّر الصلاحيات ويعيد `can_manage`.
 */
export default function LibraryPage() {
  return <LibraryClient />;
}
