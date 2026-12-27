// SPDX-License-Identifier: AGPL-3.0-or-later

import type { AddressFields } from '../shared/form/address-fill';
import type { FieldValue, FormDescriptor, FormValues } from '../shared/form/form-types';
import type { ListDescriptor } from '../shared/list/list-types';
import {
  type CompanyProfile,
  RESET_PERIODS,
  type EstablishmentInput,
  type EstablishmentRow,
  type NumberingChanges,
  type NumberingSeriesRow,
} from './company-types';
import { NEXT_NUMBER_MAX, NUMBER_FORMAT_MAX_LENGTH } from './number-format';
import { typedText } from '../shared/form/typed-text';

const FIELDS = 'company.establishments.fields';

export const ESTABLISHMENT_LIST: ListDescriptor<EstablishmentRow> = {
  id: 'company-establishments',
  rowId: (row) => row.id,
  columns: [
    {
      id: 'code',
      label: `${FIELDS}.code`,
      value: (row) => row.code,
      sortable: true,
      filterable: true,
      hideable: false,
    },
    {
      id: 'name',
      label: `${FIELDS}.name`,
      value: (row) => row.name,
      sortable: true,
      filterable: true,
    },
    {
      id: 'city',
      label: `${FIELDS}.city`,
      value: (row) => row.city ?? '',
      sortable: true,
      filterable: true,
    },
    {
      id: 'isDefault',
      priority: 'high',
      label: `${FIELDS}.isDefault`,
      value: (row) => (row.isDefault ? 1 : 0),
      sortable: true,
    },
    {
      id: 'isActive',
      priority: 'high',
      label: `${FIELDS}.isActive`,
      value: (row) => (row.isActive ? 1 : 0),
      sortable: true,
    },
  ],
};

/** The section holding where the establishment is, which ends with the offer to take the company's own address. */
export const ESTABLISHMENT_ADDRESS_SECTION = 'address';

/** Where the company is, in the parts an establishment keeps: an establishment keeps no country of its own. */
export interface CompanyAddress {
  readonly line1: string | null;
  readonly line2: string | null;
  readonly postalCode: string | null;
  readonly city: string | null;
}

/** Which field of an establishment each part of the company's address goes to. */
export const ESTABLISHMENT_ADDRESS_FIELDS: AddressFields<CompanyAddress> = {
  line1: 'addressLine1',
  line2: 'addressLine2',
  postalCode: 'postalCode',
  city: 'city',
};

/** The company's own address, as the parts an establishment's fields take. */
export function companyAddress(profile: CompanyProfile | null): CompanyAddress | null {
  if (profile === null) return null;
  return {
    line1: profile.addressLine1,
    line2: profile.addressLine2,
    postalCode: profile.postalCode,
    city: profile.city,
  };
}

/**
 * The code is checked against the shape the company's preset gives it, once the API has said what that is, and
 * shown without being editable once numbered documents carry it.
 */
export function establishmentForm(codePattern: string, codeLocked = false): FormDescriptor {
  return {
    id: 'establishment',
    sections: [
      {
        id: 'establishment',
        title: 'company.establishments.section',
        fields: [
          {
            id: 'code',
            label: `${FIELDS}.code`,
            kind: 'text',
            required: true,
            maxLength: 16,
            ...(codePattern === '' ? {} : { pattern: codePattern }),
            hint: codeLocked ? `${FIELDS}.code_locked_hint` : `${FIELDS}.code_hint`,
            ...(codeLocked ? { readOnly: true } : {}),
          },
          { id: 'name', label: `${FIELDS}.name`, kind: 'text', required: true, maxLength: 120 },
          { id: 'phone', label: `${FIELDS}.phone`, kind: 'tel', maxLength: 40 },
          { id: 'email', label: `${FIELDS}.email`, kind: 'email', maxLength: 254 },
          {
            id: 'isDefault',
            label: `${FIELDS}.isDefault`,
            kind: 'checkbox',
            hint: `${FIELDS}.isDefault_hint`,
            span: 2,
          },
          {
            id: 'isActive',
            label: `${FIELDS}.isActive`,
            kind: 'checkbox',
            hint: `${FIELDS}.isActive_hint`,
            span: 2,
          },
        ],
      },
      {
        id: ESTABLISHMENT_ADDRESS_SECTION,
        title: 'company.establishments.address_section',
        fields: [
          {
            id: 'addressLine1',
            label: `${FIELDS}.addressLine1`,
            kind: 'text',
            maxLength: 200,
            span: 2,
            autocomplete: 'address-line1',
          },
          {
            id: 'addressLine2',
            label: `${FIELDS}.addressLine2`,
            kind: 'text',
            maxLength: 200,
            span: 2,
            autocomplete: 'address-line2',
          },
          {
            id: 'postalCode',
            label: `${FIELDS}.postalCode`,
            kind: 'text',
            maxLength: 20,
            autocomplete: 'postal-code',
          },
          {
            id: 'city',
            label: `${FIELDS}.city`,
            kind: 'text',
            maxLength: 120,
            autocomplete: 'address-level2',
          },
        ],
      },
    ],
  };
}

export function establishmentFormValues(row: EstablishmentRow): FormValues {
  return {
    code: row.code,
    name: row.name,
    addressLine1: row.addressLine1 ?? '',
    addressLine2: row.addressLine2 ?? '',
    postalCode: row.postalCode ?? '',
    city: row.city ?? '',
    phone: row.phone ?? '',
    email: row.email ?? '',
    isDefault: row.isDefault,
    isActive: row.isActive,
  };
}

const text = (value: FieldValue | undefined): string | null => {
  const trimmed = typedText(String(value ?? ''));
  return trimmed === '' ? null : trimmed;
};

export function establishmentInput(values: FormValues): EstablishmentInput {
  return {
    code: typedText(String(values['code'] ?? '')),
    name: typedText(String(values['name'] ?? '')),
    addressLine1: text(values['addressLine1']),
    addressLine2: text(values['addressLine2']),
    postalCode: text(values['postalCode']),
    city: text(values['city']),
    phone: text(values['phone']),
    email: text(values['email']),
    isDefault: values['isDefault'] === true,
    isActive: values['isActive'] === true,
  };
}

const COLUMNS = 'company.numbering.columns';

// The widths are what each column HOLDS, not the 160 px every column takes by default: six of those plus the
// actions want 1056 px where the settings pane offers 968, which is what cut this table (row 73's balance pass,
// design review finding 10, measured 2026-09-20).
export const SERIES_LIST: ListDescriptor<NumberingSeriesRow> = {
  id: 'company-numbering-series',
  rowId: (row) => row.id,
  columns: [
    {
      id: 'establishment',
      width: 120,
      label: `${COLUMNS}.establishment`,
      value: (row) => row.establishmentCode,
      sortable: true,
      filterable: true,
      hideable: false,
    },
    {
      id: 'documentType',
      width: 150,
      label: `${COLUMNS}.documentType`,
      value: (row) => row.documentType,
      sortable: true,
      hideable: false,
    },
    // The number a series gives first, its format after: « {SEQ:5} » alone tells a shopkeeper nothing.
    {
      id: 'preview',
      priority: 'high',
      width: 150,
      label: `${COLUMNS}.preview`,
      value: (row) => row.preview,
    },
    { id: 'format', width: 190, label: `${COLUMNS}.format`, value: (row) => row.format },
    {
      id: 'nextNumber',
      priority: 'high',
      width: 120,
      label: `${COLUMNS}.nextNumber`,
      value: (row) => row.nextNumber,
      align: 'end',
    },
    {
      id: 'resetPeriod',
      width: 130,
      label: `${COLUMNS}.resetPeriod`,
      value: (row) => row.resetPeriod,
    },
  ],
};

/**
 * The series list with its two natural facets, each offering what the company's series hold: the kinds of document
 * and the establishments (row 197). Several of each can be chosen.
 */
export function seriesList(
  rows: readonly NumberingSeriesRow[],
): ListDescriptor<NumberingSeriesRow> {
  const distinct = (values: string[]): string[] => [...new Set(values)].sort();
  return {
    ...SERIES_LIST,
    filters: [
      {
        id: 'documentType',
        label: `${COLUMNS}.documentType`,
        multiple: true,
        value: (row) => row.documentType,
        options: distinct(rows.map((row) => row.documentType)).map((type) => ({
          value: type,
          label: `company.numbering.document_types.${type}`,
        })),
      },
      {
        id: 'establishment',
        label: `${COLUMNS}.establishment`,
        multiple: true,
        value: (row) => row.establishmentCode,
        options: distinct(rows.map((row) => row.establishmentCode)).map((code) => ({
          value: code,
          label: code,
          ownWords: true,
        })),
      },
    ],
  };
}

/** Where the sequence resumes is shown without being editable once documents carry its numbers. */
export function seriesForm(numbered: boolean): FormDescriptor {
  return {
    id: 'numbering-series',
    sections: [
      {
        id: 'series',
        title: 'company.numbering.section',
        fields: [
          {
            id: 'format',
            label: 'company.numbering.fields.format',
            kind: 'text',
            required: true,
            maxLength: NUMBER_FORMAT_MAX_LENGTH,
            hint: 'company.numbering.fields.format_hint',
            span: 2,
          },
          {
            id: 'nextNumber',
            label: 'company.numbering.fields.nextNumber',
            kind: 'number',
            required: true,
            min: 1,
            // A whole printed number typed here is told at once how far a sequence goes.
            max: NEXT_NUMBER_MAX,
            hint: numbered
              ? 'company.numbering.fields.nextNumber_frozen_hint'
              : 'company.numbering.fields.nextNumber_hint',
            ...(numbered ? { readOnly: true } : {}),
          },
          {
            id: 'resetPeriod',
            label: 'company.numbering.fields.resetPeriod',
            kind: 'select',
            required: true,
            options: RESET_PERIODS.map((period) => ({
              value: period,
              label: `company.numbering.reset.${period}`,
            })),
          },
        ],
      },
    ],
  };
}

export function seriesFormValues(row: NumberingSeriesRow): FormValues {
  return { format: row.format, nextNumber: row.nextNumber, resetPeriod: row.resetPeriod };
}

export function seriesChanges(values: FormValues): NumberingChanges {
  return {
    format: String(values['format'] ?? ''),
    nextNumber: Number(values['nextNumber'] ?? 0),
    resetPeriod: RESET_PERIODS.find((period) => period === values['resetPeriod']) ?? 'yearly',
  };
}
