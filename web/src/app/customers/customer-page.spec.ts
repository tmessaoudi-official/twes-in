// SPDX-License-Identifier: AGPL-3.0-or-later
import type { CustomFieldDefinition } from '../shared/custom-fields/custom-fields-types';

import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { computed, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import type { FieldRefusal } from '../shared/form/field-refusals';
import type { UnreadPart } from '../shared/errors/unknown-refusal';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { ScreenActions } from '../shared/actions/screen-actions';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { CustomerPage } from './customer-page';
import { CustomerStatementFacade } from './customer-statement-facade';
import { CustomerAccountFacade } from './customer-account-facade';
import { CustomersFacade } from './customers-facade';
import { PartySettings } from './party-settings-facade';
import type { SettingRow } from '../shared/settings/settings-types';
import type {
  ContactRow,
  CustomerGroupRow,
  CustomerOptions,
  CustomerRow,
  CustomersError,
} from './customers-types';
import { Feedback } from '../shared/feedback/feedback';
import { RecordDeletes } from '../shared/records/record-deletes';
import { LiveChanges, type LiveChange } from '../shared/realtime/live-changes';
import { ChangeReach } from '../shared/change-reach/change-reach';
import { ChangeReachApi } from '../shared/change-reach/change-reach-api';
import type { FormValues } from '../shared/form/form-types';
import {
  offeredNext,
  provideQuietFeedback,
  failureToasts,
  type RecordedFeedback,
  successToasts,
} from '../shared/testing/feedback';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      check: { identifier_named: 'Manque : {{identifier}}' },
      customers: {
        errors: { number_taken: 'Un autre client porte déjà ce numéro.' },
        tabs: {
          record: 'Fiche',
          defaults: 'Valeurs par défaut',
          contacts: 'Contacts',
          statement: 'Relevé',
        },
        contacts: { delete_named: 'Supprimer {{name}}' },
      },
      live: { changed_by: '{{name}} a modifié cette fiche pendant votre saisie.' },
      import: {
        rejections: {
          invalid_email: 'E-mail refusé.',
          identifier_checksum: 'Ce numéro d’immatriculation est mal formé.',
          invalid_value: 'Valeur refusée.',
          name_required: 'Un contact a un prénom ou un nom : remplissez l’un des deux.',
        },
      },
    });
  }
}

const options: CustomerOptions = {
  countryCode: 'TN',
  identifiers: [
    {
      key: 'matricule_fiscal',
      label: 'Matricule fiscal',
      pattern: '^[0-9]{7}[A-Z]/[A-Z]/[A-Z]/[0-9]{3}$',
      requiredForBusiness: true,
    },
  ],
  regimes: [{ code: 'standard', label: 'Régime normal', excludedFamilies: [] }],
  taxes: [{ id: 't1', code: 'TVA19', name: 'TVA 19 %', family: 'vat' }],
  retiredTaxes: [{ id: 't-old', code: 'TVA13', name: 'TVA 13 %', family: 'vat' }],
};
const carthage: CustomerRow = {
  id: 'k1',
  version: 1,
  number: 'CLI-0001',
  kind: 'company',
  customerGroupId: null,
  taxRegime: 'standard',
  name: 'Carthage Conseil',
  legalName: null,
  identifiers: { matricule_fiscal: '1234567A/B/M/000' },
  email: null,
  phone: null,
  website: null,
  billingAddress: { line1: null, line2: null, postalCode: null, city: 'Tunis', countryCode: 'TN' },
  shippingAddress: null,
  defaultTaxComponentIds: ['t1'],
  defaultDiscountRate: null,
  notes: null,
  isActive: true,
  customFields: {},
  mergedInto: null,
  toCheck: false,
  checkNote: null,
  checkReasons: [],
  missingIdentifiers: [],
};
const leila: ContactRow = {
  id: 'p1',
  firstName: 'Leila',
  lastName: 'Ben Salah',
  email: 'leila@carthage.tn',
  phone: null,
  role: 'Comptable',
  isPrimary: true,
  version: 1,
};

describe('CustomerPage', () => {
  const error = signal<CustomersError | null>(null);
  const contacts = signal<readonly ContactRow[]>([leila]);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const customer = signal<CustomerRow | null>(null);
  const customFields = signal<readonly CustomFieldDefinition[]>([]);
  const optionsSignal = signal<CustomerOptions | null>(options);
  const readFailed = signal(false);
  const unreadParts = signal<readonly UnreadPart[]>([]);
  const facade = {
    options: optionsSignal.asReadonly(),
    groups: signal<readonly CustomerGroupRow[]>([]).asReadonly(),
    customer: customer.asReadonly(),
    contacts: contacts.asReadonly(),
    loadContacts: vi.fn(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: readFailed.asReadonly(),
    refusals: refusals.asReadonly(),
    loadCustomer: vi.fn(),
    createCustomer: vi.fn(),
    reviseCustomer: vi.fn(),
    addContact: vi.fn(),
    reviseContact: vi.fn(),
    clearError: vi.fn(),
    customFields: customFields.asReadonly(),
    unreadParts: unreadParts.asReadonly(),
    customFieldsUnread: computed(
      () =>
        unreadParts().some((part) => part.unread === 'custom_fields') &&
        customFields().length === 0,
    ),
  };
  const modules = new Set<string>(['customers', 'invoices']);
  const auth = {
    me: () => ({
      user: { id: 'u1' },
      company: { id: 'c1', name: 'Acme' },
      plannedModules: [
        { key: 'mailing', planned: 'v1' },
        { key: 'whatsapp', planned: 'v1' },
        { key: 'quotes', planned: 'v1' },
      ],
    }),
    hasPermission: vi.fn(),
    hasModule: (module: string) => modules.has(module),
  };
  const partySettings = {
    rows: signal<readonly SettingRow[]>([]).asReadonly(),
    busy: signal(false).asReadonly(),
    error: signal(null).asReadonly(),
    readFailed: signal(false).asReadonly(),
    refusals: signal([]).asReadonly(),
    load: vi.fn(),
    refresh: vi.fn(async () => undefined),
    save: vi.fn(),
    reset: vi.fn(),
    clearError: vi.fn(),
  };
  const deletes = { remove: vi.fn() };
  let heard: { kinds: readonly string[]; handler: (changes: readonly LiveChange[]) => void }[] = [];
  const live = {
    on: (kinds: readonly string[], handler: (changes: readonly LiveChange[]) => void) =>
      heard.push({ kinds, handler }),
    reloadOn: vi.fn(),
    onReconnected: vi.fn(),
    onReadAgain: vi.fn(),
  };
  /** Another person's save of this customer arrives: the API now holds `saved`. */
  async function savedElsewhere(saved: CustomerRow): Promise<void> {
    facade.loadCustomer.mockImplementationOnce(async () => customer.set(saved));
    for (const listener of heard.filter((entry) => entry.kinds.includes('customer'))) {
      listener.handler([
        {
          kind: 'customer',
          id: saved.id,
          action: 'customer.revised',
          actor: { id: 'u2', name: 'Nadia' },
        },
      ]);
    }
    await vi.waitFor(() => expect(facade.loadCustomer).toHaveBeenLastCalledWith('c1', saved.id));
    await settle();
  }
  let fixture: ComponentFixture<CustomerPage>;
  const asking = signal(false);
  const reach = { confirmed: vi.fn(), asking: asking.asReadonly() };
  const reachApi = { ofCustomerRegime: vi.fn() };

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  // A menu opens in the CDK overlay, which hangs off the body rather than the component.
  const inMenu = (testId: string): HTMLElement | null =>
    document.body.querySelector(
      `.cdk-overlay-container [data-testid="${testId}"]`,
    ) as HTMLElement | null;

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  /** A long record is in tabs, so reaching a section means opening its tab, as a person does. */
  function tabLabels(): string[] {
    return Array.from(
      fixture.nativeElement.querySelectorAll('[role="tab"]') as NodeListOf<HTMLElement>,
    ).map((tab) => (tab.textContent ?? '').trim());
  }

  function tabOnView(): string {
    const tab: HTMLElement = fixture.nativeElement.querySelector(
      '[role="tab"][aria-selected="true"]',
    );
    return (tab.textContent ?? '').trim();
  }

  async function openTab(label: string): Promise<void> {
    const tab = Array.from(
      fixture.nativeElement.querySelectorAll('[role="tab"]') as NodeListOf<HTMLElement>,
    ).find((candidate) => (candidate.textContent ?? '').includes(label));
    tab!.click();
    await settle();
  }

  function type(testId: string, value: string): void {
    const input = q(testId) as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }

  const statementFacade = {
    statement: signal(null),
    error: signal(null),
    readFailed: signal(false).asReadonly(),
    busy: signal(false),
    load: vi.fn().mockResolvedValue(undefined),
    pdfUrl: vi.fn().mockReturnValue('/pdf'),
  };
  const accountFacade = {
    account: signal(null),
    error: signal(null),
    readFailed: signal(false).asReadonly(),
    load: vi.fn().mockResolvedValue(undefined),
  };

  async function open(customerId: string | undefined): Promise<void> {
    fixture = TestBed.createComponent(CustomerPage);
    if (customerId !== undefined) {
      fixture.componentRef.setInput('customerId', customerId);
    }
    await settle();
  }

  beforeEach(() => {
    readFailed.set(false);
    heard = [];
    error.set(null);
    refusals.set([]);
    customer.set(null);
    customFields.set([]);
    unreadParts.set([]);
    optionsSignal.set(options);
    facade.loadCustomer.mockReset().mockResolvedValue(undefined);
    // As the real facade does: what it created becomes the record on screen. A stub that skipped this would
    // leave the page comparing its form against nothing, which is not what production does.
    facade.createCustomer.mockReset().mockImplementation(async () => {
      const created = { ...carthage, id: 'k9' };
      customer.set(created);
      return created;
    });
    facade.reviseCustomer.mockReset().mockResolvedValue(carthage);
    asking.set(false);
    reach.confirmed.mockReset().mockResolvedValue(true);
    reachApi.ofCustomerRegime.mockReset().mockResolvedValue({ uses: [], lacking: [] });
    facade.addContact.mockReset().mockResolvedValue(true);
    facade.reviseContact.mockReset().mockResolvedValue(true);
    facade.loadContacts.mockReset().mockResolvedValue(undefined);
    contacts.set([leila]);
    auth.hasPermission.mockReset().mockReturnValue(true);
    modules.clear();
    ['customers', 'invoices'].forEach((each) => modules.add(each));
    partySettings.load.mockReset().mockResolvedValue(undefined);
    deletes.remove.mockReset().mockResolvedValue(true);
    TestBed.configureTestingModule({
      imports: [CustomerPage],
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
        { provide: CustomersFacade, useValue: facade },
        { provide: ChangeReach, useValue: reach },
        { provide: ChangeReachApi, useValue: reachApi },
        { provide: CustomerStatementFacade, useValue: statementFacade },
        { provide: CustomerAccountFacade, useValue: accountFacade },
        { provide: LiveChanges, useValue: live },
        { provide: PartySettings, useValue: partySettings },
        { provide: AuthFacade, useValue: auth },
        { provide: RecordDeletes, useValue: deletes },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
  });

  afterEach(() => {
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  // docs/SPEC.md § 7, 2026-09-19 21:55: a page names nothing it has not loaded.
  it('titles a customer still loading as nothing, never as a new one', async () => {
    await open('k1');

    const title = q('customer-title');
    expect(title?.textContent?.trim()).toBe('');
    expect(title?.getAttribute('aria-hidden')).toBe('true');
  });

  it('titles the page for a new customer as new', async () => {
    await open(undefined);

    expect(q('customer-title')?.textContent).toContain('customers.new_title');
    expect(q('customer-title')?.getAttribute('aria-hidden')).toBeNull();
  });

  // docs/SPEC.md § 7, 2026-09-26 10:08 and 18:17 (row 150, slice 5).
  /** What the bar's « ⋮ » lists as coming (audit 2026-10-06 V-3: no longer a group in the bar). */
  async function plannedInMenu(): Promise<string[]> {
    const more = q('record-more');
    if (more === null) return [];
    more.click();
    await fixture.whenStable();
    fixture.detectChanges();
    return [
      ...document.body.querySelectorAll('.cdk-overlay-container [data-testid^="record-planned-"]'),
    ]
      .map((each) => each.getAttribute('data-testid') ?? '')
      .filter((id) => id !== 'record-planned-heading');
  }

  it('offers nothing planned while a customer is new', async () => {
    await open(undefined);
    expect(await plannedInMenu()).toEqual([]);
  });

  // The credit limit is built, so the « Plafond de crédit » once planned here is gone for good.
  it('offers nothing planned once a customer is open', async () => {
    customer.set(carthage);
    await open('k1');
    expect(await plannedInMenu()).toEqual([]);
  });

  it('saves what was typed while the first save was on its way into the record it made, before opening it', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    type('field-number', 'CLI-0009');
    type('field-name', 'Carthage Conseil');
    type('field-identifier__matricule_fiscal', '1234567A/B/M/000');
    await settle();
    facade.createCustomer.mockImplementationOnce(async () => {
      type('field-name', 'Carthage Conseil SARL');
      return { ...carthage, id: 'k9', version: 4 };
    });
    facade.reviseCustomer.mockResolvedValue({ ...carthage, id: 'k9', version: 4 });
    q('record-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(navigate).toHaveBeenCalledWith(['/customers', 'k9'], { replaceUrl: true }),
    );
    expect(facade.reviseCustomer).toHaveBeenCalledWith(
      'c1',
      'k9',
      expect.objectContaining({ number: 'CLI-0009', name: 'Carthage Conseil SARL' }),
      4,
    );
    expect(facade.reviseCustomer.mock.invocationCallOrder[0]).toBeLessThan(
      navigate.mock.invocationCallOrder.at(-1)!,
    );
  });

  it('creates a customer, then opens it by its identifier', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    expect(facade.loadCustomer).toHaveBeenCalledWith('c1', null);
    expect(q('customer-contacts')).toBeNull();
    expect(q('party-defaults')).toBeNull();

    type('field-number', 'CLI-0009');
    type('field-name', 'Carthage Conseil');
    type('field-identifier__matricule_fiscal', '1234567A/B/M/000');
    await settle();
    q('record-save')!.click();
    await settle();

    expect(facade.createCustomer).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({
        number: 'CLI-0009',
        kind: 'company',
        taxRegime: 'standard',
        identifiers: { matricule_fiscal: '1234567A/B/M/000' },
        billingAddress: expect.objectContaining({ countryCode: 'TN' }),
      }),
    );
    await vi.waitFor(() =>
      expect(navigate).toHaveBeenCalledWith(['/customers', 'k9'], { replaceUrl: true }),
    );
    expect(successToasts()).toContain('customers.saved');
    // And going to the record it just created is not leaving unsaved work: the leave guard added in row 45
    // otherwise asks, and holds the navigation on /customers/new (CI e2e, 2026-09-20).
    await new Promise((resolve) => {
      TestBed.inject(UnsavedChanges).confirmLeave().subscribe(resolve);
    }).then((allowed) => expect(allowed).toBe(true));
  });

  // docs/SPEC.md § 7, 2026-09-26, row 139: what was just done offers its next step, to whoever may take it.
  it('offers to invoice a customer just created, at a new invoice naming them', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    type('field-number', 'CLI-0009');
    type('field-name', 'Carthage Conseil');
    type('field-identifier__matricule_fiscal', '1234567A/B/M/000');
    await settle();
    q('record-save')!.click();
    await settle();
    await vi.waitFor(() => expect(offeredNext()?.key).toBe('customers.suggest.invoice'));

    offeredNext()!.run();
    expect(navigate).toHaveBeenLastCalledWith(['/invoices/new'], {
      queryParams: { billTo: 'k9' },
    });
  });

  it('offers no invoice for a customer created switched off, who is not invoiced', async () => {
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    facade.createCustomer.mockResolvedValueOnce({ ...carthage, id: 'k9', isActive: false });
    await open(undefined);
    type('field-number', 'CLI-0009');
    type('field-name', 'Carthage Conseil');
    type('field-identifier__matricule_fiscal', '1234567A/B/M/000');
    await settle();
    q('record-save')!.click();
    await settle();

    await vi.waitFor(() => expect(successToasts()).toContain('customers.saved'));
    expect(offeredNext()).toBeNull();
  });

  it('offers no invoice when the invoices module is off or invoicing is not allowed', async () => {
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    modules.delete('invoices');
    await open(undefined);
    type('field-number', 'CLI-0009');
    type('field-name', 'Carthage Conseil');
    type('field-identifier__matricule_fiscal', '1234567A/B/M/000');
    await settle();
    q('record-save')!.click();
    await settle();
    await vi.waitFor(() => expect(successToasts()).toContain('customers.saved'));
    expect(offeredNext()).toBeNull();

    modules.add('invoices');
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'invoice.write');
    await open(undefined);
    type('field-number', 'CLI-0010');
    type('field-name', 'Tunis Conseil');
    type('field-identifier__matricule_fiscal', '1234567A/B/M/000');
    await settle();
    q('record-save')!.click();
    await settle();
    await vi.waitFor(() => expect(successToasts()).toHaveLength(2));
    expect(offeredNext()).toBeNull();
  });

  it('puts the person on the first field in error when the bar saves a form that cannot be sent', async () => {
    await open(undefined);
    type('field-number', 'CLI-0010');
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

  it("sends what the company's custom fields were filled in with", async () => {
    customFields.set([
      {
        id: 'f1',
        entity: 'customer',
        key: 'sector',
        label: 'Secteur',
        type: 'text',
        required: false,
        choices: [],
        sortOrder: 0,
        isActive: true,
        version: 1,
      },
    ]);
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);

    type('field-number', 'CLI-0009');
    type('field-name', 'Carthage Conseil');
    type('field-identifier__matricule_fiscal', '1234567A/B/M/000');
    type('field-custom__sector', ' Gros ');
    await settle();
    q('record-save')!.click();
    await settle();

    expect(facade.createCustomer).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ customFields: { sector: 'Gros' } }),
    );
  });

  it('does not send a registration number of the wrong shape', async () => {
    await open(undefined);
    type('field-number', 'CLI-0009');
    type('field-name', 'Carthage Conseil');
    type('field-identifier__matricule_fiscal', '1234567');
    await settle();
    q('record-save')!.click();
    await settle();

    expect(facade.createCustomer).not.toHaveBeenCalled();
  });

  it('shows what another person saved on a quiet form, and says who changed it', async () => {
    customer.set(carthage);
    await open('k1');

    await savedElsewhere({ ...carthage, name: 'Carthage Conseil SARL' });

    expect((q('field-name') as HTMLInputElement).value).toBe('Carthage Conseil SARL');
    expect(q('field-wrapper-name')?.classList).toContain('twes-field-updated');
    expect(q('record-changed')).toBeNull();
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual({
      kind: 'notice',
      key: 'live.notice',
      params: { name: 'Nadia' },
    });
  });

  it('while typing, keeps the typed field, updates the others, and offers the saved version where both changed', async () => {
    customer.set(carthage);
    await open('k1');
    type('field-name', 'Carthage & associés');
    type('field-email', 'contact@carthage.tn');

    await savedElsewhere({ ...carthage, name: 'Carthage Conseil SARL', phone: '71 000 000' });

    expect((q('field-name') as HTMLInputElement).value).toBe('Carthage & associés');
    expect((q('field-phone') as HTMLInputElement).value).toBe('71 000 000');
    expect(q('record-changed')?.textContent).toContain('Nadia');
    expect(q('field-conflict-name')).not.toBeNull();
    expect(q('field-conflict-email')).toBeNull();

    q('field-take-theirs-name')!.click();
    await settle();
    expect((q('field-name') as HTMLInputElement).value).toBe('Carthage Conseil SARL');
    expect(q('field-conflict-name')).toBeNull();

    q('record-reload')!.click();
    await settle();
    expect((q('field-email') as HTMLInputElement).value).toBe('');
    expect(q('record-changed')).toBeNull();
  });

  it('names each number a customer lacks by its preset name, and the mark put on it with its note', async () => {
    customer.set({
      ...carthage,
      identifiers: {},
      toCheck: true,
      checkNote: 'à relancer',
      checkReasons: ['identifier_missing'],
      missingIdentifiers: ['matricule_fiscal', 'registre_commerce'],
    });
    await open('k1');

    expect(q('customer-check-marked')?.textContent).toContain('check.marked');
    expect(q('customer-check-note')?.textContent).toContain('à relancer');
    const reasons = [...(q('customer-check-reasons')?.querySelectorAll('li') ?? [])];
    expect(reasons.map((each) => each.getAttribute('data-reason'))).toEqual([
      'matricule_fiscal',
      'registre_commerce',
    ]);
    // A number the options do not name is said by its key rather than left out.
    expect(reasons.map((each) => each.textContent?.trim())).toEqual([
      'Manque : Matricule fiscal',
      'Manque : registre_commerce',
    ]);
  });

  it('says the reason alone while the options naming the numbers are not read', async () => {
    optionsSignal.set(null);
    customer.set({
      ...carthage,
      checkReasons: ['identifier_missing'],
      missingIdentifiers: [],
    });
    await open('k1');

    const reasons = [...(q('customer-check-reasons')?.querySelectorAll('li') ?? [])];
    expect(reasons.map((each) => each.getAttribute('data-reason'))).toEqual(['identifier_missing']);
  });

  it('shows nothing to check on a customer that lacks nothing and is not marked', async () => {
    customer.set(carthage);
    await open('k1');

    expect(q('customer-check')).toBeNull();
  });

  it('splits a long record into tabs, each holding its own section and its own save', async () => {
    // Design review finding 4: this page measured 3165 px with two saves below the first screen.
    customer.set(carthage);
    await open('k1');

    expect(q('customer-tabs')).not.toBeNull();
    expect(q('customer-tab-record')).not.toBeNull();
    expect(q('customer-form')).not.toBeNull();
    // A tab nobody has opened holds nothing yet, which is the point of splitting the page.
    expect(q('customer-contacts')).toBeNull();

    await openTab('Contacts');
    expect(q('customer-contacts')).not.toBeNull();

    // The defaults are their own panel with its own save; the bar beside the title saves the record.
    await openTab('Valeurs par défaut');
    expect(q('customer-tab-defaults')).not.toBeNull();
    expect(q('party-defaults')).not.toBeNull();
  });

  it("offers the customer's statement to whoever may read invoices, and reads it for this company and customer", async () => {
    customer.set(carthage);
    await open('k1');

    await openTab('Relevé');

    expect(q('customer-tab-statement')).not.toBeNull();
    expect(statementFacade.load).toHaveBeenLastCalledWith('c1', 'k1', { from: '', to: '' });
    expect(accountFacade.load).toHaveBeenLastCalledWith('c1', 'k1');
  });

  it('leaves the statement out when invoices may not be read, and for a customer still new', async () => {
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'invoice.read');
    customer.set(carthage);
    await open('k1');
    expect(tabLabels()).not.toContain('Relevé');

    auth.hasPermission.mockReturnValue(true);
    customer.set(null);
    await open(undefined);
    expect(tabLabels()).not.toContain('Relevé');
  });

  it('saves from the bar beside the title, which is inert until something changed', async () => {
    // Design review finding 4, measured: every long form's save sat below the first screen, this page at 3165 px
    // with two of them.
    customer.set(carthage);
    await open('k1');

    expect((q('record-save') as HTMLButtonElement).disabled).toBe(true);
    expect(q('record-changes')).toBeNull();
    expect(q('record-revert')).toBeNull();

    type('field-email', 'compta@carthage.tn');
    await settle();
    expect((q('record-save') as HTMLButtonElement).disabled).toBe(false);
    expect(q('record-changes')?.getAttribute('data-count')).toBe('1');

    // Typing it back to what was saved is not a change, whatever Angular's own `dirty` says.
    type('field-email', carthage.email ?? '');
    await settle();
    expect(q('record-changes')).toBeNull();
    expect((q('record-save') as HTMLButtonElement).disabled).toBe(true);
  });

  it('offers the same save to the keyboard, the palette and the "?" sheet, and nothing to a reader', async () => {
    // Row 106: this page declared nothing, so "s" saved nothing here, Ctrl K showed no "Sur cette page" group and
    // "?" said the page offered none — while the bar beside the title had a save button all along.
    customer.set(carthage);
    await open('k1');
    const screen = TestBed.inject(ScreenActions);

    const save = screen.forKey('s');
    expect(save?.id).toBe('save');
    expect(save?.disabled).toBe(true);
    expect(screen.actions().map((action) => action.id)).toEqual(['save', 'delete']);

    type('field-email', 'compta@carthage.tn');
    await settle();
    expect(screen.forKey('s')?.disabled).toBe(false);
    expect(screen.actions().map((action) => action.id)).toEqual(['save', 'revert', 'delete']);

    // The one declaration, so the keystroke saves exactly what the button saves.
    screen.forKey('s')?.run?.();
    await settle();
    expect(facade.reviseCustomer).toHaveBeenCalled();
  });

  it('offers a reader no save at all, by the same declaration the bar reads', async () => {
    auth.hasPermission.mockReturnValue(false);
    customer.set(carthage);
    await open('k1');

    expect(TestBed.inject(ScreenActions).forKey('s')).toBeUndefined();
    expect(q('record-save')).toBeNull();
  });

  it('puts every field back to what was saved, and nothing is left to save', async () => {
    customer.set(carthage);
    await open('k1');

    type('field-email', 'compta@carthage.tn');
    type('field-name', 'Carthage SA');
    await settle();
    expect(q('record-changes')?.getAttribute('data-count')).toBe('2');

    q('record-revert')!.click();
    await settle();

    expect((q('field-email') as HTMLInputElement).value).toBe(carthage.email ?? '');
    expect((q('field-name') as HTMLInputElement).value).toBe(carthage.name);
    expect(q('record-changes')).toBeNull();
    expect(facade.reviseCustomer).not.toHaveBeenCalled();
  });

  it('revises an existing customer and lists its contacts', async () => {
    customer.set(carthage);
    await open('k1');

    expect(facade.loadCustomer).toHaveBeenCalledWith('c1', 'k1');
    expect(partySettings.load).toHaveBeenCalledWith('c1', { customerId: 'k1' });
    expect((q('field-number') as HTMLInputElement).value).toBe('CLI-0001');
    await openTab('Contacts');
    expect(q('contact-leila@carthage.tn')?.textContent).toContain('Leila Ben Salah');

    type('field-email', 'compta@carthage.tn');
    // The save comes alive only once something changed, so the change has to be seen before it is clicked.
    await settle();
    q('record-save')!.click();
    await settle();

    expect(facade.reviseCustomer).toHaveBeenCalledWith(
      'c1',
      'k1',
      expect.objectContaining({ email: 'compta@carthage.tn', defaultTaxComponentIds: ['t1'] }),
      1,
    );
    expect(successToasts()).toContain('customers.saved');
    // The regime stays as it was: nothing is counted, nothing asked.
    expect(reach.confirmed).not.toHaveBeenCalled();
  });

  // The customer keeps a tax switched off since as a product does: a save of something else took it off, unsaid.
  it('saves a customer holding a tax switched off since with that tax, shown as switched off', async () => {
    customer.set({ ...carthage, defaultTaxComponentIds: ['t-old', 't1'] });
    await open('k1');
    expect(q('field-defaultTaxComponentIds')!.textContent).toContain('form.tax_switched_off');
    type('field-email', 'compta@carthage.tn');
    await settle();
    q('record-save')!.click();
    await settle();

    expect(facade.reviseCustomer).toHaveBeenCalledWith(
      'c1',
      'k1',
      expect.objectContaining({
        email: 'compta@carthage.tn',
        defaultTaxComponentIds: ['t1', 't-old'],
      }),
      1,
    );
  });

  it('reads a customer and its options again once a tax is renamed or switched off elsewhere', async () => {
    customer.set(carthage);
    await open('k1');
    const onTaxes = live.reloadOn.mock.calls.find(([kinds]) => kinds.includes('tax_component'));
    const reads = facade.loadCustomer.mock.calls.length;

    await onTaxes?.[1]();

    expect(facade.loadCustomer.mock.calls.slice(reads)).toEqual([['c1', 'k1']]);
  });

  it.each([
    ['customer_group', 'k1'],
    ['custom_field', 'k1'],
    ['customer_group', null],
    ['custom_field', null],
  ])('reads again what its form offers once a %s changes elsewhere (%s)', async (kind, id) => {
    customer.set(id === null ? null : carthage);
    await open(id ?? undefined);
    const heard = live.reloadOn.mock.calls.find(([kinds]) => kinds.includes(kind));
    const reads = facade.loadCustomer.mock.calls.length;

    await heard?.[1]();

    expect(facade.loadCustomer.mock.calls.slice(reads)).toEqual([['c1', id]]);
  });

  // FC#32: a customer's new tax regime counts the drafts it reaches before the save, and the person decides.
  it.each([
    [false, 0],
    [true, 1],
  ])(
    'asks before a new tax regime reaches the customer’s drafts (saved: %s)',
    async (yes, saves) => {
      reach.confirmed.mockImplementation(async (_change: string, read: () => unknown) => {
        await read();
        return yes;
      });
      customer.set(carthage);
      await open('k1');
      const page = fixture.componentInstance as unknown as {
        form(): { getRawValue(): FormValues } | null;
        save(values: FormValues): Promise<void>;
      };
      await page.save({ ...page.form()!.getRawValue(), taxRegime: 'exempt' });
      await settle();

      expect(reach.confirmed).toHaveBeenCalledWith(
        'customer_regime',
        expect.any(Function),
        expect.any(Function),
      );
      expect(reachApi.ofCustomerRegime).toHaveBeenCalledWith('c1', 'k1', 'exempt');
      expect(facade.reviseCustomer).toHaveBeenCalledTimes(saves);
    },
  );

  it('sends the version the question was asked about, so a save made meanwhile is not written over', async () => {
    let answer: (yes: boolean) => void = () => undefined;
    reach.confirmed.mockImplementation(() => new Promise<boolean>((resolve) => (answer = resolve)));
    customer.set(carthage);
    await open('k1');
    const page = fixture.componentInstance as unknown as {
      form(): { getRawValue(): FormValues } | null;
      save(values: FormValues): Promise<void>;
    };
    const saving = page.save({ ...page.form()!.getRawValue(), taxRegime: 'exempt' });
    await savedElsewhere({ ...carthage, email: 'direction@carthage.tn', version: 2 });
    expect((q('field-email') as HTMLInputElement).value).toBe('direction@carthage.tn');
    answer(true);
    await saving;

    expect(facade.reviseCustomer).toHaveBeenCalledWith(
      'c1',
      'k1',
      expect.objectContaining({ taxRegime: 'exempt' }),
      1,
    );
  });

  it('holds the save while the reach of a new regime is being asked, and asks nothing once the page is left', async () => {
    let wanted: () => boolean = () => false;
    reach.confirmed.mockImplementation(
      async (_change: string, _read: unknown, open: () => boolean) => {
        wanted = open;
        return false;
      },
    );
    customer.set(carthage);
    await open('k1');
    type('field-email', 'compta@carthage.tn');
    await settle();
    expect((q('record-save') as HTMLButtonElement).disabled).toBe(false);
    asking.set(true);
    await settle();
    expect((q('record-save') as HTMLButtonElement).disabled).toBe(true);

    asking.set(false);
    const page = fixture.componentInstance as unknown as {
      form(): { getRawValue(): FormValues } | null;
      save(values: FormValues): Promise<void>;
    };
    await page.save({ ...page.form()!.getRawValue(), taxRegime: 'exempt' });
    expect(wanted()).toBe(true);
    fixture.destroy();
    expect(wanted()).toBe(false);
  });

  it('sends back the custom values the customer was read with while its fields could not be read, so none is emptied', async () => {
    customer.set({ ...carthage, customFields: { sector: 'retail', legacy: 'A12' } });
    unreadParts.set([{ unread: 'custom_fields', code: 'not_found' }]);
    await open('k1');

    type('field-email', 'compta@carthage.tn');
    await settle();
    q('record-save')!.click();
    await settle();

    expect(facade.reviseCustomer).toHaveBeenCalledWith(
      'c1',
      'k1',
      expect.objectContaining({
        email: 'compta@carthage.tn',
        customFields: { sector: 'retail', legacy: 'A12' },
      }),
      1,
    );
  });

  // The API keeps a value resent as stored; the form refused it, and the record could no longer be saved at all.
  it('saves a customer holding a choice the company took off its field since, shown as taken off', async () => {
    customFields.set([
      {
        id: 'f1',
        entity: 'customer',
        key: 'sector',
        label: 'Secteur',
        type: 'choice',
        required: true,
        choices: ['A', 'B'],
        sortOrder: 0,
        isActive: true,
        version: 1,
      },
    ]);
    customer.set({ ...carthage, customFields: { sector: 'Grossiste' } });
    await open('k1');
    expect(q('field-custom__sector')!.textContent).toContain('form.choice_withdrawn');
    type('field-email', 'compta@carthage.tn');
    await settle();
    q('record-save')!.click();
    await settle();

    expect(facade.reviseCustomer).toHaveBeenCalledWith(
      'c1',
      'k1',
      expect.objectContaining({ customFields: { sector: 'Grossiste' } }),
      1,
    );
  });

  it('keeps what is typed when a quiet re-read could not read the fields it already holds, saying so in their section', async () => {
    customFields.set([
      {
        id: 'f1',
        entity: 'customer',
        key: 'sector',
        label: 'Secteur',
        type: 'text',
        required: false,
        choices: [],
        sortOrder: 0,
        isActive: true,
        version: 1,
      },
    ]);
    customer.set({ ...carthage, customFields: { sector: 'Retail' } });
    await open('k1');
    type('field-email', 'compta@carthage.tn');
    type('field-custom__sector', 'Gros');
    await settle();

    unreadParts.set([{ unread: 'custom_fields', code: 'not_found' }]);
    await settle();

    expect((q('field-email') as HTMLInputElement).value).toBe('compta@carthage.tn');
    expect((q('field-custom__sector') as HTMLInputElement).value).toBe('Gros');
    expect(q('section-unread-custom')?.textContent?.trim()).toBe('unread.custom_fields');
    expect(q('record-changes')?.getAttribute('data-count')).toBe('2');
    q('record-save')!.click();
    await settle();
    expect(facade.reviseCustomer).toHaveBeenCalledWith(
      'c1',
      'k1',
      expect.objectContaining({ customFields: { sector: 'Gros' } }),
      1,
    );
  });

  it('keeps what is typed when a quiet re-read could not read a company with no custom fields, the section saying so', async () => {
    customer.set({ ...carthage, customFields: { legacy: 'kept' } });
    await open('k1');
    type('field-email', 'compta@carthage.tn');
    await settle();
    expect(q('section-unread-custom')).toBeNull();

    unreadParts.set([{ unread: 'custom_fields', code: 'not_found' }]);
    await settle();

    expect((q('field-email') as HTMLInputElement).value).toBe('compta@carthage.tn');
    expect(q('section-unread-custom')?.textContent?.trim()).toBe('unread.custom_fields');
    q('record-save')!.click();
    await settle();
    expect(facade.reviseCustomer).toHaveBeenCalledWith(
      'c1',
      'k1',
      expect.objectContaining({ email: 'compta@carthage.tn', customFields: { legacy: 'kept' } }),
      1,
    );
  });

  it('says each part it could not read where the part would be, the customer and its group kept', async () => {
    customer.set({ ...carthage, customerGroupId: 'g1' });
    unreadParts.set([
      { unread: 'customer_groups', code: 'quota_spent' },
      { unread: 'custom_fields', code: 'not_found' },
    ]);
    await open('k1');

    expect((q('field-number') as HTMLInputElement).value).toBe('CLI-0001');
    expect(q('section-unread-custom')?.textContent?.trim()).toBe('unread.custom_fields');
    expect(q('field-unread-customerGroupId')?.textContent?.trim()).toBe('unread.customer_groups');
    expect(
      q('field-unread-customerGroupId')?.closest('[data-testid="field-wrapper-customerGroupId"]'),
    ).not.toBeNull();
  });

  it('sends a customer back in its group while the customer groups could not be read', async () => {
    customer.set({ ...carthage, customerGroupId: 'g1' });
    unreadParts.set([{ unread: 'customer_groups', code: 'quota_spent' }]);
    await open('k1');

    type('field-email', 'compta@carthage.tn');
    await settle();
    q('record-save')!.click();
    await settle();

    expect(facade.reviseCustomer).toHaveBeenCalledWith(
      'c1',
      'k1',
      expect.objectContaining({ email: 'compta@carthage.tn', customerGroupId: 'g1' }),
      1,
    );
  });

  it('holds a new customer while its custom fields could not be read, saying why, and creates none', async () => {
    unreadParts.set([{ unread: 'custom_fields', code: 'not_found' }]);
    await open(undefined);

    type('field-number', 'CLI-0009');
    type('field-name', 'Carthage Conseil');
    await settle();
    q('record-save')!.click();
    await settle();

    expect(facade.createCustomer).not.toHaveBeenCalled();
    expect(failureToasts()).toEqual(['unread.create_held']);
  });

  // A customer's phone, and its contacts', are read by its billing country as the API reads them (ruled 2026-10-29).
  it("starts the phone's country on the customer's billing country, and its contacts' too", async () => {
    customer.set({
      ...carthage,
      billingAddress: { ...carthage.billingAddress, countryCode: 'MA' },
    });
    await open('k1');
    expect(q('field-phone-country')?.textContent).toContain('+212');

    await openTab('Contacts');
    q('contact-add')!.click();
    await settle();
    expect(
      q('contact-form')?.querySelector('[data-testid="field-phone-country"]')?.textContent,
    ).toContain('+212');
  });

  it('opens the tab and the contact its address names, and the address follows both', async () => {
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/?tab=contacts&open=p1');
    await open('k1');
    expect(tabOnView()).toBe('Fiche');

    // The customer is read: its other tabs show, and the one named is on view with the contact open in it.
    customer.set(carthage);
    await settle();
    await settle();
    expect(tabOnView()).toBe('Contacts');
    expect(
      q('contact-form')?.querySelector<HTMLInputElement>('[data-testid="field-email"]')?.value,
    ).toBe('leila@carthage.tn');

    q('contact-cancel')!.click();
    await settle();
    await vi.waitFor(() => expect(router.url).toBe('/?tab=contacts'));

    await openTab('Relevé');
    await vi.waitFor(() => expect(router.url).toBe('/?tab=statement'));
    await openTab('Fiche');
    await vi.waitFor(() => expect(router.url).toBe('/'));
  });

  it('opens the contact its address names on a customer read before, and none on the next customer', async () => {
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/?tab=contacts&open=p1');
    customer.set(carthage);
    await open('k1');
    await settle();
    expect(q('contact-form')).not.toBeNull();

    await router.navigateByUrl('/?tab=contacts');
    fixture.componentRef.setInput('customerId', 'k2');
    await settle();
    // Its contacts are not read yet, and those held are the former customer's.
    await router.navigateByUrl('/?tab=contacts&open=p1');
    await settle();
    contacts.set([{ ...leila, id: 'p9' }]);
    customer.set({ ...carthage, id: 'k2' });
    await settle();
    expect(tabOnView()).toBe('Contacts');
    expect(q('contact-form')).toBeNull();
  });

  it('links a contact’s name to itself for a writer, on the contacts tab', async () => {
    customer.set(carthage);
    await open('k1');
    await openTab('Contacts');

    expect(q('contact-leila@carthage.tn')?.querySelector('a')?.getAttribute('href')).toBe(
      '/?tab=contacts&open=p1',
    );
  });

  it('links no contact for a reader, who has nothing to open', async () => {
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'customer.write');
    customer.set(carthage);
    await open('k1');
    await openTab('Contacts');

    expect(q('contact-leila@carthage.tn')).not.toBeNull();
    expect(q('contact-leila@carthage.tn')?.querySelector('a')).toBeNull();
  });

  it('asks before another contact takes the place of the one being typed in', async () => {
    contacts.set([leila, { ...leila, id: 'p2', firstName: 'Sami', email: 'sami@carthage.tn' }]);
    customer.set(carthage);
    await open('k1');
    await openTab('Contacts');
    q('row-action-edit-p1')!.click();
    await settle();
    const role = q('contact-form')!.querySelector<HTMLInputElement>('[data-testid="field-role"]')!;
    role.value = 'Gérante';
    role.dispatchEvent(new Event('input'));
    await settle();

    q('row-action-edit-p2')!.click();
    await vi.waitFor(() => expect(inMenu('confirm-keep')).not.toBeNull());
    expect(role.value).toBe('Gérante');
    inMenu('confirm-run')!.click();
    await settle();
    await vi.waitFor(() =>
      expect(
        q('contact-form')!.querySelector<HTMLInputElement>('[data-testid="field-firstName"]')!
          .value,
      ).toBe('Sami'),
    );
  });

  /** Whether the field the cursor went to could take it then: a tab off screen is inert, and takes none. */
  function cursorIn(testId: string): () => boolean {
    let taken = false;
    q(testId)!.addEventListener('focus', () => {
      taken = q(testId)!.closest('[inert]') === null;
    });
    return () => taken;
  }

  it('opens the record’s tab on a wrong field when saving from another tab', async () => {
    customer.set(carthage);
    await open('k1');
    type('field-name', '');
    await settle();
    const inField = cursorIn('field-name');
    await openTab('Contacts');
    q('record-save')!.click();
    await settle();

    await vi.waitFor(() => expect(inField()).toBe(true));
    expect(fixture.nativeElement.querySelectorAll('[role="tab"]')[0].ariaSelected ?? '').toBe(
      'true',
    );
    expect(facade.reviseCustomer).not.toHaveBeenCalled();
  });

  it('opens the record’s tab on the field the API refused when saving from another tab', async () => {
    customer.set(carthage);
    await open('k1');
    facade.reviseCustomer.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'name', reason: 'invalid_value', params: {} }]);
      return null;
    });
    type('field-name', 'Carthage SA');
    await settle();
    const inField = cursorIn('field-name');
    await openTab('Contacts');
    q('record-save')!.click();
    await settle();

    await vi.waitFor(() => expect(inField()).toBe(true));
    expect(q('field-error-name')).not.toBeNull();
  });

  it("says a refusal of a contact's save under its field", async () => {
    customer.set(carthage);
    await open('k1');
    await openTab('Contacts');
    q('contact-add')!.click();
    await settle();
    facade.addContact.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'lastName', reason: 'name_required', params: {} }]);
      return false;
    });
    type('field-email', 'compta@carthage.tn');
    q('contact-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(q('field-error-lastName')?.textContent).toContain(
        'Un contact a un prénom ou un nom : remplissez l’un des deux.',
      ),
    );
  });

  it('adds a contact to the customer and removes one', async () => {
    customer.set(carthage);
    await open('k1');

    await openTab('Contacts');
    q('contact-add')!.click();
    await settle();
    type('field-firstName', 'Karim');
    q('contact-save')!.click();
    await settle();
    await vi.waitFor(() =>
      expect(facade.addContact).toHaveBeenCalledWith(
        'c1',
        'k1',
        expect.objectContaining({ firstName: 'Karim', isPrimary: false }),
      ),
    );
    expect(successToasts()).toEqual(['customers.contacts.saved']);

    // Removing a contact is destructive, so it sits behind "⋮" rather than under the pointer; it goes to the bin,
    // asking nothing since the toast offers « Annuler », named as its row reads.
    q('row-more-p1')!.click();
    await settle();
    expect(inMenu('row-menu-remove-p1')?.textContent).toContain('Supprimer Leila Ben Salah');
    inMenu('row-menu-remove-p1')!.click();
    await settle();
    expect(document.querySelector('[data-testid="confirm-message"]')).toBeNull();
    await vi.waitFor(() =>
      expect(deletes.remove).toHaveBeenCalledWith('c1', 'contact', [
        { id: 'p1', label: 'Leila Ben Salah' },
      ]),
    );
  });

  it.each([
    {
      said: 'closes the editor of the contact deleted from its row',
      row: 'p1',
      gone: true,
      open: false,
    },
    {
      said: 'keeps the editor open when the delete was refused',
      row: 'p1',
      gone: false,
      open: true,
    },
    { said: 'keeps the editor open when another contact goes', row: 'p2', gone: true, open: true },
  ])('$said', async ({ row, gone, open: stays }) => {
    contacts.set([leila, { ...leila, id: 'p2', email: 'sami@carthage.tn', firstName: 'Sami' }]);
    deletes.remove.mockResolvedValue(gone);
    customer.set(carthage);
    await open('k1');
    await openTab('Contacts');
    q('row-action-edit-p1')!.click();
    await settle();
    q(`row-more-${row}`)!.click();
    await settle();
    inMenu(`row-menu-remove-${row}`)!.click();
    await settle();

    expect(deletes.remove).toHaveBeenCalled();
    expect(q('contact-form') !== null).toBe(stays);
  });

  it('says a contact someone else deleted under its editor as the contact, never as the customer’s own record', async () => {
    customer.set(carthage);
    await open('k1');
    await openTab('Contacts');
    q('row-action-edit-p1')!.click();
    await settle();
    const deletedBy = (actor: LiveChange['actor']): void =>
      heard
        .filter((entry) => entry.kinds.includes('contact'))
        .forEach((entry) =>
          entry.handler([{ kind: 'contact', id: 'p1', action: 'contact.deleted', actor }]),
        );
    deletedBy({ id: 'u2', name: 'Nadia' });
    deletedBy(null);
    await settle();

    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([
      { kind: 'notice', key: 'customers.contacts.deleted_by', params: { name: 'Nadia' } },
      { kind: 'notice', key: 'customers.errors.contact_gone', params: {} },
    ]);
  });

  it('offers a contact’s delete only to whoever may remove customers', async () => {
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'customer.remove');
    customer.set(carthage);
    await open('k1');
    await openTab('Contacts');
    q('row-more-p1')?.click();
    await settle();
    expect(inMenu('row-menu-remove-p1')).toBeNull();
    expect(q('row-action-edit-p1')).not.toBeNull();
  });

  it('offers no contact’s delete to whoever may remove customers but not change them, since only a writer takes one back', async () => {
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'customer.write');
    customer.set(carthage);
    await open('k1');
    await openTab('Contacts');

    expect(q('contact-leila@carthage.tn')).not.toBeNull();
    expect(q('row-more-p1')).toBeNull();
  });

  it('takes a contact refused as saved over a version that holds exactly what was typed as saved here, its answer lost: the editor closes, nothing failed', async () => {
    customer.set(carthage);
    await open('k1');
    await openTab('Contacts');
    q('row-action-edit-p1')!.click();
    await settle();
    facade.reviseContact.mockImplementationOnce(async () => {
      error.set('record_changed');
      return false;
    });
    facade.clearError.mockImplementationOnce(() => error.set(null));
    facade.loadContacts.mockImplementationOnce(async () =>
      contacts.set([{ ...leila, firstName: 'Leïla', version: 2 }]),
    );

    type('field-firstName', 'Leïla');
    await settle();
    q('contact-save')!.click();
    await settle();

    await vi.waitFor(() => expect(q('contact-save')).toBeNull());
    expect(successToasts()).toEqual(['customers.contacts.saved']);
    expect(
      (TestBed.inject(Feedback) as RecordedFeedback).said.filter((each) => each.kind === 'failure'),
    ).toEqual([]);
  });

  it('after a contact saved over a version saved since is refused, merges what was saved and saves on it next', async () => {
    customer.set(carthage);
    await open('k1');
    await openTab('Contacts');
    q('row-action-edit-p1')!.click();
    await settle();
    facade.reviseContact.mockImplementationOnce(async () => {
      error.set('record_changed');
      return false;
    });
    facade.clearError.mockImplementationOnce(() => error.set(null));
    facade.loadContacts.mockImplementationOnce(async () =>
      contacts.set([{ ...leila, role: 'Gérante', version: 2 }]),
    );

    type('field-firstName', 'Leïla');
    await settle();
    q('contact-save')!.click();
    await settle();
    await vi.waitFor(() => expect((q('field-role') as HTMLInputElement).value).toBe('Gérante'));

    expect((q('field-firstName') as HTMLInputElement).value).toBe('Leïla');
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual({
      kind: 'failure',
      key: 'live.saved_since',
      params: undefined,
    });

    q('contact-save')!.click();
    await settle();
    expect(facade.reviseContact).toHaveBeenLastCalledWith(
      'c1',
      'k1',
      'p1',
      expect.objectContaining({ firstName: 'Leïla', role: 'Gérante' }),
      2,
    );
  });

  it('takes into an open contact what another person saved on it', async () => {
    customer.set(carthage);
    await open('k1');
    await openTab('Contacts');
    q('row-action-edit-p1')!.click();
    await settle();
    facade.loadContacts.mockImplementationOnce(async () =>
      contacts.set([{ ...leila, role: 'Gérante', version: 2 }]),
    );

    for (const listener of heard.filter((entry) => entry.kinds.includes('contact'))) {
      listener.handler([
        {
          kind: 'contact',
          id: 'p1',
          action: 'contact.revised',
          actor: { id: 'u2', name: 'Nadia' },
        },
      ]);
    }
    await vi.waitFor(() => expect(facade.loadContacts).toHaveBeenCalledWith('c1', 'k1'));
    await settle();

    expect((q('field-role') as HTMLInputElement).value).toBe('Gérante');
    expect(facade.loadContacts).toHaveBeenCalledWith('c1', 'k1');
  });

  it('reads its contacts again when anyone adds one, with no contact open', async () => {
    // A contact a clerk added through a document's « Reçu par » stayed unseen on an open « Contacts » tab, and the
    // owner, reading « Aucun contact », added the same person again.
    customer.set(carthage);
    await open('k1');
    await openTab('Contacts');
    facade.loadContacts.mockClear();

    const call = live.reloadOn.mock.calls.find(([kinds]) => kinds.includes('contact'));
    expect(call).toBeDefined();
    await call![1]();

    expect(facade.loadContacts).toHaveBeenCalledWith('c1', 'k1');
  });

  it('keeps what was typed when the customer and its options are read again', async () => {
    customer.set(carthage);
    await open('k1');
    type('field-email', 'compta@carthage.tn');

    // What reading a customer again gives: the same customer and options, as new objects.
    customer.set({ ...carthage });
    optionsSignal.set({ ...options, regimes: [...options.regimes], taxes: [...options.taxes] });
    await settle();
    q('record-save')!.click();
    await settle();

    expect(facade.reviseCustomer).toHaveBeenCalledWith(
      'c1',
      'k1',
      expect.objectContaining({ email: 'compta@carthage.tn' }),
      1,
    );
  });

  it('shows another customer when another one is opened', async () => {
    customer.set(carthage);
    await open('k1');
    type('field-email', 'compta@carthage.tn');

    customer.set({ ...carthage, id: 'k2', number: 'CLI-0002', email: 'contact@hannibal.tn' });
    fixture.componentRef.setInput('customerId', 'k2');
    await settle();

    expect((q('field-email') as HTMLInputElement).value).toBe('contact@hannibal.tn');
  });

  it('says each field the API refused on that field, and puts the person on the first', async () => {
    customer.set(carthage);
    await open('k1');
    facade.reviseCustomer.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([
        { field: 'identifier__matricule_fiscal', reason: 'identifier_checksum', params: {} },
        { field: 'email', reason: 'invalid_email', params: {} },
      ]);
      return null;
    });

    // An address the screen takes: what is tested is the API's refusal, said on its field.
    type('field-email', 'nobody@nowhere.tn');
    await settle();
    q('record-save')!.click();
    await settle();

    expect(q('field-error-identifier__matricule_fiscal')?.textContent).toContain('mal formé');
    expect(q('field-error-email')?.textContent).toContain('E-mail refusé.');
    expect(document.activeElement).toBe(q('field-identifier__matricule_fiscal'));
  });

  it('after a save refused as made over a version saved since, merges what was saved, says nothing was, and saves on it next', async () => {
    customer.set(carthage);
    await open('k1');
    facade.reviseCustomer.mockImplementationOnce(async () => {
      error.set('record_changed');
      return null;
    });
    facade.clearError.mockImplementationOnce(() => error.set(null));
    facade.loadCustomer.mockImplementationOnce(async () =>
      customer.set({ ...carthage, version: 2, phone: '+21671000000' }),
    );

    type('field-email', 'compta@carthage.tn');
    await settle();
    q('record-save')!.click();
    await settle();
    await vi.waitFor(() => expect((q('field-phone') as HTMLInputElement).value).toBe('71 000 000'));

    expect((q('field-email') as HTMLInputElement).value).toBe('compta@carthage.tn');
    expect(q('customer-error')).toBeNull();
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual({
      kind: 'failure',
      key: 'live.saved_since',
      params: undefined,
    });

    q('record-save')!.click();
    await settle();
    expect(facade.reviseCustomer).toHaveBeenLastCalledWith(
      'c1',
      'k1',
      expect.objectContaining({ email: 'compta@carthage.tn', phone: '+21671000000' }),
      2,
    );
  });

  it('says why the API refused', async () => {
    error.set('number_taken');
    await open(undefined);

    expect(q('customer-error')?.textContent).toContain('porte déjà ce numéro');
  });

  it('shows a reader the customer without a way to change it', async () => {
    auth.hasPermission.mockReturnValue(false);
    customer.set(carthage);
    await open('k1');

    expect(q('record-save')).toBeNull();
    expect((q('field-number') as HTMLInputElement).disabled).toBe(true);
    await openTab('Contacts');
    expect(q('contact-add')).toBeNull();
    expect(q('row-more-p1')).toBeNull();
  });

  /** The entry « ⋮ » lists for an action, the menu opened first. */
  async function menuEntry(id: string): Promise<HTMLElement | null> {
    q('record-more')?.click();
    await fixture.whenStable();
    fixture.detectChanges();
    return document.body.querySelector<HTMLElement>(`[data-testid="record-menu-${id}"]`);
  }

  it('deletes the customer without asking, said annulable, and goes back to the list once it is gone', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    customer.set(carthage);
    await open('k1');

    const entry = await menuEntry('delete');
    expect(entry?.getAttribute('data-kind')).toBe('annulable');
    entry!.click();
    await settle();

    expect(auth.hasPermission).toHaveBeenCalledWith('customer.remove');
    expect(deletes.remove).toHaveBeenCalledWith('c1', 'customer', [
      { id: 'k1', label: 'CLI-0001 Carthage Conseil' },
    ]);
    expect(navigate).toHaveBeenCalledWith(['/customers']);
  });

  it('stays on the customer when the delete is refused, and offers none to whoever may not remove customers', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    deletes.remove.mockResolvedValue(false);
    customer.set(carthage);
    await open('k1');
    (await menuEntry('delete'))!.click();
    await settle();
    expect(navigate).not.toHaveBeenCalled();

    fixture.destroy();
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'customer.remove');
    await open('k1');
    expect(await menuEntry('delete')).toBeNull();
    expect(q('record-save')).not.toBeNull();
  });

  it('offers no quote for a customer switched off, whom a new one may not name', async () => {
    modules.add('quotes');
    customer.set({ ...carthage, isActive: false });
    await open('k1');

    expect(q('record-save')).not.toBeNull();
    expect(q('record-new-quote')).toBeNull();
    expect(await menuEntry('new-quote')).toBeNull();
  });

  it('offers no delete while a customer is new', async () => {
    await open(undefined);

    expect(await menuEntry('delete')).toBeNull();
  });

  it('shows a customer merged away as such, opening the one kept, with no way to change, delete or quote it, and none of what is now the one kept', async () => {
    modules.add('quotes');
    customer.set(carthage);
    await open('k1');
    expect(q('record-new-quote')).not.toBeNull();
    fixture.destroy();

    customer.set({
      ...carthage,
      id: 'k2',
      number: 'CLI-0002',
      name: 'Carthage Sfax',
      isActive: false,
      mergedInto: { id: 'k1', number: 'CLI-0001', name: 'Carthage Conseil' },
    });
    await open('k2');

    expect(q('customer-merged-away')).not.toBeNull();
    expect(q('customer-merged-away-open')?.getAttribute('href')).toBe('/customers/k1');
    expect(q('record-save')).toBeNull();
    expect((q('field-number') as HTMLInputElement).disabled).toBe(true);
    expect(await menuEntry('delete')).toBeNull();
    expect(q('record-new-quote')).toBeNull();
    // Nobody lacks the right to change it: it is the merge that keeps it as it was.
    expect(q('customer-read-only')).toBeNull();
    // Its defaults, contacts and account went to the customer kept, which its own address now answers with.
    expect(tabLabels()).toEqual(['Fiche', 'activity.history.title']);
  });

  it('offers « Réessayer » only after a read failed, never under a refused save, and reads again as on opening', async () => {
    await open('k1');
    error.set('network');
    await settle();
    expect(q('customer-error')).not.toBeNull();
    expect(q('customer-retry')).toBeNull();

    readFailed.set(true);
    await settle();
    const before = facade.loadCustomer.mock.calls.length;
    q('customer-retry')!.click();

    expect(facade.loadCustomer).toHaveBeenCalledTimes(before + 1);
  });

  it('takes what « Réessayer » read of the open customer into its form, and counts nothing nobody typed', async () => {
    customer.set(carthage);
    await open('k1');
    readFailed.set(true);
    error.set('network');
    await settle();
    facade.loadCustomer.mockImplementationOnce(async () =>
      customer.set({ ...carthage, version: 2, name: 'Carthage Distribution' }),
    );

    q('customer-retry')!.click();
    await settle();
    await settle();

    expect((q('field-name') as HTMLInputElement).value).toBe('Carthage Distribution');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
  });

  it('does not read the customer’s defaults again when its own record is read again, so what is typed there stays', async () => {
    customer.set(carthage);
    await open('k1');
    await openTab('Valeurs par défaut');
    partySettings.load.mockClear();

    await savedElsewhere({ ...carthage, version: 2, phone: '71 000 000' });

    expect(partySettings.load).not.toHaveBeenCalled();
  });

  it('puts a new customer back to what its form opened on', async () => {
    customer.set(null);
    await open(undefined);
    const country = (q('field-billingCountryCode') as HTMLInputElement).value;
    type('field-name', 'Carthage');
    type('field-billingCountryCode', 'FR');
    await settle();

    q('record-revert')!.click();
    await settle();

    expect((q('field-name') as HTMLInputElement).value).toBe('');
    expect((q('field-billingCountryCode') as HTMLInputElement).value).toBe(country);
    expect(q('record-changes')).toBeNull();
  });

  it('keeps what is typed when a regime is renamed elsewhere, its new name offered', async () => {
    customer.set(carthage);
    await open('k1');
    type('field-name', 'Carthage & associés');

    optionsSignal.set({
      ...options,
      regimes: [{ code: 'standard', label: 'Régime réel', excludedFamilies: [] }],
    });
    await settle();

    expect((q('field-name') as HTMLInputElement).value).toBe('Carthage & associés');
    expect(q('field-taxRegime')?.textContent).toContain('Régime réel');
  });

  it('keeps what is typed while the save is on its way, unsaved over what it kept', async () => {
    customer.set(carthage);
    await open('k1');
    type('field-name', 'Carthage SA');
    await settle();
    facade.reviseCustomer.mockImplementation(async () => {
      type('field-email', 'compta@carthage.tn');
      customer.set({ ...carthage, version: 2, name: 'Carthage SA' });
      return carthage;
    });

    q('record-save')!.click();
    await settle();

    expect((q('field-email') as HTMLInputElement).value).toBe('compta@carthage.tn');
    expect(q('record-changes')?.getAttribute('data-count')).toBe('1');
  });
});
