// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { CustomFieldsApi, CustomFieldsRefused } from '../shared/custom-fields/custom-fields-api';
import type { CustomFieldDefinition } from '../shared/custom-fields/custom-fields-types';
import { SettingsApi, SettingsRefused } from '../shared/settings/settings-api';
import type { SettingRow } from '../shared/settings/settings-types';
import { ProductsApi, ProductsRefused } from './products-api';
import { ProductsFacade } from './products-facade';
import type {
  ProductCategoryRow,
  ProductInput,
  ProductOptions,
  ProductRow,
  ProductSearch,
} from './products-types';
import { PAGE_FAULT } from '../shared/errors/unknown-refusal';

const everyProduct: ProductSearch = {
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
  order: null,
};

const input: ProductInput = {
  reference: 'ART-001',
  name: 'Portable',
  description: null,
  kind: 'goods',
  unitId: 'u1',
  unitPriceNet: '1250',
  costPrice: null,
  categoryId: null,
  defaultTaxComponentIds: [],
  isActive: true,
  customFields: {},
  tracking: 'none',
  substitutionGroup: null,
  toCheck: false,
  checkNote: null,
  zeroPriceIntended: false,
  vendorIds: null,
};
const laptop: ProductRow = {
  ...input,
  id: 'p1',
  version: 1,
  unitName: 'Unité',
  unitPriceNet: '1250.0000',
  unitPriceGross: null,
  margin: null,
  marginPercent: null,
  markupPercent: null,
  barcodes: [],
  mainPhotoId: null,
  priceReview: null,
  toCheck: false,
  checkNote: null,
  zeroPriceIntended: false,
  checkReasons: [],
  mergedInto: null,
  vendorIds: [],
  vendors: [],
};
const hardware: ProductCategoryRow = {
  id: 'k1',
  name: 'Matériel',
  parentId: null,
  productCount: 0,
  childCount: 0,
  offersDelete: true,
  version: 1,
};
const options: ProductOptions = {
  currency: 'TND',
  currencyScale: 3,
  units: [],
  taxes: [],
  retiredTaxes: [],
  photosPerProduct: 6,
  photoMaxBytes: 5242880,
  checkReasons: [],
};
const warranty: CustomFieldDefinition = {
  id: 'f1',
  entity: 'product',
  key: 'warranty',
  label: 'Garantie',
  type: 'number',
  required: false,
  choices: [],
  sortOrder: 0,
  isActive: true,
  version: 1,
};

describe('ProductsFacade', () => {
  const api = {
    options: vi.fn(),
    products: vi.fn(),
    product: vi.fn(),
    createProduct: vi.fn(),
    reviseProduct: vi.fn(),
    categories: vi.fn(),
    createCategory: vi.fn(),
    reviseCategory: vi.fn(),
    substitutionGroups: vi.fn(),
    pricePreview: vi.fn(),
  };
  const fieldsApi = { list: vi.fn() };
  const settingsApi = { chain: vi.fn() };
  let facade: ProductsFacade;

  beforeEach(() => {
    Object.values(api).forEach((fn) => fn.mockReset());
    api.options.mockResolvedValue(options);
    api.products.mockResolvedValue({ rows: [laptop], total: 1 });
    api.categories.mockResolvedValue([hardware]);
    fieldsApi.list.mockReset().mockResolvedValue([warranty]);
    settingsApi.chain.mockReset().mockResolvedValue([]);
    TestBed.configureTestingModule({
      providers: [
        { provide: ProductsApi, useValue: api },
        { provide: CustomFieldsApi, useValue: fieldsApi },
        { provide: SettingsApi, useValue: settingsApi },
      ],
    });
    facade = TestBed.inject(ProductsFacade);
  });

  it("reads what the list names besides its page: the categories, the options and the company's fields", async () => {
    await facade.loadListContext('c1');

    expect(api.products).not.toHaveBeenCalled();
    expect(facade.categories()).toEqual([hardware]);
    expect(facade.options()).toEqual(options);
    expect(fieldsApi.list).toHaveBeenCalledWith('c1', 'product');
    expect(facade.customFields()).toEqual([warranty]);
    expect(facade.error()).toBeNull();
  });

  it('reads one page of products with the total the paginator counts', async () => {
    api.products.mockResolvedValue({ rows: [laptop], total: 60 });

    await facade.loadPage('c1', everyProduct);

    expect(api.products).toHaveBeenCalledWith('c1', everyProduct);
    expect(facade.products()).toEqual([laptop]);
    expect(facade.total()).toBe(60);
    expect(facade.error()).toBeNull();
  });

  it('keeps the page of the last search when an earlier one answers after it', async () => {
    let answerFirst: (page: { rows: ProductRow[]; total: number }) => void = () => undefined;
    api.products
      .mockReturnValueOnce(new Promise((resolve) => (answerFirst = resolve)))
      .mockResolvedValueOnce({ rows: [laptop], total: 1 });

    const first = facade.loadPage('c1', everyProduct);
    await facade.loadPage('c1', { ...everyProduct, q: 'portable' });
    answerFirst({ rows: [laptop, { ...laptop, id: 'p2' }], total: 2 });
    await first;

    expect(facade.products()).toEqual([laptop]);
    expect(facade.total()).toBe(1);
  });

  it('reads one product for its form, or none for a new one', async () => {
    api.product.mockResolvedValue(laptop);
    await facade.loadProduct('c1', 'p1');
    expect(api.product).toHaveBeenCalledWith('c1', 'p1');
    expect(facade.product()).toEqual(laptop);

    await facade.loadProduct('c1', null);
    expect(api.product).toHaveBeenCalledTimes(1);
    expect(facade.product()).toBeNull();
  });

  it('writes the codes its tab saved into the product held, with the version they left', async () => {
    api.product.mockResolvedValue(laptop);
    await facade.loadProduct('c1', 'p1');
    const codes = [{ role: 'unit' as const, code: '3017620422003', quantity: 1, supplierId: null }];

    facade.barcodesSaved('p1', codes, laptop.version + 1);

    expect(facade.product()).toEqual({ ...laptop, barcodes: codes, version: laptop.version + 1 });
  });

  it('takes the version a write beside the form left, never one older than it holds, and only for that product', async () => {
    api.product.mockResolvedValue(laptop);
    await facade.loadProduct('c1', 'p1');

    facade.versionMoved('p1', laptop.version + 2);
    expect(facade.product()).toEqual({ ...laptop, version: laptop.version + 2 });

    facade.versionMoved('p1', laptop.version + 1);
    facade.versionMoved('p2', laptop.version + 5);
    expect(facade.product()).toEqual({ ...laptop, version: laptop.version + 2 });
  });

  it("starts a new product in the unit the company's articles chain resolves", async () => {
    settingsApi.chain.mockResolvedValue([
      { key: 'article.stock_tracking', value: false } as SettingRow,
      { key: 'article.default_unit', value: 'HUR' } as SettingRow,
      { key: 'article.traceability', value: 'serial' } as SettingRow,
    ]);

    await facade.loadProduct('c1', null);
    expect(settingsApi.chain).toHaveBeenCalledWith('c1', 'articles');
    expect(facade.defaultUnitCode()).toBe('HUR');
    expect(facade.defaultTracking()).toBe('serial');

    api.product.mockResolvedValue(laptop);
    settingsApi.chain.mockClear();
    await facade.loadProduct('c1', 'p1');
    expect(settingsApi.chain).not.toHaveBeenCalled();
  });

  /** The groups the company's products carry, by name, for the form to offer as the group is typed. */
  it('reads the names of the substitution groups in use', async () => {
    api.substitutionGroups.mockResolvedValue(['Chevilles', 'Vis 6 mm']);

    await facade.loadSubstitutionGroups('c1');

    expect(api.substitutionGroups).toHaveBeenCalledWith('c1');
    expect(facade.substitutionGroups()).toEqual(['Chevilles', 'Vis 6 mm']);
  });

  it('keeps the product the API answered, or says why it refused', async () => {
    api.createProduct.mockResolvedValueOnce(laptop);
    expect(await facade.createProduct('c1', input)).toEqual(laptop);
    expect(facade.product()).toEqual(laptop);

    api.reviseProduct.mockRejectedValueOnce(new ProductsRefused('reference_taken'));
    expect(await facade.reviseProduct('c1', 'p1', input, 1)).toBeNull();
    expect(facade.error()).toBe('reference_taken');

    facade.clearError();
    expect(facade.error()).toBeNull();
  });

  it('keeps the fields a save was refused on until the next save', async () => {
    const unit = { field: 'unitId', reason: 'unknown_choice', params: {} };
    api.createProduct.mockRejectedValueOnce(new ProductsRefused('invalid', [unit]));
    expect(await facade.createProduct('c1', input)).toBeNull();
    expect(facade.refusals()).toEqual([unit]);

    api.reviseProduct.mockResolvedValueOnce(laptop);
    await facade.reviseProduct('c1', 'p1', input, 1);
    expect(facade.refusals()).toEqual([]);
  });

  it('reads the categories again after each change', async () => {
    api.createCategory.mockResolvedValue(hardware);
    expect(await facade.createCategory('c1', { name: 'Matériel', parentId: null })).toBe(true);
    api.reviseCategory.mockResolvedValue(hardware);
    expect(await facade.reviseCategory('c1', 'k1', { name: 'Matériel', parentId: null }, 2)).toBe(
      true,
    );
    expect(api.reviseCategory).toHaveBeenCalledWith(
      'c1',
      'k1',
      { name: 'Matériel', parentId: null },
      2,
    );
  });

  it('says a read that throws something else as a fault of the page, reported, never as the network', async () => {
    const report = vi.spyOn(globalThis, 'reportError').mockImplementation(() => undefined);
    const fault = new TypeError('boom');
    api.products.mockRejectedValueOnce(fault);
    await facade.loadPage('c1', everyProduct);

    expect(facade.error()).toEqual({ unknown: PAGE_FAULT });
    expect(report).toHaveBeenCalledWith(fault);
    report.mockRestore();
    expect(facade.busy()).toBe(false);
  });

  it('keeps the list when the custom fields could not be read, naming them, and says the network only when it was', async () => {
    fieldsApi.list.mockRejectedValueOnce(new CustomFieldsRefused('invalid'));
    await facade.loadListContext('c1');
    expect(facade.error()).toBeNull();
    expect(facade.readFailed()).toBe(false);
    expect(facade.categories()).toEqual([hardware]);
    expect(facade.customFields()).toEqual([]);
    expect(facade.unreadParts()).toEqual([{ unread: 'custom_fields', code: 'invalid' }]);

    fieldsApi.list.mockRejectedValueOnce(new CustomFieldsRefused('network'));
    await facade.loadListContext('c1');
    expect(facade.error()).toBe('network');
  });

  it('shows the product when its custom fields could not be read, and a new one without the defaults it could not read', async () => {
    api.product.mockResolvedValue(laptop);
    fieldsApi.list.mockRejectedValueOnce(new CustomFieldsRefused('invalid'));
    await facade.loadProduct('c1', 'p1');
    expect(facade.error()).toBeNull();
    expect(facade.product()).toEqual(laptop);
    expect(facade.unreadParts()).toEqual([{ unread: 'custom_fields', code: 'invalid' }]);
    expect(facade.customFieldsUnread()).toBe(true);

    settingsApi.chain.mockResolvedValueOnce([
      { key: 'article.default_unit', value: 'HUR' } as SettingRow,
    ]);
    await facade.loadProduct('c1', null);
    expect(facade.defaultUnitCode()).toBe('HUR');
    expect(facade.articleDefaultsUnread()).toBe(false);
    settingsApi.chain.mockRejectedValueOnce(new SettingsRefused({ unknown: 'brand_new' }));
    await facade.loadProduct('c1', null);
    expect(facade.error()).toBeNull();
    expect(facade.unreadParts()).toEqual([{ unread: 'article_defaults', code: 'brand_new' }]);
    expect(facade.customFieldsUnread()).toBe(false);
    expect(facade.articleDefaultsUnread()).toBe(true);
    expect(facade.defaultUnitCode()).toBeNull();
  });

  it('keeps the fields it already read when a re-read could not read them, still naming them', async () => {
    api.product.mockResolvedValue(laptop);
    await facade.loadProduct('c1', 'p1');

    fieldsApi.list.mockRejectedValueOnce(new CustomFieldsRefused('not_found'));
    await facade.loadProduct('c1', 'p1');

    expect(facade.customFields()).toEqual([warranty]);
    expect(facade.unreadParts()).toEqual([{ unread: 'custom_fields', code: 'not_found' }]);
    expect(facade.customFieldsUnread()).toBe(false);
  });

  it('still fails the page when the product itself is refused, and forgets the parts once they read again', async () => {
    api.product.mockRejectedValueOnce(new ProductsRefused('not_found'));
    fieldsApi.list.mockRejectedValueOnce(new CustomFieldsRefused('invalid'));
    await facade.loadProduct('c1', 'p1');
    expect(facade.error()).toBe('not_found');
    expect(facade.readFailed()).toBe(true);

    api.product.mockResolvedValue(laptop);
    fieldsApi.list.mockRejectedValueOnce(new CustomFieldsRefused('invalid'));
    await facade.loadProduct('c1', 'p1');
    expect(facade.unreadParts()).toHaveLength(1);
    await facade.loadProduct('c1', 'p1');
    expect(facade.unreadParts()).toEqual([]);
  });

  it('hands the calculator a price refused in words, and nothing for a preview the API could not count', async () => {
    const refusal = { field: 'unitPriceNet', reason: 'amount_too_large', params: {} };
    api.pricePreview.mockRejectedValueOnce(new ProductsRefused('invalid', [refusal]));
    expect(await facade.pricePreview('c1', '9999999999', [], ['20'])).toEqual(refusal);

    api.pricePreview.mockRejectedValueOnce(new ProductsRefused('invalid', []));
    expect(await facade.pricePreview('c1', '100', ['nope'], ['1'])).toBeNull();

    api.pricePreview.mockRejectedValueOnce(new Error('boom'));
    expect(await facade.pricePreview('c1', '100', [], ['1'])).toBeNull();
  });
});
