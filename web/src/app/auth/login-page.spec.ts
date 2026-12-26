// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import type { DemoAvailability, Me } from '../api/types.gen';
import { LoginPage } from './login-page';
import { SpentBudget } from '../shared/errors/spent-budget';
import { PasskeyClient } from './passkey-client';
import { provideStillAppearance } from '../shared/testing/appearance';
import { provideQuietBuild } from '../shared/testing/build';
import { provideQuietFeedback } from '../shared/testing/feedback';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      app: { name: 'twes-in' },
      feedback: { unknown_refusal: 'Refusé (code : {{code}}).' },
      health: { api: 'API : {{state}}', ok: 'opérationnelle', checking: 'vérification…' },
      auth: {
        login: {
          title: 'Connexion',
          session_expired: 'Votre session a pris fin. Reconnectez-vous pour continuer.',
          email: 'Adresse e-mail',
          email_required: 'E-mail obligatoire',
          email_invalid: 'E-mail invalide',
          password: 'Mot de passe',
          password_required: 'Mot de passe obligatoire',
          submit: 'Se connecter',
          submitting: 'Connexion…',
          signup: 'Créer un compte',
          demo_title: 'Essayer la démo',
          demo_intro: 'Une entreprise fictive et son historique',
        },
        mfa: {
          title: 'Vérification en deux étapes',
          intro: 'Votre compte est protégé par une deuxième étape',
          recovery_hint: 'Un code de secours fonctionne aussi',
          code: 'Code',
          code_required: 'Code obligatoire',
          submit: 'Vérifier',
          submitting: 'Vérification…',
          back: 'Retour',
          passkey: 'Utiliser une clé d’accès',
          passkey_elsewhere: 'Clé d’accès : à l’adresse {{address}}',
        },
        errors: {
          invalid_credentials: 'Identifiants incorrects',
          account_disabled: 'Compte désactivé',
          invalid_code: 'Code incorrect',
          too_many_attempts: 'Trop de tentatives. {{retry}}',
          mfa_not_pending: 'Reconnectez-vous',
          network: 'Serveur injoignable',
          invalid_passkey: 'Clé refusée',
          passkey_other_address: 'Clés faites pour une autre adresse.',
          passkey_sign_in_off: 'Désactivée ici',
          demo_busy: 'La démo se prépare : réessayez dans un instant.',
          demo_off: 'La démo est fermée.',
        },
      },
    });
  }
}

const me: Me = {
  user: {
    id: '1',
    email: 'owner@example.test',
    displayName: 'Owner',
    locale: 'fr',
    isPlatformOperator: false,
    demo: false,
  },
  company: null,
  permissions: [],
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
  modules: [],
  plannedModules: [],
  customerScreenCompanyId: null,
  supportAccessUntil: null,
  supportAccessReason: null,
  companyProof: null,
  support: { phone: null, whatsapp: null, email: null },
  phonesOutsideRanges: 'refuse',
  stepUpProof: { passkey: false, code: false, password: true },
  phoneAddress: null,
};

const OPTIONS = '/api/auth/passkey-sign-in/options';

describe('LoginPage', () => {
  const passkeyClient = {
    supported: vi.fn(() => true),
    elsewhere: vi.fn((): string | null => null),
    otherAddresses: vi.fn((): string | null => null),
    get: vi.fn(),
    offersUnderTheField: vi.fn(() => Promise.resolve(false)),
  };

  // When a spent budget may be tried again, as SpentBudget words it from the API's answer.
  const budget = { retry: signal('') };

  beforeEach(async () => {
    budget.retry.set('');
    passkeyClient.get.mockReset();
    passkeyClient.supported.mockReset().mockReturnValue(true);
    passkeyClient.elsewhere.mockReset().mockReturnValue(null);
    passkeyClient.offersUnderTheField.mockReset().mockResolvedValue(false);
    await TestBed.configureTestingModule({
      imports: [LoginPage],
      providers: [
        ...provideQuietBuild(),
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: PasskeyClient, useValue: passkeyClient },
        { provide: SpentBudget, useValue: budget },
        provideStillAppearance(),
        provideQuietFeedback(),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    }).compileComponents();
  });

  afterEach(() => TestBed.inject(HttpTestingController).verify());

  const DEMO_OPEN: DemoAvailability = {
    enabled: true,
    countries: [
      { code: 'TN', company: 'Carthage Conseil' },
      { code: 'FR', company: 'Atelier Mercier' },
    ],
  };

  async function render(
    signupOpen = false,
    demo: DemoAvailability = { enabled: false, countries: [] },
    alone: Record<string, unknown> | null = null,
  ) {
    const fixture = TestBed.createComponent(LoginPage);
    // The health probe, the signup and the demo availability are asked at construction; whenStable() would wait for them.
    const http = TestBed.inject(HttpTestingController);
    http.expectOne('/api/health').flush({ status: 'ok', database: 'ok' });
    http
      .expectOne('/api/signup')
      .flush({ enabled: signupOpen, countries: signupOpen ? ['TN'] : [] });
    http.expectOne({ method: 'GET', url: '/api/auth/demo' }).flush(demo);
    // A passkey alone is offered once the API gives options for it, which it refuses while the installation keeps it off.
    for (const asked of http.match({ method: 'POST', url: OPTIONS })) {
      if (alone === null) {
        asked.flush({ error: 'passkey_sign_in_off' }, { status: 404, statusText: 'Not Found' });
      } else {
        asked.flush(alone);
      }
    }
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve, 0));
    await fixture.whenStable();
    const el = fixture.nativeElement as HTMLElement;
    const query = <T extends HTMLElement>(id: string) =>
      el.querySelector<T>(`[data-testid="${id}"]`);
    return { fixture, el, http, query };
  }

  /** whenStable() covers pending HTTP; the component continuation after a flush is a microtask later. */
  async function settle(fixture: { whenStable(): Promise<unknown> }) {
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve, 0));
    await fixture.whenStable();
  }

  function type(input: HTMLInputElement, value: string) {
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }

  /** « Continuer »: from the address to the password. */
  async function next(
    fixture: { whenStable(): Promise<unknown> },
    query: (id: string) => HTMLElement | null,
  ) {
    query('login-email-form')?.dispatchEvent(new Event('submit'));
    await settle(fixture);
  }

  it('renders the form and the API status line', async () => {
    const { el, query } = await render();
    expect(el.querySelector('header [role="img"]')?.getAttribute('aria-label')).toBe('twes-in');
    expect(el.querySelector('h1')?.textContent).toContain('Connexion');
    expect(query('email')).not.toBeNull();
    // « webauthn »: the browser offers its passkeys for this site under the field.
    expect(query('email')?.getAttribute('autocomplete')).toBe('username webauthn');
    // The address is typed at once: the cursor waits in its field as the page opens.
    expect(document.activeElement).toBe(query('email'));
    expect(query('login-continue')).not.toBeNull();
    // The password comes once the address is given, for every address, so the page never says which are known.
    expect(query('password')).toBeNull();
    expect(query('api-status')?.textContent?.trim()).toBe('API : opérationnelle');
  });

  it('says why the person is back on it when their session ended while a page was open', async () => {
    const { fixture, query } = await render();
    expect(query('login-expired')).toBeNull();

    fixture.componentRef.setInput('expired', '1');
    await fixture.whenStable();

    expect(query('login-expired')?.getAttribute('role')).toBe('status');
    expect(query('login-expired')?.textContent).toContain('Votre session a pris fin');
  });

  it('puts each label above its field and ties it to the control', async () => {
    const { fixture, query } = await render();

    for (const id of ['email', 'password']) {
      if (id === 'password') {
        type(query<HTMLInputElement>('email')!, 'owner@example.test');
        await next(fixture, query);
      }
      const input = query<HTMLInputElement>(id)!;
      expect(input.labels?.[0]?.textContent).toContain(
        id === 'email' ? 'Adresse e-mail' : 'Mot de passe',
      );
      expect(input.closest('mat-form-field')?.querySelector('mat-label')).toBeNull();
    }
  });

  it('offers to create an account while signup is open', async () => {
    const { query } = await render(true);

    expect(query<HTMLAnchorElement>('login-signup')?.getAttribute('href')).toBe('/signup');
    expect(query('login-signup')?.textContent).toContain('Créer un compte');
  });

  it('offers no account creation while signup is closed', async () => {
    const { query } = await render(false);

    expect(query('login-signup')).toBeNull();
  });

  it('offers the demo in each country it is open in, with the company each holds', async () => {
    const { query } = await render(false, DEMO_OPEN);

    expect(query('login-demo')?.textContent).toContain('Essayer la démo');
    // A country named one way everywhere: its flag and the browser's name for it.
    expect(query('login-demo-TN')?.textContent).toContain('\u{1F1F9}\u{1F1F3} Tunisie');
    expect(query('login-demo-TN')?.textContent).toContain('Carthage Conseil');
    expect(query('login-demo-FR')?.textContent).toContain('France');
    expect(query('login-demo-FR')?.textContent).toContain('Atelier Mercier');
  });

  it('offers no demo while it is closed', async () => {
    const { query } = await render();

    expect(query('login-demo')).toBeNull();
  });

  it('enters the demo of the country picked and opens the home page', async () => {
    const { fixture, http, query } = await render(false, DEMO_OPEN);
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);

    query<HTMLButtonElement>('login-demo-FR')!.click();
    const request = http.expectOne({ method: 'POST', url: '/api/auth/demo' });
    expect(request.request.body).toEqual({ country: 'FR' });
    request.flush({ ...me, user: { ...me.user, email: 'demo@example.com', demo: true } });
    await settle(fixture);

    expect(navigate).toHaveBeenCalledWith('/');
  });

  it('asks the visitor to try again in a moment while no demo is ready', async () => {
    const { fixture, http, query } = await render(false, DEMO_OPEN);

    query<HTMLButtonElement>('login-demo-TN')!.click();
    http
      .expectOne({ method: 'POST', url: '/api/auth/demo' })
      .flush({ error: 'demo_busy' }, { status: 503, statusText: 'Service Unavailable' });
    await settle(fixture);

    expect(query('login-demo-error')?.getAttribute('role')).toBe('alert');
    expect(query('login-demo-error')?.textContent).toContain('La démo se prépare');
    expect(query('login-demo-TN')).not.toBeNull();
  });

  it('takes the demo away when it was closed since the page opened', async () => {
    const { fixture, http, query } = await render(false, DEMO_OPEN);

    query<HTMLButtonElement>('login-demo-TN')!.click();
    http
      .expectOne({ method: 'POST', url: '/api/auth/demo' })
      .flush({ error: 'demo_off' }, { status: 404, statusText: 'Not Found' });
    await settle(fixture);

    expect(query('login-demo-error')?.textContent).toContain('La démo est fermée');
    expect(query('login-demo-TN')).toBeNull();
    expect(query('login-demo-FR')).toBeNull();
  });

  it('refuses an empty submission without calling the API', async () => {
    const { fixture, el, query } = await render();
    await next(fixture, query);

    expect(el.textContent).toContain('E-mail obligatoire');
    expect(query('password')).toBeNull();

    type(query<HTMLInputElement>('email')!, 'owner@example.test');
    await next(fixture, query);
    // Pressed with the mouse, which leaves the cursor on the button: it goes to the field asked for.
    (document.activeElement as HTMLElement | null)?.blur();
    query<HTMLFormElement>('login-form')?.dispatchEvent(new Event('submit'));
    await fixture.whenStable();

    expect(el.textContent).toContain('Mot de passe obligatoire');
    expect(document.activeElement).toBe(query('password'));
    // afterEach verifies no /api/auth/login request was made.
  });

  it('flags a malformed email before going on', async () => {
    const { fixture, el, query } = await render();
    type(query<HTMLInputElement>('email')!, 'not-an-email');
    // Pressed with the mouse, which leaves the cursor on the button: it goes to the address to put right.
    (document.activeElement as HTMLElement | null)?.blur();
    await next(fixture, query);

    expect(el.textContent).toContain('E-mail invalide');
    expect(document.activeElement).toBe(query('email'));
    expect(query('password')).toBeNull();
  });

  it('goes on to the password for any address, asking the API nothing, and back to change it', async () => {
    const rendered = await render();
    const { fixture, query } = rendered;
    type(query<HTMLInputElement>('email')!, 'someone@example.test');
    await next(fixture, query);

    // afterEach verifies no request was made: whether the address is known is never asked.
    expect(query('login-address')?.textContent).toContain('someone@example.test');
    expect(query('login-form')?.querySelector('input[autocomplete="username"]')).not.toBeNull();
    expect(document.activeElement).toBe(query('password'));

    type(query<HTMLInputElement>('password')!, 'typed');
    query<HTMLButtonElement>('login-change-email')?.click();
    await settle(fixture);
    // Back on the address, the passkey is offered again where the installation allows it: here it does not.
    rendered.http
      .expectOne({ method: 'POST', url: OPTIONS })
      .flush({ error: 'passkey_sign_in_off' }, { status: 404, statusText: 'Not Found' });
    await settle(fixture);

    expect(query('password')).toBeNull();
    expect(query<HTMLInputElement>('email')?.value).toBe('someone@example.test');
    expect(document.activeElement).toBe(query('email'));
    await next(fixture, query);
    expect(query<HTMLInputElement>('password')?.value).toBe('');
  });

  it('posts the credentials and navigates home on success', async () => {
    const { fixture, http, query } = await render();
    const router = TestBed.inject(Router);
    const navigate = vi.spyOn(router, 'navigateByUrl').mockResolvedValue(true);
    type(query<HTMLInputElement>('email')!, 'owner@example.test');
    await next(fixture, query);
    type(query<HTMLInputElement>('password')!, 'pw');
    query<HTMLFormElement>('login-form')?.dispatchEvent(new Event('submit'));
    await fixture.whenStable();

    const request = http.expectOne({ method: 'POST', url: '/api/auth/login' });
    expect(request.request.body).toEqual({ email: 'owner@example.test', password: 'pw' });
    request.flush(me);
    await settle(fixture);

    expect(navigate).toHaveBeenCalledWith('/');
    expect(query('login-error')).toBeNull();
  });

  // An address pasted with an invisible mark at an end is the address, as the API reads it; a password is never
  // trimmed, its spaces are part of it.
  it('signs in with an address pasted with invisible marks at its ends, and a password as typed', async () => {
    const { fixture, http, query } = await render();
    vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
    type(query<HTMLInputElement>('email')!, '‎owner@example.test​');
    await next(fixture, query);
    type(query<HTMLInputElement>('password')!, ' pw ');
    query<HTMLFormElement>('login-form')?.dispatchEvent(new Event('submit'));
    await fixture.whenStable();

    const request = http.expectOne({ method: 'POST', url: '/api/auth/login' });
    expect(request.request.body).toEqual({ email: 'owner@example.test', password: ' pw ' });
    request.flush(me);
    await settle(fixture);
  });

  it.each([
    ['/invoices/i1?tab=lines', '/invoices/i1?tab=lines'],
    ['//evil.example', '/'],
    ['https://evil.example', '/'],
  ])(
    'returns to %s as %s: the page the person was sent from, home for anything outside the app',
    async (returnTo, landing) => {
      const { fixture, http, query } = await render();
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
      fixture.componentRef.setInput('returnTo', returnTo);
      type(query<HTMLInputElement>('email')!, 'owner@example.test');
      await next(fixture, query);
      type(query<HTMLInputElement>('password')!, 'pw');
      query<HTMLFormElement>('login-form')?.dispatchEvent(new Event('submit'));
      await fixture.whenStable();
      http.expectOne('/api/auth/login').flush(me);
      await settle(fixture);

      expect(navigate).toHaveBeenCalledWith(landing);
    },
  );

  it('shows the API refusal and clears the password', async () => {
    const { fixture, http, query } = await render();
    type(query<HTMLInputElement>('email')!, 'owner@example.test');
    await next(fixture, query);
    type(query<HTMLInputElement>('password')!, 'wrong');
    // Pressed with the mouse: the cursor leaves the field for the button, which waits disabled for the answer.
    query<HTMLButtonElement>('submit')!.focus();
    query<HTMLFormElement>('login-form')?.dispatchEvent(new Event('submit'));
    await fixture.whenStable();

    http
      .expectOne('/api/auth/login')
      .flush({ error: 'account_disabled' }, { status: 401, statusText: 'Unauthorized' });
    await settle(fixture);

    expect(query('login-error')?.textContent).toContain('Compte désactivé');
    expect(query<HTMLInputElement>('password')?.value).toBe('');
    // The password is typed again where it was emptied, without a click first.
    expect(document.activeElement).toBe(query('password'));
    expect(query('login-address')?.textContent).toContain('owner@example.test');
  });

  // A server failing is never said as a wrong password: its status, in the sentence for an answer it has no words for.
  it('says a sign-in a server failed by its status, never as a wrong password', async () => {
    const { fixture, http, query } = await render();
    type(query<HTMLInputElement>('email')!, 'owner@example.test');
    await next(fixture, query);
    type(query<HTMLInputElement>('password')!, 'le-bon');
    query<HTMLFormElement>('login-form')?.dispatchEvent(new Event('submit'));
    await fixture.whenStable();

    http.expectOne('/api/auth/login').flush(null, { status: 500, statusText: 'Server Error' });
    await settle(fixture);

    expect(query('login-error')?.textContent).toContain('Refusé (code : 500).');
    expect(query('login-error')?.textContent).not.toContain('Identifiants incorrects');
  });

  async function passThePassword(rendered: Awaited<ReturnType<typeof render>>) {
    const { fixture, http, query } = rendered;
    type(query<HTMLInputElement>('email')!, 'owner@example.test');
    await next(fixture, query);
    type(query<HTMLInputElement>('password')!, 'pw');
    query<HTMLFormElement>('login-form')?.dispatchEvent(new Event('submit'));
    await fixture.whenStable();
    http.expectOne('/api/auth/login').flush({ mfaRequired: true });
    await settle(fixture);
  }

  async function submitCode(rendered: Awaited<ReturnType<typeof render>>, code: string) {
    const { fixture, query } = rendered;
    type(query<HTMLInputElement>('mfa-code')!, code);
    query<HTMLFormElement>('mfa-form')?.dispatchEvent(new Event('submit'));
    await fixture.whenStable();
  }

  it('asks for a code when the password was right but a second factor is owed', async () => {
    const rendered = await render();
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
    await passThePassword(rendered);

    expect(rendered.query('login-form')).toBeNull();
    expect(rendered.query('mfa-form')).not.toBeNull();
    expect(navigate).not.toHaveBeenCalled();
    // The code is typed at once: the button pressed has gone with the password, and nothing else holds the cursor.
    expect(document.activeElement).toBe(rendered.query('mfa-code'));

    (document.activeElement as HTMLElement | null)?.blur();
    await submitCode(rendered, '');
    expect(document.activeElement).toBe(rendered.query('mfa-code'));

    await submitCode(rendered, '123456');
    const request = rendered.http.expectOne({ method: 'POST', url: '/api/auth/mfa/verify' });
    expect(request.request.body).toEqual({ code: '123456' });
    request.flush(me);
    await settle(rendered.fixture);

    expect(navigate).toHaveBeenCalledWith('/');
  });

  // An app shows its code in two groups, and a paste can bring a direction mark: the code is its six digits whatever
  // was typed around and between them, as everywhere a code is asked.
  it.each(['123 456', '‎123456', '123 456‏'])('sends « %s » as its six digits', async (typed) => {
    const rendered = await render();
    vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
    await passThePassword(rendered);

    await submitCode(rendered, typed);
    const request = rendered.http.expectOne({ method: 'POST', url: '/api/auth/mfa/verify' });
    expect(request.request.body).toEqual({ code: '123456' });
    request.flush(me);
    await settle(rendered.fixture);
  });

  it('says why the code is asked for, and that a recovery code works too', async () => {
    const rendered = await render();
    await passThePassword(rendered);

    const input = rendered.query<HTMLInputElement>('mfa-code')!;
    const described = (input.getAttribute('aria-describedby') ?? '')
      .split(' ')
      .map((id) => rendered.el.querySelector(`[id="${id}"]`)?.textContent ?? '')
      .join(' ');
    expect(described).toContain('protégé par une deuxième étape');
    expect(described).toContain('Un code de secours fonctionne aussi');
    expect(input.labels?.[0]?.textContent).toContain('Code');
  });

  it('shows a refused code, clears it and keeps asking', async () => {
    const rendered = await render();
    await passThePassword(rendered);
    // Pressed with the mouse: the cursor leaves the field for the button, before the wait disables it.
    rendered.query<HTMLButtonElement>('mfa-submit')!.focus();
    await submitCode(rendered, '000000');
    rendered.http
      .expectOne('/api/auth/mfa/verify')
      .flush({ error: 'invalid_code' }, { status: 401, statusText: 'Unauthorized' });
    await settle(rendered.fixture);

    expect(rendered.query('login-error')?.textContent).toContain('Code incorrect');
    expect(rendered.query<HTMLInputElement>('mfa-code')?.value).toBe('');
    expect(rendered.query('mfa-form')).not.toBeNull();
    expect(document.activeElement).toBe(rendered.query('mfa-code'));
  });

  it('says when the code may be tried again once its budget is spent', async () => {
    const rendered = await render();
    await passThePassword(rendered);
    await submitCode(rendered, '000000');
    budget.retry.set('Réessayez à 14:32.');
    rendered.http
      .expectOne('/api/auth/mfa/verify')
      .flush(
        { error: 'too_many_attempts' },
        { status: 429, statusText: 'Too Many Requests', headers: { 'Retry-After': '120' } },
      );
    await settle(rendered.fixture);

    expect(rendered.query('login-error')?.textContent?.trim()).toBe(
      'Trop de tentatives. Réessayez à 14:32.',
    );
  });

  it('goes back to the password when the half-finished login has expired', async () => {
    const rendered = await render();
    await passThePassword(rendered);
    await submitCode(rendered, '123456');
    rendered.http
      .expectOne('/api/auth/mfa/verify')
      .flush({ error: 'mfa_not_pending' }, { status: 401, statusText: 'Unauthorized' });
    await settle(rendered.fixture);

    expect(rendered.query('mfa-form')).toBeNull();
    expect(rendered.query('login-form')).not.toBeNull();
    expect(rendered.query('login-error')?.textContent).toContain('Reconnectez-vous');
    expect(document.activeElement).toBe(rendered.query('password'));
  });

  it('lets the person go back to the password step', async () => {
    const rendered = await render();
    await passThePassword(rendered);

    rendered.query<HTMLButtonElement>('mfa-back')?.click();
    await settle(rendered.fixture);

    expect(rendered.query('login-form')).not.toBeNull();
    expect(rendered.query<HTMLInputElement>('password')?.value).toBe('');
    expect(document.activeElement).toBe(rendered.query('password'));
  });

  async function usePasskey(rendered: Awaited<ReturnType<typeof render>>) {
    passkeyClient.get.mockResolvedValue({ id: 'cred' });
    rendered.query<HTMLButtonElement>('mfa-passkey')?.click();
    await rendered.fixture.whenStable();
    rendered.http
      .expectOne({ method: 'POST', url: '/api/auth/mfa/passkey-login/options' })
      .flush({ challenge: 'xyz' });
    await settle(rendered.fixture);
    expect(passkeyClient.get).toHaveBeenCalledWith({ challenge: 'xyz' });
    const request = rendered.http.expectOne({ method: 'POST', url: '/api/auth/mfa/passkey-login' });
    expect(request.request.body).toEqual({ credential: { id: 'cred' } });
    return request;
  }

  it('finishes the second step with a passkey instead of a code', async () => {
    const rendered = await render();
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
    await passThePassword(rendered);

    (await usePasskey(rendered)).flush(me);
    await settle(rendered.fixture);

    expect(navigate).toHaveBeenCalledWith('/');
  });

  it('goes back to the password, the cursor in it, when the half-finished login expired under the passkey', async () => {
    const rendered = await render();
    await passThePassword(rendered);
    rendered.query<HTMLButtonElement>('mfa-passkey')!.focus();

    (await usePasskey(rendered)).flush(
      { error: 'mfa_not_pending' },
      { status: 401, statusText: 'Unauthorized' },
    );
    await settle(rendered.fixture);

    expect(rendered.query('login-form')).not.toBeNull();
    expect(rendered.query('login-error')?.textContent).toContain('Reconnectez-vous');
    expect(document.activeElement).toBe(rendered.query('password'));
  });

  it('offers no passkey at an address that cannot use one, and says where it works', async () => {
    passkeyClient.supported.mockReturnValue(false);
    passkeyClient.elsewhere.mockReturnValue('https://localhost');
    const rendered = await render();
    await passThePassword(rendered);

    expect(rendered.query('mfa-passkey')).toBeNull();
    expect(rendered.query('mfa-passkey-elsewhere')?.textContent).toContain('https://localhost');
  });

  it('shows a refused passkey and stays on the second step', async () => {
    const rendered = await render();
    await passThePassword(rendered);

    (await usePasskey(rendered)).flush(
      { error: 'invalid_passkey' },
      { status: 401, statusText: 'Unauthorized' },
    );
    await settle(rendered.fixture);

    expect(rendered.query('login-error')?.textContent).toContain('Clé refusée');
    expect(rendered.query('mfa-form')).not.toBeNull();
  });

  it('says the account’s passkeys were made for another address, and where they work', async () => {
    passkeyClient.otherAddresses.mockReturnValue('https://shop-pc.tail1234.ts.net');
    const rendered = await render();
    await passThePassword(rendered);

    rendered.query<HTMLButtonElement>('mfa-passkey')?.click();
    await rendered.fixture.whenStable();
    rendered.http
      .expectOne('/api/auth/mfa/passkey-login/options')
      .flush({ error: 'passkey_other_address' }, { status: 401, statusText: 'Unauthorized' });
    await settle(rendered.fixture);

    const said = rendered.query('login-error')?.textContent;
    expect(said).toContain('https://shop-pc.tail1234.ts.net');
    expect(said, 'said once, with where they work').not.toContain('Clés faites pour');
    expect(rendered.query('mfa-form')).not.toBeNull();
  });

  describe('a passkey alone', () => {
    const SIGN_IN = '/api/auth/passkey-sign-in';

    it('is offered beside the address where the installation allows it, and signs in', async () => {
      const rendered = await render(false, undefined, { challenge: 'first' });
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
      passkeyClient.get.mockResolvedValue({ id: 'cred' });

      rendered.query<HTMLButtonElement>('login-passkey')?.click();
      await rendered.fixture.whenStable();
      // Asked again: the browser's request answers a challenge of its own.
      rendered.http.expectOne({ method: 'POST', url: OPTIONS }).flush({ challenge: 'fresh' });
      await settle(rendered.fixture);

      expect(passkeyClient.get).toHaveBeenCalledWith({ challenge: 'fresh' }, {});
      const request = rendered.http.expectOne({ method: 'POST', url: SIGN_IN });
      expect(request.request.body).toEqual({ credential: { id: 'cred' } });
      request.flush(me);
      await settle(rendered.fixture);

      expect(navigate).toHaveBeenCalledWith('/');
    });

    it('is not offered while the installation keeps it off', async () => {
      const { query } = await render();

      expect(query('login-passkey')).toBeNull();
    });

    it('is not offered, nor asked for, where this browser cannot use a passkey here', async () => {
      passkeyClient.supported.mockReturnValue(false);
      const { query } = await render(false, undefined, { challenge: 'unused' });

      // afterEach verifies no options were asked.
      expect(query('login-passkey')).toBeNull();
    });

    it('says a refused passkey and stays on the address', async () => {
      const rendered = await render(false, undefined, { challenge: 'first' });
      passkeyClient.get.mockResolvedValue({ id: 'cred' });

      rendered.query<HTMLButtonElement>('login-passkey')?.click();
      await rendered.fixture.whenStable();
      rendered.http.expectOne({ method: 'POST', url: OPTIONS }).flush({ challenge: 'fresh' });
      await settle(rendered.fixture);
      rendered.http
        .expectOne({ method: 'POST', url: SIGN_IN })
        .flush({ error: 'invalid_passkey' }, { status: 401, statusText: 'Unauthorized' });
      await settle(rendered.fixture);

      expect(rendered.query('login-error')?.textContent).toContain('Clé refusée');
      expect(rendered.query('login-continue')).not.toBeNull();
      // The passkey is offered again, on options of its own.
      rendered.http.expectOne({ method: 'POST', url: OPTIONS }).flush({ challenge: 'again' });
      await settle(rendered.fixture);
      expect(rendered.query('login-passkey')).not.toBeNull();
    });

    it.each([
      ['a server failing', { status: 500, statusText: 'Server Error' }, {}, '500'],
      [
        'too many attempts',
        { status: 429, statusText: 'Too Many Requests' },
        { error: 'too_many_attempts' },
        'Trop de tentatives',
      ],
    ])(
      'keeps the button and says why when its options were not given (%s)',
      async (_case, status, body, said) => {
        const rendered = await render(false, undefined, { challenge: 'first' });

        rendered.query<HTMLButtonElement>('login-passkey')?.click();
        await rendered.fixture.whenStable();
        rendered.http.expectOne({ method: 'POST', url: OPTIONS }).flush(body, status);
        await settle(rendered.fixture);

        expect(rendered.query('login-error')?.textContent).toContain(said);
        expect(rendered.query<HTMLButtonElement>('login-passkey')?.disabled).toBe(false);
      },
    );

    it('withdraws the button, and says why, once the installation switched it off', async () => {
      const rendered = await render(false, undefined, { challenge: 'first' });

      rendered.query<HTMLButtonElement>('login-passkey')?.click();
      await rendered.fixture.whenStable();
      rendered.http
        .expectOne({ method: 'POST', url: OPTIONS })
        .flush({ error: 'passkey_sign_in_off' }, { status: 404, statusText: 'Not Found' });
      await settle(rendered.fixture);

      expect(rendered.query('login-passkey')).toBeNull();
      expect(rendered.query('login-error')?.textContent).toContain('Désactivée ici');
    });

    it('keeps the button when only the offer made again unasked gets no answer', async () => {
      const rendered = await render(false, undefined, { challenge: 'first' });
      type(rendered.query<HTMLInputElement>('email')!, 'owner@example.test');
      await next(rendered.fixture, rendered.query);

      rendered.query<HTMLButtonElement>('login-change-email')!.click();
      await rendered.fixture.whenStable();
      rendered.http
        .expectOne({ method: 'POST', url: OPTIONS })
        .flush({}, { status: 500, statusText: 'Server Error' });
      await settle(rendered.fixture);

      expect(rendered.query('login-passkey')).not.toBeNull();
      expect(rendered.query('login-error')).toBeNull();
    });

    it('signs in with a passkey the browser offered under the address field', async () => {
      passkeyClient.offersUnderTheField.mockResolvedValue(true);
      passkeyClient.get.mockResolvedValue({ id: 'picked' });
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
      const rendered = await render(false, undefined, { challenge: 'waiting' });

      expect(passkeyClient.get).toHaveBeenCalledWith(
        { challenge: 'waiting' },
        expect.objectContaining({ mediation: 'conditional' }),
      );
      const request = rendered.http.expectOne({ method: 'POST', url: SIGN_IN });
      expect(request.request.body).toEqual({ credential: { id: 'picked' } });
      request.flush(me);
      await settle(rendered.fixture);

      expect(navigate).toHaveBeenCalledWith('/');
    });

    it('says nothing when the browser withdraws its own offer under the field, nor offers again at once', async () => {
      passkeyClient.offersUnderTheField.mockResolvedValue(true);
      passkeyClient.get.mockRejectedValue(new DOMException('Not now.', 'NotAllowedError'));
      const { query } = await render(false, undefined, { challenge: 'waiting' });

      expect(passkeyClient.get).toHaveBeenCalledTimes(1);
      // afterEach verifies no new options were asked.
      expect(query('login-error')).toBeNull();
      expect(query('login-passkey')).not.toBeNull();
    });

    it('stops offering under the field once the person goes on to the password', async () => {
      passkeyClient.offersUnderTheField.mockResolvedValue(true);
      let signal: AbortSignal | undefined;
      passkeyClient.get.mockImplementation(
        (_: unknown, how: { signal?: AbortSignal }) =>
          new Promise((_resolve, reject) => {
            signal = how.signal;
            how.signal?.addEventListener('abort', () =>
              reject(new DOMException('Moved on.', 'AbortError')),
            );
          }),
      );
      const { fixture, query } = await render(false, undefined, { challenge: 'waiting' });
      expect(signal?.aborted).toBe(false);

      type(query<HTMLInputElement>('email')!, 'owner@example.test');
      await next(fixture, query);

      expect(signal?.aborted).toBe(true);
      // afterEach verifies nothing was sent, and the aborted request says nothing.
      expect(query('login-error')).toBeNull();
      expect(query('password')).not.toBeNull();
    });

    it.each(['goes on to the password', 'leaves'])(
      'offers nothing under the field when the person %s before the browser said it can',
      async (moved) => {
        let can: (offers: boolean) => void = () => undefined;
        passkeyClient.offersUnderTheField.mockReturnValue(
          new Promise<boolean>((resolve) => (can = resolve)),
        );
        const { fixture, query } = await render(false, undefined, { challenge: 'waiting' });

        if (moved === 'leaves') {
          fixture.destroy();
        } else {
          type(query<HTMLInputElement>('email')!, 'owner@example.test');
          await next(fixture, query);
        }
        can(true);
        await new Promise((resolve) => setTimeout(resolve));

        expect(passkeyClient.get).not.toHaveBeenCalled();
      },
    );
  });
});
