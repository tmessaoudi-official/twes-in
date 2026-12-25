// SPDX-License-Identifier: AGPL-3.0-or-later

import type { PhonesOutsideRanges } from '../shared/session/session';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';

/**
 * The auth feature seen from its components: who is signed in, where they work, what they may do. Built by the
 * API adapter (auth-api.ts) from the generated OpenAPI types, which nothing else imports.
 */
export type AuthStatus = 'unknown' | 'anonymous' | 'authenticated';

/** Every refusal the auth screens have words for: a code the API answers outside this list is said by its code. */
export const LOGIN_ERRORS = [
  'invalid_credentials',
  // Only once the password was right (the second factor's steps): the password step answers a locked account as it
  // answers a wrong password, so the lock never says which guess was right.
  'account_locked',
  'account_disabled',
  // An operator's right password on a shop's computer from outside its network and tailnet.
  'operator_outside',
  'too_many_attempts',
  'authentication_required',
  'csrf_token_missing',
  'csrf_token_invalid',
  // The second factor's own refusals: no password step to finish, a wrong code, an account that must
  // enrol before it may do anything, or an enrolment started over an authenticator already in force.
  'mfa_not_pending',
  'invalid_code',
  'mfa_enrolment_required',
  'mfa_already_enrolled',
  // Passkeys: one that does not verify, the last factor a company requires, and one already gone.
  'invalid_passkey',
  // The account's passkeys work at another address of the installation, not at this one.
  'passkey_other_address',
  'mfa_last_factor',
  'passkey_not_found',
  // An authenticator removal with none in force, from another tab that removed it first.
  'totp_not_enrolled',
  // An authenticator removal refused: the account must carry a second factor, so it is replaced, never removed.
  'mfa_authenticator_required',
  // A removal refused: the passkeys left were made for an address left since, and the next sign-in would ask one that cannot answer.
  'mfa_passkeys_elsewhere',
  // A password change that did not go through (the API's own reasons).
  'current_password',
  'too_short',
  'too_long',
  'unchanged',
  'breached',
  // Leaving the customer screen without a fresh proof of who is at it.
  'step_up_required',
  // The wrong answer to a proof that spent the session's budget: the API signed it out.
  'step_up_exhausted',
  // The sign-in with a passkey alone refused: the installation does not allow it, or the account lacks the
  // authenticator or a passkey the browser can offer on its own.
  'passkey_sign_in_off',
  'passkey_sign_in_needs_authenticator',
  'passkey_sign_in_needs_passkey',
  // A company requiring a second factor of an account whose only one is a passkey: the password alone does not enter it.
  'passkey_required',
  // The browser produced no passkey: cancelled, timed out, or no authenticator to answer. Never sent by the API.
  'passkey_cancelled',
  // The browser refused because this device already holds a passkey for the account. Never sent by the API.
  'passkey_already_registered',
  // The browser refused because the installation's passkeys are bound to another host. Never sent by the API.
  'passkey_not_here',
  // « Essayer la démo »: switched off since the page loaded, no sandbox ready yet, and a country it does not offer.
  'demo_off',
  'demo_busy',
  'unknown_country',
  // Something a demo account may not do: the API's AuthError names it, and the interceptor says it (`saidAlready`).
  'demo_refused',
  'network',
] as const;

export type LoginError = (typeof LOGIN_ERRORS)[number];

export interface Credentials {
  email: string;
  password: string;
}

export interface SignedInUser {
  id: string;
  email: string;
  displayName: string;
  locale: string;
  isPlatformOperator: boolean;
  /** A demo visitor's throwaway account: the app says so, and offers nothing that would make it a real one. */
  demo: boolean;
}

/** A country the demo may be tried in, and the company its sandbox holds. */
export interface DemoCountry {
  readonly code: string;
  readonly company: string;
}

/** Whether the sign-in page offers « Essayer la démo », and in which countries. */
export interface DemoAvailability {
  readonly enabled: boolean;
  readonly countries: readonly DemoCountry[];
}

/** What the company's subscription lets its members do, whatever their role allows (docs/SPEC.md § 7, 2026-09-17). */
export type CompanyAccess = 'full' | 'read_only' | 'locked';

/** What stays open whatever the subscription says: the way out of an unpaid company. */
export const ALWAYS_PERMITTED: readonly string[] = ['subscription.read', 'subscription.pay'];

/** What reads a company's records without being named a read: the accountant's files, which write nothing. */
const READS_BY_ANOTHER_NAME: readonly string[] = ['accounting.export'];

/**
 * Whether a permission only reads a company's records, what an unpaid read-only company keeps: the rule
 * `App\Tenancy\Domain\ValueObject\Permission::reads`, mirrored.
 */
export function onlyReads(permission: string): boolean {
  return permission.endsWith('.read') || READS_BY_ANOTHER_NAME.includes(permission);
}

/** Where the working company stands in its subscription, so the application can warn before anything closes. */
export interface CompanySubscription {
  readonly stage: 'trial' | 'paid' | 'grace' | 'held' | 'unpaid';
  readonly coveredUntil: string;
  readonly graceEndsAt: string;
  /** Whole days before the stage changes; null once unpaid. */
  readonly daysLeft: number | null;
}

export interface WorkingCompany {
  id: string;
  name: string;
  countryCode: string;
  currency: string;
  locale: string;
  timezone: string;
  status: string;
  /** the user role name in this company */
  role: string;
  access: CompanyAccess;
  /** Null when licensing does not manage the company. */
  subscription: CompanySubscription | null;
  /** The id of the company's stored logo, which changes with it; null without one. */
  logoVersion?: string | null;
  /** A closed company's terms, null while it works. */
  closing?: CompanyClosing | null;
  /** Suspended without ever having been opened: an operator refused it, which its page says rather than « suspended ». */
  refused?: boolean;
  /** What the operator gave as the reason of the refusal or suspension, null when none. */
  suspensionReason?: string | null;
  /** How long a delete, a merge or an import in this company can be taken back, in seconds: what every screen says. */
  recordsUndoableSeconds?: number;
  /** The e-invoice formats its invoices are written in, which its country's preset names: none, or `factur_x`. */
  eInvoicingFormats?: readonly string[];
}

/** Until when a closed company is kept (a day) and until when its owner may still reopen it (a moment). */
export interface CompanyClosing {
  readonly retainUntil: string;
  readonly reopenUntil: string;
}

/** Whether the account has a second factor in force, and whether a company it belongs to requires one. */
export interface MfaStatus {
  enrolled: boolean;
  required: boolean;
  /** an authenticator app is in force */
  totp: boolean;
  /** how many passkeys the account has */
  passkeys: number;
  /** the recovery codes not spent yet: the screens ask for new ones before the last goes */
  recoveryCodes: number;
  /** the account signs in with a passkey alone, which it switched on itself */
  passkeySignIn: boolean;
  /** the installation lets an account switch that on */
  passkeySignInAllowed: boolean;
  /** those of them that work at this page's address: each address of the installation has its own */
  passkeysHere: number;
  /** those made for an address the installation has left, which work nowhere any more */
  passkeysGone: number;
}

export interface SignedInState {
  user: SignedInUser;
  company: WorkingCompany | null;
  /** permission strings held in the working company; ["*"] for an owner */
  permissions: string[];
  /** keys of the modules the working company has on */
  modules: string[];
  mfa: MfaStatus;
  /** the modules not built yet, from the API's catalogue: the menus show them « Bientôt » (docs/SPEC.md § 7, 2026-09-26) */
  plannedModules?: readonly PlannedModule[];
  /** the company whose customer screen holds the sign-in, null when none does (docs/SPEC.md § 7, 2026-10-06 19:44) */
  customerScreenCompanyId?: string | null;
  /** how to reach the platform's operators, each channel null until they fill it in: the help panel offers it */
  support?: SupportContact;
  /** until when the working company lets the platform's support read it, null while it does not: the banner says so */
  supportAccessUntil?: string | null;
  /** what the owner said is wrong, given only to the support reading the company: its banner says it */
  supportAccessReason?: string | null;
  /** what the working company asks before this sign-in acts in it, null once proved or when it asks nothing */
  companyProof?: CompanyProofAsked | null;
  /** what proving this sign-in again asks of it, before an export or a change a stranger at the screen must not make */
  stepUpProof?: CompanyProofAsked;
  /** where a phone opens the installation, for a code printed from a computer no phone reaches by its own address */
  phoneAddress?: string | null;
  /** what becomes of a phone outside the ranges its country hands out, which every phone field reads as the API applies it */
  phonesOutsideRanges?: PhonesOutsideRanges;
}

/** The proof a company or a step-up asks: the password, the authenticator code beside it, or a passkey instead. */
export interface CompanyProofAsked {
  readonly passkey: boolean;
  readonly code: boolean;
  /** false where the account's passkey is the second factor required of it, which alone proves it */
  readonly password: boolean;
}

/** The phone, WhatsApp number and address the platform's operators are reached at, each null when not given. */
export interface SupportContact {
  readonly phone: string | null;
  readonly whatsapp: string | null;
  readonly email: string | null;
}

/** A module of the complete product not built yet, and the version it is expected in. */
export interface PlannedModule {
  readonly key: string;
  readonly planned: 'v1' | 'later';
}

/** A pending authenticator: the secret to type in by hand, and the otpauth:// URI its QR code carries. */
export interface TotpEnrolment {
  secret: string;
  provisioningUri: string;
}

/** A login signs in, still owes a second factor (no session exists yet), or is refused. */
export type LoginOutcome =
  | { status: 'signed_in'; state: SignedInState }
  | { status: 'second_factor' }
  | { status: 'refused'; error: LoginError | UnknownRefusal };

/**
 * How a password change came out: made, not made because another new password had ended the session before it, or the one
 * reason it was refused; null when an interceptor said why already (`saidAlready`), so the page shows nothing more.
 */
export type PasswordChangeOutcome =
  | 'changed'
  | 'changed_before'
  | 'current_password'
  | 'too_short'
  | 'too_long'
  | 'unchanged'
  | 'breached'
  | 'too_many'
  | 'network'
  | 'refused'
  | UnknownRefusal;

export type EnrolmentOutcome =
  { ok: true; enrolment: TotpEnrolment } | { ok: false; error: LoginError | UnknownRefusal | null };

export type PasskeyOptionsOutcome =
  { ok: true; options: PasskeyOptions } | { ok: false; error: LoginError | UnknownRefusal };

export type ConfirmationOutcome =
  { ok: true; recoveryCodes: string[] } | { ok: false; error: LoginError | UnknownRefusal | null };

/** The options of a passkey ceremony as the API sends them: WebAuthn's own JSON, which the browser parses. */
export interface PasskeyOptions {
  challenge: string;
  [key: string]: unknown;
}

/** What the browser's `PublicKeyCredential.toJSON()` produced, posted back to the API unread. */
export type PasskeyCredential = Record<string, unknown>;

export interface PasskeySummary {
  id: string;
  name: string;
  createdAt: string;
  lastUsedAt: string | null;
  /** whether it lives on the device and can sign in alone, as the browser said when it made it; null when it said nothing */
  discoverable: boolean | null;
  /** made for another address than this page's, where it does not work */
  elsewhere: boolean;
  /** the address it works at; null once the installation answers there no longer */
  address: string | null;
}

export type PasskeysOutcome =
  | { ok: true; passkeys: PasskeySummary[] }
  | { ok: false; error: LoginError | UnknownRefusal | null };

/** A registered passkey, with the recovery codes it issued when it was the account's first factor. */
export type PasskeyAdded =
  | { ok: true; passkey: PasskeySummary; recoveryCodes: string[] }
  | { ok: false; error: LoginError | UnknownRefusal | null };

export type PasskeyRemoved =
  { ok: true } | { ok: false; error: LoginError | UnknownRefusal | null };

export type AuthenticatorRemoved =
  { ok: true } | { ok: false; error: LoginError | UnknownRefusal | null };

export type PasskeySignInSwitched =
  { ok: true } | { ok: false; error: LoginError | UnknownRefusal | null };
