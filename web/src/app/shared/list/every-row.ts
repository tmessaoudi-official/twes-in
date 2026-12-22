// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ListPage } from './list-types';
import { API_PAGE_MAX } from './page-sizes';

/**
 * Every row a paged read finds, page after page at the most the API answers one: for a choice or a total that would be
 * wrong, unsaid, over the first page alone.
 */
export async function everyRow<Row>(
  read: (page: number, itemsPerPage: number) => Promise<ListPage<Row>>,
): Promise<Row[]> {
  const rows: Row[] = [];
  for (let page = 1; ; page++) {
    const found = await read(page, API_PAGE_MAX);
    rows.push(...found.rows);
    if (found.rows.length === 0 || rows.length >= found.total) return rows;
  }
}
