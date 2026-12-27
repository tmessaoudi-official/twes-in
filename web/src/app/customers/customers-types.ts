// SPDX-License-Identifier: AGPL-3.0-or-later

import type { CustomFieldValue } from '../shared/custom-fields/custom-fields-types';

/**
 * What « À vérifier » says a customer lacks: a business of the company's country without a number its preset requires
 * for one, which an invoice to it is refused for.
 */
export type CustomerCheckReason = 'identifier_missing';
export const CUSTOMER_CHECK_REASONS: readonly CustomerCheckReason[] = ['identifier_missing'];

/** Why the API refused, as the customers screens translate it. */
export type CustomersError =
  | 'network'
  | 'not_found'
  /** A contact saved after it was deleted; its customer is there. */
  | 'contact_gone'
  | 'number_taken'
  | 'invalid'
  | 'record_changed';

export type CustomerKind = 'company' | 'individual';
export const CUSTOMER_KINDS: readonly CustomerKind[] = ['company', 'individual'];

/** What the API sorts customers by. */
export type CustomerSortKey = 'number' | 'name' | 'kind' | 'customerGroup' | 'city' | 'isActive';

/** One page of the customers list as the API searches, narrows and sorts it (docs/SPEC.md § 7, lists at scale). */
export interface CustomerSearch {
  /** Numbered from 1. */
  page: number;
  itemsPerPage: number;
  /** Words found in the number, name, legal name, email, billing address or registration numbers; empty finds all. */
  q: string;
  /** Any of these, each filter's values OR'd and the filters AND'd (row 197). */
  kinds: readonly CustomerKind[];
  groupIds: readonly string[];
  /** Tax regime codes, among those of the company's fiscal preset. */
  regimes: readonly string[];
  isActive: boolean | null;
  /** Marked or lacking something (true), neither (false), or either (null). */
  toCheck: boolean | null;
  /** The ends of the creation day interval, `createdAt.from` and `createdAt.to`, in the company's own calendar. */
  intervals: Readonly<Record<string, string>>;
  order: { key: CustomerSortKey; direction: 'asc' | 'desc' } | null;
}

export type TaxFamily = 'vat' | 'levy' | 'stamp' | 'withholding';

export interface CustomerAddress {
  line1: string | null;
  line2: string | null;
  postalCode: string | null;
  city: string | null;
  countryCode: string | null;
}

export interface CustomerRow {
  id: string;
  /** The version read, which a revision sends back (a later one saved elsewhere refuses it). */
  version: number;
  number: string;
  kind: CustomerKind;
  customerGroupId: string | null;
  taxRegime: string;
  name: string;
  legalName: string | null;
  identifiers: Record<string, string>;
  email: string | null;
  phone: string | null;
  website: string | null;
  billingAddress: CustomerAddress;
  /** Null when goods go to the billing address. */
  shippingAddress: CustomerAddress | null;
  defaultTaxComponentIds: string[];
  /** A percentage as a decimal string, "5.000". */
  defaultDiscountRate: string | null;
  notes: string | null;
  isActive: boolean;
  /** Values by the company's custom field keys; a retired field's value stays here. */
  customFields: Record<string, CustomFieldValue>;
  /** The customer kept when this one was merged into it: this one then stays only for what already names it. */
  mergedInto: CustomerMergedInto | null;
  /** « À vérifier » as a person set it, with why. */
  toCheck: boolean;
  checkNote: string | null;
  /** What the customer lacks, as the API says it; never written. */
  checkReasons: CustomerCheckReason[];
  /** The keys of the identifiers its preset requires and it lacks, which the options' identifiers name. */
  missingIdentifiers: string[];
}

/** The customer a customer merged away points at, which lists and documents show in its place. */
export interface CustomerMergedInto {
  id: string;
  number: string;
  name: string;
}

/** What a form writes: never the merge, which only « Fusionner… » does, nor what the API works out. */
export type CustomerInput = Omit<
  CustomerRow,
  'id' | 'version' | 'mergedInto' | 'checkReasons' | 'missingIdentifiers'
>;

export interface CustomerGroupRow {
  id: string;
  name: string;
  description: string | null;
  customerCount: number;
  /** The version read, which a revision sends back; one saved since answers `record_changed`. */
  version: number;
}

export type CustomerGroupInput = Pick<CustomerGroupRow, 'name' | 'description'>;

/** What a line of a statement is: an invoice or a credit note on the day it was issued, a payment on the day it was made. */
export type StatementKind = 'invoice' | 'credit_note' | 'payment' | 'credit_transfer';

export interface StatementLine {
  /** YYYY-MM-DD. */
  day: string;
  kind: StatementKind;
  /** The document's number; a payment carries the number of the invoice it settles. */
  number: string;
  /** The invoice or credit note the line is, or the invoice a payment settles. */
  documentId: string;
  /** A payment's own reference when it has one. */
  reference: string | null;
  /** A payment made of the credit kept for the customer rather than of new money. */
  fromCredit: boolean;
  debit: string;
  credit: string;
  /** What the customer owed after this line. */
  balance: string;
}

/** A customer's account over a period (docs/SPEC.md § 7): amounts are the API's decimal strings at the currency's scale. */
export interface CustomerStatement {
  customerId: string;
  customerName: string;
  customerNumber: string;
  currency: string;
  currencyScale: number;
  /** The period as the API resolved it, YYYY-MM-DD. */
  from: string;
  to: string;
  openingBalance: string;
  totalDebit: string;
  totalCredit: string;
  closingBalance: string;
  /** What the customer may owe before a delivery warns; zero is no limit. */
  creditLimit: string;
  /** The closing balance is more than the limit: the API decides, in exact decimals. */
  overCreditLimit: boolean;
  /** What the customer has to their credit, money paid beyond their invoices; shown apart from the lines. */
  creditBalance: string;
  lines: StatementLine[];
}

/**
 * A customer's running account at the end of the company's today: the same reading the statement ends on and the
 * credit limit is weighed against. Amounts are the API's decimal strings at the currency's scale.
 */
export interface CustomerAccount {
  currency: string;
  currencyScale: number;
  /** The company's today, YYYY-MM-DD. */
  day: string;
  /** What the customer's invoices have due. */
  balance: string;
  /** The part of it on invoices past their due day. */
  overdue: string;
  overdueCount: number;
  /** Days the longest-late invoice is past its due day; null when none is late. */
  oldestOverdueDays: number | null;
  /** Money the customer left with the company that no invoice took yet. */
  onAccount: string;
  /** The balance less what is on account: what the limit is weighed against. */
  owed: string;
  /** Zero is no limit. */
  creditLimit: string;
  overCreditLimit: boolean;
}

export interface ContactRow {
  id: string;
  firstName: string | null;
  lastName: string | null;
  email: string | null;
  phone: string | null;
  role: string | null;
  isPrimary: boolean;
  /** The version read, which a revision sends back; the API refuses it once someone saved a later one. */
  version: number;
}

export type ContactInput = Omit<ContactRow, 'id' | 'version'>;

export interface IdentifierOption {
  key: string;
  label: string;
  /** Anchored by the preset, without delimiters; null when the API alone judges every way of writing it. */
  pattern: string | null;
  requiredForBusiness: boolean;
  /** What the form shows under the field, its example in it, labelled by the API; none when the preset says nothing. */
  hint?: string;
}

export interface RegimeOption {
  code: string;
  label: string;
  excludedFamilies: TaxFamily[];
}

export interface TaxOption {
  id: string;
  code: string;
  name: string;
  family: TaxFamily;
}

/** What the customer form offers, as the company's preset and fiscal setup say. */
export interface CustomerOptions {
  countryCode: string;
  identifiers: IdentifierOption[];
  regimes: RegimeOption[];
  taxes: TaxOption[];
  /** Those switched off since, which a record may still hold: named and kept, offered to no other. */
  retiredTaxes: TaxOption[];
}
