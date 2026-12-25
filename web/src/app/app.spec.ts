// SPDX-License-Identifier: AGPL-3.0-or-later

import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { App } from './app';
import { AuthApi, AuthRefused } from './auth/auth-api';
import { AuthFacade } from './auth/auth-facade';
import type { SignedInState } from './auth/auth-types';
import { leaveOnceOpen } from './auth/leave-once-open';
import { BuildInfo } from './shared/build/build-info';
import { Feedback } from './shared/feedback/feedback';
import { HealthApi } from './shared/health/health-api';
import { Session } from './shared/session/session';
import { BrowserStorageSettings } from './shared/settings/browser-storage-settings';
import { SettingsFacade } from './shared/settings/settings-facade';
import { RecordedFeedback } from './shared/testing/feedback';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({});
  }
}

/** A page outside the shell, waiting on its company as the real ones do. */
@Component({ selector: 'app-waiting-page', template: '' })
class WaitingPage {
  constructor() {
    leaveOnceOpen();
  }
}

@Component({ selector: 'app-sign-in-page', template: '' })
class SignInPage {}

const waiting: SignedInState = {
  user: {
    id: 'u1',
    email: 'nadia@example.test',
    displayName: 'Nadia',
    locale: 'fr',
    isPlatformOperator: false,
    demo: false,
  },
  company: {
    id: 'c1',
    name: 'Nouvelle Société',
    countryCode: 'TN',
    currency: 'TND',
    locale: 'fr',
    timezone: 'Africa/Tunis',
    status: 'pending',
    role: 'owner',
    access: 'full',
    closing: null,
    subscription: null,
  },
  permissions: ['*'],
  modules: [],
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
};

// The shell alone heard that a session had ended, so a page outside it stayed on screen for ever, saying nothing.
describe('App', () => {
  const api = { me: vi.fn() };

  async function open(): Promise<Router> {
    api.me.mockReset().mockResolvedValue(waiting);
    TestBed.configureTestingModule({
      imports: [App],
      providers: [
        provideRouter([
          { path: 'awaiting-approval', component: WaitingPage },
          { path: 'login', component: SignInPage },
        ]),
        { provide: AuthApi, useValue: api },
        { provide: Session, useExisting: AuthFacade },
        { provide: HealthApi, useValue: { status: () => of('ok') } },
        { provide: Feedback, useClass: RecordedFeedback },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: BuildInfo, useValue: { newWeb: signal(false), start: () => undefined } },
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    });
    const router = TestBed.inject(Router);
    const fixture = TestBed.createComponent(App);
    await TestBed.inject(AuthFacade).load();
    await router.navigateByUrl('/awaiting-approval');
    await fixture.whenStable();
    return router;
  }

  it('sends a page outside the shell to sign in, saying why, once its session has ended', async () => {
    const router = await open();
    api.me.mockRejectedValue(new AuthRefused('authentication_required'));

    document.dispatchEvent(new Event('visibilitychange'));

    await vi.waitFor(() =>
      expect(router.url).toBe('/login?expired=1&returnTo=%2Fawaiting-approval'),
    );
    expect(TestBed.inject(AuthFacade).me()).toBeNull();
  });

  it('keeps the page while the API is only out of reach', async () => {
    const router = await open();
    const asked = api.me.mock.calls.length;
    api.me.mockRejectedValue(new AuthRefused('network'));

    document.dispatchEvent(new Event('visibilitychange'));
    await vi.waitFor(() => expect(api.me.mock.calls.length).toBe(asked + 1));
    await TestBed.tick();
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(router.url).toBe('/awaiting-approval');
    expect(TestBed.inject(AuthFacade).me()).not.toBeNull();
  });
});
