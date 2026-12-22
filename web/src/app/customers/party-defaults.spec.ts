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
import { AuthFacade } from '../auth/auth-facade';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import type { SettingRow, SettingsError } from '../shared/settings/settings-types';
import { PartyDefaults } from './party-defaults';
import { PartySettings } from './party-settings-facade';
import { provideQuietFeedback, RecordedFeedback } from '../shared/testing/feedback';
import { Feedback } from '../shared/feedback/feedback';
import { announceSaved } from '../shared/testing/live';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({ customers: { defaults: { errors: { invalid: 'Valeur refusée.' } } } });
  }
}

// As a customer of a group sees them: the group says 45 days, the customer says nothing yet.
const terms: SettingRow = {
  key: 'document.payment_terms_days',
  chain: 'parties',
  type: 'int',
  labelKey: 'settings.document.payment_terms_days',
  module: 'core',
  defaultValue: 30,
  value: 45,
  source: 'customer_group',
  levels: [{ level: 'customer_group', value: 45 }],
  overridableLevels: ['company', 'customer_group', 'customer', 'document'],
  versions: { customer_group: 1 },
  writableLevels: ['customer'],
  choices: [],
  min: 0,
  max: 365,
  maxLength: null,
  pattern: null,
};

describe('PartyDefaults', () => {
  const rows = signal<readonly SettingRow[]>([terms]);
  const error = signal<SettingsError | null>(null);
  const readFailed = signal(false);
  const facade = {
    rows: rows.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: readFailed.asReadonly(),
    refusals: signal([]).asReadonly(),
    load: vi.fn(),
    refresh: vi.fn(async () => undefined),
    save: vi.fn(),
    reset: vi.fn(),
    // Read as the screen holds them, unless a case shows another subject by then.
    rowsOf: vi.fn(async (): Promise<readonly SettingRow[] | null> => rows()),
    clearError: vi.fn(),
  };
  const auth = { me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }) };
  let fixture: ComponentFixture<PartyDefaults>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function open(): Promise<void> {
    fixture = TestBed.createComponent(PartyDefaults);
    fixture.componentRef.setInput('subject', { customerId: 'k1' });
    fixture.detectChanges();
    await settle();
  }

  /** The form comes a turn after the reading it waits for. */
  async function settle(): Promise<void> {
    await new Promise((resolve) => setTimeout(resolve));
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(() => {
    readFailed.set(false);
    rows.set([terms]);
    error.set(null);
    facade.load.mockReset().mockResolvedValue(undefined);
    facade.save.mockReset().mockResolvedValue(true);
    facade.reset.mockReset().mockResolvedValue(true);
    TestBed.configureTestingModule({
      imports: [PartyDefaults],
      providers: [
        ...provideQuietFeedback(),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: PartySettings, useValue: facade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
      ],
    });
  });

  it("reads the customer's parties chain and starts at what its group says", async () => {
    await open();

    expect(facade.load).toHaveBeenCalledWith('c1', { customerId: 'k1' });
    expect((q('field-document__payment_terms_days') as HTMLInputElement).value).toBe('45');
  });

  it("stores only what was changed, at the customer's level", async () => {
    await open();
    const input = q('field-document__payment_terms_days') as HTMLInputElement;
    input.value = '10';
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    q('party-defaults-save')!.click();
    await fixture.whenStable();

    expect(facade.save).toHaveBeenCalledWith('c1', { customerId: 'k1' }, [
      { key: 'document.payment_terms_days', value: 10, version: 0 },
    ]);
  });

  it('counts what is typed beside its title, holds the page while it is unsaved, and goes back from the bar', async () => {
    await open();
    const unsaved = TestBed.inject(UnsavedChanges);
    expect(
      q('party-defaults-header')?.querySelector('[data-testid="party-defaults-bar"]') ?? null,
    ).not.toBeNull();
    expect((q('party-defaults-save') as HTMLButtonElement).disabled).toBe(true);
    expect(unsaved.count()).toBe(0);

    const input = q('field-document__payment_terms_days') as HTMLInputElement;
    input.value = '10';
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();

    expect(q('party-defaults-changes')?.dataset['count']).toBe('1');
    expect(unsaved.count()).toBe(1);
    const leaving = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(leaving);
    expect(leaving.defaultPrevented).toBe(true);

    q('party-defaults-revert')!.click();
    fixture.detectChanges();
    expect(input.value).toBe('45');
    expect(unsaved.count()).toBe(0);
    expect(facade.save).not.toHaveBeenCalled();
  });

  it('keeps what is typed when the chain is read again with the same content', async () => {
    await open();
    const input = q('field-document__payment_terms_days') as HTMLInputElement;
    input.value = '10';
    input.dispatchEvent(new Event('input'));

    rows.set([{ ...terms, levels: [...terms.levels] }]);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();

    expect((q('field-document__payment_terms_days') as HTMLInputElement).value).toBe('10');
  });

  it('shows the values of another subject once they are read', async () => {
    await open();
    facade.load.mockImplementation(async () => {
      rows.set([{ ...terms, levels: [{ level: 'customer_group', value: 60 }] }]);
    });

    fixture.componentRef.setInput('subject', { customerId: 'k2' });
    fixture.detectChanges();
    await settle();

    expect(facade.load).toHaveBeenLastCalledWith('c1', { customerId: 'k2' });
    expect((q('field-document__payment_terms_days') as HTMLInputElement).value).toBe('60');
  });

  it('takes a value another person saved into a quiet form', async () => {
    await open();
    facade.load.mockImplementation(async () => {
      rows.set([{ ...terms, levels: [{ level: 'customer_group', value: 60 }] }]);
    });

    await announceSaved('setting', 'row-1');
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();

    expect((q('field-document__payment_terms_days') as HTMLInputElement).value).toBe('60');
  });

  it('offers to reset a value the customer holds, and says why a change was refused', async () => {
    rows.set([{ ...terms, levels: [...terms.levels, { level: 'customer', value: 10 }] }]);
    error.set('invalid');
    await open();

    q('party-defaults-reset-document.payment_terms_days')!.click();
    expect(facade.reset).toHaveBeenCalledWith(
      'c1',
      { customerId: 'k1' },
      'document.payment_terms_days',
    );
    expect(q('party-defaults-error')?.textContent).toContain('Valeur refusée');
  });

  it('says a reset gave the value up, naming it, and puts it back on the version the reset left', async () => {
    rows.set([
      {
        ...terms,
        levels: [...terms.levels, { level: 'customer', value: 10 }],
        versions: { customer_group: 1, customer: 3 },
      },
    ]);
    await open();

    q('party-defaults-reset-document.payment_terms_days')!.click();
    await fixture.whenStable();
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    expect(said).toEqual([
      expect.objectContaining({
        key: 'settings.overrides.reset_done',
        params: { label: 'settings.document.payment_terms_days' },
      }),
    ]);

    rows.set([terms]);
    said[0].action!.run();
    await fixture.whenStable();
    expect(facade.save).toHaveBeenCalledWith('c1', { customerId: 'k1' }, [
      { key: 'document.payment_terms_days', value: 10, version: 0 },
    ]);
    expect(said[1]).toEqual(expect.objectContaining({ key: 'settings.overrides.put_back' }));
  });

  it('shows a reader the values without a way to change them', async () => {
    rows.set([
      { ...terms, writableLevels: [], levels: [...terms.levels, { level: 'customer', value: 10 }] },
    ]);
    await open();

    expect((q('field-document__payment_terms_days') as HTMLInputElement).disabled).toBe(true);
    expect(q('party-defaults-bar')).toBeNull();
    expect(q('party-defaults-reset-document.payment_terms_days')).toBeNull();
  });

  it('offers « Réessayer » only after a read failed, never under a refused save, and reads again as on opening', async () => {
    await open();
    error.set('network');
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    expect(q('party-defaults-error')).not.toBeNull();
    expect(q('party-defaults-retry')).toBeNull();

    readFailed.set(true);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    const before = facade.load.mock.calls.length;
    q('party-defaults-retry')!.click();

    expect(facade.load).toHaveBeenCalledTimes(before + 1);
  });

  const discount: SettingRow = {
    ...terms,
    key: 'document.quote_validity_days',
    labelKey: 'settings.document.quote_validity_days',
    levels: [{ level: 'customer', value: 15 }],
    versions: { customer: 1 },
  };
  function type(testId: string, value: string): void {
    const input = q(testId) as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }

  it('keeps what is typed when the same subject is handed over again as a new object', async () => {
    await open();
    type('field-document__payment_terms_days', '10');
    facade.load.mockClear();

    fixture.componentRef.setInput('subject', { customerId: 'k1' });
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(facade.load).not.toHaveBeenCalled();
    expect((q('field-document__payment_terms_days') as HTMLInputElement).value).toBe('10');
  });

  it('gives a key up and keeps what is typed in the others', async () => {
    rows.set([terms, discount]);
    await open();
    type('field-document__payment_terms_days', '10');
    facade.reset.mockImplementation(async () => {
      rows.set([terms, { ...discount, levels: [], versions: {} }]);
      return true;
    });

    q('party-defaults-reset-document.quote_validity_days')!.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect((q('field-document__quote_validity_days') as HTMLInputElement).value).toBe('30');
    expect((q('field-document__payment_terms_days') as HTMLInputElement).value).toBe('10');
  });

  it('keeps what is typed when a read that failed is asked again', async () => {
    await open();
    type('field-document__payment_terms_days', '10');
    readFailed.set(true);
    error.set('network');
    fixture.detectChanges();

    q('party-defaults-retry')!.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect((q('field-document__payment_terms_days') as HTMLInputElement).value).toBe('10');
  });

  /** The read of the subject left answers last: what is typed on the one open since is not built over. */
  it('keeps what is typed on this subject when the one left answers late', async () => {
    let late: () => void = () => undefined;
    facade.load.mockImplementationOnce(() => new Promise<void>((resolve) => (late = resolve)));
    await open();
    fixture.componentRef.setInput('subject', { customerId: 'k2' });
    fixture.detectChanges();
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
    const input = q('field-document__payment_terms_days') as HTMLInputElement;
    input.value = '12';
    input.dispatchEvent(new Event('input'));

    late();
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();

    expect((q('field-document__payment_terms_days') as HTMLInputElement).value).toBe('12');
  });

  describe('« Annuler » on a reset, another subject open by then', () => {
    async function resetThenLeave(): Promise<void> {
      rows.set([
        {
          ...terms,
          levels: [...terms.levels, { level: 'customer', value: 10 }],
          versions: { customer_group: 1, customer: 3 },
        },
      ]);
      await open();
      q('party-defaults-reset-document.payment_terms_days')!.click();
      await fixture.whenStable();
      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();
      rows.set([{ ...terms, versions: { customer: 9 } }]);
      fixture.componentRef.setInput('subject', { customerId: 'k2' });
      fixture.detectChanges();
      await fixture.whenStable();
      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();
    }
    const said = () => (TestBed.inject(Feedback) as RecordedFeedback).said;

    it('puts the value back on its own subject, at the version that one holds', async () => {
      await resetThenLeave();
      facade.rowsOf.mockResolvedValueOnce([{ ...terms, versions: { customer: 4 } }]);

      said()[0].action!.run();
      await fixture.whenStable();
      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();

      expect(facade.rowsOf).toHaveBeenLastCalledWith('c1', { customerId: 'k1' });
      expect(facade.save).toHaveBeenLastCalledWith('c1', { customerId: 'k1' }, [
        { key: 'document.payment_terms_days', value: 10, version: 4 },
      ]);
      expect(said().at(-1)?.key).toBe('settings.overrides.put_back');
    });

    it('says a refusal as a toast, never as this subject’s', async () => {
      await resetThenLeave();
      facade.save.mockImplementationOnce(async () => {
        error.set('not_found');
        return false;
      });
      facade.clearError.mockImplementationOnce(() => error.set(null));

      said()[0].action!.run();
      await fixture.whenStable();
      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();

      expect(said().at(-1)).toEqual(
        expect.objectContaining({ key: 'customers.defaults.errors.not_found' }),
      );
      expect(q('party-defaults-error')).toBeNull();
    });
  });
});
