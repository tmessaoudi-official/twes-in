// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import type { FormControl } from '@angular/forms';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { FinishSignupPage } from './finish-signup-page';
import { SignupFacade } from './signup-facade';
import type { SignupAvailability, SignupCompleted, SignupError } from './signup-types';
import { provideStillAppearance } from '../shared/testing/appearance';
import { provideQuietFeedback } from '../shared/testing/feedback';
import { provideKnownPasswordRule } from '../shared/testing/password-rule';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      import: {
        rejections: { company_name_taken: 'Ce nom est déjà pris : choisissez-en un autre.' },
      },
      signup: {
        finish: {
          title: 'Terminer l’inscription',
          display_name: 'Votre nom',
          password: 'Mot de passe',
          password_hint: '{{min}} caractères au moins',
          password_too_short: 'Trop court : {{min}} au moins',
          company_name: 'Nom de l’entreprise',
          country: 'Pays',
          timezone: 'Fuseau horaire',
          submit: 'Créer mon compte',
          required: 'Obligatoire',
          ready: 'Votre compte est prêt.',
          pending: 'Un opérateur doit approuver {{company}}.',
          active: '{{company}} est prête.',
          errors: {
            not_usable: 'Lien invalide',
            refused: 'Refusé',
            too_many: 'Trop',
            network: 'Injoignable',
          },
        },
        back_to_login: 'Se connecter',
      },
    });
  }
}

describe('FinishSignupPage', () => {
  const availability = signal<SignupAvailability | null>({
    enabled: true,
    countries: ['FR', 'TN'],
  });
  const availabilityUnread = signal<SignupError | null>(null);
  const linkEmail = signal<string | null>('new@example.test');
  const completed = signal<SignupCompleted | null>(null);
  const busy = signal(false);
  const error = signal<SignupError | null>(null);
  const facade = {
    availability,
    availabilityUnread,
    linkEmail,
    completed,
    busy,
    error,
    loadAvailability: vi.fn(),
    loadLink: vi.fn(),
    complete: vi.fn(),
    forget: vi.fn(),
  };

  beforeEach(async () => {
    availability.set({ enabled: true, countries: ['FR', 'TN'] });
    availabilityUnread.set(null);
    linkEmail.set('new@example.test');
    completed.set(null);
    busy.set(false);
    error.set(null);
    facade.loadAvailability.mockReset();
    facade.loadLink.mockReset();
    facade.complete.mockReset().mockImplementation(async () => {
      const done = { companyName: 'Nouvelle Société', companyStatus: 'pending' };
      completed.set(done);
      return { kept: done };
    });
    await TestBed.configureTestingModule({
      imports: [FinishSignupPage],
      providers: [
        provideKnownPasswordRule(),
        provideRouter([]),
        { provide: SignupFacade, useValue: facade },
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

  async function render() {
    const fixture = TestBed.createComponent(FinishSignupPage);
    fixture.componentRef.setInput('token', 'a-token');
    await fixture.whenStable();
    const el = fixture.nativeElement as HTMLElement;
    const query = <T extends HTMLElement>(id: string) =>
      el.querySelector<T>(`[data-testid="${id}"]`);
    return { fixture, el, query };
  }

  function type(input: HTMLInputElement, value: string) {
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }

  it('reads the link and shows the address it was sent to', async () => {
    const { query } = await render();

    expect(facade.loadLink).toHaveBeenCalledWith('a-token');
    expect(facade.loadAvailability).toHaveBeenCalled();
    expect(query('signup-finish-email')?.textContent).toContain('new@example.test');
    // The first thing asked, the name, takes the cursor as the form appears.
    expect(document.activeElement).toBe(query('signup-name'));
  });

  // A country named one way everywhere (ruled 2026-10-29): its flag and the browser's name for it.
  it('offers each country by its flag and its name', async () => {
    const { fixture } = await render();
    const options = (
      fixture.componentInstance as unknown as {
        countryOptions(): readonly { value: string; label: string }[];
      }
    ).countryOptions();
    expect(options.find((option) => option.value === 'TN')?.label).toBe(
      '\u{1F1F9}\u{1F1F3} Tunisie',
    );
  });

  it('says the countries could not be read, and reads them again without losing what is typed', async () => {
    availability.set(null);
    availabilityUnread.set('network');
    const { fixture, query } = await render();
    type(query<HTMLInputElement>('signup-name')!, 'Nadia');
    expect(query('signup-countries-unread')).not.toBeNull();

    facade.loadAvailability.mockReset().mockImplementation(async () => {
      availabilityUnread.set(null);
      availability.set({ enabled: true, countries: ['TN'] });
    });
    query<HTMLButtonElement>('signup-countries-retry')!.click();
    await fixture.whenStable();

    expect(facade.loadAvailability).toHaveBeenCalledOnce();
    expect(query('signup-countries-unread')).toBeNull();
    expect(query<HTMLInputElement>('signup-name')?.value).toBe('Nadia');
  });

  it('finishes with what was typed, in the browser time zone unless another is chosen', async () => {
    const { fixture, query } = await render();

    expect(query<HTMLInputElement>('signup-timezone')!.value).toBe(
      Intl.DateTimeFormat().resolvedOptions().timeZone,
    );
    type(query<HTMLInputElement>('signup-name')!, 'Nadia');
    type(query<HTMLInputElement>('signup-password')!, 'a-long-enough-password');
    type(query<HTMLInputElement>('signup-company')!, 'Nouvelle Société');
    type(query<HTMLInputElement>('signup-timezone')!, 'Africa/Tunis');
    // The country select is set through its control, as a person picking an option would.
    (
      fixture.componentInstance as unknown as {
        form: { controls: { countryCode: { setValue(v: string): void } } };
      }
    ).form.controls.countryCode.setValue('TN');
    query<HTMLFormElement>('signup-finish-form')!.dispatchEvent(new Event('submit'));
    await fixture.whenStable();

    expect(facade.complete).toHaveBeenCalledWith('a-token', {
      displayName: 'Nadia',
      password: 'a-long-enough-password',
      companyName: 'Nouvelle Société',
      countryCode: 'TN',
      timezone: 'Africa/Tunis',
    });
    expect(query('signup-completed')).not.toBeNull();
    expect(query('signup-completed-pending')?.textContent).toContain('Nouvelle Société');
    expect(query<HTMLAnchorElement>('signup-login')?.getAttribute('href')).toBe('/login');
  });

  it('takes neither a name nor a company made of spaces', async () => {
    const { fixture, query } = await render();
    const form = (
      fixture.componentInstance as unknown as {
        form: { controls: Record<'displayName' | 'companyName', FormControl<string>> };
      }
    ).form;

    type(query<HTMLInputElement>('signup-name')!, ' ');
    type(query<HTMLInputElement>('signup-company')!, '\u00a0');

    expect(form.controls.displayName.hasError('required')).toBe(true);
    expect(form.controls.companyName.hasError('required')).toBe(true);
  });

  it('says a refused finish under the field it names, which the next keystroke clears', async () => {
    facade.complete.mockResolvedValueOnce({
      refused: [{ field: 'companyName', reason: 'company_name_taken', params: {} }],
    });
    const { fixture, query } = await render();
    type(query<HTMLInputElement>('signup-name')!, 'Nadia');
    type(query<HTMLInputElement>('signup-password')!, 'a-long-enough-password');
    type(query<HTMLInputElement>('signup-company')!, 'Nouvelle Société');
    (
      fixture.componentInstance as unknown as {
        form: { controls: { countryCode: { setValue(v: string): void } } };
      }
    ).form.controls.countryCode.setValue('TN');
    query<HTMLFormElement>('signup-finish-form')!.dispatchEvent(new Event('submit'));
    await fixture.whenStable();
    fixture.detectChanges();

    expect(query('signup-company-error')?.textContent?.trim()).toBe(
      'Ce nom est déjà pris : choisissez-en un autre.',
    );
    expect(query('signup-finish-error')).toBeNull();
    expect(document.activeElement).toBe(query('signup-company'));

    type(query<HTMLInputElement>('signup-company')!, 'Nouvelle Société Sfax');
    fixture.detectChanges();
    expect(query('signup-company-error')).toBeNull();
  });

  it('refuses a short password before asking', async () => {
    const { fixture, query } = await render();
    fixture.detectChanges();
    // The length is the one the API answers, said under the field before anything is typed.
    expect(fixture.nativeElement.textContent).toContain('12 caractères au moins');

    type(query<HTMLInputElement>('signup-name')!, 'Nadia');
    type(query<HTMLInputElement>('signup-password')!, 'short');
    type(query<HTMLInputElement>('signup-company')!, 'Nouvelle Société');
    await fixture.whenStable();
    query<HTMLFormElement>('signup-finish-form')!.dispatchEvent(new Event('submit'));
    await fixture.whenStable();
    fixture.detectChanges();

    expect(facade.complete).not.toHaveBeenCalled();
    expect(query('signup-password-error')?.textContent).toContain('Trop court : 12 au moins');
    expect(document.activeElement).toBe(query('signup-password'));
  });

  it('reads the link again when the server could not be reached, and offers no « Réessayer » for a link past use', async () => {
    linkEmail.set(null);
    error.set('network');
    const { fixture, query } = await render();
    const before = facade.loadLink.mock.calls.length;

    query('signup-link-retry')!.click();
    expect(facade.loadLink).toHaveBeenCalledTimes(before + 1);
    expect(facade.loadLink).toHaveBeenLastCalledWith('a-token');

    error.set('not_usable');
    await fixture.whenStable();
    expect(query('signup-link-retry')).toBeNull();
  });

  it('says a link that cannot be used cannot, and offers nothing to fill in', async () => {
    linkEmail.set(null);
    error.set('not_usable');

    const { query } = await render();

    expect(query('signup-link-error')?.textContent).toContain('Lien invalide');
    expect(query('signup-finish-form')).toBeNull();
    expect(query('signup-finish-back')?.getAttribute('href')).toBe('/login');
  });

  it('leads back to the sign-in from the form too, for whoever opened the link and changed their mind', async () => {
    const { query } = await render();

    expect(query('signup-finish-form')).not.toBeNull();
    expect(query('signup-finish-back')?.getAttribute('href')).toBe('/login');
  });
});
