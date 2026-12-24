// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { SessionLeft } from '../shared/session/session-left';
import { FORM_REFUSAL_TEXTS } from '../shared/form/form-refusal-texts';
import { TextsParts } from '../shared/i18n/texts-part';
import { ReportsApi } from './reports-api';
import { ReportsFacade } from './reports-facade';
import { ReportGone, ReportRefused, type ReportQuery, type ReportResult } from './reports-types';

const QUERY: ReportQuery = {
  from: '2026-09-01',
  to: '2026-09-30',
  compare: 'none',
  establishment: null,
};

function result(key: string): ReportResult {
  return {
    key,
    from: '2026-09-01',
    to: '2026-09-30',
    comparisonFrom: null,
    comparisonTo: null,
    columns: [],
    rows: [],
    totals: {},
    previousTotals: null,
  };
}

describe('ReportsFacade', () => {
  let report: ReturnType<typeof vi.fn>;
  let catalogue: ReturnType<typeof vi.fn>;
  let facade: ReportsFacade;

  beforeEach(() => {
    report = vi.fn();
    catalogue = vi.fn();
    TestBed.configureTestingModule({
      providers: [
        { provide: ReportsApi, useValue: { report, catalogue } },
        { provide: TextsParts, useValue: { open: vi.fn(() => Promise.resolve()) } },
      ],
    });
    facade = TestBed.inject(ReportsFacade);
  });

  it('keeps the catalogue shown when a later read fails, and says it failed', async () => {
    catalogue.mockResolvedValueOnce([
      { key: 'takings', byEstablishment: true, periodic: true, columns: [], options: [] },
    ]);
    await facade.loadCatalogue('k1');
    catalogue.mockRejectedValueOnce(
      new HttpErrorResponse({ status: 403, error: { error: 'quota_spent' } }),
    );
    await facade.loadCatalogue('k1');

    expect(facade.catalogue()?.map((entry) => entry.key)).toEqual(['takings']);
    expect(facade.catalogueFailed()).toEqual({ unknown: 'quota_spent' });
  });

  it('tells a report that is not there from a question refused and from a failure', async () => {
    report.mockRejectedValueOnce(new ReportGone());
    await facade.loadReport('k1', 'takings', QUERY);
    expect(facade.report().status).toBe('gone');

    report.mockRejectedValueOnce(new ReportRefused());
    await facade.loadReport('k1', 'takings', QUERY);
    expect(facade.report()).toEqual({ status: 'refused', refusal: null });

    // The reason the API words is kept, its texts opened before the page says it.
    const refusal = { field: 'to', reason: 'on_or_after', params: { day: '2026-09-30' } };
    report.mockRejectedValueOnce(new ReportRefused([refusal]));
    await facade.loadReport('k1', 'takings', QUERY);
    expect(facade.report()).toEqual({ status: 'refused', refusal });
    expect(TestBed.inject(TextsParts).open).toHaveBeenCalledWith(FORM_REFUSAL_TEXTS);

    report.mockRejectedValueOnce(new HttpErrorResponse({ status: 0 }));
    await facade.loadReport('k1', 'takings', QUERY);
    expect(facade.report()).toEqual({ status: 'unavailable', failure: 'network' });

    // An answer the API gave is not the connection: the page names it by its code.
    report.mockRejectedValueOnce(new HttpErrorResponse({ status: 500 }));
    await facade.loadReport('k1', 'takings', QUERY);
    expect(facade.report()).toEqual({ status: 'unavailable', failure: { unknown: '500' } });
  });

  it('never shows an earlier question’s answer over a later one’s', async () => {
    let answerFirst: (value: ReportResult) => void = () => undefined;
    report.mockReturnValueOnce(new Promise<ReportResult>((resolve) => (answerFirst = resolve)));
    report.mockResolvedValueOnce(result('second'));
    const first = facade.loadReport('k1', 'takings', QUERY);
    await facade.loadReport('k1', 'takings', { ...QUERY, compare: 'year' });
    answerFirst(result('first'));
    await first;

    const shown = facade.report();
    expect(shown.status === 'ready' ? shown.result.key : null).toBe('second');
  });

  it('forgets the report shown, so the next opens on nothing of it', async () => {
    report.mockResolvedValueOnce(result('takings'));
    await facade.loadReport('k1', 'takings', QUERY);
    facade.forgetReport();
    expect(facade.report()).toEqual({ status: 'loading' });
  });

  it('keeps what it shows when an answer is dropped because the session moved', async () => {
    catalogue.mockRejectedValueOnce(new SessionLeft('/api/companies/k1/reports'));
    await facade.loadCatalogue('k1');
    expect(facade.catalogueFailed()).toBeNull();

    const before = facade.report();
    report.mockRejectedValueOnce(new SessionLeft('/api/companies/k1/reports/takings'));
    await facade.loadReport('k1', 'takings', QUERY);
    expect(facade.report()).toBe(before);
  });
});
