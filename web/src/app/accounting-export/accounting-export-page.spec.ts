// SPDX-License-Identifier: AGPL-3.0-or-later

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { FileSaver } from '../shared/files/save-file';
import { todayIn } from '../shared/i18n/format';
import { ExportApi } from '../shared/list/export-api';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { StepUp } from '../shared/step-up/step-up';
import { provideQuietFeedback } from '../shared/testing/feedback';
import { AccountingExportPage } from './accounting-export-page';
import { lastMonth } from './accounting-files';
import { exportEntry } from '../shared/testing/list-export';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({});
  }
}

describe('AccountingExportPage', () => {
  let fixture: ComponentFixture<AccountingExportPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  function setDay(testId: string, day: string): void {
    const input = q(testId) as HTMLInputElement;
    input.value = day;
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  }

  beforeEach(() => {
    TestBed.configureTestingModule({
      imports: [AccountingExportPage],
      providers: [
        ...provideQuietFeedback(),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        // An accounting file is a list's file: the worker makes it, then it is fetched from the address the request named.
        {
          provide: ExportApi,
          useValue: {
            listFile: () => true,
            made: vi.fn(async () => ({ made: '/api/companies/c1/export-jobs/j1/file' })),
            file: vi.fn(),
          },
        },
        { provide: StepUp, useValue: { request: vi.fn() } },
        { provide: FileSaver, useValue: { save: vi.fn() } },
        {
          provide: AuthFacade,
          useValue: {
            me: () => ({ user: { id: 'u1' }, company: { id: 'c1', timezone: 'Africa/Tunis' } }),
          },
        },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
    fixture = TestBed.createComponent(AccountingExportPage);
    fixture.detectChanges();
  });

  it('offers the four files of last month, each as CSV and Excel', () => {
    const { from, to } = lastMonth(todayIn('Africa/Tunis'));

    // Shown as the company writes a day, day first, while the addresses keep the API's ISO day.
    const shown = (day: string) => day.split('-').reverse().join('/');
    expect((q('accounting-export-from') as HTMLInputElement).value).toBe(shown(from));
    expect((q('accounting-export-to') as HTMLInputElement).value).toBe(shown(to));
    for (const file of ['sales-journal', 'purchases-journal', 'payments-journal', 'vat-summary']) {
      expect(q(`accounting-file-${file}`)).not.toBeNull();
      expect(exportEntry(fixture, `accounting-export-${file}`, 'csv')?.dataset['address']).toBe(
        `/api/companies/c1/exports/${file}.csv?from=${from}&to=${to}`,
      );
      expect(exportEntry(fixture, `accounting-export-${file}`, 'xlsx')?.dataset['address']).toBe(
        `/api/companies/c1/exports/${file}.xlsx?from=${from}&to=${to}`,
      );
    }
  });

  it('takes the period written', () => {
    setDay('accounting-export-from', '2026-01-01');
    setDay('accounting-export-to', '2026-03-31');

    expect(exportEntry(fixture, 'accounting-export-vat-summary', 'csv')?.dataset['address']).toBe(
      '/api/companies/c1/exports/vat-summary.csv?from=2026-01-01&to=2026-03-31',
    );
  });

  // One canon for a file asked for a period: named after it, as a report's is, so one quarter's file never overwrites another's.
  it.each([
    ['2026-01-01', '2026-03-31', 'xlsx', 'vat-summary_2026-01-01_2026-03-31.xlsx'],
    ['2026-02-14', '2026-02-14', 'csv', 'vat-summary_2026-02-14.csv'],
  ] as const)('saves the file of %s to %s under its period', async (from, to, format, name) => {
    const file = new Blob(['the file']);
    vi.mocked(TestBed.inject(ExportApi).file).mockResolvedValue(file);
    setDay('accounting-export-from', from);
    setDay('accounting-export-to', to);

    exportEntry(fixture, 'accounting-export-vat-summary', format)!.click();

    await vi.waitFor(() => expect(TestBed.inject(FileSaver).save).toHaveBeenCalledWith(file, name));
    expect(TestBed.inject(ExportApi).made).toHaveBeenCalledWith(
      `/api/companies/c1/exports/vat-summary.${format}?from=${from}&to=${to}`,
    );
    expect(TestBed.inject(ExportApi).file).toHaveBeenCalledWith(
      '/api/companies/c1/export-jobs/j1/file',
    );
  });

  it('offers no file for days out of order and says why, and leaves how far apart to the API', () => {
    setDay('accounting-export-from', '2026-09-30');
    setDay('accounting-export-to', '2026-09-01');

    expect(exportEntry(fixture, 'accounting-export-sales-journal', 'csv')).toBeNull();
    expect(q('accounting-export-period-error')).not.toBeNull();
    // Said of both days, so read with either.
    TestBed.tick();
    for (const day of ['accounting-export-from', 'accounting-export-to'])
      expect(q(day)?.getAttribute('aria-describedby')?.split(' '), day).toContain(
        q('accounting-export-period-error')!.id,
      );

    setDay('accounting-export-from', '2024-01-01');
    setDay('accounting-export-to', '2026-01-01');

    expect(exportEntry(fixture, 'accounting-export-sales-journal', 'csv')).not.toBeNull();
    expect(q('accounting-export-period-error')).toBeNull();
  });
});
