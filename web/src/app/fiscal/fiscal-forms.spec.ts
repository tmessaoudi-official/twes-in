// SPDX-License-Identifier: AGPL-3.0-or-later

import { buildFormGroup } from '../shared/form/form-builder';
import { applicableValues, applyVisibility } from '../shared/form/form-visibility';
import type { FormDescriptor } from '../shared/form/form-types';
import { applyFilters } from '../shared/list/list-view';
import {
  TAX_LIST,
  taxCreateForm,
  taxFormValues,
  taxInput,
  taxReviseForm,
  UNIT_CREATE_FORM,
  UNIT_REVISE_FORM,
  unitFormValues,
  unitInput,
  UNIT_LIST,
} from './fiscal-forms';
import type { TaxComponentRow, TaxFamily, UnitRow } from './fiscal-types';
import { DOCUMENT_LANGUAGES, nameOf } from '../shared/i18n/languages';

const fieldIds = (descriptor: FormDescriptor): string[] =>
  descriptor.sections.flatMap((section) => section.fields.map((field) => field.id));

const stamp: TaxComponentRow = {
  id: 's1',
  code: 'TIMBRE',
  name: 'Droit de timbre',
  kind: 'fixed_document',
  family: 'stamp',
  rate: null,
  amount: '1.000',
  threshold: null,
  entersVatBase: false,
  isDefault: true,
  isActive: true,
  exemptionMention: null,
  exemptionMentionPrinted: false,
  sortOrder: 50,
  names: { ar: 'معلوم الطابع الجبائي' },
  salesAccount: null,
  purchasesAccount: null,
  version: 1,
};

describe('fiscal forms', () => {
  it('builds every form it declares', () => {
    for (const descriptor of [taxCreateForm(false), UNIT_CREATE_FORM, UNIT_REVISE_FORM]) {
      expect(() => buildFormGroup(descriptor)).not.toThrow();
    }
  });

  // docs/SPEC.md § 7, 2026-09-19 21:55: a rate, a fixed amount and a threshold show and take the locale's decimal separator.
  it('asks every value of a tax as a decimal', () => {
    const decimals = taxCreateForm(false)
      .sections.flatMap((section) => section.fields)
      .filter((field) => field.kind === 'decimal')
      .map((field) => field.id);
    expect(decimals).toEqual(['rate', 'amount', 'threshold']);
  });

  it.each<[TaxFamily, string[]]>([
    ['vat', ['rate']],
    ['levy', ['rate', 'entersVatBase']],
    ['stamp', ['amount']],
    ['withholding', ['rate', 'threshold']],
  ])('offers a %s tax only its own value fields when adding one', (family, expected) => {
    const descriptor = taxCreateForm(true);
    const form = buildFormGroup(descriptor, { family });
    applyVisibility(descriptor, form);

    const applicable = Object.keys(applicableValues(descriptor, form));
    const valueFields = ['rate', 'amount', 'threshold', 'entersVatBase'];
    expect(applicable.filter((id) => valueFields.includes(id))).toEqual(expected);
  });

  it.each<[TaxFamily, string[]]>([
    ['vat', ['rate']],
    ['levy', ['rate', 'entersVatBase']],
    ['stamp', ['amount']],
    ['withholding', ['rate', 'threshold']],
  ])(
    'offers a %s tax only its own value fields when revising one, and never its code or family',
    (family, expected) => {
      const ids = fieldIds(taxReviseForm({ family, exemptionMentionPrinted: false }));

      expect(
        ids.filter((id) => ['rate', 'amount', 'threshold', 'entersVatBase'].includes(id)),
      ).toEqual(expected);
      expect(ids).not.toContain('code');
      expect(ids).not.toContain('family');
      expect(ids).toContain('isActive');
    },
  );

  it('asks the exemption mention of a VAT alone, and only where an invoice prints it', () => {
    const asked = (descriptor: FormDescriptor, family: TaxFamily): boolean => {
      const form = buildFormGroup(descriptor, { family });
      applyVisibility(descriptor, form);
      return 'exemptionMention' in applicableValues(descriptor, form);
    };

    expect(asked(taxCreateForm(true), 'vat')).toBe(true);
    expect(asked(taxCreateForm(true), 'levy')).toBe(false);
    expect(asked(taxCreateForm(false), 'vat')).toBe(false);
    expect(fieldIds(taxReviseForm({ family: 'vat', exemptionMentionPrinted: true }))).toContain(
      'exemptionMention',
    );
    expect(
      fieldIds(taxReviseForm({ family: 'vat', exemptionMentionPrinted: false })),
    ).not.toContain('exemptionMention');
  });

  it('keeps the mention a tax holds where the form does not ask it', () => {
    const held = { ...stamp, exemptionMention: 'Article 261' };

    expect(taxInput({ name: 'Timbre' }, held).exemptionMention).toBe('Article 261');
    expect(taxInput({ name: 'Timbre', exemptionMention: '' }, held).exemptionMention).toBeNull();
  });

  it('sends a blank or absent value as null, and keeps the decimals as strings', () => {
    expect(
      taxInput({
        code: 'TVA12',
        family: 'vat',
        name: ' TVA 12 % ',
        rate: ' 12 ',
        amount: '',
        sortOrder: 35,
        isDefault: true,
      }),
    ).toEqual({
      code: 'TVA12',
      family: 'vat',
      name: ' TVA 12 % ',
      rate: '12',
      amount: null,
      threshold: null,
      entersVatBase: false,
      isDefault: true,
      isActive: true,
      exemptionMention: null,
      sortOrder: 35,
      names: {},
      salesAccount: '',
      purchasesAccount: '',
    });
  });

  it('revises a tax under its own code and family, whatever the values say', () => {
    const input = taxInput(
      { ...taxFormValues(stamp, 3), code: 'OTHER', family: 'vat', amount: '1.500' },
      stamp,
    );

    expect(input.code).toBe('TIMBRE');
    expect(input.family).toBe('stamp');
    expect(input.amount).toBe('1.500');
  });

  it('round-trips a tax through its revision form', () => {
    expect(taxInput(taxFormValues(stamp, 3), stamp)).toEqual({
      code: stamp.code,
      name: stamp.name,
      family: stamp.family,
      rate: stamp.rate,
      amount: stamp.amount,
      threshold: stamp.threshold,
      entersVatBase: stamp.entersVatBase,
      isDefault: stamp.isDefault,
      isActive: stamp.isActive,
      exemptionMention: stamp.exemptionMention,
      sortOrder: stamp.sortOrder,
      names: { ar: 'معلوم الطابع الجبائي' },
      salesAccount: '',
      purchasesAccount: '',
    });
  });

  it('opens a rate without the zeros it is stored with, and an amount at the currency’s decimals', () => {
    const row: TaxComponentRow = {
      ...stamp,
      rate: '19.000',
      amount: '1.000',
      threshold: '150.000',
    };
    const { rate, amount, threshold } = taxFormValues(row, 2);
    expect([rate, amount, threshold]).toEqual(['19', '1.00', '150.00']);

    const none = taxFormValues({ ...stamp, amount: null }, 2);
    expect([none['rate'], none['amount'], none['threshold']]).toEqual(['', '', '']);
  });

  it('asks a name in each language documents print in, labelled in that language, a blank one left out', () => {
    for (const descriptor of [
      taxCreateForm(false),
      taxReviseForm(stamp),
      UNIT_CREATE_FORM,
      UNIT_REVISE_FORM,
    ]) {
      const names = descriptor.sections.find((section) => section.id === 'names');
      expect(names?.fields.map((field) => field.labelParams?.['language'])).toEqual(
        DOCUMENT_LANGUAGES.map((language) => nameOf(language)),
      );
    }

    const [first, ...others] = DOCUMENT_LANGUAGES;
    const values = {
      ...taxFormValues(stamp, 3),
      ...Object.fromEntries(others.map((language) => [`name-${language}`, '   '])),
      [`name-${first}`]: '  Timbre  ',
    };
    expect(taxInput(values, stamp).names).toEqual({ [first]: 'Timbre' });
  });

  it('round-trips a unit through its revision form, keeping its code', () => {
    const hour: UnitRow = {
      id: 'u1',
      code: 'HUR',
      name: 'Heure',
      decimals: 2,
      isActive: false,
      sortOrder: 20,
      names: { en: 'Hour' },
      version: 1,
    };
    expect(unitInput(unitFormValues(hour), 'HUR')).toEqual({
      code: 'HUR',
      name: 'Heure',
      decimals: 2,
      isActive: false,
      sortOrder: 20,
      names: { en: 'Hour' },
    });
  });
});

describe('the fiscal lists', () => {
  it('narrow by several tax families at once, and by whether a tax or a unit is still offered', () => {
    const vat = { ...stamp, id: 'v1', code: 'TVA19', family: 'vat' as TaxFamily, isDefault: false };
    const retired = {
      ...stamp,
      id: 'v2',
      code: 'TVA7',
      family: 'vat' as TaxFamily,
      isActive: false,
    };
    const fodec = { ...stamp, id: 'l1', code: 'FODEC', family: 'levy' as TaxFamily };
    const taxes = [stamp, vat, retired, fodec];
    const filters = TAX_LIST.filters ?? [];

    expect(filters.map((filter) => [filter.id, filter.multiple ?? false])).toEqual([
      ['family', true],
      ['status', false],
    ]);
    expect(
      applyFilters(taxes, filters, { family: 'vat,stamp', status: 'active' }).map(
        (row) => row.code,
      ),
    ).toEqual(['TIMBRE', 'TVA19']);
    expect(applyFilters(taxes, filters, { status: 'inactive' }).map((row) => row.code)).toEqual([
      'TVA7',
    ]);
    expect(UNIT_LIST.filters?.map((filter) => filter.id)).toEqual(['status']);
  });
});
