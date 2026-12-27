// SPDX-License-Identifier: AGPL-3.0-or-later
import type { CompanyAccess } from '../auth/auth-types';

/**
 * A role by name — one of the built-in five, or one this company made for itself (row 104). It is a plain string
 * rather than a union: which names exist is a property of the company being worked in, so only the API can refuse
 * one, and a union here would have been a second, quietly wrong answer to that question.
 */
export type MemberRole = string;

/** The five every company shares, in the order they rank; a company's own roles sit below them. */
export const BUILT_IN_ROLES = ['owner', 'admin', 'member', 'clerk', 'accountant'] as const;

/** One company the signed-in user may work in, as the switcher lists it. */
export interface CompanyOption {
  readonly id: string;
  readonly name: string;
  readonly status: string;
  readonly role: string;
  /** Whether every sign-in opens this company (« Entreprise à l’ouverture »). */
  readonly pinned: boolean;
  /** The version of the company's logo, which changes with it; null when it has none. */
  readonly logoVersion: string | null;
  /** Until when its owner lets support read it, for a company an operator reads only that way; null otherwise. */
  readonly supportAccessUntil: string | null;
  /** What its owner said is wrong, for a company an operator reads through support access; null otherwise. */
  readonly supportAccessReason: string | null;
  /** What its subscription lets its members do. */
  readonly access: CompanyAccess;
}

/** One person in the company being administered. */
export interface MemberRow {
  readonly userId: string;
  readonly email: string;
  readonly displayName: string;
  readonly role: string;
  readonly joinedAt: string;
  /**
   * Whether that address became a member, was sent an invitation it has not used yet, or let that invitation run out:
   * an expired one stays listed a while, to be sent again.
   */
  readonly status: 'joined' | 'invited' | 'expired';
  /** The invitation an invited row stands for, which the page withdraws; null on a member's row. */
  readonly invitationId: string | null;
  /** Until when an invitation's link can be used; null on a member's row. */
  readonly expiresAt: string | null;
  /** Until when wrong guesses keep the member's password locked, which the company's owner may lift; null otherwise. */
  readonly passwordLockedUntil: string | null;
  /** Whether the worker gave up mailing the invitation, so the person was never told; false on a member's row. */
  readonly mailFailed: boolean;
}

/** A registration number the company's fiscal preset asks for, labelled by the API in the reader's language. */
export interface IdentifierField {
  readonly key: string;
  readonly label: string;
  /** A regular expression the whole value matches; null when the API alone judges every way of writing it. */
  readonly pattern: string | null;
  readonly required: boolean;
  /** What the form shows under the field, its example in it, labelled by the API; none when the preset says nothing. */
  readonly hint?: string;
}

/** A VAT regime the preset offers companies, labelled by the API. */
export interface VatRegimeOption {
  readonly code: string;
  readonly label: string;
}

/** What the company's documents say about it, as the profile page edits it. */
export interface CompanyProfileChanges {
  /** What the company is called here, and on its documents until `legalName` is filled. */
  readonly name: string;
  readonly legalName: string | null;
  readonly legalForm: string | null;
  readonly identifiers: Readonly<Record<string, string>>;
  readonly addressLine1: string | null;
  readonly addressLine2: string | null;
  readonly postalCode: string | null;
  readonly city: string | null;
  readonly email: string | null;
  readonly phone: string | null;
  readonly website: string | null;
  readonly iban: string | null;
  readonly bic: string | null;
  readonly vatRegime: string;
  /** Whether the company opted to pay VAT on the débits; only where its preset offers the option. */
  readonly vatOnDebits: boolean;
  /** Whether the company pays the invoice stamp on its declaration; only where its preset words that mention. */
  readonly stampOnDeclaration: boolean;
  /** The authorization to pay it so, its number and date as the company writes them. */
  readonly stampAuthorization: string | null;
  readonly invoiceFooterText: string | null;
  readonly latePenaltyText: string | null;
}

/** The profile with what the preset asks for and whether the caller may revise it. */
export interface CompanyProfile extends CompanyProfileChanges {
  readonly countryCode: string;
  readonly writable: boolean;
  /** The id of the stored logo, which changes when the logo does; null without one. */
  readonly logoVersion: string | null;
  /** The version read, which a save sends back: one saved since is refused. */
  readonly version: number;
  readonly identifierFields: readonly IdentifierField[];
  readonly vatRegimes: readonly VatRegimeOption[];
  /** Whether the company's fiscal preset offers the débits option (France). */
  readonly offersVatOnDebits: boolean;
  /** Whether the company's fiscal preset words the stamp paid on declaration (Tunisia). */
  readonly offersStampOnDeclaration: boolean;
  /** The contact fields today's rules refuse, kept from before them: « À vérifier » until changed. */
  readonly contactsToCheck: readonly KeptContact[];
}

/**
 * A contact field a record keeps from before today's rules, which they would refuse; or its phone kept outside the ranges
 * its country hands out because the platform keeps such numbers, which they do not refuse but nothing else would say; or,
 * on the company's profile alone, a registration number kept with a letter its preset only marks.
 */
export type KeptContact = 'email' | 'phone' | 'phone_outside_ranges' | 'identifiers';

/** The contact fields the screens say « À vérifier », in the order they show them. */
export const KEPT_CONTACTS: readonly KeptContact[] = [
  'email',
  'phone',
  'phone_outside_ranges',
  'identifiers',
];

/**
 * Why the API refused. "not_found" covers both a company that does not exist and one the caller has nothing
 * to do with: the API answers those identically on purpose, and the UI must not pretend to tell them apart.
 */
export type CompanyError =
  /** The role asked for is not one of the company's, most often deleted since the screen read them. */
  | 'unknown_role'
  /** The address an invitation was asked for, refused as an address. */
  | 'invalid_email'
  | 'already_member'
  | 'last_owner'
  | 'own_membership'
  | 'forbidden'
  | 'code_taken'
  | 'not_found'
  | 'invalid'
  | 'logo_refused'
  /** A change on the step-up list, refused until the person proves who they are again. */
  | 'step_up_required'
  /** Saved by someone else since the profile was read; the screen merges their save rather than saying it. */
  | 'record_changed'
  | 'network';

/** One place the company issues documents from, as the establishments page lists it. */
export interface EstablishmentRow {
  readonly id: string;
  readonly code: string;
  readonly name: string;
  readonly addressLine1: string | null;
  readonly addressLine2: string | null;
  readonly postalCode: string | null;
  readonly city: string | null;
  readonly phone: string | null;
  readonly email: string | null;
  readonly isDefault: boolean;
  /** Switched off: what names it keeps it, and nothing new may. */
  readonly isActive: boolean;
  /** A regular expression the whole code matches: the shape the company's fiscal preset gives a code. */
  readonly codePattern: string;
  /** Whether numbered documents carry the code, which then no longer changes. */
  readonly codeLocked: boolean;
  /** The contact fields today's rules refuse, kept from before them: « À vérifier » until changed. */
  readonly contactsToCheck: readonly KeptContact[];
  /** The version read, which a revision sends back (a later one saved elsewhere refuses it). */
  readonly version: number;
}

/** What a person writes about an establishment; setting isDefault hands the role over from the current default. */
export type EstablishmentInput = Omit<
  EstablishmentRow,
  'id' | 'codePattern' | 'codeLocked' | 'contactsToCheck' | 'version'
>;

export type ResetPeriod = 'yearly' | 'monthly' | 'never';

export const RESET_PERIODS: readonly ResetPeriod[] = ['yearly', 'monthly', 'never'];

/** How one establishment numbers one document type, with the number the next document would get today. */
export interface NumberingSeriesRow {
  readonly id: string;
  readonly establishmentId: string;
  readonly establishmentCode: string;
  readonly documentType: string;
  readonly format: string;
  /** Where the sequence stands today: at one again once a later period began. */
  readonly nextNumber: number;
  readonly resetPeriod: ResetPeriod;
  readonly isDefault: boolean;
  /** Whether documents carry numbers from this series; where it resumes then no longer changes. */
  readonly numbered: boolean;
  readonly preview: string;
  /** Where the sequence stands today under each way of starting again, the one saved and those it could be given. */
  readonly nextByResetPeriod: Readonly<Record<ResetPeriod, number>>;
  /** The version read, which a revision sends back (a later one saved elsewhere refuses it). */
  readonly version: number;
}

export interface NumberingChanges {
  readonly format: string;
  readonly nextNumber: number;
  readonly resetPeriod: ResetPeriod;
}

/** A logo taken off, which waits in « Récemment supprimés » until « Annuler » or the bin puts it back. */
export interface RemovedLogo {
  readonly id: string;
  /** The file's name as it was sent. */
  readonly name: string;
}
