// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, signal } from '@angular/core';
import { type ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MatDialogRef } from '@angular/material/dialog';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  type TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import type { ProofAsked } from '../shared/step-up/step-up-proof';
import { AuthFacade } from './auth-facade';
import { SignInAgain } from './sign-in-again';
import { SignInAgainDialog } from './sign-in-again-dialog';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      auth: { mfa: { recovery_hint: 'Un code de secours fonctionne aussi.' } },
      step_up: {
        password: 'Mot de passe',
        code: 'Code',
        cancel: 'Annuler',
        errors: { refused: 'Mauvais mot de passe.', code_owed: 'Saisissez aussi le code.' },
      },
      session_again: {
        title: 'Session finie',
        unsaved: 'Non enregistré.',
        sign_in: 'Me reconnecter ici',
        stay: 'Rester',
        leave: 'Quitter',
        intro: 'Avec le compte :',
        confirm: 'Me reconnecter',
      },
    });
  }
}

describe('SignInAgainDialog', () => {
  const close = vi.fn();
  const again = { begin: vi.fn(), withPassword: vi.fn(), withPasskey: vi.fn() };
  const asked = signal<ProofAsked>({ passkey: false, code: false, password: true });
  const me = signal({
    user: { id: 'u1', email: 'owner@example.test', demo: false },
    company: { id: 'c1' },
  });
  let fixture: ComponentFixture<SignInAgainDialog>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  function type(value: string, testId = 'again-password'): void {
    const input = q(testId) as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }

  beforeEach(async () => {
    vi.clearAllMocks();
    asked.set({ passkey: false, code: false, password: true });
    TestBed.configureTestingModule({
      imports: [SignInAgainDialog],
      providers: [
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: MatDialogRef, useValue: { close } },
        {
          provide: AuthFacade,
          useValue: {
            me: computed(() => me()),
            proofAsked: asked.asReadonly(),
            passkeySupported: () => false,
          },
        },
        provideRouter([]),
      ],
    });
    TestBed.overrideComponent(SignInAgainDialog, {
      set: { providers: [{ provide: SignInAgain, useValue: again }] },
    });
    fixture = TestBed.createComponent(SignInAgainDialog);
    await settle();
  });

  it('asks first, naming what is unsaved, and remembers whose session lapsed', () => {
    expect(q('again-unsaved')?.textContent?.trim()).toBe('Non enregistré.');
    expect(q('again-password')).toBeNull();
    expect(again.begin).toHaveBeenCalledWith({
      userId: 'u1',
      email: 'owner@example.test',
      companyId: 'c1',
    });
  });

  it.each([
    ['again-stay', 'stay'],
    ['again-leave', 'leave'],
  ])('answers %s with %s', (testId, answer) => {
    q(testId)!.click();

    expect(close).toHaveBeenCalledWith(answer);
  });

  it('signs in again over the page with the account’s password, naming the account', async () => {
    again.withPassword.mockResolvedValue('resumed');
    q('again-sign-in')!.click();
    await settle();
    expect(q('again-email')?.textContent?.trim()).toBe('owner@example.test');

    type('le-bon');
    q('again-confirm')!.click();
    await vi.waitFor(() => expect(close).toHaveBeenCalledWith('resumed'));

    expect(again.withPassword).toHaveBeenCalledWith('le-bon', null);
  });

  it('stays open on a refusal, asks the owed code, and closes with how the sign-in ended', async () => {
    q('again-sign-in')!.click();
    await settle();
    again.withPassword.mockResolvedValueOnce('code_owed');
    type('le-bon');
    q('again-confirm')!.click();
    // The dialog reads the sign-in's end before the form does: one more turn than settle() waits for.
    await vi.waitFor(async () => {
      await settle();
      expect(q('again-error')?.textContent).toContain('Saisissez aussi le code.');
    });
    expect(close).not.toHaveBeenCalled();

    again.withPassword.mockResolvedValueOnce('elsewhere');
    type('123456', 'again-code');
    q('again-confirm')!.click();
    await vi.waitFor(() => expect(close).toHaveBeenCalledWith('elsewhere'));

    expect(again.withPassword).toHaveBeenLastCalledWith('le-bon', '123456');
  });

  it('goes back to the question when the sign-in is given up', async () => {
    q('again-sign-in')!.click();
    await settle();
    q('again-cancel')!.click();
    await settle();

    expect(close).not.toHaveBeenCalled();
    expect(q('again-unsaved')).not.toBeNull();
  });

  it('asks the password of an account its passkey alone proves, since a sign-in starts with it', async () => {
    // What the step-up asks is read as the dialog opens.
    asked.set({ passkey: true, code: false, password: false });
    fixture = TestBed.createComponent(SignInAgainDialog);
    await settle();
    q('again-sign-in')!.click();
    await settle();

    expect(q('again-password')).not.toBeNull();
    expect(q('again-passkey-only')).toBeNull();
  });
});
