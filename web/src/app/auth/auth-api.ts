// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpContext, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { firstValueFrom, Observable } from 'rxjs';
import type {
  AuthError,
  CompanyProofPassword,
  DemoAvailability as ApiDemoAvailability,
  DemoEntry,
  LoginRequest,
  Me,
  MeSubscription,
  MfaCode,
  MfaEnrolment,
  MfaPending,
  MfaRecoveryCodes,
  Passkey,
  PasskeyAssertion,
  PasskeyList,
  PasskeyRegistered,
  PasskeyRegistration,
  PublicKeyCredentialOptionsJson,
  StepUpPassword,
} from '../api/types.gen';
import type {
  CompanyAccess,
  CompanySubscription,
  Credentials,
  DemoAvailability,
  LoginError,
  PasskeyCredential,
  PasskeyOptions,
  PasskeySummary,
  SignedInState,
  TotpEnrolment,
} from './auth-types';
import { LOGIN_ERRORS } from './auth-types';
import { refusedFor } from '../shared/errors/said-already';
import { sessionEndOf } from '../shared/session/session-end-api';
import { SESSION_ITSELF } from '../shared/session/session-answers-interceptor';
import { refusalsIn } from '../shared/form/field-refusals';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';

const ACCESSES: readonly CompanyAccess[] = ['full', 'read_only', 'locked'];
const STAGES: readonly CompanySubscription['stage'][] = [
  'trial',
  'paid',
  'grace',
  'held',
  'unpaid',
];

/**
 * Every code the API's `AuthError` names is in `LOGIN_ERRORS`: one added to the API and not there fails the type-check,
 * so it is worded before it ships rather than said by its code. A type alone, it costs the first page nothing.
 */
type NoneUnworded<Unworded extends never> = Unworded;
export type AuthCodesWorded = NoneUnworded<
  Exclude<AuthError['error'], LoginError | NamedByCode | WordedByItsPage>
>;

/**
 * Codes no form of these pages words, read as an `UnknownRefusal`, whose one sentence names them: the customer screen's
 * hold, which its interceptor answers by going to the screen, a switch sent without its value, and the proof of a company
 * the person left meanwhile.
 */
type NamedByCode = 'customer_screen_locked' | 'enabled_required' | 'not_found';

/** Codes answered to one page alone, which has its own words for them: password reset, connected devices, the account's own page. */
type WordedByItsPage =
  | 'link_not_usable'
  | 'session_not_found'
  | 'platform_operator'
  | 'sole_owner'
  | 'email_change_over'
  | 'email_taken';

/** Thrown by the adapter when the API refuses; carries the stable error code the API answered with. */
export class AuthRefused extends Error {
  constructor(readonly code: LoginError | UnknownRefusal) {
    super(codeText(code));
  }
}

/** The HTTP edge of the auth feature: the only code that knows the endpoints and the generated types. */
@Injectable({ providedIn: 'root' })
export class AuthApi {
  private readonly http = inject(HttpClient);
  /** A new password sent whose answer never came, until the next one is sent: its change may have been made. */
  private lostPassword: string | null = null;

  /** Who the session belongs to; rejects with AuthRefused("authentication_required") when nobody. */
  async me(): Promise<SignedInState> {
    // The session itself: never dropped for the session having moved, as its failure signs the person out.
    const context = new HttpContext().set(SESSION_ITSELF, true);
    return toState(await send(this.http.get<Me>('/api/auth/me', { context })));
  }

  /** Signs in, or answers "second_factor" when the password was right and a code is still owed. */
  async login(credentials: Credentials): Promise<SignedInState | 'second_factor'> {
    const body: LoginRequest = { email: credentials.email, password: credentials.password };
    const answer = await send(this.http.post<Me | MfaPending>('/api/auth/login', body));
    return 'mfaRequired' in answer ? 'second_factor' : toState(answer);
  }

  /** Whether the demo is open, and in which countries: read with no session. */
  async demoAvailability(): Promise<DemoAvailability> {
    const body = await send(this.http.get<ApiDemoAvailability>('/api/auth/demo'));
    return {
      enabled: body.enabled,
      countries: body.countries.map((country) => ({
        code: country.code,
        company: country.company,
      })),
    };
  }

  /** Signs in, with no account, as the owner of the demo sandbox ready for that country. */
  async enterDemo(country: string): Promise<SignedInState> {
    const body: DemoEntry = { country };
    return toState(await send(this.http.post<Me>('/api/auth/demo', body)));
  }

  /** The second half of a login: a six-digit code, or a recovery code. */
  async verifySecondFactor(code: string): Promise<SignedInState> {
    const body: MfaCode = { code };
    return toState(await send(this.http.post<Me>('/api/auth/mfa/verify', body)));
  }

  async beginTotpEnrolment(): Promise<TotpEnrolment> {
    const answer = await send(this.http.post<MfaEnrolment>('/api/auth/mfa/enrolment', {}));
    return { secret: answer.secret, provisioningUri: answer.provisioningUri };
  }

  /** Puts the pending authenticator in force; the recovery codes come back this once. */
  async confirmTotpEnrolment(code: string): Promise<string[]> {
    const body: MfaCode = { code };
    const answer = await send(
      this.http.post<MfaRecoveryCodes>('/api/auth/mfa/enrolment/confirm', body),
    );
    return [...answer.recoveryCodes];
  }

  /** A new app's secret, waiting beside the authenticator in force, which keeps working until it is confirmed. */
  async beginTotpReplacement(): Promise<TotpEnrolment> {
    const answer = await send(
      this.http.post<MfaEnrolment>('/api/auth/mfa/authenticator/replacement', {}),
    );
    return { secret: answer.secret, provisioningUri: answer.provisioningUri };
  }

  /** A code from the new app puts it in the old one's place; new recovery codes come back this once. */
  async confirmTotpReplacement(code: string): Promise<string[]> {
    const body: MfaCode = { code };
    const answer = await send(
      this.http.post<MfaRecoveryCodes>('/api/auth/mfa/authenticator/replacement/confirm', body),
    );
    return [...answer.recoveryCodes];
  }

  /** A new set of recovery codes, proven by a current authenticator code; every earlier code stops working. */
  async regenerateRecoveryCodes(code: string): Promise<string[]> {
    const body: MfaCode = { code };
    const answer = await send(
      this.http.post<MfaRecoveryCodes>('/api/auth/mfa/recovery-codes', body),
    );
    return [...answer.recoveryCodes];
  }

  /** Request options naming the account's passkeys, to replace the recovery codes against one. */
  async recoveryCodesPasskeyOptions(): Promise<PasskeyOptions> {
    return {
      ...(await send(
        this.http.post<PublicKeyCredentialOptionsJson>(
          '/api/auth/mfa/recovery-codes/passkey/options',
          {},
        ),
      )),
    };
  }

  /** A new set of recovery codes, proven by one of the account's passkeys; every earlier code stops working. */
  async regenerateRecoveryCodesWithPasskey(credential: PasskeyCredential): Promise<string[]> {
    const body: PasskeyAssertion = { credential };
    const answer = await send(
      this.http.post<MfaRecoveryCodes>('/api/auth/mfa/recovery-codes/passkey', body),
    );
    return [...answer.recoveryCodes];
  }

  /**
   * Replaces the password; the API then ends every session, this one included. `changed_before` when the session was
   * already ended by another new password, which stands: this one was kept nowhere. Rejects with the reason it was refused.
   */
  async changePassword(
    currentPassword: string,
    newPassword: string,
  ): Promise<'changed' | 'changed_before'> {
    const lost = this.lostPassword;
    this.lostPassword = null;
    try {
      await firstValueFrom(
        this.http.put<void>('/api/auth/password', { currentPassword, newPassword }),
      );
      return 'changed';
    } catch (error) {
      // The answer says that a new password ended the session, never which: only the same one sent again after its
      // answer was lost is known to be the one that did.
      if (sessionEndOf(error)?.done === 'password_changed')
        return newPassword === lost ? 'changed' : 'changed_before';
      // An API that broke after the change answers 500, and says no more than no answer whether it was made.
      if (isUnreachable(error) || (error instanceof HttpErrorResponse && error.status === 500))
        this.lostPassword = newPassword;
      throw refused(error);
    }
  }

  /**
   * Confirms who is at the screen with the account's password, and the authenticator code beside it where the step-up
   * asks one; rejects when either is not the account's.
   */
  async stepUpWithPassword(password: string, code: string | null): Promise<void> {
    const body: StepUpPassword = code === null ? { password } : { password, code };
    await send(this.http.post<void>('/api/auth/step-up', body));
  }

  /** Request options naming the account's passkeys, to confirm who is at the screen against one. */
  async stepUpPasskeyOptions(): Promise<PasskeyOptions> {
    return {
      ...(await send(
        this.http.post<PublicKeyCredentialOptionsJson>('/api/auth/step-up/passkey/options', {}),
      )),
    };
  }

  /** Confirms who is at the screen with one of the account's passkeys; rejects when it does not verify. */
  async stepUpWithPasskey(credential: PasskeyCredential): Promise<void> {
    const body: PasskeyAssertion = { credential };
    await send(this.http.post<void>('/api/auth/step-up/passkey', body));
  }

  /** Creation options for a new passkey; the API keeps them to verify the answer against, once. */
  async passkeyRegistrationOptions(): Promise<PasskeyOptions> {
    return {
      ...(await send(
        this.http.post<PublicKeyCredentialOptionsJson>('/api/auth/mfa/passkeys/options', {}),
      )),
    };
  }

  /** Registers what the browser created; recovery codes come back only when it is the account's first factor. */
  async registerPasskey(
    name: string,
    credential: PasskeyCredential,
  ): Promise<{ passkey: PasskeySummary; recoveryCodes: string[] }> {
    const body: PasskeyRegistration = { name, credential };
    const answer = await send(this.http.post<PasskeyRegistered>('/api/auth/mfa/passkeys', body));
    return { passkey: toPasskey(answer.passkey), recoveryCodes: [...answer.recoveryCodes] };
  }

  async listPasskeys(): Promise<PasskeySummary[]> {
    const answer = await send(this.http.get<PasskeyList>('/api/auth/mfa/passkeys'));
    return answer.passkeys.map(toPasskey);
  }

  async removePasskey(id: string): Promise<void> {
    await send(this.http.delete(`/api/auth/mfa/passkeys/${encodeURIComponent(id)}`));
  }

  /** Lets the account sign in with a passkey alone, or stops it; switching it on waits for a fresh proof. */
  async switchPasskeySignIn(enabled: boolean): Promise<void> {
    await send(this.http.put('/api/auth/mfa/passkey-sign-in', { enabled }));
  }

  /** Forgets the authenticator app; another may then be enrolled. */
  async removeAuthenticator(): Promise<void> {
    await send(this.http.delete('/api/auth/mfa/authenticator'));
  }

  /** Request options for the account whose password was just accepted. */
  async passkeyLoginOptions(): Promise<PasskeyOptions> {
    return {
      ...(await send(
        this.http.post<PublicKeyCredentialOptionsJson>('/api/auth/mfa/passkey-login/options', {}),
      )),
    };
  }

  /** The second half of a login, paid with a passkey instead of a code. */
  async finishPasskeyLogin(credential: PasskeyCredential): Promise<SignedInState> {
    const body: PasskeyAssertion = { credential };
    return toState(await send(this.http.post<Me>('/api/auth/mfa/passkey-login', body)));
  }

  /** Options naming no passkey, for the sign-in with a passkey alone; refused while the installation keeps it off. */
  async passkeySignInOptions(): Promise<PasskeyOptions> {
    return {
      ...(await send(
        this.http.post<PublicKeyCredentialOptionsJson>('/api/auth/passkey-sign-in/options', {}),
      )),
    };
  }

  /** A whole sign-in paid with a passkey alone, for an account whose owner let it. */
  async signInWithPasskeyAlone(credential: PasskeyCredential): Promise<SignedInState> {
    const body: PasskeyAssertion = { credential };
    return toState(await send(this.http.post<Me>('/api/auth/passkey-sign-in', body)));
  }

  /** Proves this sign-in for a company with the password, and the authenticator code where the company asks it. */
  async proveCompany(companyId: string, password: string, code: string | null): Promise<void> {
    const body: CompanyProofPassword = code === null ? { password } : { password, code };
    await send(this.http.post<void>(`/api/companies/${companyId}/proof`, body));
  }

  /** Request options naming the account's passkeys, to enter a company that takes one. */
  async companyProofPasskeyOptions(companyId: string): Promise<PasskeyOptions> {
    return {
      ...(await send(
        this.http.post<PublicKeyCredentialOptionsJson>(
          `/api/companies/${companyId}/proof/passkey/options`,
          {},
        ),
      )),
    };
  }

  /** Proves this sign-in for a company with one of the account's passkeys. */
  async proveCompanyWithPasskey(companyId: string, credential: PasskeyCredential): Promise<void> {
    const body: PasskeyAssertion = { credential };
    await send(this.http.post<void>(`/api/companies/${companyId}/proof/passkey`, body));
  }

  /** Holds the sign-in on this company's customer screen: until it is left, the API answers only the screen. */
  async lockCustomerScreen(companyId: string): Promise<void> {
    await send(this.http.post<void>(`/api/companies/${companyId}/customer-screen/lock`, null));
  }

  /** Lets go of the customer screen; rejects with step_up_required without a fresh proof of who is at it. */
  async leaveCustomerScreen(): Promise<void> {
    await send(this.http.delete<void>('/api/auth/customer-screen'));
  }

  async logout(): Promise<void> {
    await firstValueFrom(this.http.post('/api/auth/logout', null));
  }
}

async function send<T>(request: Observable<T>): Promise<T> {
  try {
    return await firstValueFrom(request);
  } catch (error) {
    throw refused(error);
  }
}

function refused(error: unknown): Error {
  return refusedFor(error, new AuthRefused(codeOf(error)));
}

function toState(me: Me): SignedInState {
  return {
    user: {
      id: me.user.id,
      email: me.user.email,
      displayName: me.user.displayName,
      locale: me.user.locale,
      isPlatformOperator: me.user.isPlatformOperator,
      demo: me.user.demo,
    },
    company:
      me.company === null
        ? null
        : {
            id: me.company.id,
            name: me.company.name,
            countryCode: me.company.countryCode,
            currency: me.company.currency,
            locale: me.company.locale,
            timezone: me.company.timezone,
            status: me.company.status,
            role: me.company.role,
            access: toAccess(me.company.access),
            subscription: toSubscription(me.company.subscription),
            logoVersion: me.company.logoVersion ?? null,
            refused: me.company.refused,
            suspensionReason: me.company.suspensionReason ?? null,
            recordsUndoableSeconds: me.company.recordsUndoableSeconds,
            eInvoicingFormats: me.company.eInvoicingFormats,
            closing:
              me.company.closing === null
                ? null
                : {
                    retainUntil: me.company.closing.retainUntil,
                    reopenUntil: me.company.closing.reopenUntil,
                  },
          },
    permissions: [...me.permissions],
    modules: [...me.modules],
    plannedModules: me.plannedModules.map((module) => ({
      key: module.key,
      planned: module.planned,
    })),
    customerScreenCompanyId: me.customerScreenCompanyId,
    phonesOutsideRanges: me.phonesOutsideRanges,
    supportAccessUntil: me.supportAccessUntil,
    supportAccessReason: me.supportAccessReason,
    companyProof:
      me.companyProof === null || me.companyProof === undefined
        ? null
        : {
            passkey: me.companyProof.passkey,
            code: me.companyProof.code,
            password: me.companyProof.password,
          },
    stepUpProof: {
      passkey: me.stepUpProof.passkey,
      code: me.stepUpProof.code,
      password: me.stepUpProof.password,
    },
    phoneAddress: me.phoneAddress,
    support: {
      phone: me.support.phone,
      whatsapp: me.support.whatsapp,
      email: me.support.email,
    },
    mfa: {
      enrolled: me.mfa.enrolled,
      required: me.mfa.required,
      totp: me.mfa.totp,
      passkeys: me.mfa.passkeys,
      recoveryCodes: me.mfa.recoveryCodes,
      passkeySignIn: me.mfa.passkeySignIn,
      passkeySignInAllowed: me.mfa.passkeySignInAllowed,
      passkeysHere: me.mfa.passkeysHere,
      passkeysGone: me.mfa.passkeysGone,
    },
  };
}

function toPasskey(passkey: Passkey): PasskeySummary {
  return {
    id: passkey.id,
    name: passkey.name,
    createdAt: passkey.createdAt,
    lastUsedAt: passkey.lastUsedAt,
    discoverable: passkey.discoverable,
    elsewhere: passkey.elsewhere,
    address: passkey.address,
  };
}

/**
 * Why the API refused, as the auth screens name it: the code of a refused act or session state, or the reason of a
 * value sent refused on its field (a code typed to confirm an authenticator, a new password).
 */
function codeOf(error: unknown): LoginError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse)) return failureOf(error);
  // The API's own 503 names its refusal (`demo_busy`); a gateway answering for a restarting API names nothing.
  const body = error.error as { error?: unknown } | null;
  const named = body?.error ?? refusalsIn(body)[0]?.reason ?? null;
  if (typeof named === 'string') {
    return LOGIN_ERRORS.find((known) => known === named) ?? { unknown: named };
  }
  return isUnreachable(error) ? 'network' : unnamedRefusal(error, 'invalid_credentials');
}

/** An access the API does not name is read as full: the API enforces it whatever the SPA believes. */
function toAccess(access: string | undefined): CompanyAccess {
  return ACCESSES.find((known) => known === access) ?? 'full';
}

function toSubscription(raw: MeSubscription | null | undefined): CompanySubscription | null {
  if (raw === null || raw === undefined) return null;
  return {
    stage: STAGES.find((known) => known === raw.stage) ?? 'unpaid',
    coveredUntil: raw.coveredUntil,
    graceEndsAt: raw.graceEndsAt,
    daysLeft: raw.daysLeft,
  };
}
