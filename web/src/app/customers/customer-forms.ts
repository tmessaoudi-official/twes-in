// SPDX-License-Identifier: AGPL-3.0-or-later

import type { UnreadPart } from '../shared/errors/unknown-refusal';
import type { FormGroup } from '@angular/forms';
import type { Subscription } from 'rxjs';
import { CHECK_NOTE_MAX } from '../shared/check/check-note';
import { PHONE_PATTERN } from '../shared/form/contact-patterns';
import { IDENTIFIER_FIELD_PREFIX } from '../shared/form/field-refusals';
import {
  customFieldInput,
  customFieldValues,
  customFormFields,
  customListColumns,
} from '../shared/custom-fields/custom-fields';
import type { CustomFieldDefinition } from '../shared/custom-fields/custom-fields-types';
import { withCustomFields } from '../shared/form/form-builder';
import { heldTaxes, taxOptions } from '../shared/form/choices/held-taxes';
import { fromSave } from '../shared/form/kept/saved-writes';
import type {
  FieldValue,
  FormDescriptor,
  FormField,
  FormSection,
  FormValues,
} from '../shared/form/form-types';
import { filterValues, idValues, rangeParams } from '../shared/list/list-filters';
import type { ListDescriptor, ListQuery } from '../shared/list/list-types';
import { plainDecimal } from '../shared/i18n/format';
import { withCustomColumns } from '../shared/list/list-view';
import {
  CUSTOMER_KINDS,
  type ContactInput,
  type ContactRow,
  type CustomerAddress,
  type CustomerGroupInput,
  type CustomerGroupRow,
  type CustomerInput,
  type CustomerKind,
  type CustomerOptions,
  type CustomerRow,
  type CustomerSearch,
  type CustomerSortKey,
} from './customers-types';
import { typedText } from '../shared/form/typed-text';

const FIELDS = 'customers.fields';
/** A registration number's field, where a refusal of it is said too. */
const IDENTIFIER_PREFIX = IDENTIFIER_FIELD_PREFIX;

/** A customer as the list shows it: with the name of its group rather than the group's id. */
export type CustomerListRow = CustomerRow & { groupName: string | null };

export function customerListRows(
  rows: readonly CustomerRow[],
  groups: readonly CustomerGroupRow[],
): CustomerListRow[] {
  const names = new Map(groups.map((group) => [group.id, group.name]));
  return rows.map((row) => ({
    ...row,
    groupName: row.customerGroupId === null ? null : (names.get(row.customerGroupId) ?? null),
  }));
}

/** The list's intervals, as the API names them: offered in the « Filtres » panel and sent with every search. */
const INTERVALS: readonly { id: string; kind: 'day' | 'amount'; label: string }[] = [
  { id: 'createdAt', kind: 'day', label: `${FIELDS}.createdAt` },
];

export const CUSTOMERS_LIST: ListDescriptor<CustomerListRow> = {
  id: 'customers',
  rowId: (row) => row.id,
  // The row opens through its naming column, so a middle click and a copied address work
  // (design review finding 1); the trailing "Ouvrir" is gone.
  link: (row) => ['/customers', row.id],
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
    { id: 'kind', label: `${FIELDS}.kind`, value: (row) => row.kind, sortable: true, width: 140 },
    {
      id: 'group',
      priority: 'low',
      label: `${FIELDS}.customerGroupId`,
      value: (row) => row.groupName ?? '',
      sortable: true,
      filterable: true,
    },
    {
      id: 'city',
      label: `${FIELDS}.billingCity`,
      value: (row) => row.billingAddress.city ?? '',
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
      id: 'status',
      label: `${FIELDS}.isActive`,
      value: (row) => (row.isActive ? 'active' : 'inactive'),
      sortable: true,
      width: 120,
    },
  ],
  ranges: INTERVALS.map(({ id, kind, label }) => ({ id, kind, label })),
  filters: [
    {
      id: 'kind',
      label: `${FIELDS}.kind`,
      multiple: true,
      value: (row) => row.kind,
      options: CUSTOMER_KINDS.map((kind) => ({ value: kind, label: `customers.kinds.${kind}` })),
    },
    {
      id: 'status',
      asked: ['isActive'],
      label: `${FIELDS}.isActive`,
      value: (row) => (row.isActive ? 'active' : 'inactive'),
      options: ['active', 'inactive'].map((status) => ({
        value: status,
        label: `customers.statuses.${status}`,
      })),
    },
    // The company's own groups and its preset's regimes, which only the page knows: it fills the options in.
    {
      id: 'group',
      asked: ['customerGroupId'],
      label: `${FIELDS}.customerGroupId`,
      multiple: true,
      value: (row) => row.customerGroupId,
      options: [],
    },
    {
      id: 'regime',
      asked: ['taxRegime'],
      label: `${FIELDS}.taxRegime`,
      multiple: true,
      value: (row) => row.taxRegime,
      options: [],
    },
    {
      id: 'toCheck',
      label: 'check.filter.to_check',
      value: (row) => (row.toCheck || row.checkReasons.length > 0 ? 'yes' : 'no'),
      options: ['yes', 'no'].map((value) => ({ value, label: `check.filter.${value}` })),
    },
  ],
};

/** The column a person sorts by, as the API names what it sorts customers by. */
const SORT_KEYS: Readonly<Record<string, CustomerSortKey>> = {
  number: 'number',
  name: 'name',
  kind: 'kind',
  group: 'customerGroup',
  city: 'city',
  status: 'isActive',
};

/**
 * The customers list with a hidden column per active custom field of the company. The API pages it, so a column is
 * sortable only when the API sorts customers by it (docs/SPEC.md § 7, lists at scale).
 */
export function customersList(
  fields: readonly CustomFieldDefinition[],
  groups: readonly CustomerGroupRow[] = [],
  regimes: readonly { code: string; label: string }[] = [],
): ListDescriptor<CustomerListRow> {
  const list = withCustomColumns(CUSTOMERS_LIST, customListColumns<CustomerListRow>(fields));
  const options: Readonly<Record<string, { value: string; label: string }[]>> = {
    group: groups.map((group) => ({ value: group.id, label: group.name, ownWords: true })),
    regime: regimes.map((regime) => ({ value: regime.code, label: regime.label, ownWords: true })),
  };
  return {
    ...list,
    filters: (list.filters ?? []).map((filter) => {
      const filled = options[filter.id];
      return filled === undefined ? filter : { ...filter, options: filled };
    }),
    columns: list.columns.map((column) => ({
      ...column,
      sortable: column.sortable === true && column.id in SORT_KEYS,
    })),
  };
}

/** What the API is asked for the page of customers the list shows. */
export function customerSearch(query: ListQuery): CustomerSearch {
  const kinds = filterValues(query.filters['kind']);
  const status = query.filters['status'];
  const toCheck = query.filters['toCheck'];
  const key = query.sort === null ? undefined : SORT_KEYS[query.sort.column];
  return {
    page: query.pageIndex + 1,
    itemsPerPage: query.pageSize,
    q: query.query,
    kinds: CUSTOMER_KINDS.filter((known) => kinds.includes(known)),
    groupIds: idValues(query.filters['group']),
    regimes: filterValues(query.filters['regime']),
    isActive: status === 'active' ? true : status === 'inactive' ? false : null,
    toCheck: toCheck === 'yes' ? true : toCheck === 'no' ? false : null,
    intervals: rangeParams(query.filters, INTERVALS),
    order:
      query.sort === null || key === undefined ? null : { key, direction: query.sort.direction },
  };
}

const section = (id: string, fields: FormField[]): FormSection => ({
  id,
  title: `customers.sections.${id}`,
  fields,
});

/** The parts of an address, as the form names them after its `billing` or `shipping` prefix. */
export const ADDRESS_PARTS = [
  'AddressLine1',
  'AddressLine2',
  'PostalCode',
  'City',
  'CountryCode',
] as const;

/**
 * The switch heading the delivery address: on while the customer keeps none, which is what the delivery notes then
 * print, the billing address; off, the delivery fields show, so the two addresses read as related, not as two to fill.
 */
export const SAME_ADDRESS = 'shippingSameAsBilling';

const addressFields = (prefix: 'billing' | 'shipping'): FormField[] => {
  // The browser fills an address by its section token, billing or shipping, which tells the two apart.
  const shown =
    prefix === 'shipping' ? { visibleWhen: { field: SAME_ADDRESS, oneOf: ['false'] } } : {};
  return [
    ...(prefix === 'shipping'
      ? [
          {
            id: SAME_ADDRESS,
            label: `${FIELDS}.${SAME_ADDRESS}`,
            kind: 'checkbox' as const,
            span: 2 as const,
            hint: 'customers.form.same_address_hint',
          },
        ]
      : []),
    {
      id: `${prefix}AddressLine1`,
      label: `${FIELDS}.addressLine1`,
      kind: 'text',
      maxLength: 200,
      span: 2,
      autocomplete: `${prefix} address-line1`,
      ...shown,
    },
    {
      id: `${prefix}AddressLine2`,
      label: `${FIELDS}.addressLine2`,
      kind: 'text',
      maxLength: 200,
      span: 2,
      autocomplete: `${prefix} address-line2`,
      ...shown,
    },
    {
      id: `${prefix}PostalCode`,
      label: `${FIELDS}.postalCode`,
      kind: 'text',
      maxLength: 20,
      autocomplete: `${prefix} postal-code`,
      ...shown,
    },
    {
      id: `${prefix}City`,
      label: `${FIELDS}.city`,
      kind: 'text',
      maxLength: 120,
      autocomplete: `${prefix} address-level2`,
      ...shown,
    },
    {
      id: `${prefix}CountryCode`,
      label: `${FIELDS}.countryCode`,
      kind: 'text',
      maxLength: 2,
      pattern: '[A-Za-z]{2}',
      hint: 'customers.form.country_hint',
      autocomplete: `${prefix} country`,
      ...shown,
    },
  ];
};

/**
 * Keeps the delivery address beside the billing one as the switch says: turned off, the delivery fields open on a copy
 * of the billing address, to correct the part that differs; turned on again, the copy goes, since the customer then
 * keeps no delivery address. What is already typed in the delivery fields is never written over, and the switch a saved
 * version turns copies nothing.
 */
export function linkShippingToBilling(form: FormGroup): Subscription | null {
  const same = form.controls[SAME_ADDRESS];
  if (same === undefined) return null;
  return same.valueChanges.subscribe((value) => {
    // A saved version writes each address itself: copying the billing one over it would read as typed here.
    if (fromSave()) return;
    const shipping = ADDRESS_PARTS.map((part) => form.controls[`shipping${part}`]);
    if (value === false) {
      if (shipping.some((control) => typedText(String(control?.value ?? '')) !== '')) return;
      for (const part of ADDRESS_PARTS) {
        form.controls[`shipping${part}`]?.setValue(form.controls[`billing${part}`]?.value ?? '');
      }
    } else {
      for (const control of shipping) control?.setValue('');
    }
  });
}

/**
 * The customer form, from what the company's preset and fiscal setup offer: its registration numbers (shown for a
 * business, never required here because only the API knows whether the customer is billed at home), its regimes
 * and one box per active tax a new line for the customer starts with, or switched off since and still held, then the company's own custom fields, joined
 * through withCustomFields. The API checks everything again.
 */
export function customerForm(
  options: CustomerOptions,
  groups: readonly CustomerGroupRow[],
  fields: readonly CustomFieldDefinition[] = [],
  unread: readonly UnreadPart[] = [],
  /** What the customer the form revises keeps: the taxes switched off since, and the choices its own fields withdrew. */
  held:
    | (Pick<CustomerRow, 'defaultTaxComponentIds'> & {
        readonly withdrawnChoices?: Readonly<Record<string, string>>;
      })
    | null = null,
): FormDescriptor {
  const taxes = taxOptions(options, held?.defaultTaxComponentIds ?? []);
  const unreadGroups = unread.find((part) => part.unread === 'customer_groups');
  const unreadFields = unread.find((part) => part.unread === 'custom_fields');
  const identifiers: FormField[] = options.identifiers.map((identifier) => ({
    id: IDENTIFIER_PREFIX + identifier.key,
    label: identifier.label,
    ownWords: true,
    kind: 'text',
    maxLength: 64,
    ...(identifier.pattern ? { pattern: identifier.pattern } : {}),
    visibleWhen: { field: 'kind', oneOf: ['company'] },
    // The preset's own hint shows how the number is written; whether it is required, its refusal says.
    ...(identifier.hint
      ? { hint: identifier.hint }
      : identifier.requiredForBusiness
        ? { hint: 'customers.form.identifier_hint' }
        : {}),
  }));

  const descriptor: FormDescriptor = {
    id: 'customer',
    sections: [
      section('identity', [
        {
          id: 'number',
          label: `${FIELDS}.number`,
          kind: 'text',
          required: true,
          maxLength: 32,
          pattern: '[A-Za-z0-9][A-Za-z0-9._/\\-]{0,31}',
          hint: 'customers.form.number_hint',
        },
        {
          id: 'kind',
          label: `${FIELDS}.kind`,
          kind: 'select',
          required: true,
          options: CUSTOMER_KINDS.map((kind) => ({
            value: kind,
            label: `customers.kinds.${kind}`,
          })),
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
        {
          id: 'customerGroupId',
          label: `${FIELDS}.customerGroupId`,
          kind: 'select',
          options: [
            { value: '', label: 'customers.form.no_group' },
            ...groups.map((group) => ({ value: group.id, label: group.name, ownWords: true })),
          ],
          ...(unreadGroups ? { unread: unreadGroups } : {}),
        },
        {
          id: 'isActive',
          label: `${FIELDS}.isActive`,
          kind: 'checkbox',
          hint: 'customers.form.active_hint',
        },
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
      section('billing', addressFields('billing')),
      section('shipping', addressFields('shipping')),
      section('terms', [
        {
          id: 'taxRegime',
          label: `${FIELDS}.taxRegime`,
          kind: 'select',
          required: true,
          options: options.regimes.map((regime) => ({
            value: regime.code,
            label: regime.label,
            ownWords: true,
          })),
        },
        {
          id: 'defaultDiscountRate',
          label: `${FIELDS}.defaultDiscountRate`,
          kind: 'decimal',
          maxLength: 7,
          pattern: '[0-9]{1,3}([.][0-9]{1,3})?',
          hint: 'customers.form.discount_hint',
        },
        ...(taxes.length > 0
          ? [
              {
                id: 'defaultTaxComponentIds',
                label: `${FIELDS}.defaultTaxComponentIds`,
                kind: 'multiselect',
                span: 2,
                options: taxes,
              } satisfies FormField,
            ]
          : []),
      ]),
      {
        id: 'check',
        title: 'check.form.section',
        fields: [
          {
            id: 'toCheck',
            label: `${FIELDS}.toCheck`,
            kind: 'checkbox',
            hint: 'check.form.to_check_hint_customer',
          },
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
      section('notes', [
        {
          id: 'notes',
          label: `${FIELDS}.notes`,
          kind: 'textarea',
          maxLength: 5000,
          span: 2,
          hint: 'customers.form.notes_hint',
        },
      ]),
    ],
  };
  // Fields read before stay drawn when a re-read could not read them, the section saying so beside them.
  const custom = customFormFields(fields, held?.withdrawnChoices);
  if (custom.length === 0 && !unreadFields) return descriptor;
  const customSection = {
    ...section('custom', []),
    ...(unreadFields ? { unread: unreadFields } : {}),
  };
  return withCustomFields(
    { ...descriptor, sections: [...descriptor.sections, customSection] },
    'custom',
    custom,
  );
}

/** Each field at the customer's value; a new customer is a business in the company's country under the first regime. */
export function customerValues(
  row: CustomerRow | null,
  options: CustomerOptions,
  fields: readonly CustomFieldDefinition[] = [],
): FormValues {
  const values: FormValues = {
    number: row?.number ?? '',
    kind: row?.kind ?? 'company',
    name: row?.name ?? '',
    legalName: row?.legalName ?? '',
    customerGroupId: row?.customerGroupId ?? '',
    isActive: row?.isActive ?? true,
    email: row?.email ?? '',
    phone: row?.phone ?? '',
    website: row?.website ?? '',
    taxRegime: row?.taxRegime ?? options.regimes[0]?.code ?? '',
    defaultDiscountRate: plainDecimal(row?.defaultDiscountRate ?? ''),
    notes: row?.notes ?? '',
    toCheck: row?.toCheck ?? false,
    checkNote: row?.checkNote ?? '',
    ...addressValues(
      'billing',
      row?.billingAddress ?? null,
      row === null ? options.countryCode : '',
    ),
    ...addressValues('shipping', row?.shippingAddress ?? null, ''),
    [SAME_ADDRESS]: Object.values(row?.shippingAddress ?? {}).every(
      (part) => part === null || part === '',
    ),
  };
  for (const identifier of options.identifiers) {
    values[IDENTIFIER_PREFIX + identifier.key] = row?.identifiers[identifier.key] ?? '';
  }
  values['defaultTaxComponentIds'] = heldTaxes(options, row?.defaultTaxComponentIds ?? []);
  return { ...values, ...customFieldValues(fields, row?.customFields ?? {}) };
}

/** The form's values as the API takes them: trimmed, an empty field as no value, an individual without identifiers. */
export function customerInput(
  values: FormValues,
  options: CustomerOptions,
  fields: readonly CustomFieldDefinition[] = [],
): CustomerInput {
  const kind = (CUSTOMER_KINDS as readonly string[]).includes(String(values['kind']))
    ? (values['kind'] as CustomerKind)
    : 'company';
  const identifiers: Record<string, string> = {};
  if (kind === 'company') {
    for (const identifier of options.identifiers) {
      const value = text(values[IDENTIFIER_PREFIX + identifier.key]);
      if (value !== null) {
        identifiers[identifier.key] = value;
      }
    }
  }
  const shipping = address(values, 'shipping');

  return {
    number: typedText(String(values['number'] ?? '')),
    kind,
    customerGroupId: text(values['customerGroupId']),
    taxRegime: String(values['taxRegime'] ?? ''),
    name: typedText(String(values['name'] ?? '')),
    legalName: text(values['legalName']),
    identifiers,
    email: text(values['email']),
    phone: text(values['phone']),
    website: text(values['website']),
    billingAddress: address(values, 'billing'),
    // The switch on is no delivery address at all: the delivery notes then print the billing one.
    shippingAddress:
      values[SAME_ADDRESS] === true || Object.values(shipping).every((part) => part === null)
        ? null
        : shipping,
    defaultTaxComponentIds: heldTaxes(options, values['defaultTaxComponentIds']),
    defaultDiscountRate: text(values['defaultDiscountRate']),
    notes: text(values['notes']),
    isActive: values['isActive'] === true,
    customFields: customFieldInput(fields, values),
    toCheck: values['toCheck'] === true,
    // A note is kept only with its mark: unticking clears both, as the form hides the note with the box.
    checkNote: values['toCheck'] === true ? text(values['checkNote']) : null,
  };
}

const GROUP_FIELDS = 'customers.groups.fields';

export const GROUPS_LIST: ListDescriptor<CustomerGroupRow> = {
  id: 'customer-groups',
  rowId: (row) => row.id,
  defaultSort: { column: 'name', direction: 'asc' },
  columns: [
    {
      id: 'name',
      label: `${GROUP_FIELDS}.name`,
      value: (row) => row.name,
      sortable: true,
      filterable: true,
      hideable: false,
      wraps: true,
    },
    {
      id: 'description',
      label: `${GROUP_FIELDS}.description`,
      value: (row) => row.description ?? '',
      filterable: true,
    },
    {
      id: 'customerCount',
      label: `${GROUP_FIELDS}.customerCount`,
      value: (row) => row.customerCount,
      sortable: true,
      align: 'end',
      width: 140,
    },
  ],
};

export const GROUP_FORM: FormDescriptor = {
  id: 'customer-group',
  sections: [
    {
      id: 'group',
      title: 'customers.groups.section',
      fields: [
        { id: 'name', label: `${GROUP_FIELDS}.name`, kind: 'text', required: true, maxLength: 120 },
        {
          id: 'description',
          label: `${GROUP_FIELDS}.description`,
          kind: 'textarea',
          maxLength: 500,
          span: 2,
        },
      ],
    },
  ],
};

export function groupValues(row: CustomerGroupRow | null): FormValues {
  return { name: row?.name ?? '', description: row?.description ?? '' };
}

export function groupInput(values: FormValues): CustomerGroupInput {
  return {
    name: typedText(String(values['name'] ?? '')),
    description: text(values['description']),
  };
}

const CONTACT_FIELDS = 'customers.contacts.fields';

export const CONTACTS_LIST: ListDescriptor<ContactRow> = {
  id: 'customer-contacts',
  rowId: (row) => row.id,
  opensAt: 10,
  columns: [
    {
      id: 'name',
      label: `${CONTACT_FIELDS}.name`,
      value: (row) => [row.firstName, row.lastName].filter((part) => part !== null).join(' '),
      hideable: false,
      wraps: true,
    },
    { id: 'role', label: `${CONTACT_FIELDS}.role`, value: (row) => row.role ?? '' },
    { id: 'email', label: `${CONTACT_FIELDS}.email`, value: (row) => row.email ?? '' },
    { id: 'phone', label: `${CONTACT_FIELDS}.phone`, value: (row) => row.phone ?? '' },
    {
      id: 'isPrimary',
      label: `${CONTACT_FIELDS}.isPrimary`,
      value: (row) => (row.isPrimary ? 1 : 0),
      width: 120,
    },
  ],
};

export const CONTACT_FORM: FormDescriptor = {
  id: 'customer-contact',
  sections: [
    {
      id: 'contact',
      title: 'customers.contacts.section',
      fields: [
        { id: 'firstName', label: `${CONTACT_FIELDS}.firstName`, kind: 'text', maxLength: 100 },
        {
          id: 'lastName',
          label: `${CONTACT_FIELDS}.lastName`,
          kind: 'text',
          maxLength: 100,
          hint: 'customers.contacts.name_hint',
        },
        { id: 'role', label: `${CONTACT_FIELDS}.role`, kind: 'text', maxLength: 100 },
        { id: 'email', label: `${CONTACT_FIELDS}.email`, kind: 'email', maxLength: 254 },
        {
          id: 'phone',
          label: `${CONTACT_FIELDS}.phone`,
          kind: 'tel',
          maxLength: 40,
          pattern: PHONE_PATTERN,
          patternError: 'import.rejections.invalid_phone',
        },
        { id: 'isPrimary', label: `${CONTACT_FIELDS}.isPrimary`, kind: 'checkbox' },
      ],
    },
  ],
};

export function contactValues(row: ContactRow | null): FormValues {
  return {
    firstName: row?.firstName ?? '',
    lastName: row?.lastName ?? '',
    email: row?.email ?? '',
    phone: row?.phone ?? '',
    role: row?.role ?? '',
    isPrimary: row?.isPrimary ?? false,
  };
}

export function contactInput(values: FormValues): ContactInput {
  return {
    firstName: text(values['firstName']),
    lastName: text(values['lastName']),
    email: text(values['email']),
    phone: text(values['phone']),
    role: text(values['role']),
    isPrimary: values['isPrimary'] === true,
  };
}

function addressValues(
  prefix: 'billing' | 'shipping',
  value: CustomerAddress | null,
  countryCode: string,
): FormValues {
  return {
    [`${prefix}AddressLine1`]: value?.line1 ?? '',
    [`${prefix}AddressLine2`]: value?.line2 ?? '',
    [`${prefix}PostalCode`]: value?.postalCode ?? '',
    [`${prefix}City`]: value?.city ?? '',
    [`${prefix}CountryCode`]: value?.countryCode ?? countryCode,
  };
}

function address(values: FormValues, prefix: 'billing' | 'shipping'): CustomerAddress {
  const country = text(values[`${prefix}CountryCode`]);
  return {
    line1: text(values[`${prefix}AddressLine1`]),
    line2: text(values[`${prefix}AddressLine2`]),
    postalCode: text(values[`${prefix}PostalCode`]),
    city: text(values[`${prefix}City`]),
    countryCode: country === null ? null : country.toUpperCase(),
  };
}

function text(value: FieldValue | undefined): string | null {
  const trimmed = typedText(String(value ?? ''));
  return trimmed === '' ? null : trimmed;
}
