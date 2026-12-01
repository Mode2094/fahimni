import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * The library API helpers must be defensive about the shape of the response.
 *
 * A stubbed/unexpected payload once returned `undefined` for `files`, which the
 * teacher's lesson dialog then dereferenced (`undefined.length`) and crashed the
 * whole content panel — the Playwright course-editor spec caught it. These lock
 * the "always an array / always an object" contract so a bad response can only
 * ever render an empty list, never a broken page.
 */
vi.mock('./api', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    delete: vi.fn(),
  },
}));

import api from './api';
import { libraryApi } from './endpoints';

const get = api.get as unknown as ReturnType<typeof vi.fn>;
const post = api.post as unknown as ReturnType<typeof vi.fn>;

describe('library API helper defaults', () => {
  beforeEach(() => {
    get.mockReset();
    post.mockReset();
  });

  it('lessonFiles yields an empty array when the payload has no files key', async () => {
    get.mockResolvedValue({ data: {} });
    await expect(libraryApi.lessonFiles('lesson-a')).resolves.toEqual([]);
  });

  it('attachToLesson yields an empty array when the payload has no files key', async () => {
    post.mockResolvedValue({ data: {} });
    await expect(libraryApi.attachToLesson('lesson-a', ['file-1'])).resolves.toEqual([]);
  });

  it('list yields an empty list and a boolean can_manage', async () => {
    get.mockResolvedValue({ data: {} });
    await expect(libraryApi.list()).resolves.toEqual({ files: [], can_manage: false });
  });

  it('categories yields an empty array when unset', async () => {
    get.mockResolvedValue({ data: {} });
    await expect(libraryApi.categories()).resolves.toEqual([]);
  });

  it('passes real payloads through untouched', async () => {
    const file = { id: 'file-1', title: 'دوسية' };
    get.mockResolvedValue({ data: { files: [file], can_manage: true } });
    await expect(libraryApi.list()).resolves.toEqual({ files: [file], can_manage: true });
  });
});
