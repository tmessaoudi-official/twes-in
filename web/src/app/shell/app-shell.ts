// SPDX-License-Identifier: AGPL-3.0-or-later

import { BreakpointObserver } from '@angular/cdk/layout';
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  ElementRef,
  inject,
  isDevMode,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { toSignal } from '@angular/core/rxjs-interop';
import { MatBadgeModule } from '@angular/material/badge';
import { MatButtonModule } from '@angular/material/button';
import { MatDividerModule } from '@angular/material/divider';
import { MatIconModule } from '@angular/material/icon';
import { MatDialog, type MatDialogRef } from '@angular/material/dialog';
import { MatListModule } from '@angular/material/list';
import { MatMenuModule, MatMenuTrigger } from '@angular/material/menu';
import { MatSidenavModule } from '@angular/material/sidenav';
import { MatToolbarModule } from '@angular/material/toolbar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { NavigationEnd, Router, RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { RoleKeyPipe } from '../shared/i18n/role-key';
import { filter, firstValueFrom, map } from 'rxjs';
import { SETTINGS_INDEX } from './settings-area';
import { ErasureBanner } from '../data-erasure/erasure-banner';
import { SupportBanner } from '../support-access/support-banner';
import { DemoBanner } from '../auth/demo-banner';
import { PasskeysMovedBanner } from '../auth/passkeys-moved-banner';
import { CompanyProofPanel } from '../shared/company-proof/company-proof-panel';
import { CompanyEntry } from '../shared/company-proof/company-entry';
import { AuthFacade } from '../auth/auth-facade';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { SubscriptionNoticeBar } from '../licensing/subscription-notice';
import { ClosedCompanyNotice } from '../company/closing/closed-company-notice';
import { CompanyFacade } from '../company/company-facade';
import { CompanySwitcher } from '../company/company-switcher';
import { NotificationBell } from '../notifications/notification-bell';
import { Label } from '../shared/a11y/label';
import { RouteFocus } from '../shared/a11y/route-focus';
import { runAction } from '../shared/actions/run-action';
import type { ActionConfirm, ScreenAction } from '../shared/actions/screen-action';
import { ScreenActions } from '../shared/actions/screen-actions';
import { CookieNotice } from '../shared/legal/cookie-notice';
import { LegalFooter } from '../shared/legal/legal-footer';
import { CountBadge } from '../shared/ui/count-badge';
import { NavScroller } from '../shared/ui/nav-scroller';
import { CutTooltip } from '../shared/ui/cut-tooltip';
import { sectionFolds } from '../shared/ui/section-folds';
import { isBareKeystroke, isTypingTarget, matchesShortcut } from '../shared/actions/shortcuts';
import { keyName, ShortcutsSheet } from '../shared/actions/shortcuts-sheet';
import { ConfirmDialog } from '../shared/ui/confirm-dialog';
import { ActivityBar } from '../shared/feedback/activity-bar';
import { LiveChanges } from '../shared/realtime/live-changes';
import { WatchFacade } from '../watch/watch-facade';
import { WATCHED_KINDS } from '../watch/watch-types';
import { SESSION_KINDS, withSessionKinds } from '../shared/session/session-kinds';
import { Feedback } from '../shared/feedback/feedback';
import { TextsParts } from '../shared/i18n/texts-part';
import type { AgainAnswer } from '../auth/sign-in-again-dialog';
import { RequestActivity } from '../shared/feedback/request-activity';
import { LANGUAGE_NAMES, LanguageFacade } from '../shared/i18n/language-facade';
import { LanguageDialog } from '../shared/i18n/language-dialog';
import { type SchemePreference, ThemeFacade } from '../shared/theme/theme-facade';
import { SettingsFacade } from '../shared/settings/settings-facade';
import { PRESENTATION } from '../shared/settings/settings-registry';
import { ProductScanCard, type ProductScanCardData } from '../products/scan/product-scan-card';
import { PRODUCTS_MODULE } from '../products/products-nav';
import { ProductOnView } from '../products/product-on-view';
import { Camera } from '../shared/scan/camera';
import { CameraScanPanel } from '../shared/scan/camera-scan-panel';
import { PhonePairing } from '../shared/scan/phone-pairing';
import { PhonePairingDialog } from '../shared/scan/phone-pairing-dialog';
import { ScanBus } from '../shared/scan/scan-bus';
import { ScanCount } from '../shared/scan/scan-count';
import { ScanGap } from '../shared/scan/scan-gap';
import { ScanMinLength } from '../shared/scan/scan-min-length';
import { ScanWedge } from '../shared/scan/scan-wedge';
import { SCANNING_MODULE } from '../shared/scan/scanning-module';
import { CommandPalette, type CommandPaletteData } from './command-palette';
import {
  type AppCommand,
  type Command,
  guideCommands,
  MODULE_COMMANDS,
  navCommands,
  type NavigateCommand,
  screenCommands,
} from './commands';
import { TOURS } from './tours';
import { glossaryFor } from './glossary';
import { type HelpChoice, HelpPanel, type HelpPanelData } from './help-panel';
import type { Tour } from '../shared/tour/tour';
import { TourGuide } from '../shared/tour/tour-guide';
import { AppInstall } from '../shared/install/app-install';
import type { IconName } from '../shared/icons/icons';
import {
  CORE_NAV,
  MANAGE_NAV,
  DEV_NAV,
  type Gated,
  isSettingsUrl,
  MODULE_NAV,
  type NavEntry,
  navSections,
  PHONE_BAR_FIRST,
  SETTINGS_NAV,
  SIDEBAR_SECTIONS,
  visibleEntries,
  withComing,
} from './nav-manifest';
import { comingEntries, plannedCommands } from './planned-nav';
import { signInAddress } from '../shared/session/return-to';
import { Immersive } from '../shared/ui/immersive';
import { SETTINGS_BESIDE_WINDOW, WINDOW_CLASS } from '../shared/ui/window-class';
import { typedText } from '../shared/form/typed-text';

/** How many destinations the phone's bottom bar holds beside « Créer » and Plus. */
const BOTTOM_BAR_DESTINATIONS = 3;

/** "Amel Ben Salah" → "AS": the first and last word, which is how people recognise their own initials. */
export function initialsOf(displayName: string): string {
  const words = typedText(displayName).split(/\s+/).filter(Boolean);
  if (words.length === 0) {
    return '?';
  }
  const first = words[0][0] ?? '';
  const last = words.length > 1 ? (words[words.length - 1][0] ?? '') : '';
  return (first + last).toUpperCase();
}

/** The phone's bottom bar height, which what is held at the page's foot stands on. */
const BOTTOM_BAR_HEIGHT = '--twes-bottom-bar-height';
const TOP_BAR_HEIGHT = '--twes-top-bar-height';

/**
 * Every signed-in page sits inside this: the navigation the user may see, where they work, the language and colour
 * scheme, and their account. Pages bring content only.
 */
@Component({
  selector: 'app-shell',
  imports: [
    CutTooltip,
    CountBadge,
    RouterOutlet,
    RouterLink,
    RouterLinkActive,
    MatSidenavModule,
    MatToolbarModule,
    MatListModule,
    MatIconModule,
    MatBadgeModule,
    MatButtonModule,
    NgTemplateOutlet,
    MatMenuModule,
    MatDividerModule,
    MatTooltipModule,
    TranslatePipe,
    RoleKeyPipe,
    CompanySwitcher,
    NotificationBell,
    Label,
    RouteFocus,
    ActivityBar,
    SubscriptionNoticeBar,
    ClosedCompanyNotice,
    NavScroller,
    LegalFooter,
    CookieNotice,
    ErasureBanner,
    SupportBanner,
    DemoBanner,
    PasskeysMovedBanner,
    CompanyProofPanel,
  ],
  templateUrl: './app-shell.html',
  styleUrl: './app-shell.scss',
  host: { '(document:keydown)': 'onKeydown($event)' },
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AppShell {
  private readonly auth = inject(AuthFacade);
  private readonly companies = inject(CompanyFacade);
  private readonly unsaved = inject(UnsavedChanges);
  private readonly router = inject(Router);
  private readonly dialog = inject(MatDialog);
  private readonly guide = inject(TourGuide);
  private readonly screen = inject(ScreenActions);
  /** Whether the person owns the working company: the erasure banner is theirs alone. */
  protected readonly owner = computed(() => this.auth.me()?.company?.role === 'owner');
  protected readonly passkeysElsewhere = computed(
    () => (this.auth.me()?.mfa.passkeysElsewhere ?? 0) > 0,
  );
  private paletteOpen = false;
  private shortcutsOpen = false;
  private cameraOpen = false;
  /** Whether this browser can open a camera here: a secure page and the media devices API. */
  protected readonly cameraAvailable = inject(Camera).available();
  /** A phone lent to this tab as a scanner (slice 4): it lives with the shell, so leaving or signing out ends it. */
  protected readonly phone = inject(PhonePairing);
  /** The customer screen (docs/SPEC.md § 7, 2026-10-03 08:20) reads products, so it is offered to whoever may. */
  protected readonly mayOpenCustomerScreen = computed(
    () => this.auth.me() !== null && this.auth.hasPermission('product.read'),
  );
  /** The scanner is a module (docs/SPEC.md § 7, 2026-10-06 21:02): off, the camera, the phone and a burst's card are gone. */
  protected readonly scanning = computed(() => this.auth.hasModule(SCANNING_MODULE));
  /** Every scan handler needs product.read, so a phone scanning for somebody without it would do nothing. */
  protected readonly mayScan = computed(
    () => this.auth.me() !== null && this.scanning() && this.auth.hasPermission('product.read'),
  );
  /** Whether a phone's bar shows the menu that holds the camera, the phone and the customer screen. */
  protected readonly hasScanTools = computed(
    () =>
      (this.cameraAvailable && this.scanning()) || this.mayScan() || this.mayOpenCustomerScreen(),
  );
  private phoneOpen = false;
  /** The card of the last code scanned that no screen took, while it is open. */
  private scanCard: { readonly code: string; readonly ref: MatDialogRef<ProductScanCard> } | null =
    null;
  private readonly scanGap = inject(ScanGap);
  private readonly scanMinLength = inject(ScanMinLength);
  private readonly wedge = new ScanWedge(
    () => this.scanGap.gap(),
    () => this.scanMinLength.length(),
  );
  private readonly scans = inject(ScanBus);
  private readonly feedback = inject(Feedback);
  private readonly texts = inject(TextsParts);
  private readonly live = inject(LiveChanges);
  /** Whether this page said a burst was shorter than this browser's shortest scan: once is enough to find why. */
  private saidShort = false;
  /** The product whose page is on view, which the scan card offers a code nobody holds to first. */
  private readonly productOnView = inject(ProductOnView);
  private readonly count = new ScanCount();
  /** The count typed for the next scan ("5×"), shown until that scan takes it. */
  protected readonly scanCount = this.scans.multiplier;
  /** A screen shortcut waiting out the scan gap before it runs; see `onKeydown`. */
  private heldShortcut: ReturnType<typeof setTimeout> | null = null;
  private readonly activity = inject(RequestActivity);
  protected readonly theme = inject(ThemeFacade);
  private readonly watch = inject(WatchFacade);
  /** The company whose « À surveiller » this person may read, or null: the count is read for no one else. */
  private readonly watchedCompany = computed(() =>
    this.auth.hasPermission('company.read') ? (this.auth.me()?.company?.id ?? null) : null,
  );
  /** What a menu entry says beside its name, by entry key: « À surveiller » holds the things to act on. */
  protected readonly counts = computed<Readonly<Record<string, number>>>(() => ({
    watch: this.watch.summary()?.count ?? 0,
  }));
  protected readonly language = inject(LanguageFacade);

  protected readonly languageNames = LANGUAGE_NAMES;
  protected readonly schemes: readonly SchemePreference[] = ['auto', 'light', 'dark'];
  protected readonly me = this.auth.me;
  protected readonly signingOut = signal(false);
  /**
   * The window classes of the approved design, as Material 3 draws them: a phone gets a
   * bar of destinations at the bottom and the rest in a drawer, a medium window a rail of icons, and only from 1200 px
   * is there room for labels, which the person may still fold into the rail.
   */
  protected readonly windowClass = inject(WINDOW_CLASS);
  /** A page over the whole window: the shell steps behind it and out of the keyboard's way. */
  protected readonly immersive = inject(Immersive);
  protected readonly handset = computed(() => this.windowClass() === 'compact');
  /** « Installer l'application », offered only where this browser can install it and it is not installed yet. */
  protected readonly install = inject(AppInstall);
  protected readonly installIcon = computed((): IconName =>
    this.handset() ? 'install_mobile' : 'install_desktop',
  );
  private readonly installCommand = computed((): readonly AppCommand[] =>
    this.install.offer() === null
      ? []
      : [
          {
            key: 'install-app',
            labelKey: 'shell.install.menu',
            icon: this.installIcon(),
            group: 'app',
            run: () => this.install.install(),
          },
        ],
  );
  /** The operator's own pages, which no navigation entry names: reachable from anywhere, as every screen is. */
  private readonly operatorCommands = computed((): readonly NavigateCommand[] =>
    this.me()?.user.isPlatformOperator === true
      ? [
          {
            key: 'goto-platform',
            labelKey: 'hello.platform',
            icon: 'admin_panel_settings',
            group: 'goto',
            route: '/platform',
          },
          {
            key: 'goto-platform-legal',
            labelKey: 'shell.platform_legal',
            icon: 'gavel',
            group: 'goto',
            route: '/platform/legal',
          },
          {
            key: 'goto-platform-texts',
            labelKey: 'shell.platform_texts',
            icon: 'edit_note',
            group: 'goto',
            route: '/platform/texts',
          },
        ]
      : [],
  );
  /** The count as the bell writes it: past nine, 9+. */
  protected badge(count: number): string {
    return count > 9 ? '9+' : String(count);
  }
  /**
   * What the labelled menu names an entry: a planned module by its short name where it has one, as its whole name is on
   * the page it opens and beside the « Bientôt » chip « Envoi par e-mail et relances » broke at « e- ». A method, not an
   * `@let`: the branch must keep the title as its one root, or Angular projects it into the default slot.
   */
  protected menuLabel(entry: NavEntry): string {
    return (entry.coming ? entry.shortLabelKey : undefined) ?? entry.labelKey;
  }
  protected readonly sections = computed(() =>
    navSections(
      withComing(
        this.visible([...CORE_NAV, ...MODULE_NAV, ...MANAGE_NAV, ...DEV_NAV]),
        this.visible(comingEntries(this.me()?.plannedModules)),
        this.theme.showComing(),
      ),
      SIDEBAR_SECTIONS,
    ),
  );
  /**
   * The gear opens the first settings page this user may see, and is absent when there is none. On a phone the list and
   * a page do not fit side by side, so it opens the list.
   */
  protected readonly settingsRoute = computed(() => {
    const first = this.visible(SETTINGS_NAV)[0]?.route ?? null;
    return first !== null && this.handset() ? SETTINGS_INDEX : first;
  });
  protected readonly initials = computed(() => initialsOf(this.me()?.user.displayName ?? ''));
  /** Which company the open screen was built for; the outlet is keyed on it. */
  protected readonly workingCompany = computed(() => this.me()?.company?.id ?? null);
  /** Whether the working company, just entered, waits for this sign-in to prove itself: its pages are not drawn until it has. */
  protected readonly entryAsked = inject(CompanyEntry).blocking;
  /**
   * What the command palette offers this user: what the screen on view can do, then the modules' commands, then a
   * way to every screen they may see. The screen's own actions are not gated here — a screen that declared one has
   * already decided the person may run it, and re-deciding from a permission name it never gave would drop it.
   */
  protected readonly commands = computed((): readonly Command[] => [
    ...screenCommands(this.screen.actions()),
    ...this.visible([
      ...MODULE_COMMANDS,
      ...navCommands([...CORE_NAV, ...MODULE_NAV, ...MANAGE_NAV, ...SETTINGS_NAV]),
    ]),
    // What is not built yet, after what works, marked, and gone with « Montrer ce qui arrive » (row 150).
    ...(this.theme.showComing() ? plannedCommands(this.me()?.plannedModules) : []),
    ...this.operatorCommands(),
    ...this.visible(guideCommands(TOURS)),
    ...this.installCommand(),
  ]);
  /** What « Créer » offers this person: the modules' creations they may make, in the palette's order. */
  protected readonly createCommands = computed(() => [
    ...this.visible(MODULE_COMMANDS).filter((command) => command.group === 'create'),
    // What the planned modules will create, after a divider, marked « Bientôt »: each opens its page (row 150).
    ...(this.theme.showComing()
      ? plannedCommands(this.me()?.plannedModules).filter((command) => command.group === 'create')
      : []),
  ]);
  /** Whether « Créer » holds anything that works: a planned creation alone never makes the button appear. */
  protected readonly canCreate = computed(() =>
    this.createCommands().some((command) => command.coming !== true),
  );
  /** « Créer »'s menu, wherever it is drawn: the rail's button from a tablet up, the phone's bar below. */
  private readonly createTrigger = viewChild('createTrigger', { read: MatMenuTrigger });
  private readonly bottomBarElement = viewChild<ElementRef<HTMLElement>>('bottomBarNav');
  private readonly topBarElement = viewChild<ElementRef<HTMLElement>>('topBar');
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  /**
   * The phone's bottom bar: the most used destinations first (`PHONE_BAR_FIRST`), then the sidebar's next ones, three
   * in all; « Créer » goes between the second and the third.
   */
  protected readonly bottomBar = computed(() => {
    // What is not built yet never takes one of the phone's few places.
    const entries = this.sections()
      .flatMap((group) => group.entries)
      .filter((entry) => entry.coming === undefined);
    const first = PHONE_BAR_FIRST.flatMap((key) => entries.filter((entry) => entry.key === key));
    return [...first, ...entries.filter((entry) => !first.includes(entry))].slice(
      0,
      BOTTOM_BAR_DESTINATIONS,
    );
  });
  /**
   * Where the person is, so the shell can answer to it. Read from the router rather than from a child, because the
   * shell folds itself before the settings area exists.
   */
  private readonly url = toSignal(
    inject(Router).events.pipe(
      filter((event): event is NavigationEnd => event instanceof NavigationEnd),
      map((event) => event.urlAfterRedirects),
    ),
    { initialValue: this.router.url },
  );

  /**
   * What N creates here: the creation whose address is this list's own followed by `/new`, so N is a new invoice on
   * the invoices list and nothing on a record or on the home page (docs/SPEC.md § 7, 2026-09-24 22:51).
   */
  private readonly newOnThisList = computed(() => {
    const path = this.url().split(/[?#]/)[0];
    return this.createCommands().find((command) => command.route === `${path}/new`);
  });
  /** The person's single keys (row 125), which the rail's hints and the handler below both read. */
  protected readonly keys = inject(SettingsFacade).value(PRESENTATION.shortcuts);
  protected readonly keyName = keyName;

  /** The menu section holding the page on view, which opens whatever the person folded (row 152). */
  private readonly currentSection = computed(() => {
    const path = this.url().split(/[?#]/)[0];
    const holds = (route: string) =>
      route === '/' ? path === '/' : path === route || path.startsWith(`${route}/`);
    return (
      this.sections().find((group) => group.entries.some((entry) => holds(entry.route)))?.section ??
      null
    );
  });
  /** Each section folds from its heading, remembered per person (docs/SPEC.md § 7, 2026-09-26 12:05, row 152). */
  protected readonly folds = sectionFolds('nav', this.currentSection);

  /** Whether the settings area shows its list beside the page, where `]` folds it (row 151). */
  private readonly settingsBeside = toSignal(
    inject(BreakpointObserver)
      .observe(SETTINGS_BESIDE_WINDOW)
      .pipe(map((state) => state.matches)),
    { initialValue: false },
  );
  /** Whether the settings area is open, which changes both the menu and the room the page is given. */
  protected readonly inSettings = computed(() => isSettingsUrl(this.url()));
  /** « Mon compte » is reached from the member's menu, so the member row is where the person is there. */
  protected readonly onAccount = computed(() => /^\/account(?:[/?#]|$)/.test(this.url()));

  /**
   * A medium window always shows the rail; a wide one shows it when the person chose it; a phone the full drawer.
   * Settings force it: the area is a rail plus a docked list (design review finding 7), and a full menu beside that
   * list took about 650 px of a 1440 px window and cut the tables beside it. A phone keeps the drawer, which is
   * over the page rather than beside it, so nothing is taken from the page there.
   */
  protected readonly rail = computed(() => {
    if (this.windowClass() === 'medium') return true;
    if (this.windowClass() !== 'expanded') return false;
    return (this.inSettings() ? this.theme.settingsSidebar() : this.theme.sidebar()) === 'rail';
  });

  constructor() {
    // The phone's bottom bar is laid over the page: what is held at the page's foot (the cookie notice) stands on it,
    // by its measured height, which its labels and the device's safe area decide.
    effect((onCleanup) => {
      const bar = this.bottomBarElement()?.nativeElement;
      const host = this.host.nativeElement;
      // jsdom, where the component specs run, has no ResizeObserver; a browser always has one.
      if (bar === undefined || typeof ResizeObserver === 'undefined') {
        host.style.removeProperty(BOTTOM_BAR_HEIGHT);
        return;
      }
      const observer = new ResizeObserver(() =>
        host.style.setProperty(BOTTOM_BAR_HEIGHT, `${bar.offsetHeight}px`),
      );
      observer.observe(bar);
      onCleanup(() => observer.disconnect());
    });
    // The top bar stays at the panel's top while it scrolls: what else sticks there (a document's action bar) sticks
    // below it, by its measured height, or slides under it and hides its title (audit V-29).
    effect((onCleanup) => {
      const bar = this.topBarElement()?.nativeElement;
      const host = this.host.nativeElement;
      if (bar === undefined || typeof ResizeObserver === 'undefined') {
        host.style.removeProperty(TOP_BAR_HEIGHT);
        return;
      }
      const observer = new ResizeObserver(() =>
        host.style.setProperty(TOP_BAR_HEIGHT, `${bar.offsetHeight}px`),
      );
      observer.observe(bar);
      onCleanup(() => observer.disconnect());
    });
    // A shortcut still held when the shell goes (signing out) belongs to a screen that is gone with it.
    inject(DestroyRef).onDestroy(() => {
      this.dropHeldShortcut();
      this.phone.end();
    });
    // A scan no screen acts on opens the card of what it names.
    this.scans.fallback((scan) => this.openScan(scan.code));
    // A session that ended while the page was open (expired, or ended from another device) sends the person back to
    // sign in with a word of why, instead of leaving every screen failing one request at a time. A refusal that landed
    // after the last redirect, while no shell was open, belongs to that ended session and must not eject a new one.
    this.activity.acknowledgeExpiry();
    // What changed about this session (a role, a module switched, the company approved, suspended or its
    // subscription changed) shows at once, whoever changed it: another person's change through the connection, this
    // tab's own through its request's answer (`liveChangesInterceptor`). Not the company's name: nothing writes it,
    // `reviseProfile` sets `legalName` and the name is constructor-only.
    effect(() => {
      const companyId = this.watchedCompany();
      if (companyId) untracked(() => void this.watch.load(companyId));
    });
    inject(LiveChanges).reloadOn(
      withSessionKinds(WATCHED_KINDS),
      () => {
        const companyId = this.watchedCompany();
        return companyId ? this.watch.load(companyId) : Promise.resolve();
      },
      inject(DestroyRef),
    );
    // The switcher's list too: a company joined, left or given a new logo is offered as it now is, not as it was when
    // the shell opened. A subscription set or a payment confirmed by the operator moves the company's standing, which
    // the notice bar and the locked page read from the session. A support grant opened or ended reaches an operator on
    // the platform's channel, and the company's members on its own, whose banner says it.
    inject(LiveChanges).reloadOn(
      SESSION_KINDS,
      async () => {
        // Asked rather than only read: the same read says whether the session still stands, so a connection back after
        // losing it (`reconnected` reads every `reloadOn`) asks once, and a session ended meanwhile goes to sign in.
        await Promise.all([this.auth.checkSession(), this.companies.load()]);
      },
      inject(DestroyRef),
    );
    // A session of the person ended somewhere (an operator, another device, a new password): this tab asks whether its
    // own still stands, and goes to sign in at once if not, rather than at its next click. Heard through `on`, not
    // `reloadOn`: it reads no screen's data, so a shared default moved (`SETTINGS_MOVED`) is no reason to ask.
    // reconnect-read: a connection back reads the session through the `reloadOn` above, which asks it as this does.
    inject(LiveChanges).on(['session'], () => void this.auth.checkSession(), inject(DestroyRef));
    // A company suspended, closed or locked while one of its screens is open: the guard runs only on a navigation, so
    // every request would answer a refusal until the next one. The shell goes to the page that says why at once; a
    // form with unsaved changes still asks first.
    effect(() => {
      if (this.auth.companyClosed())
        untracked(() => void this.router.navigateByUrl('/awaiting-approval'));
    });
    effect(() => {
      if (!this.activity.sessionExpired()) return;
      untracked(() => {
        this.activity.acknowledgeExpiry();
        // Every request the lapsed session sends is refused alike: one question at a time.
        if (this.askingAgain) return;
        const me = this.auth.me();
        if (this.unsaved.count() > 0 && me !== null && !me.user.demo) void this.askToSignInAgain();
        else this.toSignIn();
      });
    });
  }

  /** Whether the question about a lapsed session over unsaved work is on screen. */
  private askingAgain = false;

  /** The session is forgotten and the sign-in says why; the page's leave question names the session, not a choice. */
  private toSignIn(): void {
    this.auth.sessionEnded();
    this.unsaved.sessionEnded();
    void this.router.navigateByUrl(signInAddress(this.router.url, true));
  }

  /**
   * The session lapsed over unsaved work: before anything is forgotten the person may sign in again over the page and
   * save it, stay on the page to copy it, or leave it. A demo visitor's sandbox went with the session, so it is not asked.
   */
  private async askToSignInAgain(): Promise<void> {
    this.askingAgain = true;
    try {
      await this.texts.open('session-again');
      const { SignInAgainDialog } = await import('../auth/sign-in-again-dialog');
      const answer = await firstValueFrom(
        this.dialog
          .open<InstanceType<typeof SignInAgainDialog>, unknown, AgainAnswer>(SignInAgainDialog, {
            width: '28rem',
          })
          .afterClosed(),
      );
      switch (answer) {
        case 'resumed':
          this.feedback.success('session_again.resumed');
          // What changed while the session was gone is read again; an open editor keeps what is typed.
          this.live.readAgain();
          return;
        case 'moved':
          // Another account or company now holds the session: the page's work is not theirs to save.
          this.unsaved.savedAndLeaving();
          this.feedback.notice('session_again.moved');
          void this.router.navigateByUrl('/');
          return;
        case 'leave':
          this.unsaved.savedAndLeaving();
          this.toSignIn();
          return;
        case 'elsewhere':
          this.toSignIn();
          return;
        default:
          // Stayed: the page keeps what is typed, to copy; the next refused request asks again.
          return;
      }
    } finally {
      this.askingAgain = false;
    }
  }

  /**
   * `[` collapses or expands the sidebar in a window wide enough for labels, unless someone is typing, a menu or dialog is open, or another shortcut
   * is meant. The key already says a `[` was typed, however the keyboard types it: AltGr on a French PC reports Ctrl
   * and Alt together, Option on a French Mac reports Alt alone. Only Meta, or Ctrl without Alt, is a shortcut.
   */
  protected onKeydown(event: KeyboardEvent): void {
    // Ctrl K (⌘ K on a Mac) opens the palette from anywhere, a field included, as in most tools that have one. AltGr
    // reports Ctrl and Alt together and types a character, so it is not the shortcut.
    if (
      event.key.toLowerCase() === 'k' &&
      !event.defaultPrevented &&
      (event.metaKey || (event.ctrlKey && !event.altKey))
    ) {
      event.preventDefault();
      this.openCommands();
      return;
    }
    // A scanner typing a code with no field focused opens what the code names (docs/SPEC.md § 7, 2026-09-23 01:10).
    // Read before any screen key, so a letter inside a code never runs the screen's shortcut; in a field, or under
    // an overlay, the scan is the field's and the wedge only forgets what it had.
    const reading = this.wedge.read({
      key: event.key,
      at: event.timeStamp,
      editable: isTypingTarget(event.target),
      // AltGr reports Ctrl and Alt together and types a character ("]" on AZERTY): only a bare Ctrl or Meta is a command.
      modified: !isBareKeystroke(event),
    });
    // A scanner's burst below this browser's shortest scan is dropped: said once a page, with the scanner on, naming
    // the setting and where it is, so the person does not take the scanner for broken.
    if (reading.short !== undefined && this.scanning() && !this.saidShort) {
      this.saidShort = true;
      this.feedback.failure('scan.too_short', {
        count: reading.short,
        shortest: this.scanMinLength.length(),
      });
    }
    if (reading.code !== null || reading.claimed) {
      // The key before this one was the first of a scanned code, not a shortcut: what it would have run never runs.
      this.dropHeldShortcut();
      this.count.reset();
      event.preventDefault();
      // The screen on view acts on it when it can (an invoice adds a line); otherwise the card opens. With the
      // scanner off the burst is still read, so its letters run no shortcut, and nothing acts on it.
      if (reading.code !== null && this.scanning()) void this.scans.receive(reading.code, 'wedge');
      return;
    }

    // Everything below is a bare character, so it is a letter wherever a person is writing and while an overlay
    // owns the keyboard. One check, before the keys themselves, rather than one per key.
    if (isTypingTarget(event.target)) {
      this.count.reset();
      return;
    }

    // Ctrl Z outside a field takes back the latest scan, as a till's correction key does.
    if (
      event.key.toLowerCase() === 'z' &&
      !event.defaultPrevented &&
      (event.metaKey || (event.ctrlKey && !event.altKey)) &&
      this.scans.undoLast()
    ) {
      event.preventDefault();
      return;
    }

    // "5×" typed before a scan makes it count five (docs/SPEC.md § 7, 2026-09-23 09:30); Escape forgets the count.
    if (isBareKeystroke(event)) {
      const count = this.count.read(event.key, event.timeStamp);
      if (count !== null) {
        event.preventDefault();
        this.scans.multiplier.set(count);
        return;
      }
    }
    if (event.key === 'Escape' && this.scans.multiplier() !== null) {
      this.scans.multiplier.set(null);
      return;
    }

    if (matchesShortcut(event, '?')) {
      event.preventDefault();
      this.openHelp();
      return;
    }

    if (matchesShortcut(event, ']')) {
      // The Paramètres list folds only where it sits beside the page (docs/SPEC.md § 7, 2026-09-26 11:17, row 151).
      // Held like the shell's letters: a scanner that sends its symbology identifier begins a code with "]".
      if (!this.inSettings() || !this.settingsBeside()) return;
      event.preventDefault();
      this.hold(() => this.theme.toggleSettingsList());
      return;
    }

    if (matchesShortcut(event, '[')) {
      // Only where labels fit: on a rail or a phone drawer there is nothing to fold.
      if (this.windowClass() !== 'expanded') return;
      event.preventDefault();
      this.theme.toggleSidebar(this.inSettings());
      return;
    }

    // The shell's own keys (docs/SPEC.md § 7, 2026-09-24 22:51), the person's or the ruled ones: / searches, C opens « Créer », N a new document on
    // its list, E the next step. Each is taken only when it has something to do, so a key with nothing behind it on
    // this screen stays the browser's; and each is held for one scan gap like a screen's key, since a code may
    // begin with any of them.
    const keys = this.keys();
    if (matchesShortcut(event, keys.search)) {
      // Taken at once even so: Firefox opens its quick-find on a bare /.
      event.preventDefault();
      this.hold(() => this.openCommands());
      return;
    }
    if (matchesShortcut(event, keys.create) && this.canCreate()) {
      event.preventDefault();
      this.hold(() => this.createTrigger()?.openMenu());
      return;
    }
    const creation = this.newOnThisList();
    if (matchesShortcut(event, keys.new) && creation !== undefined) {
      event.preventDefault();
      this.hold(() => void this.router.navigateByUrl(creation.route));
      return;
    }
    const next = this.screen.next();
    if (matchesShortcut(event, keys.next) && next !== undefined) {
      event.preventDefault();
      this.hold(() => this.run(next));
      return;
    }

    // What the screen on view declared, run by the same rule its toolbar runs it by (row 45). The registry has
    // already refused a key the browser or this method owns, so anything reaching here belongs to the screen.
    if (!isBareKeystroke(event)) return;
    const action = this.screen.forKey(event.key);
    if (action === undefined) return;
    event.preventDefault();
    this.hold(() => this.run(action));
  }

  /**
   * Runs a bare key's work after one scan gap: a supplier's or an internal code is free text, and its first letter
   * cannot be told from a hand's until the second arrives — `e` would issue the invoice on view (docs/SPEC.md § 7,
   * 2026-09-23 02:05). The gap is this browser's own, thirty milliseconds unless it measured otherwise, below anything a person notices.
   */
  private hold(work: () => void): void {
    this.dropHeldShortcut();
    this.heldShortcut = setTimeout(() => {
      this.heldShortcut = null;
      work();
    }, this.scanGap.gap());
  }

  /** An action by the rule its button follows: asked first when it asks, nothing when refused for now. */
  private run(action: ScreenAction): void {
    runAction(action, (confirm) =>
      this.dialog
        .open<ConfirmDialog, ActionConfirm, boolean>(ConfirmDialog, {
          data: confirm,
          autoFocus: 'dialog',
        })
        .afterClosed(),
    );
  }

  private dropHeldShortcut(): void {
    if (this.heldShortcut === null) return;
    clearTimeout(this.heldShortcut);
    this.heldShortcut = null;
  }

  /**
   * The « ? » of every screen: the guides this person may follow, those standing on the page on view first, the words
   * the screens use in this company's country, and the way to the keys. A chosen guide starts once the panel is gone.
   */
  protected openHelp(): void {
    if (this.shortcutsOpen) return;
    this.shortcutsOpen = true;
    const here = this.router.url.split(/[?#]/)[0];
    const standsHere = (tour: Tour) => tour.steps.some((step) => step.route === here);
    const tours = [...this.visible(TOURS)].sort(
      (a, b) => Number(standsHere(b)) - Number(standsHere(a)),
    );
    this.dialog
      .open<HelpPanel, HelpPanelData, HelpChoice>(HelpPanel, {
        width: 'min(36rem, calc(100vw - 2rem))',
        autoFocus: 'dialog',
        data: {
          tours,
          glossary: glossaryFor(this.me()?.company?.countryCode),
          support: this.me()?.support,
        },
      })
      .afterClosed()
      .subscribe((choice) => {
        this.shortcutsOpen = false;
        if (choice === 'shortcuts') this.openShortcuts();
        else if (choice !== undefined) void this.guide.start(choice.tour);
      });
  }

  /** The keyboard's sheet: what this page's keys are, and the ones that work everywhere. */
  protected openShortcuts(): void {
    if (this.shortcutsOpen) return;
    this.shortcutsOpen = true;
    this.dialog
      .open(ShortcutsSheet, { width: 'min(32rem, calc(100vw - 2rem))', autoFocus: 'dialog' })
      .afterClosed()
      .subscribe(() => (this.shortcutsOpen = false));
  }

  protected clearScanCount(): void {
    this.scans.multiplier.set(null);
  }

  /**
   * The card of what a scan names, for somebody who may read the products. One at a time: the next code takes the place
   * of the one on view, as a scan nobody shows would be lost; the same code read again keeps its card.
   */
  private openScan(code: string): void {
    if (
      this.scanCard?.code === code ||
      !this.auth.hasModule(PRODUCTS_MODULE) ||
      !this.auth.hasPermission('product.read')
    ) {
      return;
    }
    this.scanCard?.ref.close();
    const ref = this.dialog.open<ProductScanCard, ProductScanCardData>(ProductScanCard, {
      data: { code, onView: this.productOnView.product() },
      width: 'min(36rem, calc(100vw - 2rem))',
      position: { top: '12vh' },
      // The card itself, where its keys are read: the dialog's own container sits above it.
      autoFocus: '[data-testid="product-scan-card"]',
    });
    const card = { code, ref };
    this.scanCard = card;
    // A card closes after the next one opened: only the one on view is forgotten.
    ref.afterClosed().subscribe(() => {
      if (this.scanCard === card) this.scanCard = null;
    });
  }

  /**
   * The camera as a scanner, in a panel that leaves the page usable beside it: no backdrop, bottom corner
   * (docs/SPEC.md § 7, 2026-09-23 09:45, slice 3). One at a time.
   */
  protected openCamera(): void {
    if (this.cameraOpen) return;
    this.cameraOpen = true;
    this.dialog
      .open(CameraScanPanel, {
        hasBackdrop: false,
        // The overlay reads right as the end of the line, so the camera keeps to the corner away from the menu.
        position: { bottom: '1rem', right: '1rem' },
        width: 'min(22rem, calc(100vw - 2rem))',
        autoFocus: '[data-testid="camera-close"]',
        panelClass: 'camera-scan',
      })
      .afterClosed()
      .subscribe(() => (this.cameraOpen = false));
  }

  /** The link a phone claims to scan for this tab (docs/SPEC.md § 7, 2026-09-23 09:45, slice 4). One at a time. */
  protected openPhone(): void {
    if (this.phoneOpen) return;
    this.phoneOpen = true;
    this.dialog
      .open(PhonePairingDialog, { width: 'min(24rem, calc(100vw - 2rem))' })
      .afterClosed()
      .subscribe(() => (this.phoneOpen = false));
  }

  protected openCommands(): void {
    if (this.paletteOpen) return;
    this.paletteOpen = true;
    this.dialog
      .open<CommandPalette, CommandPaletteData>(CommandPalette, {
        data: { commands: this.commands() },
        width: 'min(40rem, calc(100vw - 2rem))',
        position: { top: '12vh' },
        panelClass: 'twes-palette-panel',
        autoFocus: 'first-tabbable',
      })
      .afterClosed()
      .subscribe(() => (this.paletteOpen = false));
  }

  private visible<T extends Gated>(entries: readonly T[]): readonly T[] {
    return visibleEntries(
      entries,
      (permission) => this.auth.hasPermission(permission),
      isDevMode(),
      (module) => this.auth.hasModule(module),
      this.auth.me()?.company?.role ?? null,
    );
  }

  protected async logout(): Promise<void> {
    this.signingOut.set(true);
    let signedOut = true;
    try {
      signedOut = await this.auth.logout();
    } finally {
      this.signingOut.set(false);
      if (signedOut) await this.router.navigateByUrl('/login');
    }
  }

  /** The language list stays searchable however many ship, which a menu cannot hold: the menu opens the dialog. */
  protected chooseLanguage(): void {
    this.dialog.open(LanguageDialog, { autoFocus: 'first-tabbable', width: '24rem' });
  }
}
