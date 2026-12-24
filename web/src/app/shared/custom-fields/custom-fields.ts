// SPDX-License-Identifier: AGPL-3.0-or-later

import type { FieldKind, FormField, FormValues } from '../form/form-types';
import type { CellValue, ListColumn } from '../list/list-types';
import type {
  CustomFieldDefinition,
  CustomFieldType,
  CustomFieldValue,
} from './custom-fields-types';
import { typedText } from '../form/typed-text';
import { CUSTOM_FIELD_PREFIX } from './custom-field-prefix';

/** The API refuses longer text; the form says so first. */
export const CUSTOM_TEXT_MAX = 2000;

const KINDS: Record<CustomFieldType, FieldKind> = {
  text: 'text',
  // Any finite number, decimals included, which is what the API keeps: `number` is a whole one.
  number: 'decimal',
  date: 'date',
  bool: 'checkbox',
  choice: 'select',
};

/** A number as JavaScript writes one, exponent included, so the value a record holds never opens as refused. */
const NUMBER = '-?[0-9]+([.][0-9]+)?(e[+-]?[0-9]+)?';

/** How a list writes what a field holds, where the stored value is not what a person reads. */
const WRITTEN: Partial<Record<CustomFieldType, ListColumn<never>['written']>> = {
  number: 'decimal',
  date: 'day',
};

/** The fields a person fills in: the active ones, by position then key. Retired fields stay out of sight. */
function active(definitions: readonly CustomFieldDefinition[]): CustomFieldDefinition[] {
  return definitions
    .filter((definition) => definition.isActive)
    .sort((a, b) => a.sortOrder - b.sortOrder || a.key.localeCompare(b.key));
}

/**
 * The choices a record holds that their fields offer no more, by field key: the API keeps one resent as it was stored,
 * so the record's form goes on offering it.
 */
export function withdrawnChoices(
  definitions: readonly CustomFieldDefinition[],
  stored: Readonly<Record<string, CustomFieldValue>>,
): Readonly<Record<string, string>> {
  return Object.fromEntries(
    active(definitions).flatMap((definition) => {
      const held = definition.type === 'choice' ? stored[definition.key] : undefined;
      return typeof held === 'string' && held !== '' && !definition.choices.includes(held)
        ? [[definition.key, held]]
        : [];
    }),
  );
}

/**
 * The form fields a company's custom fields add, to join a screen's declared ones through withCustomFields. A
 * yes-or-no field is never required here: unticked is an answer, and the API asks only that one was given. A choice the
 * record holds though its field withdrew it (`withdrawnChoices`) is offered last, marked so.
 */
export function customFormFields(
  definitions: readonly CustomFieldDefinition[],
  withdrawn: Readonly<Record<string, string>> = {},
): FormField[] {
  return active(definitions).map((definition): FormField => {
    const field: FormField = {
      id: CUSTOM_FIELD_PREFIX + definition.key,
      label: definition.label,
      ownWords: true,
      kind: KINDS[definition.type],
      required: definition.type !== 'bool' && definition.required,
    };
    if (definition.type === 'text') {
      field.maxLength = CUSTOM_TEXT_MAX;
    }
    if (definition.type === 'number') {
      field.pattern = NUMBER;
      field.patternError = 'import.rejections.not_a_number';
    }
    if (definition.type === 'choice') {
      field.options = [
        ...(definition.required ? [] : [{ value: '', label: 'form.no_value' }]),
        ...definition.choices.map((choice) => ({
          value: choice,
          label: choice,
          ownWords: true,
        })),
        ...(Object.hasOwn(withdrawn, definition.key)
          ? [
              {
                value: withdrawn[definition.key]!,
                label: 'form.choice_withdrawn',
                params: { choice: withdrawn[definition.key] },
              },
            ]
          : []),
      ];
    }
    return field;
  });
}

/** Each custom field at what the record holds, empty when it holds nothing. */
export function customFieldValues(
  definitions: readonly CustomFieldDefinition[],
  stored: Readonly<Record<string, CustomFieldValue>>,
): FormValues {
  const values: FormValues = {};
  for (const definition of active(definitions)) {
    const value = stored[definition.key];
    const id = CUSTOM_FIELD_PREFIX + definition.key;
    switch (definition.type) {
      case 'bool':
        values[id] = value === true;
        break;
      case 'number':
        values[id] = typeof value === 'number' ? String(value) : '';
        break;
      default:
        values[id] = typeof value === 'string' ? value : '';
    }
  }
  return values;
}

/**
 * The values to send: what was filled in, typed, an empty field left out. Retired fields are not sent; the API
 * carries over what the record holds for them.
 */
export function customFieldInput(
  definitions: readonly CustomFieldDefinition[],
  values: FormValues,
): Record<string, CustomFieldValue> {
  const input: Record<string, CustomFieldValue> = {};
  for (const definition of active(definitions)) {
    const raw = values[CUSTOM_FIELD_PREFIX + definition.key];
    if (definition.type === 'bool') {
      input[definition.key] = raw === true;
    } else if (definition.type === 'number') {
      const number = typeof raw === 'number' ? raw : Number(typedText(String(raw ?? '')) || NaN);
      if (Number.isFinite(number)) {
        input[definition.key] = number;
      }
    } else {
      const text = typeof raw === 'string' ? typedText(raw) : '';
      if (text !== '') {
        input[definition.key] = text;
      }
    }
  }
  return input;
}

/**
 * One list column per active custom field, hidden until a person places it, and the first to give way on a narrow
 * card: a company with five fields would otherwise lose its own columns to them.
 */
export function customListColumns<Row extends { customFields: Record<string, CustomFieldValue> }>(
  definitions: readonly CustomFieldDefinition[],
): ListColumn<Row>[] {
  return active(definitions).map((definition) => ({
    id: CUSTOM_FIELD_PREFIX + definition.key,
    label: definition.label,
    ownWords: true,
    value: (row: Row): CellValue => cell(row.customFields[definition.key]),
    ...(WRITTEN[definition.type] === undefined ? {} : { written: WRITTEN[definition.type] }),
    sortable: true,
    filterable: true,
    defaultHidden: true,
    priority: 'low' as const,
  }));
}

function cell(value: CustomFieldValue | undefined): CellValue {
  if (value === true) return '✓';
  if (value === undefined || value === false) return '';
  return value;
}
