// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { TranslateService, provideTranslateService } from '@ngx-translate/core';

import { ErasureRefused } from './data-erasure-api';
import { refusalToast } from './erasure-texts';

describe('refusalToast', () => {
  const keyOf = (refused: ErasureRefused): string =>
    refusalToast(refused, TestBed.inject(TranslateService)).key;

  beforeEach(() => TestBed.configureTestingModule({ providers: [provideTranslateService()] }));

  it('says which record to put back first when one the erased rows name was deleted since', () => {
    for (const record of ['customer', 'product', 'vendor']) {
      expect(keyOf(new ErasureRefused('erasure_names_deleted', record))).toBe(
        `data_erasure.errors.erasure_names_deleted_${record}`,
      );
    }
    for (const other of ['unit', null]) {
      expect(keyOf(new ErasureRefused('erasure_names_deleted', other))).toBe(
        'data_erasure.errors.erasure_names_deleted_any',
      );
    }
  });

  it('names the goods and the place whose stock does not come back', () => {
    const named = { reference: 'VIS', place: 'RAYON', serial: 'SN-1' };

    expect(
      refusalToast(
        new ErasureRefused('erasure_stock_serial_back', null, named),
        TestBed.inject(TranslateService),
      ),
    ).toEqual({ key: 'data_erasure.errors.erasure_stock_serial_back', params: named });
  });

  it('says what was made since when something stands in the way', () => {
    expect(keyOf(new ErasureRefused('erasure_conflict', 'venue_area'))).toBe(
      'data_erasure.errors.erasure_conflict',
    );
    expect(keyOf(new ErasureRefused('erasure_conflict', 'product_barcode'))).toBe(
      'data_erasure.errors.erasure_conflict',
    );
    expect(keyOf(new ErasureRefused('erasure_conflict', 'setting'))).toBe(
      'data_erasure.errors.erasure_conflict_any',
    );
  });
});
