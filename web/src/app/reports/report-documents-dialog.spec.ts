// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { type ComponentFixture, TestBed } from '@angular/core/testing';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { FormatFacade } from '../shared/i18n/format-facade';
import { ReportDocumentsDialog, type ReportDocumentsData } from './report-documents-dialog';
import { ReportsFacade } from './reports-facade';
import type { ReportDocuments } from './reports-types';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      reports: {
        documents: {
          title: 'Documents : {{row}}',
          none: 'Aucun document.',
          more: 'Les premiers seulement.',
          more_period: 'Les premiers ; une période plus courte.',
          failed: 'Illisibles.',
          kinds: { expense: 'Dépense' },
        },
      },
    });
  }
}

const DATA: ReportDocumentsData = {
  companyId: 'k1',
  key: 'expenses-by-supplier',
  query: { from: '2026-09-01', to: '2026-09-30', compare: 'none', establishment: null },
  row: 'payee:abc',
  label: 'Société X',
  periodic: true,
};

describe('ReportDocumentsDialog', () => {
  const documents = vi.fn<() => Promise<ReportDocuments>>();
  const close = vi.fn();

  let fixture: ComponentFixture<ReportDocumentsDialog>;

  async function open(data: ReportDocumentsData = DATA): Promise<HTMLElement> {
    TestBed.configureTestingModule({
      imports: [ReportDocumentsDialog],
      providers: [
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MAT_DIALOG_DATA, useValue: data },
        { provide: MatDialogRef, useValue: { close } },
        { provide: ReportsFacade, useValue: { documents } },
        {
          provide: FormatFacade,
          useValue: { amount: (v: string) => v, day: (v: string) => v },
        },
      ],
    });
    fixture = TestBed.createComponent(ReportDocumentsDialog);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  beforeEach(() => {
    documents.mockReset();
    close.mockReset();
  });

  it('lists the row’s documents, each on its own page, a draft by its kind, and says when there are more', async () => {
    documents.mockResolvedValue({
      documents: [
        {
          kind: 'expense',
          id: 'x1',
          number: 'DEP-1',
          party: 'Société X',
          day: '2026-09-12',
          amount: '20.000',
        },
        {
          kind: 'expense',
          id: 'x2',
          number: null,
          party: 'société x',
          day: '2026-09-15',
          amount: '30.000',
        },
      ],
      more: true,
    });
    const el = await open();

    expect(documents).toHaveBeenCalledWith('k1', 'expenses-by-supplier', DATA.query, 'payee:abc');
    expect(el.querySelector('[data-testid="report-documents-title"]')?.textContent).toContain(
      'Documents : Société X',
    );
    const rows = [...el.querySelectorAll('[data-testid="report-document"]')];
    expect(rows.map((row) => row.querySelector('a')?.textContent?.trim())).toEqual([
      'DEP-1',
      'Dépense',
    ]);
    expect(rows.map((row) => row.querySelector('a')?.getAttribute('href'))).toEqual([
      '/expenses/x1',
      '/expenses/x2',
    ]);
    expect(el.querySelector('[data-testid="report-documents-more"]')?.textContent).toContain(
      'Les premiers ; une période plus courte.',
    );
  });

  // The export holds the report's rows, never their documents: only a shorter period shows the others.
  it('offers no shorter period for a report of today, which has none', async () => {
    documents.mockResolvedValue({
      documents: [
        {
          kind: 'invoice',
          id: 'i1',
          number: 'F-1',
          party: 'X',
          day: '2026-09-12',
          amount: '1.000',
        },
      ],
      more: true,
    });
    const el = await open({ ...DATA, periodic: false });
    expect(el.querySelector('[data-testid="report-documents-more"]')?.textContent?.trim()).toBe(
      'Les premiers seulement.',
    );
  });

  it('says when there is no document, and when they cannot be read', async () => {
    documents.mockResolvedValueOnce({ documents: [], more: false });
    let el = await open();
    expect(el.querySelector('[data-testid="report-documents-none"]')?.textContent).toContain(
      'Aucun document.',
    );

    TestBed.resetTestingModule();
    documents.mockRejectedValueOnce(
      new HttpErrorResponse({ status: 403, error: { error: 'quota_spent' } }),
    );
    el = await open();
    const said = el.querySelector('[data-testid="report-documents-failed"]')?.textContent;
    expect(said).toContain('Illisibles.');
    expect(said).toContain('feedback.unknown_refusal');
  });

  it('offers to read the documents again when they could not be read', async () => {
    documents.mockRejectedValueOnce(new HttpErrorResponse({ status: 0 }));
    documents.mockResolvedValueOnce({ documents: [], more: false });
    const el = await open();
    const asked = documents.mock.calls.length;

    el.querySelector<HTMLElement>('[data-testid="report-documents-retry"]')?.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(documents.mock.calls.length).toBe(asked + 1);
    expect(el.querySelector('[data-testid="report-documents-failed"]')).toBeNull();
    expect(el.querySelector('[data-testid="report-documents-none"]')).not.toBeNull();
  });
});
