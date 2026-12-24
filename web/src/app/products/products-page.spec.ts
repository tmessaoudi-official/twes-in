// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { computed, DOCUMENT, signal } from '@angular/core';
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
import { provideQuietFeedback } from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import type { UnreadPart } from '../shared/errors/unknown-refusal';
import type { CustomFieldDefinition } from '../shared/custom-fields/custom-fields-types';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import { PRESENTATION } from '../shared/settings/settings-registry';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { RecordDeletes } from '../shared/records/record-deletes';
import { ProductsFacade } from './products-facade';
import { ProductsPage } from './products-page';
import type {
  ProductCategoryRow,
  ProductOptions,
  ProductRow,
  ProductsError,
} from './products-types';
import { exportEntry } from '../shared/testing/list-export';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      products: {
        kinds: { goods: 'Bien', service: 'Service' },
        statuses: { active: 'Actif', inactive: 'Inactif' },
        errors: { not_found: 'Produit introuvable.' },
      },
    });
  }
}

const laptop: ProductRow = {
  id: 'p1',
  version: 1,
  reference: 'ART-001',
  name: 'Portable 14"',
  description: null,
  kind: 'goods',
  unitId: 'u1',
  unitName: 'Unité',
  unitPriceNet: '1250.5000',
  costPrice: null,
  unitPriceGross: null,
  margin: null,
  marginPercent: null,
  markupPercent: null,
  categoryId: 'k1',
  barcodes: [],
  defaultTaxComponentIds: [],
  isActive: true,
  customFields: {},
  tracking: 'none',
  substitutionGroup: null,
  mainPhotoId: null,
  mergedInto: null,
  priceReview: null,
  toCheck: false,
  checkNote: null,
  zeroPriceIntended: false,
  checkReasons: [],
  vendorIds: [],
  vendors: [],
};

const oldLaptop: ProductRow = { ...laptop, id: 'p2', reference: 'ART-001B', name: 'Portable' };

describe('ProductsPage', () => {
  const error = signal<ProductsError | null>(null);
  const unreadParts = signal<readonly UnreadPart[]>([]);
  const products = signal<readonly ProductRow[]>([laptop]);
  const facade = {
    busy: signal(false).asReadonly(),
    products: products.asReadonly(),
    categories: signal<readonly ProductCategoryRow[]>([
      {
        id: 'k1',
        name: 'Matériel',
        parentId: null,
        productCount: 1,
        childCount: 0,
        offersDelete: false,
        version: 1,
      },
    ]).asReadonly(),
    options: signal<ProductOptions | null>({
      currency: 'TND',
      currencyScale: 3,
      units: [{ id: 'u1', code: 'C62', name: 'Unité', decimals: 0 }],
      taxes: [],
      retiredTaxes: [],
      photosPerProduct: 6,
      photoMaxBytes: 5242880,
      checkReasons: [],
    }).asReadonly(),
    customFields: signal<readonly CustomFieldDefinition[]>([]).asReadonly(),
    total: signal(1).asReadonly(),
    error: error.asReadonly(),
    readFailed: computed(() => error() !== null),
    readRefusedFilter: signal(false).asReadonly(),
    unreadParts: unreadParts.asReadonly(),
    loadListContext: vi.fn(),
    loadPage: vi.fn(),
    exportUrl: vi.fn(
      (companyId: string, _search: unknown, format: string) =>
        `/api/companies/${companyId}/exports/products.${format}`,
    ),
    vendorsExportUrl: vi.fn(
      (companyId: string, _search: unknown, format: string) =>
        `/api/companies/${companyId}/exports/product-vendors.${format}`,
    ),
  };
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasPermission: vi.fn(),
    hasModule: vi.fn(() => true),
  };
  const deletes = { offerMergeOf: vi.fn() };
  let fixture: ComponentFixture<ProductsPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(async () => {
    error.set(null);
    unreadParts.set([]);
    products.set([laptop]);
    deletes.offerMergeOf.mockReset().mockResolvedValue(true);
    facade.loadListContext.mockReset().mockResolvedValue(undefined);
    facade.loadPage.mockReset().mockResolvedValue(undefined);
    auth.hasPermission.mockReset().mockReturnValue(true);
    auth.hasModule.mockReset().mockReturnValue(true);
    TestBed.configureTestingModule({
      imports: [ProductsPage],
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
        { provide: AuthFacade, useValue: auth },
        { provide: RecordDeletes, useValue: deletes },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
    fixture = TestBed.createComponent(ProductsPage);
    await settle();
  });

  it('offers what the list shows as a CSV or an Excel file', () => {
    expect(exportEntry(fixture, 'products-export', 'csv')?.getAttribute('data-address')).toBe(
      '/api/companies/c1/exports/products.csv',
    );
    expect(exportEntry(fixture, 'products-export', 'xlsx')?.getAttribute('data-address')).toBe(
      '/api/companies/c1/exports/products.xlsx',
    );
  });

  it('offers who each product is bought from as a file beside the products, while vendors are kept', () => {
    expect(
      exportEntry(fixture, 'products-export', 'vendors_csv')?.getAttribute('data-address'),
    ).toBe('/api/companies/c1/exports/product-vendors.csv');
    expect(
      exportEntry(fixture, 'products-export', 'vendors_xlsx')?.getAttribute('data-address'),
    ).toBe('/api/companies/c1/exports/product-vendors.xlsx');
    expect(facade.vendorsExportUrl).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ q: '' }),
      'csv',
    );
  });

  it('offers the products alone as a file where the company keeps no vendors', async () => {
    fixture.destroy();
    auth.hasModule.mockReturnValue(false);
    fixture = TestBed.createComponent(ProductsPage);
    await settle();
    expect(exportEntry(fixture, 'products-export', 'csv')).not.toBeNull();
    expect(exportEntry(fixture, 'products-export', 'vendors_csv')).toBeNull();
  });

  it('lists the products with their kind, category, unit and price at the currency scale', () => {
    expect(facade.loadListContext).toHaveBeenCalledWith('c1');
    expect(facade.loadPage).toHaveBeenCalledWith('c1', {
      page: 1,
      itemsPerPage: 25,
      q: '',
      kinds: [],
      trackings: [],
      categoryIds: [],
      isActive: null,
      toCheck: null,
      checkReasons: [],
      intervals: {},
      order: { key: 'reference', direction: 'asc' },
    });
    const row = (q('product-ART-001')?.textContent ?? '').replace(/\s/g, ' ');
    expect(row).toContain('Portable 14"');
    expect(row).toContain('Bien');
    expect(row).toContain('Matériel');
    expect(row).toContain('Unité');
    expect(row).not.toContain('C62');
    expect(row).toContain('1 250,500');
    expect(row).toContain('Actif');
    expect(q('list-link-p1')?.getAttribute('href')).toBe('/products/p1');
  });

  it('keeps its rows when a part it reads beside them could not be read, naming the part under the title', async () => {
    unreadParts.set([{ unread: 'custom_fields', code: 'not_found' }]);
    await settle();

    expect(fixture.nativeElement.textContent).toContain('Portable 14');
    expect(q('products-unread-custom_fields')?.textContent?.trim()).toBe('unread.custom_fields');
    expect(q('products-error')).toBeNull();
  });

  it('reads the page shown and what it names again when products change elsewhere', async () => {
    facade.loadListContext.mockClear();
    facade.loadPage.mockClear();

    await announceSaved('product', 'p9');

    expect(facade.loadListContext).toHaveBeenCalledWith('c1');
    expect(facade.loadPage).toHaveBeenCalledWith('c1', expect.objectContaining({ page: 1 }));
  });

  it('names the key that opens a new product from here, as N does on this list', () => {
    expect(q('product-add')?.getAttribute('aria-keyshortcuts')).toBe('n');
    expect(q('product-add')?.querySelector('kbd')?.textContent).toBe('N');
  });

  it('offers a new product and the categories to a writer only', async () => {
    expect(q('product-add')).not.toBeNull();
    expect(q('product-categories-link')).not.toBeNull();

    auth.hasPermission.mockReturnValue(false);
    fixture = TestBed.createComponent(ProductsPage);
    await settle();
    expect(q('product-add')).toBeNull();
    expect(q('product-categories-link')).not.toBeNull();
  });

  it('offers the files in the order they go: categories, products, who sells each while vendors are kept, then what each was bought for to whoever reads costs', async () => {
    const entries = async (): Promise<(string | null | undefined)[]> => {
      q('products-import')?.click();
      await settle();
      return Array.from(document.querySelectorAll('[data-testid^="products-import-"]')).map(
        (entry) => entry.getAttribute('href'),
      );
    };
    expect(await entries()).toEqual([
      '/imports/product-categories',
      '/imports/products',
      '/imports/product-vendors',
      '/imports/purchase-history',
    ]);

    // Who sells a product is a file of its own, whoever may read its cost or not; what it was bought for is a cost.
    fixture.destroy();
    auth.hasPermission.mockImplementation((name: string) => name !== 'product.cost.read');
    fixture = TestBed.createComponent(ProductsPage);
    await settle();
    expect(await entries()).toEqual([
      '/imports/product-categories',
      '/imports/products',
      '/imports/product-vendors',
    ]);

    fixture.destroy();
    auth.hasModule.mockReturnValue(false);
    fixture = TestBed.createComponent(ProductsPage);
    await settle();
    expect(await entries()).toEqual(['/imports/product-categories', '/imports/products']);
  });

  it('leads to the categories through the tabs of the products screens', () => {
    expect(q('products-tab')?.getAttribute('href')).toBe('/products');
    expect(q('product-categories-link')?.getAttribute('href')).toBe('/products/categories');
    expect(q('product-categories-link')?.closest('nav')).not.toBeNull();
  });

  it('selects products and opens a sheet of their labels in a tab of its own', async () => {
    const opened = vi
      .spyOn(TestBed.inject(DOCUMENT).defaultView!, 'open')
      .mockImplementation(() => null);
    expect(q('products-bulk-labels')).toBeNull();

    (q('list-select-row-p1')!.querySelector('input') as HTMLInputElement).click();
    await settle();
    q('products-bulk-labels')!.click();

    expect(opened).toHaveBeenCalledExactlyOnceWith('/print/product-labels?id=p1', '_blank');
  });

  const tick = async (id: string): Promise<void> => {
    (q(`list-select-row-${id}`)!.querySelector('input') as HTMLInputElement).click();
    await settle();
  };

  it('offers to merge once two products are ticked, the ones merged away staying as aliases, and clears the ticks after', async () => {
    products.set([laptop, oldLaptop]);
    await settle();
    await tick('p2');
    expect(q('products-merge')).toBeNull();
    await tick('p1');

    q('products-merge')!.click();
    await settle();

    expect(deletes.offerMergeOf).toHaveBeenCalledWith('c1', 'product', ['p2', 'p1'], {
      settings: true,
      aliased: true,
    });
    expect(q('products-merge')).toBeNull();
  });

  it('offers no merge to whoever may not change products, who still ticks them for their labels', async () => {
    auth.hasPermission.mockReturnValue(false);
    products.set([laptop, oldLaptop]);
    fixture = TestBed.createComponent(ProductsPage);
    await settle();
    await tick('p1');
    await tick('p2');

    expect(q('products-bulk-labels')).not.toBeNull();
    expect(q('products-merge')).toBeNull();
  });

  it('offers no merge to whoever may remove products but not change them, since only a writer takes one back', async () => {
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'product.write');
    products.set([laptop, oldLaptop]);
    fixture = TestBed.createComponent(ProductsPage);
    await settle();
    await tick('p1');
    await tick('p2');

    expect(q('products-bulk-labels')).not.toBeNull();
    expect(q('products-merge')).toBeNull();
  });

  it('lists the margin as the person reads it, a share of the price or of the cost, in one column', async () => {
    interface Listed {
      list: () => { columns: { id: string; label: string }[] };
    }
    const label = (): string | undefined =>
      (fixture.componentInstance as unknown as Listed)
        .list()
        .columns.find((column) => column.id === 'marginPercent')?.label;
    expect(label()).toBe('products.fields.marginPercent');
    TestBed.inject(SettingsFacade).set(PRESENTATION.marginBasis, 'markup');
    await settle();
    expect(label()).toBe('products.fields.markupPercent');
  });

  it('says why the list could not be read', async () => {
    error.set('not_found');
    await settle();

    expect(q('products-error')?.textContent).toContain('Produit introuvable.');
  });
});
