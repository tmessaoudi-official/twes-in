// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { type Observable, of, Subject } from 'rxjs';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { RequestActivity } from '../shared/feedback/request-activity';
import { sessionSignal } from '../shared/session/session-data';
import { refusedByTheDemo } from '../shared/testing/said-answers';
import { AuthApi, AuthRefused } from './auth-api';
import { AuthFacade } from './auth-facade';
import { PasskeyClient } from './passkey-client';
import type { SignedInState } from './auth-types';

const owner: SignedInState = {
  user: {
    id: '1',
    email: 'owner@example.test',
    displayName: 'Owner',
    locale: 'fr',
    isPlatformOperator: false,
    demo: false,
  },
  company: {
    id: 'c1',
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
  modules: ['customers'],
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

describe('AuthFacade', () => {
  const api = {
    me: vi.fn(),
    login: vi.fn(),
    logout: vi.fn(),
    verifySecondFactor: vi.fn(),
    beginTotpEnrolment: vi.fn(),
    confirmTotpEnrolment: vi.fn(),
    beginTotpReplacement: vi.fn(),
    confirmTotpReplacement: vi.fn(),
    regenerateRecoveryCodes: vi.fn(),
    recoveryCodesPasskeyOptions: vi.fn(),
    regenerateRecoveryCodesWithPasskey: vi.fn(),
    stepUpWithPassword: vi.fn(),
    changePassword: vi.fn(),
    stepUpPasskeyOptions: vi.fn(),
    stepUpWithPasskey: vi.fn(),
    proveCompany: vi.fn(),
    companyProofPasskeyOptions: vi.fn(),
    proveCompanyWithPasskey: vi.fn(),
    passkeyRegistrationOptions: vi.fn(),
    registerPasskey: vi.fn(),
    listPasskeys: vi.fn(),
    removePasskey: vi.fn(),
    removeAuthenticator: vi.fn(),
    switchPasskeySignIn: vi.fn(),
    passkeyLoginOptions: vi.fn(),
    finishPasskeyLogin: vi.fn(),
    lockCustomerScreen: vi.fn(),
    leaveCustomerScreen: vi.fn(),
  };
  const client = { supported: vi.fn(), create: vi.fn(), get: vi.fn() };
  const unsaved = {
    confirmLeaveBeforeNavigating: vi.fn(),
    count: signal(0),
    confirmLeave: vi.fn((): Observable<boolean> => of(true)),
  };
  const activity = { sessionEnded: vi.fn() };
  let facade: AuthFacade;

  beforeEach(() => {
    [...Object.values(api), ...Object.values(client)].forEach((fn) => fn.mockReset());
    unsaved.confirmLeaveBeforeNavigating.mockReset().mockReturnValue(of(true));
    unsaved.count.set(0);
    unsaved.confirmLeave.mockReset().mockReturnValue(of(true));
    TestBed.configureTestingModule({
      providers: [
        { provide: AuthApi, useValue: api },
        { provide: PasskeyClient, useValue: client },
        { provide: UnsavedChanges, useValue: unsaved },
        { provide: RequestActivity, useValue: activity },
      ],
    });
    activity.sessionEnded.mockReset();
    facade = TestBed.inject(AuthFacade);
  });

  // Told that a session of the person ended somewhere: this tab asks whether its own still stands. One ended here goes
  // to the sign-in page at once, as one that expired does; one still standing carries on, and a network failure says
  // nothing either way.
  it('sends the person to sign in when their session was ended elsewhere, and only then', async () => {
    api.me.mockResolvedValue(owner);
    await facade.load();

    await facade.checkSession();
    expect(activity.sessionEnded).not.toHaveBeenCalled();
    expect(facade.status()).toBe('authenticated');

    api.me.mockRejectedValue(new AuthRefused('network'));
    await facade.checkSession();
    expect(activity.sessionEnded).not.toHaveBeenCalled();

    api.me.mockRejectedValue(new AuthRefused('authentication_required'));
    await facade.checkSession();
    expect(activity.sessionEnded).toHaveBeenCalledOnce();
  });

  it('starts unknown, and load() resolves to authenticated when the API knows the session', async () => {
    expect(facade.status()).toBe('unknown');
    api.me.mockResolvedValue(owner);
    expect(await facade.load()).toEqual(owner);
    expect(facade.status()).toBe('authenticated');
    expect(facade.me()?.company?.name).toBe('Demo');
  });

  describe('what the session kept', () => {
    // A value kept the way every root facade keeps one, read back after each change of session.
    const kept = () =>
      TestBed.runInInjectionContext(() => {
        const rows = sessionSignal<readonly string[]>([]);
        const companies = sessionSignal<readonly string[]>([], 'person');
        rows.set(['an invoice of Demo']);
        companies.set(['Demo', 'Autre']);
        return { rows, companies };
      });

    it('is forgotten when the person signs out', async () => {
      api.me.mockResolvedValue(owner);
      await facade.load();
      const { rows, companies } = kept();
      api.logout.mockResolvedValue(undefined);

      await facade.logout();

      expect(rows()).toEqual([]);
      expect(companies()).toEqual([]);
    });

    it('is forgotten when the API says the session ended', async () => {
      api.me.mockResolvedValue(owner);
      await facade.load();
      const { rows } = kept();

      facade.sessionEnded();

      expect(rows()).toEqual([]);
    });

    it('loses only the company’s part when the session moves to another company', async () => {
      api.me.mockResolvedValueOnce(owner);
      await facade.load();
      const { rows, companies } = kept();
      api.me.mockResolvedValueOnce({ ...owner, company: { ...owner.company!, id: 'c2' } });

      await facade.load();

      expect(rows()).toEqual([]);
      expect(companies()).toEqual(['Demo', 'Autre']);
    });

    it('stays when the session is read again unchanged', async () => {
      api.me.mockResolvedValue(owner);
      await facade.load();
      const { rows } = kept();

      await facade.refresh();

      expect(rows()).toEqual(['an invoice of Demo']);
    });

    it('stays when a sign-in is refused while nobody was signed in, so the sign-in page keeps what it read', async () => {
      api.me.mockRejectedValue(new AuthRefused('authentication_required'));
      await facade.load();
      const { rows } = kept();
      api.login.mockRejectedValue(new AuthRefused('invalid_credentials'));

      await facade.login({ email: 'someone@example.test', password: 'wrong' });

      expect(rows()).toEqual(['an invoice of Demo']);
    });
  });

  it('load() resolves to anonymous when the API refuses', async () => {
    api.me.mockRejectedValue(new AuthRefused('authentication_required'));
    expect(await facade.load()).toBeNull();
    expect(facade.status()).toBe('anonymous');
    expect(facade.isAuthenticated()).toBe(false);
  });

  it('refresh() takes what another person changed about this session, and keeps the session when the API cannot answer', async () => {
    api.me.mockResolvedValueOnce(owner);
    await facade.load();

    api.me.mockResolvedValueOnce({ ...owner, modules: ['customers', 'invoices'] });
    await facade.refresh();
    expect(facade.me()?.modules).toEqual(['customers', 'invoices']);

    api.me.mockRejectedValueOnce(new Error('offline'));
    await facade.refresh();
    expect(facade.isAuthenticated()).toBe(true);
    expect(facade.me()?.modules).toEqual(['customers', 'invoices']);
  });

  // A re-read on focus (the file picker closing) that brings back the same session must not wake every page reading it:
  // the import page cleared the file just chosen when its company read as changed.
  it('refresh() keeps what did not change as the same objects, so nothing reading them hears a change', async () => {
    api.me.mockResolvedValueOnce(owner);
    await facade.load();
    const company = computed(() => facade.me()?.company ?? null);
    const before = { me: facade.me(), company: company() };

    api.me.mockResolvedValueOnce(structuredClone(owner));
    await facade.refresh();
    expect(facade.me()).toBe(before.me);
    expect(company()).toBe(before.company);

    api.me.mockResolvedValueOnce({ ...structuredClone(owner), modules: ['customers', 'invoices'] });
    await facade.refresh();
    expect(facade.me()).not.toBe(before.me);
    expect(facade.me()?.modules).toEqual(['customers', 'invoices']);
    expect(company()).toBe(before.company);
  });

  it('refresh() hands a company that changed as a new object', async () => {
    api.me.mockResolvedValueOnce(owner);
    await facade.load();
    const before = facade.me()?.company;

    const changed = structuredClone(owner);
    api.me.mockResolvedValueOnce({
      ...changed,
      company: { ...changed.company, name: 'Demo renamed' },
    });
    await facade.refresh();
    expect(facade.me()?.company).not.toBe(before);
    expect(facade.me()?.company?.name).toBe('Demo renamed');
  });

  it('login() keeps the signed-in state, or reports the API error code', async () => {
    api.login.mockResolvedValue(owner);
    expect(await facade.login({ email: 'owner@example.test', password: 'pw' })).toEqual({
      status: 'signed_in',
      state: owner,
    });
    expect(facade.isAuthenticated()).toBe(true);

    api.login.mockRejectedValue(new AuthRefused('account_disabled'));
    expect(await facade.login({ email: 'owner@example.test', password: 'wrong' })).toEqual({
      status: 'refused',
      error: 'account_disabled',
    });
    expect(facade.status()).toBe('anonymous');
  });

  it('login() reports a second factor owed without signing in, and the code then signs in', async () => {
    api.login.mockResolvedValue('second_factor');
    expect(await facade.login({ email: 'owner@example.test', password: 'pw' })).toEqual({
      status: 'second_factor',
    });
    expect(facade.isAuthenticated()).toBe(false);

    api.verifySecondFactor.mockRejectedValue(new AuthRefused('invalid_code'));
    expect(await facade.verifySecondFactor('000000')).toEqual({
      status: 'refused',
      error: 'invalid_code',
    });
    expect(facade.isAuthenticated()).toBe(false);

    api.verifySecondFactor.mockResolvedValue(owner);
    expect(await facade.verifySecondFactor('123456')).toEqual({
      status: 'signed_in',
      state: owner,
    });
    expect(facade.isAuthenticated()).toBe(true);
  });

  it('companyClosed() holds only for a member whose working company is not active', async () => {
    const pending = { ...owner, company: { ...owner.company!, status: 'pending' } };
    const operator = { ...pending, user: { ...owner.user, isPlatformOperator: true } };
    const cases: [SignedInState, boolean][] = [
      [owner, false],
      [pending, true],
      [{ ...owner, company: { ...owner.company!, status: 'suspended' } }, true],
      [operator, false],
      [{ ...owner, company: null }, false],
      // A locked company is as closed to its members as a suspended one; read-only is not closed.
      [{ ...owner, company: { ...owner.company!, access: 'locked' as const } }, true],
      [{ ...owner, company: { ...owner.company!, access: 'read_only' as const } }, false],
      // Closed down by its owner, it is still read, in the shell: kept, not shut.
      [{ ...owner, company: { ...owner.company!, status: 'closed' } }, false],
    ];
    for (const [state, closed] of cases) {
      api.me.mockResolvedValue(state);
      await facade.load();
      expect(facade.companyClosed()).toBe(closed);
      expect(facade.companyClosedDown()).toBe(state.company?.status === 'closed');
    }
  });

  it('needsEnrolment() holds only for an account required to enrol that has not', async () => {
    expect(facade.needsEnrolment()).toBe(false);
    api.me.mockResolvedValue({
      ...owner,
      mfa: {
        enrolled: false,
        required: true,
        totp: false,
        passkeys: 0,
        recoveryCodes: 0,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 0,
        passkeysGone: 0,
      },
    });
    await facade.load();
    expect(facade.needsEnrolment()).toBe(true);

    api.me.mockResolvedValue({
      ...owner,
      mfa: {
        enrolled: false,
        required: false,
        totp: false,
        passkeys: 0,
        recoveryCodes: 0,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 0,
        passkeysGone: 0,
      },
    });
    await facade.load();
    expect(facade.needsEnrolment()).toBe(false);
  });

  it('confirming an enrolment hands back the recovery codes and marks the account enrolled', async () => {
    api.me.mockResolvedValue({
      ...owner,
      mfa: {
        enrolled: false,
        required: true,
        totp: false,
        passkeys: 0,
        recoveryCodes: 0,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 0,
        passkeysGone: 0,
      },
    });
    await facade.load();
    // The session read again after the change has not answered yet: what shows meanwhile is the patch.
    api.me.mockReturnValue(new Promise(() => undefined));
    const enrolment = { secret: 'JBSWY3DPEHPK3PXP', provisioningUri: 'otpauth://totp/x' };
    api.beginTotpEnrolment.mockResolvedValue(enrolment);
    expect(await facade.beginTotpEnrolment()).toEqual({ ok: true, enrolment });

    api.confirmTotpEnrolment.mockRejectedValue(new AuthRefused('invalid_code'));
    expect(await facade.confirmTotpEnrolment('000000')).toEqual({
      ok: false,
      error: 'invalid_code',
    });
    expect(facade.needsEnrolment()).toBe(true);

    api.confirmTotpEnrolment.mockResolvedValue(['aaaa-bbbb']);
    expect(await facade.confirmTotpEnrolment('123456')).toEqual({
      ok: true,
      recoveryCodes: ['aaaa-bbbb'],
    });
    expect(facade.me()?.mfa.enrolled).toBe(true);
    expect(facade.me()?.mfa.recoveryCodes).toBe(1);
    expect(facade.needsEnrolment()).toBe(false);
  });

  it('replacing the authenticator hands the new secret, then the new codes counted, or the refusal', async () => {
    api.beginTotpReplacement.mockResolvedValue({ secret: 'KRSX', provisioningUri: 'otpauth://x' });
    expect(await facade.beginTotpReplacement()).toEqual({
      ok: true,
      enrolment: { secret: 'KRSX', provisioningUri: 'otpauth://x' },
    });
    api.beginTotpReplacement.mockRejectedValue(new AuthRefused('step_up_required'));
    expect(await facade.beginTotpReplacement()).toEqual({ ok: false, error: 'step_up_required' });

    api.confirmTotpReplacement.mockResolvedValue(['eeeee-fffff', 'ggggg-hhhhh']);
    expect(await facade.confirmTotpReplacement('123456')).toEqual({
      ok: true,
      recoveryCodes: ['eeeee-fffff', 'ggggg-hhhhh'],
    });
    api.confirmTotpReplacement.mockRejectedValue(new AuthRefused('invalid_code'));
    expect(await facade.confirmTotpReplacement('000000')).toEqual({
      ok: false,
      error: 'invalid_code',
    });
  });

  it('regenerating the recovery codes hands the new set back, or the refusal', async () => {
    api.regenerateRecoveryCodes.mockResolvedValue(['eeeee-fffff']);
    expect(await facade.regenerateRecoveryCodes('123456')).toEqual({
      ok: true,
      recoveryCodes: ['eeeee-fffff'],
    });

    api.regenerateRecoveryCodes.mockRejectedValue(new AuthRefused('invalid_code'));
    expect(await facade.regenerateRecoveryCodes('000000')).toEqual({
      ok: false,
      error: 'invalid_code',
    });
  });

  // The lock-out warning reads the count from the session: a new set is counted at once, without another round trip.
  it('counts the codes each new set leaves, by an authenticator code or by a passkey', async () => {
    api.me.mockResolvedValue({
      ...owner,
      mfa: {
        enrolled: true,
        required: false,
        totp: true,
        passkeys: 1,
        recoveryCodes: 2,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 1,
        passkeysGone: 0,
      },
    });
    await facade.load();

    api.regenerateRecoveryCodes.mockResolvedValue(['a', 'b', 'c', 'd']);
    await facade.regenerateRecoveryCodes('123456');
    expect(facade.me()?.mfa.recoveryCodes).toBe(4);

    api.recoveryCodesPasskeyOptions.mockResolvedValue({ challenge: 'rst' });
    client.get.mockResolvedValue({ id: 'cred' });
    api.regenerateRecoveryCodesWithPasskey.mockResolvedValue(['e', 'f', 'g']);
    await facade.regenerateRecoveryCodesWithPasskey();
    expect(facade.me()?.mfa.recoveryCodes).toBe(3);

    api.regenerateRecoveryCodes.mockRejectedValue(new AuthRefused('invalid_code'));
    await facade.regenerateRecoveryCodes('000000');
    expect(facade.me()?.mfa.recoveryCodes).toBe(3);

    // A new app brings its own set, counted the same way.
    api.confirmTotpReplacement.mockResolvedValue(['h', 'i', 'j', 'k', 'l']);
    await facade.confirmTotpReplacement('123456');
    expect(facade.me()?.mfa.recoveryCodes).toBe(5);
  });

  it('replaces the recovery codes against a passkey the browser produces, or says why not', async () => {
    api.recoveryCodesPasskeyOptions.mockResolvedValue({ challenge: 'rst' });
    client.get.mockRejectedValueOnce(new DOMException('Not allowed.', 'NotAllowedError'));
    expect(await facade.regenerateRecoveryCodesWithPasskey()).toEqual({
      ok: false,
      error: 'passkey_cancelled',
    });
    expect(api.regenerateRecoveryCodesWithPasskey).not.toHaveBeenCalled();

    client.get.mockResolvedValue({ id: 'cred' });
    api.regenerateRecoveryCodesWithPasskey.mockResolvedValue(['eeeee-fffff']);
    expect(await facade.regenerateRecoveryCodesWithPasskey()).toEqual({
      ok: true,
      recoveryCodes: ['eeeee-fffff'],
    });
    expect(client.get).toHaveBeenCalledWith({ challenge: 'rst' });
    expect(api.regenerateRecoveryCodesWithPasskey).toHaveBeenCalledWith({ id: 'cred' });
  });

  it('forgets the session once the password is changed, which ended it, and says why a change was refused', async () => {
    for (const came of ['changed', 'changed_before'] as const) {
      api.me.mockResolvedValue(owner);
      await facade.load();
      api.changePassword.mockResolvedValueOnce(came);
      expect(await facade.changePassword('ancien', 'nouveau-long-mot')).toBe(came);
      expect(api.changePassword).toHaveBeenCalledWith('ancien', 'nouveau-long-mot');
      expect(facade.me()).toBeNull();
    }

    for (const code of [
      'current_password',
      'too_short',
      'too_long',
      'unchanged',
      'breached',
    ] as const) {
      api.changePassword.mockRejectedValueOnce(new AuthRefused(code));
      expect(await facade.changePassword('a', 'b')).toBe(code);
    }
    api.changePassword.mockRejectedValueOnce(new AuthRefused('too_many_attempts'));
    expect(await facade.changePassword('a', 'b')).toBe('too_many');
    api.changePassword.mockRejectedValueOnce(new AuthRefused('network'));
    expect(await facade.changePassword('a', 'b')).toBe('network');
  });

  // An answer the screen has no words for (a 500, a code added later) is said by its code, never as « refusé ».
  it('keeps the code of a password change answered by something it has no words for', async () => {
    api.changePassword.mockRejectedValueOnce(new AuthRefused({ unknown: '500' }));
    expect(await facade.changePassword('a', 'b')).toEqual({ unknown: '500' });
    api.changePassword.mockRejectedValueOnce(new AuthRefused('invalid_credentials'));
    expect(await facade.changePassword('a', 'b')).toBe('refused');
  });

  it('leaves a refusal the demo interceptor has already said unworded, so no screen says it again', async () => {
    api.changePassword.mockRejectedValueOnce(refusedByTheDemo(new AuthRefused('network')));
    expect(await facade.changePassword('a', 'b')).toBeNull();
    api.beginTotpEnrolment.mockRejectedValueOnce(refusedByTheDemo(new AuthRefused('network')));
    expect(await facade.beginTotpEnrolment()).toEqual({ ok: false, error: null });

    api.beginTotpEnrolment.mockRejectedValueOnce(new AuthRefused('network'));
    expect(await facade.beginTotpEnrolment()).toEqual({ ok: false, error: 'network' });
  });

  it('holds the sign-in on the customer screen and lets go of it, reading the sign-in again each time', async () => {
    api.lockCustomerScreen.mockResolvedValueOnce(undefined);
    api.me.mockResolvedValueOnce({ ...owner, customerScreenCompanyId: 'c1' });
    expect(await facade.hold('c1')).toBe(true);
    expect(api.lockCustomerScreen).toHaveBeenCalledWith('c1');
    expect(facade.me()?.customerScreenCompanyId).toBe('c1');

    api.leaveCustomerScreen.mockRejectedValueOnce(new AuthRefused('step_up_required'));
    expect(await facade.release()).toBe(false);
    expect(facade.me()?.customerScreenCompanyId).toBe('c1');

    // A refusal an interceptor said already is told apart, so the screen does not say it twice.
    api.leaveCustomerScreen.mockRejectedValueOnce(refusedByTheDemo(new AuthRefused('network')));
    expect(await facade.release()).toBeNull();
    expect(facade.me()?.customerScreenCompanyId).toBe('c1');

    api.leaveCustomerScreen.mockResolvedValueOnce(undefined);
    api.me.mockResolvedValueOnce({ ...owner, customerScreenCompanyId: null });
    expect(await facade.release()).toBe(true);
    expect(facade.me()?.customerScreenCompanyId).toBeNull();

    api.lockCustomerScreen.mockRejectedValueOnce(new AuthRefused('network'));
    expect(await facade.hold('c1')).toBe(false);
    api.lockCustomerScreen.mockRejectedValueOnce(refusedByTheDemo(new AuthRefused('network')));
    expect(await facade.hold('c1')).toBeNull();

    api.me.mockResolvedValueOnce({ ...owner, customerScreenCompanyId: 'c1' });
    await facade.reread();
    expect(facade.me()?.customerScreenCompanyId).toBe('c1');
  });

  it('signs out once the wrong answers to a proof ended the session', async () => {
    api.me.mockResolvedValueOnce(owner);
    await facade.load();
    api.stepUpWithPassword.mockRejectedValueOnce(new AuthRefused('step_up_exhausted'));

    expect(await facade.withPassword('cinquième', null)).toBe('signed_out');
    expect(facade.me()).toBeNull();
  });

  // A server failing during the proof is never said as « Ce n'est pas le bon mot de passe ».
  it('keeps the code of a proof answered by something it has no words for', async () => {
    api.stepUpWithPassword.mockRejectedValueOnce(new AuthRefused({ unknown: '500' }));
    expect(await facade.withPassword('le-bon', null)).toEqual({ unknown: '500' });
    api.stepUpWithPassword.mockRejectedValueOnce(new AuthRefused({ unknown: 'brand_new' }));
    expect(await facade.withPassword('le-bon', null)).toEqual({ unknown: 'brand_new' });
  });

  it('asks what the session says a step-up takes, the code beside the password where one is required', async () => {
    expect(facade.proofAsked()).toEqual({ passkey: false, code: false, password: true });
    api.me.mockResolvedValueOnce({
      ...owner,
      stepUpProof: { passkey: true, code: true, password: true },
    });
    await facade.load();
    expect(facade.proofAsked()).toEqual({
      passkey: true,
      code: true,
      password: true,
      recoveryOnly: false,
    });
    // With no authenticator app, the code asked can only be a recovery code, and the form says so.
    api.me.mockResolvedValueOnce({
      ...owner,
      mfa: { ...owner.mfa, totp: false },
      stepUpProof: { passkey: false, code: true, password: true },
    });
    await facade.load();
    expect(facade.proofAsked().recoveryOnly).toBe(true);

    api.stepUpWithPassword.mockResolvedValueOnce(undefined);
    expect(await facade.withPassword('le-bon', '123456')).toBe('confirmed');
    expect(api.stepUpWithPassword).toHaveBeenLastCalledWith('le-bon', '123456');
    api.stepUpWithPassword.mockRejectedValueOnce(new AuthRefused('invalid_code'));
    expect(await facade.withPassword('le-bon', '000000')).toBe('code_refused');
    api.stepUpWithPassword.mockRejectedValueOnce(new AuthRefused('passkey_required'));
    expect(await facade.withPassword('le-bon', null)).toBe('passkey_required');
  });

  it('holds what the person just corrected of their account, the rest of the session as it was', async () => {
    facade.accountCorrected({ displayName: 'Personne' });
    expect(facade.me()).toBeNull();

    api.me.mockResolvedValue(owner);
    await facade.load();
    facade.accountCorrected({ displayName: 'Nadia T.' });
    facade.accountCorrected({ email: 'nadia.t@exemple.tn' });
    expect(facade.me()).toEqual({
      ...owner,
      user: { ...owner.user, displayName: 'Nadia T.', email: 'nadia.t@exemple.tn' },
    });
  });

  // What a proof asks follows from the factors the account holds, which the API alone works out from them.
  it('reads the session again once a factor is added or removed', async () => {
    api.me.mockResolvedValue(owner);
    await facade.load();
    api.me.mockResolvedValue({
      ...owner,
      stepUpProof: { passkey: true, code: false, password: true },
    });
    api.passkeyRegistrationOptions.mockResolvedValue({ challenge: 'abc' });
    client.create.mockResolvedValue({ id: 'cred' });
    api.registerPasskey.mockResolvedValue({
      passkey: {
        id: 'p1',
        name: 'Work laptop',
        createdAt: '2026-11-14T10:00:00+00:00',
        lastUsedAt: null,
        discoverable: true,
        elsewhere: false,
        address: 'http://localhost',
      },
      recoveryCodes: [],
    });
    await facade.addPasskey('Work laptop');
    await vi.waitFor(() => expect(facade.proofAsked().passkey).toBe(true));

    api.confirmTotpEnrolment.mockResolvedValue(['aaaa-bbbb']);
    const read = (): number => api.me.mock.calls.length;
    for (const change of [
      () => facade.removePasskey(laptop),
      () => facade.removeAuthenticator(),
      () => facade.confirmTotpEnrolment('123456'),
    ]) {
      const before = read();
      await change();
      await vi.waitFor(() => expect(read()).toBe(before + 1));
    }
  });

  // The change is not said back to the tab that made it: « Mon compte » would go on counting the code just spent.
  it('reads the session again once a code proved who is at the screen, which may have been a recovery code', async () => {
    api.me.mockResolvedValue(owner);
    await facade.load();
    api.me.mockResolvedValue({ ...owner, mfa: { ...owner.mfa, recoveryCodes: 3 } });
    api.stepUpWithPassword.mockResolvedValue(undefined);

    await facade.withPassword('le-bon', null);
    expect(api.me).toHaveBeenCalledTimes(1);
    await facade.withPassword('le-bon', 'aaaa-bbbb');

    await vi.waitFor(() => expect(facade.me()?.mfa.recoveryCodes).toBe(3));
  });

  describe('a session read again naming another company, switched in another tab', () => {
    const autre = { ...owner, company: { ...owner.company!, id: 'c2', name: 'Autre' } };
    let answer: Subject<boolean>;

    beforeEach(async () => {
      answer = new Subject();
      unsaved.confirmLeave.mockImplementation(() => answer);
      api.me.mockResolvedValue(owner);
      await facade.load();
      api.me.mockResolvedValue(autre);
    });

    it('is taken at once with nothing typed', async () => {
      await facade.checkSession();

      expect(unsaved.confirmLeave).not.toHaveBeenCalled();
      expect(facade.me()?.company?.id).toBe('c2');
    });

    it.each(['checkSession', 'refresh'] as const)(
      'waits for the person to agree to lose what they typed, on %s()',
      async (read) => {
        unsaved.count.set(1);
        await facade[read]();
        expect(facade.me()?.company?.id).toBe('c1');

        // Read again meanwhile, the question on screen answers for the latest.
        await facade[read]();
        expect(unsaved.confirmLeave).toHaveBeenCalledTimes(1);

        answer.next(true);
        await vi.waitFor(() => expect(facade.me()?.company?.id).toBe('c2'));
      },
    );

    it('keeps the page of whoever stays, asks once per move, and follows once nothing is typed', async () => {
      unsaved.count.set(1);
      await facade.checkSession();
      answer.next(false);
      await Promise.resolve();
      expect(facade.me()?.company?.id).toBe('c1');

      await facade.checkSession();
      expect(unsaved.confirmLeave).toHaveBeenCalledTimes(1);
      expect(facade.me()?.company?.id).toBe('c1');

      unsaved.count.set(0);
      await facade.checkSession();
      expect(facade.me()?.company?.id).toBe('c2');
    });

    it('asks nothing for a change within the company shown, nor for another person’s session', async () => {
      unsaved.count.set(1);
      api.me.mockResolvedValue({ ...owner, permissions: ['invoice.read'] });
      await facade.checkSession();
      expect(facade.me()?.permissions).toEqual(['invoice.read']);

      api.me.mockResolvedValue({ ...autre, user: { ...owner.user, id: 'u-other' } });
      await facade.checkSession();
      expect(facade.me()?.company?.id).toBe('c2');
      expect(unsaved.confirmLeave).not.toHaveBeenCalled();
    });

    it('lets the question go once the session ended or this tab read its own', async () => {
      unsaved.count.set(1);
      await facade.checkSession();
      facade.sessionEnded();
      answer.next(true);
      await Promise.resolve();
      await Promise.resolve();

      expect(facade.me()).toBeNull();
    });
  });

  it('says how a proof of who is at the screen came out', async () => {
    api.stepUpWithPassword.mockResolvedValueOnce(undefined);
    expect(await facade.withPassword('le-bon', null)).toBe('confirmed');
    api.stepUpWithPassword.mockRejectedValueOnce(new AuthRefused('invalid_credentials'));
    expect(await facade.withPassword('autre', null)).toBe('refused');
    api.stepUpWithPassword.mockRejectedValueOnce(new AuthRefused('too_many_attempts'));
    expect(await facade.withPassword('encore', null)).toBe('too_many');
    api.stepUpWithPassword.mockRejectedValueOnce(new AuthRefused('network'));
    expect(await facade.withPassword('x', null)).toBe('network');

    api.stepUpPasskeyOptions.mockResolvedValue({ challenge: 'rst' });
    client.get.mockRejectedValueOnce(new DOMException('Not allowed.', 'NotAllowedError'));
    expect(await facade.withPasskey()).toBe('no_passkey');
    expect(api.stepUpWithPasskey).not.toHaveBeenCalled();
    // A passkey this address cannot use is not a wrong password: the dialog says no passkey was used.
    client.get.mockRejectedValueOnce(new DOMException('Not this domain.', 'SecurityError'));
    expect(await facade.withPasskey()).toBe('no_passkey');

    client.get.mockResolvedValue({ id: 'cred' });
    api.stepUpWithPasskey.mockResolvedValueOnce(undefined);
    expect(await facade.withPasskey()).toBe('confirmed');
    expect(api.stepUpWithPasskey).toHaveBeenCalledWith({ id: 'cred' });
    api.stepUpWithPasskey.mockRejectedValueOnce(new AuthRefused('invalid_passkey'));
    expect(await facade.withPasskey()).toBe('no_passkey');

    client.supported.mockReturnValue(true);
    expect(facade.passkeySupported()).toBe(true);
  });

  it('says what the working company asks, and how entering it came out', async () => {
    api.me.mockResolvedValueOnce({
      ...owner,
      companyProof: { passkey: false, code: true, password: true },
    });
    await facade.load();
    expect(facade.asked()).toEqual({
      companyId: 'c1',
      companyName: 'Demo',
      passkey: false,
      code: true,
      password: true,
      recoveryOnly: false,
    });

    api.proveCompany.mockResolvedValueOnce(undefined);
    expect(await facade.enterWithPassword('c1', 'le-bon', '123456')).toBe('confirmed');
    expect(api.proveCompany).toHaveBeenCalledWith('c1', 'le-bon', '123456');
    api.proveCompany.mockRejectedValueOnce(new AuthRefused('invalid_code'));
    expect(await facade.enterWithPassword('c1', 'le-bon', '000000')).toBe('code_refused');
    api.proveCompany.mockRejectedValueOnce(new AuthRefused('invalid_credentials'));
    expect(await facade.enterWithPassword('c1', 'autre', '123456')).toBe('refused');
    api.proveCompany.mockRejectedValueOnce(new AuthRefused('passkey_required'));
    expect(await facade.enterWithPassword('c1', 'le-bon', null)).toBe('passkey_required');

    api.companyProofPasskeyOptions.mockRejectedValueOnce(new AuthRefused('passkey_sign_in_off'));
    expect(await facade.enterWithPasskey('c1')).toBe('no_passkey');
    api.companyProofPasskeyOptions.mockResolvedValue({ challenge: 'rst' });
    client.get.mockResolvedValue({ id: 'cred' });
    api.proveCompanyWithPasskey.mockResolvedValueOnce(undefined);
    expect(await facade.enterWithPasskey('c1')).toBe('confirmed');
    expect(api.proveCompanyWithPasskey).toHaveBeenCalledWith('c1', { id: 'cred' });

    api.me.mockResolvedValueOnce({ ...owner, companyProof: null });
    await facade.reread();
    expect(facade.asked()).toBeNull();
  });

  it('signs out once the wrong answers to entering a company ended the session', async () => {
    api.me.mockResolvedValueOnce({
      ...owner,
      companyProof: { passkey: false, code: false, password: true },
    });
    await facade.load();
    api.proveCompany.mockRejectedValueOnce(new AuthRefused('step_up_exhausted'));

    expect(await facade.enterWithPassword('c1', 'cinquième', null)).toBe('signed_out');
    expect(facade.me()).toBeNull();
    expect(facade.asked()).toBeNull();
  });

  const laptop = {
    id: 'p1',
    name: 'Work laptop',
    createdAt: '2026-09-15T10:00:00+00:00',
    lastUsedAt: null,
    discoverable: true,
    elsewhere: false,
    address: 'http://localhost',
  };

  it('lists the passkeys, or the refusal', async () => {
    api.listPasskeys.mockResolvedValue([laptop]);
    expect(await facade.listPasskeys()).toEqual({ ok: true, passkeys: [laptop] });

    api.listPasskeys.mockRejectedValue(new AuthRefused('authentication_required'));
    expect(await facade.listPasskeys()).toEqual({ ok: false, error: 'authentication_required' });
  });

  it('adds a passkey the browser creates against the API options, and counts it as a factor', async () => {
    api.me.mockResolvedValue({
      ...owner,
      mfa: {
        enrolled: false,
        required: true,
        totp: false,
        passkeys: 0,
        recoveryCodes: 0,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 0,
        passkeysGone: 0,
      },
    });
    await facade.load();
    // The session read again after the change has not answered yet: what shows meanwhile is the patch.
    api.me.mockReturnValue(new Promise(() => undefined));
    api.passkeyRegistrationOptions.mockResolvedValue({ challenge: 'abc' });
    client.create.mockResolvedValue({ id: 'cred' });
    api.registerPasskey.mockResolvedValue({ passkey: laptop, recoveryCodes: ['aaaaa-bbbbb'] });

    expect(await facade.addPasskey('Work laptop')).toEqual({
      ok: true,
      passkey: laptop,
      recoveryCodes: ['aaaaa-bbbbb'],
    });
    expect(client.create).toHaveBeenCalledWith({ challenge: 'abc' });
    expect(api.registerPasskey).toHaveBeenCalledWith('Work laptop', { id: 'cred' });
    expect(facade.me()?.mfa).toEqual({
      enrolled: true,
      required: true,
      totp: false,
      passkeys: 1,
      // The first factor issued the account's codes, which the warning counts at once.
      recoveryCodes: 1,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 1,
      passkeysGone: 0,
    });
    expect(facade.needsEnrolment()).toBe(false);
  });

  it('reports a passkey the browser did not produce as cancelled, and registers nothing', async () => {
    api.passkeyRegistrationOptions.mockResolvedValue({ challenge: 'abc' });
    client.create.mockRejectedValue(new DOMException('Not allowed.', 'NotAllowedError'));

    expect(await facade.addPasskey('Work laptop')).toEqual({
      ok: false,
      error: 'passkey_cancelled',
    });
    expect(api.registerPasskey).not.toHaveBeenCalled();

    client.create.mockRejectedValue(new DOMException('Already registered.', 'InvalidStateError'));
    expect(await facade.addPasskey('Work laptop')).toEqual({
      ok: false,
      error: 'passkey_already_registered',
    });

    // The browser refuses a passkey bound to another host: retrying here cannot help, which « cancelled » would say.
    client.create.mockRejectedValue(new DOMException('Not this domain.', 'SecurityError'));
    expect(await facade.addPasskey('Work laptop')).toEqual({
      ok: false,
      error: 'passkey_not_here',
    });
  });

  it('removes a passkey and stops counting it, or says why it stays', async () => {
    api.me.mockResolvedValue({
      ...owner,
      mfa: {
        enrolled: true,
        required: false,
        totp: false,
        passkeys: 1,
        recoveryCodes: 10,
        passkeySignIn: true,
        passkeySignInAllowed: false,
        passkeysHere: 1,
        passkeysGone: 0,
      },
    });
    await facade.load();
    // The session read again after the change has not answered yet: what shows meanwhile is the patch.
    api.me.mockReturnValue(new Promise(() => undefined));
    api.removePasskey.mockRejectedValueOnce(new AuthRefused('mfa_last_factor'));
    expect(await facade.removePasskey(laptop)).toEqual({ ok: false, error: 'mfa_last_factor' });
    expect(facade.me()?.mfa.passkeys).toBe(1);

    api.removePasskey.mockResolvedValue(undefined);
    expect(await facade.removePasskey(laptop)).toEqual({ ok: true });
    expect(facade.me()?.mfa).toEqual({
      enrolled: false,
      required: false,
      totp: false,
      passkeys: 0,
      recoveryCodes: 10,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });
  });

  it.each([
    ['of this address', {}, 1, 1],
    ['of another address', { elsewhere: true, address: 'https://shop-pc.tail1234.ts.net' }, 2, 1],
    ['of an address left', { elsewhere: true, address: null }, 2, 0],
  ])('counts a passkey %s off where it was counted', async (_which, held, here, gone) => {
    api.me.mockResolvedValue({
      ...owner,
      mfa: { ...owner.mfa, enrolled: true, passkeys: 4, passkeysHere: 2, passkeysGone: 1 },
    });
    await facade.load();
    api.me.mockReturnValue(new Promise(() => undefined));
    api.removePasskey.mockResolvedValue(undefined);

    await facade.removePasskey({ ...laptop, ...held });

    expect(facade.me()?.mfa).toMatchObject({ passkeys: 3, passkeysHere: here, passkeysGone: gone });
  });

  it('switches the sign-in with a passkey alone and keeps it, or says why it did not', async () => {
    api.me.mockResolvedValue({
      ...owner,
      mfa: {
        enrolled: true,
        required: false,
        totp: true,
        passkeys: 1,
        recoveryCodes: 10,
        passkeySignIn: false,
        passkeySignInAllowed: true,
        passkeysHere: 1,
        passkeysGone: 0,
      },
    });
    await facade.load();
    api.switchPasskeySignIn.mockRejectedValueOnce(new AuthRefused('step_up_required'));
    expect(await facade.switchPasskeySignIn(true)).toEqual({
      ok: false,
      error: 'step_up_required',
    });
    expect(facade.me()?.mfa.passkeySignIn).toBe(false);

    api.switchPasskeySignIn.mockResolvedValue(undefined);
    expect(await facade.switchPasskeySignIn(true)).toEqual({ ok: true });
    expect(api.switchPasskeySignIn).toHaveBeenLastCalledWith(true);
    expect(facade.me()?.mfa.passkeySignIn).toBe(true);

    expect(await facade.switchPasskeySignIn(false)).toEqual({ ok: true });
    expect(api.switchPasskeySignIn).toHaveBeenLastCalledWith(false);
    expect(facade.me()?.mfa.passkeySignIn).toBe(false);
  });

  it('removes the authenticator and stops counting it, or says why it stays', async () => {
    api.me.mockResolvedValue({
      ...owner,
      mfa: {
        enrolled: true,
        required: false,
        totp: true,
        passkeys: 1,
        recoveryCodes: 10,
        passkeySignIn: true,
        passkeySignInAllowed: false,
        passkeysHere: 1,
        passkeysGone: 0,
      },
    });
    await facade.load();
    // The session read again after the change has not answered yet: what shows meanwhile is the patch.
    api.me.mockReturnValue(new Promise(() => undefined));
    api.removeAuthenticator.mockRejectedValueOnce(new AuthRefused('mfa_authenticator_required'));
    expect(await facade.removeAuthenticator()).toEqual({
      ok: false,
      error: 'mfa_authenticator_required',
    });
    expect(facade.me()?.mfa.totp).toBe(true);

    api.removeAuthenticator.mockResolvedValue(undefined);
    expect(await facade.removeAuthenticator()).toEqual({ ok: true });
    expect(facade.me()?.mfa).toEqual({
      enrolled: true,
      required: false,
      totp: false,
      passkeys: 1,
      recoveryCodes: 10,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 1,
      passkeysGone: 0,
    });
  });

  it('finishes a pending login with a passkey, or reports the refusal', async () => {
    api.passkeyLoginOptions.mockResolvedValue({ challenge: 'xyz' });
    client.get.mockResolvedValue({ id: 'cred' });
    api.finishPasskeyLogin.mockRejectedValueOnce(new AuthRefused('invalid_passkey'));
    expect(await facade.signInWithPasskey()).toEqual({
      status: 'refused',
      error: 'invalid_passkey',
    });
    expect(facade.isAuthenticated()).toBe(false);

    api.finishPasskeyLogin.mockResolvedValue(owner);
    expect(await facade.signInWithPasskey()).toEqual({ status: 'signed_in', state: owner });
    expect(client.get).toHaveBeenCalledWith({ challenge: 'xyz' });
    expect(api.finishPasskeyLogin).toHaveBeenCalledWith({ id: 'cred' });
    expect(facade.isAuthenticated()).toBe(true);
  });

  it('logout() forgets the session even if the API fails', async () => {
    api.me.mockResolvedValue(owner);
    await facade.load();
    api.logout.mockRejectedValue(new Error('500'));
    expect(await facade.logout()).toBe(true);
    expect(facade.status()).toBe('anonymous');
    expect(facade.me()).toBeNull();
  });

  it('logout() asks first whether to leave what is typed and unsaved, and keeps the session when the person stays', async () => {
    api.me.mockResolvedValue(owner);
    await facade.load();
    unsaved.confirmLeaveBeforeNavigating.mockReturnValue(of(false));

    expect(await facade.logout()).toBe(false);

    expect(unsaved.confirmLeaveBeforeNavigating).toHaveBeenCalledOnce();
    expect(api.logout).not.toHaveBeenCalled();
    expect(facade.status()).toBe('authenticated');
    expect(facade.me()).toEqual(owner);
  });

  it('hasPermission() narrows to reading, and to the way out, while the subscription is unpaid', async () => {
    const readOnly = { ...owner, company: { ...owner.company!, access: 'read_only' as const } };
    api.me.mockResolvedValue(readOnly);
    await facade.load();

    // The owner holds "*": what the subscription refuses is judged on the permission asked for, as the API judges it.
    expect(facade.hasPermission('invoice.read')).toBe(true);
    expect(facade.hasPermission('invoice.write')).toBe(false);
    expect(facade.hasPermission('subscription.pay')).toBe(true);
    // The accountant's files read the books: an unpaid company still files its taxes.
    expect(facade.hasPermission('accounting.export')).toBe(true);

    api.me.mockResolvedValue({
      ...owner,
      company: { ...owner.company!, access: 'locked' as const },
    });
    await facade.load();
    expect(facade.hasPermission('invoice.read')).toBe(false);
    expect(facade.hasPermission('subscription.pay')).toBe(true);
  });

  it('hasPermission() honours the wildcard and exact strings only', async () => {
    expect(facade.hasPermission('invoice.read')).toBe(false);
    api.me.mockResolvedValue({ ...owner, permissions: ['invoice.read'] });
    await facade.load();
    expect(facade.hasPermission('invoice.read')).toBe(true);
    expect(facade.hasPermission('invoice.issue')).toBe(false);

    api.me.mockResolvedValue(owner);
    await facade.load();
    expect(facade.hasPermission('anything.at_all')).toBe(true);
  });

  it("judges a platform right by the operator's own flag, outside every company's grants", async () => {
    // The API grants no company role a platform right, an owner's "*" included.
    api.me.mockResolvedValue(owner);
    await facade.load();
    expect(facade.hasPermission('platform.companies')).toBe(false);
    expect(facade.grantedByRole('platform.companies')).toBe(false);

    // And an operator holds it in no company, or in one whose subscription narrows everything else.
    const operator = { ...owner, user: { ...owner.user, isPlatformOperator: true } };
    api.me.mockResolvedValue({ ...operator, company: null, permissions: [] });
    await facade.load();
    expect(facade.hasPermission('platform.companies')).toBe(true);
    expect(facade.hasPermission('invoice.read')).toBe(false);

    api.me.mockResolvedValue({
      ...operator,
      company: { ...owner.company!, access: 'locked' as const },
    });
    await facade.load();
    expect(facade.hasPermission('platform.companies')).toBe(true);
  });

  it('isPlatformOperator() holds only for a signed-in platform operator', async () => {
    expect(facade.isPlatformOperator()).toBe(false);
    api.me.mockResolvedValue(owner);
    await facade.load();
    expect(facade.isPlatformOperator()).toBe(false);

    api.me.mockResolvedValue({ ...owner, user: { ...owner.user, isPlatformOperator: true } });
    await facade.load();
    expect(facade.isPlatformOperator()).toBe(true);
  });

  it('hasModule() names only the modules the working company has on', async () => {
    expect(facade.hasModule('customers')).toBe(false);
    api.me.mockResolvedValue(owner);
    await facade.load();
    expect(facade.hasModule('customers')).toBe(true);
    expect(facade.hasModule('products')).toBe(false);
  });
});
