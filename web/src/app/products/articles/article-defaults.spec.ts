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
import { AuthFacade } from '../../auth/auth-facade';
import { UnsavedChanges } from '../../shared/form/unsaved-changes';
import { Session } from '../../shared/session/session';
import { BrowserStorageSettings } from '../../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../../shared/settings/settings-facade';
import type { SettingRow, SettingsError } from '../../shared/settings/settings-types';
import { FiscalFacade } from '../../fiscal/fiscal-facade';
import type { UnitRow } from '../../fiscal/fiscal-types';
import { ArticleDefaults } from './article-defaults';
import { ArticleSettings } from './article-settings-facade';
import { provideQuietFeedback, RecordedFeedback } from '../../shared/testing/feedback';
import { Feedback } from '../../shared/feedback/feedback';
import { announceSaved } from '../../shared/testing/live';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({ products: { defaults: { errors: { invalid: 'Valeur refusée.' } } } });
  }
}

// As a product of a category sees it: the category says hours, the product says nothing yet.
const unit: SettingRow = {
  key: 'article.default_unit',
  chain: 'articles',
  type: 'text',
  labelKey: 'settings.article.default_unit',
  module: 'core',
  defaultValue: 'C62',
  value: 'HUR',
  source: 'product_category',
  levels: [{ level: 'product_category', value: 'HUR' }],
  overridableLevels: ['company', 'product_category', 'product', 'document_line'],
  versions: { product_category: 1 },
  writableLevels: ['product'],
  choices: [],
  min: null,
  max: null,
  maxLength: null,
  pattern: '/^[A-Z0-9]{2,3}$/',
};

describe('ArticleDefaults', () => {
  const rows = signal<readonly SettingRow[]>([unit]);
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
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasPermission: () => true,
  };
  const units = signal<readonly UnitRow[]>([]);
  const fiscalError = signal<string | null>(null);
  const fiscal = {
    units: units.asReadonly(),
    loadUnits: vi.fn(),
    error: fiscalError.asReadonly(),
    readFailed: () => fiscalError() !== null,
  };
  let fixture: ComponentFixture<ArticleDefaults>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function open(
    subject: { productId: string } | { productCategoryId: string },
  ): Promise<void> {
    fixture = TestBed.createComponent(ArticleDefaults);
    fixture.componentRef.setInput('subject', subject);
    fixture.detectChanges();
    await settle();
  }

  /** The form waits for two reads together, which settle a few promise turns after the fakes answer. */
  async function settle(): Promise<void> {
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }

  beforeEach(() => {
    readFailed.set(false);
    rows.set([unit]);
    error.set(null);
    units.set([]);
    fiscalError.set(null);
    fiscal.loadUnits.mockReset().mockResolvedValue(undefined);
    facade.load.mockReset().mockResolvedValue(undefined);
    facade.save.mockReset().mockResolvedValue(true);
    facade.reset.mockReset().mockResolvedValue(true);
    TestBed.configureTestingModule({
      imports: [ArticleDefaults],
      providers: [
        ...provideQuietFeedback(),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: ArticleSettings, useValue: facade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        { provide: FiscalFacade, useValue: fiscal },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
      ],
    });
  });

  it("reads the product's articles chain and starts at what its category says", async () => {
    await open({ productId: 'p1' });

    expect(facade.load).toHaveBeenCalledWith('c1', { productId: 'p1' });
    expect((q('field-article__default_unit') as HTMLInputElement).value).toBe('HUR');
  });

  it("stores only what was changed, at the product's level", async () => {
    await open({ productId: 'p1' });
    const input = q('field-article__default_unit') as HTMLInputElement;
    input.value = 'KGM';
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    q('article-defaults-save')!.click();
    await fixture.whenStable();

    expect(facade.save).toHaveBeenCalledWith('c1', { productId: 'p1' }, [
      { key: 'article.default_unit', value: 'KGM', version: 0 },
    ]);
  });

  it("stores a category's own values at the category's level", async () => {
    rows.set([
      {
        ...unit,
        source: null,
        value: 'C62',
        levels: [],
        versions: { product_category: 3 },
        writableLevels: ['product_category'],
      },
    ]);
    await open({ productCategoryId: 'k1' });
    const input = q('field-article__default_unit') as HTMLInputElement;
    input.value = 'HUR';
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    q('article-defaults-save')!.click();
    await fixture.whenStable();

    expect(facade.save).toHaveBeenCalledWith('c1', { productCategoryId: 'k1' }, [
      { key: 'article.default_unit', value: 'HUR', version: 3 },
    ]);
  });

  it('counts what is typed beside its title, holds the page while it is unsaved, and goes back from the bar', async () => {
    await open({ productId: 'p1' });
    const unsaved = TestBed.inject(UnsavedChanges);
    expect(
      q('article-defaults-header')?.querySelector('[data-testid="article-defaults-bar"]') ?? null,
    ).not.toBeNull();
    expect((q('article-defaults-save') as HTMLButtonElement).disabled).toBe(true);
    expect(unsaved.count()).toBe(0);

    const input = q('field-article__default_unit') as HTMLInputElement;
    input.value = 'KGM';
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();

    expect(q('article-defaults-changes')?.dataset['count']).toBe('1');
    expect(unsaved.count()).toBe(1);
    const leaving = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(leaving);
    expect(leaving.defaultPrevented).toBe(true);

    q('article-defaults-revert')!.click();
    fixture.detectChanges();
    expect(input.value).toBe('HUR');
    expect(unsaved.count()).toBe(0);
    expect(facade.save).not.toHaveBeenCalled();
  });

  it('keeps what is typed when the chain is read again with the same content', async () => {
    await open({ productId: 'p1' });
    const input = q('field-article__default_unit') as HTMLInputElement;
    input.value = 'KGM';
    input.dispatchEvent(new Event('input'));

    rows.set([{ ...unit, levels: [...unit.levels] }]);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();

    expect((q('field-article__default_unit') as HTMLInputElement).value).toBe('KGM');
  });

  it('shows the values of another subject once they are read', async () => {
    await open({ productId: 'p1' });
    facade.load.mockImplementation(async () => {
      rows.set([{ ...unit, levels: [{ level: 'product_category', value: 'MTR' }] }]);
    });

    fixture.componentRef.setInput('subject', { productId: 'p2' });
    fixture.detectChanges();
    await settle();

    expect(facade.load).toHaveBeenLastCalledWith('c1', { productId: 'p2' });
    expect((q('field-article__default_unit') as HTMLInputElement).value).toBe('MTR');
  });

  it('takes a value another person saved into a quiet form', async () => {
    await open({ productId: 'p1' });
    facade.load.mockImplementation(async () => {
      rows.set([{ ...unit, levels: [{ level: 'product_category', value: 'MTR' }] }]);
    });

    await announceSaved('setting', 'row-1');
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();

    expect((q('field-article__default_unit') as HTMLInputElement).value).toBe('MTR');
  });

  it('offers to reset a value the product holds, and says why a change was refused', async () => {
    rows.set([{ ...unit, levels: [...unit.levels, { level: 'product', value: 'KGM' }] }]);
    error.set('invalid');
    await open({ productId: 'p1' });

    q('article-defaults-reset-article.default_unit')!.click();
    expect(facade.reset).toHaveBeenCalledWith('c1', { productId: 'p1' }, 'article.default_unit');
    expect(q('article-defaults-error')?.textContent).toContain('Valeur refusée');
  });

  it('says a reset gave the value up, naming it, and puts it back on the version the reset left', async () => {
    rows.set([
      {
        ...unit,
        levels: [...unit.levels, { level: 'product', value: 'KGM' }],
        versions: { ...unit.versions, product: 2 },
      },
    ]);
    await open({ productId: 'p1' });

    q('article-defaults-reset-article.default_unit')!.click();
    await fixture.whenStable();
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    expect(said).toEqual([
      expect.objectContaining({ key: 'settings.overrides.reset_done', action: expect.anything() }),
    ]);

    rows.set([unit]);
    said[0].action!.run();
    await fixture.whenStable();
    expect(facade.save).toHaveBeenCalledWith('c1', { productId: 'p1' }, [
      { key: 'article.default_unit', value: 'KGM', version: 0 },
    ]);
  });

  it('shows a reader the values without a way to change them', async () => {
    rows.set([
      { ...unit, writableLevels: [], levels: [...unit.levels, { level: 'product', value: 'KGM' }] },
    ]);
    await open({ productId: 'p1' });

    expect((q('field-article__default_unit') as HTMLInputElement).disabled).toBe(true);
    expect(q('article-defaults-bar')).toBeNull();
    expect(q('article-defaults-reset-article.default_unit')).toBeNull();
  });
  it("offers a category's default unit as the company's units by name, once they are read", async () => {
    units.set([
      {
        id: 'u1',
        code: 'C62',
        name: 'Unité',
        decimals: 0,
        isActive: true,
        sortOrder: 0,
        names: {},
        version: 1,
      },
      {
        id: 'u2',
        code: 'HUR',
        name: 'Heure',
        decimals: 2,
        isActive: true,
        sortOrder: 1,
        names: {},
        version: 1,
      },
    ]);
    await open({ productCategoryId: 'k1' });

    expect(fiscal.loadUnits).toHaveBeenCalledWith('c1');
    expect(q('field-article__default_unit')?.textContent).toContain('Heure');
    expect(q('field-article__default_unit')?.textContent).not.toContain('HUR');
  });

  /** A click on the code while the units are still on their way would land in a field about to become a choice. */
  it('draws the form only once the units are read, so the default unit is a choice from the start', async () => {
    let unitsRead: () => void = () => undefined;
    fiscal.loadUnits.mockReturnValue(
      new Promise<void>((resolve) => {
        unitsRead = () => {
          units.set([
            {
              id: 'u1',
              code: 'C62',
              name: 'Unité',
              decimals: 0,
              isActive: true,
              sortOrder: 0,
              names: {},
              version: 1,
            },
            {
              id: 'u2',
              code: 'HUR',
              name: 'Heure',
              decimals: 2,
              isActive: true,
              sortOrder: 1,
              names: {},
              version: 1,
            },
          ]);
          resolve();
        };
      }),
    );
    await open({ productCategoryId: 'k1' });
    expect(q('field-article__default_unit')).toBeNull();

    unitsRead();
    await settle();
    expect(q('field-article__default_unit')?.textContent).toContain('Heure');
    expect(q('field-article__default_unit')?.querySelector('input')).toBeNull();
  });

  it('offers « Réessayer » only after a read failed, never under a refused save, and reads again as on opening', async () => {
    await open({ productId: 'p1' });
    error.set('network');
    await settle();
    expect(q('article-defaults-error')).not.toBeNull();
    expect(q('article-defaults-retry')).toBeNull();

    readFailed.set(true);
    await settle();
    const before = facade.load.mock.calls.length;
    q('article-defaults-retry')!.click();

    expect(facade.load).toHaveBeenCalledTimes(before + 1);
  });

  it('says the units could not be read where the default unit is chosen, and reads them again on « Réessayer »', async () => {
    await open({ productId: 'p1' });
    expect(q('article-defaults-units-unread')).toBeNull();

    fiscalError.set('network');
    await settle();
    expect(q('article-defaults-units-unread')?.textContent).toContain('settings.units_unread');
    const reads = fiscal.loadUnits.mock.calls.length;
    q('article-defaults-units-retry')!.click();
    expect(fiscal.loadUnits).toHaveBeenCalledTimes(reads + 1);

    // A form without that field loses nothing by it.
    rows.set(rows().filter((row) => row.key !== 'article.default_unit'));
    await settle();
    expect(q('article-defaults-units-unread')).toBeNull();
  });

  it('reads the units it offers again once one changes elsewhere', async () => {
    await open({ productId: 'p1' });
    const reads = fiscal.loadUnits.mock.calls.length;

    await announceSaved('unit', 'u9');

    expect(fiscal.loadUnits).toHaveBeenCalledTimes(reads + 1);
  });

  /** The read of the subject left answers last: what is typed on the one open since is not built over. */
  it('keeps what is typed on this subject when the one left answers late', async () => {
    let late: () => void = () => undefined;
    facade.load.mockImplementationOnce(() => new Promise<void>((resolve) => (late = resolve)));
    await open({ productId: 'p1' });
    fixture.componentRef.setInput('subject', { productId: 'p2' });
    fixture.detectChanges();
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
    const input = q('field-article__default_unit') as HTMLInputElement;
    input.value = 'KGM';
    input.dispatchEvent(new Event('input'));

    late();
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();

    expect((q('field-article__default_unit') as HTMLInputElement).value).toBe('KGM');
  });

  describe('« Annuler » on a reset, another subject open by then', () => {
    async function resetThenLeave(): Promise<void> {
      rows.set([
        {
          ...unit,
          levels: [...unit.levels, { level: 'product', value: 'KGM' }],
          versions: { product_category: 1, product: 3 },
        },
      ]);
      await open({ productId: 'p1' });
      q('article-defaults-reset-article.default_unit')!.click();
      await fixture.whenStable();
      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();
      rows.set([{ ...unit, versions: { product: 9 } }]);
      fixture.componentRef.setInput('subject', { productId: 'p2' });
      fixture.detectChanges();
      await fixture.whenStable();
      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();
    }
    const said = () => (TestBed.inject(Feedback) as RecordedFeedback).said;

    it('puts the value back on its own subject, at the version that one holds', async () => {
      await resetThenLeave();
      facade.rowsOf.mockResolvedValueOnce([{ ...unit, versions: { product: 4 } }]);

      said()[0].action!.run();
      await fixture.whenStable();
      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();

      expect(facade.rowsOf).toHaveBeenLastCalledWith('c1', { productId: 'p1' });
      expect(facade.save).toHaveBeenLastCalledWith('c1', { productId: 'p1' }, [
        { key: 'article.default_unit', value: 'KGM', version: 4 },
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
        expect.objectContaining({ key: 'products.defaults.errors.not_found' }),
      );
      expect(q('article-defaults-error')).toBeNull();
    });
  });
});
