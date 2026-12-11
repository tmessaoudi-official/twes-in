// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { IDS_PER_QUESTION, idQuestions, pickRows } from './pick-api';

/**
 * A lookup by id answers every record a document names: the API refuses more ids than one question may name, so a
 * longer list is asked in several questions, one after the other, its rows kept in order.
 */
describe('pickRows', () => {
  let http: HttpTestingController;
  let client: HttpClient;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });
    http = TestBed.inject(HttpTestingController);
    client = TestBed.inject(HttpClient);
  });

  afterEach(() => http.verify());

  it('splits ids into questions of IDS_PER_QUESTION, in order', () => {
    const ids = Array.from({ length: 2 * IDS_PER_QUESTION + 1 }, (_, at) => `p${at}`);

    expect(idQuestions(ids).map((question) => question.length)).toEqual([
      IDS_PER_QUESTION,
      IDS_PER_QUESTION,
      1,
    ]);
    expect(idQuestions(ids).flat()).toEqual(ids);
    expect(idQuestions([])).toEqual([]);
  });

  it('asks a long list in several questions and answers every row', async () => {
    const ids = Array.from({ length: IDS_PER_QUESTION + 1 }, (_, at) => `p${at}`);
    const rows = pickRows<{ id: string }>(client, '/api/x/options/products', { ids });

    for (const question of idQuestions(ids)) {
      const request = await vi.waitFor(() =>
        http.expectOne((each) => each.url === '/api/x/options/products'),
      );
      expect(request.request.params.getAll('ids[]')).toEqual(question);
      request.flush(question.map((id) => ({ id })));
    }

    expect((await rows).map((row) => row.id)).toEqual(ids);
  });

  it('asks words in one question', async () => {
    const rows = pickRows<{ id: string }>(client, '/api/x/options/products', { words: ' vis ' });

    const request = http.expectOne((each) => each.url === '/api/x/options/products');
    expect(request.request.params.get('q')).toBe('vis');
    request.flush([{ id: 'p1' }]);

    expect(await rows).toEqual([{ id: 'p1' }]);
  });
});
