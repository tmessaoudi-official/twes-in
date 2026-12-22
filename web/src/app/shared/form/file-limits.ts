// SPDX-License-Identifier: AGPL-3.0-or-later

import type { TranslateService } from '@ngx-translate/core';

const MEGABYTE = 1024 * 1024;

/** `CompanyLogo::MAX_BYTES` in the API: a logo is refused above it. */
export const LOGO_MAX_BYTES = 2 * MEGABYTE;

/**
 * An import has no limit of its own: the ceiling is the 12 MB body nginx (`infra/web/nginx.conf`) and PHP
 * (`infra/api/conf.d/10-app.ini`) accept, so a larger file never reaches the import.
 */
export const IMPORT_MAX_BYTES = 12 * MEGABYTE;

/** What each accepted type is called on screen, by the MIME type or extension a file input's `accept` names it with. */
const TYPE_NAMES: Readonly<Record<string, string>> = {
  'application/pdf': 'PDF',
  'image/png': 'PNG',
  'image/jpeg': 'JPEG',
  'image/webp': 'WebP',
  'text/csv': 'CSV',
  '.csv': 'CSV',
  '.xlsx': 'XLSX',
  'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': 'XLSX',
};

/**
 * The types a file may be, by the names a person knows them by, each once: the zone that takes a file says them before
 * anything is chosen, and a refusal of the API names them the same way. A type with no name of its own, which an
 * operator may add to what an attachment may be, is said by its extension or its media subtype, in capitals
 * (`image/gif` as GIF).
 */
export function typeNames(tokens: readonly string[]): string {
  return [...new Set(tokens.map((token) => TYPE_NAMES[token] ?? unnamedType(token)))].join(', ');
}

function unnamedType(token: string): string {
  const slash = token.lastIndexOf('/');
  return (slash >= 0 ? token.slice(slash + 1) : token.replace(/^\./, '')).toUpperCase();
}

/**
 * A file's size, or the most one holds, as a person reads it: in megabytes from one, to a tenth, else in whole
 * kilobytes rounded up, so a file of a few bytes is not said to be nothing. The decimal is the reader's.
 */
export function sizeText(
  translate: TranslateService,
  bytes: number,
  decimal: (value: string) => string,
): string {
  if (bytes < MEGABYTE) {
    return translate.instant('form.file.kb', { count: Math.max(1, Math.ceil(bytes / 1024)) });
  }
  // float: a size in words, rounded to a tenth and never summed or stored.
  const tenths = Math.round((bytes / MEGABYTE) * 10) / 10;
  return translate.instant('form.file.mb', {
    count: Number.isInteger(tenths) ? tenths : decimal(String(tenths)),
  });
}
