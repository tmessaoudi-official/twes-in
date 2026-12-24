// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { provideRouter } from '@angular/router';
import { AuthFacade } from '../auth/auth-facade';
import { ThemeFacade } from '../shared/theme/theme-facade';
import { Session } from '../shared/session/session';
import type { SettingRow, SettingsError } from '../shared/settings/settings-types';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { CompanySettings } from './company-settings-facade';
import { FiscalFacade } from '../fiscal/fiscal-facade';
import type { TaxComponentRow, UnitRow } from '../fiscal/fiscal-types';
import { SettingsPage } from './settings-page';
import {
  failureToasts,
  provideQuietFeedback,
  RecordedFeedback,
  successToasts,
} from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import { Feedback } from '../shared/feedback/feedback';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import type { FieldRefusal } from '../shared/form/field-refusals';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      nav: { settings: 'Valeurs par défaut' },
      settings: {
        saved: 'Enregistré',
        refused_line: '{{label}} : {{reason}}',
        document: { payment_terms_days: 'Délai de paiement' },
      },
      import: { rejections: { at_least: 'Attendu : {{min}} ou plus.' } },
      modules: { whatsapp: 'Envoi par WhatsApp', zakat: 'Zakat' },
      coming: { whatsapp: { settings: 'Le numéro d’envoi et le texte des messages.' } },
      shell: { soon: 'Bientôt' },
    });
  }
}

const terms: SettingRow = {
  key: 'document.payment_terms_days',
  chain: 'parties',
  type: 'int',
  labelKey: 'settings.document.payment_terms_days',
  module: 'core',
  defaultValue: 30,
  value: 45,
  source: 'company',
  levels: [{ level: 'company', value: 45 }],
  overridableLevels: ['company', 'customer_group', 'customer', 'document'],
  versions: { company: 1 },
  writableLevels: ['company'],
  choices: [],
  min: '0',
  max: '365',
  maxLength: null,
  pattern: null,
};

/** A setting of the plan's own chain: a decimal the company sets and nothing below it overrides. */
const rackWidth: SettingRow = {
  ...terms,
  key: 'venue.shape.rack.width',
  chain: 'venue',
  type: 'decimal',
  labelKey: 'settings.venue.shape.rack.width',
  module: 'inventory',
  defaultValue: '3.900',
  value: '2.400',
  levels: [{ level: 'company', value: '2.400' }],
  overridableLevels: ['company'],
  versions: { company: 1 },
  min: '0.250',
  max: '9999.999',
};

describe('SettingsPage', () => {
  const rows = signal<readonly SettingRow[]>([terms, rackWidth]);
  const error = signal<SettingsError | null>(null);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const readFailed = signal(false);
  const settings = {
    rows: rows.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: readFailed.asReadonly(),
    refusals: refusals.asReadonly(),
    load: vi.fn(),
    refresh: vi.fn(async () => undefined),
    save: vi.fn(),
    reset: vi.fn(),
    clearError: vi.fn(),
  };
  const auth = {
    me: () => ({
      user: { id: 'u1' },
      company: { id: 'c1', name: 'Acme' },
      // A key this page declares no card for is left out.
      plannedModules: [
        { key: 'zakat', planned: 'later' },
        { key: 'whatsapp', planned: 'v1' },
        { key: 'ratings', planned: 'later' },
      ],
    }),
    hasPermission: vi.fn(),
  };
  const units = signal<readonly UnitRow[]>([]);
  const taxes = signal<readonly TaxComponentRow[]>([]);
  const fiscalError = signal<string | null>(null);
  const fiscal = {
    error: fiscalError.asReadonly(),
    readFailed: () => fiscalError() !== null,
    units: units.asReadonly(),
    loadUnits: vi.fn(),
    taxes: taxes.asReadonly(),
    loadTaxes: vi.fn(),
  };
  let fixture: ComponentFixture<SettingsPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  async function open(): Promise<void> {
    TestBed.configureTestingModule({
      imports: [SettingsPage],
      providers: [
        ...provideQuietFeedback(),
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: CompanySettings, useValue: settings },
        { provide: FiscalFacade, useValue: fiscal },
        // A decimal field reads the screen's own number format, which reaches it through the presentation chain.
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
      ],
    });
    fixture = TestBed.createComponent(SettingsPage);
    await settle();
  }

  beforeEach(() => {
    readFailed.set(false);
    rows.set([terms]);
    error.set(null);
    refusals.set([]);
    settings.clearError.mockReset();
    settings.load.mockReset().mockResolvedValue(undefined);
    settings.save.mockReset().mockResolvedValue(true);
    settings.reset.mockReset().mockResolvedValue(true);
    auth.hasPermission.mockReset().mockReturnValue(true);
    units.set([]);
    fiscalError.set(null);
    fiscal.loadUnits.mockReset().mockResolvedValue(undefined);
    taxes.set([]);
    fiscal.loadTaxes.mockReset().mockResolvedValue(undefined);
  });

  it("offers the default unit as the company's units by name, read with the settings", async () => {
    rows.set([
      {
        ...terms,
        key: 'article.default_unit',
        chain: 'articles',
        type: 'text',
        labelKey: 'settings.article.default_unit',
        defaultValue: 'C62',
        value: 'C62',
        levels: [],
        source: null,
        min: null,
        pattern: '/^[A-Z0-9]{2,3}$/',
      },
    ]);
    fiscal.loadUnits.mockImplementation(async () =>
      units.set([
        {
          id: 'u',
          code: 'C62',
          name: 'Pièce',
          decimals: 0,
          isActive: true,
          sortOrder: 0,
          names: {},
          version: 1,
        },
      ]),
    );
    await open();

    expect(fiscal.loadUnits).toHaveBeenCalledWith('c1');
    expect(fiscal.loadTaxes).toHaveBeenCalledWith('c1');
    expect(q('field-article__default_unit')?.textContent).toContain('Pièce');
    expect(q('field-article__default_unit')?.textContent).not.toContain('C62');
  });

  it('says the units or the taxes could not be read, and reads them alone again on « Réessayer »', async () => {
    await open();
    expect(q('settings-choices-unread')).toBeNull();

    fiscalError.set('network');
    await settle();
    expect(q('settings-choices-unread')?.textContent).toContain('settings.choices_unread');
    const settingsReads = settings.load.mock.calls.length;
    const reads = fiscal.loadUnits.mock.calls.length;
    q('settings-choices-retry')!.click();

    expect(fiscal.loadUnits).toHaveBeenCalledTimes(reads + 1);
    expect(fiscal.loadTaxes).toHaveBeenCalledTimes(reads + 1);
    expect(settings.load).toHaveBeenCalledTimes(settingsReads);
  });

  it.each(['unit', 'tax_component'])(
    'reads the units and the taxes it offers again once a %s changes elsewhere',
    async (kind) => {
      await open();
      const reads = fiscal.loadTaxes.mock.calls.length;

      await announceSaved(kind, 'x1');

      expect(fiscal.loadUnits).toHaveBeenCalledTimes(reads + 1);
      expect(fiscal.loadTaxes).toHaveBeenCalledTimes(reads + 1);
    },
  );

  it("loads the company's settings and shows each at the company's value", async () => {
    await open();

    expect(settings.load).toHaveBeenCalledWith('c1');
    expect(auth.hasPermission).toHaveBeenCalledWith('company.settings');
    expect((q('field-document__payment_terms_days') as HTMLInputElement).value).toBe('45');
  });

  /**
   * The chain a company sets is a SECTION on this page, so a new one has to draw — its own heading and its own
   * fields. A chain whose settings resolve but whose section never renders is the failure this catches.
   */
  it('is titled by the entry it is chosen as in the settings list', async () => {
    // Audit 2026-10-06 V-15: chosen as « Valeurs par défaut », it said « Paramètres », the whole area's name.
    await open();
    expect(q('settings-title')?.textContent?.trim()).toBe('Valeurs par défaut');
  });

  it('draws a section for every chain, the plan’s own included', async () => {
    rows.set([terms, rackWidth]);
    await open();

    // Both sections, each with its own field: a chain whose rows resolve but whose section never draws is a
    // settings page that silently forgets a whole family of settings.
    expect((q('field-document__payment_terms_days') as HTMLInputElement).value).toBe('45');
    // A decimal is shown with the screen's own separator, the comma; the point is what the control keeps and what
    // crosses the wire. Seeing '2,400' here is the field rendering as a measurement and not as plain text.
    expect((q('field-venue__shape__rack__width') as HTMLInputElement).value).toBe('2,400');
  });

  it('counts what is typed beside the title, holds the page while it is unsaved, and saves it from the bar', async () => {
    // A decimal field beside the integer: the opened page must count nothing, whatever form each value is held in.
    rows.set([terms, rackWidth]);
    await open();
    const unsaved = TestBed.inject(UnsavedChanges);
    expect(
      q('settings-header')?.querySelector('[data-testid="record-bar"]') ?? null,
    ).not.toBeNull();
    expect(q('record-changes')).toBeNull();
    expect(unsaved.count()).toBe(0);
    expect((q('record-save') as HTMLButtonElement).disabled).toBe(true);

    const input = q('field-document__payment_terms_days') as HTMLInputElement;
    input.value = '60';
    input.dispatchEvent(new Event('input'));
    await settle();

    expect(q('record-changes')?.dataset['count']).toBe('1');
    expect(unsaved.count()).toBe(1);
    // A reload or a closed tab is held by the browser's own question while something is unsaved.
    const leaving = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(leaving);
    expect(leaving.defaultPrevented).toBe(true);

    // The facade holds the chain as the API answers it once saved.
    settings.save.mockImplementationOnce(async () => {
      rows.set([{ ...terms, value: 60, levels: [{ level: 'company', value: 60 }] }, rackWidth]);
      return true;
    });
    q('record-save')!.click();
    await settle();
    expect(settings.save).toHaveBeenCalledWith('c1', [
      { key: 'document.payment_terms_days', value: 60, version: 1 },
    ]);
    expect(unsaved.count()).toBe(0);
    expect(q('record-changes')).toBeNull();
  });

  it('saves only what changed, at the company level', async () => {
    await open();
    const input = q('field-document__payment_terms_days') as HTMLInputElement;
    input.value = '60';
    input.dispatchEvent(new Event('input'));
    // The bar's save is offered once the change is drawn.
    await settle();
    q('record-save')!.click();
    await settle();

    expect(settings.save).toHaveBeenCalledWith('c1', [
      { key: 'document.payment_terms_days', value: 60, version: 1 },
    ]);
    expect(successToasts()).toContain('settings.saved');
  });

  it('after a save refused as made over a version saved since, merges what was saved, says nothing was, and saves on it next', async () => {
    await open();
    settings.save.mockImplementationOnce(async () => {
      error.set('record_changed');
      return false;
    });
    settings.clearError.mockImplementationOnce(() => error.set(null));
    settings.load.mockImplementationOnce(async () =>
      rows.set([
        { ...terms, levels: [{ level: 'company', value: 45 }], versions: { company: 2 } },
        {
          ...rackWidth,
          levels: [{ level: 'company', value: '2.500' }],
          versions: { company: 4 },
        },
      ]),
    );
    rows.set([terms, rackWidth]);
    await settle();

    const input = q('field-document__payment_terms_days') as HTMLInputElement;
    input.value = '60';
    input.dispatchEvent(new Event('input'));
    // The bar's save is offered once the change is drawn.
    await settle();
    q('record-save')!.click();
    await settle();
    await vi.waitFor(() =>
      expect((q('field-venue__shape__rack__width') as HTMLInputElement).value).toBe('2,500'),
    );

    expect(input.value).toBe('60');
    expect(error()).toBeNull();
    expect(failureToasts()).toEqual(['live.saved_since']);
    expect(successToasts()).not.toContain('settings.saved');

    settings.save.mockResolvedValueOnce(true);
    q('record-save')!.click();
    await settle();
    expect(settings.save).toHaveBeenLastCalledWith('c1', [
      { key: 'document.payment_terms_days', value: 60, version: 2 },
    ]);
  });

  it('says each refused setting on its field, and names in words one the form does not show', async () => {
    rows.set([terms, rackWidth]);
    await open();
    settings.save.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([
        {
          field: 'document__payment_terms_days',
          reason: 'whole_number_between',
          params: { min: 0, max: 365 },
        },
        { field: 'venue__shape__rack__depth', reason: 'at_least', params: { min: '0.250' } },
      ]);
      return false;
    });
    const input = q('field-document__payment_terms_days') as HTMLInputElement;
    input.value = '60';
    input.dispatchEvent(new Event('input'));
    await settle();
    q('record-save')!.click();
    await settle();

    expect(q('field-error-document__payment_terms_days')).not.toBeNull();
    const unplaced = q('settings-refused');
    expect(unplaced?.querySelectorAll('li')).toHaveLength(1);
    expect(q('settings-refused-venue__shape__rack__depth')?.textContent).toContain('Attendu');
    expect(q('settings-error')?.getAttribute('role')).toBe('alert');
    expect(successToasts()).not.toContain('settings.saved');
  });

  it('keeps what is typed when the chain is read again with the same content', async () => {
    await open();
    const input = q('field-document__payment_terms_days') as HTMLInputElement;
    input.value = '10';
    input.dispatchEvent(new Event('input'));

    rows.set([{ ...terms, levels: [...terms.levels] }]);
    await settle();

    expect((q('field-document__payment_terms_days') as HTMLInputElement).value).toBe('10');
  });

  it('takes a value another person saved into a quiet form', async () => {
    await open();
    settings.load.mockImplementation(async () => {
      rows.set([{ ...terms, levels: [{ level: 'company', value: 60 }] }]);
    });

    await announceSaved('setting', 'row-1');
    await settle();

    expect((q('field-document__payment_terms_days') as HTMLInputElement).value).toBe('60');
  });

  it('resets a value the company holds to the level above, says so naming it, and takes it back', async () => {
    await open();
    q('settings-reset-document.payment_terms_days')!.click();
    await settle();

    expect(settings.reset).toHaveBeenCalledWith('c1', 'document.payment_terms_days');
    // Never « enregistré » for a value given up: the toast names it and offers it back.
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    expect(said).toEqual([
      expect.objectContaining({
        key: 'settings.overrides.reset_done',
        params: { label: 'Délai de paiement' },
        action: expect.objectContaining({ key: 'settings.overrides.undo' }),
      }),
    ]);

    // Taken back on the version the reset left: the row is gone, so none.
    rows.set([{ ...terms, levels: [], versions: {} }]);
    settings.save.mockResolvedValue(true);
    said[0].action!.run();
    await settle();
    expect(settings.save).toHaveBeenCalledWith('c1', [
      { key: 'document.payment_terms_days', value: 45, version: 0 },
    ]);
    expect(said[1]).toEqual(
      expect.objectContaining({
        key: 'settings.overrides.put_back',
        params: { label: 'Délai de paiement' },
      }),
    );
  });

  it('says as a toast that a value could not be put back once the page is left, which says it no more', async () => {
    await open();
    q('settings-reset-document.payment_terms_days')!.click();
    await settle();
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    fixture.destroy();
    settings.clearError.mockImplementationOnce(() => error.set(null));
    settings.save.mockImplementationOnce(async () => {
      error.set('network');
      return false;
    });

    said[0].action!.run();
    await vi.waitFor(() =>
      expect(said.at(-1)).toMatchObject({ kind: 'failure', key: 'settings.errors.network' }),
    );
    expect(error()).toBeNull();
  });

  it('neither loads nor offers the form without the settings permission', async () => {
    auth.hasPermission.mockReturnValue(false);
    await open();

    expect(settings.load).not.toHaveBeenCalled();
    expect(q('settings-forbidden')).not.toBeNull();
    expect(q('settings-form')).toBeNull();
  });

  // docs/SPEC.md § 7, 2026-09-26 10:08 and 18:17 (row 150, slice 5): one card per planned module, in words.
  it('says in words what each planned module will let a company set, with no field to fill in', async () => {
    await open();
    TestBed.inject(ThemeFacade).setShowComing(true);
    await settle();

    const cards = [...fixture.nativeElement.querySelectorAll('[data-testid^="settings-coming-"]')];
    expect(cards.map((card: Element) => card.getAttribute('data-testid'))).toEqual([
      'settings-coming-whatsapp',
      'settings-coming-zakat',
    ]);
    const whatsapp = q('settings-coming-whatsapp');
    expect(whatsapp?.textContent).toContain('Envoi par WhatsApp');
    expect(whatsapp?.textContent).toContain('Le numéro d’envoi et le texte des messages.');
    expect(whatsapp?.querySelector('[data-testid="soon"]')?.textContent?.trim()).toBe('Bientôt');
    expect(whatsapp?.querySelector('a')?.getAttribute('href')).toBe('/coming/whatsapp');
    // No fake field, and no default that would read as already chosen.
    expect(
      q('settings-coming')?.querySelector('input, select, textarea, mat-select, mat-slide-toggle'),
    ).toBeNull();
  });

  it('shows none of it when the person hides what is coming', async () => {
    await open();
    TestBed.inject(ThemeFacade).setShowComing(false);
    await settle();
    expect(q('settings-coming')).toBeNull();
  });

  it('offers « Réessayer » only after a read failed, never under a refused save, and reads again as on opening', async () => {
    await open();
    error.set('network');
    await settle();
    expect(q('settings-error')).not.toBeNull();
    expect(q('settings-retry')).toBeNull();

    readFailed.set(true);
    await settle();
    const before = settings.load.mock.calls.length;
    q('settings-retry')!.click();

    expect(settings.load).toHaveBeenCalledTimes(before + 1);
  });

  it('gives a key up and keeps what is typed in the others, then as it is taken back', async () => {
    rows.set([terms, rackWidth]);
    await open();
    const width = () => (q('field-venue__shape__rack__width') as HTMLInputElement).value;
    const input = q('field-venue__shape__rack__width') as HTMLInputElement;
    input.value = '3,1';
    input.dispatchEvent(new Event('input'));
    await settle();
    settings.reset.mockImplementation(async () => {
      rows.set([{ ...terms, value: 30, levels: [], versions: {} }, rackWidth]);
      return true;
    });

    q('settings-reset-document.payment_terms_days')!.click();
    await settle();
    expect((q('field-document__payment_terms_days') as HTMLInputElement).value).toBe('30');
    expect(width()).toBe('3,1');

    settings.save.mockImplementation(async () => {
      rows.set([{ ...terms, versions: { company: 2 } }, rackWidth]);
      return true;
    });
    (TestBed.inject(Feedback) as RecordedFeedback).said[0].action!.run();
    await settle();
    expect((q('field-document__payment_terms_days') as HTMLInputElement).value).toBe('45');
    expect(width()).toBe('3,1');
  });

  it.each([
    ['switched off since', [{ code: 'TVA19', name: 'TVA 19 %', isActive: false }]],
    ['not read, by a role that may not or after a failure', []],
  ])('saves the rest of the page while a late fee’s tax is %s', async (_, read) => {
    const lineTaxes: SettingRow = {
      ...terms,
      key: 'late_fees.line_taxes',
      chain: 'parties',
      type: 'json',
      labelKey: 'settings.late_fees.line_taxes',
      defaultValue: [],
      value: ['TVA19'],
      levels: [{ level: 'company', value: ['TVA19'] }],
      min: null,
      max: null,
    };
    taxes.set(
      read.map((tax) => ({ ...tax, kind: 'percentage_line' })) as unknown as TaxComponentRow[],
    );
    rows.set([terms, lineTaxes]);
    await open();
    const input = q('field-document__payment_terms_days') as HTMLInputElement;
    input.value = '10';
    input.dispatchEvent(new Event('input'));
    await settle();

    q('record-save')!.click();
    await settle();

    expect(settings.save).toHaveBeenCalledTimes(1);
    expect(settings.save.mock.calls[0]?.[1]).toEqual([
      expect.objectContaining({ key: 'document.payment_terms_days', value: 10 }),
    ]);
  });

  it('keeps what is typed before the units and the taxes arrive', async () => {
    const unit: SettingRow = {
      ...terms,
      key: 'article.default_unit',
      chain: 'articles',
      type: 'text',
      labelKey: 'settings.article.default_unit',
      defaultValue: 'C62',
      value: 'C62',
      levels: [],
      versions: {},
      min: null,
      max: null,
    };
    units.set([]);
    rows.set([terms, unit]);
    await open();
    const input = q('field-document__payment_terms_days') as HTMLInputElement;
    input.value = '10';
    input.dispatchEvent(new Event('input'));

    units.set([
      { id: 'u1', code: 'C62', name: 'Unité', decimals: 0, isActive: true, version: 1 },
    ] as unknown as readonly UnitRow[]);
    await settle();

    expect((q('field-document__payment_terms_days') as HTMLInputElement).value).toBe('10');
    units.set([]);
  });

  it('keeps what is typed while a save is on its way, and stands on what it kept', async () => {
    rows.set([terms, rackWidth]);
    await open();
    const type = (testId: string, value: string): void => {
      const input = q(testId) as HTMLInputElement;
      input.value = value;
      input.dispatchEvent(new Event('input'));
    };
    type('field-document__payment_terms_days', '10');
    await settle();
    settings.save.mockImplementation(async () => {
      type('field-venue__shape__rack__width', '3,1');
      rows.set([
        {
          ...terms,
          value: 10,
          levels: [{ level: 'company', value: 10 }],
          versions: { company: 2 },
        },
        rackWidth,
      ]);
      return true;
    });

    q('record-save')!.click();
    await settle();

    expect((q('field-venue__shape__rack__width') as HTMLInputElement).value).toBe('3,1');
    expect(q('record-changes')?.getAttribute('data-count')).toBe('1');
  });
});
