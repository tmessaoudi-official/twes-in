// SPDX-License-Identifier: AGPL-3.0-or-later

import type {
  FieldOption,
  FieldValue,
  FormDescriptor,
  FormField,
  FormValues,
} from '../shared/form/form-types';
import {
  changedSettingsAt,
  overridesAt,
  settingsForm,
  settingsValues,
  type SettingChange,
} from '../shared/settings/setting-forms';
import type { SettingChain, SettingRow } from '../shared/settings/settings-types';
import type { TaxComponentRow, UnitRow } from '../fiscal/fiscal-types';

import { fieldIdOf } from '../shared/settings/setting-forms';

export { fieldIdOf, type SettingChange } from '../shared/settings/setting-forms';

/** The chains a company sets defaults in, in the order the page shows them. */
export const COMPANY_CHAINS: readonly SettingChain[] = [
  'parties',
  'articles',
  'presentation',
  'venue',
];

/** The company's defaults as one form: one section per chain, one field per setting the person may set there. */
export function companySettingsForm(rows: readonly SettingRow[]): FormDescriptor {
  return settingsForm(rows, { id: 'company-settings', level: 'company', chains: COMPANY_CHAINS });
}

/** Each field starts at the company's own value, else the platform's, else the default; a person's own choice is not the company's. */
export function companySettingsValues(rows: readonly SettingRow[]): FormValues {
  return settingsValues(rows, 'company');
}

/** The settings whose company value the submitted form changed, and their new values. */
export function changedSettings(rows: readonly SettingRow[], values: FormValues): SettingChange[] {
  return changedSettingsAt(rows, values, 'company');
}

/** The settings the company holds a value for; a reset returns each to the level above. */
export function companyOverrides(rows: readonly SettingRow[]): SettingRow[] {
  return overridesAt(rows, 'company');
}

/**
 * What a setting holds and its choices no longer offer, still offered so the rest of the page saves: one switched off
 * since is marked so, one whose row was not read is said by its code. The API judges a setting only once it is changed.
 */
function heldBeside(
  offered: readonly FieldOption[],
  held: FieldValue | undefined,
  read: readonly { readonly code: string; readonly name: string }[],
  switchedOff: (name: string) => FieldOption,
): FieldOption[] {
  const codes = (Array.isArray(held) ? held : [held]).filter(
    (code): code is string => typeof code === 'string' && code !== '',
  );
  return [
    ...offered,
    ...codes
      .filter((code) => !offered.some((option) => option.value === code))
      .map((code) => {
        const row = read.find((each) => each.code === code);
        return row === undefined
          ? { value: code, label: code, ownWords: true }
          : { ...switchedOff(row.name), value: code };
      }),
  ];
}

/**
 * The default unit is held as its code, which nobody reads (« C62 »): once the company's units are read, it is offered
 * as them, by name, with the one `held` once it is switched off. Until then it stays the code the API validates, so the
 * field is never a choice of nothing.
 */
export function withUnitChoice(
  form: FormDescriptor,
  units: readonly UnitRow[],
  held: FormValues,
): FormDescriptor {
  const offered = units.filter((unit) => unit.isActive);
  if (offered.length === 0) return form;
  const id = fieldIdOf('article.default_unit');
  const options = heldBeside(
    offered.map((unit) => ({ value: unit.code, label: unit.name, ownWords: true })),
    held[id],
    units,
    (unit) => ({ value: '', label: 'products.form.unit_switched_off', params: { unit } }),
  );
  return {
    ...form,
    sections: form.sections.map((section) => ({
      ...section,
      fields: section.fields.map((field) => {
        if (field.id !== id) return field;
        // A choice is valid by construction: the code's pattern would only refuse a unit's own code.
        const choice: FormField = {
          ...field,
          kind: 'select',
          options,
        };
        delete choice.pattern;
        return choice;
      }),
    })),
  };
}

/**
 * The taxes a late fee carries, picked by name among the company's active line taxes, held as their codes. A tax
 * charged on the whole document (the stamp, a withholding) is not offered, as the API refuses it. What is `held` stays
 * offered: one switched off since it was picked, marked so, and each by its code while the taxes are not read.
 */
export function withTaxChoice(
  form: FormDescriptor,
  taxes: readonly TaxComponentRow[],
  held: FormValues,
): FormDescriptor {
  const id = fieldIdOf('late_fees.line_taxes');
  const options = heldBeside(
    taxes
      .filter((tax) => tax.isActive && tax.kind === 'percentage_line')
      .map((tax) => ({ value: tax.code, label: tax.name, ownWords: true })),
    held[id],
    taxes,
    (tax) => ({ value: '', label: 'form.tax_switched_off', params: { tax } }),
  );
  return {
    ...form,
    sections: form.sections.map((section) => ({
      ...section,
      fields: section.fields.map((field) => (field.id === id ? { ...field, options } : field)),
    })),
  };
}
