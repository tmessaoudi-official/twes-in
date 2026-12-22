// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { computed, signal } from '@angular/core';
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
import { SettingsApi } from '../shared/settings/settings-api';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { FiscalFacade } from './fiscal-facade';
import { FiscalTaxesPage } from './fiscal-taxes-page';
import type { CustomerTaxRegimeRow, TaxComponentRow } from './fiscal-types';
import { Feedback } from '../shared/feedback/feedback';
import {
  provideQuietFeedback,
  type RecordedFeedback,
  successToasts,
} from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import { ChangeReach } from '../shared/change-reach/change-reach';
import { ChangeReachApi } from '../shared/change-reach/change-reach-api';
import type { FieldRefusal } from '../shared/form/field-refusals';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      fiscal: {
        edit: 'Modifier',
        save: 'Enregistrer',
        cancel: 'Annuler',
        yes: 'Oui',
        no: 'Non',
        families: { vat: 'TVA', stamp: 'Droit de timbre' },
        taxes: {
          title: 'Taxes',
          add: 'Ajouter une taxe',
          name: 'Nom',
          amount: 'Montant',
          rate: 'Taux',
        },
        regimes: { title: 'Régimes', label: 'Régime', excluded: 'Taxes non facturées' },
        errors: { code_taken: 'Code déjà utilisé', invalid: 'Les valeurs ont été refusées.' },
      },
      import: {
        rejections: {
          at_most: 'Attendu : {{max}} au plus.',
          not_one_of: 'Attendu : {{choices}}.',
        },
      },
    });
  }
}

const vat: TaxComponentRow = {
  id: 't1',
  code: 'TVA19',
  name: 'TVA 19 %',
  kind: 'percentage_line',
  family: 'vat',
  rate: '19.000',
  amount: null,
  threshold: null,
  entersVatBase: false,
  isDefault: true,
  isActive: true,
  exemptionMention: null,
  exemptionMentionPrinted: false,
  sortOrder: 10,
  names: {},
  salesAccount: null,
  purchasesAccount: null,
  version: 1,
};

const stamp: TaxComponentRow = {
  ...vat,
  id: 's1',
  code: 'TIMBRE',
  name: 'Droit de timbre',
  kind: 'fixed_document',
  family: 'stamp',
  rate: null,
  amount: '1.000',
  sortOrder: 50,
};

const exportRegime: CustomerTaxRegimeRow = {
  code: 'export',
  label: 'Export',
  excludedFamilies: ['vat'],
  hasMention: true,
  sortOrder: 40,
};

describe('FiscalTaxesPage', () => {
  const taxes = signal<readonly TaxComponentRow[]>([]);
  const error = signal<string | null>(null);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const asking = signal(false);
  const reach = { confirmed: vi.fn(), asking: asking.asReadonly() };
  const reachApi = { ofTax: vi.fn() };
  const fiscal = {
    taxes: taxes.asReadonly(),
    regimes: signal<readonly CustomerTaxRegimeRow[]>([exportRegime]).asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: computed(() => error() !== null),
    refusals: refusals.asReadonly(),
    loadTaxes: vi.fn(),
    createTax: vi.fn(),
    reviseTax: vi.fn(),
    clearError: vi.fn(),
  };
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme', currency: 'TND' } }),
    hasPermission: vi.fn(),
  };
  let fixture: ComponentFixture<FiscalTaxesPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function settle(target: ComponentFixture<FiscalTaxesPage> = fixture): Promise<void> {
    target.detectChanges();
    await target.whenStable();
    target.detectChanges();
  }

  beforeEach(async () => {
    taxes.set([vat, stamp]);
    error.set(null);
    asking.set(false);
    refusals.set([]);
    fiscal.loadTaxes.mockReset().mockResolvedValue(undefined);
    fiscal.createTax.mockReset().mockResolvedValue(true);
    fiscal.reviseTax.mockReset().mockResolvedValue(true);
    reach.confirmed.mockReset().mockImplementation(async (_change: string, read: () => unknown) => {
      await read();
      return true;
    });
    reachApi.ofTax.mockReset().mockResolvedValue({ uses: [], lacking: [] });
    fiscal.clearError.mockReset().mockImplementation(() => error.set(null));
    auth.hasPermission.mockReset().mockReturnValue(true);

    TestBed.configureTestingModule({
      imports: [FiscalTaxesPage],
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
        { provide: FiscalFacade, useValue: fiscal },
        { provide: ChangeReach, useValue: reach },
        { provide: ChangeReachApi, useValue: reachApi },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        // The company prints in French, and one of its customers in Arabic.
        {
          provide: SettingsApi,
          useValue: { valuesInUse: async () => ({ company: 'fr', parties: ['ar'] }) },
        },
      ],
    });
    fixture = TestBed.createComponent(FiscalTaxesPage);
    await settle();
  });

  it('loads the taxes of the company being worked in', () => {
    expect(fiscal.loadTaxes).toHaveBeenCalledWith('c1');
  });

  it('shows each tax with its translated family and its rate or amount', () => {
    expect(q('tax-TVA19')?.textContent).toContain('TVA');
    // A rate and an amount read as every other figure does, through the pipes (audit 2026-10-06, V-14).
    expect(q('tax-TVA19')?.textContent?.replace(/\s/g, ' ')).toContain('19 %');
    expect(q('tax-TVA19')?.textContent).not.toContain('19.000');
    expect(q('tax-TIMBRE')?.textContent).toContain('Droit de timbre');
    expect(q('tax-TIMBRE')?.textContent).toContain('1,000');
    // A fixed amount says its currency, so it does not read as a rate beside the percentages.
    expect(q('tax-TIMBRE')?.textContent).toContain('TND');
  });

  it('lists the customer regimes with the taxes they do not charge', () => {
    expect(q('regime-export')?.textContent).toContain('Export');
    expect(q('regime-export')?.textContent).toContain('TVA');
  });

  it('revises a stamp with an amount and no rate, under its own code and family', async () => {
    q('row-action-edit-s1')!.click();
    await settle();

    expect(q('field-amount')).not.toBeNull();
    expect(q('field-rate')).toBeNull();
    expect(q('field-code')).toBeNull();

    const name = q('field-name') as HTMLInputElement;
    name.value = 'Timbre fiscal';
    name.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    q('tax-save')!.click();
    await settle();

    expect(fiscal.reviseTax).toHaveBeenCalledWith(
      'c1',
      's1',
      expect.objectContaining({
        code: 'TIMBRE',
        family: 'stamp',
        name: 'Timbre fiscal',
        amount: '1.000',
        rate: null,
      }),
      1,
    );
    expect(q('tax-form')).toBeNull();
    expect(successToasts()).toContain('fiscal.taxes.saved');
    // A name is nothing a draft takes again at issue: nothing is counted, nothing asked.
    expect(reach.confirmed).not.toHaveBeenCalled();
  });

  // FC#32: a value the drafts carrying the tax take again at issue counts them first, and the person decides.
  it.each([
    [false, 0],
    [true, 1],
  ])(
    'asks before a new amount reaches the drafts carrying the tax (saved: %s)',
    async (yes, saves) => {
      reach.confirmed.mockImplementation(async (_change: string, read: () => unknown) => {
        await read();
        return yes;
      });
      q('row-action-edit-s1')!.click();
      await settle();
      const amount = q('field-amount') as HTMLInputElement;
      amount.value = '1.500';
      amount.dispatchEvent(new Event('input'));
      fixture.detectChanges();
      q('tax-save')!.click();
      await settle();

      expect(reach.confirmed).toHaveBeenCalledWith(
        'tax',
        expect.any(Function),
        expect.any(Function),
      );
      expect(reachApi.ofTax).toHaveBeenCalledWith('c1', 's1');
      expect(fiscal.reviseTax).toHaveBeenCalledTimes(saves);
    },
  );

  // S1.15a: a tax switched off stays on the drafts carrying it and is charged at issue, so they are counted first; a
  // deactivation that also changes a value asks once, as a deactivation.
  it.each([
    [false, false, 0],
    [true, false, 1],
    [false, true, 0],
  ])(
    'asks before a tax still carried is switched off (saved: %s, amount changed too: %s)',
    async (yes, amountToo, saves) => {
      reach.confirmed.mockImplementation(async (_change: string, read: () => unknown) => {
        await read();
        return yes;
      });
      q('row-action-edit-s1')!.click();
      await settle();
      if (amountToo) {
        const amount = q('field-amount') as HTMLInputElement;
        amount.value = '1.500';
        amount.dispatchEvent(new Event('input'));
      }
      (q('field-isActive')!.querySelector('input') as HTMLInputElement).click();
      fixture.detectChanges();
      q('tax-save')!.click();
      await settle();

      expect(reach.confirmed).toHaveBeenCalledTimes(1);
      expect(reach.confirmed).toHaveBeenCalledWith(
        'tax_retired',
        expect.any(Function),
        expect.any(Function),
      );
      expect(reachApi.ofTax).toHaveBeenCalledWith('c1', 's1');
      expect(fiscal.reviseTax).toHaveBeenCalledTimes(saves);
    },
  );

  it('after a save refused as made over a version saved since, merges what was saved, says nothing was, and saves on it next', async () => {
    q('row-action-edit-s1')!.click();
    await settle();
    fiscal.reviseTax.mockImplementationOnce(async () => {
      error.set('record_changed');
      return false;
    });
    fiscal.loadTaxes.mockImplementationOnce(async () =>
      taxes.set([vat, { ...stamp, amount: '1.500', version: 2 }]),
    );

    const name = q('field-name') as HTMLInputElement;
    name.value = 'Timbre fiscal';
    name.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    q('tax-save')!.click();
    await settle();
    // The decimal field shows the screen's separator; the control keeps the API's point.
    await vi.waitFor(() => expect((q('field-amount') as HTMLInputElement).value).toBe('1,500'));

    expect((q('field-name') as HTMLInputElement).value).toBe('Timbre fiscal');
    expect(q('tax-form')).not.toBeNull();
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual({
      kind: 'failure',
      key: 'live.saved_since',
      params: undefined,
    });

    fixture.detectChanges();

    q('tax-save')!.click();
    await settle();
    expect(fiscal.reviseTax).toHaveBeenLastCalledWith(
      'c1',
      's1',
      expect.objectContaining({ name: 'Timbre fiscal', amount: '1.500' }),
      2,
    );
  });

  it('takes into the open form what another person saved on the same tax', async () => {
    q('row-action-edit-s1')!.click();
    await settle();
    fiscal.loadTaxes.mockImplementationOnce(async () =>
      taxes.set([vat, { ...stamp, name: 'Timbre', version: 2 }]),
    );

    await announceSaved('tax_component', 's1');
    await settle();

    expect((q('field-name') as HTMLInputElement).value).toBe('Timbre');
  });

  const typeIn = async (field: string, value: string): Promise<void> => {
    const input = q(field) as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
    await settle();
  };

  /** Another person saves the open tax, which the list reads again and the form takes. */
  const savedElsewhere = async (saved: TaxComponentRow): Promise<void> => {
    fiscal.loadTaxes.mockImplementationOnce(async () =>
      taxes.set(taxes().map((row) => (row.id === saved.id ? saved : row))),
    );
    await announceSaved('tax_component', saved.id);
    await settle();
  };

  it('compares the save with the tax as it is now saved, not as it was opened', async () => {
    q('row-action-edit-t1')!.click();
    await settle();
    await savedElsewhere({ ...vat, rate: '20.000', version: 2 });

    // The rate moved elsewhere is no change of this save's: a new name alone asks nothing.
    await typeIn('field-name', 'TVA normale');
    q('tax-save')!.click();
    await settle();
    expect(reach.confirmed).not.toHaveBeenCalled();
    expect(fiscal.reviseTax).toHaveBeenCalledTimes(1);
  });

  it('asks before putting back the rate the tax was opened with, once another was saved since', async () => {
    q('row-action-edit-t1')!.click();
    await settle();
    await savedElsewhere({ ...vat, rate: '20.000', version: 2 });

    await typeIn('field-rate', '19');
    q('tax-save')!.click();
    await settle();
    expect(reach.confirmed).toHaveBeenCalledWith('tax', expect.any(Function), expect.any(Function));
  });

  it('sends the version the question was asked about, so a save made meanwhile is not written over', async () => {
    let answer: (yes: boolean) => void = () => undefined;
    reach.confirmed.mockImplementation(() => new Promise<boolean>((resolve) => (answer = resolve)));
    q('row-action-edit-t1')!.click();
    await settle();
    await typeIn('field-rate', '21');
    q('tax-save')!.click();
    await settle();
    await savedElsewhere({ ...vat, name: 'TVA normale', version: 2 });
    answer(true);
    await settle();

    expect(fiscal.reviseTax).toHaveBeenCalledWith('c1', 't1', expect.anything(), 1);
  });

  it('holds the save while the reach of the change is being asked', async () => {
    q('row-action-edit-t1')!.click();
    await settle();
    await typeIn('field-rate', '21');
    expect((q('tax-save') as HTMLButtonElement).disabled).toBe(false);

    asking.set(true);
    await settle();
    expect((q('tax-save') as HTMLButtonElement).disabled).toBe(true);
  });

  it('asks nothing of a tax whose form was closed meanwhile', async () => {
    let open: () => boolean = () => true;
    reach.confirmed.mockImplementation((_change: string, _read: unknown, wanted: () => boolean) => {
      open = wanted;
      return new Promise<boolean>(() => undefined);
    });
    q('row-action-edit-t1')!.click();
    await settle();
    await typeIn('field-rate', '21');
    q('tax-save')!.click();
    await settle();
    expect(open()).toBe(true);

    q('tax-cancel')!.click();
    await settle();
    expect(open()).toBe(false);
  });

  it('keeps the form open when the API refused', async () => {
    fiscal.createTax.mockResolvedValue(false);
    q('tax-add')!.click();
    await settle();
    for (const [id, value] of [
      ['field-code', 'TVA19'],
      ['field-name', 'Encore'],
      ['field-rate', '19'],
    ]) {
      const input = q(id) as HTMLInputElement;
      input.value = value;
      input.dispatchEvent(new Event('input'));
    }
    fixture.detectChanges();
    q('tax-save')!.click();
    await settle();

    expect(fiscal.createTax).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ code: 'TVA19', family: 'vat', rate: '19' }),
    );
    expect(q('tax-form')).not.toBeNull();
  });

  it('says on its field what a save was refused for, in its words, and nothing above the form', async () => {
    fiscal.createTax.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'rate', reason: 'at_most', params: { max: 100 } }]);
      return false;
    });
    q('tax-add')!.click();
    await settle();
    for (const [id, value] of [
      ['field-code', 'TVA150'],
      ['field-name', 'TVA 150 %'],
      ['field-rate', '150'],
    ]) {
      const input = q(id) as HTMLInputElement;
      input.value = value;
      input.dispatchEvent(new Event('input'));
    }
    fixture.detectChanges();
    q('tax-save')!.click();
    await settle();

    expect(q('field-error-rate')?.textContent).toContain('Attendu : 100 au plus.');
    expect(q('taxes-error')).toBeNull();
  });

  it('says above the form, in its words, what a save was refused for on no field of it', async () => {
    q('row-action-edit-t1')!.click();
    await settle();
    fiscal.reviseTax.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'names', reason: 'not_one_of', params: { choices: 'fr, en, ar' } }]);
      return false;
    });
    const name = q('field-name') as HTMLInputElement;
    name.value = 'TVA';
    name.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    q('tax-save')!.click();
    await settle();

    expect(q('taxes-error')?.textContent).toContain('Attendu : fr, en, ar.');
    expect(q('taxes-error')?.textContent).not.toContain('Les valeurs ont été refusées.');
  });

  it('asks a new tax for its exemption mention where the taxes of the company print one', async () => {
    q('tax-add')!.click();
    await settle();
    expect(q('field-exemptionMention')).toBeNull();
    q('tax-cancel')!.click();
    await settle();

    taxes.set([{ ...vat, exemptionMentionPrinted: true }, stamp]);
    q('tax-add')!.click();
    await settle();
    expect(q('field-exemptionMention')).not.toBeNull();
  });

  it('hides adding and editing from someone who may only read', async () => {
    auth.hasPermission.mockReturnValue(false);
    const reader = TestBed.createComponent(FiscalTaxesPage);
    await settle(reader);

    expect(reader.nativeElement.querySelector('[data-testid="tax-add"]')).toBeNull();
    expect(reader.nativeElement.querySelector('[data-testid="row-action-edit-t1"]')).toBeNull();
    expect(reader.nativeElement.querySelector('[data-testid="tax-TVA19"]')).not.toBeNull();
  });
});
