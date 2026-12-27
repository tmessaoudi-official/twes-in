// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse, provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import type { FormGroup } from '@angular/forms';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import { PRESENTATION } from '../shared/settings/settings-registry';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import type { BillGroup } from './expense-forms';
import { ExpensePage } from './expense-page';
import { ExpensesFacade } from './expenses-facade';
import { ExpensesRefused } from './expenses-api';
import { refusedFor } from '../shared/errors/said-already';
import {
  RecurringExpenseRefused,
  RecurringExpensesApi,
} from '../recurring-expenses/recurring-expenses-api';
import type {
  ExpenseAttachment,
  ExpenseOptions,
  ExpenseRow,
  ExpensesError,
  ExpenseVendorOption,
} from './expenses-types';
import type { PickAsked } from '../shared/form/pick-api';
import { ScreenActions } from '../shared/actions/screen-actions';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { Feedback } from '../shared/feedback/feedback';
import {
  effectToasts,
  offeredNext,
  failureToasts,
  provideQuietFeedback,
  RecordedFeedback,
  successToasts,
} from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { TextsApi } from '../shared/i18n/texts-api';
import { RecordDeletes } from '../shared/records/record-deletes';
import { TextsParts } from '../shared/i18n/texts-part';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      form: { file: { kb: '{{count}} Ko' } },
      expenses: {
        saved: 'La dépense a été enregistrée.',
        withheld: 'Retenue à la source {{rate}} % : {{amount}} · versé {{paid}}',
        errors: { conflict: 'Seule une dépense en brouillon peut être modifiée.' },
        bill: { worked_out: 'Calculé\u00a0: {{amount}}' },
      },
      import: {
        rejections: {
          value_required: 'Cette case doit être remplie.',
          file_empty: 'Ce fichier est vide\u00a0: choisissez-en un autre.',
          invalid_amount:
            'Montant refusé\u00a0: un nombre au-dessus de 0, {{decimals}} décimales au plus.',
          one_vat_rate:
            'Une ligne porte un seul taux de TVA\u00a0: pour deux taux, faites deux lignes.',
          printed_tax_off: 'Ce montant s’écarte de plus de {{tolerance}} de ce que donne le taux.',
          paid_before_expense: 'Date de paiement refusée : le jour de la dépense au plus tôt.',
          invalid_withholding_rate:
            'Retenue refusée : un pourcentage de 0 à 100, trois décimales au plus.',
          expense_paid_already: 'Cette dépense est déjà payée.',
          withholding_vendor_missing: 'Une retenue nomme son fournisseur.',
          expense_not_draft_changed:
            'Cette dépense est comptabilisée : seul un brouillon se modifie.',
        },
      },
    });
  }
}

/** What the picker answers: the page holds no book of suppliers, so a vendor exists here only once it is picked. */
const vendors: ExpenseVendorOption[] = [
  {
    id: 'v1',
    number: 'FRN-1',
    name: 'Sotumag',
    paymentTermsDays: 30,
    defaultExpenseCategoryId: 'k2',
  },
];
const options: ExpenseOptions = {
  currency: 'TND',
  currencyScale: 3,
  categories: [
    { id: 'k1', name: 'Véhicules', parentId: null },
    { id: 'k2', name: 'Carburant', parentId: 'k1' },
  ],
  taxes: [{ id: 't1', code: 'TVA19', name: 'TVA', rate: '19.000', entersVatBase: false }],
  charges: [],
  paymentMethods: ['transfer', 'cash'],
  withholdingOperationCodes: [],
  withholdings: [
    { code: 'RS1', name: 'Retenue à la source', rate: '1.000', threshold: '1000.000' },
  ],
};
const tunisian: ExpenseOptions = {
  ...options,
  withholdingOperationCodes: [{ code: 'RS7_000006', label: 'Honoraires exonérés' }],
};
const draft: ExpenseRow = {
  id: 'e1',
  version: 1,
  status: 'draft',
  date: '2026-09-10',
  reference: null,
  description: 'Gasoil',
  vendorId: 'v1',
  vendorName: 'Sotumag',
  payee: null,
  categoryId: 'k2',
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
const receipt: ExpenseAttachment = {
  id: 'a1',
  name: 'recu.pdf',
  mime: 'application/pdf',
  size: 2048,
  createdAt: '2026-09-15T08:00:00+00:00',
};

describe('ExpensePage', () => {
  const error = signal<ExpensesError | null>(null);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const expense = signal<ExpenseRow | null>(null);
  const attachments = signal<readonly ExpenseAttachment[]>([]);
  const fileRefusal = signal<FieldRefusal | null>(null);
  const optionsState = signal<ExpenseOptions | null>(options);
  const readFailed = signal(false);
  const facade = {
    options: optionsState.asReadonly(),
    expense: expense.asReadonly(),
    attachments: attachments.asReadonly(),
    fileRefusal: fileRefusal.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: readFailed.asReadonly(),
    refusals: refusals.asReadonly(),
    pickVendors: vi.fn(async (_companyId: string, asked: PickAsked) =>
      'ids' in asked ? vendors.filter((each) => asked.ids.includes(each.id)) : vendors,
    ),
    loadExpense: vi.fn(),
    forgetFileRefusal: vi.fn(),
    createExpense: vi.fn(),
    reviseExpense: vi.fn(),
    recordExpense: vi.fn(),
    duplicateExpense: vi.fn(),
    clearError: vi.fn(),
    payExpense: vi.fn(),
    classifyWithholding: vi.fn(),
    correctVendor: vi.fn(),
    attach: vi.fn(),
    detach: vi.fn(),
    restoreAttachment: vi.fn(),
    leaveExpense: vi.fn(),
    attachmentUrl: (companyId: string, expenseId: string, attachmentId: string) =>
      `/api/companies/${companyId}/expenses/${expenseId}/attachments/${attachmentId}/content`,
  };
  const auth = {
    // New York is behind both UTC and Europe/Paris, so the company's day cannot tie with the browser's by luck
    // whatever clock the runner keeps — nothing pins TZ for `ng test`.
    me: () => ({
      user: { id: 'u1' },
      company: { id: 'c1', name: 'Acme', timezone: 'America/New_York' },
    }),
    hasPermission: vi.fn(),
    hasModule: vi.fn(),
  };
  const recurring = { create: vi.fn() };
  const deletes = { remove: vi.fn() };
  let fixture: ComponentFixture<ExpensePage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  const over = (testId: string): HTMLElement | null =>
    document.body.querySelector(`.cdk-overlay-container [data-testid="${testId}"]`);

  /** « Comptabiliser », answered yes: the question comes once what is typed is saved. */
  async function record(): Promise<void> {
    q('record-record')!.click();
    await vi.waitFor(() => expect(over('confirm-run')).not.toBeNull());
    over('confirm-run')!.click();
    await settle();
  }

  /** An entry of the bar's « ⋮ », where a destructive action always sits; null when the page offers none. */
  async function menuEntry(id: string): Promise<HTMLElement | null> {
    q('record-more')?.click();
    await fixture.whenStable();
    fixture.detectChanges();
    const entry = document.body.querySelector<HTMLElement>(`[data-testid="record-menu-${id}"]`);
    return entry;
  }

  /** The expense form as the page holds it; a mat-select is set through its control. */
  const form = (): FormGroup =>
    (fixture.componentInstance as unknown as { form: () => FormGroup }).form();

  /** The TEJ operation form of a paid expense, where the company declares to TEJ. */
  const classification = (): FormGroup | null =>
    (
      fixture.componentInstance as unknown as { classifyFormGroup: () => FormGroup | null }
    ).classifyFormGroup();

  /** The bill beside the form: its lines, its fixed charges and the amounts it prints. */
  const bill = (): BillGroup =>
    (fixture.componentInstance as unknown as { bill: () => BillGroup }).bill();

  /** The payment form, which exists only once a recorded expense has been read. */
  const payment = (): FormGroup =>
    (
      fixture.componentInstance as unknown as { paymentFormGroup: () => FormGroup }
    ).paymentFormGroup();

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  async function pick(testId: string, label: string): Promise<void> {
    (q(testId) as HTMLInputElement).dispatchEvent(new Event('focusin'));
    await settle();
    const option = Array.from(document.body.querySelectorAll<HTMLElement>('mat-option')).find(
      (each) => each.textContent?.trim() === label,
    );
    expect(option, label).toBeDefined();
    option!.click();
    await settle();
  }

  function type(testId: string, value: string): void {
    const input = q(testId) as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }

  /** Switches the bill between amounts before tax and amounts taxes included, as a click on the radio does. */
  async function chooseMode(mode: 'gross' | 'net'): Promise<void> {
    (q('bill-mode-' + mode)?.querySelector('input') as HTMLInputElement).click();
    await settle();
  }

  async function open(expenseId: string | undefined): Promise<void> {
    fixture = TestBed.createComponent(ExpensePage);
    if (expenseId !== undefined) {
      fixture.componentRef.setInput('expenseId', expenseId);
    }
    await settle();
  }

  beforeEach(() => {
    readFailed.set(false);
    error.set(null);
    refusals.set([]);
    expense.set(null);
    attachments.set([]);
    optionsState.set(options);
    facade.loadExpense.mockReset().mockResolvedValue(undefined);
    facade.forgetFileRefusal.mockClear();
    facade.createExpense.mockReset().mockResolvedValue({ ...draft, id: 'e9' });
    facade.duplicateExpense.mockReset().mockResolvedValue({ ...draft, id: 'e8' });
    facade.reviseExpense.mockReset().mockResolvedValue(draft);
    facade.recordExpense.mockReset().mockResolvedValue({ ...draft, status: 'recorded' });
    facade.payExpense.mockReset().mockResolvedValue({ ...draft, status: 'paid' });
    facade.classifyWithholding.mockReset().mockResolvedValue({ ...draft, status: 'paid' });
    facade.correctVendor.mockReset();
    deletes.remove.mockReset().mockResolvedValue(true);
    facade.attach.mockReset().mockResolvedValue(true);
    fileRefusal.set(null);
    facade.detach.mockReset().mockResolvedValue(true);
    facade.restoreAttachment.mockReset().mockResolvedValue(null);
    auth.hasPermission.mockReset().mockReturnValue(true);
    auth.hasModule.mockReset().mockReturnValue(true);
    recurring.create.mockReset().mockResolvedValue({ id: 'r1' });
    TestBed.configureTestingModule({
      imports: [ExpensePage],
      providers: [
        ...provideQuietFeedback(),
        { provide: TextsParts, useValue: { open: async () => undefined } },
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
        { provide: RecurringExpensesApi, useValue: recurring },
        { provide: RecordDeletes, useValue: deletes },
        {
          provide: TextsApi,
          useValue: { part: () => Promise.resolve({}), overrides: () => Promise.resolve({}) },
        },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
  });

  // docs/SPEC.md § 7, 2026-09-19 21:55: a page names nothing it has not loaded.
  it('leaves its expense with the page, so a file put back afterwards reads it for nobody', async () => {
    await open('e1');
    facade.leaveExpense.mockClear();
    fixture.destroy();
    expect(facade.leaveExpense).toHaveBeenCalledOnce();
  });

  it('puts the person on the first field in error when the bar saves a form that cannot be sent', async () => {
    await open(undefined);
    type('field-reference', 'FAC-77');
    await settle();
    q('record-save')!.click();
    await settle();

    const focused = document.activeElement as HTMLElement;
    expect(focused.getAttribute('data-testid')).toMatch(/^field-/);
    fixture.detectChanges();
    // Its error is shown and is what is said with it.
    expect(focused.classList).toContain('ng-invalid');
    expect(focused.getAttribute('aria-describedby')).toMatch(/mat-mdc-error/);
  });

  it('titles an expense still loading as nothing, never as a new one', async () => {
    await open('x1');

    const title = q('expense-title');
    expect(title?.textContent?.trim()).toBe('');
    expect(title?.getAttribute('aria-hidden')).toBe('true');
  });

  it('titles the page for a new expense as new', async () => {
    await open(undefined);

    expect(q('expense-title')?.textContent).toContain('expenses.new_title');
    expect(q('expense-title')?.getAttribute('aria-hidden')).toBeNull();
  });

  it("creates an expense filed under the vendor's usual category, then opens it by its identifier", async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    expect(facade.loadExpense).toHaveBeenCalledWith('c1', null);

    type('field-description', 'Gasoil');
    type('bill-line-0-gross', '100,5');
    await pick('field-vendorId', 'FRN-1 · Sotumag');
    expect(form().get('categoryId')!.value).toBe('k2');
    q('record-save')!.click();
    await settle();

    expect(facade.createExpense).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({
        description: 'Gasoil',
        lines: [{ amountNet: '100.500', taxComponentIds: [] }],
        vendorId: 'v1',
        categoryId: 'k2',
      }),
    );
    await vi.waitFor(() =>
      expect(navigate).toHaveBeenCalledWith(['/expenses', 'e9'], { replaceUrl: true }),
    );
    expect(successToasts()).toContain('expenses.saved');
  });

  it('saves what was typed while the first save was on its way into the record it made, before opening it', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    type('field-description', 'Gasoil');
    type('bill-line-0-gross', '100,5');
    await pick('field-vendorId', 'FRN-1 · Sotumag');
    facade.createExpense.mockImplementationOnce(async () => {
      type('field-description', 'Gasoil, camion');
      return { ...draft, id: 'e9', version: 4 };
    });
    facade.reviseExpense.mockResolvedValue({ ...draft, id: 'e9', version: 4 });
    q('record-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(navigate).toHaveBeenCalledWith(['/expenses', 'e9'], { replaceUrl: true }),
    );
    expect(facade.reviseExpense).toHaveBeenCalledWith(
      'c1',
      'e9',
      expect.objectContaining({ description: 'Gasoil, camion' }),
      4,
    );
    expect(facade.reviseExpense.mock.invocationCallOrder[0]).toBeLessThan(
      navigate.mock.invocationCallOrder.at(-1)!,
    );
  });

  // docs/SPEC.md § 7, 2026-09-27 18:34: expenses stand without the Vendors module.
  it('asks who was paid in words while Vendors is off, and keeps the vendor a draft already names', async () => {
    auth.hasModule.mockImplementation((module: string) => module !== 'vendors');
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    expect(q('field-vendorId')).toBeNull();
    type('field-description', 'Stationnement');
    type('bill-line-0-gross', '4');
    type('field-payee', 'Parking Lafayette');
    await settle();
    q('record-save')!.click();
    await settle();
    expect(facade.createExpense).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ vendorId: null, payee: 'Parking Lafayette' }),
    );

    expense.set(draft);
    await open('e1');
    expect(q('expense-status')?.textContent).toContain('Sotumag');
    type('bill-line-0-net', '120');
    await settle();
    q('record-save')!.click();
    await settle();
    expect(facade.reviseExpense).toHaveBeenCalledWith(
      'c1',
      'e1',
      expect.objectContaining({
        lines: [{ amountNet: '120', taxComponentIds: ['t1'] }],
        vendorId: 'v1',
        payee: null,
      }),
      1,
    );
  });

  it('keeps a category already chosen when the vendor changes, and sends no amount of the wrong shape', async () => {
    await open(undefined);
    form().get('categoryId')!.setValue('k1');
    form().get('vendorId')!.setValue('v1');
    expect(form().get('categoryId')!.value).toBe('k1');

    type('field-description', 'Gasoil');
    type('bill-line-0-gross', '100.5555');
    await settle();
    q('record-save')!.click();
    await settle();
    expect(facade.createExpense).not.toHaveBeenCalled();
    expect(q('bill-line-0-gross-error')).not.toBeNull();
    expect(document.activeElement).toBe(q('bill-line-0-gross'));

    // The bill is said with the form, whose field comes first on the screen and takes the cursor.
    type('field-description', '');
    q('record-save')!.click();
    await settle();
    expect(document.activeElement).toBe(q('field-description'));
  });

  it('says what the bill of a draft being recorded still lacks, the cursor in it, before it records anything', async () => {
    expense.set(draft);
    await open('e1');

    type('bill-line-0-net', '');
    q('record-record')!.click();
    await settle();
    expect(facade.reviseExpense).not.toHaveBeenCalled();
    expect(q('bill-line-0-net-error')).not.toBeNull();
    expect(document.activeElement).toBe(q('bill-line-0-net'));

    type('bill-line-0-net', '100');
    type('field-description', '');
    (document.activeElement as HTMLElement | null)?.blur();
    q('record-record')!.click();
    await settle();
    expect(facade.reviseExpense).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(q('field-description'));
  });

  it('asks before it records a draft, by its button as by its key, naming what goes for good, then says it is done', async () => {
    expense.set(draft);
    await open('e1');
    facade.reviseExpense.mockImplementationOnce(async () => {
      const saved = { ...draft, version: 2, description: 'Gasoil, camion', amountGross: '142.800' };
      expense.set(saved);
      return saved;
    });
    type('field-description', 'Gasoil, camion');
    q('record-record')!.click();
    await vi.waitFor(() => expect(over('confirm-run')).not.toBeNull());

    expect(facade.recordExpense).not.toHaveBeenCalled();
    expect(over('confirm-kind')?.getAttribute('data-kind')).toBe('definitif');
    // The question quotes what was just saved, not what the draft held before.
    expect(over('dialog-subject')?.textContent).toContain('Gasoil, camion');
    expect(over('dialog-subject')?.textContent).toContain('Sotumag');
    expect(TestBed.inject(ScreenActions).next()?.confirmNow?.().messageParams).toEqual({
      total: expect.stringContaining('142,800'),
    });

    over('confirm-run')!.click();
    await vi.waitFor(() => expect(facade.recordExpense).toHaveBeenCalledWith('c1', 'e1'));
    await vi.waitFor(() =>
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual(
        expect.objectContaining({ key: 'expenses.recorded_said', effect: 'definitif' }),
      ),
    );
  });

  it('saves what the form shows before recording a draft, and stops if that is refused', async () => {
    expense.set(draft);
    await open('e1');
    expect(q('expense-gross')?.textContent).toContain('TND');

    type('bill-line-0-net', '120');
    await record();
    await settle();
    expect(facade.reviseExpense).toHaveBeenCalledWith(
      'c1',
      'e1',
      expect.objectContaining({ lines: [{ amountNet: '120', taxComponentIds: ['t1'] }] }),
      1,
    );
    expect(facade.recordExpense).toHaveBeenCalledWith('c1', 'e1');
    expect(facade.reviseExpense.mock.invocationCallOrder[0]).toBeLessThan(
      facade.recordExpense.mock.invocationCallOrder[0]!,
    );

    facade.recordExpense.mockClear();
    facade.reviseExpense.mockResolvedValue(null);
    q('record-record')!.click();
    await settle();
    expect(facade.recordExpense).not.toHaveBeenCalled();
  });

  it('after a save refused as made over a version saved since, merges what was saved, says nothing was, and saves on it next', async () => {
    expense.set(draft);
    await open('e1');
    facade.reviseExpense.mockImplementationOnce(async () => {
      error.set('record_changed');
      return null;
    });
    facade.clearError.mockImplementationOnce(() => error.set(null));
    facade.loadExpense.mockImplementationOnce(async () =>
      expense.set({ ...draft, version: 2, reference: 'FA-77' }),
    );

    type('field-description', 'Gasoil octobre');
    await settle();
    q('record-save')!.click();
    await settle();
    await vi.waitFor(() => expect((q('field-reference') as HTMLInputElement).value).toBe('FA-77'));

    expect((q('field-description') as HTMLInputElement).value).toBe('Gasoil octobre');
    expect(error()).toBeNull();
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual({
      kind: 'failure',
      key: 'live.saved_since',
      params: undefined,
    });

    q('record-save')!.click();
    await settle();
    expect(facade.reviseExpense).toHaveBeenLastCalledWith(
      'c1',
      'e1',
      expect.objectContaining({ description: 'Gasoil octobre', reference: 'FA-77' }),
      2,
    );
  });

  it('records nothing over a version saved since: it merges it first', async () => {
    expense.set(draft);
    await open('e1');
    facade.reviseExpense.mockImplementationOnce(async () => {
      error.set('record_changed');
      return null;
    });
    facade.clearError.mockImplementationOnce(() => error.set(null));
    facade.loadExpense.mockImplementationOnce(async () =>
      expense.set({ ...draft, version: 2, reference: 'FA-77' }),
    );

    await record();
    await settle();
    await vi.waitFor(() => expect((q('field-reference') as HTMLInputElement).value).toBe('FA-77'));
    expect(facade.recordExpense).not.toHaveBeenCalled();
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual({
      kind: 'failure',
      key: 'live.saved_since',
      params: undefined,
    });
  });

  it('keeps a draft’s next step, recording it, in the bar, on E and in Ctrl K, as every other document does', async () => {
    expense.set(draft);
    await open('e1');
    expect(q('record-record')).not.toBeNull();
    expect(q('expense-record')).toBeNull();
    expect(TestBed.inject(ScreenActions).next()?.id).toBe('record');
  });

  it('keeps a recorded expense’s next step, paying it, in the bar, and puts the cursor in the payment', async () => {
    expense.set({ ...draft, status: 'recorded' });
    await open('e1');
    expect(TestBed.inject(ScreenActions).next()?.id).toBe('pay');
    q('record-pay')!.click();
    await settle();
    const form = q('expense-payment-form')!;
    expect(form.contains(document.activeElement)).toBe(true);
  });

  it('pays a recorded expense, which can no longer be edited or deleted', async () => {
    expense.set({ ...draft, status: 'recorded' });
    await open('e1');

    expect(q('expense-fixed')).not.toBeNull();
    expect(q('record-save')).toBeNull();
    expect(await menuEntry('delete')).toBeNull();
    expect((q('field-description') as HTMLInputElement).disabled).toBe(true);

    q('expense-pay')!.click();
    await settle();
    expect(facade.payExpense).toHaveBeenCalledWith(
      'c1',
      'e1',
      expect.objectContaining({ paymentMethod: 'transfer' }),
    );
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual(
      expect.objectContaining({ key: 'expenses.paid_said', effect: 'definitif' }),
    );
  });

  it('keeps what is typed into the payment when the expense is read again unchanged', async () => {
    // Recording an expense reads it back once more: that answer must not rebuild the payment over what was typed.
    expense.set({ ...draft, status: 'recorded' });
    await open('e1');
    type('field-withholdingRate', '150');
    await settle();

    expense.set({ ...draft, status: 'recorded' });
    await settle();

    expect((q('field-withholdingRate') as HTMLInputElement).value).toBe('150');
    q('expense-pay')!.click();
    await settle();
    expect(facade.payExpense).toHaveBeenCalledWith(
      'c1',
      'e1',
      expect.objectContaining({ withholdingRate: '150' }),
    );
  });

  it('keeps what is typed into the payment when the options are read again unchanged', async () => {
    // Recording an expense reads the options again too: equal options are no reason to rebuild the payment.
    expense.set({ ...draft, status: 'recorded' });
    await open('e1');
    type('field-withholdingRate', '150');
    await settle();

    optionsState.set({ ...options });
    await settle();

    expect((q('field-withholdingRate') as HTMLInputElement).value).toBe('150');
  });

  it('says a refused payment under the field it names, and puts the person on it', async () => {
    expense.set({ ...draft, status: 'recorded' });
    await open('e1');
    facade.payExpense.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([
        { field: 'paidOn', reason: 'paid_before_expense', params: {} },
        { field: 'withholdingRate', reason: 'invalid_withholding_rate', params: {} },
      ]);
      return null;
    });

    q('expense-pay')!.click();
    await settle();

    expect(q('field-error-paidOn')?.textContent?.trim()).toBe(
      'Date de paiement refusée : le jour de la dépense au plus tôt.',
    );
    expect(q('field-error-withholdingRate')?.textContent?.trim()).toBe(
      'Retenue refusée : un pourcentage de 0 à 100, trois décimales au plus.',
    );
    expect(document.activeElement).toBe(q('field-paidOn'));
  });

  it("proposes the company's day, not the browser's, for an expense's date and its payment", async () => {
    // 02:00 UTC is still 15 September in New York, while UTC and Europe/Paris have both turned to the 16th. The
    // API takes a day up to the company's today and answers 422 otherwise, so a browser-day default is refused
    // outright for anyone whose own day runs ahead — the defect docs/SPEC.md § 8 row 24 records.
    // Only `Date` is faked: a faked `setTimeout` never fires and `fixture.whenStable()` would hang on it.
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-09-16T02:00:00Z'));
    try {
      await open(undefined);
      expect(form().get('date')!.value).toBe('2026-09-15');

      expense.set({ ...draft, status: 'recorded' });
      await open('e1');
      expect(payment().get('paidOn')!.value).toBe('2026-09-15');
    } finally {
      vi.useRealTimers();
    }
  });

  // docs/SPEC.md § 7, 2026-09-24 11:40 (RPT-09).
  it('proposes the withholding the API suggests, sends it, and shows what a paid expense withheld', async () => {
    expense.set({ ...draft, status: 'recorded', suggestedWithholdingRate: '1.000' });
    await open('e1');
    expect(payment().get('withholdingRate')!.value).toBe('1');

    q('expense-pay')!.click();
    await settle();
    expect(facade.payExpense).toHaveBeenCalledWith(
      'c1',
      'e1',
      expect.objectContaining({ withholdingRate: '1' }),
    );

    expense.set({
      ...draft,
      status: 'paid',
      paymentMethod: 'transfer',
      paidOn: '2026-09-12',
      withholdingRate: '1.000',
      withholdingAmount: '11.900',
      amountPaid: '1178.100',
    });
    await settle();
    const withheld = q('expense-withheld')?.textContent?.replace(/\s/g, '');
    expect(withheld).toContain('1%:11,900');
    expect(withheld).toContain('versé1178,100');

    // A rate with decimals is read as the amounts beside it are.
    expense.set({
      ...draft,
      status: 'paid',
      paymentMethod: 'transfer',
      paidOn: '2026-09-12',
      withholdingRate: '1.500',
      withholdingAmount: '17.850',
      amountPaid: '1172.150',
    });
    await settle();
    expect(q('expense-withheld')?.textContent?.replace(/\s/g, '')).toContain('1,5%:17,850');
  });

  // docs/SPEC.md § 7, 2026-09-26 00:22: the TEJ operation, given at payment or afterwards, never worked out here.
  it('asks a Tunisian company for the TEJ operation when paying, and sends the one chosen', async () => {
    optionsState.set(tunisian);
    expense.set({ ...draft, status: 'recorded' });
    await open('e1');
    payment().get('withholdingOperationCode')!.setValue('RS7_000006');
    q('expense-pay')!.click();
    await settle();
    expect(facade.payExpense).toHaveBeenCalledWith(
      'c1',
      'e1',
      expect.objectContaining({ withholdingOperationCode: 'RS7_000006' }),
    );
  });

  it('shows the TEJ operation of a paid expense, and gives one where none was said', async () => {
    optionsState.set(tunisian);
    const paid: ExpenseRow = { ...draft, status: 'paid', paidOn: '2026-09-12' };
    expense.set(paid);
    await open('e1');
    expect(q('expense-tej')?.getAttribute('data-code')).toBe('');

    classification()!.get('withholdingOperationCode')!.setValue('RS7_000006');
    q('expense-classify')!.click();
    await settle();
    // A vendor already named is no question of this step.
    expect(classification()!.get('vendorId')).toBeNull();
    expect(facade.classifyWithholding).toHaveBeenCalledWith('c1', 'e1', 'RS7_000006', null);
    expect(successToasts()).toContain('expenses.tej.classified');

    expense.set({ ...paid, withholdingOperationCode: 'RS7_000006' });
    await settle();
    expect(q('expense-tej')?.getAttribute('data-code')).toBe('RS7_000006');
    expect(q('expense-tej')?.textContent).toContain('RS7_000006 — Honoraires exonérés');
  });

  // A notary paid in words and withheld from: without a vendor, the whole month could never be declared.
  it('asks a paid expense that names no vendor whom it was withheld from, with the operation', async () => {
    optionsState.set(tunisian);
    const paid: ExpenseRow = {
      ...draft,
      status: 'paid',
      paidOn: '2026-09-12',
      vendorId: null,
      vendorName: null,
      payee: 'Maître X',
      withholdingOperationCode: 'RS7_000006',
    };
    expense.set(paid);
    await open('e1');
    const form = q('expense-tej-form')!;
    expect(form.textContent).toContain('expenses.form.tej_vendor_hint');
    const box = form.querySelector<HTMLInputElement>('[data-testid="field-vendorId"]')!;
    box.dispatchEvent(new Event('focusin'));
    await settle();
    const option = Array.from(document.body.querySelectorAll<HTMLElement>('mat-option')).find(
      (each) => each.textContent?.includes('Sotumag'),
    );
    option!.click();
    await settle();
    expect(box.value).toContain('Sotumag');
    q('expense-classify')!.click();
    await settle();
    expect(facade.classifyWithholding).toHaveBeenCalledWith('c1', 'e1', 'RS7_000006', 'v1');

    refusals.set([{ field: 'vendorId', reason: 'unknown_choice', params: {} }]);
    facade.classifyWithholding.mockResolvedValueOnce(null);
    q('expense-classify')!.click();
    await settle();
    expect(form.querySelector('[data-testid="field-error-vendorId"]')).not.toBeNull();
  });

  it('asks no vendor of a paid expense while the company keeps no vendor book', async () => {
    optionsState.set(tunisian);
    expense.set({ ...draft, status: 'paid', paidOn: '2026-09-12', vendorId: null });
    auth.hasModule.mockImplementation((module: string) => module !== 'vendors');
    await open('e1');
    expect(classification()!.get('vendorId')).toBeNull();
  });

  // The certificate of a withholding names whom it was withheld from: said before the send, in the API's own words.
  it('asks an unnamed vendor before a payment that withholds is sent, and sends the one chosen', async () => {
    expense.set({
      ...draft,
      status: 'recorded',
      vendorId: null,
      vendorName: null,
      payee: 'Maître X',
      suggestedWithholdingRate: '1.000',
    });
    await open('e1');
    const form = q('expense-payment-form')!;
    expect(form.textContent).toContain('expenses.form.withholding_vendor_hint');

    q('expense-pay')!.click();
    await settle();
    expect(facade.payExpense).not.toHaveBeenCalled();
    expect(form.querySelector('[data-testid="field-error-vendorId"]')?.textContent).toContain(
      'Une retenue nomme son fournisseur.',
    );

    const box = form.querySelector<HTMLInputElement>('[data-testid="field-vendorId"]')!;
    box.dispatchEvent(new Event('focusin'));
    await settle();
    Array.from(document.body.querySelectorAll<HTMLElement>('mat-option'))
      .find((each) => each.textContent?.includes('Sotumag'))!
      .click();
    await settle();
    expect(box.value).toContain('Sotumag');
    q('expense-pay')!.click();
    await settle();
    expect(facade.payExpense).toHaveBeenCalledWith(
      'c1',
      'e1',
      expect.objectContaining({ withholdingRate: '1', vendorId: 'v1' }),
    );
  });

  it('pays an expense naming no vendor when nothing is withheld, and asks none of one that names its own', async () => {
    expense.set({ ...draft, status: 'recorded', vendorId: null, vendorName: null });
    await open('e1');
    payment().get('withholdingRate')!.setValue('0,000');
    q('expense-pay')!.click();
    await settle();
    expect(facade.payExpense).toHaveBeenCalledTimes(1);
    expect(facade.payExpense.mock.calls[0]?.[2]).not.toHaveProperty('vendorId');
    // Not a rate at all: the API's to refuse, on the rate.
    payment().get('withholdingRate')!.setValue('150');
    q('expense-pay')!.click();
    await settle();
    expect(facade.payExpense).toHaveBeenCalledTimes(2);

    expense.set({ ...draft, status: 'recorded' });
    await settle();
    expect(payment().get('vendorId')).toBeNull();
    payment().get('withholdingRate')!.setValue('1,5');
    q('expense-pay')!.click();
    await settle();
    expect(facade.payExpense).toHaveBeenCalledTimes(3);
  });

  it('says it on the rate where the company keeps no vendor book', async () => {
    expense.set({ ...draft, status: 'recorded', vendorId: null, vendorName: null });
    auth.hasModule.mockImplementation((module: string) => module !== 'vendors');
    await open('e1');
    payment().get('withholdingRate')!.setValue('1');
    q('expense-pay')!.click();
    await settle();
    expect(facade.payExpense).not.toHaveBeenCalled();
    expect(
      q('expense-payment-form')!.querySelector('[data-testid="field-error-withholdingRate"]')
        ?.textContent,
    ).toContain('Une retenue nomme son fournisseur.');
  });

  describe('the vendor of a paid expense', () => {
    const paid: ExpenseRow = {
      ...draft,
      status: 'paid',
      paidOn: '2026-09-12',
      vendorId: 'v0',
      vendorName: 'Somatug',
    };

    async function openCorrection(row: ExpenseRow): Promise<HTMLElement> {
      expense.set(row);
      await open('e1');
      (q('record-correct-vendor') ?? (await menuEntry('correct-vendor')))!.click();
      await settle();
      return document.body.querySelector<HTMLElement>('app-expense-vendor-dialog')!;
    }

    async function choose(dialog: HTMLElement): Promise<void> {
      expect(dialog.querySelector('[data-testid="dialog-subject"]')?.textContent).toContain(
        'Gasoil',
      );
      const box = dialog.querySelector<HTMLInputElement>('[data-testid="field-vendorId"]')!;
      expect(box.value).toContain('Somatug');
      box.dispatchEvent(new Event('focusin'));
      await settle();
      Array.from(document.body.querySelectorAll<HTMLElement>('mat-option'))
        .find((each) => each.textContent?.includes('Sotumag'))!
        .click();
      await settle();
      dialog.querySelector<HTMLElement>('[data-testid="expense-vendor-dialog-save"]')!.click();
      await settle();
    }

    it('is put right in a dialog, said with « Annuler », which names the one before', async () => {
      facade.correctVendor.mockImplementation(async (_company, _id, vendorId) => ({
        kept: { ...paid, vendorId, vendorName: vendorId === 'v1' ? 'Sotumag' : 'Somatug' },
      }));
      const dialog = await openCorrection({ ...paid, withholdingAmount: '11.900' });
      expect(dialog.querySelector('[data-testid="expense-vendor-declared"]')).not.toBeNull();
      await choose(dialog);

      expect(facade.correctVendor.mock.calls).toEqual([['c1', 'e1', 'v1']]);
      await vi.waitFor(() =>
        expect(effectToasts()).toEqual(['expenses.vendor_correction.corrected:corrigeable']),
      );
      offeredNext()!.run();
      await vi.waitFor(() => expect(effectToasts()).toHaveLength(2));
      expect(facade.correctVendor.mock.calls[1]).toEqual(['c1', 'e1', 'v0']);
    });

    it('stays open on a refusal, said on the dialog, and says nothing of a declaration where none was withheld', async () => {
      facade.correctVendor.mockResolvedValue({
        refused: [{ field: 'vendorId', reason: 'unknown_choice', params: {} }],
      });
      const dialog = await openCorrection(paid);
      expect(dialog.querySelector('[data-testid="expense-vendor-declared"]')).toBeNull();
      await choose(dialog);
      expect(dialog.querySelector('[data-testid="field-error-vendorId"]')).not.toBeNull();
      expect(effectToasts()).toEqual([]);
    });

    const offered = (): boolean =>
      TestBed.inject(ScreenActions)
        .actions()
        .some((action) => action.id === 'correct-vendor');

    it('is offered on a paid expense naming one, to whoever may pay it', async () => {
      expense.set(paid);
      await open('e1');
      expect(offered()).toBe(true);
      expense.set({ ...paid, vendorId: null, vendorName: null });
      await settle();
      expect(offered()).toBe(false);
      expense.set({ ...paid, status: 'recorded' });
      await settle();
      expect(offered()).toBe(false);
    });

    it('is not offered to a reader', async () => {
      auth.hasPermission.mockImplementation((permission: string) => permission !== 'expense.write');
      expense.set(paid);
      await open('e1');
      expect(offered()).toBe(false);
    });
  });

  it('keeps the TEJ operation being chosen when the options are read again unchanged', async () => {
    optionsState.set(tunisian);
    expense.set({ ...draft, status: 'paid', paidOn: '2026-09-12' });
    await open('e1');
    classification()!.get('withholdingOperationCode')!.setValue('RS7_000006');

    optionsState.set({ ...tunisian });
    await settle();

    expect(classification()!.get('withholdingOperationCode')!.value).toBe('RS7_000006');
  });

  it('says nothing of TEJ outside Tunisia, nor offers a reader to change it', async () => {
    expense.set({ ...draft, status: 'paid', paidOn: '2026-09-12' });
    await open('e1');
    expect(q('expense-tej')).toBeNull();
    expect(q('expense-classify')).toBeNull();

    optionsState.set(tunisian);
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'expense.write');
    await open('e1');
    expect(q('expense-tej')).not.toBeNull();
    expect(q('expense-classify')).toBeNull();
  });

  it('duplicates an expense of any state and opens the copy, saying so', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    expense.set({ ...draft, status: 'paid' });
    await open('e1');
    const action = q('record-duplicate') ?? (await menuEntry('duplicate'));
    action!.click();
    await settle();

    expect(facade.duplicateExpense).toHaveBeenCalledWith('c1', 'e1');
    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(['/expenses', 'e8']));
    expect(successToasts()).toContain('document.duplicated');
  });

  it('deletes a draft without asking, said annulable, and goes back to the list once it is gone', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    expense.set(draft);
    await open('e1');

    const entry = await menuEntry('delete');
    expect(entry?.getAttribute('data-kind')).toBe('annulable');
    entry!.click();
    await settle();

    expect(deletes.remove).toHaveBeenCalledWith('c1', 'expense', [
      { id: 'e1', label: draft.description },
    ]);
    await vi.waitFor(() =>
      expect(navigate).toHaveBeenCalledWith(['/expenses'], { replaceUrl: true }),
    );
  });

  it('stays on the draft when the delete is refused, and offers none to whoever does not write expenses', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    deletes.remove.mockResolvedValue(false);
    expense.set(draft);
    await open('e1');
    (await menuEntry('delete'))!.click();
    await settle();
    expect(deletes.remove).toHaveBeenCalled();
    expect(navigate).not.toHaveBeenCalled();

    auth.hasPermission.mockImplementation((permission: string) => permission !== 'expense.write');
    await open('e1');
    expect(await menuEntry('delete')).toBeNull();
  });

  it('says what the API refused of a file where the file is chosen, until another is kept', async () => {
    expense.set(draft);
    await open('e1');
    facade.attach.mockImplementationOnce(async () => {
      fileRefusal.set({ field: 'file', reason: 'file_empty', params: {} });
      return false;
    });
    facade.attach.mockImplementationOnce(async () => {
      fileRefusal.set(null);
      return true;
    });
    const choose = async (file: File): Promise<void> => {
      const input = q('expense-attach') as HTMLInputElement;
      Object.defineProperty(input, 'files', {
        value: { item: () => file, length: 1 },
        configurable: true,
      });
      input.dispatchEvent(new Event('change'));
      await settle();
    };

    await choose(new File([''], 'vide.pdf', { type: 'application/pdf' }));
    expect(q('file-drop-refused')?.textContent?.trim()).toBe(
      'Ce fichier est vide\u00a0: choisissez-en un autre.',
    );

    await choose(new File(['%PDF-1.4'], 'facture.pdf', { type: 'application/pdf' }));
    expect(q('file-drop-refused')).toBeNull();
  });

  it('attaches a chosen file, links each receipt to its content, and removes one only from a draft', async () => {
    expense.set(draft);
    attachments.set([receipt]);
    await open('e1');

    expect(q('expense-attachment-open-recu.pdf')?.getAttribute('href')).toBe(
      '/api/companies/c1/expenses/e1/attachments/a1/content',
    );
    // The size in the unit's own words, as the zone that takes a file says it.
    expect(q('expense-attachment-open-recu.pdf')?.closest('li')?.textContent).toContain('2 Ko ·');
    const file = new File(['%PDF-1.4'], 'facture.pdf', { type: 'application/pdf' });
    const input = q('expense-attach') as HTMLInputElement;
    Object.defineProperty(input, 'files', { value: { item: () => file, length: 1 } });
    input.dispatchEvent(new Event('change'));
    await settle();
    expect(facade.attach).toHaveBeenCalledWith('c1', 'e1', file);

    q('expense-detach-recu.pdf')!.click();
    await settle();
    expect(facade.detach).toHaveBeenCalledWith('c1', 'e1', 'a1');

    expense.set({ ...draft, status: 'recorded' });
    await settle();
    expect(q('expense-detach-recu.pdf')).toBeNull();
    expect(q('expense-attach')).not.toBeNull();
  });

  it('says a file is taken off and puts it back where it was on « Annuler »', async () => {
    expense.set(draft);
    attachments.set([receipt]);
    await open('e1');
    const feedback = TestBed.inject(Feedback) as RecordedFeedback;

    q('expense-detach-recu.pdf')!.click();
    await settle();
    // The toast waits for the records' texts to open, a promise `whenStable()` does not wait for.
    await new Promise((resolve) => setTimeout(resolve));
    const removed = feedback.said.at(-1);
    expect([
      removed?.key,
      removed?.params?.['name'],
      removed?.effect,
      removed?.action?.key,
    ]).toEqual(['records.file_removed', 'recu.pdf', 'annulable', 'records.undo']);
    expect(facade.restoreAttachment).not.toHaveBeenCalled();

    removed?.action?.run();
    await settle();
    expect(facade.restoreAttachment).toHaveBeenCalledWith('c1', 'e1', 'a1');
    expect(feedback.said.at(-1)).toEqual({
      kind: 'success',
      key: 'expenses.attachments.restored',
      params: { name: 'recu.pdf' },
    });

    // Refused, it is said as a toast too, since the page it came from may be gone.
    facade.restoreAttachment.mockResolvedValue(new ExpensesRefused('files_full'));
    removed?.action?.run();
    await settle();
    expect(feedback.said.at(-1)).toEqual({
      kind: 'failure',
      key: 'expenses.errors.files_full',
      params: {},
    });

    // Refused for the expense's state, the toast says the reason the API named, not the code's words.
    facade.restoreAttachment.mockResolvedValue(
      new ExpensesRefused('conflict', [
        { field: '', reason: 'expense_not_draft_changed', params: {} },
      ]),
    );
    removed?.action?.run();
    await settle();
    expect(feedback.said.at(-1)).toEqual({
      kind: 'failure',
      key: 'import.rejections.expense_not_draft_changed',
      params: {},
    });

    // A refusal an interceptor has said already (the demo's) is not said a second time.
    const toasts = feedback.said.length;
    facade.restoreAttachment.mockResolvedValue(
      refusedFor(
        new HttpErrorResponse({ status: 403, error: { error: 'demo_refused' } }),
        new ExpensesRefused('network'),
      ),
    );
    removed?.action?.run();
    await settle();
    expect(feedback.said.length).toBe(toasts);
  });

  it('takes what another person saved into the open draft', async () => {
    expense.set(draft);
    await open('e1');
    facade.loadExpense.mockImplementation(async () => {
      expense.set({ ...draft, description: 'Gasoil et péage' });
    });

    await announceSaved('expense', 'e1');
    await settle();

    expect(facade.loadExpense).toHaveBeenLastCalledWith('c1', 'e1');
    expect((q('field-description') as HTMLInputElement).value).toBe('Gasoil et péage');
    // What was refused of a file is forgotten as the expense opens, never as it is read again.
    expect(facade.forgetFileRefusal).toHaveBeenCalledOnce();
  });

  it.each([
    ['expense_category', 'e1'],
    ['expense_category', null],
    ['tax_component', 'e1'],
    ['tax_component', null],
  ])(
    'reads what it offers again once a %s changes elsewhere, keeping what is typed (%s)',
    async (kind, id) => {
      expense.set(id === null ? null : draft);
      await open(id ?? undefined);
      type('field-description', 'Gasoil et péage');
      await settle();
      const reads = facade.loadExpense.mock.calls.length;

      await announceSaved(kind, 'x9');
      await settle();

      expect(facade.loadExpense.mock.calls.slice(reads)).toEqual([['c1', id]]);
      expect((q('field-description') as HTMLInputElement).value).toBe('Gasoil et péage');
    },
  );

  // Its heading names the vendor as it is called today: one renamed elsewhere is read again without a word.
  it('says the vendor by its new name once it is renamed elsewhere', async () => {
    expense.set({ ...draft, vendorName: 'STEG' });
    await open('e1');
    facade.loadExpense.mockImplementation(async () => {
      expense.set({ ...draft, vendorName: 'STEG Sfax' });
    });

    await announceSaved('vendor', 'v1');
    await settle();

    expect(fixture.nativeElement.textContent).toContain('STEG Sfax');
  });

  it('names the vendor anew in its picker once it is renamed elsewhere, keeping what is typed', async () => {
    expense.set({ ...draft, vendorId: 'v1', vendorName: 'Sotumag' });
    await open('e1');
    type('field-description', 'Gasoil et péage');
    const usual = facade.pickVendors.getMockImplementation()!;
    onTestFinished(() => void facade.pickVendors.mockImplementation(usual));
    facade.pickVendors.mockImplementation(async () => [{ ...vendors[0]!, name: 'Sotumag Sfax' }]);

    await announceSaved('vendor', 'v1');
    await settle();

    expect((q('field-vendorId') as HTMLInputElement).value).toBe('FRN-1 · Sotumag Sfax');
    expect((q('field-description') as HTMLInputElement).value).toBe('Gasoil et péage');
  });

  it('keeps naming the vendor just picked when another vendor changes elsewhere', async () => {
    const usual = facade.pickVendors.getMockImplementation()!;
    onTestFinished(() => void facade.pickVendors.mockImplementation(usual));
    const other = { ...vendors[0]!, id: 'v2', number: 'FRN-2', name: 'Agil' };
    facade.pickVendors.mockImplementation(async (_companyId: string, asked: PickAsked) =>
      [...vendors, other].filter((each) => !('ids' in asked) || asked.ids.includes(each.id)),
    );
    const saved = { ...draft, vendorId: 'v1', vendorName: 'Sotumag' };
    expense.set(saved);
    await open('e1');
    await pick('field-vendorId', 'FRN-2 · Agil');
    facade.loadExpense.mockImplementation(async () => expense.set({ ...saved }));

    await announceSaved('vendor', 'v9');
    await settle();

    expect(form().get('vendorId')!.value).toBe('v2');
    expect((q('field-vendorId') as HTMLInputElement).value).toBe('FRN-2 · Agil');
  });

  it('says on its line what the bill was refused for, puts the person on it, and lets a new value be sent', async () => {
    expense.set(draft);
    await open('e1');
    facade.reviseExpense.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([
        { field: 'lines[0].amountNet', reason: 'invalid_amount', params: { decimals: 3 } },
      ]);
      return null;
    });
    type('bill-line-0-net', '120.5');
    await settle();
    q('record-save')!.click();
    await settle();

    expect(q('bill-line-0-net-error')?.textContent).toContain(
      'Montant refusé\u00a0: un nombre au-dessus de 0, 3 décimales au plus.',
    );
    expect(document.activeElement).toBe(q('bill-line-0-net'));

    type('bill-line-0-net', '121');
    await settle();
    expect(q('bill-line-0-net-error')).toBeNull();
    q('record-save')!.click();
    await settle();
    expect(facade.reviseExpense).toHaveBeenCalledTimes(2);
  });

  it('lets a bill refused on one field be sent again once anything on it changes', async () => {
    expense.set(draft);
    await open('e1');
    facade.reviseExpense.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'lines[0].taxComponentIds', reason: 'one_vat_rate', params: {} }]);
      return null;
    });
    type('bill-line-0-net', '120');
    await settle();
    q('record-save')!.click();
    await settle();
    expect(q('bill-line-0-taxes-error')?.textContent).toContain('un seul taux de TVA');
    expect(q('bill-line-0-taxes')?.getAttribute('aria-invalid')).toBe('true');

    // The rate stays as it was; the net beside it changes, and that is enough to ask the API again.
    type('bill-line-0-net', '121');
    await settle();
    expect(q('bill-line-0-taxes-error')).toBeNull();
    q('record-save')!.click();
    await settle();
    expect(facade.reviseExpense).toHaveBeenCalledTimes(2);
  });

  it.each([
    ['the header', 'the bill', 'reference', 'bill-line-0-net', '121'],
    ['the bill', 'the header', 'lines[0].amountNet', 'field-reference', 'F-88'],
  ])(
    'asks the API again once what it refused in %s is mended in %s',
    async (_refused, _mended, field, mended, value) => {
      expense.set(draft);
      await open('e1');
      facade.reviseExpense.mockImplementationOnce(async () => {
        error.set('invalid');
        refusals.set([{ field, reason: 'value_required', params: {} }]);
        return null;
      });
      type('bill-line-0-net', '120');
      await settle();
      q('record-save')!.click();
      await settle();
      expect(fixture.nativeElement.textContent).toContain('Cette case doit être remplie.');

      type(mended, value);
      await settle();
      expect(fixture.nativeElement.textContent).not.toContain('Cette case doit être remplie.');
      q('record-save')!.click();
      await settle();
      expect(facade.reviseExpense).toHaveBeenCalledTimes(2);
    },
  );

  it('says on its field that recording needs a category', async () => {
    expense.set(draft);
    await open('e1');
    facade.recordExpense.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'categoryId', reason: 'value_required', params: {} }]);
      return null;
    });
    await record();
    // Saved first, then recorded: two answers come back before the refusal is said.
    await settle();
    await settle();

    expect(facade.recordExpense).toHaveBeenCalled();
    expect(q('field-error-categoryId')?.textContent).toContain('Cette case doit être remplie.');
  });

  it('says why a change was refused', async () => {
    expense.set(draft);
    await open('e1');
    facade.reviseExpense.mockResolvedValue(null);
    error.set('conflict');
    q('record-save')!.click();
    await settle();
    expect(successToasts()).toEqual([]);
    expect(q('expense-error')?.textContent).toContain('brouillon');
  });

  it('says the reason a move the expense’s state refuses names, rather than the code’s words', async () => {
    expense.set({ ...draft, status: 'recorded' });
    await open('e1');
    facade.payExpense.mockImplementationOnce(async () => {
      error.set('conflict');
      refusals.set([{ field: '', reason: 'expense_paid_already', params: {} }]);
      return null;
    });

    q('expense-pay')!.click();
    await settle();

    // The page stood on a state that is gone: it is read again, and the refusal outlives the payment's form.
    await vi.waitFor(() =>
      expect(failureToasts()).toEqual(['import.rejections.expense_paid_already']),
    );
    expect(facade.clearError).toHaveBeenCalled();
    expect(facade.loadExpense).toHaveBeenCalledTimes(2);
  });

  it('shows a reader the expense and its receipts without a way to change them', async () => {
    auth.hasPermission.mockReturnValue(false);
    expense.set(draft);
    attachments.set([receipt]);
    await open('e1');

    expect(q('expense-read-only')).not.toBeNull();
    expect(q('record-save')).toBeNull();
    expect(q('expense-attach')).toBeNull();
    expect(q('expense-detach-recu.pdf')).toBeNull();
    expect(q('expense-attachment-open-recu.pdf')).not.toBeNull();
  });

  describe('the bill', () => {
    const offered: ExpenseOptions = {
      ...options,
      taxes: [
        { id: 't1', code: 'TVA19', name: 'TVA', rate: '19.000', entersVatBase: false },
        { id: 't7', code: 'TVA7', name: 'TVA', rate: '7.000', entersVatBase: false },
        { id: 'tf', code: 'FODEC', name: 'FODEC', rate: '1.000', entersVatBase: true },
      ],
      charges: [{ id: 's1', code: 'TIMBRE', name: 'Timbre fiscal', amount: '1.000' }],
    };

    it('says a printed amount refused under it, its tolerance as the screen writes amounts', async () => {
      optionsState.set(offered);
      expense.set(draft);
      await open('e1');
      facade.reviseExpense.mockImplementationOnce(async () => {
        error.set('invalid');
        refusals.set([
          {
            field: 'printedTaxes',
            reason: 'printed_tax_off',
            params: { code: 'TVA19', tolerance: '0.002' },
          },
        ]);
        return null;
      });
      type('bill-printed-TVA19', '29');
      await settle();
      q('record-save')!.click();
      await settle();

      expect(q('bill-printed-TVA19-error')?.textContent).toContain(
        'Ce montant s’écarte de plus de 0,002 de ce que donne le taux.',
      );
      expect(document.activeElement).toBe(q('bill-printed-TVA19'));
    });

    it('keeps offering a line past fifty: how many a bill holds is the operator’s, said by the API at save', async () => {
      optionsState.set(offered);
      expense.set(draft);
      await open('e1');

      for (let at = 1; at <= 50; at++) {
        q('bill-add-line')!.click();
        await settle();
      }

      expect(bill().controls.lines.length).toBe(51);
      expect((q('bill-add-line') as HTMLButtonElement).disabled).toBe(false);
    });

    it('enters a bill at two rates with FODEC and the stamp, and saves the amount it prints', async () => {
      optionsState.set(offered);
      expense.set(draft);
      await open('e1');

      type('bill-line-0-net', '1000');
      bill().controls.lines.at(0).controls.taxComponentIds.setValue(['t1', 'tf']);
      q('bill-add-line')!.click();
      await settle();
      type('bill-line-1-net', '200');
      bill().controls.lines.at(1).controls.taxComponentIds.setValue(['t7']);
      (q('bill-charge-s1')?.querySelector('input') as HTMLInputElement).click();
      type('bill-printed-TVA19', '191,9');
      await settle();
      // Each net, each line's rates, the line added, the stamp and the printed amount.
      expect(q('record-changes')?.getAttribute('data-count')).toBe('6');

      q('record-save')!.click();
      await settle();
      expect(facade.reviseExpense).toHaveBeenCalledWith(
        'c1',
        'e1',
        expect.objectContaining({
          lines: [
            { amountNet: '1000', taxComponentIds: ['t1', 'tf'] },
            { amountNet: '200', taxComponentIds: ['t7'] },
          ],
          documentTaxComponentIds: ['s1'],
          printedTaxes: [{ code: 'TVA19', amount: '191.9' }],
        }),
        1,
      );
    });

    it('starts a new expense with the stamp unticked, and creates it with its lines', async () => {
      optionsState.set(offered);
      vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      await open(undefined);
      expect(bill().controls.charges.value).toEqual([]);
      expect(q('bill-printed-TVA19')).toBeNull();

      type('field-description', 'Fournitures');
      type('bill-line-0-gross', '50');
      await settle();
      q('record-save')!.click();
      await settle();
      expect(facade.createExpense).toHaveBeenCalledWith(
        'c1',
        expect.objectContaining({
          lines: [{ amountNet: '50.000', taxComponentIds: [] }],
          documentTaxComponentIds: [],
          printedTaxes: [],
        }),
      );
    });

    // docs/SPEC.md § 7: a new expense asks its bill's amounts taxes included, a saved draft opens on its nets.
    it("works a new expense's net out of the receipt's total, the stamp included, whatever is typed first", async () => {
      optionsState.set(offered);
      vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      await open(undefined);
      expect(q('bill-mode')?.getAttribute('data-mode')).toBe('gross');
      expect(q('bill-hint')?.textContent?.trim()).toBe('expenses.bill.hint_gross');
      expect(q('bill-line-0-net')).toBeNull();

      type('field-description', 'Café');
      type('bill-line-0-gross', '12,9');
      bill().controls.lines.at(0).controls.taxComponentIds.setValue(['t1']);
      (q('bill-charge-s1')?.querySelector('input') as HTMLInputElement).click();
      await settle();
      expect(bill().controls.lines.at(0).controls.amountNet.value).toBe('10.000');
      expect(q('bill-line-0-gross-hint')?.textContent?.trim()).toBe('expenses.bill.gross_hint');

      // A second line takes the stamp out of the first one's total; its net stays, and comes back with it.
      q('bill-add-line')!.click();
      await settle();
      expect((q('bill-line-0-gross') as HTMLInputElement).value).toBe('11,900');
      q('bill-line-1-remove')!.click();
      await settle();
      expect((q('bill-line-0-gross') as HTMLInputElement).value).toBe('12,900');
      expect(bill().controls.lines.at(0).controls.amountNet.value).toBe('10.000');

      q('record-save')!.click();
      await settle();
      expect(facade.createExpense).toHaveBeenCalledWith(
        'c1',
        expect.objectContaining({
          lines: [{ amountNet: '10.000', taxComponentIds: ['t1'] }],
          documentTaxComponentIds: ['s1'],
        }),
      );
    });

    /** The rate and the stamp as revised elsewhere, under the same ids. */
    const revised: ExpenseOptions = {
      ...offered,
      taxes: offered.taxes.map((tax) => (tax.id === 't1' ? { ...tax, rate: '13.000' } : tax)),
      charges: [{ ...offered.charges[0]!, amount: '0.600' }],
    };

    it("keeps the receipt's total typed when its rate or its stamp is revised elsewhere, its net worked out again", async () => {
      optionsState.set(offered);
      vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      await open(undefined);
      type('field-description', 'Café');
      type('bill-line-0-gross', '119');
      bill().controls.lines.at(0).controls.taxComponentIds.setValue(['t1']);
      await settle();
      expect(bill().controls.lines.at(0).controls.amountNet.value).toBe('100.000');

      optionsState.set({ ...offered, taxes: revised.taxes });
      await settle();
      expect((q('bill-line-0-gross') as HTMLInputElement).value).toBe('119');
      expect(bill().controls.lines.at(0).controls.amountNet.value).toBe('105.310');

      (q('bill-charge-s1')?.querySelector('input') as HTMLInputElement).click();
      type('bill-line-0-gross', '12,3');
      await settle();
      expect(bill().controls.lines.at(0).controls.amountNet.value).toBe('10.000');
      optionsState.set(revised);
      await settle();
      expect(bill().controls.lines.at(0).controls.amountNet.value).toBe('10.354');

      q('record-save')!.click();
      await settle();
      expect(facade.createExpense).toHaveBeenCalledWith(
        'c1',
        expect.objectContaining({ lines: [{ amountNet: '10.354', taxComponentIds: ['t1'] }] }),
      );
    });

    it('says again what a saved net comes to when its rate is revised elsewhere, the net left as saved', async () => {
      optionsState.set(offered);
      expense.set(draft);
      await open('e1');
      await chooseMode('gross');
      expect((q('bill-line-0-gross') as HTMLInputElement).value).toBe('119,000');

      optionsState.set(revised);
      await settle();
      expect((q('bill-line-0-gross') as HTMLInputElement).value).toBe('113,000');
      expect(bill().controls.lines.at(0).controls.amountNet.value).toBe('100.000');
      expect(q('record-changes')).toBeNull();
    });

    it('keeps the net worked out while a rate it carries is no longer offered', async () => {
      optionsState.set(offered);
      await open(undefined);
      type('bill-line-0-gross', '119');
      bill().controls.lines.at(0).controls.taxComponentIds.setValue(['t1']);
      await settle();

      optionsState.set({ ...offered, taxes: offered.taxes.filter((tax) => tax.id !== 't1') });
      await settle();
      expect(bill().controls.lines.at(0).controls.amountNet.value).toBe('100.000');
    });

    it("says a stamp by its company's own name, even one the texts hold words under", async () => {
      optionsState.set({ ...offered, charges: [{ ...offered.charges[0]!, name: 'expenses' }] });
      expense.set({ ...draft, documentTaxComponentIds: ['s1', 's-retired'] });
      await open('e1');
      expect(q('bill-charge-s1')?.querySelector('bdi')?.textContent).toBe('expenses');
      expect(q('bill-charge-s1')?.textContent).not.toContain('[object Object]');
      // One no longer offered is said in the screen's words.
      expect(q('bill-charge-s-retired')?.textContent).toContain('expenses.bill.charge_retired');
    });

    it("keeps each line's total typed taxes included when a line comes or goes, for a person who keeps totals", async () => {
      TestBed.inject(SettingsFacade).set(PRESENTATION.expenseLineChange, 'totals');
      optionsState.set(offered);
      vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      await open(undefined);
      type('bill-line-0-gross', '12,9');
      bill().controls.lines.at(0).controls.taxComponentIds.setValue(['t1']);
      (q('bill-charge-s1')?.querySelector('input') as HTMLInputElement).click();
      await settle();
      expect(bill().controls.lines.at(0).controls.amountNet.value).toBe('10.000');

      // A second line takes the stamp out of the first one's total: the total typed stays, its net is worked out again.
      q('bill-add-line')!.click();
      await settle();
      expect((q('bill-line-0-gross') as HTMLInputElement).value).toBe('12,9');
      expect(bill().controls.lines.at(0).controls.amountNet.value).toBe('10.840');
      q('bill-line-1-remove')!.click();
      await settle();
      expect((q('bill-line-0-gross') as HTMLInputElement).value).toBe('12,9');
      expect(bill().controls.lines.at(0).controls.amountNet.value).toBe('10.000');
    });

    it('takes each rate of a bill at several rates taxes included, the stamp left out', async () => {
      optionsState.set(offered);
      vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      await open(undefined);
      (q('bill-charge-s1')?.querySelector('input') as HTMLInputElement).click();
      q('bill-add-line')!.click();
      await settle();
      type('bill-line-0-gross', '1201,9');
      bill().controls.lines.at(0).controls.taxComponentIds.setValue(['t1', 'tf']);
      type('bill-line-1-gross', '214');
      bill().controls.lines.at(1).controls.taxComponentIds.setValue(['t7']);
      await settle();
      expect(bill().controls.lines.at(0).controls.amountNet.value).toBe('1000.000');
      expect(bill().controls.lines.at(1).controls.amountNet.value).toBe('200.000');
    });

    it('opens a saved draft on its nets, and switching to taxes included and back changes nothing', async () => {
      optionsState.set(offered);
      expense.set({ ...draft, documentTaxComponentIds: ['s1'] });
      await open('e1');
      expect(q('bill-mode')?.getAttribute('data-mode')).toBe('net');
      expect(q('bill-hint')?.textContent?.trim()).toBe('expenses.bill.hint');
      expect((q('bill-line-0-net') as HTMLInputElement).value).toBe('100,000');

      await chooseMode('gross');
      // One line: the receipt's total, the stamp in it.
      expect((q('bill-line-0-gross') as HTMLInputElement).value).toBe('120,000');
      await chooseMode('net');
      expect(bill().controls.lines.at(0).controls.amountNet.value).toBe('100.000');
      expect(q('record-changes')).toBeNull();

      // A net changed before tax is what the total says once switched back.
      type('bill-line-0-net', '200');
      await chooseMode('gross');
      expect((q('bill-line-0-gross') as HTMLInputElement).value).toBe('239,000');

      // Another person's save rebuilds the bill: the amounts stay typed taxes included.
      await chooseMode('net');
      q('record-revert')!.click();
      await chooseMode('gross');
      facade.loadExpense.mockImplementation(async () => {
        expense.set({
          ...draft,
          documentTaxComponentIds: ['s1'],
          lines: [{ ...draft.lines[0]!, amountNet: '150.000' }],
        });
      });
      await announceSaved('expense', 'e1');
      await settle();
      expect(q('bill-mode')?.getAttribute('data-mode')).toBe('gross');
      expect((q('bill-line-0-gross') as HTMLInputElement).value).toBe('179,500');
    });

    it('refuses a total the stamp alone reaches, and one that is not an amount, before asking the API', async () => {
      optionsState.set(offered);
      await open(undefined);
      (q('bill-charge-s1')?.querySelector('input') as HTMLInputElement).click();
      type('field-description', 'Café');
      type('bill-line-0-gross', '12,9');
      type('bill-line-0-gross', '1');
      await settle();
      q('record-save')!.click();
      await settle();
      expect(facade.createExpense).not.toHaveBeenCalled();
      expect(q('bill-line-0-gross-error')?.textContent).toContain('expenses.bill.gross_charges');

      type('bill-line-0-gross', '');
      await settle();
      expect(q('bill-line-0-gross-error')?.textContent).toContain('expenses.bill.gross_required');
    });

    it('refuses two VAT rates on one line, and a line removed, before asking the API', async () => {
      optionsState.set(offered);
      expense.set(draft);
      await open('e1');
      bill().controls.lines.at(0).controls.taxComponentIds.setValue(['t1', 't7']);
      bill().controls.lines.at(0).controls.taxComponentIds.markAsTouched();
      await settle();
      expect(q('bill-line-0-taxes-error')?.textContent).toContain('expenses.bill.one_vat');

      q('record-save')!.click();
      await settle();
      expect(facade.reviseExpense).not.toHaveBeenCalled();

      // The last line stays: a bill is never left with none.
      expect(q('bill-line-0-remove')).toBeNull();
      q('bill-add-line')!.click();
      await settle();
      q('bill-line-1-remove')!.click();
      await settle();
      expect(bill().controls.lines.length).toBe(1);
    });

    it('puts the saved bill back on « Rétablir »', async () => {
      expense.set(draft);
      await open('e1');
      type('bill-line-0-net', '250');
      await settle();
      expect(q('record-changes')?.getAttribute('data-count')).toBe('1');

      q('record-revert')!.click();
      await settle();
      expect((q('bill-line-0-net') as HTMLInputElement).value).toBe('100,000');
      expect(q('record-changes')).toBeNull();
    });

    it('shows each tax the bill charges, and the amount worked out where the bill prints another', async () => {
      optionsState.set(offered);
      expense.set({
        ...draft,
        printedTaxes: [{ code: 'TVA19', amount: '19.001' }],
        documentTaxComponentIds: ['s1'],
        taxes: [
          { ...draft.taxes[0]!, amount: '19.001' },
          {
            code: 'TIMBRE',
            kind: 'fixed_document',
            rate: null,
            base: null,
            workedOut: '1.000',
            amount: '1.000',
          },
        ],
      });
      await open('e1');
      const vat = q('expense-tax-TVA19')?.textContent?.replace(/\s/g, '');
      expect(vat).toContain('19,001');
      expect(vat).toContain('19,000');
      expect(q('expense-tax-TIMBRE')?.textContent).toContain('Timbre fiscal');
    });

    it('takes the saved bill another person changed while nothing is typed here, and asks when both changed it', async () => {
      expense.set(draft);
      await open('e1');
      facade.loadExpense.mockImplementation(async () => {
        expense.set({ ...draft, lines: [{ ...draft.lines[0]!, amountNet: '150.000' }] });
      });
      await announceSaved('expense', 'e1');
      await settle();
      expect((q('bill-line-0-net') as HTMLInputElement).value).toBe('150,000');

      type('bill-line-0-net', '175');
      await settle();
      facade.loadExpense.mockImplementation(async () => {
        expense.set({ ...draft, lines: [{ ...draft.lines[0]!, amountNet: '160.000' }] });
      });
      await announceSaved('expense', 'e1');
      await settle();
      expect(q('field-conflict-bill')).not.toBeNull();
      expect((q('bill-line-0-net') as HTMLInputElement).value).toBe('175');
    });

    it('shows a recorded bill as it reads, with nothing to change', async () => {
      expense.set({ ...draft, status: 'recorded' });
      await open('e1');
      expect(q('bill-line-0-net')).toBeNull();
      expect(q('bill-add-line')).toBeNull();
      expect(q('bill-line-0')?.textContent).toContain('100,000');
      expect(q('bill-line-0')?.textContent).toContain('TVA');
    });
  });

  // docs/SPEC.md § 7, 2026-10-15 17:46: a variable one drafts flagged « montant à vérifier » until someone records it.
  it('flags a draft whose amount is to check against the bill, and says what to do with it', async () => {
    expense.set({ ...draft, amountToCheck: true });
    await open('e1');

    expect(q('expense-amount-to-check')?.textContent).toContain('expenses.amount_to_check');
    expect(q('expense-amount-to-check-hint')?.textContent).toContain(
      'expenses.amount_to_check_hint',
    );

    expense.set({ ...draft, amountToCheck: false });
    await settle();
    expect(q('expense-amount-to-check')).toBeNull();
  });

  it('makes an expense recurring from its bar, each month on its first day’s date unless told otherwise', async () => {
    expense.set({ ...draft, status: 'recorded' });
    await open('e1');

    // A button beside the bar on a wide screen; the bar folds it into its « ⋮ » on a phone.
    q('record-make-recurring')!.click();
    // The schedule's words are opened before the dialog: it waits for them.
    const confirm = await vi.waitFor(() => {
      const button = document.body.querySelector<HTMLElement>(
        '[data-testid="recurring-expense-dialog-confirm"]',
      );
      expect(button).not.toBeNull();
      return button!;
    });
    expect(
      document.body.querySelector('app-recurring-expense-dialog [data-testid="dialog-subject"]')
        ?.textContent,
    ).toContain('Gasoil');
    confirm.click();
    await settle();

    await vi.waitFor(() => expect(recurring.create).toHaveBeenCalled());
    const [companyId, made] = recurring.create.mock.calls[0] as [string, Record<string, unknown>];
    const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'America/New_York' }).format(
      new Date(),
    );
    expect(companyId).toBe('c1');
    expect(made).toEqual({
      modelExpenseId: 'e1',
      schedule: {
        unit: 'month',
        every: 1,
        anchor: 'date',
        monthDay: Number(today.slice(8, 10)),
        ordinal: null,
        weekday: null,
      },
      startsOn: today,
      endsOn: null,
      variableAmount: false,
    });
    await vi.waitFor(() => expect(successToasts()).toContain('expenses.recurring.made'));
  });

  it('keeps « Rendre récurrente » open on a refused day, and opens it once however often it is pressed', async () => {
    expense.set({ ...draft, status: 'recorded' });
    recurring.create.mockRejectedValueOnce(
      new RecurringExpenseRefused('invalid', [
        { field: 'startsOn', reason: 'unheard_of', params: {} },
      ]),
    );
    await open('e1');

    q('record-make-recurring')!.click();
    q('record-make-recurring')!.click();
    const shown = (testId: string) =>
      document.body.querySelectorAll<HTMLElement>(`[data-testid="${testId}"]`);
    await vi.waitFor(() =>
      expect(shown('recurring-expense-dialog-confirm').length).toBeGreaterThan(0),
    );
    await settle();
    expect(shown('recurring-expense-dialog-confirm')).toHaveLength(1);

    shown('recurring-expense-dialog-confirm')[0].click();
    await vi.waitFor(() =>
      expect(document.body.querySelector('[data-testid="field-error-startsOn"]')).not.toBeNull(),
    );
    expect(shown('recurring-expense-dialog-confirm')).toHaveLength(1);
    expect(successToasts()).toEqual([]);
  });

  it('offers no « Rendre récurrente » while the company has no recurring expenses, nor to a reader', async () => {
    auth.hasModule.mockImplementation((module: string) => module !== 'recurring_expenses');
    expense.set(draft);
    await open('e1');

    expect(q('record-make-recurring')).toBeNull();

    auth.hasModule.mockReturnValue(true);
    auth.hasPermission.mockReturnValue(false);
    fixture.destroy();
    await open('e1');
    expect(q('record-make-recurring')).toBeNull();
  });

  it('offers « Réessayer » only after a read failed, never under a refused save, and reads again as on opening', async () => {
    await open('e1');
    error.set('network');
    await settle();
    expect(q('expense-error')).not.toBeNull();
    expect(q('expense-retry')).toBeNull();

    readFailed.set(true);
    await settle();
    const before = facade.loadExpense.mock.calls.length;
    q('expense-retry')!.click();

    expect(facade.loadExpense).toHaveBeenCalledTimes(before + 1);
  });

  it('reads again the vendor a failed read left unnamed, with the expense « Réessayer » reads', async () => {
    const saved = { ...draft, vendorId: 'v1', vendorName: 'Sotumag' };
    facade.pickVendors.mockResolvedValueOnce([]);
    expense.set(saved);
    await open('e1');
    const shown = () => (q('field-vendorId') as HTMLInputElement).value;
    expect(shown()).toBe('');
    error.set('network');
    readFailed.set(true);
    await settle();
    facade.loadExpense.mockImplementationOnce(async () => expense.set({ ...saved }));

    q('expense-retry')!.click();
    await settle();
    await settle();

    expect(shown()).toContain('Sotumag');
  });

  it('takes what « Réessayer » read of the open expense into its form, and counts nothing nobody typed', async () => {
    expense.set(draft);
    await open('e1');
    readFailed.set(true);
    error.set('network');
    await settle();
    facade.loadExpense.mockImplementationOnce(async () =>
      expense.set({ ...draft, version: 2, reference: 'FA-77' }),
    );

    q('expense-retry')!.click();
    await settle();
    await settle();

    expect((q('field-reference') as HTMLInputElement).value).toBe('FA-77');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
  });

  it('asks once about what is typed before duplicating, and copies nothing for whoever stays', async () => {
    const asked = vi
      .spyOn(TestBed.inject(UnsavedChanges), 'confirmLeave')
      .mockReturnValue(of(false));
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    expense.set(draft);
    await open('e1');
    type('field-description', 'Saisi');
    await settle();
    const duplicate = TestBed.inject(ScreenActions)
      .actions()
      .find((each) => each.id === 'duplicate');

    duplicate!.run!();
    // Pressed again before the question is answered: the first press's question stands.
    duplicate!.run!();
    await settle();
    expect(asked).toHaveBeenCalledOnce();
    expect(facade.duplicateExpense).not.toHaveBeenCalled();
    expect((q('field-description') as HTMLInputElement).value).toBe('Saisi');

    asked.mockReturnValue(of(true));
    duplicate!.run!();
    await settle();
    expect(facade.duplicateExpense).toHaveBeenCalledWith('c1', 'e1');
    await vi.waitFor(() => expect(navigate).toHaveBeenCalled());
  });

  it('names the vendor the form holds, picked and not saved yet, when the expense is read again', async () => {
    expense.set({ ...draft, vendorId: null, vendorName: null });
    await open('e1');
    await pick('field-vendorId', 'FRN-1 · Sotumag');

    // As attaching a receipt does: the same expense, read again.
    expense.set({ ...draft, vendorId: null, vendorName: null, attachmentCount: 2 });
    await settle();

    expect((q('field-vendorId') as HTMLInputElement).value).toBe('FRN-1 · Sotumag');
  });

  it('puts a new expense back to what its form opened on, its bill with it', async () => {
    await open(undefined);
    const date = (q('field-date') as HTMLInputElement).value;
    type('field-description', 'Café');
    type('bill-line-0-gross', '12');
    await settle();

    q('record-revert')!.click();
    await settle();

    expect((q('field-description') as HTMLInputElement).value).toBe('');
    expect((q('field-date') as HTMLInputElement).value).toBe(date);
    expect((q('bill-line-0-gross') as HTMLInputElement).value).toBe('');
    expect(q('record-changes')).toBeNull();
  });

  it('keeps what is typed, the bill included, when a category is renamed elsewhere', async () => {
    expense.set(draft);
    await open('e1');
    type('field-description', 'Gasoil du camion');
    type('bill-line-0-net', '80');
    await settle();

    optionsState.set({
      ...options,
      categories: [
        { id: 'k1', name: 'Véhicules', parentId: null },
        { id: 'k2', name: 'Essence', parentId: 'k1' },
      ],
    });
    await settle();

    expect((q('field-description') as HTMLInputElement).value).toBe('Gasoil du camion');
    expect((q('bill-line-0-net') as HTMLInputElement).value).toBe('80');
  });
});
