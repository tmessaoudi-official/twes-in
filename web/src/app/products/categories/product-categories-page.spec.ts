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
import { AuthFacade } from '../../auth/auth-facade';
import { Session } from '../../shared/session/session';
import { BrowserStorageSettings } from '../../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../../shared/settings/settings-facade';
import { ProductCategoriesPage } from './product-categories-page';
import type { SettingRow } from '../../shared/settings/settings-types';
import { ArticleSettings } from '../articles/article-settings-facade';
import { ProductsFacade } from '../products-facade';
import type { ProductCategoryRow, ProductsError } from '../products-types';
import { Feedback } from '../../shared/feedback/feedback';
import { provideQuietFeedback, type RecordedFeedback } from '../../shared/testing/feedback';
import { announceSaved } from '../../shared/testing/live';
import { RecordDeletes } from '../../shared/records/record-deletes';
import type { FieldRefusal } from '../../shared/form/field-refusals';
import { exportEntry } from '../../shared/testing/list-export';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      products: {
        categories: {
          delete_named: 'Supprimer {{name}}',
        },
      },
      import: {
        rejections: {
          invalid_text: 'Texte refusé : {{max}} caractères au plus.',
          under_itself: 'Rien ne se range sous lui-même.',
          name_taken: 'Ce nom est déjà pris ici.',
        },
      },
    });
  }
}

const hardware: ProductCategoryRow = {
  id: 'k1',
  name: 'Matériel',
  parentId: null,
  productCount: 0,
  childCount: 1,
  offersDelete: false,
  version: 1,
};
const laptops: ProductCategoryRow = {
  id: 'k2',
  name: 'Portables',
  parentId: 'k1',
  productCount: 4,
  childCount: 0,
  offersDelete: false,
  version: 1,
};
const archives: ProductCategoryRow = {
  id: 'k3',
  name: 'Archives',
  parentId: null,
  productCount: 0,
  childCount: 0,
  offersDelete: true,
  version: 1,
};

describe('ProductCategoriesPage', () => {
  const error = signal<ProductsError | null>(null);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const categories = signal<readonly ProductCategoryRow[]>([hardware, laptops, archives]);
  const facade = {
    categories: categories.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: computed(() => error() !== null),
    refusals: refusals.asReadonly(),
    loadCategories: vi.fn(),
    createCategory: vi.fn(),
    reviseCategory: vi.fn(),
    clearError: vi.fn(),
    categoriesExportUrl: vi.fn(
      (companyId: string, format: string) =>
        `/api/companies/${companyId}/exports/product-categories.${format}`,
    ),
  };
  const deletes = { remove: vi.fn(), offerMerge: vi.fn() };
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasPermission: vi.fn(),
  };
  const articleSettings = {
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
  let fixture: ComponentFixture<ProductCategoriesPage>;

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

  function type(testId: string, value: string): void {
    const input = q(testId) as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }

  beforeEach(async () => {
    error.set(null);
    refusals.set([]);
    categories.set([hardware, laptops, archives]);
    error.set(null);
    facade.loadCategories.mockReset().mockResolvedValue(undefined);
    facade.clearError.mockReset().mockImplementation(() => error.set(null));
    facade.createCategory.mockReset().mockResolvedValue(true);
    facade.reviseCategory.mockReset().mockResolvedValue(true);
    deletes.remove.mockReset().mockResolvedValue(true);
    deletes.offerMerge.mockReset().mockResolvedValue(true);
    auth.hasPermission.mockReset().mockReturnValue(true);
    articleSettings.load.mockReset().mockResolvedValue(undefined);
    TestBed.configureTestingModule({
      imports: [ProductCategoriesPage],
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
        { provide: ProductsFacade, useValue: facade },
        { provide: ArticleSettings, useValue: articleSettings },
        { provide: AuthFacade, useValue: auth },
        { provide: RecordDeletes, useValue: deletes },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
    fixture = TestBed.createComponent(ProductCategoriesPage);
    await settle();
  });

  afterEach(() => {
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  const tick = async (id: string): Promise<void> => {
    (q(`list-select-row-${id}`)!.querySelector('input') as HTMLInputElement).click();
    await settle();
  };

  it('offers to merge once two categories are ticked, saying what each holds, and clears the ticks after', async () => {
    await tick('k2');
    expect(q('product-categories-merge')).toBeNull();
    await tick('k1');

    q('product-categories-merge')!.click();
    await settle();

    expect(deletes.offerMerge).toHaveBeenCalledWith('c1', {
      subject: 'product_category',
      candidates: [
        {
          id: 'k2',
          label: 'Portables',
          moves: [
            { table: 'product', count: 4 },
            { table: 'product_category', count: 0 },
          ],
        },
        {
          id: 'k1',
          label: 'Matériel',
          moves: [
            { table: 'product', count: 0 },
            { table: 'product_category', count: 1 },
          ],
        },
      ],
      settings: true,
    });
    expect(q('product-categories-merge')).toBeNull();
  });

  it('lets nobody but a person who may change categories tick them', async () => {
    auth.hasPermission.mockReturnValue(false);
    fixture = TestBed.createComponent(ProductCategoriesPage);
    await settle();
    expect(q('list-select-row-k1')).toBeNull();
  });

  it('offers neither delete nor ticks to whoever may remove products but not change them, since only a writer takes either back', async () => {
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'product.write');
    categories.update((held) => held.map((row) => ({ ...row, offersDelete: true })));
    fixture = TestBed.createComponent(ProductCategoriesPage);
    await settle();

    expect(q('product-category-Portables')).not.toBeNull();
    expect(q('list-select-row-k1')).toBeNull();
    expect(q('row-more-k2')).toBeNull();
  });

  it('lists the categories by their path with what each holds', () => {
    expect(facade.loadCategories).toHaveBeenCalledWith('c1');
    const row = q('product-category-Portables')?.textContent ?? '';
    expect(row).toContain('Matériel › Portables');
    expect(row).toContain('4');
  });

  it('keeps what was typed when the categories arrive after the form was opened', async () => {
    q('product-category-add')!.click();
    await settle();
    type('field-name', 'Services');

    // What a slow first read gives: the list, and so the parents offered, arrive once the form is open.
    categories.set([hardware, laptops, { ...laptops, id: 'k3', name: 'Écrans' }]);
    await settle();
    fixture.detectChanges();
    q('product-category-save')!.click();
    await settle();

    expect(facade.createCategory).toHaveBeenCalledWith('c1', { name: 'Services', parentId: null });
  });

  it('leads back to the products through the tabs of the products screens', () => {
    expect(q('products-tab')?.getAttribute('href')).toBe('/products');
    expect(q('product-categories-link')?.closest('nav')).not.toBeNull();
  });

  it('adds a category at the top of the tree', async () => {
    q('product-category-add')!.click();
    await settle();
    type('field-name', 'Services');
    fixture.detectChanges();
    q('product-category-save')!.click();
    await settle();

    expect(facade.createCategory).toHaveBeenCalledWith('c1', { name: 'Services', parentId: null });
  });

  // A save from there would be refused, the row being no more.
  it('closes the editor of a category deleted from its own row', async () => {
    q('row-action-edit-k3')!.click();
    await settle();
    deletes.remove.mockResolvedValueOnce(false);
    q('row-more-k3')!.click();
    await settle();
    inMenu('row-menu-delete-k3')!.click();
    await settle();
    // Refused, the row is still there to be edited.
    expect(q('product-category-form')).not.toBeNull();

    q('row-more-k3')!.click();
    await settle();
    inMenu('row-menu-delete-k3')!.click();
    await settle();
    expect(q('product-category-form')).toBeNull();
  });

  it.each([
    ['closes the editor of a category merged into another', 'k3', false],
    ['keeps the editor of the category the others are merged into', 'k2', true],
  ])('%s', async (_what, edited, stays) => {
    q(`row-action-edit-${edited}`)!.click();
    await settle();
    await tick('k2');
    await tick('k3');
    facade.loadCategories.mockImplementationOnce(async () =>
      categories.update((held) => held.filter((row) => row.id !== 'k3')),
    );
    expect(q('product-category-form')).not.toBeNull();

    q('product-categories-merge')!.click();
    await settle();
    await settle();

    expect(q('product-category-form') !== null).toBe(stays);
  });

  it('renames a category keeping its parent, and deletes one without asking', async () => {
    q('row-action-edit-k2')!.click();
    await settle();
    type('field-name', 'Ordinateurs portables');
    fixture.detectChanges();
    q('product-category-save')!.click();
    await settle();
    expect(facade.reviseCategory).toHaveBeenCalledWith(
      'c1',
      'k2',
      {
        name: 'Ordinateurs portables',
        parentId: 'k1',
      },
      1,
    );

    // Deleting is destructive, so it sits behind "⋮" rather than under the pointer.
    q('row-more-k3')!.click();
    await settle();
    // The menu names the row it deletes, as the customer groups' does.
    expect(inMenu('row-menu-delete-k3')?.textContent).toContain('Supprimer Archives');
    // Asks nothing: the toast offers « Annuler » and « Récemment supprimés » keeps it a day.
    expect(inMenu('row-menu-delete-k3')?.getAttribute('data-kind')).toBe('annulable');
    inMenu('row-menu-delete-k3')!.click();
    await settle();
    expect(document.querySelector('[data-testid="confirm-message"]')).toBeNull();
    expect(deletes.remove).toHaveBeenCalledWith('c1', 'product_category', [
      { id: 'k3', label: 'Archives' },
    ]);
  });

  it('says on its field what a save was refused for, each in its words', async () => {
    q('row-action-edit-k1')!.click();
    await settle();
    facade.reviseCategory.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([
        { field: 'name', reason: 'invalid_text', params: { max: 120 } },
        { field: 'parentId', reason: 'under_itself', params: {} },
      ]);
      return false;
    });
    type('field-name', 'Matériel informatique');
    fixture.detectChanges();
    q('product-category-save')!.click();
    await settle();

    expect(facade.reviseCategory).toHaveBeenCalled();
    expect(q('field-error-name')?.textContent).toContain('Texte refusé : 120 caractères au plus.');
    expect(q('field-error-parentId')?.textContent).toContain('Rien ne se range sous lui-même.');
  });

  it('says a name already taken under the name', async () => {
    q('row-action-edit-k1')!.click();
    await settle();
    facade.reviseCategory.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'name', reason: 'name_taken', params: {} }]);
      return false;
    });
    type('field-name', 'Portables');
    fixture.detectChanges();
    q('product-category-save')!.click();
    await settle();

    expect(q('field-error-name')?.textContent).toContain('Ce nom est déjà pris ici.');
  });

  it('after a save refused as made over a version saved since, merges what was saved, says nothing was, and saves on it next', async () => {
    q('row-action-edit-k2')!.click();
    await settle();
    facade.reviseCategory.mockImplementationOnce(async () => {
      error.set('record_changed');
      return false;
    });
    facade.loadCategories.mockImplementationOnce(async () =>
      categories.set([hardware, { ...laptops, parentId: null, version: 2 }, archives]),
    );

    type('field-name', 'Ordinateurs portables');
    fixture.detectChanges();
    q('product-category-save')!.click();
    await settle();
    await vi.waitFor(() =>
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual({
        kind: 'failure',
        key: 'live.saved_since',
        params: undefined,
      }),
    );

    expect((q('field-name') as HTMLInputElement).value).toBe('Ordinateurs portables');
    expect(q('product-categories-error')).toBeNull();

    fixture.detectChanges();

    q('product-category-save')!.click();
    await settle();
    expect(facade.reviseCategory).toHaveBeenLastCalledWith(
      'c1',
      'k2',
      { name: 'Ordinateurs portables', parentId: null },
      2,
    );
  });

  it('takes into the open form what another person saved on the same category', async () => {
    q('row-action-edit-k2')!.click();
    await settle();
    facade.loadCategories.mockImplementationOnce(async () =>
      categories.set([hardware, { ...laptops, name: 'Ordinateurs', version: 2 }, archives]),
    );

    await announceSaved('product_category', 'k2');
    await settle();

    expect((q('field-name') as HTMLInputElement).value).toBe('Ordinateurs');
  });

  it('offers the delete only where the API says it would go, sub-categories or not', async () => {
    // Offering a delete only to be refused contradicted the page (sweep 2026-10-09): the API says, row by row, what the
    // company's choice allows (records.configuration_links).
    expect(q('row-more-k2')).toBeNull();
    expect(q('row-more-k1')).toBeNull();
    expect(q('row-more-k3')).not.toBeNull();

    categories.set([{ ...hardware, offersDelete: true }, laptops, archives]);
    await settle();
    expect(q('row-more-k1')).not.toBeNull();
  });

  it("shows a category's defaults while it is edited, and none for a new one", async () => {
    q('product-category-add')!.click();
    await settle();
    expect(q('article-defaults')).toBeNull();
    q('product-category-cancel')!.click();
    await settle();

    q('row-action-edit-k2')!.click();
    await settle();
    expect(q('article-defaults')).not.toBeNull();
    expect(articleSettings.load).toHaveBeenCalledWith('c1', { productCategoryId: 'k2' });
  });

  it('offers the file of categories to a writer, the form open or not', async () => {
    expect(q('product-categories-import')?.getAttribute('href')).toBe(
      '/imports/product-categories',
    );
    q('product-category-add')?.click();
    await settle();
    expect(q('product-categories-import')).not.toBeNull();
  });

  it('offers the categories as a file in the columns their import reads', () => {
    expect(
      exportEntry(fixture, 'product-categories-export', 'csv')?.getAttribute('data-address'),
    ).toBe('/api/companies/c1/exports/product-categories.csv');
    expect(
      exportEntry(fixture, 'product-categories-export', 'xlsx')?.getAttribute('data-address'),
    ).toBe('/api/companies/c1/exports/product-categories.xlsx');
  });

  it('offers no change to a reader', async () => {
    auth.hasPermission.mockReturnValue(false);
    fixture = TestBed.createComponent(ProductCategoriesPage);
    await settle();

    expect(q('product-categories-import')).toBeNull();
    expect(q('product-category-add')).toBeNull();
    expect(q('row-action-edit-k2')).toBeNull();
    expect(q('row-more-k2')).toBeNull();
    // Taking the categories out changes nothing: a reader may.
    expect(q('product-categories-export')).not.toBeNull();
  });
});
