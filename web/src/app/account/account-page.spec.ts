// SPDX-License-Identifier: AGPL-3.0-or-later

import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import type { MfaStatus } from '../auth/auth-types';
import { CompanyFacade } from '../company/company-facade';
import type { CompanyOption } from '../company/company-types';
import { LanguageFacade } from '../shared/i18n/language-facade';
import { ThemeFacade } from '../shared/theme/theme-facade';
import { DEFAULT_SHORTCUTS } from '../shared/actions/shortcuts';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { PRESENTATION } from '../shared/settings/settings-registry';
import { ScanGap } from '../shared/scan/scan-gap';
import { ScanMinLength } from '../shared/scan/scan-min-length';
import { Feedback } from '../shared/feedback/feedback';
import { provideQuietFeedback, RecordedFeedback } from '../shared/testing/feedback';
import { provideKnownPasswordRule } from '../shared/testing/password-rule';
import { NotificationsFacade } from '../notifications/notifications-facade';
import { AccountPage } from './account-page';
import { NotificationChoicesApi } from './notification-choices-api';
import { PasskeyClient } from '../auth/passkey-client';
import { MatDialog } from '@angular/material/dialog';
import { AccountEmailApi } from './account-email-api';
import { AccountDeletionApi } from './account-deletion-api';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      appearance: { text_sizes: { '100': '100 %', '112': '112 %', '125': '125 %' } },
      shell: {
        soon: 'Bientôt',
        shortcuts: {
          search: 'Rechercher',
          create: 'Ouvrir « Créer »',
          new: 'Nouveau document',
          next: 'Étape suivante',
        },
      },
      account: {
        title: 'Mon compte',
        tabs: {
          security: 'Sécurité',
          preferences: 'Préférences',
          device: 'Cet appareil',
          notifications: 'Notifications',
        },
        scanner: {
          min_length_option: '{{count}}',
          min_length_default: '{{count}} (par défaut)',
          min_length_reset: 'Revenir à {{count}} caractères',
        },
        display: 'Affichage',
        language: 'Langue',
        scheme: 'Thème',
        density: 'Densité',
        date_format: 'Format des dates',
        number_format: 'Format des nombres',
        format_preview: 'Aperçu : {{ day }} · {{ amount }}',
        coming: 'Ce qui arrive',
        show_coming: 'Montrer ce qui arrive',
        company_at_sign_in: 'Entreprise à l’ouverture',
        company_at_sign_in_on: 'Toujours ouvrir la même entreprise',
        company_at_sign_in_off: 'La dernière entreprise utilisée s’ouvre.',
        company_at_sign_in_pick: 'Entreprise',
        shortcuts: 'Raccourcis clavier',
        shortcuts_intro: 'Une touche, sans modificateur.',
        shortcuts_restore: 'Rétablir',
        shortcut_refused: {
          length: 'Une seule touche.',
          browser: 'Le navigateur utilise cette touche.',
          interface: 'Déjà utilisée partout.',
          screen: 'Une page utilise cette touche.',
          count: 'Réservée au nombre avant un scan.',
          taken: 'Déjà donnée à une autre action.',
        },
        text_size: 'Taille du texte',
        text_size_hint: 'Sur cet appareil seulement : chaque appareil garde la sienne.',
        two_factor: 'Vérification en deux étapes',
        two_factor_on: 'Activée',
        two_factor_off: 'Désactivée',
        two_factor_manage: 'Gérer',
        notifications: {
          title: 'Ce que la cloche compte',
          account: 'Votre compte',
          kind: 'Notification',
          bell: 'Cloche',
        },
      },
      settings: {
        choices: {
          presentation: {
            scheme: { auto: 'Automatique', light: 'Clair', dark: 'Sombre' },
            'theme-preset': { calme: 'Calme', vif: 'Vif' },
            density: { comfortable: 'Confortable', compact: 'Compacte' },
            'date-format': { auto: 'Selon la langue', ymd: '2026-12-31' },
            'number-format': { auto: 'Selon la langue', 'comma-dot': '1,234.56' },
          },
        },
      },
    });
  }
}

const acme: CompanyOption = {
  id: 'c1',
  name: 'Acme',
  status: 'active',
  role: 'owner',
  pinned: false,
  logoVersion: null,
  supportAccessUntil: null,
  supportAccessReason: null,
  access: 'full',
};
const globex: CompanyOption = {
  id: 'c2',
  name: 'Globex',
  status: 'active',
  role: 'member',
  pinned: false,
  logoVersion: null,
  supportAccessUntil: null,
  supportAccessReason: null,
  access: 'full',
};

// docs/SPEC.md § 7, 2026-09-25 17:22 and the round-6 account boards: one page for the person's own account, where
// the display choices, « Montrer ce qui arrive » and « Entreprise à l’ouverture » are set.
describe('AccountPage', () => {
  const preference = signal<'auto' | 'light' | 'dark'>('auto');
  const density = signal<'comfortable' | 'compact'>('comfortable');
  const showComing = signal(true);
  const themePreset = signal<'calme' | 'vif'>('vif');
  const textSize = signal<'100' | '112' | '125'>('100');
  const theme = {
    preference,
    themePreset,
    textSize,
    setTextSize: vi.fn(),
    density,
    showComing,
    setScheme: vi.fn(),
    setThemePreset: vi.fn(),
    setDensity: vi.fn(),
    setShowComing: vi.fn(),
  };
  const language = { current: signal<'fr' | 'en'>('fr'), use: vi.fn() };
  const companies = signal<readonly CompanyOption[]>([acme, globex]);
  const company = {
    companies,
    current: signal({ id: 'c1', name: 'Acme', role: 'owner' }),
    error: signal<string | null>(null),
    load: vi.fn(),
    pinAtSignIn: vi.fn(),
  };
  const me = signal<{
    mfa: MfaStatus;
    user: { demo: boolean; displayName: string; email: string };
  }>({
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
    user: { demo: false, displayName: 'Nadia', email: 'nadia@exemple.tn' },
  });
  const modules = signal<readonly string[]>(['scanning']);
  const closed = signal(false);
  const auth = {
    me,
    companyClosed: () => closed(),
    changePassword: vi.fn(),
    sessionEnded: vi.fn(),
    isPlatformOperator: () => false,
    hasModule: (module: string) => modules().includes(module),
  };
  const notificationChoices = { list: vi.fn(), change: vi.fn() };
  let fixture: ComponentFixture<AccountPage>;

  async function render(tab?: string): Promise<HTMLElement> {
    await TestBed.configureTestingModule({
      imports: [AccountPage],
      providers: [
        provideRouter([]),
        provideTranslateService({
          fallbackLang: 'fr',
          loader: provideTranslateLoader(StaticLoader),
        }),
        { provide: ThemeFacade, useValue: theme },
        { provide: LanguageFacade, useValue: language },
        { provide: CompanyFacade, useValue: company },
        ...provideQuietFeedback(),
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useValue: { me: signal(null) } },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        { provide: NotificationChoicesApi, useValue: notificationChoices },
        { provide: AccountEmailApi, useValue: { waiting: async () => null } },
        { provide: NotificationsFacade, useValue: { refresh: vi.fn() } },
        provideKnownPasswordRule(),
      ],
    }).compileComponents();
    fixture = TestBed.createComponent(AccountPage);
    if (tab !== undefined) fixture.componentRef.setInput('tab', tab);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  const byTestId = (root: HTMLElement, id: string) =>
    root.querySelector<HTMLElement>(`[data-testid="${id}"]`);

  /** A Select as a person uses it: opened, then the option taken. Its panel hangs off the body, not the page. */
  async function choose(root: HTMLElement, id: string, value: string): Promise<void> {
    byTestId(root, id)!.click();
    await fixture.whenStable();
    fixture.detectChanges();
    const option = Array.from(document.body.querySelectorAll<HTMLElement>('[role="option"]')).find(
      (each) => each.getAttribute('data-testid')?.endsWith(`-option-${value}`),
    );
    expect(option, `${id} offers ${value}`).toBeDefined();
    option!.click();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  /** What a Select shows as chosen. */
  const shownIn = (root: HTMLElement, id: string): string =>
    (byTestId(root, id)?.textContent ?? '').replace(/expand_more/, '').trim();

  /** The values a Select offers, in order: opened, read from its options' test ids, closed. */
  async function offeredBy(root: HTMLElement, id: string): Promise<string[]> {
    byTestId(root, id)!.click();
    await fixture.whenStable();
    fixture.detectChanges();
    const listbox = document.body.querySelector('[role="listbox"]');
    const values = Array.from(listbox?.querySelectorAll('[role="option"]') ?? []).map((option) =>
      (option.getAttribute('data-testid') ?? '').replace(/^.*-option-/, ''),
    );
    listbox?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    await fixture.whenStable();
    fixture.detectChanges();
    return values;
  }

  afterEach(() => {
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  beforeEach(() => {
    preference.set('auto');
    density.set('comfortable');
    showComing.set(true);
    companies.set([acme, globex]);
    me.set({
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
      user: { demo: false, displayName: 'Nadia', email: 'nadia@exemple.tn' },
    });
    for (const fn of [
      theme.setScheme,
      theme.setDensity,
      theme.setShowComing,
      language.use,
      company.load,
      company.pinAtSignIn,
    ]) {
      fn.mockReset();
    }
    company.pinAtSignIn.mockResolvedValue(true);
    modules.set(['scanning']);
    closed.set(false);
    notificationChoices.list.mockResolvedValue([
      { companyId: 'c1', companyName: 'Acme', type: 'stock.low', bell: true, email: true },
    ]);
  });

  it('names its four tabs, none of them « Bientôt » any longer', async () => {
    const root = await render();
    const labels = [...root.querySelectorAll('[role="tab"]')].map((tab) =>
      tab.textContent?.replace(/\s+/g, ' ').trim(),
    );
    expect(labels).toEqual(['Sécurité', 'Préférences', 'Cet appareil', 'Notifications']);
    expect(root.querySelector('.twes-soon')).toBeNull();
  });

  it('shows only « Sécurité » while the company is shut, since every other tab reads the company', async () => {
    // Out of the shell, the preferences and the bell's choices answer the shut company's refusal.
    closed.set(true);
    const root = await render('preferences');
    const labels = [...root.querySelectorAll('[role="tab"]')].map((tab) =>
      tab.textContent?.replace(/\s+/g, ' ').trim(),
    );
    expect(labels).toEqual(['Sécurité']);
    expect(root.querySelector('app-connected-devices')).not.toBeNull();
    expect(root.querySelector('app-account-deletion')).not.toBeNull();
  });

  it('opens « Notifications » on what the bell counts, company by company', async () => {
    const root = await render('notifications');
    expect(byTestId(root, 'notification-choices')).not.toBeNull();
    expect(byTestId(root, 'notification-group-c1')?.textContent).toContain('Acme');
  });

  it('says whether the two-step check is on, and leads to where it is managed', async () => {
    const root = await render('security');
    expect(byTestId(root, 'account-two-factor')?.textContent).toContain('Activée');
    expect(byTestId(root, 'account-two-factor-manage')?.getAttribute('href')).toBe('/two-factor');

    me.set({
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
      user: { demo: false, displayName: 'Nadia', email: 'nadia@exemple.tn' },
    });
    fixture.detectChanges();
    expect(byTestId(root, 'account-two-factor')?.textContent).toContain('Désactivée');
  });

  // One lost phone away from a locked account: Sécurité says so in words, and its action leads to the two-step page.
  it('warns an account its authenticator alone holds, and its action opens the two-step page', async () => {
    me.set({
      mfa: {
        enrolled: true,
        required: true,
        totp: true,
        passkeys: 0,
        recoveryCodes: 3,
        passkeySignIn: false,
        passkeySignInAllowed: false,
        passkeysHere: 0,
        passkeysGone: 0,
      },
      user: { demo: false, displayName: 'Nadia', email: 'nadia@exemple.tn' },
    });
    // A browser that can make a passkey here, so the warning offers to add one.
    TestBed.overrideProvider(PasskeyClient, {
      useValue: { supported: () => true, elsewhere: () => null, otherAddresses: () => null },
    });
    const root = await render('security');
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);

    expect(byTestId(root, 'mfa-lockout-said')?.textContent).toContain('mfa_lockout.single_device');
    expect(byTestId(root, 'mfa-lockout-required')?.textContent).toContain('mfa_lockout.required');
    // Each action lands on its own field there, never at the page's top to be pressed again.
    byTestId(root, 'mfa-lockout-new-codes')!.click();
    expect(navigate).toHaveBeenCalledWith('/two-factor?to=codes');
    byTestId(root, 'mfa-lockout-add-passkey')!.click();
    expect(navigate).toHaveBeenLastCalledWith('/two-factor?to=passkey');

    me.set({
      mfa: {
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
      user: { demo: false, displayName: 'Nadia', email: 'nadia@exemple.tn' },
    });
    fixture.detectChanges();
    expect(byTestId(root, 'mfa-lockout')).toBeNull();
  });

  it('offers a demo visitor no password, second factor nor deletion of the account, which the API refuses', async () => {
    me.set({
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
      user: { demo: true, displayName: 'Nadia', email: 'nadia@exemple.tn' },
    });
    const root = await render('security');

    expect(byTestId(root, 'account-two-factor')).toBeNull();
    expect(root.querySelector('app-account-name')).toBeNull();
    expect(root.querySelector('app-account-email')).toBeNull();
    expect(byTestId(root, 'account-password')).toBeNull();
    expect(root.querySelector('app-account-deletion')).toBeNull();
    expect(root.querySelector('app-connected-devices')).not.toBeNull();
  });

  it('keeps all four tabs with what is coming hidden, since none of them is still to come', async () => {
    showComing.set(false);
    const root = await render();
    const labels = [...root.querySelectorAll('[role="tab"]')].map((tab) =>
      tab.textContent?.replace(/\s+/g, ' ').trim(),
    );
    expect(labels).toEqual(['Sécurité', 'Préférences', 'Cet appareil', 'Notifications']);
  });

  it('opens the first tab when the address names one that is hidden', async () => {
    modules.set([]);
    const root = await render('device');
    const selected = root.querySelector('[role="tab"][aria-selected="true"]');
    expect(selected?.textContent?.replace(/\s+/g, ' ').trim()).toBe('Sécurité');
  });

  describe('changing the password', () => {
    function fill(root: HTMLElement, id: string, value: string): void {
      const input = byTestId(root, id) as HTMLInputElement;
      input.value = value;
      input.dispatchEvent(new Event('input'));
    }
    async function submit(root: HTMLElement, current: string, next: string, again: string) {
      fill(root, 'account-password-current', current);
      fill(root, 'account-password-new', next);
      fill(root, 'account-password-again', again);
      fixture.detectChanges();
      byTestId(root, 'account-password-submit')!.click();
      await fixture.whenStable();
      fixture.detectChanges();
    }

    it('labels each field above it, as every other form does, and says the length rule under the new one', async () => {
      // Audit 2026-10-06 V-23 (b): the labels sat inside the fields, and on a phone the rule was cut off.
      const root = await render('security');
      for (const id of [
        'account-password-current',
        'account-password-new',
        'account-password-again',
      ]) {
        const input = byTestId(root, id) as HTMLInputElement;
        const label = root.querySelector(`label[for="${input.id}"]`);
        expect(input.id, id).not.toBe('');
        expect(label?.closest('mat-form-field'), id).toBeNull();
      }
      expect(root.querySelector('[data-testid="account-password"] mat-label')).toBeNull();
      expect(
        byTestId(root, 'account-password-new')?.closest('mat-form-field')?.querySelector('mat-hint')
          ?.textContent,
      ).toContain('account.password.new_hint');
    });

    it('asks for the current password and the new one twice, and refuses two that differ without asking the API', async () => {
      const root = await render('security');

      await submit(root, 'ancien-mot-de-passe', 'nouveau-mot-de-passe', 'autre-mot-de-passe');

      expect(auth.changePassword).not.toHaveBeenCalled();
      // Said under the second entry, which takes the cursor, as a refused field says it.
      expect(byTestId(root, 'account-password-again-error')?.textContent).toContain('mismatch');
      expect(byTestId(root, 'account-password-problem')).toBeNull();
      expect(document.activeElement).toBe(byTestId(root, 'account-password-again'));
      // What was typed stays, and leaving or reloading the page is held while it is there.
      expect(TestBed.inject(UnsavedChanges).count()).toBe(3);
    });

    // Row 215: the length the API holds a new password to was said only once the API had refused it.
    it('says a new password shorter than the API takes under it once left, and sends nothing', async () => {
      const root = await render('security');
      const next = byTestId(root, 'account-password-new') as HTMLInputElement;

      fill(root, 'account-password-new', 'mot de pas𝒆');
      fixture.detectChanges();
      expect(byTestId(root, 'account-password-new-error')).toBeNull();
      next.dispatchEvent(new Event('blur'));
      fixture.detectChanges();
      expect(byTestId(root, 'account-password-new-error')?.textContent).toContain('too_short');
      expect(next.closest('mat-form-field')?.classList.contains('mat-form-field-invalid')).toBe(
        true,
      );

      await submit(root, 'ancien-mot-de-passe', 'court', 'court');
      expect(auth.changePassword).not.toHaveBeenCalled();
      expect(document.activeElement).toBe(next);

      fill(root, 'account-password-new', 'mot de passe');
      fixture.detectChanges();
      expect(byTestId(root, 'account-password-new-error')).toBeNull();
    });

    it('changes it, says so and goes to the sign-in page, since every session ended', async () => {
      auth.changePassword.mockResolvedValue('changed');
      const root = await render('security');
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);

      await submit(root, 'ancien-mot-de-passe', 'nouveau-mot-de-passe', 'nouveau-mot-de-passe');

      expect(auth.changePassword).toHaveBeenCalledWith(
        'ancien-mot-de-passe',
        'nouveau-mot-de-passe',
      );
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([
        { kind: 'success', key: 'account.password.changed', params: undefined },
      ]);
      expect(navigate).toHaveBeenCalledWith('/login');
      // Emptied before going, so the way to the sign-in page asks nothing.
      expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
    });

    // The rule on a password's length is read first, and the button waits for nothing yet.
    it('sends it once when pressed again before the rule on its length is read', async () => {
      auth.changePassword.mockResolvedValue('current_password');
      const root = await render('security');
      fill(root, 'account-password-current', 'ancien-mot-de-passe');
      fill(root, 'account-password-new', 'nouveau-mot-de-passe');
      fill(root, 'account-password-again', 'nouveau-mot-de-passe');
      fixture.detectChanges();
      const form = byTestId(root, 'account-password-new')!.closest('form')!;

      form.dispatchEvent(new Event('submit'));
      form.dispatchEvent(new Event('submit'));
      await fixture.whenStable();

      expect(auth.changePassword).toHaveBeenCalledOnce();
    });

    it('says that a password changed before this one was sent stands, and that this one was not kept', async () => {
      auth.changePassword.mockResolvedValue('changed_before');
      const root = await render('security');
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);

      await submit(root, 'ancien-mot-de-passe', 'nouveau-mot-de-passe', 'nouveau-mot-de-passe');

      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([
        { kind: 'notice', key: 'account.password.changed_before', params: undefined },
      ]);
      expect(navigate).toHaveBeenCalledWith('/login');
      expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
    });

    it('says why a change was refused and stays on the page', async () => {
      auth.changePassword.mockResolvedValue('current_password');
      const root = await render('security');
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);

      await submit(root, 'faux', 'nouveau-mot-de-passe', 'nouveau-mot-de-passe');

      // Said under the field it concerns, which is outlined and takes the cursor, as every refused field is.
      const current = byTestId(root, 'account-password-current') as HTMLInputElement;
      expect(byTestId(root, 'account-password-current-error')?.textContent).toContain(
        'current_password',
      );
      expect(current.closest('mat-form-field')?.classList.contains('mat-form-field-invalid')).toBe(
        true,
      );
      expect(current.getAttribute('aria-invalid')).toBe('true');
      expect(document.activeElement).toBe(current);
      expect(byTestId(root, 'account-password-problem')).toBeNull();
      expect(navigate).not.toHaveBeenCalled();

      // Typed again, the field is no longer refused: the API has not judged the new value.
      fill(root, 'account-password-current', 'vrai');
      fixture.detectChanges();
      expect(byTestId(root, 'account-password-current-error')).toBeNull();
    });

    it.each([
      ['breached', 'account-password-new'],
      ['unchanged', 'account-password-new'],
      ['too_short', 'account-password-new'],
      ['too_long', 'account-password-new'],
    ] as const)(
      'says the refusal « %s » under the new password, which it concerns',
      async (outcome, field) => {
        auth.changePassword.mockResolvedValue(outcome);
        const root = await render('security');

        await submit(root, 'ancien-mot-de-passe', 'nouveau-mot-de-passe', 'nouveau-mot-de-passe');

        expect(byTestId(root, `${field}-error`)?.textContent).toContain(outcome);
        expect(
          byTestId(root, field)
            ?.closest('mat-form-field')
            ?.classList.contains('mat-form-field-invalid'),
        ).toBe(true);
        expect(document.activeElement).toBe(byTestId(root, field));
        expect(byTestId(root, 'account-password-problem')).toBeNull();
      },
    );

    it('says a refusal no field is at fault for under the form', async () => {
      auth.changePassword.mockResolvedValue('too_many');
      const root = await render('security');

      await submit(root, 'ancien-mot-de-passe', 'nouveau-mot-de-passe', 'nouveau-mot-de-passe');

      expect(byTestId(root, 'account-password-problem')?.textContent).toContain('too_many');
      expect(byTestId(root, 'account-password-current-error')).toBeNull();
      expect(byTestId(root, 'account-password-new-error')).toBeNull();
    });
  });

  it('sets the language, the scheme, the colour style and the density', async () => {
    const root = await render('preferences');
    expect(shownIn(root, 'account-language')).toBe('Français');

    await choose(root, 'account-language', 'en');
    await choose(root, 'account-scheme', 'dark');
    expect(shownIn(root, 'account-theme-preset')).toBe('Vif');
    await choose(root, 'account-theme-preset', 'calme');
    await choose(root, 'account-density', 'compact');

    expect(language.use).toHaveBeenCalledWith('en');
    expect(theme.setScheme).toHaveBeenCalledWith('dark');
    expect(theme.setThemePreset).toHaveBeenCalledWith('calme');
    expect(theme.setDensity).toHaveBeenCalledWith('compact');
  });

  // The text size belongs to the device: offered beside the colour style, each size showing « Aa » at its size.
  it('offers the text size as « Aa » at each size, the one in force pressed', async () => {
    textSize.set('112');
    const root = await render('preferences');
    const group = byTestId(root, 'account-text-size');
    expect(group?.textContent).toContain('Taille du texte');
    expect(group?.textContent).toContain('Sur cet appareil seulement');
    const sizes = ['100', '112', '125'].map((size) =>
      byTestId(root, `account-text-size-${size}`)?.querySelector('button'),
    );
    // Its name holds the « Aa » it shows, so what is seen is what is heard.
    expect(sizes.map((button) => button?.textContent?.replace(/\s+/g, ' ').trim())).toEqual([
      'Aa 100 %',
      'Aa 112 %',
      'Aa 125 %',
    ]);
    expect(sizes[1]?.getAttribute('aria-checked') ?? sizes[1]?.getAttribute('aria-pressed')).toBe(
      'true',
    );

    sizes[2]?.click();
    expect(theme.setTextSize).toHaveBeenCalledWith('125');
  });

  // docs/SPEC.md § 7, 2026-09-25 12:45, row 130.
  it('sets a date and a number format of one’s own, the language’s until then', async () => {
    const root = await render('preferences');
    const settings = TestBed.inject(SettingsFacade);
    expect(shownIn(root, 'account-date-format')).toBe('Selon la langue');
    expect(await offeredBy(root, 'account-date-format')).toEqual([
      'auto',
      'dmy',
      'mdy',
      'ymd',
      'dmy-dots',
    ]);

    await choose(root, 'account-date-format', 'ymd');
    await choose(root, 'account-number-format', 'comma-dot');

    expect(settings.value(PRESENTATION.dateFormat)()).toBe('ymd');
    expect(settings.value(PRESENTATION.numberFormat)()).toBe('comma-dot');
    fixture.detectChanges();
    expect(shownIn(root, 'account-number-format')).toBe('1,234.56');
    // What they will read, today and an amount, under the two choices.
    expect(byTestId(root, 'account-format-preview')?.textContent).toMatch(/\d{4}-\d{2}-\d{2}/);
    expect(byTestId(root, 'account-format-preview')?.textContent).toContain('1,234.56');
  });

  it('turns « Montrer ce qui arrive » off and on', async () => {
    const root = await render('preferences');
    const toggle = byTestId(root, 'account-show-coming')?.querySelector('button');
    expect(toggle?.getAttribute('aria-checked')).toBe('true');

    toggle?.click();

    expect(theme.setShowComing).toHaveBeenCalledWith(false);
  });

  it('keeps the scanner on « Cet appareil », never in Préférences', async () => {
    const root = await render('preferences');

    expect(byTestId(root, 'account-scan-feedback')).toBeNull();
    expect(byTestId(root, 'account-scanner')).toBeNull();
  });

  it('has no « Cet appareil » with the scanner switched off for the company: nothing on it to set', async () => {
    modules.set([]);
    const root = await render('device');
    const labels = [...root.querySelectorAll('[role="tab"]')].map((tab) =>
      tab.textContent?.replace(/\s+/g, ' ').trim(),
    );

    expect(labels).toEqual(['Sécurité', 'Préférences', 'Notifications']);
    expect(byTestId(root, 'account-scanner')).toBeNull();
  });

  it('turns the beep and the buzz of a camera scan off and on, for the person', async () => {
    const root = await render('device');
    const toggle = byTestId(root, 'account-scan-feedback')?.querySelector('button');
    expect(toggle?.getAttribute('aria-checked')).toBe('true');

    toggle?.click();

    expect(TestBed.inject(SettingsFacade).value(PRESENTATION.scanFeedback)()).toBe(false);
  });

  /** A keydown as a wedge scanner sends it: the browser stamps it, so the test sets the stamp it wants. */
  function keyAt(input: HTMLInputElement, key: string, at: number): void {
    const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true });
    Object.defineProperty(event, 'timeStamp', { value: at });
    input.dispatchEvent(event);
  }

  it('measures the scanner typing into the test field, suggests a gap and keeps the one the person applies', async () => {
    const root = await render('device');
    const field = byTestId(root, 'account-scanner-test') as HTMLInputElement;
    expect(TestBed.inject(ScanGap).gap()).toBe(30);

    [...'3017620422003'].forEach((key, index) => keyAt(field, key, 1000 + index * 8));
    keyAt(field, 'Enter', 1000 + 13 * 8);
    fixture.detectChanges();

    expect(byTestId(root, 'account-scanner-result')).not.toBeNull();
    (byTestId(root, 'account-scanner-apply') as HTMLButtonElement).click();
    fixture.detectChanges();

    expect(TestBed.inject(ScanGap).gap()).toBe(25);
    expect(byTestId(root, 'account-scanner-reset')).not.toBeNull();
    expect(byTestId(root, 'account-scanner-result')).toBeNull();
  });

  // As the gap beside it: the default named among the choices, and a way back to it once another is chosen.
  it('sets the shortest code this browser reads as a scan, its default named, and goes back to it', async () => {
    const root = await render('device');
    expect(TestBed.inject(ScanMinLength).length()).toBe(4);
    expect(shownIn(root, 'account-scanner-min-length')).toBe('4 (par défaut)');
    expect(byTestId(root, 'account-scanner-min-length-reset')).toBeNull();

    await choose(root, 'account-scanner-min-length', '2');

    expect(TestBed.inject(ScanMinLength).length()).toBe(2);
    expect(shownIn(root, 'account-scanner-min-length')).toBe('2');
    const reset = byTestId(root, 'account-scanner-min-length-reset') as HTMLButtonElement;
    expect(reset.textContent?.trim()).toBe('Revenir à 4 caractères');

    reset.click();
    fixture.detectChanges();
    await fixture.whenStable();
    // The select takes its new value from ngModel a turn later.
    fixture.detectChanges();

    expect(TestBed.inject(ScanMinLength).length()).toBe(4);
    expect(shownIn(root, 'account-scanner-min-length')).toBe('4 (par défaut)');
    expect(byTestId(root, 'account-scanner-min-length-reset')).toBeNull();
  });

  it('says it read nothing from a hand, and offers nothing to apply', async () => {
    const root = await render('device');
    const field = byTestId(root, 'account-scanner-test') as HTMLInputElement;

    [...'ABCDEF'].forEach((key, index) => keyAt(field, key, 1000 + index * 180));
    keyAt(field, 'Enter', 1000 + 6 * 180);
    fixture.detectChanges();

    expect(byTestId(root, 'account-scanner-nothing')).not.toBeNull();
    expect(byTestId(root, 'account-scanner-apply')).toBeNull();
    expect(TestBed.inject(ScanGap).gap()).toBe(30);
  });

  it('pins the company every sign-in opens, the working one first, and unpins it', async () => {
    const root = await render('preferences');
    expect(company.load).toHaveBeenCalled();
    expect(byTestId(root, 'account-company-at-sign-in-pick')).toBeNull();

    byTestId(root, 'account-company-at-sign-in')?.querySelector('button')?.click();
    expect(company.pinAtSignIn).toHaveBeenCalledWith('c1');

    companies.set([{ ...acme, pinned: true }, globex]);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    expect(shownIn(root, 'account-company-at-sign-in-pick')).toBe(acme.name);
    await choose(root, 'account-company-at-sign-in-pick', 'c2');
    expect(company.pinAtSignIn).toHaveBeenLastCalledWith('c2');

    byTestId(root, 'account-company-at-sign-in')?.querySelector('button')?.click();
    expect(company.pinAtSignIn).toHaveBeenLastCalledWith(null);
  });

  // A refused pin left the toggle and the choice where the click put them, which read as saved (U4).
  it('puts the toggle and the choice back, and says so, when the pin is refused', async () => {
    const root = await render('preferences');
    company.pinAtSignIn.mockResolvedValue(false);
    company.error.set('forbidden');
    const toggle = () =>
      byTestId(root, 'account-company-at-sign-in')
        ?.querySelector('button')
        ?.getAttribute('aria-checked');

    byTestId(root, 'account-company-at-sign-in')?.querySelector('button')?.click();
    await fixture.whenStable();
    fixture.detectChanges();
    expect(toggle()).toBe('false');

    companies.set([{ ...acme, pinned: true }, globex]);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    await choose(root, 'account-company-at-sign-in-pick', 'c2');
    await fixture.whenStable();
    fixture.detectChanges();
    expect(shownIn(root, 'account-company-at-sign-in-pick')).toBe(acme.name);
    const said = (): string[] =>
      (TestBed.inject(Feedback) as RecordedFeedback).said.map((one) => one.key);
    expect(said()).toEqual(['account.pin_failed', 'account.pin_failed']);

    // No error left is a refusal an interceptor said already: put back all the same, and said once.
    company.error.set(null);
    await choose(root, 'account-company-at-sign-in-pick', 'c2');
    await fixture.whenStable();
    fixture.detectChanges();
    expect(shownIn(root, 'account-company-at-sign-in-pick')).toBe(acme.name);
    expect(said()).toHaveLength(2);
  });

  it('offers no company to pin to somebody in one company only', async () => {
    companies.set([acme]);
    const root = await render('preferences');
    expect(byTestId(root, 'account-company-at-sign-in')).toBeNull();
  });

  // docs/SPEC.md § 7, 2026-09-24 22:51, row 125: each person changes the shell's keys, or restores the ruled ones.
  describe('keyboard shortcuts', () => {
    const keys = () => TestBed.inject(SettingsFacade).value(PRESENTATION.shortcuts)();

    function press(root: HTMLElement, name: string, key: string): void {
      const input = byTestId(root, `account-key-${name}`) as HTMLInputElement;
      input.value = key;
      input.dispatchEvent(new Event('input'));
      fixture.detectChanges();
    }

    it('shows the four keys as they are now, no longer « Bientôt »', async () => {
      const root = await render('preferences');
      const shown = ['search', 'create', 'new', 'next'].map(
        (name) => (byTestId(root, `account-key-${name}`) as HTMLInputElement).value,
      );
      expect(shown).toEqual(['/', 'C', 'N', 'E']);
      expect(byTestId(root, 'account-shortcuts')?.textContent).not.toContain('Bientôt');
      expect(byTestId(root, 'account-keys-restore')).toBeNull();
    });

    it('keeps a key that is free, and says why it refuses one that is not', async () => {
      const root = await render('preferences');

      press(root, 'create', 'K');
      expect(keys()).toEqual({ ...DEFAULT_SHORTCUTS, create: 'k' });
      expect(byTestId(root, 'account-key-create-error')).toBeNull();

      press(root, 'new', 's');
      expect(byTestId(root, 'account-key-new-error')?.textContent).toContain('Une page');
      // The field shows the key actually kept, never one that would do nothing.
      expect((byTestId(root, 'account-key-new') as HTMLInputElement).value).toBe('N');
      // Typed over the old key without selecting it first, the last character is the one meant.
      press(root, 'search', '/;');
      expect(keys().search).toBe(';');
      press(root, 'search', '/');
      press(root, 'new', 'k');
      expect(byTestId(root, 'account-key-new-error')?.textContent).toContain('autre action');
      press(root, 'next', '5');
      expect(byTestId(root, 'account-key-next-error')?.textContent).toContain('nombre');
      expect(keys()).toEqual({ ...DEFAULT_SHORTCUTS, create: 'k' });

      // A refused key is forgotten once a free one is typed in its place.
      press(root, 'new', 'j');
      expect(byTestId(root, 'account-key-new-error')).toBeNull();
      expect(keys()).toEqual({ ...DEFAULT_SHORTCUTS, create: 'k', new: 'j' });
    });

    it('restores the ruled keys at once', async () => {
      const root = await render('preferences');
      press(root, 'create', 'k');
      press(root, 'next', '5');

      byTestId(root, 'account-keys-restore')?.click();
      fixture.detectChanges();

      expect(keys()).toEqual(DEFAULT_SHORTCUTS);
      expect((byTestId(root, 'account-key-create') as HTMLInputElement).value).toBe('C');
      expect(byTestId(root, 'account-key-next-error')).toBeNull();
      expect(byTestId(root, 'account-keys-restore')).toBeNull();
    });
  });

  it('forgets a name, an address and a password half typed once the account is deleted, since nothing is left to save it to', async () => {
    const deletion = { delete: vi.fn().mockResolvedValue('2026-10-20T15:00:00+00:00') };
    TestBed.overrideProvider(AccountDeletionApi, { useValue: deletion });
    TestBed.overrideProvider(MatDialog, {
      useValue: { open: () => ({ afterClosed: () => of(true) }) },
    });
    const root = await render('security');
    const unsaved = TestBed.inject(UnsavedChanges);
    const typed = byTestId(root, 'account-password-new') as HTMLInputElement;
    typed.value = 'half-a-pass';
    typed.dispatchEvent(new Event('input'));
    const name = byTestId(root, 'account-name-field') as HTMLInputElement;
    name.value = 'Nadia T';
    name.dispatchEvent(new Event('input'));
    const email = byTestId(root, 'account-email-field') as HTMLInputElement;
    email.value = 'nadia.t';
    email.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    expect(unsaved.count()).toBe(3);
    // What the leave question reads as the sign-in page is opened.
    let asked: number | null = null;
    vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockImplementation(async () => {
      asked = unsaved.count();
      return true;
    });

    byTestId(root, 'account-delete')!.click();
    await vi.waitFor(() => expect(asked).not.toBeNull());

    expect(asked).toBe(0);
  });
});
