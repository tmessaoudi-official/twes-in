// SPDX-License-Identifier: AGPL-3.0-or-later

import { everyRow } from './every-row';
import { API_PAGE_MAX } from './page-sizes';

describe('everyRow', () => {
  const pages = (held: readonly number[]) =>
    vi.fn(async (page: number, size: number) => ({
      rows: held.slice((page - 1) * size, page * size),
      total: held.length,
    }));

  it.each([
    [0, 1],
    [API_PAGE_MAX, 1],
    [API_PAGE_MAX + 1, 2],
    [API_PAGE_MAX * 2 + 30, 3],
  ])('reads %i rows in %i pages, none left out', async (held, asked) => {
    const all = Array.from({ length: held }, (_, at) => at);
    const read = pages(all);

    expect(await everyRow(read)).toEqual(all);
    expect(read.mock.calls).toEqual(
      Array.from({ length: asked }, (_, at) => [at + 1, API_PAGE_MAX]),
    );
  });

  it('stops at a page answering nothing, though rows counted at first were deleted meanwhile', async () => {
    const read = vi
      .fn<(page: number, size: number) => Promise<{ rows: number[]; total: number }>>()
      .mockResolvedValueOnce({ rows: [1, 2], total: 5 })
      .mockResolvedValue({ rows: [], total: 5 });

    expect(await everyRow(read)).toEqual([1, 2]);
    expect(read).toHaveBeenCalledTimes(2);
  });
});
