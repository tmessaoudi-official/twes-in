// SPDX-License-Identifier: AGPL-3.0-or-later

import type { TranslateService } from '@ngx-translate/core';
import { refusalKey } from '../shared/errors/unknown-refusal';
import { ErasureRefused } from './data-erasure-api';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** The tables a conflict names that the page says in words; any other is said as « something made since ». */
const NAMED_TABLES = [
  'venue_area',
  'venue_spot',
  'venue_structure',
  'invoice',
  'delivery_note',
  'quote',
  'product',
  'product_barcode',
  'price_list',
  'customer',
  'vendor',
] as const;

/** The records an erased row names that can be deleted meanwhile, said in words; any other is « a record ». */
const NAMED_RECORDS = ['customer', 'product', 'vendor'] as const;

/** A refusal as one toast: its translation key and what it names. */
export function refusalToast(
  error: unknown,
  translate: TranslateService,
): { key: string; params: Record<string, string> } {
  const code = error instanceof ErasureRefused ? error.code : failureOf(error);
  const table = error instanceof ErasureRefused ? error.table : null;
  if (code === 'erasure_conflict') {
    const named = NAMED_TABLES.find((candidate) => candidate === table);
    return named === undefined
      ? { key: 'data_erasure.errors.erasure_conflict_any', params: {} }
      : {
          key: 'data_erasure.errors.erasure_conflict',
          params: { table: translate.instant(`data_erasure.tables.${named}`) },
        };
  }
  if (code === 'erasure_names_deleted') {
    const named = NAMED_RECORDS.find((candidate) => candidate === table);
    return { key: `data_erasure.errors.erasure_names_deleted_${named ?? 'any'}`, params: {} };
  }
  const said = refusalKey('data_erasure.errors', code);
  return error instanceof ErasureRefused
    ? { ...said, params: { ...said.params, ...error.named } }
    : said;
}
