// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { ClosingApi, ClosingRefused } from './closing-api';
import { saidAlready } from '../../shared/errors/said-already';
import { TextsParts } from '../../shared/i18n/texts-part';

describe('ClosingApi', () => {
  let api: ClosingApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: TextsParts, useValue: { open: vi.fn(() => Promise.resolve()) } },
      ],
    });
    api = TestBed.inject(ClosingApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('reads nothing closed as null, and closes through the day sent', async () => {
    const read = api.read('c/1');
    http.expectOne('/api/companies/c%2F1/closing').flush({ writable: true });
    expect(await read).toEqual({ closedThrough: null, writable: true });

    const closed = api.closeThrough('c1', '2026-09-30');
    const request = http.expectOne('/api/companies/c1/closing');
    expect([request.request.method, request.request.body]).toEqual([
      'PUT',
      { closedThrough: '2026-09-30' },
    ]);
    request.flush({ closedThrough: '2026-09-30', writable: true });
    expect(await closed).toEqual({ closedThrough: '2026-09-30', writable: true });
  });

  it('says a refused day as invalid, with the rule it broke and its day for the page to say', async () => {
    const closed = api.closeThrough('c1', '2026-08-31');
    http.expectOne('/api/companies/c1/closing').flush(
      {
        violations: [
          {
            propertyPath: 'closedThrough',
            message:
              'The books are closed through 2026-09-30, and a closed period never opens again.',
            payload: { reason: 'on_or_after', params: { day: '2026-09-30' } },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable' },
    );

    await expect(closed).rejects.toEqual(
      new ClosingRefused('invalid', [
        { field: 'closedThrough', reason: 'on_or_after', params: { day: '2026-09-30' } },
      ]),
    );
  });

  it("keeps the demo's answer under its refusal, which the page leaves to the toast", async () => {
    const closed = api.closeThrough('c1', '2026-08-31');
    http
      .expectOne('/api/companies/c1/closing')
      .flush({ error: 'demo_refused' }, { status: 403, statusText: 'Forbidden' });

    await expect(closed).rejects.toSatisfy(
      (error) => error instanceof ClosingRefused && saidAlready(error),
    );
  });
});
