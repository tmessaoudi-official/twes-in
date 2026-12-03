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
function shown(row: SettingRow, level: SettingLevel, readOnly: boolean): boolean {
  return (
    row.type !== 'json' &&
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
 * What a setting does, said under its short label: a sentence as a label wraps and pushes its input below the one
 * beside it. Keyed by the setting, as its label is; each key is in both translation files (its spec checks).
 */
export const SETTING_HINTS: Readonly<Record<string, string>> = {
  'presentation.expense-line-change': 'settings.presentation.expense_line_change_hint',
  'watch.late_after_days': 'settings.watch.late_after_days_hint',
  'watch.unsold_after_days': 'settings.watch.unsold_after_days_hint',
  'credit.limit': 'settings.credit.limit_hint',
  'document.late_payment_rate': 'settings.document.late_payment_rate_hint',
  'document.exemption_reference': 'settings.document.exemption_reference_hint',
  'article.reference_format': 'settings.article.reference_format_hint',
  'article.price_on_cost_change': 'settings.article.price_on_cost_change_hint',
  'article.after_price_restore': 'settings.article.after_price_restore_hint',
  'article.check_left_out': 'settings.article.check_left_out_hint',
  'article.photo_strip_metadata': 'settings.article.photo_strip_metadata_hint',
  'delivery_note.mixed_customers_invoicing':
    'settings.delivery_note.mixed_customers_invoicing_hint',
  'purchase_order.print_for_non_cost_readers':
    'settings.purchase_order.print_for_non_cost_readers_hint',
  'reminders.enabled': 'settings.reminders.enabled_hint',
  'reminders.stages': 'settings.reminders.stages_hint',
  'reminders.hour': 'settings.reminders.hour_hint',
  'late_fees.enabled': 'settings.late_fees.enabled_hint',
  'late_fees.tiers': 'settings.late_fees.tiers_hint',
  'document.watermark_spread': 'settings.document.watermark_spread_hint',
  'invoice.receiver': 'settings.invoice.receiver_hint',
  'purchase_receipt.receiver': 'settings.purchase_receipt.receiver_hint',
  'vendors.merged_names_on_screens': 'settings.vendors.merged_names_on_screens_hint',
  'members.admin_grants_admin': 'settings.members.admin_grants_admin_hint',
  'document.inactive_party_at_issue': 'settings.document.inactive_party_at_issue_hint',
  'customer.merge_main_contact': 'settings.customer.merge_main_contact_hint',
  'credit_note.returned_by_default': 'settings.credit_note.returned_by_default_hint',
  'price_list.same_kind_tie': 'settings.price_list.same_kind_tie_hint',
  'document.drafts_offer_cancel': 'settings.document.drafts_offer_cancel_hint',
  'records.configuration_links': 'settings.records.configuration_links_hint',
  'records.undoable_for': 'settings.records.undoable_for_hint',
  'reports.export_headers': 'settings.reports.export_headers_hint',
};

/**
 * Settings that take a whole row of the two-column grid: one declared alone among pairs, which would otherwise move
 * every field after it into the other column. The watermark's spread follows its strength and copies, a pair, and
 * leaves the logo's width and height side by side; whether a customer deactivated since its draft is still issued,
 * which main contact a merge of customers keeps, whether a credit note starts with its goods back in stock, which of
 * two price lists of one kind wins, whether an order prints for whoever may not read costs, how screens name a
 * merged vendor, when a draft offers to be abandoned, what deleting a category others are filed under does, whether
 * admins give the admin role, how long a delete stays undoable, how a report's file is headed, what putting back a
 * followed price leaves of its review, which « À vérifier » reasons a product leaves out and whether a photo keeps
 * what its camera wrote, are declared last and close their section on a row each.
 */
const WHOLE_ROW_SETTINGS: ReadonlySet<string> = new Set([
  'document.watermark_spread',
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
  'records.undoable_for',
  'reports.export_headers',
  'article.after_price_restore',
  'article.check_left_out',
  'article.photo_strip_metadata',
]);

function fieldOf(row: SettingRow): FormField {
  const hint = SETTING_HINTS[row.key];
  const field = fieldOfType(row);
  const placed: FormField = WHOLE_ROW_SETTINGS.has(row.key) ? { ...field, span: 2 } : field;
  return hint === undefined ? placed : { ...placed, hint };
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
