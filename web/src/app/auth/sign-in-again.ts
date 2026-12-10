// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { CompanyApi } from '../company/company-api';
import type { StepUpOutcome } from '../shared/step-up/step-up-proof';
import { AuthApi } from './auth-api';
import { AuthFacade, codeOf, fromBrowser } from './auth-facade';
import type { SignedInState } from './auth-types';
import { PasskeyClient } from './passkey-client';

/** The session a page was opened in, which lapsed while something on it was unsaved. */
export interface LapsedSession {
  readonly userId: string;
  readonly email: string;
  readonly companyId: string | null;
}

/** How a sign-in made over the page ended, once it holds. */
export type AgainEnd =
  /** the same person, in the page's company: the page carries on with what is typed */
  | 'resumed'
  /** signed in, but as someone else, or where the page's company could not be opened again: the page is not theirs */
  | 'moved'
  /** the account cannot sign in here as things stand (locked, deactivated, a factor to set up): the sign-in page says why */
  | 'elsewhere';

/**
 * Signs the person in again over the page their session lapsed on, so what they typed is kept and saved rather than
 * lost to the sign-in page. Only the same account in the same company resumes the page: the new session is checked
 * before it is held, since a passkey sign-in can bring anyone's account. Provided by the dialog that asks it, so what it
 * remembers (the lapsed session, a second factor owed) goes with that question.
 */
@Injectable()
export class SignInAgain {
  private readonly api = inject(AuthApi);
  private readonly companies = inject(CompanyApi);
  private readonly auth = inject(AuthFacade);
  private readonly passkeys = inject(PasskeyClient);
  private lapsed: LapsedSession | null = null;
  /** The password was right and the account owes its second factor: its code or a passkey completes this sign-in. */
  private owed = false;

  begin(lapsed: LapsedSession): void {
    this.lapsed = lapsed;
    this.owed = false;
  }

  async withPassword(password: string, code: string | null): Promise<StepUpOutcome | AgainEnd> {
    try {
      const answer = await this.api.login({ email: this.started().email, password });
      if (answer !== 'second_factor') return await this.resume(answer);
      this.owed = true;
      if (code === null) return 'code_owed';
      return await this.resume(await this.api.verifySecondFactor(code));
    } catch (error) {
      return refusal(error);
    }
  }

  /** The account's passkey: the second factor a right password left owed, or the sign-in by itself. */
  async withPasskey(): Promise<StepUpOutcome | AgainEnd> {
    try {
      if (this.owed) {
        const options = await this.api.passkeyLoginOptions();
        const credential = await fromBrowser(() => this.passkeys.get(options));
        return await this.resume(await this.api.finishPasskeyLogin(credential));
      }
      const options = await this.api.passkeySignInOptions();
      const credential = await fromBrowser(() => this.passkeys.get(options));
      return await this.resume(await this.api.signInWithPasskeyAlone(credential));
    } catch (error) {
      return refusal(error);
    }
  }

  private async resume(signedIn: SignedInState): Promise<AgainEnd> {
    const lapsed = this.started();
    if (signedIn.user.id !== lapsed.userId) {
      this.auth.signedInAgain(signedIn);
      return 'moved';
    }
    let state = signedIn;
    if (lapsed.companyId !== null && state.company?.id !== lapsed.companyId) {
      // A sign-in opens the company pinned or last used, which another tab may have moved: the page's is asked back.
      try {
        await this.companies.switchTo(lapsed.companyId);
        state = await this.api.me();
      } catch {
        // failure-kept: the session holds; the page is said not to be theirs, and the home opens in the company it has.
        this.auth.signedInAgain(signedIn);
        return 'moved';
      }
    }
    this.auth.signedInAgain(state);
    return (state.company?.id ?? null) === lapsed.companyId ? 'resumed' : 'moved';
  }

  private started(): LapsedSession {
    if (this.lapsed === null)
      throw new Error('SignInAgain.begin() names the lapsed session first.');
    return this.lapsed;
  }
}

/**
 * What the proof form says of a refusal, as a step-up's; a refusal no second try here can answer (a locked or
 * deactivated account, a second factor to set up, an operator outside) is the sign-in page's to explain.
 */
function refusal(error: unknown): StepUpOutcome | AgainEnd {
  const code = codeOf(error);
  if (typeof code !== 'string') return code;
  switch (code) {
    case 'invalid_credentials':
      return 'refused';
    case 'invalid_code':
      return 'code_refused';
    case 'too_many_attempts':
      return 'too_many';
    case 'passkey_required':
      return 'passkey_required';
    case 'invalid_passkey':
    case 'passkey_not_found':
    case 'passkey_cancelled':
    case 'passkey_not_here':
      return 'no_passkey';
    case 'network':
      return 'network';
    default:
      return 'elsewhere';
  }
}
