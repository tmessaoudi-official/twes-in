// SPDX-License-Identifier: AGPL-3.0-or-later

import { BIC_PATTERN, IBAN_PATTERN, PHONE_PATTERN } from '../shared/form/contact-patterns';
import { IDENTIFIER_FIELD_PREFIX } from '../shared/form/field-refusals';
import type { FormDescriptor, FormField, FormSection, FormValues } from '../shared/form/form-types';
import type { CompanyProfile, CompanyProfileChanges } from './company-types';
import { typedText } from '../shared/form/typed-text';

/** The fields a person types, with the limits the API checks again (CompanyProfileResource). */
const TEXT_FIELDS = [
  'name',
  'legalName',
  'legalForm',
  'addressLine1',
  'addressLine2',
  'postalCode',
  'city',
  'email',
  'phone',
  'website',
  'iban',
  'bic',
  'invoiceFooterText',
  'latePenaltyText',
] as const;

/** A registration number's field, where a refusal of it is said too. */
const IDENTIFIER_PREFIX = IDENTIFIER_FIELD_PREFIX;
const IDENTIFIER_MAX_LENGTH = 64;

const label = (id: string): string => `company.profile.fields.${id}`;
const section = (id: string, fields: FormField[]): FormSection => ({
  id,
  title: `company.profile.sections.${id}`,
  description: `company.profile.sections_about.${id}`,
  fields,
});

/**
 * The profile form, grouped the way an invoice header reads: who the company is, its registration numbers, where it
 * is, how to reach it, where to pay it and what its invoices print. The identifiers and VAT regimes are the fiscal
 * preset's, as the API listed them, so a company in another country gets its own without a change here; so are the
 * débits option and the stamp paid on declaration, asked only where the preset offers them.
 */
export function profileForm(profile: CompanyProfile): FormDescriptor {
  const identifiers: FormField[] = profile.identifierFields.map((field) => ({
    id: IDENTIFIER_PREFIX + field.key,
    label: field.label,
    ownWords: true,
    kind: 'text',
    required: field.required,
    maxLength: IDENTIFIER_MAX_LENGTH,
    ...(field.pattern ? { pattern: field.pattern } : {}),
    ...(field.hint ? { hint: field.hint } : {}),
  }));

  return {
    id: 'company-profile',
    sections: [
      section('identity', [
        {
          id: 'name',
          label: label('name'),
          kind: 'text',
          required: true,
          maxLength: 160,
          hint: 'company.profile.hints.name',
        },
        {
          id: 'legalName',
          label: label('legalName'),
          kind: 'text',
          maxLength: 200,
          autocomplete: 'organization',
        },
        { id: 'legalForm', label: label('legalForm'), kind: 'text', maxLength: 80 },
        {
          id: 'vatRegime',
          label: label('vatRegime'),
          kind: 'select',
          required: true,
          options: profile.vatRegimes.map((regime) => ({
            value: regime.code,
            label: regime.label,
            ownWords: true,
          })),
        },
        ...(profile.offersVatOnDebits
          ? [
              {
                id: 'vatOnDebits',
                label: label('vatOnDebits'),
                kind: 'checkbox',
                hint: 'company.profile.hints.vatOnDebits',
              } satisfies FormField,
            ]
          : []),
      ]),
      ...(identifiers.length > 0 ? [section('identifiers', identifiers)] : []),
      section('address', [
        {
          id: 'addressLine1',
          label: label('addressLine1'),
          kind: 'text',
          maxLength: 200,
          span: 2,
          autocomplete: 'address-line1',
        },
        {
          id: 'addressLine2',
          label: label('addressLine2'),
          kind: 'text',
          maxLength: 200,
          span: 2,
          autocomplete: 'address-line2',
        },
        {
          id: 'postalCode',
          label: label('postalCode'),
          kind: 'text',
          maxLength: 20,
          autocomplete: 'postal-code',
        },
        {
          id: 'city',
          label: label('city'),
          kind: 'text',
          maxLength: 120,
          autocomplete: 'address-level2',
        },
      ]),
      section('contact', [
        {
          id: 'email',
          label: label('email'),
          kind: 'email',
          maxLength: 254,
          autocomplete: 'email',
        },
        {
          id: 'phone',
          label: label('phone'),
          kind: 'tel',
          maxLength: 40,
          pattern: PHONE_PATTERN,
          patternError: 'import.rejections.invalid_phone',
          autocomplete: 'tel',
        },
        {
          id: 'website',
          label: label('website'),
          kind: 'text',
          maxLength: 255,
          pattern: 'https?://\\S+',
          patternError: 'import.rejections.invalid_website',
          autocomplete: 'url',
        },
      ]),
      section('banking', [
        {
          id: 'iban',
          label: label('iban'),
          kind: 'text',
          maxLength: 42,
          hint: 'company.profile.hints.iban',
          pattern: IBAN_PATTERN,
        },
        {
          id: 'bic',
          label: label('bic'),
          kind: 'text',
          maxLength: 14,
          pattern: BIC_PATTERN,
          patternError: 'import.rejections.invalid_bic',
        },
      ]),
      section('documents', [
        ...(profile.offersStampOnDeclaration
          ? [
              {
                id: 'stampOnDeclaration',
                label: label('stampOnDeclaration'),
                kind: 'checkbox',
                hint: 'company.profile.hints.stampOnDeclaration',
              } satisfies FormField,
              {
                id: 'stampAuthorization',
                label: label('stampAuthorization'),
                kind: 'text',
                maxLength: 200,
                hint: 'company.profile.hints.stampAuthorization',
              } satisfies FormField,
            ]
          : []),
        {
          id: 'invoiceFooterText',
          label: label('invoiceFooterText'),
          kind: 'textarea',
          maxLength: 2000,
          span: 2,
        },
        {
          id: 'latePenaltyText',
          label: label('latePenaltyText'),
          kind: 'textarea',
          maxLength: 2000,
          span: 2,
        },
      ]),
    ],
  };
}

/** Each field at the saved value; a value the company does not have is an empty field. */
export function profileValues(profile: CompanyProfile): FormValues {
  const values: FormValues = { vatRegime: profile.vatRegime };
  // Only where the box is shown: a saved value with no field to hold it reads as an unsaved change.
  if (profile.offersVatOnDebits) values['vatOnDebits'] = profile.vatOnDebits;
  if (profile.offersStampOnDeclaration) {
    values['stampOnDeclaration'] = profile.stampOnDeclaration;
    values['stampAuthorization'] = profile.stampAuthorization ?? '';
  }
  for (const id of TEXT_FIELDS) {
    values[id] = profile[id] ?? '';
  }
  for (const field of profile.identifierFields) {
    values[IDENTIFIER_PREFIX + field.key] = profile.identifiers[field.key] ?? '';
  }
  return values;
}

/** What the submitted form says, an emptied field as no value; the API trims and normalises the rest. */
export function profileChanges(profile: CompanyProfile, values: FormValues): CompanyProfileChanges {
  const text = (id: string): string | null => {
    const value = values[id];
    return typeof value === 'string' && typedText(value) !== '' ? value : null;
  };
  const identifiers: Record<string, string> = {};
  for (const field of profile.identifierFields) {
    const value = text(IDENTIFIER_PREFIX + field.key);
    if (value !== null) identifiers[field.key] = value;
  }
  return {
    name: text('name') ?? profile.name,
    legalName: text('legalName'),
    legalForm: text('legalForm'),
    identifiers,
    addressLine1: text('addressLine1'),
    addressLine2: text('addressLine2'),
    postalCode: text('postalCode'),
    city: text('city'),
    email: text('email'),
    phone: text('phone'),
    website: text('website'),
    iban: text('iban'),
    bic: text('bic'),
    vatRegime: text('vatRegime') ?? profile.vatRegime,
    vatOnDebits: profile.offersVatOnDebits && values['vatOnDebits'] === true,
    stampOnDeclaration: profile.offersStampOnDeclaration && values['stampOnDeclaration'] === true,
    // Where the form does not ask it, the saved authorization goes back as it is, never emptied unseen.
    stampAuthorization: profile.offersStampOnDeclaration
      ? text('stampAuthorization')
      : profile.stampAuthorization,
    invoiceFooterText: text('invoiceFooterText'),
    latePenaltyText: text('latePenaltyText'),
  };
}
