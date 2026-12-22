// SPDX-License-Identifier: AGPL-3.0-or-later

import { CHECK_NOTE_MAX } from '../shared/check/check-note';
import { BIC_PATTERN, IBAN_PATTERN, PHONE_PATTERN } from '../shared/form/contact-patterns';
import { IDENTIFIER_FIELD_PREFIX } from '../shared/form/field-refusals';
import type {
  FieldValue,
  FormDescriptor,
  FormField,
  FormSection,
  FormValues,
} from '../shared/form/form-types';
import { rangeParams } from '../shared/list/list-filters';
import type { ListDescriptor, ListQuery } from '../shared/list/list-types';
import type {
  VendorInput,
  VendorOptions,
  VendorRow,
  VendorSearch,
  VendorSortKey,
} from './vendors-types';
import { typedText } from '../shared/form/typed-text';

const FIELDS = 'vendors.fields';
/** A registration number's field, where a refusal of it is said too. */
const IDENTIFIER_PREFIX = IDENTIFIER_FIELD_PREFIX;

export const VENDORS_LIST: ListDescriptor<VendorRow> = {
  id: 'vendors',
  rowId: (row) => row.id,
  // The row opens through its naming column, so a middle click and a copied address work
  // (design review finding 1); the trailing "Ouvrir" is gone.
  link: (row) => ['/vendors', row.id],
  // A phone's card leads with the name, the code under it (design proposal § 4, « Phone card »).
  cardTitle: 'name',
  cardSubtitle: ['number', 'city'],
  cardStatus: 'status',
  defaultSort: { column: 'number', direction: 'asc' },
  columns: [
    {
      id: 'number',
      label: `${FIELDS}.number`,
      value: (row) => row.number,
      sortable: true,
      filterable: true,
      hideable: false,
      width: 140,
    },
    {
      id: 'name',
      label: `${FIELDS}.name`,
      value: (row) => row.name,
      sortable: true,
      filterable: true,
      hideable: false,
      wraps: true,
    },
    {
      id: 'city',
      priority: 'low',
      label: `${FIELDS}.city`,
      value: (row) => row.address.city ?? '',
      sortable: true,
      filterable: true,
    },
    {
      id: 'email',
      label: `${FIELDS}.email`,
      value: (row) => row.email ?? '',
      filterable: true,
      defaultHidden: true,
    },
    {
      id: 'paymentTermsDays',
      label: `${FIELDS}.paymentTermsDays`,
      value: (row) => row.paymentTermsDays ?? '',
      sortable: true,
      align: 'end',
      width: 160,
    },
    {
      id: 'status',
      label: `${FIELDS}.isActive`,
      value: (row) => (row.isActive ? 'active' : 'inactive'),
      sortable: true,
      width: 120,
    },
  ],
  ranges: [
    { id: 'paymentTermsDays', kind: 'amount', label: `${FIELDS}.paymentTermsDays` },
    { id: 'createdAt', kind: 'day', label: `${FIELDS}.createdAt` },
  ],
  filters: [
    {
      id: 'status',
      asked: ['isActive'],
      label: `${FIELDS}.isActive`,
      value: (row) => (row.isActive ? 'active' : 'inactive'),
      options: ['active', 'inactive'].map((status) => ({
        value: status,
        label: `vendors.statuses.${status}`,
      })),
    },
    {
      id: 'toCheck',
      label: 'check.filter.to_check',
      value: (row) => (row.toCheck || row.checkReasons.length > 0 ? 'yes' : 'no'),
      options: ['yes', 'no'].map((value) => ({ value, label: `check.filter.${value}` })),
    },
  ],
};

/** The column a person sorts by, as the API names what it sorts vendors by. */
const SORT_KEYS: Readonly<Record<string, VendorSortKey>> = {
  number: 'number',
  name: 'name',
  city: 'city',
  paymentTermsDays: 'paymentTermsDays',
  status: 'isActive',
};

/** What the API is asked for the page of vendors the list shows. */
const INTERVALS: readonly { id: string; kind: 'day' | 'amount'; label: string }[] = [
  { id: 'paymentTermsDays', kind: 'amount', label: `${FIELDS}.paymentTermsDays` },
  { id: 'createdAt', kind: 'day', label: `${FIELDS}.createdAt` },
];

/** What the API is asked for the page of vendors the list shows: every filter is sent, none applied here. */
export function vendorSearch(query: ListQuery): VendorSearch {
  const status = query.filters['status'];
  const toCheck = query.filters['toCheck'];
  const key = query.sort === null ? undefined : SORT_KEYS[query.sort.column];
  return {
    page: query.pageIndex + 1,
    itemsPerPage: query.pageSize,
    q: query.query,
    isActive: status === 'active' ? true : status === 'inactive' ? false : null,
    toCheck: toCheck === 'yes' ? true : toCheck === 'no' ? false : null,
    intervals: rangeParams(query.filters, INTERVALS),
    order:
      query.sort === null || key === undefined ? null : { key, direction: query.sort.direction },
  };
}

const section = (id: string, fields: FormField[]): FormSection => ({
  id,
  title: `vendors.sections.${id}`,
  fields,
});

/**
 * The vendor form, from what the company's preset offers: its registration numbers, none of them required of a
 * vendor, each in its shape. While the expenses module is on, the vendor's usual expense category among the active
 * ones, and the one it holds though archived since, which the API keeps. « À vérifier » last: the mark and its note,
 * and, while the vendor's name is in `doubt` from a file, the box that confirms it, which only a file sets. The API
 * checks everything again.
 */
export function vendorForm(
  options: VendorOptions,
  held: string | null = null,
  doubt = false,
): FormDescriptor {
  const identifiers: FormField[] = options.identifiers.map((identifier) => ({
    id: IDENTIFIER_PREFIX + identifier.key,
    label: identifier.label,
    ownWords: true,
    kind: 'text',
    maxLength: 64,
    ...(identifier.pattern ? { pattern: identifier.pattern } : {}),
    ...(identifier.hint ? { hint: identifier.hint } : {}),
  }));

  return {
    id: 'vendor',
    sections: [
      section('identity', [
        {
          id: 'number',
          label: `${FIELDS}.number`,
          kind: 'text',
          required: true,
          maxLength: 32,
          pattern: '[A-Za-z0-9][A-Za-z0-9._/\\-]{0,31}',
          hint: 'vendors.form.number_hint',
        },
        {
          id: 'isActive',
          label: `${FIELDS}.isActive`,
          kind: 'checkbox',
          hint: 'vendors.form.active_hint',
        },
        {
          id: 'name',
          label: `${FIELDS}.name`,
          kind: 'text',
          required: true,
          maxLength: 200,
          span: 2,
        },
        { id: 'legalName', label: `${FIELDS}.legalName`, kind: 'text', maxLength: 200, span: 2 },
      ]),
      ...(identifiers.length > 0 ? [section('identifiers', identifiers)] : []),
      section('contact', [
        { id: 'email', label: `${FIELDS}.email`, kind: 'email', maxLength: 254 },
        {
          id: 'phone',
          label: `${FIELDS}.phone`,
          kind: 'tel',
          maxLength: 40,
          pattern: PHONE_PATTERN,
          patternError: 'import.rejections.invalid_phone',
        },
        {
          id: 'website',
          label: `${FIELDS}.website`,
          kind: 'text',
          maxLength: 200,
          pattern: 'https?://\\S+',
          patternError: 'import.rejections.invalid_website',
          span: 2,
        },
      ]),
      section('address', [
        {
          id: 'addressLine1',
          label: `${FIELDS}.addressLine1`,
          kind: 'text',
          maxLength: 200,
          span: 2,
        },
        {
          id: 'addressLine2',
          label: `${FIELDS}.addressLine2`,
          kind: 'text',
          maxLength: 200,
          span: 2,
        },
        { id: 'postalCode', label: `${FIELDS}.postalCode`, kind: 'text', maxLength: 20 },
        { id: 'city', label: `${FIELDS}.city`, kind: 'text', maxLength: 120 },
        {
          id: 'countryCode',
          label: `${FIELDS}.countryCode`,
          kind: 'text',
          maxLength: 2,
          pattern: '[A-Za-z]{2}',
          hint: 'vendors.form.country_hint',
        },
      ]),
      section('payment', [
        {
          id: 'iban',
          label: `${FIELDS}.iban`,
          kind: 'text',
          maxLength: 42,
          pattern: IBAN_PATTERN,
          span: 2,
          hint: 'vendors.form.iban_hint',
        },
        {
          id: 'bic',
          label: `${FIELDS}.bic`,
          kind: 'text',
          maxLength: 14,
          pattern: BIC_PATTERN,
          patternError: 'import.rejections.invalid_bic',
        },
        {
          id: 'paymentTermsDays',
          label: `${FIELDS}.paymentTermsDays`,
          kind: 'text',
          maxLength: 3,
          pattern: '[0-9]{1,3}',
          hint: 'vendors.form.terms_hint',
        },
        ...(options.expenseCategories === null
          ? []
          : [
              {
                id: 'defaultExpenseCategoryId',
                label: `${FIELDS}.defaultExpenseCategoryId`,
                kind: 'select' as const,
                options: [
                  { value: '', label: 'expenses.form.no_category' },
                  ...options.expenseCategories
                    .filter((category) => category.active || category.id === held)
                    .map((category) => ({
                      value: category.id,
                      label: category.name,
                      ownWords: true,
                    })),
                ],
                hint: 'expenses.form.category_hint',
              },
            ]),
      ]),
      section('notes', [
        {
          id: 'notes',
          label: `${FIELDS}.notes`,
          kind: 'textarea',
          maxLength: 5000,
          span: 2,
          hint: 'vendors.form.notes_hint',
        },
      ]),
      {
        id: 'check',
        title: 'check.form.section',
        fields: [
          {
            id: 'toCheck',
            label: `${FIELDS}.toCheck`,
            kind: 'checkbox',
            hint: 'check.form.to_check_hint_vendor',
          },
          ...(doubt
            ? [
                {
                  id: 'nameDoubtful',
                  label: `${FIELDS}.nameDoubtful`,
                  kind: 'checkbox' as const,
                  hint: 'check.form.name_doubtful_hint',
                },
              ]
            : []),
          {
            id: 'checkNote',
            label: `${FIELDS}.checkNote`,
            kind: 'textarea',
            maxLength: CHECK_NOTE_MAX,
            span: 2,
            visibleWhen: { field: 'toCheck', oneOf: ['true'] },
          },
        ],
      },
    ],
  };
}

/** Each field at the vendor's value; a new vendor is active and in the company's country. */
export function vendorValues(row: VendorRow | null, options: VendorOptions): FormValues {
  const values: FormValues = {
    number: row?.number ?? '',
    name: row?.name ?? '',
    legalName: row?.legalName ?? '',
    isActive: row?.isActive ?? true,
    email: row?.email ?? '',
    phone: row?.phone ?? '',
    website: row?.website ?? '',
    addressLine1: row?.address.line1 ?? '',
    addressLine2: row?.address.line2 ?? '',
    postalCode: row?.address.postalCode ?? '',
    city: row?.address.city ?? '',
    countryCode: row === null ? options.countryCode : (row.address.countryCode ?? ''),
    iban: row?.iban ?? '',
    bic: row?.bic ?? '',
    paymentTermsDays:
      row === null || row.paymentTermsDays === null ? '' : String(row.paymentTermsDays),
    notes: row?.notes ?? '',
    toCheck: row?.toCheck ?? false,
    checkNote: row?.checkNote ?? '',
  };
  // Only while the form shows its box: a saved value with no field would read as an unsaved change forever.
  if (row?.nameDoubtful === true) {
    values['nameDoubtful'] = true;
  }
  for (const identifier of options.identifiers) {
    values[IDENTIFIER_PREFIX + identifier.key] = row?.identifiers[identifier.key] ?? '';
  }
  // Only where the form shows it: a saved value with no field would read as an unsaved change forever.
  if (options.expenseCategories !== null) {
    values['defaultExpenseCategoryId'] = row?.defaultExpenseCategoryId ?? '';
  }
  return values;
}

/**
 * The form's values as the API takes them: trimmed, an empty field as no value, the terms as a number of days. The
 * API replaces the whole vendor, so a category the form does not show is sent back as `held`, the one it has.
 */
export function vendorInput(
  values: FormValues,
  options: VendorOptions,
  held: string | null = null,
): VendorInput {
  const identifiers: Record<string, string> = {};
  for (const identifier of options.identifiers) {
    const value = text(values[IDENTIFIER_PREFIX + identifier.key]);
    if (value !== null) {
      identifiers[identifier.key] = value;
    }
  }
  const country = text(values['countryCode']);
  const days = text(values['paymentTermsDays']);

  return {
    number: typedText(String(values['number'] ?? '')),
    name: typedText(String(values['name'] ?? '')),
    legalName: text(values['legalName']),
    identifiers,
    email: text(values['email']),
    phone: text(values['phone']),
    website: text(values['website']),
    address: {
      line1: text(values['addressLine1']),
      line2: text(values['addressLine2']),
      postalCode: text(values['postalCode']),
      city: text(values['city']),
      countryCode: country === null ? null : country.toUpperCase(),
    },
    iban: text(values['iban']),
    bic: text(values['bic']),
    paymentTermsDays: days === null ? null : Number(days),
    notes: text(values['notes']),
    isActive: values['isActive'] === true,
    defaultExpenseCategoryId:
      options.expenseCategories === null ? held : text(values['defaultExpenseCategoryId']),
    toCheck: values['toCheck'] === true,
    // A note is kept only with its mark: unticking clears both, as the form hides the note with the box.
    checkNote: values['toCheck'] === true ? text(values['checkNote']) : null,
    // The box shows only while the name is in doubt; with none, false clears nothing the API holds.
    nameDoubtful: values['nameDoubtful'] === true,
  };
}

function text(value: FieldValue | undefined): string | null {
  const trimmed = typedText(String(value ?? ''));
  return trimmed === '' ? null : trimmed;
}
