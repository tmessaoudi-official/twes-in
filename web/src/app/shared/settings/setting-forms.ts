// SPDX-License-Identifier: AGPL-3.0-or-later

import { browserPattern } from '../form/api-pattern';
import { languageChoices } from '../i18n/language-options';
import { languageEntry } from '../i18n/languages';
import type { FieldValue, FormDescriptor, FormField, FormValues } from '../form/form-types';
import type {
  SettingChain,
  SettingLevel,
  SettingRow,
  VersionedSettingChange,
} from './settings-types';

/** Each chain's levels, most general first, the order the API walks them in (docs/SPEC.md § 3 Settings). */
const CHAIN_LEVELS: Record<SettingChain, readonly SettingLevel[]> = {
  parties: ['platform', 'company', 'customer_group', 'customer', 'document'],
  articles: [
    'platform',
    'company',
    'establishment',
    'role',
    'product_category',
    'product',
    'document_line',
  ],
  presentation: ['platform', 'company', 'role', 'user'],
  // A floor belongs to a company, and nothing below one draws a plan, so the chain stops there.
  venue: ['platform', 'company'],
};

/** A text allowed to be longer than this gets several lines across both columns. */
const LONG_TEXT = 200;

const DECIMAL = '-?\\d{1,15}(\\.\\d{1,6})?';

export interface SettingChange {
  key: string;
  value: FieldValue;
}

/** Which settings form to build: the level its values are stored at, and the chains it shows. */
export interface LevelForm {
  id: string;
  level: SettingLevel;
  chains: readonly SettingChain[];
  /** Shows every setting the level may hold, for a form someone may read but not change. */
  readOnly?: boolean;
}

/** Form control names cannot carry the dots of a setting key. */
export const fieldIdOf = (key: string): string => key.replaceAll('.', '__');

/** A setting the level may hold and a form can show; unless read-only, one the person may set there. */
/**
 * JSON settings a form draws, each a list of codes naming the company's own records, picked by name: the page that
 * draws it gives the choices (`withTaxChoice`), as a code typed in a box was a recorded usability defect. Every other
 * JSON setting belongs to the screen that keeps it (a list's columns, the shortcuts).
 */
export const CODE_LIST_SETTINGS: ReadonlySet<string> = new Set(['late_fees.line_taxes']);

function shown(row: SettingRow, level: SettingLevel, readOnly: boolean): boolean {
  return (
    (row.type !== 'json' || CODE_LIST_SETTINGS.has(row.key)) &&
    row.overridableLevels.includes(level) &&
    (readOnly || row.writableLevels.includes(level))
  );
}

/**
 * The settings of one level as a form, rendered from the definitions the API returns: one section per chain, one
 * field per setting, its kind from the setting's type and its rules from the setting's constraints. A section with
 * nothing to show is left out.
 */
export function settingsForm(rows: readonly SettingRow[], form: LevelForm): FormDescriptor {
  const readOnly = form.readOnly ?? false;
  return {
    id: form.id,
    sections: form.chains
      .map((chain) => ({
        id: chain,
        title: `settings.chains.${chain}`,
        fields: rows
          .filter((row) => row.chain === chain && shown(row, form.level, readOnly))
          .map(fieldOf),
      }))
      .filter((section) => section.fields.length > 0),
  };
}

/** Each setting the level may hold, at the level's own value, else what the nearest level above says, else the default. */
export function settingsValues(rows: readonly SettingRow[], level: SettingLevel): FormValues {
  const values: FormValues = {};
  for (const row of rows.filter((each) => shown(each, level, true))) {
    values[fieldIdOf(row.key)] = valueAt(row, level) as FieldValue;
  }
  return values;
}

/** The settings whose value at the level the submitted form changed, and their new values. */
export function changedSettingsAt(
  rows: readonly SettingRow[],
  values: FormValues,
  level: SettingLevel,
): SettingChange[] {
  return rows
    .filter((row) => shown(row, level, false))
    .flatMap((row) => {
      const id = fieldIdOf(row.key);
      return Object.hasOwn(values, id) && !sameValue(values[id], valueAt(row, level))
        ? [{ key: row.key, value: values[id] }]
        : [];
    });
}

/** The version each setting's row held at the level when read, by key: what a save of the form sends back. */
export type SettingVersions = Readonly<Record<string, number>>;

/** Every setting's version at the level; a level holding no row is version 0, as the API reads it. */
export function versionsAt(rows: readonly SettingRow[], level: SettingLevel): SettingVersions {
  return Object.fromEntries(rows.map((row) => [row.key, row.versions[level] ?? 0]));
}

/** The changes of a save, each with the version the form stood on; a key the form never read is a fault here. */
export function versioned(
  changes: readonly SettingChange[],
  versions: SettingVersions | null,
): VersionedSettingChange[] {
  return changes.map(({ key, value }) => {
    const version = versions?.[key];
    if (version === undefined) throw new Error(`No version was read for ${key}.`);
    return { key, value, version };
  });
}

/**
 * What the level holds of its own for a key, kept before a reset so the reset can be taken back; null when the level
 * holds nothing, where a reset changes nothing to take back.
 */
export function heldAt(
  rows: readonly SettingRow[],
  key: string,
  level: SettingLevel,
): { value: FieldValue } | null {
  const held = rows.find((row) => row.key === key)?.levels.find((each) => each.level === level);
  return held === undefined ? null : { value: held.value as FieldValue };
}

/** The settings the level holds a value of its own for; a reset returns each to the level above. */
export function overridesAt(
  rows: readonly SettingRow[],
  level: SettingLevel,
  readOnly = false,
): SettingRow[] {
  return rows.filter(
    (row) => shown(row, level, readOnly) && row.levels.some((held) => held.level === level),
  );
}

/** Two values alike: several choices by what they hold, in the order the API keeps them; anything else as itself. */
function sameValue(typed: unknown, held: unknown): boolean {
  if (Array.isArray(typed) && Array.isArray(held)) {
    return typed.length === held.length && typed.every((value, index) => value === held[index]);
  }
  return typed === held;
}

/** What the level says, else the nearest level above it; a more specific level's value is not this level's. */
function valueAt(row: SettingRow, level: SettingLevel): unknown {
  const order = CHAIN_LEVELS[row.chain];
  const reach = order.slice(0, order.indexOf(level) + 1);
  const nearest = row.levels
    .filter((held) => reach.includes(held.level))
    .sort((a, b) => order.indexOf(b.level) - order.indexOf(a.level))[0];
  return nearest === undefined ? row.defaultValue : nearest.value;
}

/**
 * Settings that take a whole row of the two-column grid: one declared alone among pairs, which would otherwise move
 * every field after it into the other column. The watermark's spread follows its strength and copies, a pair, and
 * leaves the logo's width and height side by side; whether a copy keeps the look it was issued in follows the two
 * switches on names and savings, a pair, and leaves the credit limit beside the aged balance's first bound; whether a customer deactivated since its draft is still issued,
 * which main contact a merge of customers keeps, whether a credit note starts with its goods back in stock, which of
 * two price lists of one kind wins, whether an order prints for whoever may not read costs, how screens name a merged
 * vendor, when a draft offers to be abandoned, what deleting a category others are filed under does, whether admins
 * give the admin role, how many days an invitation works, how long a delete stays undoable, how a report's file is headed, what putting back a followed
 * price leaves of its review, what a price following its cost keeps of its margin, which « À vérifier » reasons a
 * product leaves out, whether a photo keeps what its camera wrote, where a document's VAT is rounded, how a line's
 * discount amount is typed, what a credit
 * note does with its invoice's stamp and which cost it takes back, the taxes a late fee carries, are declared last and close their section on a row
 * each; how far above an order a receipt may go, declared after « Reçu par » of the receipts, takes its own row there;
 * the reference format and whether its number is taken when the form opens take a row each, after which the unit, the
 * tracking, the traceability and the price shown without tax pair evenly.
 */
const WHOLE_ROW_SETTINGS: ReadonlySet<string> = new Set([
  'document.watermark_spread',
  'document.look_as_issued',
  'document.inactive_party_at_issue',
  'customer.merge_main_contact',
  'credit_note.returned_by_default',
  'price_list.same_kind_tie',
  'delivery_note.mixed_customers_invoicing',
  'purchase_order.print_for_non_cost_readers',
  'vendors.merged_names_on_screens',
  'document.drafts_offer_cancel',
  'records.configuration_links',
  'members.admin_grants_admin',
  'members.invitation_valid_days',
  'records.undoable_for',
  'reports.export_headers',
  'article.after_price_restore',
  'article.price_follow_keeps',
  'article.check_left_out',
  'article.photo_strip_metadata',
  'document.vat_rounding_point',
  'document.line_discount_amount_entry',
  'credit_note.stamp',
  'credit_note.cost',
  'accounting_export.account_codes',
  'export.moments',
  'late_fees.line_taxes',
  'purchase_receipt.over_receipt_tolerance_percent',
  'article.reference_format',
  'article.reference_reserved_on_open',
]);

/**
 * What a setting does is said under its short label, a sentence named after the label (`<label>_hint`): a sentence as
 * a label wraps and pushes its input below the one beside it. setting-labels.sh holds every setting a form draws to
 * its hint in each language.
 */
function fieldOf(row: SettingRow): FormField {
  const field = fieldOfType(row);
  const placed: FormField = WHOLE_ROW_SETTINGS.has(row.key) ? { ...field, span: 2 } : field;
  return { ...placed, hint: `${row.labelKey}_hint` };
}

function fieldOfType(row: SettingRow): FormField {
  const id = fieldIdOf(row.key);
  const label = row.labelKey;
  switch (row.type) {
    case 'bool':
      return { id, label, kind: 'checkbox' };
    case 'int':
      return { id, label, kind: 'number', required: true, ...bounds(row) };
    case 'decimal':
    case 'money':
      return { id, label, kind: 'decimal', required: true, pattern: DECIMAL };
    case 'enum':
      if (row.choices.every((choice) => languageEntry(choice) !== undefined)) {
        // Its choices are the catalogue's languages: the language dropdown names them, whatever the screen's language.
        return {
          id,
          label,
          kind: 'select',
          required: true,
          languages: true,
          options: languageChoices(row.choices),
        };
      }
      return {
        id,
        label,
        kind: 'select',
        required: true,
        options: row.choices.map((choice) => ({
          value: choice,
          label: `settings.choices.${row.key}.${choice}`,
        })),
      };
    case 'choices':
      return {
        id,
        label,
        kind: 'multiselect',
        options: row.choices.map((choice) => ({
          value: choice,
          label: `settings.choices.${row.key}.${choice}`,
        })),
      };
    case 'colour':
      return { id, label, kind: 'colour', required: true };
    case 'json':
      // A list of codes, shown only once the page gives the records it names: none until then.
      return { id, label, kind: 'multiselect', options: [] };
    default:
      return textField(id, label, row);
  }
}

function bounds(row: SettingRow): Pick<FormField, 'min' | 'max'> {
  return {
    ...(row.min === null ? {} : { min: Number(row.min) }),
    ...(row.max === null ? {} : { max: Number(row.max) }),
  };
}

/** A text with an empty default may be left empty; a pattern or a long limit decides the field's shape. */
function textField(id: string, label: string, row: SettingRow): FormField {
  const pattern = row.pattern === null ? undefined : browserPattern(row.pattern);
  const long = pattern === undefined && (row.maxLength ?? Number.POSITIVE_INFINITY) > LONG_TEXT;
  return {
    id,
    label,
    kind: long ? 'textarea' : 'text',
    required: row.defaultValue !== '',
    ...(long ? { span: 2 as const } : {}),
    ...settingRules(row),
  };
}

/**
 * What a setting's definition holds a typed value to, as a field's rules: its length, its pattern and the sentence the
 * API refuses a value outside it with, said before the save asks it. A screen drawing a setting in a form of its own
 * reads the same rules, so the field refuses what the API would and in its words.
 */
export function settingRules(
  rule: Pick<SettingRow, 'maxLength' | 'pattern' | 'patternReason'>,
): Pick<FormField, 'maxLength' | 'pattern' | 'patternError'> {
  const pattern = rule.pattern === null ? undefined : browserPattern(rule.pattern);
  return {
    ...(rule.maxLength === null ? {} : { maxLength: rule.maxLength }),
    ...(pattern === undefined ? {} : { pattern }),
    ...(pattern === undefined || !rule.patternReason
      ? {}
      : { patternError: `import.rejections.${rule.patternReason}` }),
  };
}
