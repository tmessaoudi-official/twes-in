// SPDX-License-Identifier: AGPL-3.0-or-later

import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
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
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { VendorPage } from './vendor-page';
import { VendorsFacade } from './vendors-facade';
import type { FieldRefusal } from '../shared/form/field-refusals';
import type { VendorOptions, VendorRow, VendorsError } from './vendors-types';
import {
  provideQuietFeedback,
  type RecordedFeedback,
  successToasts,
} from '../shared/testing/feedback';
import { Feedback } from '../shared/feedback/feedback';
import { announceSaved } from '../shared/testing/live';
import { RecordDeletes } from '../shared/records/record-deletes';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      vendors: {
        saved: 'Le fournisseur a été enregistré.',
        errors: { number_taken: 'Un autre fournisseur porte déjà ce numéro.' },
      },
      import: { rejections: { invalid_iban: 'IBAN refusé.', invalid_value: 'Valeur refusée.' } },
    });
  }
}

const options: VendorOptions = {
  countryCode: 'TN',
  identifiers: [
    {
      key: 'matricule_fiscal',
      label: 'Matricule fiscal',
      pattern: '^[0-9]{7}[A-Z]/[A-Z]/[A-Z]/[0-9]{3}$',
    },
  ],
  expenseCategories: null,
};
const sotumag: VendorRow = {
  id: 'v1',
  version: 1,
  number: 'FRN-0001',
  name: 'Sotumag',
  legalName: null,
  identifiers: {},
  email: null,
  phone: null,
  website: null,
  address: { line1: null, line2: null, postalCode: null, city: 'Ben Arous', countryCode: 'TN' },
  iban: null,
  bic: null,
  paymentTermsDays: 30,
  notes: null,
  isActive: true,
  defaultExpenseCategoryId: null,
  mergedInto: null,
  toCheck: false,
  checkNote: null,
  nameDoubtful: false,
  checkReasons: [],
};

describe('VendorPage', () => {
  const error = signal<VendorsError | null>(null);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const vendor = signal<VendorRow | null>(null);
  const optionsShown = signal<VendorOptions | null>(options);
  const readFailed = signal(false);
  const facade = {
    options: optionsShown.asReadonly(),
    vendor: vendor.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: readFailed.asReadonly(),
    refusals: refusals.asReadonly(),
    loadVendor: vi.fn(),
    createVendor: vi.fn(),
    reviseVendor: vi.fn(),
    clearError: vi.fn(),
  };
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
    hasModule: vi.fn(),
  };
  const deletes = { remove: vi.fn() };
  let fixture: ComponentFixture<VendorPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  function type(testId: string, value: string): void {
    const input = q(testId) as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }

  async function open(vendorId: string | undefined): Promise<void> {
    fixture = TestBed.createComponent(VendorPage);
    if (vendorId !== undefined) {
      fixture.componentRef.setInput('vendorId', vendorId);
    }
    await settle();
  }

  beforeEach(() => {
    readFailed.set(false);
    error.set(null);
    refusals.set([]);
    vendor.set(null);
    optionsShown.set(options);
    facade.loadVendor.mockReset().mockResolvedValue(undefined);
    facade.createVendor.mockReset().mockResolvedValue({ ...sotumag, id: 'v9' });
    facade.reviseVendor.mockReset().mockResolvedValue(sotumag);
    auth.hasPermission.mockReset().mockReturnValue(true);
    auth.hasModule.mockReset().mockReturnValue(true);
    deletes.remove.mockReset().mockResolvedValue(true);
    TestBed.configureTestingModule({
      imports: [VendorPage],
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
        { provide: VendorsFacade, useValue: facade },
        { provide: AuthFacade, useValue: auth },
        { provide: RecordDeletes, useValue: deletes },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
  });

  // docs/SPEC.md § 7, 2026-09-19 21:55: a page names nothing it has not loaded.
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

  it('offers nothing planned while a vendor is new', async () => {
    await open(undefined);
    expect(await plannedInMenu()).toEqual([]);
  });

  it('offers a new order to an active vendor, where orders are written, and nothing planned', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    vendor.set(sotumag);
    await open('v1');
    expect(await plannedInMenu()).toEqual([]);

    const offered =
      q('record-new-purchase') ??
      document.body.querySelector<HTMLElement>('[data-testid="record-menu-new-purchase"]');
    offered!.click();
    await settle();

    expect(auth.hasModule).toHaveBeenCalledWith('purchases');
    expect(auth.hasPermission).toHaveBeenCalledWith('purchase.write');
    expect(navigate).toHaveBeenCalledWith(['/purchases/new'], { queryParams: { vendorId: 'v1' } });
  });

  /** The entry « ⋮ » lists for an action, the menu opened first. */
  async function menuEntry(id: string): Promise<HTMLElement | null> {
    q('record-more')?.click();
    await fixture.whenStable();
    fixture.detectChanges();
    return document.body.querySelector<HTMLElement>(`[data-testid="record-menu-${id}"]`);
  }

  it('deletes the vendor without asking, said annulable, and goes back to the list once it is gone', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    vendor.set(sotumag);
    await open('v1');

    const entry = await menuEntry('delete');
    expect(entry?.getAttribute('data-kind')).toBe('annulable');
    entry!.click();
    await settle();

    expect(auth.hasPermission).toHaveBeenCalledWith('vendor.write');
    expect(deletes.remove).toHaveBeenCalledWith('c1', 'vendor', [
      { id: 'v1', label: 'FRN-0001 Sotumag' },
    ]);
    expect(navigate).toHaveBeenCalledWith(['/vendors']);
  });

  it('stays on the vendor when the delete is refused, and offers none to whoever may not write vendors', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    deletes.remove.mockResolvedValue(false);
    vendor.set(sotumag);
    await open('v1');
    (await menuEntry('delete'))!.click();
    await settle();
    expect(navigate).not.toHaveBeenCalled();

    fixture.destroy();
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'vendor.write');
    await open('v1');
    expect(await menuEntry('delete')).toBeNull();
  });

  it('offers no order to a retired vendor, nor where the company does not buy through orders', async () => {
    vendor.set({ ...sotumag, isActive: false });
    await open('v1');
    expect(await newPurchaseOffered()).toBe(false);

    fixture.destroy();
    vendor.set(sotumag);
    auth.hasModule.mockReturnValue(false);
    await open('v1');
    expect(await newPurchaseOffered()).toBe(false);
  });

  /** Whether the bar offers a new order, drawn or folded into « ⋮ ». */
  async function newPurchaseOffered(): Promise<boolean> {
    await plannedInMenu();
    return (
      q('record-new-purchase') !== null ||
      document.body.querySelector('[data-testid="record-menu-new-purchase"]') !== null
    );
  }

  it('titles a vendor still loading as nothing, never as a new one', async () => {
    await open('v1');

    const title = q('vendor-title');
    expect(title?.textContent?.trim()).toBe('');
    expect(title?.getAttribute('aria-hidden')).toBe('true');
  });

  it('titles the page for a new vendor as new', async () => {
    await open(undefined);

    expect(q('vendor-title')?.textContent).toContain('vendors.new_title');
    expect(q('vendor-title')?.getAttribute('aria-hidden')).toBeNull();
  });

  it('saves what was typed while the first save was on its way into the record it made, before opening it', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    type('field-number', 'FRN-0009');
    type('field-name', 'Sotumag');
    await settle();
    facade.createVendor.mockImplementationOnce(async () => {
      type('field-name', 'Sotumag Sud');
      return { ...sotumag, id: 'v9', version: 4 };
    });
    facade.reviseVendor.mockResolvedValue({ ...sotumag, id: 'v9', version: 4 });
    q('record-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(navigate).toHaveBeenCalledWith(['/vendors', 'v9'], { replaceUrl: true }),
    );
    expect(facade.reviseVendor).toHaveBeenCalledWith(
      'c1',
      'v9',
      expect.objectContaining({ number: 'FRN-0009', name: 'Sotumag Sud' }),
      4,
    );
    expect(facade.reviseVendor.mock.invocationCallOrder[0]).toBeLessThan(
      navigate.mock.invocationCallOrder.at(-1)!,
    );
  });

  it('creates a vendor without registration numbers, then opens it by its identifier', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    expect(facade.loadVendor).toHaveBeenCalledWith('c1', null);

    type('field-number', 'FRN-0009');
    type('field-name', 'Sotumag');
    type('field-iban', 'TN59 1000 6035 1835 9847 8831');
    type('field-paymentTermsDays', '30');
    await settle();
    q('record-save')!.click();
    await settle();

    expect(facade.createVendor).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({
        number: 'FRN-0009',
        identifiers: {},
        iban: 'TN59 1000 6035 1835 9847 8831',
        paymentTermsDays: 30,
        address: expect.objectContaining({ countryCode: 'TN' }),
      }),
    );
    await vi.waitFor(() =>
      expect(navigate).toHaveBeenCalledWith(['/vendors', 'v9'], { replaceUrl: true }),
    );
    expect(successToasts()).toContain('vendors.saved');
  });

  it('puts the person on the first field in error when the bar saves a form that cannot be sent', async () => {
    await open(undefined);
    type('field-number', 'FRN-0009');
    type('field-name', 'Sotumag');
    type('field-identifier__matricule_fiscal', '1234567');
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

  it('does not send a registration number or payment terms of the wrong shape', async () => {
    await open(undefined);
    type('field-number', 'FRN-0009');
    type('field-name', 'Sotumag');
    type('field-identifier__matricule_fiscal', '1234567');
    await settle();
    q('record-save')!.click();
    await settle();
    expect(facade.createVendor).not.toHaveBeenCalled();

    type('field-identifier__matricule_fiscal', '');
    type('field-paymentTermsDays', 'soon');
    await settle();
    q('record-save')!.click();
    await settle();
    expect(facade.createVendor).not.toHaveBeenCalled();
  });

  // A vendor's phone is read by its address's country as the API reads it (ruled 2026-10-29).
  it("starts the phone's country on the vendor's own country", async () => {
    vendor.set({ ...sotumag, address: { ...sotumag.address, countryCode: 'MA' } });
    await open('v1');
    expect(q('field-phone-country')?.textContent).toContain('+212');
  });

  it('revises an existing vendor and says so, or says why not', async () => {
    vendor.set(sotumag);
    await open('v1');
    expect(facade.loadVendor).toHaveBeenCalledWith('c1', 'v1');
    expect(q('vendor-title')?.textContent).toContain('FRN-0001 · Sotumag');
    expect((q('field-paymentTermsDays') as HTMLInputElement).value).toBe('30');

    type('field-email', 'compta@sotumag.tn');
    await settle();
    q('record-save')!.click();
    await settle();
    expect(facade.reviseVendor).toHaveBeenCalledWith(
      'c1',
      'v1',
      expect.objectContaining({ email: 'compta@sotumag.tn' }),
      1,
    );
    expect(successToasts()).toContain('vendors.saved');

    facade.reviseVendor.mockResolvedValue(null);
    error.set('number_taken');
    q('record-save')!.click();
    await settle();
    expect(successToasts()).toEqual(['vendors.saved']);
    expect(q('vendor-error')?.textContent).toContain('Un autre fournisseur porte déjà ce numéro.');
  });

  it('after a save refused as made over a version saved since, merges what was saved, says nothing was, and saves on it next', async () => {
    vendor.set(sotumag);
    await open('v1');
    facade.reviseVendor.mockImplementationOnce(async () => {
      error.set('record_changed');
      return null;
    });
    facade.clearError.mockImplementationOnce(() => error.set(null));
    facade.loadVendor.mockImplementationOnce(async () =>
      vendor.set({ ...sotumag, version: 2, phone: '+21671000000' }),
    );

    type('field-email', 'compta@sotumag.tn');
    await settle();
    q('record-save')!.click();
    await settle();
    await vi.waitFor(() => expect((q('field-phone') as HTMLInputElement).value).toBe('71 000 000'));

    expect((q('field-email') as HTMLInputElement).value).toBe('compta@sotumag.tn');
    expect(q('vendor-error')).toBeNull();
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual({
      kind: 'failure',
      key: 'live.saved_since',
      params: undefined,
    });

    q('record-save')!.click();
    await settle();
    expect(facade.reviseVendor).toHaveBeenLastCalledWith(
      'c1',
      'v1',
      expect.objectContaining({ email: 'compta@sotumag.tn', phone: '+21671000000' }),
      2,
    );
  });

  it('says each field the API refused on that field, and puts the person on the first', async () => {
    vendor.set(sotumag);
    await open('v1');
    facade.reviseVendor.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([
        { field: 'iban', reason: 'invalid_iban', params: {} },
        { field: 'paymentTermsDays', reason: 'invalid_value', params: {} },
      ]);
      return null;
    });

    type('field-iban', 'TN00 1234 5678 9012 3456');
    await settle();
    q('record-save')!.click();
    await settle();

    expect(q('field-error-iban')?.textContent).toContain('IBAN refusé.');
    expect(q('field-error-paymentTermsDays')?.textContent).toContain('Valeur refusée.');
    expect(document.activeElement).toBe(q('field-iban'));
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
    vendor.set(sotumag);
    await open('v1');
    type('field-name', '');
    await settle();
    const inField = cursorIn('field-name');
    (fixture.nativeElement.querySelectorAll('[role="tab"]')[1] as HTMLElement).click();
    await settle();
    q('record-save')!.click();
    await settle();

    await vi.waitFor(() => expect(inField()).toBe(true));
    expect(fixture.nativeElement.querySelectorAll('[role="tab"]')[0].ariaSelected ?? '').toBe(
      'true',
    );
    expect(facade.reviseVendor).not.toHaveBeenCalled();
  });

  it('opens the record’s tab on the field the API refused when saving from another tab', async () => {
    vendor.set(sotumag);
    await open('v1');
    facade.reviseVendor.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'name', reason: 'invalid_value', params: {} }]);
      return null;
    });
    type('field-name', 'Sotumag SA');
    await settle();
    const inField = cursorIn('field-name');
    (fixture.nativeElement.querySelectorAll('[role="tab"]')[1] as HTMLElement).click();
    await settle();
    q('record-save')!.click();
    await settle();

    await vi.waitFor(() => expect(inField()).toBe(true));
    expect(q('field-error-name')).not.toBeNull();
  });

  // A save once sent no category, and the PUT cleared the one the vendor had.
  it('keeps the usual expense category on a save while the expenses module is off, and shows it while it is on', async () => {
    vendor.set({ ...sotumag, defaultExpenseCategoryId: 'k2' });
    await open('v1');
    expect(q('field-defaultExpenseCategoryId')).toBeNull();
    type('field-email', 'compta@sotumag.tn');
    await settle();
    q('record-save')!.click();
    await settle();
    expect(facade.reviseVendor).toHaveBeenCalledWith(
      'c1',
      'v1',
      expect.objectContaining({ defaultExpenseCategoryId: 'k2' }),
      1,
    );

    fixture.destroy();
    optionsShown.set({
      ...options,
      expenseCategories: [{ id: 'k1', name: 'Fournitures', active: true }],
    });
    await open('v1');
    expect(q('field-defaultExpenseCategoryId')).not.toBeNull();
    // The vendor's own category, archived since, is still what the form shows: opening it is no change.
    expect(q('record-save')?.hasAttribute('disabled')).toBe(true);
  });

  it('says above the form what the vendor lacks and why it was marked', async () => {
    vendor.set({
      ...sotumag,
      toCheck: true,
      checkNote: 'RIB à confirmer',
      nameDoubtful: true,
      checkReasons: ['name_doubtful'],
    });
    await open('v1');

    expect(q('vendor-check-marked')?.textContent).toContain('check.marked');
    expect(q('vendor-check-note')?.textContent).toContain('RIB à confirmer');
    const reasons = [...(q('vendor-check-reasons')?.querySelectorAll('li') ?? [])];
    expect(reasons.map((each) => each.getAttribute('data-reason'))).toEqual(['name_doubtful']);
  });

  it('shows nothing to check on a vendor that lacks nothing and is not marked', async () => {
    vendor.set(sotumag);
    await open('v1');

    expect(q('vendor-check')).toBeNull();
    expect(q('field-nameDoubtful')).toBeNull();
  });

  it('confirms a name in doubt by unticking its box, which the save sends', async () => {
    vendor.set({ ...sotumag, nameDoubtful: true, checkReasons: ['name_doubtful'] });
    await open('v1');

    (q('field-nameDoubtful')?.querySelector('input') as HTMLInputElement).click();
    await settle();
    q('record-save')!.click();
    await settle();

    expect(facade.reviseVendor).toHaveBeenCalledWith(
      'c1',
      'v1',
      expect.objectContaining({ nameDoubtful: false }),
      1,
    );
  });

  it.each([['v1'], [null]])(
    'reads the expense categories it offers again once one changes elsewhere, keeping what is typed (%s)',
    async (id) => {
      vendor.set(id === null ? null : sotumag);
      await open(id ?? undefined);
      type('field-email', 'compta@sotumag.tn');
      await settle();
      const reads = facade.loadVendor.mock.calls.length;

      await announceSaved('expense_category', 'cat9');
      await settle();

      expect(facade.loadVendor.mock.calls.slice(reads)).toEqual([['c1', id]]);
      expect((q('field-email') as HTMLInputElement).value).toBe('compta@sotumag.tn');
    },
  );

  it('drops the box of a doubt another person settled, and the panel with it', async () => {
    vendor.set({ ...sotumag, nameDoubtful: true, checkReasons: ['name_doubtful'] });
    await open('v1');
    expect(q('field-nameDoubtful')).not.toBeNull();
    facade.loadVendor.mockImplementation(async () => {
      vendor.set({ ...sotumag, version: 2 });
    });

    await announceSaved('vendor', 'v1');
    await settle();

    expect(q('field-nameDoubtful')).toBeNull();
    expect(q('vendor-check')).toBeNull();
    // The form is rebuilt without the box's control: nothing reads as unsaved, and a save never sends the doubt back.
    expect(q('record-save')?.hasAttribute('disabled')).toBe(true);
    type('field-email', 'compta@sotumag.tn');
    await settle();
    q('record-save')!.click();
    await settle();
    expect(facade.reviseVendor).toHaveBeenCalledWith(
      'c1',
      'v1',
      expect.objectContaining({ email: 'compta@sotumag.tn', nameDoubtful: false }),
      2,
    );
  });

  it('takes what another person saved into the open vendor, and keeps what is typed', async () => {
    vendor.set(sotumag);
    await open('v1');
    type('field-name', 'Sotumag & fils');
    facade.loadVendor.mockImplementation(async () => {
      vendor.set({ ...sotumag, name: 'Sotumag SA', email: 'compta@sotumag.tn' });
    });

    await announceSaved('vendor', 'v1');
    await settle();

    expect(facade.loadVendor).toHaveBeenLastCalledWith('c1', 'v1');
    expect((q('field-email') as HTMLInputElement).value).toBe('compta@sotumag.tn');
    expect((q('field-name') as HTMLInputElement).value).toBe('Sotumag & fils');
    expect(q('record-changed')).not.toBeNull();
    expect(q('field-conflict-name')).not.toBeNull();
  });

  it('keeps what is typed when another person moves the vendor off an archived category', async () => {
    optionsShown.set({
      ...options,
      expenseCategories: [
        { id: 'k1', name: 'Fournitures', active: true },
        { id: 'k2', name: 'Loyer', active: false },
      ],
    });
    vendor.set({ ...sotumag, defaultExpenseCategoryId: 'k2' });
    await open('v1');
    type('field-name', 'Sotumag & fils');
    facade.loadVendor.mockImplementation(async () => {
      vendor.set({ ...sotumag, defaultExpenseCategoryId: 'k1' });
    });

    await announceSaved('vendor', 'v1');
    await settle();

    // The archived choice leaves the list, and the form is not rebuilt over what was being typed.
    expect((q('field-name') as HTMLInputElement).value).toBe('Sotumag & fils');
    expect(q('record-changed')).not.toBeNull();
  });

  it('shows a vendor merged away as such, opening the one kept, with no way to save or delete it', async () => {
    vendor.set({
      ...sotumag,
      id: 'v2',
      number: 'FRN-0002',
      name: 'Sotumag Sfax',
      isActive: false,
      mergedInto: { id: 'v1', number: 'FRN-0001', name: 'Sotumag' },
    });
    await open('v2');

    expect(q('vendor-merged-away')).not.toBeNull();
    expect(q('vendor-merged-away-open')?.getAttribute('href')).toBe('/vendors/v1');
    expect(q('record-save')).toBeNull();
    expect(await menuEntry('delete')).toBeNull();
    // Nobody lacks the right to change it: it is the merge that keeps it as it was.
    expect(q('vendor-read-only')).toBeNull();
  });

  it('offers « Achats » beside the record to whoever reads costs, never on a new vendor or one merged away', async () => {
    const tabs = (): string[] =>
      [...fixture.nativeElement.querySelectorAll('[role="tab"]')].map((tab: Element) =>
        (tab.textContent ?? '').trim(),
      );
    vendor.set(sotumag);
    await open('v1');
    expect(tabs()).toEqual(['vendors.tabs.record', 'purchase_history.tab']);

    fixture.destroy();
    auth.hasPermission.mockImplementation((name: string) => name !== 'product.cost.read');
    await open('v1');
    expect(tabs()).toEqual(['vendors.tabs.record']);

    fixture.destroy();
    auth.hasPermission.mockReturnValue(true);
    vendor.set({ ...sotumag, mergedInto: { id: 'v9', number: 'FRN-0009', name: 'Autre' } });
    await open('v1');
    expect(tabs()).toEqual(['vendors.tabs.record']);

    fixture.destroy();
    await open(undefined);
    expect(tabs()).toEqual(['vendors.tabs.record']);
  });

  it('opens the tab its address names once the vendor is read, and names the one chosen', async () => {
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/?tab=purchases');
    await open('v1');
    const onView = (): string =>
      (
        fixture.nativeElement.querySelector('[role="tab"][aria-selected="true"]') as HTMLElement
      ).textContent!.trim();
    expect(onView()).toBe('vendors.tabs.record');

    vendor.set(sotumag);
    await settle();
    await settle();
    expect(onView()).toBe('purchase_history.tab');

    (fixture.nativeElement.querySelector('[role="tab"]') as HTMLElement).click();
    await settle();
    await vi.waitFor(() => expect(router.url).toBe('/'));
  });

  it('shows a reader the vendor without a way to save it', async () => {
    auth.hasPermission.mockReturnValue(false);
    vendor.set(sotumag);
    await open('v1');

    expect(q('vendor-read-only')).not.toBeNull();
    expect(q('record-save')).toBeNull();
  });

  it('offers « Réessayer » only after a read failed, never under a refused save, and reads again as on opening', async () => {
    await open('v1');
    error.set('network');
    await settle();
    expect(q('vendor-error')).not.toBeNull();
    expect(q('vendor-retry')).toBeNull();

    readFailed.set(true);
    await settle();
    const before = facade.loadVendor.mock.calls.length;
    q('vendor-retry')!.click();

    expect(facade.loadVendor).toHaveBeenCalledTimes(before + 1);
  });

  it('takes what « Réessayer » read of the open vendor into its form, and counts nothing nobody typed', async () => {
    vendor.set(sotumag);
    await open('v1');
    readFailed.set(true);
    error.set('network');
    await settle();
    facade.loadVendor.mockImplementationOnce(async () =>
      vendor.set({ ...sotumag, version: 2, phone: '+21671000000' }),
    );

    q('vendor-retry')!.click();
    await settle();
    await settle();

    expect((q('field-phone') as HTMLInputElement).value).toBe('71 000 000');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
  });

  it('puts a new vendor back to what its form opened on', async () => {
    await open(undefined);
    const country = (q('field-countryCode') as HTMLInputElement).value;
    expect(country).toBe('TN');
    type('field-name', 'Sotumag');
    type('field-countryCode', 'FR');
    await settle();

    q('record-revert')!.click();
    await settle();

    expect((q('field-name') as HTMLInputElement).value).toBe('');
    expect((q('field-countryCode') as HTMLInputElement).value).toBe('TN');
    expect(q('record-changes')).toBeNull();
  });

  it('keeps what is typed when a category is renamed elsewhere, its new name offered', async () => {
    const categories = [{ id: 'k1', name: 'Fournitures', active: true }];
    optionsShown.set({ ...options, expenseCategories: categories });
    vendor.set({ ...sotumag, defaultExpenseCategoryId: 'k1' });
    await open('v1');
    type('field-name', 'Sotumag & fils');

    optionsShown.set({ ...options, expenseCategories: [{ ...categories[0]!, name: 'Papeterie' }] });
    await settle();

    expect((q('field-name') as HTMLInputElement).value).toBe('Sotumag & fils');
    expect(q('field-defaultExpenseCategoryId')?.textContent).toContain('Papeterie');
  });
});
