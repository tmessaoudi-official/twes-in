// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { refusedByTheDemo } from '../../shared/testing/said-answers';
import { VendorsApi, VendorsRefused } from '../../vendors/vendors-api';
import { ProductBarcodes } from './product-barcodes-facade';
import { BarcodesRefused, ProductsApi } from '../products-api';
import { ProductsFacade } from '../products-facade';
import type { ProductBarcode } from '../products-types';

const unit: ProductBarcode = { role: 'unit', code: '3017620422003', quantity: 1, supplierId: null };

describe('ProductBarcodes', () => {
  const api = { replaceBarcodes: vi.fn(), product: vi.fn() };
  const products = { barcodesSaved: vi.fn() };
  const vendors = { vendors: vi.fn(), vendor: vi.fn() };
  let facade: ProductBarcodes;

  beforeEach(() => {
    api.replaceBarcodes.mockReset();
    api.product.mockReset();
    products.barcodesSaved.mockReset();
    vendors.vendors.mockReset();
    vendors.vendor.mockReset();
    TestBed.configureTestingModule({
      providers: [
        ProductBarcodes,
        { provide: ProductsApi, useValue: api },
        { provide: VendorsApi, useValue: vendors },
        { provide: ProductsFacade, useValue: products },
      ],
    });
    facade = TestBed.inject(ProductBarcodes);
  });

  it('saves the codes on the version read and writes what they left into the product held', async () => {
    api.replaceBarcodes.mockResolvedValue({ barcodes: [unit], version: 4 });

    expect(await facade.save('c1', 'p1', [unit], 3)).toBe('saved');

    expect(api.replaceBarcodes).toHaveBeenCalledWith('c1', 'p1', [unit], 3);
    expect(products.barcodesSaved).toHaveBeenCalledWith('p1', [unit], 4);
    expect(facade.refusal()).toBeNull();
  });

  it('keeps a refusal to say under its row', async () => {
    const refusal = {
      code: 'barcode_taken' as const,
      index: 0,
      field: 'code',
      heldBy: 'ART-001',
      reason: null,
      params: {},
    };
    api.replaceBarcodes.mockRejectedValue(new BarcodesRefused(refusal));

    expect(await facade.save('c1', 'p1', [unit], 3)).toBe('refused');

    expect(facade.refusal()).toEqual(refusal);
    expect(products.barcodesSaved).not.toHaveBeenCalled();
  });

  it('says nothing of a refusal an interceptor has said already', async () => {
    api.replaceBarcodes.mockRejectedValue(
      refusedByTheDemo(
        new BarcodesRefused({
          code: { unknown: 'demo_refused' },
          index: null,
          field: null,
          heldBy: null,
          reason: null,
          params: {},
        }),
      ),
    );

    expect(await facade.save('c1', 'p1', [unit], 3)).toBe('refused');

    expect(facade.refusal()).toBeNull();
    expect(facade.busy()).toBe(false);
  });

  it('names the supplier of a saved code though a switch off left it out of the active ones', async () => {
    vendors.vendors.mockResolvedValue({
      rows: [{ id: 'v1', number: 'F-1', name: 'Quincaillerie', isActive: true }],
      total: 1,
    });
    vendors.vendor.mockResolvedValue({
      id: 'v9',
      number: 'F-9',
      name: 'Visserie',
      isActive: false,
    });

    await facade.loadSuppliers('c1', ['v1', 'v9']);

    expect(vendors.vendor.mock.calls).toEqual([['c1', 'v9']]);
    expect(facade.suppliers()).toEqual([
      { id: 'v1', label: 'F-1 · Quincaillerie' },
      { id: 'v9', label: 'F-9 · Visserie' },
    ]);
  });

  /** The product page says it and reads the product again; this tab says nothing of its own. */
  it('reports a product saved since without keeping it as a refusal', async () => {
    api.replaceBarcodes.mockRejectedValue(
      new BarcodesRefused({
        code: 'record_changed',
        index: null,
        field: null,
        heldBy: null,
        reason: null,
        params: {},
      }),
    );

    // Another person's codes are held now, not those sent.
    api.product.mockResolvedValue({
      barcodes: [{ ...unit, code: '4006381333931' }],
      version: 5,
    });

    expect(await facade.save('c1', 'p1', [unit], 3)).toBe('changed');

    expect(facade.refusal()).toBeNull();
    expect(facade.busy()).toBe(false);
    expect(products.barcodesSaved).not.toHaveBeenCalled();
  });

  it('takes codes sent again after their answer was lost as saved, the product holding those sent', async () => {
    api.replaceBarcodes.mockRejectedValue(
      new BarcodesRefused({
        code: 'record_changed',
        index: null,
        field: null,
        heldBy: null,
        reason: null,
        params: {},
      }),
    );
    // The first send was saved and moved the version to 4.
    api.product.mockResolvedValue({ barcodes: [unit], version: 4 });

    expect(await facade.save('c1', 'p1', [{ ...unit, code: ' 3017620422003' }], 3)).toBe('saved');

    expect(api.product).toHaveBeenCalledWith('c1', 'p1');
    expect(products.barcodesSaved).toHaveBeenCalledWith('p1', [unit], 4);
    expect(facade.refusal()).toBeNull();
  });

  // The API answers the codes by role, then by code; the screen sends them as they stand on it, a new one last.
  it.each([
    ['the codes sent', '4006381333931', 'saved'],
    ['another code', '96385074', 'changed'],
  ] as const)(
    'compares codes sent again without minding their order: holding %s',
    async (_held, code, outcome) => {
      const pack: ProductBarcode = { ...unit, role: 'pack', code: '13017620422000', quantity: 6 };
      const added: ProductBarcode = { ...unit, code: '4006381333931' };
      api.replaceBarcodes.mockRejectedValue(
        new BarcodesRefused({
          code: 'record_changed',
          index: null,
          field: null,
          heldBy: null,
          reason: null,
          params: {},
        }),
      );
      const held = [unit, { ...added, code }, pack];
      api.product.mockResolvedValue({ barcodes: held, version: 4 });

      expect(await facade.save('c1', 'p1', [unit, pack, added], 3)).toBe(outcome);

      if (outcome === 'saved') expect(products.barcodesSaved).toHaveBeenCalledWith('p1', held, 4);
      else expect(products.barcodesSaved).not.toHaveBeenCalled();
    },
  );

  it('offers every active vendor as the supplier of a code, past the first page of them', async () => {
    const all = Array.from({ length: 130 }, (_, at) => ({
      id: `v${at + 1}`,
      number: `F-${at + 1}`,
      name: `Fournisseur ${at + 1}`,
    }));
    vendors.vendors.mockImplementation(
      async (_company: string, search: { page: number; itemsPerPage: number }) => ({
        rows: all.slice((search.page - 1) * search.itemsPerPage, search.page * search.itemsPerPage),
        total: all.length,
      }),
    );

    await facade.loadSuppliers('c1', []);

    expect(facade.suppliers()).toHaveLength(130);
    expect(facade.suppliers().at(-1)).toEqual({ id: 'v130', label: 'F-130 · Fournisseur 130' });
  });

  it('names the vendors when they could not be read for the supplier choice, and the network only when it was', async () => {
    vendors.vendors.mockRejectedValueOnce(new VendorsRefused('invalid'));
    await facade.loadSuppliers('c1', []);
    expect(facade.refusal()?.code).toEqual({ unread: 'vendors', code: 'invalid' });

    vendors.vendors.mockRejectedValueOnce(new VendorsRefused('network'));
    await facade.loadSuppliers('c1', []);
    expect(facade.refusal()?.code).toBe('network');
  });
});
