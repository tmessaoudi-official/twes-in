// SPDX-License-Identifier: AGPL-3.0-or-later

import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from './auth-facade';
import { Session } from '../shared/session/session';
import type { MfaStatus, PasskeySummary, SignedInState } from './auth-types';
import { PasskeyClient } from './passkey-client';
import { StepUp } from '../shared/step-up/step-up';
import { TwoFactorPage } from './two-factor-page';
import { provideStillAppearance } from '../shared/testing/appearance';
import { provideQuietFeedback, RecordedFeedback } from '../shared/testing/feedback';
import { Feedback } from '../shared/feedback/feedback';
import { LiveChanges } from '../shared/realtime/live-changes';
import { NotificationsFacade } from '../notifications/notifications-facade';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      auth: {
        two_factor: {
          title: 'Vérification en deux étapes',
          app_remove_required: 'Exigée : seulement remplacée',
          passkeys_unread: 'Clés non lues',
        },
        errors: {
          invalid_code: 'Code incorrect',
          passkey_cancelled: 'Aucune clé utilisée',
          mfa_last_factor: 'Dernier facteur',
          mfa_authenticator_required: 'Exigée par une entreprise',
        },
      },
    });
  }
}

const SECRET = 'JBSWY3DPEHPK3PXP';
const URI = `otpauth://totp/twes-in:owner%40example.test?secret=${SECRET}&issuer=twes-in`;

function signedIn(mfa: MfaStatus): SignedInState {
  return {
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
    modules: [],
    mfa,
  };
}

describe('TwoFactorPage', () => {
  let facade: {
    me: ReturnType<typeof signal<SignedInState | null>>;
    needsEnrolment: () => boolean;
    beginTotpEnrolment: ReturnType<typeof vi.fn>;
    confirmTotpEnrolment: ReturnType<typeof vi.fn>;
    regenerateRecoveryCodes: ReturnType<typeof vi.fn>;
    regenerateRecoveryCodesWithPasskey: ReturnType<typeof vi.fn>;
    listPasskeys: ReturnType<typeof vi.fn>;
    addPasskey: ReturnType<typeof vi.fn>;
    removePasskey: ReturnType<typeof vi.fn>;
    removeAuthenticator: ReturnType<typeof vi.fn>;
    beginTotpReplacement: ReturnType<typeof vi.fn>;
    confirmTotpReplacement: ReturnType<typeof vi.fn>;
    switchPasskeySignIn: ReturnType<typeof vi.fn>;
    checkSession: ReturnType<typeof vi.fn>;
  };
  let live: { connect: ReturnType<typeof vi.fn>; disconnect: ReturnType<typeof vi.fn> };
  /** What the tab's connection hears said to this person. */
  const said = (change: { kind: string; action: string }) =>
    TestBed.inject(LiveChanges).receive({ type: 'changed', id: null, actor: null, ...change });
  let stepUp: { request: ReturnType<typeof vi.fn> };
  /** What the removal's confirmation answers: yes, unless a case keeps the factor. */
  let dialog: { open: ReturnType<typeof vi.fn> };
  /** This browser at this address: passkeys work here unless a case opens the page elsewhere. */
  let passkeyClient: {
    supported: () => boolean;
    elsewhere: () => string | null;
    otherAddresses: () => string | null;
  };
  beforeEach(() => {
    passkeyClient = { supported: () => true, elsewhere: () => null, otherAddresses: () => null };
  });

  async function render(
    mfa: MfaStatus,
    passkeys: PasskeySummary[] = [],
    shapeBegin: (
      begin: ReturnType<typeof vi.fn>,
      proof: ReturnType<typeof vi.fn>,
    ) => unknown = () => undefined,
    to?: string,
  ) {
    facade = {
      me: signal<SignedInState | null>(signedIn(mfa)),
      needsEnrolment: () => {
        const held = facade.me()?.mfa;
        return held !== undefined && held.required && !held.enrolled;
      },
      beginTotpEnrolment: vi.fn().mockResolvedValue({
        ok: true,
        enrolment: { secret: SECRET, provisioningUri: URI },
      }),
      confirmTotpEnrolment: vi.fn(),
      regenerateRecoveryCodes: vi.fn(),
      regenerateRecoveryCodesWithPasskey: vi.fn(),
      listPasskeys: vi.fn().mockResolvedValue({ ok: true, passkeys }),
      addPasskey: vi.fn(),
      removePasskey: vi.fn(),
      removeAuthenticator: vi.fn(),
      beginTotpReplacement: vi.fn().mockResolvedValue({
        ok: true,
        enrolment: {
          secret: 'KRSXG5CTMVRXEZLU',
          provisioningUri: 'otpauth://totp/twes-in:new?secret=KRSXG5CTMVRXEZLU',
        },
      }),
      confirmTotpReplacement: vi.fn(),
      switchPasskeySignIn: vi.fn(),
      checkSession: vi.fn(),
    };
    live = { connect: vi.fn(), disconnect: vi.fn() };
    stepUp = { request: vi.fn().mockResolvedValue(true) };
    dialog = { open: vi.fn(() => ({ afterClosed: () => of(true) })) };
    shapeBegin(facade.beginTotpEnrolment, stepUp.request);
    TestBed.configureTestingModule({
      imports: [TwoFactorPage],
      providers: [
        provideRouter([]),
        { provide: AuthFacade, useValue: facade },
        { provide: Session, useExisting: AuthFacade },
        { provide: NotificationsFacade, useValue: live },
        { provide: PasskeyClient, useValue: passkeyClient },
        { provide: StepUp, useValue: stepUp },
        { provide: MatDialog, useValue: dialog },
        provideStillAppearance(),
        provideQuietFeedback(),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    });
    const fixture = TestBed.createComponent(TwoFactorPage);
    if (to !== undefined) fixture.componentRef.setInput('to', to);
    await settle(fixture);
    const el = fixture.nativeElement as HTMLElement;
    const query = <T extends HTMLElement>(id: string) =>
      el.querySelector<T>(`[data-testid="${id}"]`);
    return { fixture, el, query };
  }

  async function settle(fixture: { whenStable(): Promise<unknown> }) {
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve, 0));
    await fixture.whenStable();
  }

  async function submitCode(rendered: Awaited<ReturnType<typeof render>>, code: string) {
    const input = rendered.query<HTMLInputElement>('two-factor-code')!;
    input.value = code;
    input.dispatchEvent(new Event('input'));
    rendered.query<HTMLFormElement>('two-factor-form')?.dispatchEvent(new Event('submit'));
    await settle(rendered.fixture);
  }

  it('starts an enrolment on arrival and shows the QR code and the secret to type in by hand', async () => {
    const { query } = await render({
      enrolled: false,
      required: true,
      totp: false,
      passkeys: 0,
      recoveryCodes: 0,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });

    expect(facade.beginTotpEnrolment).toHaveBeenCalledTimes(1);
    expect(query('two-factor-qr')?.querySelector('svg rect[data-module]')).not.toBeNull();
    expect(query('two-factor-secret')?.textContent?.replace(/\s/g, '')).toBe(SECRET);
    // Once scanned, the code is typed at once: the cursor waits in its field.
    expect(document.activeElement).toBe(query('two-factor-code'));
  });

  it('confirms with a code, shows the recovery codes once, then continues home', async () => {
    const rendered = await render({
      enrolled: false,
      required: true,
      totp: false,
      passkeys: 0,
      recoveryCodes: 0,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
    facade.confirmTotpEnrolment.mockResolvedValue({
      ok: true,
      recoveryCodes: ['aaaa-bbbb', 'cccc-dddd'],
    });

    await submitCode(rendered, '123456');

    expect(facade.confirmTotpEnrolment).toHaveBeenCalledWith('123456');
    expect(rendered.query('two-factor-form')).toBeNull();
    const codes = [...(rendered.query('two-factor-recovery-codes')?.querySelectorAll('li') ?? [])];
    expect(codes.map((item) => item.textContent?.trim())).toEqual(['aaaa-bbbb', 'cccc-dddd']);

    rendered.query<HTMLButtonElement>('two-factor-continue')?.click();
    await settle(rendered.fixture);
    expect(navigate).toHaveBeenCalledWith('/');
  });

  it('shows a refused code, clears it and keeps the same secret on screen', async () => {
    const rendered = await render({
      enrolled: false,
      required: false,
      totp: false,
      passkeys: 0,
      recoveryCodes: 0,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });
    facade.confirmTotpEnrolment.mockResolvedValue({ ok: false, error: 'invalid_code' });
    // Pressed with the mouse: the cursor is on the button, which the wait disables.
    rendered.query<HTMLButtonElement>('two-factor-submit')!.focus();

    await submitCode(rendered, '000000');

    expect(rendered.query('two-factor-error')?.textContent).toContain('Code incorrect');
    expect(rendered.query<HTMLInputElement>('two-factor-code')?.value).toBe('');
    // The code is typed again where it was emptied, without a click first.
    expect(document.activeElement).toBe(rendered.query('two-factor-code'));
    expect(rendered.query('two-factor-secret')?.textContent?.replace(/\s/g, '')).toBe(SECRET);
    expect(facade.beginTotpEnrolment).toHaveBeenCalledTimes(1);
  });

  it('adds nothing of its own to a refusal the facade says was said already', async () => {
    const { query } = await render(
      {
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
      [],
      (begin) => begin.mockResolvedValue({ ok: false, error: null }),
    );

    expect(facade.beginTotpEnrolment).toHaveBeenCalledTimes(1);
    expect(query('two-factor-error')).toBeNull();
  });

  it('says an authenticator is already on, and starts nothing', async () => {
    const { query } = await render({
      enrolled: true,
      required: false,
      totp: true,
      passkeys: 0,
      recoveryCodes: 10,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });

    expect(query('two-factor-enabled')).not.toBeNull();
    expect(query('two-factor-form')).toBeNull();
    expect(facade.beginTotpEnrolment).not.toHaveBeenCalled();
  });

  async function regenerate(rendered: Awaited<ReturnType<typeof render>>, code: string) {
    const input = rendered.query<HTMLInputElement>('two-factor-regenerate-code')!;
    input.value = code;
    input.dispatchEvent(new Event('input'));
    rendered
      .query<HTMLFormElement>('two-factor-regenerate-form')
      ?.dispatchEvent(new Event('submit'));
    await settle(rendered.fixture);
  }

  // An app shows its code in two groups, and a paste can bring a direction mark: the code is its six digits.
  describe.each(['123 456', '‎123456'])('a code typed « %s »', (typed) => {
    it('confirms the enrolment as its six digits', async () => {
      const rendered = await render({
        enrolled: false,
        required: true,
        totp: false,
        passkeys: 0,
        recoveryCodes: 0,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 0,
        passkeysGone: 0,
      });
      facade.confirmTotpEnrolment.mockResolvedValue({ ok: false, error: 'invalid_code' });

      await submitCode(rendered, typed);

      expect(facade.confirmTotpEnrolment).toHaveBeenCalledExactlyOnceWith('123456');
    });

    it('renews the recovery codes as its six digits', async () => {
      const rendered = await render({
        enrolled: true,
        required: false,
        totp: true,
        passkeys: 0,
        recoveryCodes: 10,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 0,
        passkeysGone: 0,
      });
      facade.regenerateRecoveryCodes.mockResolvedValue({ ok: false, error: 'invalid_code' });

      await regenerate(rendered, typed);

      expect(facade.regenerateRecoveryCodes).toHaveBeenCalledExactlyOnceWith('123456');
    });
  });

  it('gives an account with an authenticator a new set of recovery codes against a current code', async () => {
    const rendered = await render({
      enrolled: true,
      required: false,
      totp: true,
      passkeys: 0,
      recoveryCodes: 10,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });
    facade.regenerateRecoveryCodes.mockResolvedValue({
      ok: true,
      recoveryCodes: ['eeeee-fffff', 'ggggg-hhhhh'],
    });

    await regenerate(rendered, '123456');

    expect(facade.regenerateRecoveryCodes).toHaveBeenCalledWith('123456');
    const codes = [...(rendered.query('two-factor-recovery-codes')?.querySelectorAll('li') ?? [])];
    expect(codes.map((item) => item.textContent?.trim())).toEqual(['eeeee-fffff', 'ggggg-hhhhh']);
    expect(rendered.query('two-factor-regenerate-form')).toBeNull();
  });

  it('says why a regeneration was refused, clears the code and shows no codes', async () => {
    const rendered = await render({
      enrolled: true,
      required: false,
      totp: true,
      passkeys: 0,
      recoveryCodes: 10,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });
    facade.regenerateRecoveryCodes.mockResolvedValue({ ok: false, error: 'invalid_code' });
    rendered.query<HTMLButtonElement>('two-factor-regenerate-submit')!.focus();

    await regenerate(rendered, '000000');

    expect(rendered.query('two-factor-error')?.textContent).toContain('Code incorrect');
    expect(rendered.query<HTMLInputElement>('two-factor-regenerate-code')?.value).toBe('');
    expect(document.activeElement).toBe(rendered.query('two-factor-regenerate-code'));
    expect(rendered.query('two-factor-recovery-codes')).toBeNull();
  });

  const laptop: PasskeySummary = {
    id: 'p1',
    name: 'Work laptop',
    createdAt: '2026-09-15T10:00:00+00:00',
    lastUsedAt: null,
    discoverable: true,
    elsewhere: false,
    address: 'http://localhost',
  };

  async function addPasskey(rendered: Awaited<ReturnType<typeof render>>, name: string) {
    const input = rendered.query<HTMLInputElement>('two-factor-passkey-name')!;
    input.value = name;
    input.dispatchEvent(new Event('input'));
    rendered.query<HTMLFormElement>('two-factor-passkey-form')?.dispatchEvent(new Event('submit'));
    await settle(rendered.fixture);
  }

  function listed(rendered: Awaited<ReturnType<typeof render>>): string[] {
    return [...rendered.el.querySelectorAll('[data-testid="two-factor-passkey-name-label"]')].map(
      (item) => item.textContent?.trim() ?? '',
    );
  }

  it('adds a first passkey and shows the recovery codes it issued', async () => {
    const rendered = await render({
      enrolled: false,
      required: true,
      totp: false,
      passkeys: 0,
      recoveryCodes: 0,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });
    facade.addPasskey.mockResolvedValue({
      ok: true,
      passkey: laptop,
      recoveryCodes: ['aaaaa-bbbbb'],
    });

    await addPasskey(rendered, 'Work laptop');

    expect(facade.addPasskey).toHaveBeenCalledWith('Work laptop');
    const codes = [...(rendered.query('two-factor-recovery-codes')?.querySelectorAll('li') ?? [])];
    expect(codes.map((item) => item.textContent?.trim())).toEqual(['aaaaa-bbbbb']);
  });

  it('adds another passkey to the list without showing any codes', async () => {
    const rendered = await render({
      enrolled: true,
      required: false,
      totp: true,
      passkeys: 0,
      recoveryCodes: 10,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });
    facade.addPasskey.mockResolvedValue({ ok: true, passkey: laptop, recoveryCodes: [] });

    await addPasskey(rendered, 'Work laptop');

    expect(listed(rendered)).toEqual(['Work laptop']);
    expect(rendered.query('two-factor-recovery-codes')).toBeNull();
    expect(rendered.query<HTMLInputElement>('two-factor-passkey-name')?.value).toBe('');
  });

  it('asks for a name that says something before the browser is asked for a passkey', async () => {
    const rendered = await render({
      enrolled: true,
      required: false,
      totp: true,
      passkeys: 0,
      recoveryCodes: 10,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });

    (document.activeElement as HTMLElement | null)?.blur();
    await addPasskey(rendered, ' ');

    expect(facade.addPasskey).not.toHaveBeenCalled();
    // The codes' own empty field stands above it: the cursor goes to the name, in the form that was sent.
    expect(document.activeElement).toBe(rendered.query('two-factor-passkey-name'));

    (document.activeElement as HTMLElement | null)?.blur();
    await regenerate(rendered, '');
    expect(document.activeElement).toBe(rendered.query('two-factor-regenerate-code'));
  });

  it('says a cancelled passkey was not added and keeps the name typed', async () => {
    const rendered = await render({
      enrolled: false,
      required: false,
      totp: false,
      passkeys: 0,
      recoveryCodes: 0,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });
    facade.addPasskey.mockResolvedValue({ ok: false, error: 'passkey_cancelled' });

    await addPasskey(rendered, 'Work laptop');

    expect(rendered.query('two-factor-passkey-error')?.textContent).toContain(
      'Aucune clé utilisée',
    );
    expect(rendered.query<HTMLInputElement>('two-factor-passkey-name')?.value).toBe('Work laptop');
    expect(rendered.query('two-factor-recovery-codes')).toBeNull();
  });

  it('shows a passkey-only account its passkeys, and offers an authenticator app without starting one', async () => {
    const rendered = await render(
      {
        enrolled: true,
        required: false,
        totp: false,
        passkeys: 1,
        recoveryCodes: 10,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 1,
        passkeysGone: 0,
      },
      [laptop],
    );

    expect(rendered.query('two-factor-enabled')).not.toBeNull();
    expect(listed(rendered)).toEqual(['Work laptop']);
    expect(rendered.query('two-factor-regenerate-form')).toBeNull();
    expect(rendered.query('two-factor-qr')).toBeNull();
    expect(facade.beginTotpEnrolment).not.toHaveBeenCalled();

    rendered.query<HTMLButtonElement>('two-factor-app-start')?.click();
    await settle(rendered.fixture);
    expect(facade.beginTotpEnrolment).toHaveBeenCalledTimes(1);
    expect(rendered.query('two-factor-qr')).not.toBeNull();
  });

  it('gives an account with a passkey a new set of recovery codes against the passkey', async () => {
    const rendered = await render(
      {
        enrolled: true,
        required: false,
        totp: false,
        passkeys: 1,
        recoveryCodes: 10,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 1,
        passkeysGone: 0,
      },
      [laptop],
    );
    facade.regenerateRecoveryCodesWithPasskey.mockResolvedValueOnce({
      ok: false,
      error: 'passkey_cancelled',
    });

    rendered.query<HTMLButtonElement>('two-factor-passkey-recovery')?.click();
    await settle(rendered.fixture);
    expect(rendered.query('two-factor-passkey-error')?.textContent).toContain(
      'Aucune clé utilisée',
    );
    expect(rendered.query('two-factor-recovery-codes')).toBeNull();

    facade.regenerateRecoveryCodesWithPasskey.mockResolvedValue({
      ok: true,
      recoveryCodes: ['eeeee-fffff'],
    });
    rendered.query<HTMLButtonElement>('two-factor-passkey-recovery')?.click();
    await settle(rendered.fixture);
    const codes = [...(rendered.query('two-factor-recovery-codes')?.querySelectorAll('li') ?? [])];
    expect(codes.map((item) => item.textContent?.trim())).toEqual(['eeeee-fffff']);
  });

  it('offers no passkey replacement of the codes to an account without a passkey', async () => {
    const { query } = await render({
      enrolled: true,
      required: false,
      totp: true,
      passkeys: 0,
      recoveryCodes: 10,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });

    expect(query('two-factor-passkey-recovery')).toBeNull();
  });

  it('starts the authenticator set-up again once the last factor is removed', async () => {
    const rendered = await render(
      {
        enrolled: true,
        required: false,
        totp: false,
        passkeys: 1,
        recoveryCodes: 10,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 1,
        passkeysGone: 0,
      },
      [laptop],
    );
    facade.removePasskey.mockImplementation(async () => {
      facade.me.set(
        signedIn({
          enrolled: false,
          required: false,
          totp: false,
          passkeys: 0,
          recoveryCodes: 0,
          passkeySignIn: false,
          passkeySignInAllowed: false,
          passkeysHere: 0,
          passkeysGone: 0,
        }),
      );
      return { ok: true };
    });

    rendered.query<HTMLButtonElement>('two-factor-passkey-remove')?.click();
    await settle(rendered.fixture);

    expect(facade.beginTotpEnrolment).toHaveBeenCalledTimes(1);
    expect(rendered.query('two-factor-qr')).not.toBeNull();
    expect(rendered.query('two-factor-later')).not.toBeNull();
  });

  // A page with no way out: an account nothing requires to use the check came here by choice and may leave unchanged.
  it('lets an account nothing requires to use it leave without setting anything up', async () => {
    const rendered = await render({
      enrolled: false,
      required: false,
      totp: false,
      passkeys: 0,
      recoveryCodes: 0,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);

    // Outside the shell, signing out stays offered beside it: there is no account menu here.
    expect(rendered.query('two-factor-logout')).not.toBeNull();
    rendered.query<HTMLButtonElement>('two-factor-later')?.click();
    await settle(rendered.fixture);

    expect(navigate).toHaveBeenCalledWith('/account?tab=security');
  });

  it('leaves an account a company requires to use it only the way out of signing out', async () => {
    const rendered = await render({
      enrolled: false,
      required: true,
      totp: false,
      passkeys: 0,
      recoveryCodes: 0,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });

    expect(rendered.query('two-factor-later')).toBeNull();
    expect(rendered.query('two-factor-logout')).not.toBeNull();
  });

  // docs/SPEC.md § 7, 2026-09-22 09:12: every factor is manageable, the authenticator included.
  describe('moving the authenticator to a new app', () => {
    const lone: MfaStatus = {
      enrolled: true,
      required: true,
      totp: true,
      passkeys: 0,
      recoveryCodes: 10,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    };

    async function replaceWith(rendered: Awaited<ReturnType<typeof render>>, code: string) {
      const input = rendered.query<HTMLInputElement>('two-factor-replace-code')!;
      input.value = code;
      input.dispatchEvent(new Event('input'));
      rendered
        .query<HTMLFormElement>('two-factor-replace-form')
        ?.dispatchEvent(new Event('submit'));
      await settle(rendered.fixture);
    }

    it.each(['123 456', '‎123456'])(
      'confirms a code typed « %s » as its six digits',
      async (typed) => {
        const rendered = await render(lone);
        facade.confirmTotpReplacement.mockResolvedValue({ ok: false, error: 'invalid_code' });
        rendered.query<HTMLButtonElement>('two-factor-app-replace')?.click();
        await settle(rendered.fixture);

        await replaceWith(rendered, typed);

        expect(facade.confirmTotpReplacement).toHaveBeenCalledExactlyOnceWith('123456');
      },
    );

    it('moves an account whose only factor it is to a new app, never removing the one in force', async () => {
      const rendered = await render(lone);
      facade.confirmTotpReplacement.mockResolvedValue({
        ok: true,
        recoveryCodes: ['iiiii-jjjjj', 'kkkkk-lllll'],
      });

      // Pressed with the mouse: the button goes with the step, and the new app's code takes the cursor.
      rendered.query<HTMLButtonElement>('two-factor-app-replace')!.focus();
      rendered.query<HTMLButtonElement>('two-factor-app-replace')?.click();
      await settle(rendered.fixture);
      expect(facade.beginTotpReplacement).toHaveBeenCalledTimes(1);
      expect(rendered.query('two-factor-replace-qr')).not.toBeNull();
      expect(document.activeElement).toBe(rendered.query('two-factor-replace-code'));
      (document.activeElement as HTMLElement | null)?.blur();
      await replaceWith(rendered, '');
      expect(document.activeElement).toBe(rendered.query('two-factor-replace-code'));
      expect(rendered.query('two-factor-replace-secret')?.textContent?.trim()).toBe(
        'KRSX G5CT MVRX EZLU',
      );
      await replaceWith(rendered, ' 654321 ');

      expect(facade.confirmTotpReplacement).toHaveBeenCalledWith('654321');
      const codes = [
        ...(rendered.query('two-factor-recovery-codes')?.querySelectorAll('li') ?? []),
      ];
      expect(codes.map((item) => item.textContent?.trim())).toEqual(['iiiii-jjjjj', 'kkkkk-lllll']);
      expect(facade.removeAuthenticator).not.toHaveBeenCalled();
    });

    it('says a refused code and keeps the new secret on screen to try again', async () => {
      const rendered = await render(lone);
      facade.confirmTotpReplacement.mockResolvedValue({ ok: false, error: 'invalid_code' });
      rendered.query<HTMLButtonElement>('two-factor-app-replace')?.click();
      await settle(rendered.fixture);
      rendered.query<HTMLButtonElement>('two-factor-replace-submit')!.focus();

      await replaceWith(rendered, '000000');

      expect(rendered.query('two-factor-replace-error')?.textContent).toContain('Code incorrect');
      expect(document.activeElement).toBe(rendered.query('two-factor-replace-code'));
      expect(rendered.query('two-factor-replace-qr')).not.toBeNull();
      expect(rendered.query<HTMLInputElement>('two-factor-replace-code')?.value).toBe('');
      expect(rendered.query('two-factor-recovery-codes')).toBeNull();
    });

    it('asks who is at the screen first, and starts nothing when the proof is declined', async () => {
      const rendered = await render(lone);
      facade.beginTotpReplacement.mockResolvedValue({ ok: false, error: 'step_up_required' });
      stepUp.request.mockResolvedValue(false);

      rendered.query<HTMLButtonElement>('two-factor-app-replace')?.click();
      await settle(rendered.fixture);

      expect(stepUp.request).toHaveBeenCalledTimes(1);
      expect(rendered.query('two-factor-replace-qr')).toBeNull();
      expect(rendered.query('two-factor-replace-error')).toBeNull();
    });

    it('goes back to the app in force when the new one is not set up after all', async () => {
      const rendered = await render(lone);
      rendered.query<HTMLButtonElement>('two-factor-app-replace')?.click();
      await settle(rendered.fixture);

      rendered.query<HTMLButtonElement>('two-factor-replace-cancel')?.click();
      await settle(rendered.fixture);

      expect(rendered.query('two-factor-replace-qr')).toBeNull();
      expect(rendered.query('two-factor-app-replace')).not.toBeNull();
      expect(facade.confirmTotpReplacement).not.toHaveBeenCalled();
    });
  });

  it('removes the authenticator, and offers to set one up again', async () => {
    const rendered = await render(
      {
        enrolled: true,
        required: false,
        totp: true,
        passkeys: 1,
        recoveryCodes: 10,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 1,
        passkeysGone: 0,
      },
      [laptop],
    );
    // Required meanwhile, from another tab or by an owner: the API's refusal is said under the button.
    facade.removeAuthenticator.mockResolvedValueOnce({
      ok: false,
      error: 'mfa_authenticator_required',
    });
    rendered.query<HTMLButtonElement>('two-factor-app-remove')?.click();
    await settle(rendered.fixture);
    expect(rendered.query('two-factor-app-remove-error')?.textContent).toContain(
      'Exigée par une entreprise',
    );
    expect(rendered.query('two-factor-error')).toBeNull();

    facade.removeAuthenticator.mockImplementation(async () => {
      facade.me.set(
        signedIn({
          enrolled: true,
          required: false,
          totp: false,
          passkeys: 1,
          recoveryCodes: 10,
          passkeySignIn: false,
          passkeySignInAllowed: false,
          passkeysHere: 1,
          passkeysGone: 0,
        }),
      );
      return { ok: true };
    });
    rendered.query<HTMLButtonElement>('two-factor-app-remove')?.click();
    await settle(rendered.fixture);

    expect(facade.removeAuthenticator).toHaveBeenCalledTimes(2);
    expect(rendered.query('two-factor-app-remove')).toBeNull();
    expect(rendered.query('two-factor-app-remove-error')).toBeNull();
    expect(rendered.query('two-factor-app-start')).not.toBeNull();
    expect(facade.beginTotpEnrolment).not.toHaveBeenCalled();
  });

  // While a second factor is required the authenticator is replaced, never removed, a passkey beside it or not.
  it('offers only to replace an authenticator a second factor requires, and says why', async () => {
    const rendered = await render(
      {
        enrolled: true,
        required: true,
        totp: true,
        passkeys: 1,
        recoveryCodes: 10,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 1,
        passkeysGone: 0,
      },
      [laptop],
    );

    expect(rendered.query('two-factor-app-remove')).toBeNull();
    expect(rendered.query('two-factor-app-remove-required')?.textContent).toContain(
      'Exigée : seulement remplacée',
    );
    expect(rendered.query('two-factor-app-replace')).not.toBeNull();

    // Read live: the requirement lifted, removing is offered; required again, it is withdrawn.
    facade.me.set(
      signedIn({
        enrolled: true,
        required: false,
        totp: true,
        passkeys: 1,
        recoveryCodes: 10,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 1,
        passkeysGone: 0,
      }),
    );
    await settle(rendered.fixture);
    expect(rendered.query('two-factor-app-remove')).not.toBeNull();
    expect(rendered.query('two-factor-app-remove-required')).toBeNull();

    facade.me.set(
      signedIn({
        enrolled: true,
        required: true,
        totp: true,
        passkeys: 1,
        recoveryCodes: 10,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 1,
        passkeysGone: 0,
      }),
    );
    await settle(rendered.fixture);
    expect(rendered.query('two-factor-app-remove')).toBeNull();
    expect(facade.removeAuthenticator).not.toHaveBeenCalled();
  });

  it('starts the set-up again once the authenticator, the last factor, is removed', async () => {
    const rendered = await render({
      enrolled: true,
      required: false,
      totp: true,
      passkeys: 0,
      recoveryCodes: 10,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });
    facade.removeAuthenticator.mockImplementation(async () => {
      facade.me.set(
        signedIn({
          enrolled: false,
          required: false,
          totp: false,
          passkeys: 0,
          recoveryCodes: 0,
          passkeySignIn: false,
          passkeySignInAllowed: false,
          passkeysHere: 0,
          passkeysGone: 0,
        }),
      );
      return { ok: true };
    });

    rendered.query<HTMLButtonElement>('two-factor-app-remove')?.click();
    await settle(rendered.fixture);

    expect(facade.beginTotpEnrolment).toHaveBeenCalledTimes(1);
    expect(rendered.query('two-factor-qr')).not.toBeNull();
  });

  // docs/SPEC.md § 7, 2026-09-26 23:04: what cannot be undone says so first, and keeping it changes nothing.
  it('asks before removing either factor, names the passkey, and keeps both when kept', async () => {
    const rendered = await render(
      {
        enrolled: true,
        required: false,
        totp: true,
        passkeys: 1,
        recoveryCodes: 10,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 1,
        passkeysGone: 0,
      },
      [laptop],
    );
    dialog.open.mockReturnValue({ afterClosed: () => of(false) });

    rendered.query<HTMLButtonElement>('two-factor-app-remove')?.click();
    await settle(rendered.fixture);
    rendered.query<HTMLButtonElement>('two-factor-passkey-remove')?.click();
    await settle(rendered.fixture);

    expect(dialog.open.mock.calls.map(([, config]) => config.data)).toEqual([
      expect.objectContaining({
        kind: 'definitif',
        title: 'auth.two_factor.app_remove_title',
        message: 'auth.two_factor.app_remove_message',
      }),
      expect.objectContaining({
        kind: 'definitif',
        title: 'auth.two_factor.passkey_remove_title',
        message: 'auth.two_factor.passkey_remove_message',
        messageParams: { name: 'Work laptop' },
      }),
    ]);
    expect(facade.removeAuthenticator).not.toHaveBeenCalled();
    expect(facade.removePasskey).not.toHaveBeenCalled();
    expect(stepUp.request).not.toHaveBeenCalled();
    expect(rendered.query('two-factor-app-remove')).not.toBeNull();
    expect(listed(rendered)).toEqual(['Work laptop']);
  });

  // The last factor of an account nothing requires it of: removing it turns the check off, said before and after.
  it.each([
    [
      'its authenticator',
      { totp: true, passkeys: 0 },
      'two-factor-app-remove',
      'auth.two_factor.app_remove_last_message',
    ],
    [
      'its one passkey',
      { totp: false, passkeys: 1 },
      'two-factor-passkey-remove',
      'auth.two_factor.passkey_remove_last_message',
    ],
  ] as const)(
    'says removing %s turns the check off, then that it is off',
    async (_, factors, button, message) => {
      const rendered = await render(
        {
          enrolled: true,
          required: false,
          ...factors,
          recoveryCodes: 10,
          passkeySignIn: false,
          passkeySignInAllowed: false,
          passkeysHere: 0,
          passkeysGone: 0,
        },
        [laptop],
      );
      const off = async () => {
        facade.me.set(
          signedIn({
            enrolled: false,
            required: false,
            totp: false,
            passkeys: 0,
            recoveryCodes: 0,
            passkeySignIn: false,
            passkeySignInAllowed: false,
            passkeysHere: 0,
            passkeysGone: 0,
          }),
        );
        return { ok: true };
      };
      facade.removeAuthenticator.mockImplementation(off);
      facade.removePasskey.mockImplementation(off);

      rendered.query<HTMLButtonElement>(button)?.click();
      await settle(rendered.fixture);

      expect(dialog.open.mock.calls.map(([, config]) => config.data.message)).toEqual([message]);
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual(
        expect.objectContaining({ kind: 'success', key: 'auth.two_factor.check_off_done' }),
      );
    },
  );

  /** An account holding both factors, so that one taken away leaves the other. */
  const both: MfaStatus = {
    enrolled: true,
    required: false,
    totp: true,
    passkeys: 1,
    recoveryCodes: 10,
    passkeySignIn: false,
    passkeySignInAllowed: false,
    passkeysHere: 1,
    passkeysGone: 0,
  };

  // A definitive act on what protects the account: only the last factor's removal said it was done.
  it('says a factor taken away while another stays, and one added beside another', async () => {
    const rendered = await render(both, [laptop]);
    const said = () =>
      (TestBed.inject(Feedback) as RecordedFeedback).said.map(({ kind, key, params }) => ({
        kind,
        key,
        params,
      }));
    facade.addPasskey.mockResolvedValue({
      ok: true,
      passkey: { ...laptop, id: 'p2', name: 'Phone' },
      recoveryCodes: [],
    });
    await addPasskey(rendered, 'Phone');
    expect(said()).toEqual([
      expect.objectContaining({
        kind: 'success',
        key: 'auth.two_factor.passkey_added',
        params: { name: 'Phone' },
      }),
    ]);

    facade.removePasskey.mockResolvedValue({ ok: true });
    rendered.query<HTMLButtonElement>('two-factor-passkey-remove')!.click();
    await settle(rendered.fixture);
    expect(said().at(-1)).toMatchObject({
      kind: 'success',
      key: 'auth.two_factor.passkey_removed',
      params: { name: 'Work laptop' },
    });

    facade.removeAuthenticator.mockImplementation(async () => {
      facade.me.set(signedIn({ ...both, totp: false }));
      return { ok: true };
    });
    rendered.query<HTMLButtonElement>('two-factor-app-remove')!.click();
    await settle(rendered.fixture);
    expect(said().at(-1)).toMatchObject({
      kind: 'success',
      key: 'auth.two_factor.app_removed',
    });
    expect(said()).toHaveLength(3);
  });

  // One signal held the page's buttons and worded them too: a passkey going away read as codes being generated.
  it('says work under way only on the button that was pressed, the others held back in their own words', async () => {
    const rendered = await render(both, [laptop]);
    facade.removePasskey.mockReturnValue(new Promise(() => undefined));
    rendered.query<HTMLButtonElement>('two-factor-passkey-remove')!.click();
    await settle(rendered.fixture);

    const words = (id: string) => rendered.query<HTMLButtonElement>(id)!.textContent!.trim();
    expect(rendered.query<HTMLButtonElement>('two-factor-regenerate-submit')!.disabled).toBe(true);
    expect(words('two-factor-regenerate-submit')).toBe('auth.two_factor.regenerate');
    expect(words('two-factor-passkey-add')).toBe('auth.two_factor.passkey_add');
  });

  it('says the codes are being made on the button that asked for them', async () => {
    const rendered = await render(both, [laptop]);
    facade.regenerateRecoveryCodes.mockReturnValue(new Promise(() => undefined));
    await regenerate(rendered, '123456');

    expect(rendered.query('two-factor-regenerate-submit')!.textContent!.trim()).toBe(
      'auth.two_factor.regenerating',
    );
    expect(rendered.query('two-factor-passkey-add')!.textContent!.trim()).toBe(
      'auth.two_factor.passkey_add',
    );
  });

  // The same person on another device: the page stands outside the shell, where nothing else hears it for them.
  it.each([
    [
      'once one was added or removed on another device',
      () => said({ kind: 'session', action: 'session.changed' }),
    ],
    // What was said while the connection was away is not said again.
    ['once a lost connection is back', () => TestBed.inject(LiveChanges).reconnected()],
  ])('shows the factors as they now are %s', async (_when, heard) => {
    const rendered = await render(both, [laptop]);
    expect(live.connect).toHaveBeenCalledWith({ centre: false });
    facade.checkSession.mockImplementation(async () =>
      facade.me.set(signedIn({ ...both, totp: false, recoveryCodes: 9 })),
    );
    facade.listPasskeys.mockResolvedValue({
      ok: true,
      passkeys: [laptop, { ...laptop, id: 'p2', name: 'Phone' }],
    });

    heard();
    await vi.waitFor(() => expect(listed(rendered)).toEqual(['Work laptop', 'Phone']));
    expect(rendered.query('two-factor-regenerate-form')).toBeNull();
    expect(rendered.query('two-factor-app-start')).not.toBeNull();
  });

  it('keeps the passkeys read last when an earlier read answers after it', async () => {
    const rendered = await render(both, [laptop]);
    facade.checkSession.mockResolvedValue(undefined);
    let late: (answer: unknown) => void = () => undefined;
    facade.listPasskeys.mockReturnValueOnce(new Promise((resolve) => (late = resolve)));
    TestBed.inject(LiveChanges).reconnected();
    await vi.waitFor(() => expect(facade.listPasskeys).toHaveBeenCalledTimes(2));

    const phone = { ...laptop, id: 'p2', name: 'Phone' };
    facade.listPasskeys.mockResolvedValue({ ok: true, passkeys: [laptop, phone] });
    TestBed.inject(LiveChanges).reconnected();
    await vi.waitFor(() => expect(listed(rendered)).toEqual(['Work laptop', 'Phone']));

    late({ ok: true, passkeys: [laptop] });
    await settle(rendered.fixture);
    expect(listed(rendered)).toEqual(['Work laptop', 'Phone']);
  });

  // The API refuses such an account everything but its enrolment, the connection's token included.
  it('asks for no connection until an account that must set a factor up has one', async () => {
    const rendered = await render({ ...both, required: true, enrolled: false, totp: false });
    expect(live.connect).not.toHaveBeenCalled();

    facade.me.set(signedIn({ ...both, required: true }));
    await settle(rendered.fixture);
    expect(live.connect).toHaveBeenCalledWith({ centre: false });
  });

  it('offers to start again, asking nothing unasked, once the last factor went on another device', async () => {
    const rendered = await render(both, [laptop]);
    facade.checkSession.mockImplementation(async () =>
      facade.me.set(signedIn({ ...both, enrolled: false, totp: false, passkeys: 0 })),
    );
    facade.listPasskeys.mockResolvedValue({ ok: true, passkeys: [] });

    said({ kind: 'session', action: 'session.changed' });
    await vi.waitFor(() => expect(rendered.query('two-factor-app-start')).not.toBeNull());
    expect(facade.beginTotpEnrolment).not.toHaveBeenCalled();
  });

  // Mon compte's warning sends its action here: the cursor lands where it is done, and nothing is done for the person.
  it.each([
    ['passkey', { totp: true, passkeys: 0 }, 'two-factor-passkey-name-input'],
    ['codes', { totp: true, passkeys: 0 }, 'two-factor-regenerate-code-input'],
    ['codes', { totp: false, passkeys: 1 }, 'two-factor-passkey-recovery'],
  ] as const)('opened for « %s », lands on its field', async (to, factors, field) => {
    const rendered = await render(
      {
        enrolled: true,
        required: false,
        ...factors,
        recoveryCodes: 10,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 0,
        passkeysGone: 0,
      },
      [laptop],
      () => undefined,
      to,
    );

    expect(document.activeElement?.id).toBe(field);
    expect(facade.regenerateRecoveryCodesWithPasskey).not.toHaveBeenCalled();
    rendered.fixture.destroy();
  });

  // Right after the first authenticator, the account is one device away: the codes step says so, offering nothing
  // that would leave the codes before they are written down.
  it('warns on the recovery codes step of an account one device away', async () => {
    const rendered = await render({
      enrolled: false,
      required: false,
      totp: false,
      passkeys: 0,
      recoveryCodes: 0,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });
    facade.confirmTotpEnrolment.mockImplementation(async () => {
      facade.me.set(
        signedIn({
          enrolled: true,
          required: false,
          totp: true,
          passkeys: 0,
          recoveryCodes: 2,
          passkeySignIn: false,
          passkeySignInAllowed: false,
          passkeysHere: 0,
          passkeysGone: 0,
        }),
      );
      return { ok: true, recoveryCodes: ['aaaa-bbbb', 'cccc-dddd'] };
    });

    await submitCode(rendered, '123456');

    expect(rendered.query('two-factor-recovery-codes')).not.toBeNull();
    expect(rendered.query('mfa-lockout-said')?.textContent?.trim()).toBe(
      'mfa_lockout.single_device',
    );
    expect(rendered.query('mfa-lockout-add-passkey')).toBeNull();
    expect(rendered.query('mfa-lockout-new-codes')).toBeNull();
  });

  // The codes step speaks of passkeys as the page after it does: at an address that cannot use one, it names where.
  it('names on the codes step where passkeys are added when this address cannot use one', async () => {
    passkeyClient = {
      supported: () => false,
      elsewhere: () => 'https://localhost',
      otherAddresses: () => 'https://localhost',
    };
    const rendered = await render({
      enrolled: false,
      required: false,
      totp: false,
      passkeys: 0,
      recoveryCodes: 0,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });
    facade.confirmTotpEnrolment.mockImplementation(async () => {
      facade.me.set(
        signedIn({
          enrolled: true,
          required: false,
          totp: true,
          passkeys: 0,
          recoveryCodes: 10,
          passkeySignIn: false,
          passkeySignInAllowed: false,
          passkeysHere: 0,
          passkeysGone: 0,
        }),
      );
      return { ok: true, recoveryCodes: ['aaaa-bbbb', 'cccc-dddd'] };
    });

    await submitCode(rendered, '123456');

    expect(rendered.query('two-factor-recovery-codes')).not.toBeNull();
    expect(rendered.query('mfa-lockout-said')?.textContent?.trim()).toBe(
      'mfa_lockout.single_device_elsewhere',
    );
  });

  it('removes a passkey from the list, and says why the last one stays', async () => {
    const rendered = await render(
      {
        enrolled: true,
        required: true,
        totp: false,
        passkeys: 1,
        recoveryCodes: 10,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 1,
        passkeysGone: 0,
      },
      [laptop],
    );
    facade.removePasskey.mockResolvedValueOnce({ ok: false, error: 'mfa_last_factor' });

    rendered.query<HTMLButtonElement>('two-factor-passkey-remove')?.click();
    await settle(rendered.fixture);

    expect(facade.removePasskey).toHaveBeenCalledWith(laptop);
    expect(rendered.query('two-factor-passkey-error')?.textContent).toContain('Dernier facteur');
    expect(listed(rendered)).toEqual(['Work laptop']);

    facade.removePasskey.mockResolvedValue({ ok: true });
    rendered.query<HTMLButtonElement>('two-factor-passkey-remove')?.click();
    await settle(rendered.fixture);

    expect(listed(rendered)).toEqual([]);
    expect(rendered.query('two-factor-passkey-error')).toBeNull();
  });
  it('asks who is at the screen before starting an authenticator, then starts it', async () => {
    const { query } = await render(
      {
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
      [],
      (begin) =>
        begin
          .mockResolvedValueOnce({ ok: false, error: 'step_up_required' })
          .mockResolvedValue({ ok: true, enrolment: { secret: SECRET, provisioningUri: URI } }),
    );

    expect(stepUp.request).toHaveBeenCalledWith('step_up.intro_factors');
    expect(facade.beginTotpEnrolment).toHaveBeenCalledTimes(2);
    expect(query('two-factor-secret')?.textContent?.replace(/\s/g, '')).toBe(SECRET);
  });

  it('adds a passkey once the proof is given, and changes nothing when it is declined', async () => {
    const rendered = await render(
      {
        enrolled: true,
        required: false,
        totp: true,
        passkeys: 1,
        recoveryCodes: 10,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 1,
        passkeysGone: 0,
      },
      [laptop],
    );
    facade.addPasskey
      .mockResolvedValueOnce({ ok: false, error: 'step_up_required' })
      .mockResolvedValue({
        ok: true,
        passkey: { ...laptop, id: 'p2', name: 'Phone' },
        recoveryCodes: [],
      });

    await addPasskey(rendered, 'Phone');

    expect(stepUp.request).toHaveBeenCalledWith('step_up.intro_factors');
    expect(facade.addPasskey).toHaveBeenCalledTimes(2);
    expect(listed(rendered)).toEqual(['Work laptop', 'Phone']);
    expect(
      rendered.query('two-factor-passkey-form')?.querySelector('mat-error'),
      'the emptied name is ready for another key, not refused',
    ).toBeNull();

    stepUp.request.mockResolvedValueOnce(false);
    facade.removePasskey.mockResolvedValue({ ok: false, error: 'step_up_required' });
    rendered.query<HTMLButtonElement>('two-factor-passkey-remove')?.click();
    await settle(rendered.fixture);

    expect(facade.removePasskey).toHaveBeenCalledTimes(1);
    expect(listed(rendered)).toEqual(['Work laptop', 'Phone']);
    expect(rendered.query('two-factor-passkey-error')).toBeNull();
  });
  it('offers to start again, saying nothing went wrong, when the proof is declined', async () => {
    const { query } = await render(
      {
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
      [],
      (begin, proof) => {
        begin.mockResolvedValue({ ok: false, error: 'step_up_required' });
        proof.mockResolvedValue(false);
      },
    );

    expect(facade.beginTotpEnrolment).toHaveBeenCalledTimes(1);
    expect(query('two-factor-error')).toBeNull();
    expect(query('two-factor-app-start')).not.toBeNull();
  });

  it('opens the set-up with nothing said wrong, once the proof declined first is given', async () => {
    const { fixture, query } = await render(
      {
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
      [],
      (begin, proof) => {
        begin
          .mockResolvedValueOnce({ ok: false, error: 'step_up_required' })
          .mockResolvedValue({ ok: true, enrolment: { secret: SECRET, provisioningUri: URI } });
        proof.mockResolvedValueOnce(false);
      },
    );

    query<HTMLButtonElement>('two-factor-app-start')!.click();
    await settle(fixture);

    expect(query('two-factor-qr')).not.toBeNull();
    expect(query('two-factor-error')).toBeNull();
  });

  it('opens the set-up again without the refusal an earlier code was given', async () => {
    const { fixture, query } = await render({
      enrolled: true,
      required: false,
      totp: true,
      passkeys: 0,
      recoveryCodes: 10,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });
    facade.regenerateRecoveryCodes.mockResolvedValue({ ok: false, error: 'invalid_code' });
    const code = query<HTMLInputElement>('two-factor-regenerate-code')!;
    code.value = '000000';
    code.dispatchEvent(new Event('input'));
    query<HTMLFormElement>('two-factor-regenerate-form')?.dispatchEvent(new Event('submit'));
    await settle(fixture);
    expect(query('two-factor-error')?.textContent).toContain('Code incorrect');

    facade.removeAuthenticator.mockImplementation(async () => {
      facade.me.update(
        (state) => state && { ...state, mfa: { ...state.mfa, enrolled: false, totp: false } },
      );
      return { ok: true };
    });
    query<HTMLButtonElement>('two-factor-app-remove')!.click();
    await settle(fixture);

    expect(query('two-factor-qr')).not.toBeNull();
    expect(query('two-factor-error')).toBeNull();
  });

  // The set-up's own refusal had nowhere to be said beside a passkey, and nothing to try again with where there is none.
  it.each([
    ['beside a passkey', true],
    ['with no factor yet', false],
  ])(
    'says why the set-up was not started, and starts it once at a time (%s)',
    async (_case, enrolled) => {
      const { fixture, query } = await render(
        {
          enrolled,
          required: false,
          totp: false,
          passkeys: enrolled ? 1 : 0,
          recoveryCodes: 10,
          passkeySignIn: false,
          passkeySignInAllowed: false,
          passkeysHere: enrolled ? 1 : 0,
          passkeysGone: 0,
        },
        enrolled ? [laptop] : [],
        (begin) => begin.mockResolvedValue({ ok: false, error: 'mfa_authenticator_required' }),
      );
      if (enrolled) {
        query<HTMLButtonElement>('two-factor-app-start')!.click();
        await settle(fixture);
      }
      expect(query('two-factor-error')?.textContent).toContain('Exigée par une entreprise');

      facade.beginTotpEnrolment.mockClear().mockReturnValue(new Promise(() => undefined));
      query<HTMLButtonElement>('two-factor-app-start')!.click();
      await settle(fixture);
      expect(query('two-factor-error')).toBeNull();
      expect(query<HTMLButtonElement>('two-factor-app-start')?.disabled).toBe(true);
      expect(facade.beginTotpEnrolment).toHaveBeenCalledTimes(1);
    },
  );

  describe('passkeys that could not be read', () => {
    const passkeyOnly: MfaStatus = {
      enrolled: true,
      required: false,
      totp: false,
      passkeys: 1,
      recoveryCodes: 10,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 1,
      passkeysGone: 0,
    };
    const unread = (error: string | UnknownRefusal | null) => () =>
      facade.listPasskeys.mockResolvedValueOnce({ ok: false, error });

    it('names what the API answered after its own words', async () => {
      const { query } = await render(passkeyOnly, [laptop], unread({ unknown: '500' }), 'codes');
      expect(query('two-factor-passkeys-unread')?.textContent).toContain('Clés non lues');
      expect(query('two-factor-passkeys-unread')?.textContent).toContain(
        'feedback.unknown_refusal',
      );
    });

    it.each(['network', null])(
      'says so rather than that there are none, and reads them again (%s)',
      async (error) => {
        const { fixture, query } = await render(passkeyOnly, [laptop], unread(error), 'codes');

        expect(query('two-factor-passkeys-none')).toBeNull();
        expect(query('two-factor-passkeys-unread')?.textContent).toContain('Clés non lues');

        query<HTMLButtonElement>('two-factor-passkeys-retry')!.click();
        await settle(fixture);
        expect(query('two-factor-passkeys-unread')).toBeNull();
        expect(query('two-factor-passkey-name-label')?.textContent?.trim()).toBe('Work laptop');
        // What the page was opened for is on it now.
        expect(document.activeElement).toBe(query('two-factor-passkey-recovery'));
      },
    );

    it('lists every passkey once one is added, never the new one as if it were alone', async () => {
      const phone = { ...laptop, id: 'p2', name: 'Phone' };
      const rendered = await render(passkeyOnly, [laptop, phone], unread('network'));
      facade.addPasskey.mockResolvedValue({ ok: true, passkey: phone, recoveryCodes: [] });

      await addPasskey(rendered, 'Phone');

      expect(listed(rendered)).toEqual(['Work laptop', 'Phone']);
      expect(rendered.query('two-factor-passkeys-unread')).toBeNull();
    });

    it('says nothing of them before the answer', async () => {
      const { query } = await render(passkeyOnly, [], () =>
        facade.listPasskeys.mockReturnValue(new Promise(() => undefined)),
      );

      expect(query('two-factor-passkeys-none')).toBeNull();
      expect(query('two-factor-passkeys-unread')).toBeNull();
    });
  });

  // One lost phone away from a locked account: said in words where the factors are managed, with what to do there.
  it('warns an account its authenticator alone holds, and leads to adding a passkey or new codes', async () => {
    const rendered = await render({
      enrolled: true,
      required: false,
      totp: true,
      passkeys: 0,
      recoveryCodes: 2,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });

    expect(rendered.query('mfa-lockout-said')?.textContent).toContain('mfa_lockout.single_device');
    rendered.query<HTMLButtonElement>('mfa-lockout-add-passkey')?.click();
    await settle(rendered.fixture);
    expect(document.activeElement).toBe(rendered.query('two-factor-passkey-name'));

    rendered.query<HTMLButtonElement>('mfa-lockout-new-codes')?.click();
    await settle(rendered.fixture);
    expect(document.activeElement).toBe(rendered.query('two-factor-regenerate-code'));
  });

  it('asks the passkey for new codes at once when the account has no authenticator', async () => {
    const rendered = await render(
      {
        enrolled: true,
        required: true,
        totp: false,
        passkeys: 1,
        recoveryCodes: 0,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 1,
        passkeysGone: 0,
      },
      [
        {
          id: 'p1',
          name: 'Work laptop',
          createdAt: '2026-10-01T09:00:00+00:00',
          lastUsedAt: null,
          discoverable: true,
          elsewhere: false,
          address: 'http://localhost',
        },
      ],
    );
    facade.regenerateRecoveryCodesWithPasskey.mockResolvedValue({ ok: true, recoveryCodes: ['x'] });

    expect(rendered.query('mfa-lockout-required')?.textContent).toContain('mfa_lockout.required');
    rendered.query<HTMLButtonElement>('mfa-lockout-new-codes')?.click();
    await settle(rendered.fixture);

    expect(facade.regenerateRecoveryCodesWithPasskey).toHaveBeenCalledTimes(1);
    expect(rendered.query('two-factor-recovery-codes')).not.toBeNull();
  });

  it('offers no passkey at an address that cannot use one, and says where they work', async () => {
    passkeyClient = {
      supported: () => false,
      elsewhere: () => 'https://localhost',
      otherAddresses: () => 'https://localhost',
    };
    const { query } = await render({
      enrolled: true,
      required: false,
      totp: true,
      passkeys: 0,
      recoveryCodes: 8,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 0,
      passkeysGone: 0,
    });

    expect(query('two-factor-passkeys-elsewhere')?.textContent).toContain(
      'auth.two_factor.passkeys_elsewhere',
    );
    expect(query('two-factor-passkey-form')).toBeNull();
    expect(query('two-factor-passkeys-unsupported')).toBeNull();
    expect(query('mfa-lockout-said')?.textContent).toContain('mfa_lockout.single_device_elsewhere');
    expect(query('mfa-lockout-add-passkey')).toBeNull();
  });

  it('says nothing to an account that holds an authenticator, a passkey and its codes', async () => {
    const { query } = await render({
      enrolled: true,
      required: false,
      totp: true,
      passkeys: 1,
      recoveryCodes: 10,
      passkeySignIn: false,
      passkeySignInAllowed: false,
      passkeysHere: 1,
      passkeysGone: 0,
    });

    expect(query('mfa-lockout')).toBeNull();
  });

  describe('the sign-in with a passkey alone', () => {
    const ready: MfaStatus = {
      enrolled: true,
      required: false,
      totp: true,
      passkeys: 1,
      recoveryCodes: 10,
      passkeySignIn: false,
      passkeySignInAllowed: true,
      passkeysHere: 1,
      passkeysGone: 0,
    };

    const said = () => (TestBed.inject(Feedback) as RecordedFeedback).said;

    /** What the facade does on a switch that went through: the session holds the new state. */
    function switches(): void {
      facade.switchPasskeySignIn.mockImplementation((enabled: boolean) => {
        const state = facade.me();
        if (state !== null) {
          facade.me.set({ ...state, mfa: { ...state.mfa, passkeySignIn: enabled } });
        }
        return Promise.resolve({ ok: true });
      });
    }

    it('says which passkey cannot sign in alone, and how to make one that can', async () => {
      const older: PasskeySummary = { ...laptop, id: 'p0', name: 'Old key', discoverable: false };
      const unsaid: PasskeySummary = { ...laptop, id: 'p2', name: 'Phone', discoverable: null };
      const rendered = await render(ready, [older, laptop, unsaid]);

      const rows = rendered.fixture.nativeElement.querySelectorAll(
        '[data-testid="two-factor-passkey"]',
      );
      expect(rows).toHaveLength(3);
      expect(
        rows[0].querySelector('[data-testid="two-factor-passkey-not-alone"]')?.textContent,
      ).toContain('auth.two_factor.passkey_not_alone');
      expect(rows[1].querySelector('[data-testid="two-factor-passkey-not-alone"]')).toBeNull();
      expect(rows[2].querySelector('[data-testid="two-factor-passkey-not-alone"]')).toBeNull();
    });

    it('says which passkey works at another address, and which at none any more', async () => {
      const tailnet = 'https://shop-pc.tail1234.ts.net';
      const there: PasskeySummary = { ...laptop, id: 'p0', elsewhere: true, address: tailnet };
      const gone: PasskeySummary = { ...laptop, id: 'p2', elsewhere: true, address: null };
      const rendered = await render({ ...ready, passkeys: 3, passkeysHere: 1, passkeysGone: 1 }, [
        there,
        laptop,
        gone,
      ]);

      const rows = rendered.fixture.nativeElement.querySelectorAll(
        '[data-testid="two-factor-passkey"]',
      );
      expect(
        rows[0].querySelector('[data-testid="two-factor-passkey-elsewhere"]')?.textContent,
      ).toContain('auth.two_factor.passkey_elsewhere');
      expect(rows[1].querySelector('[data-testid="two-factor-passkey-elsewhere"]')).toBeNull();
      expect(
        rows[2].querySelector('[data-testid="two-factor-passkey-elsewhere"]')?.textContent,
      ).toContain('auth.two_factor.passkey_gone');
    });

    it.each([
      [null, false],
      ['https://shop-pc.tail1234.ts.net', true],
    ])(
      'with the other addresses %s, says a passkey added here works here alone: %s',
      async (others, said) => {
        passkeyClient.otherAddresses = () => others;
        const { query } = await render(ready, [laptop]);

        expect(query('two-factor-passkeys-each-address') !== null).toBe(said);
      },
    );

    it('offers no switch over passkeys that no longer work here, and says it does nothing where it is on', async () => {
      const moved: PasskeySummary = { ...laptop, elsewhere: true, address: null };
      const off = await render({ ...ready, passkeysHere: 0, passkeysGone: 1 }, [moved]);

      expect(off.query('two-factor-passkey-sign-in-on')).toBeNull();
      expect(off.query('two-factor-passkey-sign-in-needs')).not.toBeNull();

      facade.me.update(
        (state) => state && { ...state, mfa: { ...state.mfa, passkeySignIn: true } },
      );
      await settle(off.fixture);

      expect(off.query('two-factor-passkey-sign-in-idle')).not.toBeNull();
      expect(off.query('two-factor-passkey-sign-in-off')).not.toBeNull();
    });

    it('says nothing of it where the installation offers no sign-in with a passkey alone', async () => {
      const older: PasskeySummary = { ...laptop, id: 'p0', name: 'Old key', discoverable: false };
      const rendered = await render({ ...ready, passkeySignInAllowed: false }, [older]);

      expect(rendered.query('two-factor-passkey')).not.toBeNull();
      expect(rendered.query('two-factor-passkey-not-alone')).toBeNull();
    });

    it('switches it on once who is at the screen is proven, says so, and offers to switch it off', async () => {
      const rendered = await render(ready, [laptop]);
      switches();
      facade.switchPasskeySignIn.mockResolvedValueOnce({ ok: false, error: 'step_up_required' });

      expect(rendered.query('two-factor-passkey-sign-in-state')?.textContent).toContain(
        'auth.two_factor.passkey_sign_in.off',
      );
      rendered.query<HTMLButtonElement>('two-factor-passkey-sign-in-on')?.click();
      await settle(rendered.fixture);

      expect(stepUp.request).toHaveBeenCalledWith('step_up.intro_factors');
      expect(facade.switchPasskeySignIn).toHaveBeenCalledTimes(2);
      expect(facade.switchPasskeySignIn).toHaveBeenLastCalledWith(true);
      expect(rendered.query('two-factor-passkey-sign-in-state')?.textContent).toContain(
        'auth.two_factor.passkey_sign_in.on',
      );
      expect(rendered.query('two-factor-passkey-sign-in-on')).toBeNull();
      expect(said()).toEqual([{ kind: 'success', key: 'auth.two_factor.passkey_sign_in.on_done' }]);

      rendered.query<HTMLButtonElement>('two-factor-passkey-sign-in-off')?.click();
      await settle(rendered.fixture);

      expect(facade.switchPasskeySignIn).toHaveBeenLastCalledWith(false);
      expect(rendered.query('two-factor-passkey-sign-in-on')).not.toBeNull();
      expect(said().map((toast) => toast.key)).toEqual([
        'auth.two_factor.passkey_sign_in.on_done',
        'auth.two_factor.passkey_sign_in.off_done',
      ]);
    });

    it('changes nothing and says nothing when the proof is declined', async () => {
      const rendered = await render(ready, [laptop]);
      stepUp.request.mockResolvedValue(false);
      facade.switchPasskeySignIn.mockResolvedValue({ ok: false, error: 'step_up_required' });

      rendered.query<HTMLButtonElement>('two-factor-passkey-sign-in-on')?.click();
      await settle(rendered.fixture);

      expect(facade.switchPasskeySignIn).toHaveBeenCalledTimes(1);
      expect(rendered.query('two-factor-passkey-sign-in-error')).toBeNull();
      expect(said()).toEqual([]);
    });

    it('says why the API refused to switch it on', async () => {
      const rendered = await render(ready, [laptop]);
      facade.switchPasskeySignIn.mockResolvedValue({
        ok: false,
        error: 'passkey_sign_in_needs_passkey',
      });

      rendered.query<HTMLButtonElement>('two-factor-passkey-sign-in-on')?.click();
      await settle(rendered.fixture);

      expect(rendered.query('two-factor-passkey-sign-in-error')?.textContent).toContain(
        'auth.two_factor.passkey_sign_in.refused.passkey_sign_in_needs_passkey',
      );
      expect(said()).toEqual([]);
    });

    it.each([
      ['no authenticator', { totp: false }],
      ['no passkey', { passkeys: 0 }],
    ])('offers no switch to an account with %s, and says what it takes', async (_, missing) => {
      const { query } = await render({ ...ready, ...missing }, []);

      expect(query('two-factor-passkey-sign-in-on')).toBeNull();
      expect(query('two-factor-passkey-sign-in-needs')?.textContent).toContain(
        'auth.two_factor.passkey_sign_in.needs',
      );
    });

    it('shows nothing where the installation does not allow it and it is off', async () => {
      const { query } = await render({ ...ready, passkeySignInAllowed: false }, [laptop]);

      expect(query('two-factor-passkey-sign-in')).toBeNull();
    });

    it('lets an account switch it off where it no longer works, and says why it does not', async () => {
      const { query } = await render(
        { ...ready, passkeySignIn: true, passkeySignInAllowed: false },
        [laptop],
      );

      expect(query('two-factor-passkey-sign-in-off')).not.toBeNull();
      expect(query('two-factor-passkey-sign-in-idle')?.textContent).toContain(
        'auth.two_factor.passkey_sign_in.idle',
      );
    });

    it('says one in force works as it should, with nothing more to do', async () => {
      const { query } = await render({ ...ready, passkeySignIn: true }, [laptop]);

      expect(query('two-factor-passkey-sign-in-idle')).toBeNull();
    });
  });
});
