// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import type { Me } from '../api/types.gen';
import { SESSION_ITSELF } from '../shared/session/session-answers-interceptor';
import { AuthApi, AuthRefused } from './auth-api';

const owner: Me = {
  user: {
    id: '019...',
    email: 'owner@example.test',
    displayName: 'Owner',
    locale: 'fr',
    isPlatformOperator: false,
    demo: false,
  },
  company: {
    id: '019...',
    name: 'Demo',
    countryCode: 'TN',
    currency: 'TND',
    locale: 'fr',
    timezone: 'Africa/Tunis',
    status: 'active',
    role: 'owner',
    access: 'read_only',
    subscription: {
      stage: 'unpaid',
      coveredUntil: '2026-08-31T23:59:59+01:00',
      graceEndsAt: '2026-09-07T23:59:59+01:00',
      daysLeft: null,
    },
    logoVersion: 'f1',
    closing: null,
    refused: false,
    suspensionReason: null,
    recordsUndoableSeconds: 7200,
    eInvoicingFormats: ['factur_x'],
  },
  permissions: ['*'],
  mfa: {
    enrolled: false,
    required: false,
    totp: false,
    passkeys: 0,
    recoveryCodes: 0,
    passkeySignIn: false,
    passkeySignInAllowed: true,
    passkeysHere: 0,
    passkeysGone: 0,
  },
  modules: ['customers'],
  plannedModules: [
    { key: 'quotes', planned: 'v1' },
    { key: 'zakat', planned: 'later' },
  ],
  customerScreenCompanyId: null,
  supportAccessUntil: null,
  supportAccessReason: null,
  companyProof: null,
  support: { phone: null, whatsapp: null, email: null },
  phonesOutsideRanges: 'refuse',
  stepUpProof: { passkey: false, code: false, password: true },
  phoneAddress: 'https://192.168.1.20',
};

/** A value sent refused, as API Platform writes the violation on its field. */
function violation(propertyPath: string, reason: string): object {
  return { violations: [{ propertyPath, message: reason, payload: { reason } }] };
}

describe('AuthApi', () => {
  let api: AuthApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });
    api = TestBed.inject(AuthApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('maps the Me document to the signed-in state', async () => {
    const pending = api.me();
    http.expectOne({ method: 'GET', url: '/api/auth/me' }).flush(owner);
    const state = await pending;
    expect(state.user.displayName).toBe('Owner');
    expect(state.company?.role).toBe('owner');
    expect(state.company?.logoVersion).toBe('f1');
    expect(state.company?.recordsUndoableSeconds).toBe(7200);
    expect(state.company?.eInvoicingFormats).toEqual(['factur_x']);
    expect(state.permissions).toEqual(['*']);
    expect(state.modules).toEqual(['customers']);
    expect(state.plannedModules).toEqual([
      { key: 'quotes', planned: 'v1' },
      { key: 'zakat', planned: 'later' },
    ]);
  });

  it('marks the read of the session as the session itself, which no move of it drops', async () => {
    const pending = api.me();
    const request = http.expectOne('/api/auth/me');
    expect(request.request.context.get(SESSION_ITSELF)).toBe(true);
    request.flush(owner);
    await pending;
  });

  it('says a closed company’s terms, and none for one that works', async () => {
    const working = api.me();
    http.expectOne('/api/auth/me').flush(owner);
    expect((await working).company?.closing).toBeNull();

    const closed = api.me();
    http.expectOne('/api/auth/me').flush({
      ...owner,
      company: {
        ...owner.company,
        status: 'closed',
        closing: { retainUntil: '2036-12-31', reopenUntil: '2026-11-02T10:00:00+01:00' },
      },
    });
    expect((await closed).company?.closing).toEqual({
      retainUntil: '2036-12-31',
      reopenUntil: '2026-11-02T10:00:00+01:00',
    });
  });

  it('says a company an operator refused, and the reason given, from one suspended without a word', async () => {
    const refused = api.me();
    http.expectOne('/api/auth/me').flush({
      ...owner,
      company: {
        ...owner.company,
        status: 'suspended',
        refused: true,
        suspensionReason: 'Matricule introuvable',
      },
    });
    expect((await refused).company).toEqual(
      expect.objectContaining({ refused: true, suspensionReason: 'Matricule introuvable' }),
    );

    const suspended = api.me();
    http.expectOne('/api/auth/me').flush({
      ...owner,
      company: { ...owner.company, status: 'suspended', refused: false, suspensionReason: null },
    });
    expect((await suspended).company).toEqual(
      expect.objectContaining({ refused: false, suspensionReason: null }),
    );
  });

  it('reads which countries the demo is open in', async () => {
    const pending = api.demoAvailability();
    http
      .expectOne({ method: 'GET', url: '/api/auth/demo' })
      .flush({ enabled: true, countries: [{ code: 'TN', company: 'Carthage Conseil' }] });

    expect(await pending).toEqual({
      enabled: true,
      countries: [{ code: 'TN', company: 'Carthage Conseil' }],
    });
  });

  it('enters the demo of a country and says the account is a demo one', async () => {
    const pending = api.enterDemo('TN');
    const request = http.expectOne({ method: 'POST', url: '/api/auth/demo' });
    expect(request.request.body).toEqual({ country: 'TN' });
    request.flush({ ...owner, user: { ...owner.user, email: 'demo@example.com', demo: true } });

    const state = await pending;
    expect(state.user).toEqual(expect.objectContaining({ email: 'demo@example.com', demo: true }));
  });

  it('carries the reason the demo could not be entered', async () => {
    const pending = api.enterDemo('TN');
    http
      .expectOne('/api/auth/demo')
      .flush({ error: 'demo_busy' }, { status: 503, statusText: 'Service Unavailable' });

    await expect(pending).rejects.toEqual(new AuthRefused('demo_busy'));
  });

  it('carries how to reach the platform, each channel as the operators gave it', async () => {
    const pending = api.me();
    http.expectOne('/api/auth/me').flush({
      ...owner,
      support: { phone: '+216 71 000 000', whatsapp: null, email: 'help@twes.test' },
    });

    expect((await pending).support).toEqual({
      phone: '+216 71 000 000',
      whatsapp: null,
      email: 'help@twes.test',
    });
  });

  it('carries the company whose customer screen holds the sign-in', async () => {
    const pending = api.me();
    http.expectOne('/api/auth/me').flush({ ...owner, customerScreenCompanyId: 'c1' });

    expect((await pending).customerScreenCompanyId).toBe('c1');
  });

  // The developer's ruling of 2026-10-29: every phone field reads the platform's policy for a number outside the
  // ranges from the session, as the API applies it.
  it("carries the platform's policy for a phone outside the ranges its country hands out", async () => {
    const pending = api.me();
    http.expectOne('/api/auth/me').flush({ ...owner, phonesOutsideRanges: 'keep' });

    expect((await pending).phonesOutsideRanges).toBe('keep');
  });

  it('holds the sign-in on a customer screen and lets go of it, saying why it was kept', async () => {
    const held = api.lockCustomerScreen('c1');
    http
      .expectOne({ method: 'POST', url: '/api/companies/c1/customer-screen/lock' })
      .flush(null, { status: 204, statusText: 'No Content' });
    await held;

    const kept = api.leaveCustomerScreen();
    http
      .expectOne({ method: 'DELETE', url: '/api/auth/customer-screen' })
      .flush({ error: 'step_up_required' }, { status: 403, statusText: 'Forbidden' });
    await expect(kept).rejects.toEqual(new AuthRefused('step_up_required'));

    const left = api.leaveCustomerScreen();
    http
      .expectOne({ method: 'DELETE', url: '/api/auth/customer-screen' })
      .flush(null, { status: 204, statusText: 'No Content' });
    await left;
  });

  it('posts the credentials as the API expects them', async () => {
    const pending = api.login({ email: 'owner@example.test', password: 'pw' });
    const request = http.expectOne({ method: 'POST', url: '/api/auth/login' });
    expect(request.request.body).toEqual({ email: 'owner@example.test', password: 'pw' });
    request.flush({ ...owner, company: null, permissions: [] });
    expect(await pending).toMatchObject({ company: null });
  });

  it('reads where the working company stands in its subscription, and full access without one', async () => {
    const pending = api.me();
    http
      .expectOne('/api/auth/me')
      .flush({ ...owner, company: { ...owner.company, access: 'full', subscription: null } });

    const state = await pending;
    expect(state?.company?.access).toBe('full');
    expect(state?.company?.subscription).toBeNull();
  });

  it('turns a refusal into the API error code, and no answer at all into network', async () => {
    const refused = api.login({ email: 'owner@example.test', password: 'wrong' });
    http
      .expectOne('/api/auth/login')
      .flush({ error: 'account_disabled' }, { status: 401, statusText: 'Unauthorized' });
    await expect(refused).rejects.toEqual(new AuthRefused('account_disabled'));

    const unreachable = api.me();
    http.expectOne('/api/auth/me').error(new ProgressEvent('error'));
    await expect(unreachable).rejects.toEqual(new AuthRefused('network'));
  });

  it('carries the second-factor status of the account', async () => {
    const pending = api.me();
    http.expectOne('/api/auth/me').flush({
      ...owner,
      mfa: {
        enrolled: true,
        required: true,
        totp: false,
        passkeys: 2,
        recoveryCodes: 10,
        passkeySignIn: true,
        passkeySignInAllowed: true,
        passkeysHere: 2,
        passkeysGone: 0,
      },
    });
    expect((await pending).mfa).toEqual({
      enrolled: true,
      required: true,
      totp: false,
      passkeys: 2,
      recoveryCodes: 10,
      passkeySignIn: true,
      passkeySignInAllowed: true,
      passkeysHere: 2,
      passkeysGone: 0,
    });
  });

  it('switches the sign-in with a passkey alone, and names the refusal', async () => {
    const on = api.switchPasskeySignIn(true);
    const put = http.expectOne('/api/auth/mfa/passkey-sign-in');
    expect(put.request.method).toBe('PUT');
    expect(put.request.body).toEqual({ enabled: true });
    put.flush(null, { status: 204, statusText: 'No Content' });
    await expect(on).resolves.toBeUndefined();

    const refused = api.switchPasskeySignIn(true);
    http
      .expectOne('/api/auth/mfa/passkey-sign-in')
      .flush(
        { error: 'passkey_sign_in_needs_authenticator' },
        { status: 422, statusText: 'Unprocessable Content' },
      );
    await expect(refused).rejects.toEqual(new AuthRefused('passkey_sign_in_needs_authenticator'));

    const off = api.switchPasskeySignIn(false);
    const second = http.expectOne('/api/auth/mfa/passkey-sign-in');
    expect(second.request.body).toEqual({ enabled: false });
    second.flush(null, { status: 204, statusText: 'No Content' });
    await off;
  });

  it('answers second_factor when the password was right but a code is still owed', async () => {
    const pending = api.login({ email: 'owner@example.test', password: 'pw' });
    http.expectOne('/api/auth/login').flush({ mfaRequired: true });
    expect(await pending).toBe('second_factor');
  });

  it('finishes a login with a code, or reports the refusal', async () => {
    const pending = api.verifySecondFactor('123456');
    const request = http.expectOne({ method: 'POST', url: '/api/auth/mfa/verify' });
    expect(request.request.body).toEqual({ code: '123456' });
    request.flush(owner);
    expect((await pending).user.email).toBe('owner@example.test');

    const refused = api.verifySecondFactor('000000');
    http
      .expectOne('/api/auth/mfa/verify')
      .flush({ error: 'invalid_code' }, { status: 401, statusText: 'Unauthorized' });
    await expect(refused).rejects.toEqual(new AuthRefused('invalid_code'));
  });

  it('starts and confirms an authenticator enrolment', async () => {
    const enrolment = {
      secret: 'JBSWY3DPEHPK3PXP',
      provisioningUri: 'otpauth://totp/x?secret=JBSWY3DPEHPK3PXP',
    };
    const begun = api.beginTotpEnrolment();
    http.expectOne({ method: 'POST', url: '/api/auth/mfa/enrolment' }).flush(enrolment);
    expect(await begun).toEqual(enrolment);

    const confirmed = api.confirmTotpEnrolment('123456');
    const request = http.expectOne({ method: 'POST', url: '/api/auth/mfa/enrolment/confirm' });
    expect(request.request.body).toEqual({ code: '123456' });
    request.flush({ recoveryCodes: ['aaaa-bbbb', 'cccc-dddd'] });
    expect(await confirmed).toEqual(['aaaa-bbbb', 'cccc-dddd']);

    const wrong = api.confirmTotpEnrolment('000000');
    http.expectOne('/api/auth/mfa/enrolment/confirm').flush(violation('code', 'invalid_code'), {
      status: 422,
      statusText: 'Unprocessable Content',
    });
    await expect(wrong).rejects.toEqual(new AuthRefused('invalid_code'));
  });

  it('moves the authenticator to a new app in two steps, the code checked against the new one', async () => {
    const enrolment = {
      secret: 'KRSXG5CT',
      provisioningUri: 'otpauth://totp/twes:op?secret=KRSXG5CT',
    };
    const begun = api.beginTotpReplacement();
    http
      .expectOne({ method: 'POST', url: '/api/auth/mfa/authenticator/replacement' })
      .flush(enrolment);
    expect(await begun).toEqual(enrolment);

    const confirmed = api.confirmTotpReplacement('123456');
    const request = http.expectOne({
      method: 'POST',
      url: '/api/auth/mfa/authenticator/replacement/confirm',
    });
    expect(request.request.body).toEqual({ code: '123456' });
    request.flush({ recoveryCodes: ['aaaa-bbbb'] });
    expect(await confirmed).toEqual(['aaaa-bbbb']);

    const wrong = api.confirmTotpReplacement('000000');
    http
      .expectOne('/api/auth/mfa/authenticator/replacement/confirm')
      .flush(violation('code', 'invalid_code'), {
        status: 422,
        statusText: 'Unprocessable Content',
      });
    await expect(wrong).rejects.toEqual(new AuthRefused('invalid_code'));
  });

  it('replaces the recovery codes when given a current authenticator code', async () => {
    const pending = api.regenerateRecoveryCodes('123456');
    const request = http.expectOne({ method: 'POST', url: '/api/auth/mfa/recovery-codes' });
    expect(request.request.body).toEqual({ code: '123456' });
    request.flush({ recoveryCodes: ['eeeee-fffff'] });
    expect(await pending).toEqual(['eeeee-fffff']);

    const refused = api.regenerateRecoveryCodes('aaaaa-bbbbb');
    http.expectOne('/api/auth/mfa/recovery-codes').flush(violation('code', 'invalid_code'), {
      status: 422,
      statusText: 'Unprocessable Content',
    });
    await expect(refused).rejects.toEqual(new AuthRefused('invalid_code'));
  });

  it('replaces the recovery codes against a passkey', async () => {
    const options = api.recoveryCodesPasskeyOptions();
    http
      .expectOne({ method: 'POST', url: '/api/auth/mfa/recovery-codes/passkey/options' })
      .flush({ challenge: 'rst' });
    expect(await options).toEqual({ challenge: 'rst' });

    const replaced = api.regenerateRecoveryCodesWithPasskey({ id: 'cred' });
    const request = http.expectOne({ method: 'POST', url: '/api/auth/mfa/recovery-codes/passkey' });
    expect(request.request.body).toEqual({ credential: { id: 'cred' } });
    request.flush({ recoveryCodes: ['eeeee-fffff'] });
    expect(await replaced).toEqual(['eeeee-fffff']);

    const refused = api.regenerateRecoveryCodesWithPasskey({ id: 'other' });
    http
      .expectOne('/api/auth/mfa/recovery-codes/passkey')
      .flush({ error: 'invalid_passkey' }, { status: 422, statusText: 'Unprocessable Content' });
    await expect(refused).rejects.toEqual(new AuthRefused('invalid_passkey'));
  });

  it('changes the password with the current one, and says why it was refused', async () => {
    const changed = api.changePassword('ancien-mot-de-passe', 'nouveau-mot-de-passe');
    const request = http.expectOne({ method: 'PUT', url: '/api/auth/password' });
    expect(request.request.body).toEqual({
      currentPassword: 'ancien-mot-de-passe',
      newPassword: 'nouveau-mot-de-passe',
    });
    request.flush(null, { status: 204, statusText: 'No Content' });
    await expect(changed).resolves.toBe('changed');

    const refused = api.changePassword('faux', 'nouveau-mot-de-passe');
    http.expectOne('/api/auth/password').flush(violation('currentPassword', 'current_password'), {
      status: 422,
      statusText: 'Unprocessable Content',
    });
    await expect(refused).rejects.toEqual(new AuthRefused('current_password'));
  });

  it('takes a change sent again, its first answer lost, for the change it made', async () => {
    for (const lost of [0, 500, 502]) {
      const first = api.changePassword('ancien-mot-de-passe', 'nouveau-mot-de-passe');
      http.expectOne('/api/auth/password').flush(null, { status: lost, statusText: 'Lost' });
      await expect(first).rejects.toBeInstanceOf(AuthRefused);

      const again = api.changePassword('ancien-mot-de-passe', 'nouveau-mot-de-passe');
      endedByANewPassword();
      await expect(again).resolves.toBe('changed');
    }

    // Ended any other way, nothing says the password was changed: it was not.
    for (const ended of [{}, { done: 'account_deletion', finalAt: '2026-10-20T15:00:00+00:00' }]) {
      const refused = api.changePassword('ancien-mot-de-passe', 'nouveau-mot-de-passe');
      http
        .expectOne('/api/auth/password')
        .flush(
          { error: 'authentication_required', ...ended },
          { status: 401, statusText: 'Unauthorized' },
        );
      await expect(refused).rejects.toEqual(new AuthRefused('authentication_required'));
    }
  });

  // The 401 says that a new password ended the session, never whose: one chosen on another device meanwhile is in force,
  // and the one just sent was kept nowhere.
  it('never takes a password changed elsewhere for the one just sent', async () => {
    const sent = api.changePassword('ancien-mot-de-passe', 'nouveau-mot-de-passe');
    endedByANewPassword();
    await expect(sent).resolves.toBe('changed_before');

    // Another one typed after the lost sending is not the one that went through.
    const lost = api.changePassword('ancien-mot-de-passe', 'nouveau-mot-de-passe');
    http.expectOne('/api/auth/password').flush(null, { status: 0, statusText: 'Lost' });
    await expect(lost).rejects.toEqual(new AuthRefused('network'));
    const other = api.changePassword('ancien-mot-de-passe', 'un-autre-mot-de-passe');
    endedByANewPassword();
    await expect(other).resolves.toBe('changed_before');

    // Nor is one the API answered since it was lost: it was refused, so it was not made.
    const refused = api.changePassword('faux', 'nouveau-mot-de-passe');
    http.expectOne('/api/auth/password').flush(null, { status: 0, statusText: 'Lost' });
    await expect(refused).rejects.toEqual(new AuthRefused('network'));
    const answered = api.changePassword('faux', 'nouveau-mot-de-passe');
    http.expectOne('/api/auth/password').flush(violation('currentPassword', 'current_password'), {
      status: 422,
      statusText: 'Unprocessable Content',
    });
    await expect(answered).rejects.toEqual(new AuthRefused('current_password'));
    const since = api.changePassword('ancien-mot-de-passe', 'nouveau-mot-de-passe');
    endedByANewPassword();
    await expect(since).resolves.toBe('changed_before');
  });

  /** The API's answer to a password sent once the session was ended by a new one. */
  function endedByANewPassword(): void {
    http
      .expectOne('/api/auth/password')
      .flush(
        { error: 'authentication_required', done: 'password_changed' },
        { status: 401, statusText: 'Unauthorized' },
      );
  }

  it('carries what the working company asks before the sign-in acts in it, null once proved', async () => {
    const asked = api.me();
    http
      .expectOne('/api/auth/me')
      .flush({ ...owner, companyProof: { passkey: true, code: false, password: false } });
    expect((await asked).companyProof).toEqual({ passkey: true, code: false, password: false });

    const proved = api.me();
    http.expectOne('/api/auth/me').flush({ ...owner, companyProof: null });
    expect((await proved).companyProof).toBeNull();
  });

  it('enters a company with the password and the code it asks, or with a passkey', async () => {
    const entered = api.proveCompany('c2', 'le-bon', '123456');
    const request = http.expectOne({ method: 'POST', url: '/api/companies/c2/proof' });
    expect(request.request.body).toEqual({ password: 'le-bon', code: '123456' });
    request.flush(null, { status: 204, statusText: 'No Content' });
    await entered;

    const withoutCode = api.proveCompany('c2', 'le-bon', null);
    const plain = http.expectOne('/api/companies/c2/proof');
    expect(plain.request.body).toEqual({ password: 'le-bon' });
    plain.flush({ error: 'invalid_code' }, { status: 422, statusText: 'Unprocessable Content' });
    await expect(withoutCode).rejects.toEqual(new AuthRefused('invalid_code'));

    const options = api.companyProofPasskeyOptions('c2');
    http
      .expectOne({ method: 'POST', url: '/api/companies/c2/proof/passkey/options' })
      .flush({ challenge: 'rst' });
    expect(await options).toEqual({ challenge: 'rst' });

    const answered = api.proveCompanyWithPasskey('c2', { id: 'cred' });
    const passkeyCall = http.expectOne({ method: 'POST', url: '/api/companies/c2/proof/passkey' });
    expect(passkeyCall.request.body).toEqual({ credential: { id: 'cred' } });
    passkeyCall.flush(null, { status: 204, statusText: 'No Content' });
    await answered;
  });

  it('confirms who is at the screen with the password, or with a passkey', async () => {
    const confirmed = api.stepUpWithPassword('le-bon', null);
    const request = http.expectOne({ method: 'POST', url: '/api/auth/step-up' });
    expect(request.request.body).toEqual({ password: 'le-bon' });
    request.flush(null, { status: 204, statusText: 'No Content' });
    await confirmed;

    // The code goes beside the password where the step-up asks one.
    const withCode = api.stepUpWithPassword('le-bon', '123456');
    const coded = http.expectOne({ method: 'POST', url: '/api/auth/step-up' });
    expect(coded.request.body).toEqual({ password: 'le-bon', code: '123456' });
    coded.flush(null, { status: 204, statusText: 'No Content' });
    await withCode;

    const refused = api.stepUpWithPassword('autre', null);
    http
      .expectOne('/api/auth/step-up')
      .flush(
        { error: 'invalid_credentials' },
        { status: 422, statusText: 'Unprocessable Content' },
      );
    await expect(refused).rejects.toEqual(new AuthRefused('invalid_credentials'));

    const options = api.stepUpPasskeyOptions();
    http
      .expectOne({ method: 'POST', url: '/api/auth/step-up/passkey/options' })
      .flush({ challenge: 'rst' });
    expect(await options).toEqual({ challenge: 'rst' });

    const answered = api.stepUpWithPasskey({ id: 'cred' });
    const passkeyCall = http.expectOne({ method: 'POST', url: '/api/auth/step-up/passkey' });
    expect(passkeyCall.request.body).toEqual({ credential: { id: 'cred' } });
    passkeyCall.flush(null, { status: 204, statusText: 'No Content' });
    await answered;
  });

  const passkey = {
    id: '0190e6f5-0000-7000-8000-000000000001',
    name: 'Work laptop',
    createdAt: '2026-09-15T10:00:00+00:00',
    lastUsedAt: null,
    discoverable: false,
    elsewhere: false,
    address: 'http://localhost',
  };

  it('fetches creation options, registers the credential and lists the passkeys', async () => {
    const options = api.passkeyRegistrationOptions();
    http
      .expectOne({ method: 'POST', url: '/api/auth/mfa/passkeys/options' })
      .flush({ challenge: 'abc' });
    expect(await options).toEqual({ challenge: 'abc' });

    const registered = api.registerPasskey('Work laptop', { id: 'cred' });
    const request = http.expectOne({ method: 'POST', url: '/api/auth/mfa/passkeys' });
    expect(request.request.body).toEqual({ name: 'Work laptop', credential: { id: 'cred' } });
    request.flush({ passkey, recoveryCodes: ['aaaaa-bbbbb'] });
    expect(await registered).toEqual({ passkey, recoveryCodes: ['aaaaa-bbbbb'] });

    const listed = api.listPasskeys();
    http.expectOne({ method: 'GET', url: '/api/auth/mfa/passkeys' }).flush({ passkeys: [passkey] });
    expect(await listed).toEqual([passkey]);
  });

  it('removes a passkey, or reports why it stays', async () => {
    const removed = api.removePasskey(passkey.id);
    http
      .expectOne({ method: 'DELETE', url: `/api/auth/mfa/passkeys/${passkey.id}` })
      .flush(null, { status: 204, statusText: 'No Content' });
    await expect(removed).resolves.toBeUndefined();

    const kept = api.removePasskey(passkey.id);
    http
      .expectOne(`/api/auth/mfa/passkeys/${passkey.id}`)
      .flush({ error: 'mfa_last_factor' }, { status: 409, statusText: 'Conflict' });
    await expect(kept).rejects.toEqual(new AuthRefused('mfa_last_factor'));
  });

  it('removes the authenticator, or reports why it stays', async () => {
    const removed = api.removeAuthenticator();
    http
      .expectOne({ method: 'DELETE', url: '/api/auth/mfa/authenticator' })
      .flush(null, { status: 204, statusText: 'No Content' });
    await expect(removed).resolves.toBeUndefined();

    const kept = api.removeAuthenticator();
    http
      .expectOne('/api/auth/mfa/authenticator')
      .flush({ error: 'mfa_authenticator_required' }, { status: 409, statusText: 'Conflict' });
    await expect(kept).rejects.toEqual(new AuthRefused('mfa_authenticator_required'));
  });

  it('answers a pending login with a passkey', async () => {
    const options = api.passkeyLoginOptions();
    http
      .expectOne({ method: 'POST', url: '/api/auth/mfa/passkey-login/options' })
      .flush({ challenge: 'xyz' });
    expect(await options).toEqual({ challenge: 'xyz' });

    const signedIn = api.finishPasskeyLogin({ id: 'cred' });
    const request = http.expectOne({ method: 'POST', url: '/api/auth/mfa/passkey-login' });
    expect(request.request.body).toEqual({ credential: { id: 'cred' } });
    request.flush(owner);
    expect((await signedIn).user.email).toBe('owner@example.test');

    const refused = api.finishPasskeyLogin({ id: 'other' });
    http
      .expectOne('/api/auth/mfa/passkey-login')
      .flush({ error: 'invalid_passkey' }, { status: 401, statusText: 'Unauthorized' });
    await expect(refused).rejects.toEqual(new AuthRefused('invalid_passkey'));
  });
});
