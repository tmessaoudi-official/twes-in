// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { provideRouter, Router, withComponentInputBinding } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { EstablishmentsFacade } from '../company/establishments-facade';
import type { EstablishmentRow } from '../company/company-types';
import { FormatFacade } from '../shared/i18n/format-facade';
import { LiveChanges } from '../shared/realtime/live-changes';
import { SESSION_KINDS } from '../shared/session/session-kinds';
import { StepUp } from '../shared/step-up/step-up';
import { provideQuietFeedback } from '../shared/testing/feedback';
import { figuresIn } from '../shared/testing/format';
import { ReportDocumentsDialog } from './report-documents-dialog';
import { ReportPage } from './report-page';
import { ReportsFacade, type ReportState } from './reports-facade';
import type { ReportEntry, ReportQuery, ReportResult } from './reports-types';
import type { ReadFailure } from '../shared/errors/unknown-refusal';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      import: { rejections: { on_or_after: 'Fin le {{day}} au plus tôt.' } },
      feedback: { unknown_refusal: 'Refusé (code : {{code}}).' },
      reports: {
        total: 'Total',
        previous: 'Période comparée',
        unnamed: 'Non renseigné',
        empty: 'Rien sur cette période.',
        period: {
          this_month: 'Ce mois-ci',
          last_month: 'Le mois dernier',
          invalid: 'Choisissez deux jours dans l’ordre.',
        },
        errors: { gone: 'Pas pour vous.', refused: 'Refusé.', unavailable: 'Réessayez.' },
        columns: {
          category: 'Catégorie',
          gross: 'TTC',
          expenses: 'Dépenses',
          late: '{{from}} à {{to}} jours',
        },
        items: { 'expenses-by-category': { title: 'Dépenses par catégorie' } },
      },
    });
  }
}

const BY_CATEGORY: ReportEntry = {
  key: 'expenses-by-category',
  byEstablishment: false,
  periodic: true,
  columns: [],
  options: [],
};
const DEAD_STOCK: ReportEntry = {
  key: 'dead-stock',
  byEstablishment: true,
  periodic: false,
  columns: [],
  options: [],
};
const BY_PRODUCT: ReportEntry = {
  key: 'sales-by-product',
  byEstablishment: true,
  periodic: true,
  columns: [],
  options: [
    { name: 'netBeforeDiscount', choices: ['hidden', 'shown'] },
    { name: 'mergedProducts', choices: ['kept', 'apart'] },
  ],
};

const SEPTEMBER: ReportResult = {
  key: 'expenses-by-category',
  from: '2026-09-01',
  to: '2026-09-30',
  comparisonFrom: '2026-08-01',
  comparisonTo: '2026-08-31',
  columns: [
    { key: 'category', kind: 'label', params: {} },
    { key: 'gross', kind: 'amount', params: {} },
    { key: 'expenses', kind: 'count', params: {} },
  ],
  rows: [
    {
      key: 'energy',
      cells: { category: 'Énergie', gross: '169.000', expenses: 2 },
      previous: { category: 'Énergie', gross: '40.000', expenses: 1 },
      drill: {
        list: 'expenses',
        filters: { category: 'energy', status: ['recorded', 'paid'] },
        compared: false,
      },
    },
    {
      key: 'none',
      cells: { category: null, gross: '10.000', expenses: 1 },
      previous: null,
      drill: { list: null, filters: {}, compared: false },
    },
  ],
  totals: { gross: '179.000', expenses: 3 },
  previousTotals: { gross: '40.000', expenses: 1 },
};

const ESTABLISHMENTS = [
  { id: 'e1', code: '000', name: 'Boutique' },
  { id: 'e2', code: '001', name: 'Dépôt' },
] as EstablishmentRow[];

// Each report with its period, its comparison and its establishment, every row
// opening the documents behind its figures.
describe('ReportPage', () => {
  const catalogue = signal<readonly ReportEntry[] | null>(null);
  const report = signal<ReportState>({ status: 'loading' });
  const establishments = signal<readonly EstablishmentRow[]>([]);
  const establishmentsError = signal<string | null>(null);
  const loadEstablishments = vi.fn(async () => undefined);
  const catalogueFailed = signal<ReadFailure | null>(null);
  const facade = {
    catalogue: catalogue.asReadonly(),
    catalogueFailed: catalogueFailed.asReadonly(),
    report: report.asReadonly(),
    loadCatalogue: vi.fn(),
    loadReport: vi.fn(),
    forgetReport: vi.fn(),
    exportAddress: vi.fn(),
  };
  const live = { reloadOn: vi.fn(), onReconnected: vi.fn() };
  const dialog = { open: vi.fn() };

  async function open(url: string): Promise<{ harness: RouterTestingHarness; el: HTMLElement }> {
    TestBed.configureTestingModule({
      providers: [
        provideRouter(
          [{ path: 'reports/:key', component: ReportPage }],
          withComponentInputBinding(),
        ),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        // What the export button needs to be drawn: it fetches nothing until a format is picked.
        provideHttpClient(),
        provideHttpClientTesting(),
        provideQuietFeedback(),
        { provide: StepUp, useValue: { request: vi.fn() } },
        { provide: ReportsFacade, useValue: facade },
        {
          provide: EstablishmentsFacade,
          useValue: {
            establishments: establishments.asReadonly(),
            loadEstablishments,
            error: establishmentsError.asReadonly(),
            readFailed: () => establishmentsError() !== null,
          },
        },
        { provide: LiveChanges, useValue: live },
        { provide: MatDialog, useValue: dialog },
        {
          provide: AuthFacade,
          useValue: { me: () => ({ company: { id: 'k1', timezone: 'Africa/Tunis' } }) },
        },
        {
          provide: FormatFacade,
          useValue: {
            ...figuresIn(),
            amount: (v: string) => v,
            day: (v: string) => v,
            locale: () => 'fr',
            dateFormat: () => 'auto',
          },
        },
      ],
    });
    const harness = await RouterTestingHarness.create();
    await harness.navigateByUrl(url);
    harness.detectChanges();
    await harness.fixture.whenStable();
    harness.detectChanges();
    return { harness, el: harness.routeNativeElement as HTMLElement };
  }

  /** The question the report was last asked. */
  const lastAsked = (): ReportQuery => facade.loadReport.mock.calls.at(-1)![2] as ReportQuery;
  const cells = (row: Element | null) =>
    Array.from(row?.querySelectorAll('th, td') ?? []).map((cell) =>
      cell.textContent?.replace(/\s+/g, ' ').trim(),
    );

  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] });
    // Half past midnight on 1 October in Tunis, still September in UTC: the company's month is October.
    vi.setSystemTime(new Date('2026-09-30T23:30:00Z'));
    catalogue.set([BY_CATEGORY, DEAD_STOCK, BY_PRODUCT]);
    catalogueFailed.set(null);
    report.set({ status: 'ready', result: SEPTEMBER });
    establishments.set([]);
    establishmentsError.set(null);
    for (const mock of [
      facade.loadCatalogue,
      facade.loadReport,
      facade.forgetReport,
      live.reloadOn,
      dialog.open,
    ])
      mock.mockReset();
    facade.loadCatalogue.mockResolvedValue(undefined);
    facade.loadReport.mockResolvedValue(undefined);
    facade.exportAddress.mockImplementation(
      (_c: string, key: string, _q: ReportQuery, format: string) =>
        `/exports/reports.${format}?report=${key}`,
    );
  });

  afterEach(() => {
    vi.useRealTimers();
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  it('offers to read the report again when it could not be read', async () => {
    report.set({ status: 'unavailable', failure: 'network' });
    const { el, harness } = await open('/reports/expenses-by-category');
    expect(el.querySelector('[data-testid="report-unavailable"]')).not.toBeNull();
    const asked = facade.loadReport.mock.calls.length;

    el.querySelector<HTMLElement>('[data-testid="report-retry"]')?.click();
    await harness.fixture.whenStable();

    expect(facade.loadReport).toHaveBeenCalledTimes(asked + 1);
    expect(lastAsked().from).toBe('2026-10-01');
  });

  it('says an answer it has no words for by its code, never as the connection', async () => {
    report.set({ status: 'unavailable', failure: { unknown: '500' } });
    const { el } = await open('/reports/expenses-by-category');
    const said = el.querySelector('[data-testid="report-unavailable"]')?.textContent ?? '';
    expect(said).toContain('Refusé (code : 500).');
    expect(said).not.toContain('Réessayez.');
  });

  it('offers to read the catalogue again when it could not be read', async () => {
    catalogue.set(null);
    catalogueFailed.set({ unknown: 'quota_spent' });
    const { el, harness } = await open('/reports/expenses-by-category');
    expect(el.querySelector('[data-testid="report-catalogue-failed"]')?.textContent).toContain(
      'code : quota_spent',
    );
    const asked = facade.loadCatalogue.mock.calls.length;

    el.querySelector<HTMLElement>('[data-testid="report-catalogue-retry"]')?.click();
    await harness.fixture.whenStable();

    expect(facade.loadCatalogue).toHaveBeenCalledTimes(asked + 1);
  });

  it('opens on the company’s month against the month before, and writes that in the address', async () => {
    const { harness } = await open('/reports/expenses-by-category');

    expect(facade.forgetReport).toHaveBeenCalled();
    expect(facade.loadReport).toHaveBeenCalledWith('k1', 'expenses-by-category', {
      from: '2026-10-01',
      to: '2026-10-31',
      compare: 'previous',
      establishment: null,
    });
    await harness.fixture.whenStable();
    expect(TestBed.inject(Router).url).toBe(
      '/reports/expenses-by-category?from=2026-10-01&to=2026-10-31&compare=previous',
    );
  });

  it('reads the period and the comparison the address names, as a report come back to from a list', async () => {
    await open('/reports/expenses-by-category?from=2026-09-01&to=2026-09-30&compare=year');

    expect(lastAsked()).toEqual({
      from: '2026-09-01',
      to: '2026-09-30',
      compare: 'year',
      establishment: null,
    });
  });

  it('draws each row and the totals, the period compared under every counted figure and never under a name', async () => {
    const { el } = await open('/reports/expenses-by-category');

    expect(cells(el.querySelector('thead tr'))).toEqual(['Catégorie', 'TTC', 'Dépenses']);
    expect(cells(el.querySelector('[data-row="energy"]'))).toEqual([
      'Énergie',
      '169.000 Période comparée 40.000',
      '2 Période comparée 1',
    ]);
    // A row the compared period did not have says it had none under its figures, never a zero.
    expect(cells(el.querySelector('[data-row="none"]'))).toEqual([
      'Non renseigné',
      '10.000 Période comparée —',
      '1 Période comparée —',
    ]);
    expect(cells(el.querySelector('[data-testid="report-totals"]'))).toEqual([
      'Total',
      '179.000 Période comparée 40.000',
      '3 Période comparée 1',
    ]);
  });

  it('writes a rate as the reader reads a percentage, its zeros and its point left to the API', async () => {
    report.set({
      status: 'ready',
      result: {
        ...SEPTEMBER,
        columns: [
          { key: 'tax', kind: 'label', params: {} },
          { key: 'rate', kind: 'rate', params: {} },
          { key: 'vat', kind: 'amount', params: {} },
        ],
        rows: [
          {
            key: 'TVA@5.500',
            cells: { tax: 'TVA', rate: '5.500', vat: '11.000' },
            previous: null,
            drill: { list: null, filters: {}, compared: false },
          },
        ],
      },
    });
    const { el } = await open('/reports/expenses-by-category');

    expect(cells(el.querySelector('[data-row="TVA@5.500"]'))[1]).toBe('5,5 %');
  });

  it('says « — » for a figure the period on screen had none of, so the period compared never reads as this one', async () => {
    report.set({
      status: 'ready',
      result: {
        ...SEPTEMBER,
        rows: [
          {
            key: 'rent',
            cells: { category: 'Loyer', gross: null, expenses: null },
            previous: { category: 'Loyer', gross: '300.000', expenses: 1 },
            drill: { list: null, filters: {}, compared: true },
          },
        ],
      },
    });
    const { el } = await open('/reports/expenses-by-category');

    expect(cells(el.querySelector('[data-row="rent"]'))).toEqual([
      'Loyer',
      '— Période comparée 300.000',
      '— Période comparée 1',
    ]);
  });

  it('opens the documents of a row only the period compared had under that period', async () => {
    report.set({
      status: 'ready',
      result: {
        ...SEPTEMBER,
        rows: [
          {
            key: 'rent',
            cells: { category: 'Loyer', gross: null, expenses: null },
            previous: { category: 'Loyer', gross: '300.000', expenses: 1 },
            drill: { list: null, filters: {}, compared: true },
          },
        ],
      },
    });
    const { el } = await open(
      '/reports/expenses-by-category?from=2026-09-01&to=2026-09-30&compare=previous',
    );

    (el.querySelector('[data-testid="report-documents-rent"]') as HTMLButtonElement).click();

    expect(dialog.open.mock.calls[0]![1].data).toMatchObject({
      row: 'rent',
      label: 'Loyer',
      query: { from: '2026-08-01', to: '2026-08-31' },
    });
  });

  it('opens a row in its list, narrowed by the list’s own filters', async () => {
    const { el } = await open('/reports/expenses-by-category');

    const link = el.querySelector('[data-testid="report-drill-energy"]') as HTMLAnchorElement;
    expect(decodeURIComponent(link.getAttribute('href')!)).toBe(
      '/expenses?category=energy&status=recorded,paid',
    );
  });

  it('opens the documents of a row no list can show, under the period on screen', async () => {
    const { el } = await open(
      '/reports/expenses-by-category?from=2026-09-01&to=2026-09-30&compare=none',
    );

    (el.querySelector('[data-testid="report-documents-none"]') as HTMLButtonElement).click();

    const [component, config] = dialog.open.mock.calls[0]!;
    expect(component).toBe(ReportDocumentsDialog);
    expect(config.data).toEqual({
      companyId: 'k1',
      key: 'expenses-by-category',
      query: { from: '2026-09-01', to: '2026-09-30', compare: 'none', establishment: null },
      row: 'none',
      label: 'Non renseigné',
      periodic: true,
    });
  });

  it('asks the report again for a preset picked, the comparison kept', async () => {
    const { harness } = await open('/reports/expenses-by-category');
    const page = harness.routeDebugElement!.componentInstance as {
      pickPreset(preset: string): void;
    };

    page.pickPreset('last_month');
    harness.detectChanges();
    await harness.fixture.whenStable();

    expect(lastAsked()).toEqual({
      from: '2026-09-01',
      to: '2026-09-30',
      compare: 'previous',
      establishment: null,
    });
  });

  // October is on screen, and the period wanted is wholly after it: the first day typed is out of order until the second is.
  it('asks for a later period typed day by day, and says what is wrong in between', async () => {
    const { harness, el } = await open('/reports/expenses-by-category');
    const page = harness.routeDebugElement!.componentInstance as {
      pickPreset(preset: string): void;
    };
    const settle = async () => {
      harness.detectChanges();
      await harness.fixture.whenStable();
      harness.detectChanges();
    };
    const typed = async (id: string, day: string) => {
      const input = el.querySelector<HTMLInputElement>(`[data-testid="${id}"]`)!;
      input.value = day;
      input.dispatchEvent(new Event('input'));
      input.dispatchEvent(new Event('blur'));
      await settle();
    };
    page.pickPreset('custom');
    await settle();
    const before = facade.loadReport.mock.calls.length;

    await typed('report-from', '01/01/2027');
    expect(facade.loadReport.mock.calls.length).toBe(before);
    const refused = el.querySelector('[data-testid="report-period-error"]');
    expect(refused?.textContent.trim()).toBe('Choisissez deux jours dans l’ordre.');
    expect(refused?.getAttribute('role')).toBe('alert');
    for (const day of ['report-from', 'report-to'])
      expect(
        el.querySelector(`[data-testid="${day}"]`)?.getAttribute('aria-describedby')?.split(' '),
        day,
      ).toContain(refused!.id);
    // The figures on screen are not the period typed, so no file of them is offered under it.
    expect(el.querySelector('[data-testid="report-export"]')).toBeNull();

    // No day at all: nothing is asked, and the field says so rather than keep it to itself.
    await typed('report-to', '31/02/2027');
    expect(facade.loadReport.mock.calls.length).toBe(before);
    expect(el.querySelector('[data-testid="report-to-error"]')).not.toBeNull();
    expect(el.querySelector('[data-testid="report-from-error"]')).toBeNull();

    await typed('report-to', '31/01/2027');
    expect(el.querySelector('[data-testid="report-to-error"]')).toBeNull();
    expect(lastAsked()).toMatchObject({ from: '2027-01-01', to: '2027-01-31' });
    expect(el.querySelector('[data-testid="report-period-error"]')).toBeNull();
    expect(el.querySelector('[data-testid="report-export"]')).not.toBeNull();
  });

  it('offers each option the report takes, reads it from the address and asks the report again on a pick', async () => {
    const { harness, el } = await open('/reports/sales-by-product?mergedProducts=apart');

    expect(lastAsked().options).toEqual({ mergedProducts: 'apart' });
    expect(el.querySelector('[data-testid="report-option-mergedProducts"]')).not.toBeNull();
    expect(el.querySelector('[data-testid="report-option-netBeforeDiscount"]')).not.toBeNull();
    const page = harness.routeDebugElement!.componentInstance as {
      pickOption(name: string, choice: string): void;
    };

    page.pickOption('netBeforeDiscount', 'shown');
    harness.detectChanges();
    await harness.fixture.whenStable();
    expect(lastAsked().options).toEqual({ mergedProducts: 'apart', netBeforeDiscount: 'shown' });

    // Back at its default, an option is no longer asked, nor written in the address.
    page.pickOption('mergedProducts', 'kept');
    harness.detectChanges();
    await harness.fixture.whenStable();
    expect(lastAsked().options).toEqual({ netBeforeDiscount: 'shown' });
    expect(TestBed.inject(Router).url).not.toContain('mergedProducts');
  });

  it('offers no option to a report that takes none', async () => {
    const { el } = await open('/reports/expenses-by-category?mergedProducts=apart');

    expect(lastAsked().options).toBeUndefined();
    expect(el.querySelector('[data-testid^="report-option-"]')).toBeNull();
  });

  it('says so when the catalogue does not offer the report, and asks nothing', async () => {
    const { el } = await open('/reports/takings');

    expect(el.querySelector('[data-testid="report-gone"]')?.textContent).toContain(
      'Pas pour vous.',
    );
    expect(facade.loadReport).not.toHaveBeenCalled();
  });

  it('asks a report of today no period and no comparison, and offers the establishments only where there are several', async () => {
    report.set({ status: 'loading' });
    const { el } = await open('/reports/dead-stock?from=2026-09-01&to=2026-09-30&compare=year');

    expect(lastAsked()).toEqual({ from: null, to: null, compare: 'none', establishment: null });
    expect(el.querySelector('[data-testid="report-preset"]')).toBeNull();
    expect(el.querySelector('[data-testid="report-compare"]')).toBeNull();
    expect(el.querySelector('[data-testid="report-establishment"]')).toBeNull();
  });

  it('offers the establishments of a company that has several, for a report that can be narrowed', async () => {
    establishments.set(ESTABLISHMENTS);
    const { el } = await open('/reports/dead-stock?establishment=e2');

    expect(el.querySelector('[data-testid="report-establishment"]')).not.toBeNull();
    expect(lastAsked().establishment).toBe('e2');
  });

  it('says the establishments could not be read on a report that can be narrowed to one, with a way to read them again', async () => {
    establishmentsError.set('network');
    const { el } = await open('/reports/dead-stock');

    expect(el.querySelector('[data-testid="report-establishments-unread"]')).not.toBeNull();
    const reads = loadEstablishments.mock.calls.length;
    el.querySelector<HTMLElement>('[data-testid="report-establishments-retry"]')!.click();
    expect(loadEstablishments.mock.calls.length).toBe(reads + 1);
  });

  it('says a question the API refused', async () => {
    report.set({ status: 'refused', refusal: null });
    const { el } = await open('/reports/expenses-by-category');

    expect(el.querySelector('[data-testid="report-refused"]')?.textContent).toContain('Refusé.');
    expect(el.querySelector('[data-testid="report-table"]')).toBeNull();
  });

  it('says a refused period in its reason’s words', async () => {
    report.set({
      status: 'refused',
      refusal: { field: 'to', reason: 'on_or_after', params: { day: '2026-09-30' } },
    });
    const { el } = await open('/reports/expenses-by-category');

    expect(el.querySelector('[data-testid="report-refused"]')?.textContent?.trim()).toBe(
      'Fin le 2026-09-30 au plus tôt.',
    );
  });

  it('reads the report again when what it counts changes', async () => {
    await open('/reports/expenses-by-category');

    const [kinds, reload] = live.reloadOn.mock.calls[0]!;
    expect(kinds).toEqual(
      expect.arrayContaining(['invoice', 'payment', 'stock', 'expense', 'module']),
    );
    // The catalogue beside it is filtered by the reader's role: their membership changed moves it too.
    expect(kinds).toEqual(expect.arrayContaining([...SESSION_KINDS]));
    // The establishments it can be narrowed to are offered beside it.
    expect(kinds).toContain('establishment');
    const before = facade.loadReport.mock.calls.length;
    const offered = loadEstablishments.mock.calls.length;
    await reload();
    expect(facade.loadReport.mock.calls.length).toBe(before + 1);
    expect(loadEstablishments.mock.calls.length).toBe(offered + 1);
  });

  it('hands the file over under the period on screen', async () => {
    const { harness, el } = await open(
      '/reports/expenses-by-category?from=2026-09-01&to=2026-09-30&compare=none',
    );

    (el.querySelector('[data-testid="report-export"]') as HTMLButtonElement).click();
    harness.detectChanges();

    const entry = document.body.querySelector('[data-testid="report-export-xlsx"]');
    expect(entry?.getAttribute('data-address')).toBe(
      '/exports/reports.xlsx?report=expenses-by-category',
    );
    expect(facade.exportAddress).toHaveBeenCalledWith(
      'k1',
      'expenses-by-category',
      { from: '2026-09-01', to: '2026-09-30', compare: 'none', establishment: null },
      'xlsx',
    );
  });
});
