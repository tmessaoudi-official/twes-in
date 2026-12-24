// SPDX-License-Identifier: AGPL-3.0-or-later

import type { SettingRow } from '../shared/settings/settings-types';
import {
  changedSettings,
  companyOverrides,
  companySettingsForm,
  companySettingsValues,
  withTaxChoice,
  withUnitChoice,
} from './settings-forms';
import type { TaxComponentRow, UnitRow } from '../fiscal/fiscal-types';

function row(
  partial: Partial<SettingRow> & Pick<SettingRow, 'key' | 'chain' | 'type'>,
): SettingRow {
  return {
    labelKey: `settings.${partial.key}`,
    module: 'core',
    defaultValue: null,
    value: null,
    source: null,
    levels: [],
    overridableLevels: ['company'],
    versions: {},
    writableLevels: ['company'],
    choices: [],
    min: null,
    max: null,
    maxLength: null,
    pattern: null,
    ...partial,
  };
}

const terms = row({
  key: 'document.payment_terms_days',
  chain: 'parties',
  type: 'int',
  defaultValue: 30,
  value: 45,
  source: 'company',
  levels: [{ level: 'company', value: 45 }],
  min: 0,
  max: 365,
});
const notes = row({
  key: 'document.printed_notes',
  chain: 'parties',
  type: 'text',
  defaultValue: '',
  value: '',
  maxLength: 2000,
});
const language = row({
  key: 'document.language',
  chain: 'parties',
  type: 'enum',
  defaultValue: 'fr',
  value: 'fr',
  choices: ['fr', 'en'],
});
const unit = row({
  key: 'article.default_unit',
  chain: 'articles',
  type: 'text',
  defaultValue: 'C62',
  value: 'C62',
  pattern: '/^[A-Z0-9]{2,3}$/',
});
const tracking = row({
  key: 'article.stock_tracking',
  chain: 'articles',
  type: 'bool',
  defaultValue: false,
  value: false,
});
// A person's own accent is theirs: the company form shows the company's value, here the default.
const accent = row({
  key: 'presentation.accent',
  chain: 'presentation',
  type: 'colour',
  defaultValue: '#1f6feb',
  value: '#000000',
  source: 'user',
  levels: [{ level: 'user', value: '#000000' }],
  writableLevels: ['company', 'role', 'user'],
});
const layout = row({
  key: 'presentation.list.members',
  chain: 'presentation',
  type: 'json',
  writableLevels: ['user'],
});
const rows = [terms, notes, language, unit, tracking, accent, layout];

describe('companySettingsForm', () => {
  it('renders one section per chain and one field per setting the company level holds, by type', () => {
    const form = companySettingsForm(rows);

    expect(
      form.sections.map((section) => [section.id, section.fields.map((f) => [f.id, f.kind])]),
    ).toEqual([
      [
        'parties',
        [
          ['document__payment_terms_days', 'number'],
          ['document__printed_notes', 'textarea'],
          ['document__language', 'select'],
        ],
      ],
      [
        'articles',
        [
          ['article__default_unit', 'text'],
          ['article__stock_tracking', 'checkbox'],
        ],
      ],
      ['presentation', [['presentation__accent', 'colour']]],
    ]);
    expect(form.sections.map((section) => section.title)).toEqual([
      'settings.chains.parties',
      'settings.chains.articles',
      'settings.chains.presentation',
    ]);
  });

  it.each([
    ['vendors.merged_names_on_screens', ['kept', 'recorded']],
    ['document.inactive_party_at_issue', ['allowed', 'refused']],
    ['delivery_note.mixed_customers_invoicing', ['first_customer', 'invoice_each']],
    ['purchase_order.print_for_non_cost_readers', ['refused', 'without_prices']],
    ['reports.export_headers', ['keys', 'words']],
    ['accounting_export.account_codes', ['off', 'columns']],
    ['export.moments', ['local', 'iso8601']],
  ])('gives %s, standing apart from its neighbours, a whole row and its hint', (key, choices) => {
    const apart = row({
      key,
      chain: 'parties',
      type: 'enum',
      defaultValue: choices[0],
      value: choices[0],
      choices,
    });
    const fields = companySettingsForm([terms, apart]).sections.flatMap(
      (section) => section.fields,
    );

    expect(fields.find((field) => field.id === key.replace('.', '__'))).toMatchObject({
      span: 2,
      hint: `settings.${key}_hint`,
    });
  });

  it('gives how long a delete stays undoable a whole row, its hint and the operator’s bound', () => {
    const undo = row({
      key: 'records.undoable_for',
      chain: 'parties',
      type: 'int',
      defaultValue: 24,
      value: 24,
      min: '1',
      max: '24',
    });
    const fields = companySettingsForm([terms, undo]).sections.flatMap((section) => section.fields);

    expect(fields.find((field) => field.id === 'records__undoable_for')).toMatchObject({
      span: 2,
      hint: 'settings.records.undoable_for_hint',
      min: 1,
      max: 24,
    });
  });

  it('gives how far above an order a receipt may go a whole row, so the pairs after it keep their rows', () => {
    const tolerance = row({
      key: 'purchase_receipt.over_receipt_tolerance_percent',
      chain: 'parties',
      type: 'int',
      defaultValue: 0,
      value: 0,
      min: '0',
      max: '100',
    });
    const fields = companySettingsForm([terms, tolerance]).sections.flatMap(
      (section) => section.fields,
    );

    expect(
      fields.find((field) => field.id === 'purchase_receipt__over_receipt_tolerance_percent'),
    ).toMatchObject({
      span: 2,
      hint: 'settings.purchase_receipt.over_receipt_tolerance_percent_hint',
      min: 0,
      max: 100,
    });
  });

  it('gives the reference format and when its number is taken a row each, so the four after them pair evenly', () => {
    const format = row({
      key: 'article.reference_format',
      chain: 'articles',
      type: 'text',
      defaultValue: 'ART-{SEQ:5}',
      value: 'ART-{SEQ:5}',
    });
    const reserved = row({
      key: 'article.reference_reserved_on_open',
      chain: 'articles',
      type: 'bool',
      defaultValue: false,
      value: false,
    });
    const fields = companySettingsForm([format, reserved]).sections.flatMap(
      (section) => section.fields,
    );

    expect(fields.find((field) => field.id === 'article__reference_format')).toMatchObject({
      span: 2,
    });
    expect(
      fields.find((field) => field.id === 'article__reference_reserved_on_open'),
    ).toMatchObject({
      kind: 'checkbox',
      span: 2,
      hint: 'settings.article.reference_reserved_on_open_hint',
    });
  });

  it("carries each setting's constraints to its field", () => {
    const fields = companySettingsForm(rows).sections.flatMap((section) => section.fields);
    const byId = Object.fromEntries(fields.map((field) => [field.id, field]));

    expect(byId['document__payment_terms_days']).toMatchObject({
      label: 'settings.document.payment_terms_days',
      required: true,
      min: 0,
      max: 365,
    });
    expect(byId['document__printed_notes']).toMatchObject({
      required: false,
      maxLength: 2000,
      span: 2,
    });
    // A setting whose choices are languages is the language dropdown, which names each language itself: no
    // translation key per language and per screen language.
    expect(byId['document__language']).toMatchObject({ kind: 'select', languages: true });
    expect(byId['document__language']?.options).toEqual([
      { value: 'fr', label: 'fr' },
      { value: 'en', label: 'en' },
    ]);
    expect(byId['article__default_unit']).toMatchObject({
      required: true,
      pattern: '[A-Z0-9]{2,3}',
    });
  });

  it('leaves out a section with nothing the person may set for the company', () => {
    expect(companySettingsForm([{ ...terms, writableLevels: ['user'] }]).sections).toEqual([]);
  });
});

describe('companySettingsValues', () => {
  it("shows the company's own value, else the default, never a person's own choice", () => {
    expect(companySettingsValues(rows)).toEqual({
      document__payment_terms_days: 45,
      document__printed_notes: '',
      document__language: 'fr',
      article__default_unit: 'C62',
      article__stock_tracking: false,
      presentation__accent: '#1f6feb',
    });
  });

  it("takes the platform's value when the company holds none, and the company's over it", () => {
    const platform = { level: 'platform' as const, value: 20 };
    const company = { level: 'company' as const, value: 60 };

    expect(companySettingsValues([{ ...terms, levels: [platform] }])).toEqual({
      document__payment_terms_days: 20,
    });
    expect(companySettingsValues([{ ...terms, levels: [company, platform] }])).toEqual({
      document__payment_terms_days: 60,
    });
    expect(companySettingsValues([{ ...terms, levels: [platform, company] }])).toEqual({
      document__payment_terms_days: 60,
    });
  });
});

describe('changedSettings', () => {
  it('names only the settings whose company value the form changed', () => {
    const values = {
      ...companySettingsValues(rows),
      document__payment_terms_days: 60,
      article__stock_tracking: true,
    };

    expect(changedSettings(rows, values)).toEqual([
      { key: 'document.payment_terms_days', value: 60 },
      { key: 'article.stock_tracking', value: true },
    ]);
    expect(changedSettings(rows, companySettingsValues(rows))).toEqual([]);
  });
});

describe('companyOverrides', () => {
  it('lists the settings the company holds a value for, which a reset returns to the default', () => {
    expect(companyOverrides(rows).map((setting) => setting.key)).toEqual([
      'document.payment_terms_days',
    ]);
  });
});

describe('withUnitChoice', () => {
  const unitRow = (code: string, name: string, isActive = true): UnitRow => ({
    id: code,
    code,
    name,
    decimals: 0,
    isActive,
    sortOrder: 0,
    names: {},
    version: 1,
  });

  it("offers the default unit as the company's units by name, not as a code to type", () => {
    // « C62 » in a text box was a code nobody could read (sweep 2026-10-09).
    const form = withUnitChoice(
      companySettingsForm([unit]),
      [unitRow('C62', 'Pièce'), unitRow('KGM', 'Kilogramme'), unitRow('MTR', 'Mètre', false)],
      { article__default_unit: 'C62' },
    );
    const field = form.sections[0]?.fields.find((each) => each.id === 'article__default_unit');

    expect(field?.kind).toBe('select');
    expect(field?.pattern).toBeUndefined();
    expect(field?.options).toEqual([
      { value: 'C62', label: 'Pièce', ownWords: true },
      { value: 'KGM', label: 'Kilogramme', ownWords: true },
    ]);
  });

  it('keeps offering the default unit held once it is switched off, marked so', () => {
    const form = withUnitChoice(
      companySettingsForm([unit]),
      [unitRow('C62', 'Pièce', false), unitRow('KGM', 'Kilogramme')],
      { article__default_unit: 'C62' },
    );
    const field = form.sections[0]?.fields.find((each) => each.id === 'article__default_unit');

    expect(field?.options).toEqual([
      { value: 'KGM', label: 'Kilogramme', ownWords: true },
      { value: 'C62', label: 'products.form.unit_switched_off', params: { unit: 'Pièce' } },
    ]);
  });

  it('leaves the field a code to type until the units are read, so it is never a choice of nothing', () => {
    const form = companySettingsForm([unit]);

    expect(withUnitChoice(form, [], { article__default_unit: 'C62' })).toEqual(form);
  });
});

describe('withTaxChoice', () => {
  const lineTaxes = row({
    key: 'late_fees.line_taxes',
    chain: 'parties',
    type: 'json',
    defaultValue: [],
    value: ['TVA19'],
    source: 'company',
    levels: [{ level: 'company', value: ['TVA19'] }],
  });
  const tax = (
    code: string,
    name: string,
    kind = 'percentage_line',
    isActive = true,
  ): TaxComponentRow => ({
    id: code,
    code,
    name,
    kind,
    family: 'vat',
    rate: null,
    amount: null,
    threshold: null,
    entersVatBase: false,
    isDefault: false,
    isActive,
    exemptionMention: null,
    exemptionMentionPrinted: false,
    sortOrder: 0,
    names: {},
    salesAccount: null,
    purchasesAccount: null,
    version: 1,
  });

  it("offers a late fee's taxes as the company's active line taxes by name, held as their codes", () => {
    const form = withTaxChoice(
      companySettingsForm([lineTaxes]),
      [
        tax('TVA19', 'TVA 19 %'),
        tax('FODEC', 'FODEC 1 %'),
        tax('TVA7', 'TVA 7 %', 'percentage_line', false),
        tax('TIMBRE', 'Droit de timbre', 'fixed_document'),
        tax('RS1', 'Retenue à la source 1 %', 'withholding_total'),
      ],
      { late_fees__line_taxes: ['TVA19'] },
    );
    const field = form.sections[0]?.fields.find((each) => each.id === 'late_fees__line_taxes');

    expect(field?.kind).toBe('multiselect');
    expect(field?.span).toBe(2);
    expect(field?.options).toEqual([
      { value: 'TVA19', label: 'TVA 19 %', ownWords: true },
      { value: 'FODEC', label: 'FODEC 1 %', ownWords: true },
    ]);
    expect(companySettingsValues([lineTaxes])).toEqual({ late_fees__line_taxes: ['TVA19'] });
  });

  it('keeps offering a tax held once it is switched off, marked so, and by its code while the taxes are unread', () => {
    const held = { late_fees__line_taxes: ['TVA19'] };
    const optionsOf = (taxes: TaxComponentRow[]) =>
      withTaxChoice(companySettingsForm([lineTaxes]), taxes, held).sections[0]?.fields.find(
        (each) => each.id === 'late_fees__line_taxes',
      )?.options;

    expect(
      optionsOf([tax('TVA19', 'TVA 19 %', 'percentage_line', false), tax('FODEC', 'FODEC 1 %')]),
    ).toEqual([
      { value: 'FODEC', label: 'FODEC 1 %', ownWords: true },
      { value: 'TVA19', label: 'form.tax_switched_off', params: { tax: 'TVA 19 %' } },
    ]);
    expect(optionsOf([])).toEqual([{ value: 'TVA19', label: 'TVA19', ownWords: true }]);
  });

  it('saves the codes picked and reads an unchanged pick as no change', () => {
    expect(changedSettings([lineTaxes], { late_fees__line_taxes: ['TVA19'] })).toEqual([]);
    expect(changedSettings([lineTaxes], { late_fees__line_taxes: ['TVA19', 'FODEC'] })).toEqual([
      { key: 'late_fees.line_taxes', value: ['TVA19', 'FODEC'] },
    ]);
  });

  it('still hides every other JSON setting, which its own screen keeps', () => {
    const columns = row({ key: 'presentation.shortcuts', chain: 'parties', type: 'json' });

    expect(companySettingsForm([columns]).sections).toEqual([]);
  });
});
