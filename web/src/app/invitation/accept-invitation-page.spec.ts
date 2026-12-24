// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AcceptInvitationPage } from './accept-invitation-page';
import { InvitationFacade } from './invitation-facade';
import type { InvitationError, InvitationOffer } from './invitation-types';
import { provideStillAppearance } from '../shared/testing/appearance';
import { provideQuietFeedback, type RecordedFeedback } from '../shared/testing/feedback';
import { Feedback } from '../shared/feedback/feedback';
import { provideKnownPasswordRule } from '../shared/testing/password-rule';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      roles: { member: 'membre' },
      invitation: {
        title: 'Rejoindre une entreprise',
        offer: 'Invitation à rejoindre {{company}} en tant que {{role}}.',
        has_account: 'Cette adresse a déjà un compte.',
        join: "Rejoindre l'entreprise",
        display_name: 'Votre nom',
        password: 'Mot de passe',
        password_hint: '{{min}} caractères',
        password_too_short: 'Au moins {{min}} caractères.',
        errors: {
          too_many: 'Trop de tentatives avec ce lien : réessayez dans quelques minutes.',
          role_gone:
            'Le rôle de cette invitation n’existe plus dans l’entreprise. Demandez une nouvelle invitation.',
        },
        joined: '{{email}} a rejoint {{company}}.',
        submit: 'Créer mon compte',
        journal:
          'Ce que vous ferez chez {{company}} sera inscrit dans son journal d’activité. Voir',
      },
      legal: { pages: { privacy: 'Confidentialité' } },
      auth: {
        awaiting: {
          suspended: '{{company}} est suspendue. Contactez l’équipe de la plateforme.',
          refused: '{{company}} n’a pas été acceptée par l’équipe de la plateforme. Contactez-la.',
          reason: 'Motif :',
        },
      },
    });
  }
}

const offer: InvitationOffer = {
  email: 'stranger@example.test',
  companyName: 'Acme',
  roleName: 'member',
  expiresAt: '2026-09-16T10:00:00+00:00',
  hasAccount: false,
  companyRefused: false,
  companySuspended: false,
  companyReason: null,
};

describe('AcceptInvitationPage', () => {
  const current = signal<InvitationOffer | null>(offer);
  const failed = signal<InvitationError | null>(null);
  const invitation = {
    offer: current.asReadonly(),
    busy: signal(false).asReadonly(),
    error: failed.asReadonly(),
    forget: vi.fn(),
    load: vi.fn(),
    refresh: vi.fn(async () => undefined),
    accept: vi.fn(),
  };
  let fixture: ComponentFixture<AcceptInvitationPage>;

  const byTestId = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  const toasts = () => (TestBed.inject(Feedback) as RecordedFeedback).said;

  async function render(shown: InvitationOffer | null): Promise<void> {
    current.set(shown);
    TestBed.configureTestingModule({
      imports: [AcceptInvitationPage],
      providers: [
        provideKnownPasswordRule(),
        provideRouter([]),
        provideStillAppearance(),
        provideQuietFeedback(),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: InvitationFacade, useValue: invitation },
      ],
    });
    fixture = TestBed.createComponent(AcceptInvitationPage);
    fixture.componentRef.setInput('token', 'a-token');
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(() => {
    invitation.load.mockReset().mockResolvedValue(offer);
    invitation.accept.mockReset().mockResolvedValue(true);
    failed.set(null);
  });

  it('asks an address with no account for a name and a password', async () => {
    await render(offer);

    expect(byTestId('invitation-name')).not.toBeNull();
    expect(byTestId('invitation-password')).not.toBeNull();
    expect(byTestId('invitation-join')).toBeNull();
    // The name is typed at once: the cursor waits in it as the offer is drawn.
    expect(document.activeElement).toBe(byTestId('invitation-name'));
    // The length is the one the API answers, said before anything is sent.
    expect(byTestId('invitation-password')?.closest('mat-form-field')?.textContent).toContain(
      '12 caractères',
    );
  });

  it('takes no name made of spaces, and sends a name without what sits at its ends', async () => {
    await render(offer);
    vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
    const type = (testId: string, value: string): void => {
      const input = byTestId(testId) as HTMLInputElement;
      input.value = value;
      input.dispatchEvent(new Event('input'));
    };
    const submit = async (): Promise<void> => {
      fixture.nativeElement.querySelector('form').dispatchEvent(new Event('submit'));
      await fixture.whenStable();
      fixture.detectChanges();
    };

    type('invitation-name', ' \u00a0');
    type('invitation-password', 'a-long-enough-password');
    (document.activeElement as HTMLElement | null)?.blur();
    await submit();

    expect(invitation.accept).not.toHaveBeenCalled();
    expect(byTestId('invitation-name-error')).not.toBeNull();
    expect(document.activeElement).toBe(byTestId('invitation-name'));

    type('invitation-name', '  Sonia\u00a0');
    await submit();

    expect(invitation.accept).toHaveBeenCalledWith('a-token', 'Sonia', 'a-long-enough-password');
  });

  it('asks an address that has an account for nothing, and joins in one click', async () => {
    await render({ ...offer, hasAccount: true });
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);

    expect(byTestId('invitation-name')).toBeNull();
    expect(byTestId('invitation-password')).toBeNull();
    expect(byTestId('invitation-has-account')?.textContent).toContain('déjà un compte');
    byTestId('invitation-join')?.click();
    await new Promise((resolve) => setTimeout(resolve));

    expect(invitation.accept).toHaveBeenCalledWith('a-token');
    expect(navigate).toHaveBeenCalledWith('/login');
  });

  it.each([
    ['one that exists', true, 'invitation-join'],
    ['a new one', false, 'invitation-submit'],
  ])(
    'says who joined which company, the account being %s, since the sign-in it opens says nothing',
    async (_, hasAccount, button) => {
      // The session read again after joining takes the offer away: what is said was read before.
      invitation.accept.mockImplementation(async () => {
        current.set(null);
        return true;
      });
      await render({ ...offer, hasAccount });
      vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
      for (const [testId, value] of [
        ['invitation-name', 'Sonia'],
        ['invitation-password', 'a-long-enough-password'],
      ]) {
        const input = byTestId(testId) as HTMLInputElement | null;
        if (input === null) continue;
        input.value = value;
        input.dispatchEvent(new Event('input'));
      }
      byTestId(button)?.click();
      await new Promise((resolve) => setTimeout(resolve));

      expect(toasts()).toMatchObject([
        { key: 'invitation.joined', params: { email: 'stranger@example.test', company: 'Acme' } },
      ]);
    },
  );

  it('says nobody joined when the API refuses it', async () => {
    invitation.accept.mockResolvedValue(false);
    await render({ ...offer, hasAccount: true });
    byTestId('invitation-join')?.click();
    await new Promise((resolve) => setTimeout(resolve));

    expect(toasts()).toEqual([]);
  });

  // Signing in would say it; the page says it first, with the reason and whom to ask, above the form it still offers.
  it.each([
    [{ companyRefused: true }, 'n’a pas été acceptée par l’équipe de la plateforme'],
    [{ companySuspended: true }, 'est suspendue. Contactez l’équipe de la plateforme'],
  ])('says before its form a company the platform closed (%o)', async (closed, said) => {
    await render({ ...offer, ...closed, companyReason: 'Matricule introuvable' });

    const notice = byTestId('invitation-company-closed');
    expect(notice?.textContent).toContain(`Acme ${said}`);
    expect(byTestId('invitation-company-reason')?.textContent).toContain(
      'Motif : Matricule introuvable',
    );
    const form = byTestId('invitation-name');
    expect(
      form !== null &&
        notice !== null &&
        (notice.compareDocumentPosition(form) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0,
    ).toBe(true);
  });

  it('says nothing of an open company, nor a reason it was not given', async () => {
    await render(offer);
    expect(byTestId('invitation-company-closed')).toBeNull();

    TestBed.resetTestingModule();
    await render({ ...offer, companyRefused: true });
    expect(byTestId('invitation-company-closed')).not.toBeNull();
    expect(byTestId('invitation-company-reason')).toBeNull();
  });

  it('tells whoever joins, before they do, that what they do is kept in the journal', async () => {
    await render(offer);

    expect(byTestId('invitation-journal')?.textContent).toContain(
      'Ce que vous ferez chez Acme sera inscrit dans son journal d’activité',
    );
    expect(byTestId('invitation-privacy')?.getAttribute('href')).toBe('/legal/privacy');
  });
  it('leads back to the sign-in from a link that is no longer valid, as the other signed-out screens do', async () => {
    // It said the link was not valid and offered nothing (sweep 2026-10-09).
    invitation.load.mockResolvedValue(null);
    await render(null);

    expect(byTestId('invitation-error')).not.toBeNull();
    expect(byTestId('invitation-back')?.getAttribute('href')).toBe('/login');
  });

  // Row 196: a client past the link's budget is told to wait, and nothing about the link; the way back stays.
  it('says too many attempts were made, without a word about the link, and leads back to the sign-in', async () => {
    invitation.load.mockResolvedValue(null);
    failed.set('too_many');
    await render(null);

    expect(byTestId('invitation-error')?.textContent?.trim()).toBe(
      'Trop de tentatives avec ce lien : réessayez dans quelques minutes.',
    );
    expect(byTestId('invitation-password')).toBeNull();
    expect(byTestId('invitation-back')?.getAttribute('href')).toBe('/login');
  });

  it('reads the link again when the server could not be reached, and offers no « Réessayer » for a link past use', async () => {
    invitation.load.mockResolvedValue(null);
    failed.set('network');
    await render(null);
    const before = invitation.load.mock.calls.length;

    byTestId('invitation-retry')!.click();
    expect(invitation.load).toHaveBeenCalledTimes(before + 1);
    expect(invitation.load).toHaveBeenLastCalledWith('a-token');

    failed.set('not_usable');
    fixture.detectChanges();
    expect(byTestId('invitation-error')).not.toBeNull();
    expect(byTestId('invitation-retry')).toBeNull();
  });

  it('says the role it was sent for has gone and to ask for a new invitation', async () => {
    invitation.load.mockResolvedValue(null);
    failed.set('role_gone');
    await render(null);

    expect(byTestId('invitation-error')?.textContent?.trim()).toBe(
      'Le rôle de cette invitation n’existe plus dans l’entreprise. Demandez une nouvelle invitation.',
    );
    expect(byTestId('invitation-back')?.getAttribute('href')).toBe('/login');
  });

  it.each([false, true])(
    'leads back to the sign-in beside an offer too (an account already: %s), for whoever does not mean to join',
    async (hasAccount) => {
      await render({ ...offer, hasAccount });

      expect(byTestId('invitation-back')?.getAttribute('href')).toBe('/login');
    },
  );
});
