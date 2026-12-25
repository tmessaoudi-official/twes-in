// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { CompanyApi } from '../company/company-api';
import { AuthApi, AuthRefused } from './auth-api';
import { AuthFacade } from './auth-facade';
import type { SignedInState } from './auth-types';
import { PasskeyClient } from './passkey-client';
import { SignInAgain } from './sign-in-again';

const lapsed = { userId: 'u1', email: 'owner@example.test', companyId: 'c1' };

function stateOf(userId: string, companyId: string | null): SignedInState {
  return {
    user: {
      id: userId,
      email: 'owner@example.test',
      displayName: 'Owner',
      locale: 'fr',
      isPlatformOperator: false,
      demo: false,
    },
    company:
      companyId === null
        ? null
        : {
            id: companyId,
            name: 'Demo',
            countryCode: 'TN',
            currency: 'TND',
            locale: 'fr',
            timezone: 'Africa/Tunis',
            status: 'active',
            role: 'owner',
            access: 'full',
            subscription: null,
          },
    permissions: ['*'],
    modules: [],
    mfa: {
      enrolled: true,
      required: false,
      totp: true,
      passkeys: 0,
      recoveryCodes: 10,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    },
  };
}

describe('SignInAgain', () => {
  const api = {
    me: vi.fn(),
    login: vi.fn(),
    verifySecondFactor: vi.fn(),
    passkeyLoginOptions: vi.fn(),
    finishPasskeyLogin: vi.fn(),
    passkeySignInOptions: vi.fn(),
    signInWithPasskeyAlone: vi.fn(),
  };
  const companies = { switchTo: vi.fn() };
  const auth = { signedInAgain: vi.fn() };
  const passkeys = { get: vi.fn() };

  function again(): SignInAgain {
    vi.clearAllMocks();
    TestBed.configureTestingModule({
      providers: [
        SignInAgain,
        { provide: AuthApi, useValue: api },
        { provide: CompanyApi, useValue: companies },
        { provide: AuthFacade, useValue: auth },
        { provide: PasskeyClient, useValue: passkeys },
      ],
    });
    const service = TestBed.inject(SignInAgain);
    service.begin(lapsed);
    return service;
  }

  it('signs the same person in again, as the page was, and carries on', async () => {
    const service = again();
    const state = stateOf('u1', 'c1');
    api.login.mockResolvedValue(state);

    await expect(service.withPassword('secret', null)).resolves.toBe('resumed');

    expect(api.login).toHaveBeenCalledWith({ email: 'owner@example.test', password: 'secret' });
    expect(auth.signedInAgain).toHaveBeenCalledWith(state);
  });

  it('opens the page’s company again when the sign-in opened another', async () => {
    const service = again();
    api.login.mockResolvedValue(stateOf('u1', 'c2'));
    companies.switchTo.mockResolvedValue({});
    const back = stateOf('u1', 'c1');
    api.me.mockResolvedValue(back);

    await expect(service.withPassword('secret', null)).resolves.toBe('resumed');

    expect(companies.switchTo).toHaveBeenCalledWith('c1');
    expect(auth.signedInAgain).toHaveBeenCalledWith(back);
  });

  it('says the page is not theirs when the page’s company cannot be opened again', async () => {
    const service = again();
    const elsewhere = stateOf('u1', 'c2');
    api.login.mockResolvedValue(elsewhere);
    companies.switchTo.mockRejectedValue(new Error('gone'));

    await expect(service.withPassword('secret', null)).resolves.toBe('moved');

    expect(auth.signedInAgain).toHaveBeenCalledWith(elsewhere);
  });

  it('says the page is not theirs when another person signed in', async () => {
    const service = again();
    const other = stateOf('u2', 'c1');
    passkeys.get.mockResolvedValue({ id: 'k' });
    api.passkeySignInOptions.mockResolvedValue({});
    api.signInWithPasskeyAlone.mockResolvedValue(other);

    await expect(service.withPasskey()).resolves.toBe('moved');

    expect(auth.signedInAgain).toHaveBeenCalledWith(other);
    expect(companies.switchTo).not.toHaveBeenCalled();
  });

  it('asks the second factor when the password was right and one is owed, then completes with it', async () => {
    const service = again();
    api.login.mockResolvedValue('second_factor');

    await expect(service.withPassword('secret', null)).resolves.toBe('code_owed');
    expect(auth.signedInAgain).not.toHaveBeenCalled();

    api.verifySecondFactor.mockResolvedValue(stateOf('u1', 'c1'));
    await expect(service.withPassword('secret', '123456')).resolves.toBe('resumed');
    expect(api.verifySecondFactor).toHaveBeenCalledWith('123456');
  });

  it('completes an owed second factor with a passkey of the account', async () => {
    const service = again();
    api.login.mockResolvedValue('second_factor');
    await service.withPassword('secret', null);
    api.passkeyLoginOptions.mockResolvedValue({});
    passkeys.get.mockResolvedValue({ id: 'k' });
    api.finishPasskeyLogin.mockResolvedValue(stateOf('u1', 'c1'));

    await expect(service.withPasskey()).resolves.toBe('resumed');

    expect(api.signInWithPasskeyAlone).not.toHaveBeenCalled();
  });

  it.each([
    ['invalid_credentials', 'refused'],
    ['invalid_code', 'code_refused'],
    ['too_many_attempts', 'too_many'],
    ['passkey_required', 'passkey_required'],
    ['invalid_passkey', 'no_passkey'],
    ['passkey_cancelled', 'no_passkey'],
    ['network', 'network'],
    ['account_locked', 'elsewhere'],
    ['account_disabled', 'elsewhere'],
    ['mfa_enrolment_required', 'elsewhere'],
    ['operator_outside', 'elsewhere'],
  ] as const)('says %s as %s', async (code, outcome) => {
    const service = again();
    api.login.mockRejectedValue(new AuthRefused(code));

    await expect(service.withPassword('secret', null)).resolves.toBe(outcome);

    expect(auth.signedInAgain).not.toHaveBeenCalled();
  });

  it('says an answer it has no words for by its code, never as a wrong password', async () => {
    const service = again();
    const unknown = { unknown: 'something_new' };
    api.login.mockRejectedValue(new AuthRefused(unknown));

    await expect(service.withPassword('secret', null)).resolves.toEqual(unknown);
  });

  it('keeps the page when a refusal is not one the sign-in page would explain better, saying its code', async () => {
    const service = again();
    api.login.mockRejectedValue(new AuthRefused('csrf_token_invalid'));

    await expect(service.withPassword('secret', null)).resolves.toEqual({
      unknown: 'csrf_token_invalid',
    });
  });

  it('keeps the page where the installation takes no passkey alone, the password still to be tried', async () => {
    const service = again();
    api.passkeySignInOptions.mockRejectedValue(new AuthRefused('passkey_sign_in_off'));

    await expect(service.withPasskey()).resolves.toBe('no_passkey');
  });

  it('starts the sign-in over with the password given, once the half of it kept for a passkey has lapsed', async () => {
    const service = again();
    api.login.mockResolvedValue('second_factor');
    await service.withPassword('secret', null);
    api.passkeyLoginOptions
      .mockRejectedValueOnce(new AuthRefused('mfa_not_pending'))
      .mockResolvedValue({});
    passkeys.get.mockResolvedValue({ id: 'k' });
    api.finishPasskeyLogin.mockResolvedValue(stateOf('u1', 'c1'));

    await expect(service.withPasskey()).resolves.toBe('resumed');

    expect(api.login).toHaveBeenCalledTimes(2);
    expect(api.login).toHaveBeenLastCalledWith({
      email: 'owner@example.test',
      password: 'secret',
    });
  });

  it('keeps the page when the half sign-in lapsed while the browser asked for the passkey', async () => {
    const service = again();
    api.login.mockResolvedValue('second_factor');
    await service.withPassword('secret', null);
    api.passkeyLoginOptions.mockReset().mockResolvedValue({});
    passkeys.get.mockResolvedValue({ id: 'k' });
    api.finishPasskeyLogin.mockRejectedValue(new AuthRefused('mfa_not_pending'));

    await expect(service.withPasskey()).resolves.toBe('no_passkey');
  });
});
