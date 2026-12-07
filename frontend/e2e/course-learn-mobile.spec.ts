import { expect, test, type Page } from '@playwright/test';

/**
 * Real-browser regression for the mobile student course player.
 *
 * On a phone the player is an app-height flex column: the lesson body scrolls
 * inside the viewport and the units/lessons curriculum sits in a short panel
 * below it. A missing `min-h-0` on the content column (its `min-height: auto`
 * keeps the full content height) made the whole fixed-height layout overflow,
 * pushing the curriculum panel and the «الدرس التالي» button thousands of
 * pixels below the fold — students could only reach a lesson by searching for
 * its title. This cannot be proven by jsdom; only the real layout engine shows
 * it, so it lives here and runs in CI (`npm run test:e2e`).
 */

const TENANT_ID = 'learn-mobile-tenant';
const COURSE_ID = 'course-learn-mobile';

const UNITS = [
  { id: 'unit-1', title: 'الوحدة الأولى', lessons: [['l-1-1', 'درس 1.1'], ['l-1-2', 'درس 1.2']] },
  { id: 'unit-2', title: 'الوحدة الثانية', lessons: [['l-2-1', 'درس 2.1'], ['l-2-2', 'درس 2.2']] },
  { id: 'unit-3', title: 'الوحدة الثالثة', lessons: [['l-3-1', 'درس 3.1'], ['l-3-2', 'درس 3.2']] },
] as const;

const student = {
  id: 'student-learn-mobile',
  name: 'Sara Student',
  email: 'sara.learn@example.test',
  phone: null,
  avatar_url: null,
  is_super_admin: false,
  is_active: true,
  locale: 'ar',
  email_verified_at: null,
  last_login_at: null,
  roles: [],
  permissions: [],
  created_at: '2026-11-24T00:00:00Z',
  tenants: [{ id: TENANT_ID, name: 'Physics Academy', slug: 'physics', status: 'active', role: 'student' }],
};

/** A long body so the lesson is genuinely taller than the phone viewport. */
const LONG_BODY = Array.from({ length: 40 }, (_, i) => `سطر رقم ${i + 1} من محتوى الدرس النصي.`).join('\n');

function sections() {
  return {
    course: { id: COURSE_ID, title: 'كورس الفيزياء', prerequisites: null },
    sections: UNITS.map((u) => ({
      id: u.id,
      title: u.title,
      lessons: u.lessons.map(([id, title]) => ({
        id,
        section_id: u.id,
        title,
        lesson_type: 'text',
        duration_minutes: 5,
        is_free_preview: false,
        locked: false,
      })),
    })),
    is_enrolled: true,
    preview: false,
    drip: { enabled: false },
    file_downloads_enabled: true,
  };
}

async function stubLearnPage(page: Page) {
  await page.addInitScript(({ user, tenantId }) => {
    localStorage.setItem('user', JSON.stringify(user));
    localStorage.setItem('lms_authed', '1');
    localStorage.setItem('locale', 'ar');
    localStorage.setItem('tenant_id', tenantId);
  }, { user: student, tenantId: TENANT_ID });

  await page.route('**/api/session/csrf', (route) => route.fulfill({ status: 204 }));
  await page.route('**/api/session/me', (route) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({ user: student }),
  }));

  await page.route('**/api/v1/**', async (route) => {
    const path = new URL(route.request().url()).pathname;
    if (path === `/api/v1/public/courses/${COURSE_ID}/sections`) {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(sections()) });
      return;
    }
    if (path.startsWith(`/api/v1/public/courses/${COURSE_ID}/lessons/`)) {
      const id = path.split('/').pop();
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          course: { id: COURSE_ID, title: 'كورس الفيزياء' },
          lesson: { id, title: 'درس', enrolled: true },
          preview: false,
          contents: [{ id: 'ct-text', content_type: 'text', text: { body: LONG_BODY } }],
          exercise: null,
        }),
      });
      return;
    }
    // Notes, questions and library files are irrelevant to layout.
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({}) });
  });
}

for (const width of [360, 390, 430]) {
  test(`course player fits a ${width}px phone: curriculum panel and next-lesson control are reachable`, async ({ page }) => {
    await stubLearnPage(page);
    await page.setViewportSize({ width, height: 844 });
    await page.goto(`/course/${COURSE_ID}/learn`);

    // The curriculum rendered (all three units are in the DOM).
    await expect(page.getByText('الوحدة الأولى')).toBeVisible();
    await expect(page.getByText('الوحدة الثالثة')).toBeAttached();

    const layout = page.getByTestId('course-player-layout');

    // The fixed-height player must not overflow vertically — that overflow is
    // exactly what buried the curriculum and the next button.
    const over = await layout.evaluate((el) => el.scrollHeight - el.clientHeight);
    expect(over, `player layout overflows by ${over}px at ${width}px`).toBeLessThanOrEqual(1);

    // The units/lessons panel is on screen without scrolling the page.
    const panel = await page.getByTestId('course-curriculum').boundingBox();
    expect(panel, 'curriculum panel has a box').not.toBeNull();
    expect(panel!.y).toBeLessThan(844);
    expect(panel!.y + panel!.height).toBeLessThanOrEqual(844 + 1);

    // The «الدرس التالي» control exists and can be brought into view.
    const next = page.getByRole('button', { name: 'الدرس التالي' });
    await expect(next).toHaveCount(1);
    await next.scrollIntoViewIfNeeded();
    await expect(next).toBeInViewport();
  });
}
