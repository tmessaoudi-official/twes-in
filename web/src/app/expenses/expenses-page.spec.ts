// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { provideQuietFeedback } from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import { ExpensesFacade } from './expenses-facade';
import { ExpensesPage } from './expenses-page';
import type { ListPickSource } from '../shared/list/list-types';
import type {
  ExpenseOptions,
  ExpenseRow,
  ExpensesError,
  ExpenseStatusCounts,
} from './expenses-types';
import { exportEntry } from '../shared/testing/list-export';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({ expenses: { statuses: { recorded: 'Comptabilisée' } } });
  }
}

const fuel: ExpenseRow = {
  id: 'e1',
  version: 1,
  status: 'recorded',
  date: '2026-09-10',
  reference: null,
  description: 'Gasoil',
  vendorId: 'v1',
  vendorName: 'Sotumag',
  payee: null,
  categoryId: 'k1',
  categoryName: 'Carburant',
  lines: [{ amountNet: '100.000', taxComponentIds: ['t1'], taxCodes: ['TVA19'] }],
  documentTaxComponentIds: [],
  printedTaxes: [],
  taxes: [
    {
      code: 'TVA19',
      kind: 'percentage_line',
      rate: '19.000',
      base: '100.000',
      workedOut: '19.000',
      amount: '19.000',
    },
  ],
  amountNet: '100.000',
  taxAmount: '19.000',
  fixedAmount: '0.000',
  amountGross: '119.000',
  currency: 'TND',
  dueDate: '2026-10-10',
  late: false,
  paymentMethod: null,
  paidOn: null,
  notes: null,
  withholdingRate: null,
  withholdingAmount: null,
  withholdingOperationCode: null,
  amountPaid: '0.000',
  suggestedWithholdingRate: null,
  attachmentCount: 1,
  amountToCheck: false,
};

describe('ExpensesPage', () => {
  const expenses = signal<readonly ExpenseRow[]>([fuel]);
  const options = signal<ExpenseOptions | null>(null);
  const statusCounts = signal<ExpenseStatusCounts | null>(null);
  const facade = {
    busy: signal(false).asReadonly(),
    expenses: expenses.asReadonly(),
    total: signal(1).asReadonly(),
    error: signal<ExpensesError | null>(null).asReadonly(),
    readFailed: signal(false).asReadonly(),
    readRefusedFilter: signal(false).asReadonly(),
    options: options.asReadonly(),
    statusCounts: statusCounts.asReadonly(),
    loadPage: vi.fn(),
    exportUrl: vi.fn(
      (companyId: string, _search: unknown, format: string) =>
        `/api/companies/${companyId}/exports/expenses.${format}`,
    ),
    loadOptions: vi.fn(),
    loadStatusCounts: vi.fn(),
    pickVendors: vi.fn(),
  };
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasPermission: vi.fn(),
    hasModule: vi.fn(),
  };
  let fixture: ComponentFixture<ExpensesPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function create(): Promise<void> {
    fixture = TestBed.createComponent(ExpensesPage);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(() => {
    facade.loadPage.mockReset().mockResolvedValue(undefined);
    facade.loadOptions.mockReset().mockResolvedValue(undefined);
    facade.loadStatusCounts.mockReset().mockResolvedValue(undefined);
    statusCounts.set(null);
    options.set(null);
    auth.hasPermission.mockReset().mockReturnValue(true);
    auth.hasModule.mockReset().mockReturnValue(true);
    TestBed.configureTestingModule({
      imports: [ExpensesPage],
      providers: [
        ...provideQuietFeedback(),
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: ExpensesFacade, useValue: facade },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
  });

  it("lists the company's expenses with their vendor, total and status, each opened by its identifier", async () => {
    await create();
    const row = q('expense-e1')?.textContent ?? '';
    expect(row).toContain('Gasoil');
    expect(row).toContain('Sotumag');
    // An amount in the company's own currency, bare, as the invoices list prints it (audit 2026-10-06, V-11).
    expect(row).not.toContain('TND');
    expect(row).toContain('Comptabilisée');
    expect(q('list-link-e1')?.getAttribute('href')).toBe('/expenses/e1');
    expect(q('expense-add')?.getAttribute('href')).toBe('/expenses/new');
  });

  it('offers « Récurrentes » as a tab only while the company has the recurring expenses', async () => {
    await create();
    expect(q('recurring-expenses-tab')?.getAttribute('href')).toBe('/expenses/recurring');

    fixture.destroy();
    auth.hasModule.mockImplementation((key: string) => key !== 'recurring_expenses');
    await create();
    expect(q('recurring-expenses-tab')).toBeNull();
    expect(q('expenses-tab')).not.toBeNull();
  });

  it('offers what the list shows as a CSV or an Excel file', async () => {
    await create();
    expect(exportEntry(fixture, 'expenses-export', 'csv')?.getAttribute('data-address')).toBe(
      '/api/companies/c1/exports/expenses.csv',
    );
    expect(exportEntry(fixture, 'expenses-export', 'xlsx')?.getAttribute('data-address')).toBe(
      '/api/companies/c1/exports/expenses.xlsx',
    );
  });

  it('asks the API for the page the list wants, rather than reading the whole ledger', async () => {
    await create();
    expect(facade.loadPage).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ page: 1, itemsPerPage: 25, q: '', status: [], vendorIds: [] }),
    );
  });

  // docs/SPEC.md § 7, 2026-09-26: each status chip says how many it would list, as the API counts them.
  it('asks the API what each status would list, and says it on the chips', async () => {
    await create();
    expect(facade.loadStatusCounts).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ q: '', vendorIds: [], categoryIds: [], intervals: {} }),
    );
    statusCounts.set({ all: 16, statuses: { draft: 2, recorded: 5, paid: 9, late: 1 } });
    fixture.detectChanges();
    const settle = async (): Promise<void> => {
      fixture.detectChanges();
      await fixture.whenStable();
      fixture.detectChanges();
    };
    // The counts are in the Select's panel: open the facet, read the option, close it.
    const count = async (id: string): Promise<string | null | undefined> => {
      const trigger = q(`list-facet-${id.split('-')[2]}`)!;
      trigger.click();
      await settle();
      const text = document.body
        .querySelector(`[data-testid="${id}"] [data-option-count] [data-count]`)
        ?.textContent?.trim();
      trigger.click();
      await settle();
      return text;
    };
    // Several statuses can be chosen together, so there is no « all » option to count: each status says its own.
    expect(await count('list-facet-status-draft')).toBe('2');
    expect(await count('list-facet-status-paid')).toBe('9');
  });

  it('names the key that opens a new expense from here (docs/SPEC.md § 7, 2026-09-24 22:51)', async () => {
    await create();
    expect(q('expense-add')?.getAttribute('aria-keyshortcuts')).toBe('n');
    expect(q('expense-add')?.querySelector('kbd')?.textContent).toBe('N');
  });

  it('offers a reader no new expense', async () => {
    auth.hasPermission.mockReturnValue(false);
    await create();
    expect(q('expense-add')).toBeNull();
    expect(q('list-link-e1')).not.toBeNull();
  });

  // docs/SPEC.md § 7, 2026-09-26: the month's TEJ file, where the company declares to TEJ, which the API says.
  // Row 197: the « Filtres » panel picks vendors through the API and categories from the ones the form already has,
  // each named with the categories above it, since picking one lists what is filed under it too.
  it('finds vendors through the API and categories among the company’s own, named by their path', async () => {
    await create();
    options.set({
      currency: 'TND',
      currencyScale: 3,
      categories: [
        { id: 'k1', name: 'Véhicule', parentId: null },
        { id: 'k2', name: 'Carburant', parentId: 'k1' },
        { id: 'k3', name: 'Loyer', parentId: null },
      ],
      taxes: [],
      charges: [],
      paymentMethods: ['transfer'],
      withholdingOperationCodes: [],
      withholdings: [],
    });
    facade.pickVendors.mockResolvedValue([
      {
        id: 'v1',
        number: 'FRN-0001',
        name: 'Sotumag',
        paymentTermsDays: 30,
        defaultExpenseCategoryId: null,
      },
    ]);
    const sources = (
      fixture.componentInstance as unknown as { pickSources: Record<string, ListPickSource> }
    ).pickSources;

    expect(await sources['vendor'].search('sotu')).toEqual([
      { id: 'v1', code: 'FRN-0001', name: 'Sotumag' },
    ]);
    expect(facade.pickVendors).toHaveBeenCalledWith('c1', { words: 'sotu' });
    expect(await sources['category'].search('carbu')).toEqual([
      { id: 'k2', code: '', name: 'Véhicule › Carburant' },
    ]);
    expect(
      sources['category'].held!()
        .filter((each) => each.id !== 'k2')
        .map((each) => each.name),
    ).toEqual(['Véhicule', 'Loyer']);
  });

  it('reads the categories the filter offers again when one changes elsewhere', async () => {
    await create();
    facade.loadOptions.mockClear();

    await announceSaved('expense_category', 'k9');

    expect(facade.loadOptions).toHaveBeenCalledExactlyOnceWith('c1');
  });

  it('offers the month’s TEJ file only where the API lists TEJ operations', async () => {
    await create();
    expect(facade.loadOptions).toHaveBeenCalledWith('c1');
    expect(q('expenses-tej-file')).toBeNull();

    options.set({
      currency: 'TND',
      currencyScale: 3,
      categories: [],
      taxes: [],
      charges: [],
      paymentMethods: ['transfer'],
      withholdingOperationCodes: [{ code: 'RS7_000006', label: 'Honoraires' }],
      withholdings: [],
    });
    fixture.detectChanges();
    expect(q('expenses-tej-file')).not.toBeNull();
  });
});
