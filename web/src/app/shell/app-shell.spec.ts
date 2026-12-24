// SPDX-License-Identifier: AGPL-3.0-or-later

import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { BreakpointObserver } from '@angular/cdk/layout';
import { Component, computed, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MatDialog, MatDialogState } from '@angular/material/dialog';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { BehaviorSubject, firstValueFrom, map, of, Subject } from 'rxjs';
import { toSignal } from '@angular/core/rxjs-interop';
import { WINDOW_CLASS, windowClassOf } from '../shared/ui/window-class';
import { AuthFacade } from '../auth/auth-facade';
import { CompanyEntry } from '../shared/company-proof/company-entry';
import type { EntryAsked } from '../shared/company-proof/company-entry-proof';
import { Session } from '../shared/session/session';
import type { SignedInState } from '../auth/auth-types';
import { CompanyFacade } from '../company/company-facade';
import { NotificationsFacade } from '../notifications/notifications-facade';
import { WatchFacade } from '../watch/watch-facade';
import type { WatchSummary } from '../watch/watch-types';
import { Feedback } from '../shared/feedback/feedback';
import { RequestActivity } from '../shared/feedback/request-activity';
import { RecordedFeedback } from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import { SESSION_KINDS } from '../shared/session/session-kinds';
import { LanguageFacade } from '../shared/i18n/language-facade';
import { ThemeFacade } from '../shared/theme/theme-facade';
import { AppShell } from './app-shell';
import { SignInAgainDialog } from '../auth/sign-in-again-dialog';
import { TextsParts } from '../shared/i18n/texts-part';
import { LiveChanges } from '../shared/realtime/live-changes';
import type { ScreenAction } from '../shared/actions/screen-action';
import { ScreenActions } from '../shared/actions/screen-actions';
import { DEFAULT_SHORTCUTS } from '../shared/actions/shortcuts';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { PRESENTATION } from '../shared/settings/settings-registry';
import { ShortcutsSheet } from '../shared/actions/shortcuts-sheet';
import { TourGuide } from '../shared/tour/tour-guide';
import { HelpPanel } from './help-panel';
import { TOURS } from './tours';
import { ConfirmDialog } from '../shared/ui/confirm-dialog';
import { Immersive } from '../shared/ui/immersive';
import { ProductScanCard, type ProductScanCardData } from '../products/scan/product-scan-card';
import { ProductOnView } from '../products/product-on-view';
import { Camera } from '../shared/scan/camera';
import { PhonePairing } from '../shared/scan/phone-pairing';
import { PhonePairingDialog } from '../shared/scan/phone-pairing-dialog';
import { ScanBus } from '../shared/scan/scan-bus';
import { SCAN_GAP_MS } from '../shared/scan/scan-wedge';
import { CommandPalette } from './command-palette';
import type { Command } from './commands';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      app: { name: 'twes-in' },
      auth: { logout: 'Se déconnecter' },
      roles: { owner: 'Propriétaire' },
      customers: { new_title: 'Nouveau client' },
      invoices: { new_title: 'Nouvelle facture' },
      modules: { register: 'Caisse', declarations: 'Déclarations' },
      coming: { register: { create: 'Nouvelle vente au comptoir' } },
      nav: {
        count: '{{count}} à traiter',
        home: 'Accueil',
        members: 'Membres',
        customers: 'Clients',
        products: 'Produits',
        vendors: 'Fournisseurs',
        expenses: 'Dépenses',
        design: 'Design',
        invoices: 'Factures',
        watch: 'À surveiller',
        delivery_notes: 'Bons de livraison',
        short: { delivery_notes: 'Livraisons' },
        sections: { sell: 'Vendre', manage: 'Gérer', team: 'Équipe' },
      },
      shell: {
        menu: 'Menu',
        user_menu: 'Compte',
        language: 'Langue',
        scheme: 'Thème',
        more: 'Plus',
        collapse_menu: 'Réduire le menu',
        expand_menu: 'Déployer le menu',
        settings: 'Paramètres',
        create: 'Créer',
        soon: 'Bientôt',
        scan_tools: 'Scanner',
        commands: {
          open: 'Rechercher',
          find: 'Rechercher un client, une facture, un produit…',
          search: 'Rechercher…',
        },
      },
      appearance: {
        scheme_menu: 'Thème : {{current}}',
        language_menu: 'Langue : {{current}}, {{code}}',
        schemes: { auto: 'Automatique', light: 'Clair', dark: 'Sombre' },
      },
    });
  }
}

const owner: SignedInState = {
  user: {
    id: '1',
    email: 'amel@example.test',
    displayName: 'Amel Ben Salah',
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
    access: 'full' as const,
    subscription: null,
  },
  permissions: ['*'],
  modules: ['customers'],
  mfa: {
    enrolled: false,
    required: false,
    totp: false,
    passkeys: 0,
    recoveryCodes: 0,
    passkeySignIn: false,
    passkeySignInAllowed: false,
    passkeysElsewhere: 0,
  },
  // The API's catalogue (row 150): the menu's planned modules come from here, never from a list of the web's own.
  plannedModules: [
    { key: 'register', planned: 'v1' },
    { key: 'declarations', planned: 'v1' },
  ],
};

/** A viewport of a given width: answers `(max-width: …)` and `(min-width: …)` queries as a browser would. */
function viewport(width: BehaviorSubject<number>) {
  const matches = (query: string, px: number) => {
    const [, kind, value] = /\((max|min)-width:\s*([\d.]+)px\)/.exec(query) ?? [];
    return kind === 'max' ? px <= Number(value) : px >= Number(value);
  };
  return {
    observe: (queries: string | string[]) =>
      width.pipe(
        map((px) => {
          const list = Array.isArray(queries) ? queries : [queries];
          const breakpoints = Object.fromEntries(list.map((q) => [q, matches(q, px)]));
          return { matches: Object.values(breakpoints).some(Boolean), breakpoints };
        }),
      ),
    isMatched: (query: string) => matches(query, width.value),
  };
}

// A component with no selector gets Angular's implicit one, and two such components with an empty template share an
// ID with each other and with Material's style loaders (NG0912): each one names itself.
@Component({ selector: 'app-blank-page', template: '' })
class BlankPage {}

/** Counts how many times it was built, which is how a rebuilt screen is told from a kept one. */
@Component({ selector: 'app-counting-page', template: '' })
class CountingPage {
  static built = 0;
  constructor() {
    CountingPage.built += 1;
  }
}

/** Lets every queued scan be worked through. */
const settled = () => new Promise((resolve) => setTimeout(resolve));

/** Longer than the gap between two keys of a scan, which a shortcut waits out before it runs. */
function pause(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, SCAN_GAP_MS + 10));
}

/**
 * A scanner's burst: each key a millisecond after the one before, stamped rather than read off the clock, since a loaded
 * machine can stretch the time between two dispatches past the scan gap and the burst then reads as typing.
 */
function burst(
  target: EventTarget,
  keys: readonly string[],
  init: (key: string) => KeyboardEventInit = () => ({}),
): void {
  const start = performance.now();
  keys.forEach((key, index) => {
    const event = new KeyboardEvent('keydown', {
      key,
      bubbles: true,
      cancelable: true,
      ...init(key),
    });
    Object.defineProperty(event, 'timeStamp', { value: start + index });
    target.dispatchEvent(event);
  });
}

/**
 * Declares actions the way a screen does — a signal, from an injection context — so the shell reads them through
 * the real registry rather than a stand-in that could agree with a broken one.
 */
function declareScreenActions(actions: readonly ScreenAction[]): void {
  const source = signal(actions);
  TestBed.runInInjectionContext(() => TestBed.inject(ScreenActions).declare(source));
}

describe('AppShell', () => {
  const pairing = {
    state: signal<{ id: string; url: string; phone: 'waiting' | 'connected' } | null>(null),
    open: vi.fn(async () => undefined),
    end: vi.fn(),
  };
  const width = new BehaviorSubject(1280);
  const me = signal<SignedInState | null>(owner);
  const permissions = signal<readonly string[]>(['user.read']);
  const watchSummary = signal<WatchSummary | null>(null);
  const watch = { summary: watchSummary.asReadonly(), load: vi.fn(async () => undefined) };
  const entry = {
    asked: signal<EntryAsked | null>(null),
    blocking: signal(false),
    declined: signal(false),
    prove: vi.fn(async () => false),
  };
  const modules = signal<readonly string[]>(['customers']);
  const auth = {
    me: me.asReadonly(),
    subscription: computed(() => me()?.company?.subscription ?? null),
    access: computed(() => me()?.company?.access ?? 'full'),
    companyClosed: computed(() => {
      const company = me()?.company;
      return (
        !!company &&
        ((company.status !== 'active' && company.status !== 'closed') ||
          company.access === 'locked')
      );
    }),
    companyClosedDown: computed(() => me()?.company?.status === 'closed'),
    logout: vi.fn(async () => true),
    sessionEnded: vi.fn(),
    refresh: vi.fn(async () => undefined),
    checkSession: vi.fn(async () => undefined),
    hasPermission: (permission: string) => permissions().includes(permission),
    hasModule: (module: string) => modules().includes(module),
  };
  const companies = {
    companies: signal([]).asReadonly(),
    current: computed(() => me()?.company ?? null),
    canSwitch: signal(false).asReadonly(),
    switching: signal(false).asReadonly(),
    load: vi.fn(async () => []),
    switchTo: vi.fn(),
  };
  const theme = {
    scheme: signal<'light' | 'dark'>('light'),
    preference: signal<'auto' | 'light' | 'dark'>('auto'),
    setScheme: vi.fn(),
    density: signal<'comfortable' | 'compact'>('comfortable'),
    toggleDensity: vi.fn(),
    sidebar: signal<'expanded' | 'rail'>('expanded'),
    showComing: signal(true),
    settingsSidebar: signal<'expanded' | 'rail'>('rail'),
    toggleSidebar: vi.fn(),
    settingsList: signal<'expanded' | 'rail'>('expanded'),
    toggleSettingsList: vi.fn(),
  };
  const language = { current: signal('fr'), use: vi.fn(async () => undefined) };
  const sessionExpired = signal(false);
  const activity = {
    busy: signal(false),
    slow: signal(false),
    unavailable: signal(false),
    retryIn: signal(null),
    offline: signal(false),
    sessionExpired,
    retryNow: vi.fn(),
    acknowledgeExpiry: vi.fn(() => sessionExpired.set(false)),
    quietly: <T>(work: () => Promise<T>) => work(),
  };

  beforeEach(async () => {
    me.set(owner);
    entry.asked.set(null);
    entry.blocking.set(false);
    entry.prove.mockClear();
    permissions.set(['user.read']);
    modules.set(['customers']);
    theme.sidebar.set('expanded');
    theme.settingsSidebar.set('rail');
    theme.showComing.set(true);
    theme.settingsList.set('expanded');
    theme.toggleSettingsList.mockClear();
    sessionExpired.set(false);
    watchSummary.set(null);
    width.next(1280);
    vi.clearAllMocks();
    await TestBed.configureTestingModule({
      imports: [AppShell],
      providers: [
        // Two addresses to move between: one inside the settings area and one outside it.
        provideRouter([
          { path: 'members', component: BlankPage },
          { path: 'account', component: BlankPage },
          { path: 'invoices', component: BlankPage },
          { path: 'customers', component: CountingPage },
          { path: 'watch', component: BlankPage },
          { path: 'awaiting-approval', component: BlankPage },
        ]),
        { provide: BreakpointObserver, useValue: viewport(width) },
        // The window class reads the window over the text factor, at 100 % here.
        {
          provide: WINDOW_CLASS,
          useFactory: () =>
            toSignal(width.pipe(map((px) => windowClassOf(px, 1))), { requireSync: true }),
        },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: WatchFacade, useValue: watch },
        { provide: CompanyEntry, useValue: entry },
        { provide: CompanyFacade, useValue: companies },
        { provide: ThemeFacade, useValue: theme },
        { provide: LanguageFacade, useValue: language },
        { provide: RequestActivity, useValue: activity },
        { provide: Feedback, useClass: RecordedFeedback },
        { provide: Camera, useValue: { available: () => true } },
        { provide: PhonePairing, useValue: pairing },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        {
          provide: NotificationsFacade,
          useValue: {
            items: signal([]).asReadonly(),
            unread: signal(0).asReadonly(),
            error: signal(false).asReadonly(),
            connect: vi.fn(),
            disconnect: vi.fn(),
            refresh: vi.fn(async () => undefined),
            markRead: vi.fn(),
            markAllRead: vi.fn(),
          },
        },
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    }).compileComponents();
  });

  async function render() {
    const fixture = TestBed.createComponent(AppShell);
    await fixture.whenStable();
    const el = fixture.nativeElement as HTMLElement;
    const byTestId = (id: string) =>
      document.querySelector<HTMLElement>(`[data-testid="${id}"]`) ?? null;
    const click = async (id: string) => {
      const target = byTestId(id);
      if (!target) {
        throw new Error(`no element with data-testid="${id}"`);
      }
      target.click();
      await fixture.whenStable();
    };
    return { fixture, el, byTestId, click };
  }

  it('carries the subscription notice above the page when a period is ending', async () => {
    me.set({
      ...owner,
      company: {
        ...owner.company!,
        subscription: {
          stage: 'grace' as const,
          coveredUntil: '2026-09-15T23:59:59+01:00',
          graceEndsAt: '2026-09-22T23:59:59+01:00',
          daysLeft: 5,
        },
      },
    });

    const { byTestId } = await render();

    expect(byTestId('subscription-notice')).not.toBeNull();
    me.set(owner);
  });

  /** A page over the whole window: the shell lifts it above the rail and takes its own parts out of reach. */
  it('steps behind a page that takes the whole window, and comes back when it lets go', async () => {
    const { fixture, el } = await render();
    const behind = (): Element[] =>
      [
        'mat-sidenav',
        'header',
        'app-cookie-notice',
        'app-subscription-notice',
        'app-closed-company-notice',
        'app-legal-footer',
      ].map((selector) => el.querySelector(selector) as Element);
    expect(el.querySelector('mat-sidenav-container')?.classList).not.toContain('is-immersive');
    for (const part of behind()) expect(part.hasAttribute('inert'), part.tagName).toBe(false);

    TestBed.inject(Immersive).set(true);
    await fixture.whenStable();

    expect(el.querySelector('mat-sidenav-container')?.classList).toContain('is-immersive');
    for (const part of behind()) expect(part.hasAttribute('inert'), part.tagName).toBe(true);

    TestBed.inject(Immersive).set(false);
    await fixture.whenStable();
    for (const part of behind()) expect(part.hasAttribute('inert'), part.tagName).toBe(false);
  });

  it('leads the rail with the working company, where the product name was', async () => {
    // docs/SPEC.md § 7, 2026-09-25 09:03 and the round-6 rail board: the company a person acts for heads the rail.
    const { byTestId } = await render();
    const company = byTestId('rail-company');
    expect(company?.closest('[data-testid="shell-nav"]')).not.toBeNull();
    expect(company?.textContent).toContain('Demo');
    expect(company?.textContent).toContain('TND');
    expect(byTestId('brand')).toBeNull();
    expect(byTestId('nav-home')?.textContent).toContain('Accueil');
    // Each settings page lives in the settings area, not in the sidebar, which has one way in to all of them.
    expect(byTestId('nav-members')).toBeNull();
  });

  it('groups the rail under Vendre and Gérer, each under its own heading', async () => {
    permissions.set(['customer.read', 'company.read']);
    const { byTestId } = await render();
    const sell = document.querySelector('[aria-labelledby="nav-section-sell"]');
    const manage = document.querySelector('[aria-labelledby="nav-section-manage"]');
    expect(document.getElementById('nav-section-sell')?.textContent).toContain('Vendre');
    expect(document.getElementById('nav-section-manage')?.textContent).toContain('Gérer');
    expect(sell?.contains(byTestId('nav-home'))).toBe(true);
    expect(sell?.contains(byTestId('nav-customers'))).toBe(true);
    expect(manage?.contains(byTestId('nav-watch'))).toBe(true);
  });

  // docs/SPEC.md § 8 row 157: « À surveiller » says how many things it holds on its menu entry, as Notifications does.
  it('says how many things « À surveiller » holds beside its entry, and reads the count for the company', async () => {
    permissions.set(['customer.read', 'company.read']);
    watchSummary.set({ count: 4, subjects: [], readAgainIn: 86400 });
    const { byTestId } = await render();
    expect(watch.load).toHaveBeenCalledWith('c1');
    const pill = byTestId('nav-count-watch');
    expect(pill?.querySelector('[data-count]')?.textContent?.trim()).toBe('4');
    expect(pill?.querySelector('[role="img"]')?.getAttribute('aria-label')).toBe('4 à traiter');
  });

  it('writes 9+ past nine, as the bell does, and nothing at zero or before the count is read', async () => {
    permissions.set(['customer.read', 'company.read']);
    watchSummary.set({ count: 12, subjects: [], readAgainIn: 86400 });
    const { byTestId } = await render();
    expect(byTestId('nav-count-watch')?.querySelector('[data-count]')?.textContent?.trim()).toBe(
      '9+',
    );

    watchSummary.set({ count: 0, subjects: [], readAgainIn: 86400 });
    TestBed.tick();
    expect(byTestId('nav-count-watch')).toBeNull();
    watchSummary.set(null);
    TestBed.tick();
    expect(byTestId('nav-count-watch')).toBeNull();
  });

  it('puts the count on the icon once the rail is folded, where no pill fits', async () => {
    permissions.set(['customer.read', 'company.read']);
    watchSummary.set({ count: 4, subjects: [], readAgainIn: 86400 });
    theme.sidebar.set('rail');
    const { byTestId } = await render();
    expect(byTestId('nav-count-watch')).toBeNull();
    expect(byTestId('nav-watch')?.querySelector('.mat-badge-content')?.textContent?.trim()).toBe(
      '4',
    );
  });

  it('badges no icon hidden from assistive technology, which Material warns about on every page', async () => {
    // Audit 2026-10-06 V-24: thirty warnings a page buried the real ones. The count is in the entry's name already.
    const warn = vi.spyOn(console, 'warn');
    permissions.set(['customer.read', 'company.read']);
    watchSummary.set({ count: 4, subjects: [], readAgainIn: 86400 });
    theme.sidebar.set('rail');
    const { byTestId } = await render();

    expect(warn.mock.calls.filter(([message]) => String(message).includes('matBadge'))).toEqual([]);
    const badged = byTestId('nav-watch')?.querySelector('.mat-badge');
    expect(badged?.tagName.toLowerCase()).not.toBe('mat-icon');
    expect(badged?.getAttribute('aria-hidden')).toBe('true');
    expect(badged?.querySelector('mat-icon')).not.toBeNull();
    warn.mockRestore();
  });

  it('does not read what a person may not see', async () => {
    permissions.set(['customer.read']);
    await render();
    expect(watch.load).not.toHaveBeenCalled();
  });

  // docs/SPEC.md § 7, 2026-09-26 12:05 (row 152): each section folds from its heading, remembered per person.
  it('folds a section from its heading, and keeps it folded for the person', async () => {
    permissions.set(['customer.read', 'company.read']);
    const { byTestId, click } = await render();
    const fold = byTestId('nav-fold-manage')!;
    expect(fold.closest('h2')?.id).toBe('nav-section-manage');
    expect(fold.getAttribute('aria-expanded')).toBe('true');
    expect(fold.getAttribute('aria-controls')).toBe('nav-list-manage');
    expect(document.getElementById('nav-list-manage')?.hidden).toBe(false);

    await click('nav-fold-manage');
    expect(fold.getAttribute('aria-expanded')).toBe('false');
    expect(document.getElementById('nav-list-manage')?.hidden).toBe(true);
    expect(document.getElementById('nav-list-sell')?.hidden).toBe(false);
    expect(TestBed.inject(SettingsFacade).value(PRESENTATION.foldedSections)()).toEqual([
      'nav.manage',
    ]);
  });

  it('opens a folded section when the page on view is in it', async () => {
    permissions.set(['customer.read', 'company.read']);
    TestBed.inject(SettingsFacade).set(PRESENTATION.foldedSections, ['nav.manage']);
    const { fixture, byTestId } = await render();
    expect(document.getElementById('nav-list-manage')?.hidden).toBe(true);

    await TestBed.inject(Router).navigateByUrl('/watch');
    await fixture.whenStable();
    expect(document.getElementById('nav-list-manage')?.hidden).toBe(false);
    expect(byTestId('nav-fold-manage')?.getAttribute('aria-expanded')).toBe('true');
  });

  it('folds nothing in the rail, whose headings are only lines', async () => {
    permissions.set(['customer.read', 'company.read']);
    TestBed.inject(SettingsFacade).set(PRESENTATION.foldedSections, ['nav.manage']);
    theme.sidebar.set('rail');
    const { byTestId } = await render();
    expect(byTestId('nav-fold-manage')).toBeNull();
    expect(document.getElementById('nav-list-manage')?.hidden).toBe(false);
  });

  it('keeps Notifications, Paramètres and the member at the foot of the rail, in that order', async () => {
    const { byTestId } = await render();
    const nav = byTestId('shell-nav')!;
    const order = ['notification-bell', 'nav-settings', 'user-menu'].map((id) => byTestId(id));
    for (const control of order) expect(nav.contains(control)).toBe(true);
    expect(
      order[0]!.compareDocumentPosition(order[1]!) & Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy();
    expect(
      order[1]!.compareDocumentPosition(order[2]!) & Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy();
    // The member row says who and in what role, the way the board draws it.
    expect(byTestId('user-menu')?.textContent).toContain('Amel Ben Salah');
    expect(byTestId('user-menu')?.textContent).toContain('Propriétaire');
    // Two words, not « Amel Ben SalahPropriétaire »: Angular drops the space between the lines unless it is kept.
    expect(byTestId('user-menu')?.textContent?.replace(/\s+/g, ' ')).toContain(
      'Salah Propriétaire',
    );
    expect(byTestId('user-menu')?.querySelector('.twes-avatar')?.getAttribute('data-glyph')).toBe(
      'AS',
    );
  });

  it('keeps the desktop sidebar open under Escape, which still closes the phone drawer', async () => {
    // Escape inside the side sidebar (focus back on « Créer » after its menu closed) hid the whole navigation, with
    // nothing on screen to bring it back. The CDK reads the key code, which jsdom leaves at 0 unless given.
    const init: KeyboardEventInit = { key: 'Escape', keyCode: 27, bubbles: true };
    const escape = () =>
      document.querySelector('mat-sidenav')?.dispatchEvent(new KeyboardEvent('keydown', init));
    const opened = () =>
      document.querySelector('mat-sidenav')?.classList.contains('mat-drawer-opened');
    const { fixture } = await render();
    escape();
    await fixture.whenStable();
    expect(opened()).toBe(true);

    fixture.destroy();
    width.next(390);
    const phone = await render();
    await phone.click('menu-toggle');
    expect(opened()).toBe(true);
    escape();
    await phone.fixture.whenStable();
    await settled();
    expect(opened()).toBe(false);
  });

  it('offers what the person may create from « Créer », and the C key opens it outside a field', async () => {
    permissions.set(['customer.read', 'customer.write']);
    const { byTestId, el } = await render();
    const create = byTestId('create-open');
    expect(create?.closest('[data-testid="shell-nav"]')).not.toBeNull();
    expect(create?.textContent).toContain('Créer');
    expect(create?.getAttribute('aria-keyshortcuts')).toBe('c');

    // Typed into a field it is a letter, and it never opens anything.
    const input = document.createElement('input');
    el.appendChild(input);
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'c', bubbles: true }));
    await pause();
    input.remove();
    expect(document.querySelector('[data-testid="create-new-customer"]')).toBeNull();

    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'c', bubbles: true }));
    await pause();
    expect(byTestId('create-new-customer')?.textContent).toContain('Nouveau client');
    // Only what this person may create in this company: invoices are off for it.
    expect(byTestId('create-new-invoice')).toBeNull();
    // What a planned module will create comes after a divider, marked, and opens its page (row 150).
    const planned = byTestId('create-new-register');
    expect(planned?.getAttribute('href')).toBe('/coming/register');
    expect(planned?.querySelector('[data-testid="soon"]')?.textContent).toContain('Bientôt');
    expect(byTestId('create-new-customer')?.querySelector('[data-testid="soon"]')).toBeNull();
    expect(planned?.previousElementSibling?.tagName.toLowerCase()).toBe('mat-divider');
  });

  it('answers the keys this person chose rather than the ruled ones (row 125)', async () => {
    permissions.set(['customer.read', 'customer.write']);
    TestBed.inject(SettingsFacade).set(PRESENTATION.shortcuts, {
      ...DEFAULT_SHORTCUTS,
      create: 'k',
    });
    const { byTestId } = await render();
    expect(byTestId('create-open')?.getAttribute('aria-keyshortcuts')).toBe('k');
    expect(byTestId('create-open')?.querySelector('kbd')?.getAttribute('data-glyph')).toBe('K');

    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'c', bubbles: true }));
    await pause();
    expect(byTestId('create-new-customer')).toBeNull();

    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'k', bubbles: true }));
    await pause();
    expect(byTestId('create-new-customer')).not.toBeNull();
  });

  it('shows the vision’s entries not built yet, marked « Bientôt », and hides them all when asked', async () => {
    // docs/SPEC.md § 7, 2026-09-25 11:17: the whole vision shows, marked, and one preference hides it.
    const { fixture, byTestId } = await render();
    const register = byTestId('nav-register');
    expect(register?.getAttribute('href')).toBe('/coming/register');
    expect(register?.textContent).toContain('Caisse');
    expect(register?.querySelector('[data-testid="soon"]')?.textContent).toContain('Bientôt');
    expect(byTestId('nav-home')?.querySelector('[data-testid="soon"]')).toBeNull();

    theme.showComing.set(false);
    fixture.detectChanges();
    await fixture.whenStable();
    expect(byTestId('nav-register')).toBeNull();
    expect(byTestId('nav-home')).not.toBeNull();
  });

  it('draws the planned modules the API lists, and none it no longer does', async () => {
    const { fixture, byTestId } = await render();
    expect(byTestId('nav-register')).not.toBeNull();

    me.set({ ...owner, plannedModules: [{ key: 'declarations', planned: 'v1' }] });
    fixture.detectChanges();
    await fixture.whenStable();

    expect(byTestId('nav-register')).toBeNull();
  });

  it('keeps what is not built yet off the phone’s bar, which holds only working destinations', async () => {
    permissions.set([]);
    modules.set([]);
    width.next(390);
    const { byTestId } = await render();
    const labels = [...(byTestId('bottom-bar')?.querySelectorAll('a') ?? [])].map((a) =>
      a.querySelector('span')?.textContent?.trim(),
    );
    expect(labels).toEqual(['Accueil']);
  });

  it('draws no « Créer » for somebody who may create nothing', async () => {
    permissions.set([]);
    const { byTestId } = await render();
    expect(byTestId('create-open')).toBeNull();
  });

  it('reaches the settings from the sidebar and from nowhere else', async () => {
    // Design review finding 8: a gear in the top bar and an entry in the sidebar opened the same area. The rail is
    // what shows you are in settings (finding 7), so the entry belongs there and the gear goes.
    const { byTestId } = await render();
    const entry = byTestId('nav-settings');
    expect(entry?.closest('[data-testid="shell-nav"]')).not.toBeNull();
    expect(entry?.getAttribute('href')).toBe('/members');
    expect(entry?.textContent).toContain('Paramètres');
    expect(byTestId('settings-gear')).toBeNull();
  });

  it('puts the language and the scheme in the member’s menu at every width', async () => {
    // The top bar gave them its room (direction § 4.1): the rail's member row carries them from 1200 px as on a phone.
    const { click, byTestId } = await render();
    expect(byTestId('language-menu')).toBeNull();
    expect(byTestId('scheme-menu')).toBeNull();

    await click('user-menu');
    expect(byTestId('account-scheme-auto')?.getAttribute('aria-checked')).toBe('true');
    expect(byTestId('account-settings')).toBeNull();
    // « Mon compte » (docs/SPEC.md § 7, 2026-09-25 17:22): the person's own account, first of the menu.
    expect(byTestId('account-page-link')?.getAttribute('href')).toBe('/account');
    await click('account-scheme-dark');
    expect(theme.setScheme).toHaveBeenCalledWith('dark');
  });

  it('folds the language and the scheme into the account menu on a phone', async () => {
    width.next(390);
    const { click, byTestId } = await render();
    expect(byTestId('language-menu')).toBeNull();
    expect(byTestId('scheme-menu')).toBeNull();

    await click('user-menu');
    expect(byTestId('account-scheme-auto')?.getAttribute('aria-checked')).toBe('true');
    // The menu opens the language dropdown in a dialog: its list stays searchable however many languages ship.
    expect(byTestId('account-menu-language')?.getAttribute('aria-label')).toBe(
      'Langue : Français, FR',
    );
    await click('account-menu-language');
    const dialog = TestBed.inject(MatDialog).openDialogs.at(-1)!;
    expect(dialog.getState()).toBe(MatDialogState.OPEN);
    await click('language-dialog');
    expect(byTestId('language-dialog-fr')?.getAttribute('aria-selected')).toBe('true');
    await click('language-dialog-en');
    expect(language.use).toHaveBeenCalledWith('en');
    // A choice applies at once and closes the dialog.
    expect(dialog.getState()).not.toBe(MatDialogState.OPEN);

    await click('user-menu');
    await click('account-scheme-dark');
    expect(theme.setScheme).toHaveBeenCalledWith('dark');
  });

  // docs/SPEC.md § 7, 2026-09-26 08:52 (row 146): the search is out of the menu, at the top bar's centre, always there.
  it('puts the search at the top bar’s centre, out of the menu, saying what it finds', async () => {
    const { fixture, byTestId, el } = await render();
    const search = byTestId('command-open');
    expect(search?.closest('[data-testid="shell-nav"]')).toBeNull();
    expect(search?.closest('[data-testid="top-bar-centre"]')).not.toBeNull();
    expect(search?.textContent).toContain('Rechercher…');
    expect(search?.querySelector('kbd')?.getAttribute('data-glyph')).toBe('Ctrl K');
    expect(search?.getAttribute('aria-label')).toBe('Rechercher');
    expect(el.querySelectorAll('[data-testid^="command-open"]')).toHaveLength(1);

    // With the menu folded to a rail of icons, the search stays where it is, whole.
    width.next(900);
    fixture.detectChanges();
    await fixture.whenStable();
    expect(byTestId('command-open')?.closest('[data-testid="top-bar-centre"]')).not.toBeNull();
    expect(byTestId('command-open')?.textContent).toContain('Rechercher…');
  });

  it('keeps a slim bar above the page, its scanning controls at the end', async () => {
    permissions.set(['product.read']);
    modules.set(['customers', 'scanning']);
    const { fixture, byTestId, el } = await render();
    const bar = el.querySelector('.twes-shell-bar');
    expect(bar?.contains(byTestId('camera-open'))).toBe(true);
    expect(bar?.contains(byTestId('phone-pair'))).toBe(true);
    expect(bar?.contains(byTestId('user-menu'))).toBe(false);

    // With no product to scan the phone has nothing to do, and the bar keeps only the camera.
    permissions.set([]);
    fixture.detectChanges();
    await fixture.whenStable();
    expect(el.querySelector('.twes-shell-bar [data-testid="phone-pair"]')).toBeNull();
  });

  it('folds the camera, the phone and the customer screen into one menu on a phone', async () => {
    // Audit 2026-10-06 V-1: six icons beside the company name cut it; the three counter tools share one button.
    permissions.set(['product.read']);
    modules.set(['customers', 'scanning']);
    width.next(390);
    const { byTestId, click, el } = await render();
    const bar = el.querySelector('.twes-shell-bar');
    for (const id of ['camera-open', 'phone-pair', 'customer-screen-open']) {
      expect(bar?.querySelector(`[data-testid="${id}"]`)).toBeNull();
    }
    expect(byTestId('scan-tools')?.getAttribute('aria-label')).toBe('Scanner');

    await click('scan-tools');
    const shown = [...document.querySelectorAll('.cdk-overlay-container [data-testid]')].map(
      (item) => item.getAttribute('data-testid'),
    );
    expect(shown).toEqual(
      expect.arrayContaining(['camera-open', 'phone-pair', 'customer-screen-open']),
    );
    (document.querySelector('.cdk-overlay-backdrop') as HTMLElement | null)?.click();
  });

  it('shows no counter-tools menu on a phone to somebody with none of them', async () => {
    permissions.set(['customer.read']);
    modules.set(['customers']);
    width.next(390);
    const { byTestId } = await render();

    expect(byTestId('scan-tools')).toBeNull();
  });

  it('names every rail control that shows no words once folded, with a tooltip', async () => {
    permissions.set(['customer.write', 'customer.read', 'user.read']);
    theme.sidebar.set('rail');
    const { byTestId } = await render();
    for (const id of ['sidebar-toggle', 'create-open', 'nav-settings']) {
      expect(byTestId(id)?.classList.contains('mat-mdc-tooltip-trigger'), id).toBe(true);
    }
  });

  it('keeps a short label under each destination’s icon once folded, as at 1024 px', async () => {
    // docs/SPEC.md § 7, 2026-09-24 22:51 (row 123): the 80 px rail keeps a short label under each icon.
    permissions.set(['delivery_note.read', 'user.read']);
    modules.set(['delivery_notes']);
    theme.sidebar.set('rail');
    const { byTestId } = await render();
    const home = byTestId('nav-home');
    expect(home?.querySelector('.twes-rail-short')?.textContent?.trim()).toBe('Accueil');
    expect(home?.querySelector('.sr-only')).toBeNull();
    expect(home?.classList.contains('mat-mdc-tooltip-trigger')).toBe(false);
    expect(
      byTestId('nav-delivery-notes')?.querySelector('.twes-rail-short')?.textContent?.trim(),
    ).toBe('Livraisons');
    // What is not built yet still says so, folded: a dot to see, the word to hear.
    const register = byTestId('nav-register');
    expect(register?.querySelector('[data-testid="soon"]')?.textContent).toContain('Bientôt');
    expect(register?.querySelector('.twes-soon-dot')).not.toBeNull();
    // Each label is Material's title, never the default slot, which draws a row two lines tall (84 px measured).
    for (const id of ['nav-home', 'nav-register']) {
      expect(
        byTestId(id)?.querySelector('.mat-mdc-list-item-unscoped-content .twes-rail-short'),
        id,
      ).toBeNull();
      expect(
        byTestId(id)?.querySelector('.mdc-list-item__primary-text.twes-rail-short'),
        id,
      ).not.toBeNull();
    }
  });

  // 2026-09-26 sidebar review: the folded rail keeps its sections apart, and « Mon compte » says where the person is.
  it('keeps each section apart by a line once folded, its name still read', async () => {
    modules.set(['customers', 'inventory']);
    permissions.set(['customer.read', 'user.read', 'stock.read']);
    theme.sidebar.set('rail');
    const { el } = await render();
    const headings = [...el.querySelectorAll<HTMLElement>('.twes-rail-overline')];
    expect(headings.length).toBeGreaterThan(1);
    for (const heading of headings) {
      expect(heading.classList.contains('sr-only'), heading.textContent ?? '').toBe(false);
      expect(heading.classList.contains('is-divider')).toBe(true);
      expect(heading.querySelector('.sr-only')?.textContent?.trim()).not.toBe('');
    }
  });

  it('marks the member as where the person is on « Mon compte »', async () => {
    const { fixture, byTestId } = await render();
    expect(byTestId('user-menu')?.getAttribute('aria-current')).toBeNull();

    await TestBed.inject(Router).navigateByUrl('/account');
    fixture.detectChanges();
    await fixture.whenStable();

    expect(byTestId('user-menu')?.getAttribute('aria-current')).toBe('page');
    expect(byTestId('user-menu')?.classList.contains('is-current')).toBe(true);
  });

  it('shows none of a company’s pages until the sign-in has proved itself for it, then opens the one asked', async () => {
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/customers');
    const asked: EntryAsked = {
      companyId: 'c1',
      companyName: 'Demo',
      passkey: false,
      code: false,
      password: true,
    };
    entry.asked.set(asked);
    entry.blocking.set(true);
    me.set({ ...owner, companyProof: { passkey: false, code: false, password: true } });
    CountingPage.built = 0;
    const { fixture, byTestId } = await render();
    fixture.detectChanges();
    await fixture.whenStable();

    expect(byTestId('company-proof-panel')).not.toBeNull();
    expect(CountingPage.built).toBe(0);
    expect(entry.prove).toHaveBeenCalledWith();

    entry.asked.set(null);
    entry.blocking.set(false);
    me.set({ ...owner, companyProof: null });
    fixture.detectChanges();
    await fixture.whenStable();

    expect(byTestId('company-proof-panel')).toBeNull();
    expect(CountingPage.built).toBe(1);
  });

  it('keeps the open page when a proof lapses under it, the question asked over what it shows', async () => {
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/customers');
    const { fixture, byTestId } = await render();
    CountingPage.built = 0;
    fixture.detectChanges();
    await fixture.whenStable();
    const before = CountingPage.built;

    entry.asked.set({
      companyId: 'c1',
      companyName: 'Demo',
      passkey: false,
      code: false,
      password: true,
    });
    me.set({ ...owner, companyProof: { passkey: false, code: false, password: true } });
    fixture.detectChanges();
    await fixture.whenStable();

    expect(byTestId('company-proof-panel')).toBeNull();
    expect(CountingPage.built).toBe(before);
  });

  it('rebuilds the open screen when the company changes, so it never shows the last one’s rows', async () => {
    // The session refreshes on a switch, but a page that loaded its data in its constructor kept showing the
    // previous company's until the browser was refreshed (developer, 2026-09-20).
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/customers');
    const { fixture } = await render();
    CountingPage.built = 0;
    fixture.detectChanges();
    await fixture.whenStable();
    const before = CountingPage.built;

    me.set({ ...owner, company: { ...owner.company!, id: 'c2', name: 'Autre' } });
    fixture.detectChanges();
    await fixture.whenStable();

    expect(CountingPage.built).toBe(before + 1);
  });

  it('reads the session and the switcher’s list again when the company or a membership changes', async () => {
    // A new logo reached the session at once but the switcher drew the list read when the shell opened, until a reload.
    await render();
    companies.load.mockClear();
    auth.checkSession.mockClear();

    await announceSaved('company', 'c1');

    expect(auth.checkSession).toHaveBeenCalledTimes(1);
    expect(companies.load).toHaveBeenCalledTimes(1);

    await announceSaved('membership', 'm1');

    expect(companies.load).toHaveBeenCalledTimes(2);
  });

  it.each([...SESSION_KINDS])(
    'counts « À surveiller » again when the session changes (%s): what it counts depends on the reader’s role',
    async (kind) => {
      // A member raised to validator was not told drafts waited for them; lowered, they kept a count they may not act on.
      permissions.set(['customer.read', 'company.read']);
      await render();
      watch.load.mockClear();

      await announceSaved(kind, 'x1');

      expect(watch.load).toHaveBeenCalledWith('c1');
    },
  );

  it('asks whether the session still stands once the connection is back, once', async () => {
    // A session ended on another device while this tab's connection was away was never said: its live change was lost.
    // One read answers both what the session holds now and whether it still stands: the tab read it twice.
    await render();
    auth.refresh.mockClear();
    auth.checkSession.mockClear();

    TestBed.inject(LiveChanges).reconnected();
    await Promise.resolve();

    expect(auth.checkSession).toHaveBeenCalledTimes(1);
    expect(auth.refresh).not.toHaveBeenCalled();
  });

  it.each(['subscription', 'payment_declaration', 'support_grant'])(
    'reads the session again when the operator changes the company’s standing (%s)',
    async (kind) => {
      // An owner whose payment the operator confirmed still read « abonnement expiré » until they signed out.
      await render();
      auth.checkSession.mockClear();

      await announceSaved(kind, 'x1');

      expect(auth.checkSession).toHaveBeenCalledTimes(1);
    },
  );

  it.each(['suspended', 'pending'])(
    'goes to the page that says why once the open company is %s, rather than leave its screen refused',
    async (status) => {
      // The guard runs only on a navigation: the operator's suspension left every request of the screen answering 404.
      const router = TestBed.inject(Router);
      await router.navigateByUrl('/customers');
      const { fixture } = await render();

      me.set({ ...owner, company: { ...owner.company!, status } });
      fixture.detectChanges();
      await fixture.whenStable();

      expect(router.url).toBe('/awaiting-approval');
    },
  );

  it('stays where it is once its owner closes the company, which the notice above the page says', async () => {
    // Closed down, a company is kept, not shut: its members read it in the shell until its retention ends.
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/customers');
    const { fixture, el } = await render();

    me.set({
      ...owner,
      company: {
        ...owner.company!,
        status: 'closed',
        closing: { retainUntil: '2036-12-31', reopenUntil: '2020-01-01T00:00:00+00:00' },
      },
    });
    fixture.detectChanges();
    await fixture.whenStable();

    expect(router.url).toBe('/customers');
    expect(el.querySelector('[data-testid="closed-notice"]')).not.toBeNull();
  });

  it('stays where it is while the company works', async () => {
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/customers');
    const { fixture } = await render();

    me.set({ ...owner, user: { ...owner.user, displayName: 'Amel B. Salah' } });
    fixture.detectChanges();
    await fixture.whenStable();

    expect(router.url).toBe('/customers');
  });

  it('keeps the screen it has when the session refreshes without changing company', async () => {
    // Rebuilding on every refresh would throw away a half-filled form each time the shell re-reads the session.
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/customers');
    const { fixture } = await render();
    CountingPage.built = 0;
    fixture.detectChanges();
    await fixture.whenStable();
    const before = CountingPage.built;

    me.set({ ...owner, user: { ...owner.user, displayName: 'Amel B. Salah' } });
    fixture.detectChanges();
    await fixture.whenStable();

    expect(CountingPage.built).toBe(before);
  });

  it('opens the settings on the first settings page the user may see', async () => {
    const { fixture, byTestId } = await render();
    expect(byTestId('nav-settings')?.getAttribute('href')).toBe('/members');

    permissions.set(['user.read', 'company.settings']);
    fixture.detectChanges();
    await fixture.whenStable();
    expect(byTestId('nav-settings')?.getAttribute('href')).toBe('/company/profile');
  });

  it('keeps the full menu beside the settings list, as the approved board draws it', async () => {
    // The round-6 settings board shows the labelled rail beside the area's own list; the area still takes the whole
    // width, with no gutter and no cap, so its list docks against the rail.
    theme.settingsSidebar.set('expanded');
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/members');
    const { el, byTestId, fixture } = await render();

    expect(byTestId('shell-nav')?.getAttribute('data-sidebar')).toBe('expanded');
    const main = el.querySelector('main');
    expect(main?.className).not.toContain('max-w-6xl');
    expect(main?.getAttribute('data-settings')).toBe('true');

    await router.navigateByUrl('/invoices');
    fixture.detectChanges();
    await fixture.whenStable();
    expect(el.querySelector('main')?.className).toContain('max-w-6xl');
    expect(el.querySelector('main')?.getAttribute('data-settings')).toBe('false');
  });

  it('closes every page with the legal line, inside the page so it scrolls with it (row 147)', async () => {
    const { fixture, el } = await render();
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/invoices');
    fixture.detectChanges();
    await fixture.whenStable();
    const main = el.querySelector('main');
    expect(main?.lastElementChild?.tagName.toLowerCase()).toBe('app-legal-footer');

    // In settings the area draws it under the page beside its list, never under the list itself.
    await router.navigateByUrl('/members');
    fixture.detectChanges();
    await fixture.whenStable();
    expect(el.querySelector('main app-legal-footer')).toBeNull();
  });

  it('says what is stored on a first visit as the last row of the page, after it, over nothing', async () => {
    const { el } = await render();
    const notice = el.querySelector('app-cookie-notice');
    expect(el.querySelector('[data-testid="cookie-notice"]')).not.toBeNull();
    expect(notice?.closest('main')).toBeNull();
    const main = el.querySelector('main');
    expect(notice!.compareDocumentPosition(main!) & Node.DOCUMENT_POSITION_PRECEDING).toBeTruthy();
  });

  it('lets the menu be folded inside settings, remembered apart from the rest', async () => {
    theme.settingsSidebar.set('expanded');
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/members');
    const { byTestId, click, fixture } = await render();

    await click('sidebar-toggle');
    expect(theme.toggleSidebar).toHaveBeenCalledWith(true);

    theme.settingsSidebar.set('rail');
    fixture.detectChanges();
    await fixture.whenStable();
    expect(byTestId('shell-nav')?.getAttribute('data-sidebar')).toBe('rail');

    await router.navigateByUrl('/invoices');
    fixture.detectChanges();
    await fixture.whenStable();
    expect(byTestId('shell-nav')?.getAttribute('data-sidebar')).toBe('expanded');
  });

  it('writes the [ key to the menu the person is looking at', async () => {
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/members');
    const { fixture } = await render();

    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: '[', bubbles: true }));
    expect(theme.toggleSidebar).toHaveBeenLastCalledWith(true);

    await router.navigateByUrl('/invoices');
    fixture.detectChanges();
    await fixture.whenStable();
    // A hand needs far longer than a scanner between two keys; two presses within SCAN_GAP_MS read as a scan.
    await new Promise((resolve) => setTimeout(resolve, SCAN_GAP_MS + 10));
    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: '[', bubbles: true }));
    expect(theme.toggleSidebar).toHaveBeenLastCalledWith(false);
  });

  // docs/SPEC.md § 7, 2026-09-26 11:17 (row 151): ] folds the Paramètres list, as [ folds the menu.
  it('folds the Paramètres list with ], only in the settings area and where the list sits beside the page', async () => {
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/members');
    const { fixture } = await render();
    const press = () =>
      document.body.dispatchEvent(new KeyboardEvent('keydown', { key: ']', bubbles: true }));

    press();
    // Held for one scan gap: a scanner's code may begin with "]" (its symbology identifier).
    expect(theme.toggleSettingsList).not.toHaveBeenCalled();
    await pause();
    expect(theme.toggleSettingsList).toHaveBeenCalledTimes(1);

    await router.navigateByUrl('/invoices');
    fixture.detectChanges();
    await fixture.whenStable();
    press();
    await pause();
    expect(theme.toggleSettingsList).toHaveBeenCalledTimes(1);

    // Narrower, the list and a page take turns: there is no list beside the page to fold.
    await router.navigateByUrl('/members');
    width.next(900);
    fixture.detectChanges();
    await fixture.whenStable();
    press();
    await pause();
    expect(theme.toggleSettingsList).toHaveBeenCalledTimes(1);
  });

  it('leaves ] to the field being typed in', async () => {
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/members');
    await render();
    const field = document.createElement('input');
    document.body.append(field);
    field.focus();
    field.dispatchEvent(new KeyboardEvent('keydown', { key: ']', bubbles: true }));
    await pause();
    expect(theme.toggleSettingsList).not.toHaveBeenCalled();
    field.remove();
  });

  it('shows the working company at the head of a phone’s bar, with the search, the bell and the member', async () => {
    width.next(390);
    const { byTestId, el } = await render();

    const company = byTestId('company-name');
    expect(company?.closest('header')).not.toBeNull();
    const leading = el.querySelector('[data-testid="top-bar-leading"]');
    expect(leading?.contains(company as Node)).toBe(true);
    // Cut short rather than pushing the bar's controls off, at the name's own end in either direction.
    expect(company?.className).toContain('twes-value');
    expect(company?.getAttribute('dir')).toBe('auto');
    for (const id of ['command-open', 'notification-bell', 'user-menu']) {
      expect(byTestId(id)?.closest('header'), id).not.toBeNull();
    }
    expect(byTestId('rail-company')).toBeNull();
  });

  it('keeps the settings under Plus on a phone, not in the account menu as well', async () => {
    // On a phone the drawer IS "Plus", so the sidebar entry is already the one way in; a second entry in the
    // account menu is the pair of controls finding 8 removed, one window class down.
    width.next(390);
    const { click, byTestId } = await render();
    expect(byTestId('settings-gear')).toBeNull();
    // The list rather than a page: at this width the two do not fit side by side.
    expect(byTestId('nav-settings')?.getAttribute('href')).toBe('/company');
    await click('user-menu');
    expect(byTestId('account-settings')).toBeNull();
  });

  it('keeps every part of the shell inside a landmark, each named once', async () => {
    const { el } = await render();

    expect(el.querySelector('[data-testid="rail-company"]')?.closest('nav')).not.toBeNull();
    expect(el.querySelector('[data-testid="user-menu"]')?.closest('nav')).not.toBeNull();
    const lists = [...el.querySelectorAll<HTMLElement>('mat-nav-list')];
    expect(lists.length).toBeGreaterThan(0);
    // A name leaves out what is hidden from assistive technology: the fold chevron beside a section's name (row 152).
    const spoken = (node: Element | null): string | undefined => {
      if (node === null) return undefined;
      const copy = node.cloneNode(true) as Element;
      copy.querySelectorAll('[aria-hidden="true"]').forEach((hidden) => hidden.remove());
      return copy.textContent?.trim();
    };
    const names = lists.map(
      (list) =>
        list.getAttribute('aria-label') ??
        spoken(el.querySelector(`#${list.getAttribute('aria-labelledby')}`)),
    );
    expect(names).toEqual(['Vendre', 'Paramètres']);
  });

  it('hides an entry whose permission the user lacks', async () => {
    permissions.set([]);
    const { byTestId } = await render();
    expect(byTestId('nav-home')).not.toBeNull();
    expect(byTestId('settings-gear')).toBeNull();
  });

  it("shows a module's entries only while the company has the module on", async () => {
    permissions.set(['customer.read']);
    const { fixture, byTestId } = await render();
    expect(byTestId('nav-customers')?.textContent).toContain('Clients');

    modules.set([]);
    fixture.detectChanges();
    await fixture.whenStable();

    expect(byTestId('nav-customers')).toBeNull();
    expect(byTestId('nav-home')).not.toBeNull();
  });

  it('collapses the sidebar to a rail from its own foot, every entry still named', async () => {
    const { fixture, byTestId, click } = await render();
    expect(byTestId('shell-nav')?.getAttribute('data-sidebar')).toBe('expanded');
    expect(byTestId('sidebar-toggle')?.closest('[data-testid="shell-nav"]')).not.toBeNull();
    expect(byTestId('sidebar-toggle')?.getAttribute('aria-label')).toBe('Réduire le menu');
    expect(byTestId('nav-home')?.querySelector('.twes-rail-short')).toBeNull();

    await click('sidebar-toggle');
    expect(theme.toggleSidebar).toHaveBeenCalledTimes(1);

    theme.sidebar.set('rail');
    fixture.detectChanges();
    await fixture.whenStable();

    expect(byTestId('shell-nav')?.getAttribute('data-sidebar')).toBe('rail');
    expect(byTestId('sidebar-toggle')?.getAttribute('aria-label')).toBe('Déployer le menu');
    expect(byTestId('nav-home')?.querySelector('.twes-rail-short')?.textContent).toContain(
      'Accueil',
    );
  });

  it('toggles the sidebar with the [ key, but not while typing or with a shortcut', async () => {
    const { el } = await render();
    const press = (target: EventTarget, init: KeyboardEventInit = {}) =>
      target.dispatchEvent(new KeyboardEvent('keydown', { key: '[', bubbles: true, ...init }));

    press(document.body);
    expect(theme.toggleSidebar).toHaveBeenCalledTimes(1);

    const input = document.createElement('input');
    el.appendChild(input);
    press(input);
    press(document.body, { ctrlKey: true });
    press(document.body, { metaKey: true });
    input.remove();
    expect(theme.toggleSidebar).toHaveBeenCalledTimes(1);

    // AltGr types [ on a French PC keyboard and reports Ctrl and Alt together; Option does on a French Mac, Alt alone.
    press(document.body, { ctrlKey: true, altKey: true });
    // A hand needs far longer than a scanner between two keys; two presses within SCAN_GAP_MS read as a scan.
    await new Promise((resolve) => setTimeout(resolve, SCAN_GAP_MS + 10));
    press(document.body, { altKey: true });
    expect(theme.toggleSidebar).toHaveBeenCalledTimes(3);
  });

  it('lays the navigation out by window width: labelled from 1200 px, an 80 px rail with short labels below', async () => {
    const { fixture, byTestId } = await render();
    expect(byTestId('shell-nav')?.getAttribute('data-window')).toBe('expanded');
    expect(byTestId('shell-nav')?.getAttribute('data-sidebar')).toBe('expanded');
    expect(byTestId('bottom-bar')).toBeNull();

    width.next(900);
    fixture.detectChanges();
    await fixture.whenStable();

    expect(byTestId('shell-nav')?.getAttribute('data-window')).toBe('medium');
    // The setting says expanded, but a medium window has no room for labels: the rail is not a choice there.
    expect(byTestId('shell-nav')?.getAttribute('data-sidebar')).toBe('rail');
    expect(byTestId('nav-home')?.querySelector('.twes-rail-short')?.textContent).toContain(
      'Accueil',
    );
    expect(byTestId('sidebar-toggle')).toBeNull();
    expect(byTestId('bottom-bar')).toBeNull();
  });

  it("ignores the [ key below 1200 px, where the rail is not the person's choice", async () => {
    width.next(900);
    await render();
    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: '[', bubbles: true }));
    expect(theme.toggleSidebar).not.toHaveBeenCalled();
  });

  it('puts Accueil, Factures, Créer, Clients and Plus in a bar at the bottom of a phone', async () => {
    // The round-6 phone boards: the two most used destinations, « Créer » in the thumb's middle, then Clients.
    permissions.set(['invoice.read', 'customer.read', 'customer.write', 'product.read']);
    modules.set(['invoices', 'customers', 'products']);
    width.next(390);
    const { byTestId, click } = await render();

    const bar = byTestId('bottom-bar');
    expect(bar?.tagName).toBe('NAV');
    const items = [...(bar?.children ?? [])].map((item) => item.textContent?.replace(/\s+/g, ''));
    expect(items).toEqual([
      'homeAccueil',
      'receipt_longFactures',
      'addCréer',
      'contactsClients',
      'menuPlus',
    ]);
    expect(byTestId('bottom-nav-home')?.getAttribute('href')).toBe('/');
    expect(byTestId('create-open')?.closest('[data-testid="bottom-bar"]')).toBe(bar);
    expect(byTestId('shell-nav')?.getAttribute('data-window')).toBe('compact');
    expect(byTestId('sidebar-toggle')).toBeNull();

    await click('create-open');
    expect(byTestId('create-new-customer')).not.toBeNull();
    (document.querySelector('.cdk-overlay-backdrop') as HTMLElement | null)?.click();
    await settled();

    // Everything else is one tap away: Plus opens the full drawer.
    await click('menu-toggle');
    expect(document.querySelector('mat-sidenav')?.classList.contains('mat-drawer-opened')).toBe(
      true,
    );
  });

  it('fills the phone bar from the next destinations when a module is off', async () => {
    permissions.set(['customer.read', 'product.read']);
    modules.set(['customers', 'products']);
    width.next(390);
    const { byTestId } = await render();
    const labels = [...(byTestId('bottom-bar')?.querySelectorAll('a') ?? [])].map((a) =>
      a.querySelector('span')?.textContent?.trim(),
    );
    expect(labels).toEqual(['Accueil', 'Clients', 'Produits']);
  });

  it('opens the command palette with Ctrl K or ⌘ K, offering only what the user may do', async () => {
    permissions.set(['customer.read', 'customer.write', 'expense.write']);
    await render();
    const open = vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => of(undefined),
    } as never);
    const press = (init: KeyboardEventInit) =>
      document.body.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'k', bubbles: true, cancelable: true, ...init }),
      );

    press({ ctrlKey: true });
    expect(open).toHaveBeenCalledTimes(1);
    const [component, config] = open.mock.calls[0] as [unknown, { data: { commands: Command[] } }];
    expect(component).toBe(CommandPalette);
    // Expenses is off for this company: its creation is not offered even with the permission.
    // Then what is not built yet, from the API's catalogue, marked (row 150).
    expect(config.data.commands.map((command) => command.key)).toEqual([
      'new-customer',
      'goto-home',
      'goto-customers',
      'new-register',
      'goto-register',
      'goto-declarations',
    ]);
    expect(
      config.data.commands.filter(
        (command) => (command.group === 'create' || command.group === 'goto') && command.coming,
      ),
    ).toHaveLength(3);

    press({ metaKey: true });
    expect(open).toHaveBeenCalledTimes(2);
    // AltGr+K is a character on some layouts, not a shortcut; a bare k is typing.
    press({ ctrlKey: true, altKey: true });
    press({});
    expect(open).toHaveBeenCalledTimes(2);
  });

  it('opens the help with ?, and from it the shortcut sheet when the person asks for the keys', async () => {
    await render();
    const answers: unknown[] = ['shortcuts', undefined];
    const open = vi
      .spyOn(TestBed.inject(MatDialog), 'open')
      .mockImplementation(() => ({ afterClosed: () => of(answers.shift()) }) as never);

    document.body.dispatchEvent(
      new KeyboardEvent('keydown', { key: '?', bubbles: true, cancelable: true }),
    );

    expect(open.mock.calls.map((call) => call[0])).toEqual([HelpPanel, ShortcutsSheet]);
  });

  it('starts the guide chosen in the help, over the page itself', async () => {
    const { byTestId } = await render();
    const start = vi.spyOn(TestBed.inject(TourGuide), 'start').mockResolvedValue(undefined);
    vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => of({ tour: TOURS[0] }),
    } as never);

    byTestId('help-open')!.click();

    expect(start).toHaveBeenCalledWith(TOURS[0]);
  });

  it('runs what the screen on view declared for a key, and ignores that key while typing', async () => {
    const { el } = await render();
    let ran = 0;
    declareScreenActions([
      { id: 'save', label: 'invoices.save', shortcut: 's', run: () => (ran += 1) },
    ]);
    const press = (target: EventTarget) =>
      target.dispatchEvent(
        new KeyboardEvent('keydown', { key: 's', bubbles: true, cancelable: true }),
      );

    press(document.body);
    // A shortcut waits out the scan gap: until then the key could be the first of a scanned code.
    await pause();
    expect(ran).toBe(1);

    // The same key inside a field is the letter S, which is the reason this whole check exists.
    const input = document.createElement('input');
    el.appendChild(input);
    press(input);
    input.remove();
    await pause();
    expect(ran).toBe(1);

    // And a key no screen declared is nobody's: it must not be swallowed.
    const other = new KeyboardEvent('keydown', { key: 'z', bubbles: true, cancelable: true });
    document.body.dispatchEvent(other);
    expect(other.defaultPrevented).toBe(false);
  });

  it('runs no shortcut for the first letter of a scanned code', async () => {
    permissions.set(['product.read']);
    modules.set(['products', 'scanning']);
    await render();
    let issued = 0;
    declareScreenActions([
      { id: 'issue', label: 'invoices.issue', next: true, run: () => (issued += 1) },
    ]);
    const open = vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => of(undefined),
    } as never);

    // A supplier's own code is free text: this one starts with the key that issues an invoice.
    burst(document.body, [...'E-4711', 'Enter']);
    await pause();

    expect(issued).toBe(0);
    expect(open).toHaveBeenCalledTimes(1);
  });

  it('runs the next step with E, asking first when its button would (docs/SPEC.md § 7, 2026-09-24 22:51)', async () => {
    await render();
    let saved = 0;
    let issued = 0;
    declareScreenActions([
      { id: 'save', label: 'invoices.save', shortcut: 's', primary: true, run: () => (saved += 1) },
      {
        id: 'issue',
        label: 'invoices.issue',
        next: true,
        confirm: {
          kind: 'corrigeable' as const,
          title: 't',
          message: 'm',
          confirmLabel: 'c',
          keepLabel: 'k',
        },
        run: () => (issued += 1),
      },
    ]);
    const open = vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => of(true),
    } as never);
    const e = new KeyboardEvent('keydown', { key: 'E', bubbles: true, cancelable: true });

    document.body.dispatchEvent(e);
    expect(e.defaultPrevented).toBe(true);
    await pause();

    expect(open.mock.calls[0][0]).toBe(ConfirmDialog);
    expect([saved, issued]).toEqual([0, 1]);
  });

  it('leaves E to nobody on a screen whose state has no next step', async () => {
    await render();
    declareScreenActions([
      { id: 'save', label: 'invoices.save', shortcut: 's', primary: true, run: () => undefined },
    ]);
    const e = new KeyboardEvent('keydown', { key: 'e', bubbles: true, cancelable: true });
    document.body.dispatchEvent(e);

    expect(e.defaultPrevented).toBe(false);
  });

  it('opens a new document with N on its own list, and nowhere else', async () => {
    permissions.set(['customer.read', 'customer.write']);
    const { fixture } = await render();
    const router = TestBed.inject(Router);
    const press = () => {
      const n = new KeyboardEvent('keydown', { key: 'n', bubbles: true, cancelable: true });
      document.body.dispatchEvent(n);
      return n;
    };

    // On the invoices list with invoices off for this company, N has nothing to create.
    await router.navigateByUrl('/invoices');
    fixture.detectChanges();
    const go = vi.spyOn(router, 'navigateByUrl').mockResolvedValue(true);
    expect(press().defaultPrevented).toBe(false);
    await pause();
    expect(go).not.toHaveBeenCalled();

    go.mockRestore();
    await router.navigateByUrl('/customers');
    fixture.detectChanges();
    const again = vi.spyOn(router, 'navigateByUrl').mockResolvedValue(true);
    expect(press().defaultPrevented).toBe(true);
    await pause();
    expect(again).toHaveBeenCalledWith('/customers/new');
  });

  it('opens the search with /, held like any bare key since a code may carry one', async () => {
    await render();
    const open = vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => of(undefined),
    } as never);
    const slash = new KeyboardEvent('keydown', { key: '/', bubbles: true, cancelable: true });

    document.body.dispatchEvent(slash);
    // Taken from the browser at once: Firefox would open its quick-find on it.
    expect(slash.defaultPrevented).toBe(true);
    expect(open).not.toHaveBeenCalled();
    await pause();

    expect(open.mock.calls[0][0]).toBe(CommandPalette);
  });

  it('opens what a scan names when a scanner types a code with no field focused', async () => {
    permissions.set(['product.read']);
    modules.set(['products', 'scanning']);
    const { el } = await render();
    let saved = 0;
    declareScreenActions([
      { id: 'save', label: 'products.save', shortcut: 's', run: () => (saved += 1) },
    ]);
    const open = vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => of(undefined),
    } as never);
    // A wedge types the whole code and Enter within a millisecond or two of each other.
    const scan = (target: EventTarget, code: string) => burst(target, [...code, 'Enter']);

    // docs/SPEC.md § 7, 2026-09-25 10:13: the card learns which product's page is on view.
    TestBed.inject(ProductOnView).show({ id: 'p7', reference: 'ART-007' });
    scan(document.body, '0s123');

    await vi.waitFor(() => expect(open).toHaveBeenCalledTimes(1));
    const [component, config] = open.mock.calls[0] as [unknown, { data: ProductScanCardData }];
    expect(component).toBe(ProductScanCard);
    expect(config.data.code).toBe('0s123');
    expect(config.data.onView).toEqual({ id: 'p7', reference: 'ART-007' });
    // The s inside the code is part of the scan, not the screen's save.
    expect(saved).toBe(0);

    // Inside a field the scan is the field's.
    const input = document.createElement('input');
    el.appendChild(input);
    scan(input, '3017620422003');
    input.remove();
    await settled();
    expect(open).toHaveBeenCalledTimes(1);
  });

  it('opens the card of the next code in place of the one on view, and keeps it for the same code', async () => {
    permissions.set(['product.read']);
    modules.set(['products', 'scanning']);
    await render();
    const cards: { code: string; close: () => void }[] = [];
    vi.spyOn(TestBed.inject(MatDialog), 'open').mockImplementation(((
      _: unknown,
      config: { data: ProductScanCardData },
    ) => {
      const closed = new Subject<void>();
      const close = vi.fn(() => {
        closed.next();
        closed.complete();
      });
      cards.push({ code: config.data.code, close });
      return { close, afterClosed: () => closed };
    }) as never);
    const bus = TestBed.inject(ScanBus);

    await bus.receive('A-1', 'phone');
    await bus.receive('A-1', 'phone');
    expect(cards.map(({ code }) => code)).toEqual(['A-1']);
    expect(cards[0].close).not.toHaveBeenCalled();

    await bus.receive('B-2', 'camera');
    expect(cards.map(({ code }) => code)).toEqual(['A-1', 'B-2']);
    expect(cards[0].close).toHaveBeenCalledOnce();

    cards[1].close();
    await bus.receive('B-2', 'phone');
    expect(cards.map(({ code }) => code)).toEqual(['A-1', 'B-2', 'B-2']);
  });

  it('reads a scan whose characters a French keyboard types with AltGr, as a GS1 prefix is', async () => {
    permissions.set(['product.read']);
    modules.set(['products', 'scanning']);
    await render();
    const open = vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => of(undefined),
    } as never);

    // AltGr reports Ctrl and Alt together and TYPES the character: "]" is AltGr ) on AZERTY.
    burst(document.body, [...']C10113017620422000', 'Enter'], (key) =>
      key === ']' ? { ctrlKey: true, altKey: true } : {},
    );

    await vi.waitFor(() => expect(open).toHaveBeenCalledTimes(1));
    expect((open.mock.calls[0] as [unknown, { data: { code: string } }])[1].data.code).toBe(
      ']C10113017620422000',
    );
  });

  it('lends a phone as a scanner to somebody who reads the products, and lets it go when the shell goes', async () => {
    permissions.set(['product.read']);
    modules.set(['products', 'scanning']);
    const { fixture, click } = await render();
    const open = vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => of(undefined),
    } as never);

    await click('phone-pair');

    expect(open).toHaveBeenCalledWith(PhonePairingDialog, expect.anything());
    fixture.destroy();
    expect(pairing.end).toHaveBeenCalled();
  });

  // docs/SPEC.md § 7, 2026-10-06 21:02: the scanner is a module; off, nothing offers it and a burst opens nothing.
  it('offers no camera and no phone with the scanner off, and a burst outside a field opens nothing nor runs a key', async () => {
    permissions.set(['product.read']);
    modules.set(['products']);
    const { byTestId } = await render();
    let saved = 0;
    declareScreenActions([
      { id: 'save', label: 'products.save', shortcut: 's', run: () => (saved += 1) },
    ]);
    const open = vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => of(undefined),
    } as never);

    expect(byTestId('camera-open')).toBeNull();
    expect(byTestId('phone-pair')).toBeNull();
    burst(document.body, [...'0s123', 'Enter']);
    await settled();

    expect(open).not.toHaveBeenCalled();
    expect(saved).toBe(0);
  });

  // A scanner's burst shorter than this browser's shortest scan did nothing, and nothing said why: the person took
  // the scanner for broken. Said once a page, as a failure naming the setting and where it is; typing never is.
  it('says once that a scan was too short for this browser, naming the setting, and never for typing', async () => {
    permissions.set(['product.read']);
    modules.set(['products', 'scanning']);
    await render();
    const feedback = TestBed.inject(Feedback) as RecordedFeedback;
    const typed = (keys: readonly string[]) => {
      const start = performance.now();
      keys.forEach((key, index) => {
        const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true });
        Object.defineProperty(event, 'timeStamp', { value: start + index * SCAN_GAP_MS * 4 });
        document.body.dispatchEvent(event);
      });
    };

    typed(['A', '7', 'Enter']);
    await settled();
    expect(feedback.said.filter((toast) => toast.key === 'scan.too_short')).toEqual([]);

    burst(document.body, ['A', '7', 'Enter']);
    burst(document.body, ['B', '8', 'Enter']);
    await settled();

    const said = feedback.said.filter((toast) => toast.key === 'scan.too_short');
    expect(said).toHaveLength(1);
    expect(said[0]).toEqual(
      expect.objectContaining({ kind: 'failure', params: { count: 2, shortest: 4 } }),
    );
  });

  it('says nothing of a short burst with the scanner off', async () => {
    permissions.set(['product.read']);
    modules.set(['products']);
    await render();

    burst(document.body, ['A', '7', 'Enter']);
    await settled();

    expect(
      (TestBed.inject(Feedback) as RecordedFeedback).said.filter(
        (toast) => toast.key === 'scan.too_short',
      ),
    ).toEqual([]);
  });

  // docs/SPEC.md § 7, 2026-10-03 08:20: the customer screen is one click from any page, for whoever may read products.
  it('offers the customer screen to somebody who may read products, as a link to it', async () => {
    permissions.set(['product.read']);
    const { byTestId } = await render();

    expect(byTestId('customer-screen-open')?.getAttribute('href')).toBe('/customer-screen');
  });

  it('offers no customer screen to somebody who may not read products', async () => {
    permissions.set(['customer.read']);
    const { byTestId } = await render();

    expect(byTestId('customer-screen-open')).toBeNull();
  });

  it('offers no phone to somebody who may not read the products', async () => {
    permissions.set(['customer.read']);
    const { byTestId } = await render();

    expect(byTestId('phone-pair')).toBeNull();
  });

  it('opens nothing on a scan for somebody who may not read the products', async () => {
    permissions.set(['customer.read']);
    modules.set(['products', 'customers']);
    await render();
    const open = vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => of(undefined),
    } as never);

    burst(document.body, [...'3017620422003', 'Enter']);

    await settled();
    expect(open).not.toHaveBeenCalled();
  });

  it('gives a scan to the screen that acts on it, counted as typed before it, and Ctrl Z takes it back', async () => {
    modules.set(['customers', 'scanning']);
    const { fixture } = await render();
    const seen: number[] = [];
    let undone = 0;
    TestBed.runInInjectionContext(() =>
      TestBed.inject(ScanBus).handle((scan) => {
        seen.push(scan.times);
        return Promise.resolve({ kind: 'done', key: 'scan.added', undo: () => (undone += 1) > 0 });
      }),
    );
    const open = vi.spyOn(TestBed.inject(MatDialog), 'open');
    const press = (key: string, init: KeyboardEventInit = {}) =>
      document.body.dispatchEvent(
        new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...init }),
      );

    // Typed by hand: the keys are far apart, as a person's are.
    press('5');
    await pause();
    press('x');
    fixture.detectChanges();
    expect(TestBed.inject(ScanBus).multiplier()).toBe(5);
    expect(fixture.nativeElement.querySelector('[data-testid="scan-count"]')).not.toBeNull();

    burst(document.body, [...'3017620422003', 'Enter']);
    await vi.waitFor(() => expect(seen).toEqual([5]));
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('[data-testid="scan-count"]')).toBeNull();
    expect(open).not.toHaveBeenCalled();

    press('z', { ctrlKey: true });
    expect(undone).toBe(1);
  });

  it('asks before a declared key runs something destructive, exactly as its button would', async () => {
    await render();
    let ran = 0;
    declareScreenActions([
      {
        id: 'cancel',
        label: 'invoices.cancel',
        shortcut: 'v',
        destructive: true,
        confirm: {
          kind: 'definitif' as const,
          title: 't',
          message: 'm',
          confirmLabel: 'c',
          keepLabel: 'k',
        },
        run: () => (ran += 1),
      },
    ]);
    const open = vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => of(false),
    } as never);

    document.body.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'v', bubbles: true, cancelable: true }),
    );
    await pause();

    expect(open.mock.calls[0][0]).toBe(ConfirmDialog);
    expect(ran).toBe(0);
  });

  it('leads the palette with what the screen on view can do, before creating and going', async () => {
    permissions.set(['customer.read', 'customer.write']);
    await render();
    declareScreenActions([
      { id: 'issue', label: 'invoices.issue', run: () => undefined },
      // Refused for now — offering a line that answers nothing when chosen reads as a broken palette.
      { id: 'pay', label: 'invoices.pay', disabled: true, run: () => undefined },
    ]);
    const open = vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => of(undefined),
    } as never);

    document.body.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'k', bubbles: true, cancelable: true, ctrlKey: true }),
    );

    const [, config] = open.mock.calls[0] as [unknown, { data: { commands: Command[] } }];
    expect(config.data.commands.map((command) => command.key)).toEqual([
      'screen-issue',
      'new-customer',
      'goto-home',
      'goto-customers',
      'new-register',
      'goto-register',
      'goto-declarations',
    ]);
  });

  it('offers an operator the platform, its legal pages and its texts in the palette, and nobody else', async () => {
    me.set({ ...owner, user: { ...owner.user, isPlatformOperator: true } });
    const { fixture } = await render();
    const open = vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => of(undefined),
    } as never);
    const paletteKeys = () => {
      document.body.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'k', ctrlKey: true, bubbles: true, cancelable: true }),
      );
      const [, config] = open.mock.lastCall as [unknown, { data: { commands: Command[] } }];
      return config.data.commands;
    };

    const operator = paletteKeys().filter((command) => command.key.startsWith('goto-platform'));
    expect(
      operator.map((command) => [command.key, command.group, 'route' in command && command.route]),
    ).toEqual([
      ['goto-platform', 'goto', '/platform'],
      ['goto-platform-legal', 'goto', '/platform/legal'],
      ['goto-platform-texts', 'goto', '/platform/texts'],
    ]);

    me.set(owner);
    await fixture.whenStable();
    expect(paletteKeys().filter((command) => command.key.startsWith('goto-platform'))).toEqual([]);
  });

  it('opens the command palette from the search in the top bar', async () => {
    const { click, byTestId } = await render();
    const open = vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => of(undefined),
    } as never);

    expect(byTestId('command-open')?.closest('header')).not.toBeNull();
    expect(byTestId('command-open')?.getAttribute('aria-keyshortcuts')).toBe('/ Control+K Meta+K');
    // Named even on a phone, where its visible label and shortcut are hidden to save room.
    expect(byTestId('command-open')?.getAttribute('aria-label')).toBe('Rechercher');
    await click('command-open');

    expect(open).toHaveBeenCalledTimes(1);
  });

  it('sends the person back to sign in, saying why, when their session ends while the page is open', async () => {
    const { fixture } = await render();
    const ended = vi.spyOn(TestBed.inject(UnsavedChanges), 'sessionEnded');
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);

    sessionExpired.set(true);
    await fixture.whenStable();

    expect(auth.sessionEnded).toHaveBeenCalledOnce();
    expect(navigate).toHaveBeenCalledWith('/login?expired=1');
    expect(sessionExpired()).toBe(false);
    // The question that navigation may ask about unsaved work names the session that ended (U8).
    expect(ended).toHaveBeenCalledOnce();
  });

  it('keeps the page the session ended on, so signing in again returns to it', async () => {
    const { fixture } = await render();
    const router = TestBed.inject(Router);
    vi.spyOn(router, 'url', 'get').mockReturnValue('/invoices/i1');
    const navigate = vi.spyOn(router, 'navigateByUrl').mockResolvedValue(true);

    sessionExpired.set(true);
    await fixture.whenStable();

    expect(navigate).toHaveBeenCalledWith('/login?expired=1&returnTo=%2Finvoices%2Fi1');
  });

  describe('when the session ends over unsaved work', () => {
    const toastKeys = () =>
      (TestBed.inject(Feedback) as RecordedFeedback).said.map((toast) => toast.key);
    /** The page holds one unsaved field, and the dialog asking about it answers as given. */
    async function lapseOverUnsaved(answer: string | undefined) {
      const { fixture } = await render();
      TestBed.runInInjectionContext(() => TestBed.inject(UnsavedChanges).declare(signal(1)));
      vi.spyOn(TestBed.inject(TextsParts), 'open').mockResolvedValue(undefined);
      const open = vi
        .spyOn(TestBed.inject(MatDialog), 'open')
        .mockReturnValue({ afterClosed: () => of(answer) } as never);
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
      const readAgain = vi.spyOn(TestBed.inject(LiveChanges), 'readAgain');
      sessionExpired.set(true);
      await fixture.whenStable();
      await vi.waitFor(() => expect(open).toHaveBeenCalled());
      await fixture.whenStable();
      return { open, navigate, readAgain };
    }

    it('asks to sign in again over the page before forgetting anything', async () => {
      const { open } = await lapseOverUnsaved('resumed');

      expect(open.mock.calls[0]?.[0]).toBe(SignInAgainDialog);
      expect(TestBed.inject(TextsParts).open).toHaveBeenCalledWith('session-again');
      expect(sessionExpired()).toBe(false);
    });

    it('keeps the page and what is typed once signed in again, and reads the page again', async () => {
      const { navigate, readAgain } = await lapseOverUnsaved('resumed');

      expect(auth.sessionEnded).not.toHaveBeenCalled();
      expect(navigate).not.toHaveBeenCalled();
      expect(readAgain).toHaveBeenCalledOnce();
      expect(toastKeys()).toContain('session_again.resumed');
    });

    it('keeps the page as it is when the person stays, or closes the question', async () => {
      const { navigate } = await lapseOverUnsaved(undefined);

      expect(auth.sessionEnded).not.toHaveBeenCalled();
      expect(navigate).not.toHaveBeenCalled();
    });

    it('sends the person to sign in, asking nothing more, when they leave without saving', async () => {
      const { navigate } = await lapseOverUnsaved('leave');

      expect(auth.sessionEnded).toHaveBeenCalledOnce();
      expect(navigate).toHaveBeenCalledWith('/login?expired=1');
      await expect(firstValueFrom(TestBed.inject(UnsavedChanges).confirmLeave())).resolves.toBe(
        true,
      );
    });

    it('goes home, saying why, once signed in as another person or company', async () => {
      const { navigate } = await lapseOverUnsaved('moved');

      expect(auth.sessionEnded).not.toHaveBeenCalled();
      expect(navigate).toHaveBeenCalledWith('/');
      expect(toastKeys()).toContain('session_again.moved');
    });

    it('falls back to the sign-in page, its leave question naming the session, when the account cannot sign in here', async () => {
      const ended = vi.spyOn(TestBed.inject(UnsavedChanges), 'sessionEnded');
      const { navigate } = await lapseOverUnsaved('elsewhere');

      expect(auth.sessionEnded).toHaveBeenCalledOnce();
      expect(ended).toHaveBeenCalledOnce();
      expect(navigate).toHaveBeenCalledWith('/login?expired=1');
    });

    it('asks once while the question is open, however many requests the session refuses', async () => {
      const { fixture } = await render();
      TestBed.runInInjectionContext(() => TestBed.inject(UnsavedChanges).declare(signal(1)));
      const texts = vi.spyOn(TestBed.inject(TextsParts), 'open').mockResolvedValue(undefined);
      const answer = new Subject<string>();
      const open = vi
        .spyOn(TestBed.inject(MatDialog), 'open')
        .mockReturnValue({ afterClosed: () => answer } as never);

      sessionExpired.set(true);
      await fixture.whenStable();
      await vi.waitFor(() => expect(open).toHaveBeenCalled());
      sessionExpired.set(true);
      await fixture.whenStable();

      // A second question would open the texts at once, before anything it waits for.
      expect(texts).toHaveBeenCalledOnce();
      expect(open).toHaveBeenCalledOnce();
      expect(sessionExpired()).toBe(false);
    });

    it('asks nothing of a demo visitor, whose sandbox went with the session', async () => {
      me.set({ ...owner, user: { ...owner.user, demo: true } });
      const { fixture } = await render();
      TestBed.runInInjectionContext(() => TestBed.inject(UnsavedChanges).declare(signal(1)));
      const open = vi.spyOn(TestBed.inject(MatDialog), 'open');
      vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);

      sessionExpired.set(true);
      await fixture.whenStable();

      expect(open).not.toHaveBeenCalled();
      expect(auth.sessionEnded).toHaveBeenCalledOnce();
    });
  });

  it('forgets a session end that arrived after the last redirect, so a fresh sign-in is not sent straight back', async () => {
    // Several requests refused at once: the first sends the person away, a later one lands once the shell is gone.
    sessionExpired.set(true);
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);

    await render();

    expect(navigate).not.toHaveBeenCalledWith('/login?expired=1');
    expect(auth.sessionEnded).not.toHaveBeenCalled();
    expect(sessionExpired()).toBe(false);
  });

  it('names the signed-in user on the account menu', async () => {
    const { byTestId } = await render();
    expect(byTestId('user-menu')?.querySelector('.twes-avatar')?.getAttribute('data-glyph')).toBe(
      'AS',
    );
    expect(byTestId('user-menu')?.getAttribute('aria-label')).toContain('Amel Ben Salah');
    // The role the row shows is said too, after the name as it is drawn (WCAG 2.5.3, Label in Name).
    expect(byTestId('user-menu')?.getAttribute('aria-label')).toMatch(
      /Amel Ben Salah, Propriétaire$/,
    );
  });

  it('signs out from the account menu and goes to the login page', async () => {
    const { click } = await render();
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);

    await click('user-menu');
    await click('logout');

    expect(auth.logout).toHaveBeenCalledTimes(1);
    expect(navigate).toHaveBeenCalledWith('/login');
  });

  it('stays on the page when the person chooses to keep what they typed rather than sign out', async () => {
    const { click } = await render();
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
    auth.logout.mockResolvedValueOnce(false);

    await click('user-menu');
    await click('logout');

    expect(auth.logout).toHaveBeenCalledTimes(1);
    expect(navigate).not.toHaveBeenCalledWith('/login');
  });

  it('switches to compact density from the account menu', async () => {
    const { click } = await render();
    await click('user-menu');
    await click('density-toggle');
    expect(theme.toggleDensity).toHaveBeenCalledTimes(1);
  });
});
