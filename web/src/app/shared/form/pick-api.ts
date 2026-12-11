// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpParams } from '@angular/common/http';
import { firstValueFrom } from 'rxjs';
import { typedText } from './typed-text';

/**
 * The HTTP edge of a picker's contract — named for the `*-api.ts` family because that is the only place HTTP may be
 * spoken here (eslint.config.js), and the picker's query is the same on every consumer.
 *
 * What a picker asks its API for: words to search by, or the ids of the records a document already names
 * (docs/SPEC.md § 7, 2026-09-17, ruling 3). The two are exclusive — given ids, the API ignores the words — and that
 * is why this is a union rather than two optional fields nobody could tell apart.
 */
export type PickAsked = { words: string } | { ids: readonly string[] };

/**
 * How many ids one question names. The API answers every id it is given and refuses more than its `lookup.ids` list
 * limit, which it never lets go below this (`ParameterListLimits::FLOORS`, held equal by `ListLimitTest`), so a longer
 * list is asked in several questions rather than refused or cut.
 */
export const IDS_PER_QUESTION = 100;

/** The ids, in questions of at most `IDS_PER_QUESTION`, in their order. */
export function idQuestions(ids: readonly string[]): string[][] {
  const questions: string[][] = [];
  for (let at = 0; at < ids.length; at += IDS_PER_QUESTION)
    questions.push(ids.slice(at, at + IDS_PER_QUESTION));
  return questions;
}

/** The query a picker sends. Asked on no words at all, it sends nothing, so the API answers its own first few. */
export function pickParams(asked: PickAsked): HttpParams {
  if ('ids' in asked) {
    let params = new HttpParams();
    for (const id of asked.ids) params = params.append('ids[]', id);
    return params;
  }
  const words = typedText(asked.words);
  return words === '' ? new HttpParams() : new HttpParams().set('q', words);
}

/**
 * What a picker's API answers: for words, one question; for ids, every record they name, asked in as many questions as
 * `IDS_PER_QUESTION` makes, one after the other.
 */
export async function pickRows<T>(http: HttpClient, url: string, asked: PickAsked): Promise<T[]> {
  if (!('ids' in asked)) return firstValueFrom(http.get<T[]>(url, { params: pickParams(asked) }));
  const rows: T[] = [];
  for (const ids of idQuestions(asked.ids)) {
    rows.push(...(await firstValueFrom(http.get<T[]>(url, { params: pickParams({ ids }) }))));
  }
  return rows;
}
