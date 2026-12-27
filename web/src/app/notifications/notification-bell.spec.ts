// SPDX-License-Identifier: AGPL-3.0-or-later

import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MatDialog } from '@angular/material/dialog';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
  TranslateService,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import type { SignedInState } from '../auth/auth-types';
import { formatAmount, formatDay, formatMoment } from '../shared/i18n/format';
import { FormatFacade } from '../shared/i18n/format-facade';
import { DocumentDirection } from '../shared/i18n/document-direction';
import { TextsParts } from '../shared/i18n/texts-part';
import { NotificationBell } from './notification-bell';
import { NotificationsFacade } from './notifications-facade';
import type { InboxEntry } from './notifications-types';
import { figuresIn } from '../shared/testing/format';
import type { ReadFailure } from '../shared/errors/unknown-refusal';
import { RouteGates } from '../shell/permission-guard';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      notifications: {
        bell: 'Notifications, {{count}} non lues',
        title: 'Notifications',
        empty: 'Aucune notification',
        empty_unread: 'Rien de non lu',
        unread_older: 'Les non lues sont plus anciennes',
        failed: 'Les notifications ne répondent pas',
        mark_failed: 'Le marquage n’a pas abouti',
        mark_all: 'Tout marquer comme lu',
        close: 'Fermer',
        filter: 'Afficher',
        filter_all: 'Toutes',
        filter_unread: 'Non lues',
        unread: 'Non lue',
        today: 'Aujourd’hui',
        yesterday: 'Hier',
        types: {
          invitation_received: 'Une invitation de {{company}} vous attend',
          invitation_accepted: '{{display_name}} a rejoint l’entreprise',
          unknown: 'Nouvelle notification',
          module_arrived: '« {{label}} » est arrivé pour {{company}}',
          invoice_recurring_drafted: 'Copie de {{number}} pour le {{dueOn}}',
          invoice_recurring_stopped: 'Mise en pause pour {{customer}}',
          invoice_credit_limit_passed: '{{customer}} doit {{owed}} {{currency}} pour {{limit}}',
          stock_low: '{{product}} est tombé à {{on_hand}}, seuil {{point}}',
          support_access_granted: 'Support ouvert jusqu’au {{until}}',
          subscription_lapsing:
            'Couvert jusqu’au {{covered_until}}, restreint après le {{grace_until}}',
          subscription_payment_decided: 'Votre règlement a reçu une réponse',
          subscription_payment_decided_confirmed: 'Règlement confirmé pour {{company}}',
          subscription_payment_decided_refused: 'Règlement non confirmé pour {{company}}',
          invoice_late_fee_not_drafted: 'Frais de retard de {{number}} non préparés',
          invoice_late_fee_not_drafted_refused:
            'Frais de retard de {{number}} refusés par les règles des factures',
          invoice_late_fee_not_drafted_tax_retired:
            'Frais de retard de {{number}} non préparés, la taxe {{code}} est retirée',
        },
      },
      modules: { quotes: 'Devis et commandes' },
    });
  }
}

@Component({ selector: 'app-bell-blank', template: '' })
class Blank {}

const inCompany = (id: string): SignedInState =>
  ({
    user: {
      id: 'u1',
      email: 'a@b.c',
      displayName: 'A',
      locale: 'fr',
      isPlatformOperator: false,
      demo: false,
    },
    company: {
      id,
      name: id,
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
      passkeysHere: 0,
      passkeysGone: 0,
    },
  }) satisfies SignedInState;

// The clock reads 2026-09-14 10:00 in Tunis.
const NOW = new Date('2026-09-14T09:00:00Z');

const unreadEntry: InboxEntry = {
  id: 'n1',
  type: 'invitation.received',
  payload: { company: 'Acme' },
  companyId: null,
  createdAt: '2026-09-14T08:55:00+00:00',
  readAt: null,
};

describe('NotificationBell', () => {
  const me = signal<SignedInState | null>(inCompany('c1'));
  const items = signal<readonly InboxEntry[]>([]);
  const unread = signal(0);
  const permitted = signal(true);
  const failed = signal<ReadFailure | null>(null);
  const markFailed = signal(false);
  const answered = signal(true);
  const texts = { open: vi.fn<(name: string) => Promise<void>>() };
  const facade = {
    items: items.asReadonly(),
    unread: unread.asReadonly(),
    error: failed.asReadonly(),
    markFailed: markFailed.asReadonly(),
    answered: answered.asReadonly(),
    connect: vi.fn(),
    disconnect: vi.fn(),
    refresh: vi.fn(async () => undefined),
    markRead: vi.fn(async () => undefined),
    markAllRead: vi.fn(async () => undefined),
  };

  beforeEach(async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(NOW);
    me.set(inCompany('c1'));
    items.set([]);
    unread.set(0);
    permitted.set(true);
    failed.set(null);
    markFailed.set(false);
    answered.set(true);
    vi.clearAllMocks();
    texts.open.mockReset().mockResolvedValue();
    await TestBed.configureTestingModule({
      imports: [NotificationBell],
      providers: [
        provideRouter([{ path: 'members', component: Blank }]),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        {
          provide: AuthFacade,
          useValue: {
            me: me.asReadonly(),
            needsEnrolment: () => false,
            hasPermission: () => permitted(),
            hasModule: () => true,
            grantedByRole: () => true,
          },
        },
        {
          provide: FormatFacade,
          useValue: {
            ...figuresIn(),
            locale: signal('fr-TN').asReadonly(),
            amount: (value: string, scale: number | null) => formatAmount(value, scale, 'fr-TN'),
            day: (value: string) => formatDay(value, 'fr-TN'),
            moment: (value: string, timeZone?: string) => formatMoment(value, 'fr-TN', timeZone),
          },
        },
        { provide: NotificationsFacade, useValue: facade },
        { provide: TextsParts, useValue: texts },
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    }).compileComponents();
  });

  afterEach(() => {
    TestBed.inject(MatDialog).closeAll();
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
    vi.useRealTimers();
  });

  function render() {
    const fixture = TestBed.createComponent(NotificationBell);
    fixture.detectChanges();
    TestBed.tick();
    return fixture;
  }

  function bell(fixture: ReturnType<typeof render>): HTMLButtonElement {
    return fixture.nativeElement.querySelector('[data-testid="notification-bell"]');
  }

  async function open(fixture: ReturnType<typeof render>): Promise<void> {
    bell(fixture).focus();
    bell(fixture).click();
    await settle(fixture);
  }

  async function settle(fixture: ReturnType<typeof render>): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  const all = (testId: string) =>
    Array.from(document.querySelectorAll<HTMLElement>(`[data-testid="${testId}"]`));
  const text = (element: Element | null | undefined) =>
    element?.textContent?.replace(/\s+/g, ' ').trim();

  const stopped: InboxEntry = {
    ...unreadEntry,
    id: 'n9',
    type: 'invoice.recurring_stopped',
    payload: { customer: 'Atelier', number: 'F-7', cause: 'cancelled' },
  };

  it('says why a recurring invoice stopped once the words that say it are fetched, the general sentence until then', async () => {
    let arrived = (): void => undefined;
    texts.open.mockReturnValue(
      new Promise<void>((resolve) => {
        arrived = () => {
          TestBed.inject(TranslateService).setTranslation(
            'fr',
            {
              notifications: {
                types: {
                  invoice_recurring_stopped_cancelled: 'Brouillon abandonné : {{customer}}',
                },
              },
            },
            true,
          );
          resolve();
        };
      }),
    );
    items.set([stopped]);
    const fixture = render();
    await open(fixture);

    expect(texts.open).toHaveBeenCalledExactlyOnceWith('schedule');
    expect(text(all('notification-item')[0])).toContain('Mise en pause pour Atelier');

    arrived();
    await settle(fixture);
    expect(text(all('notification-item')[0])).toContain('Brouillon abandonné : Atelier');
  });

  it('keeps the general sentence when those words cannot be fetched', async () => {
    texts.open.mockRejectedValue(new Error('offline'));
    items.set([stopped]);
    const fixture = render();
    await open(fixture);
    await settle(fixture);
    expect(text(all('notification-item')[0])).toContain('Mise en pause pour Atelier');
  });

  it('fetches no words a notice has no use for, and says the due day as the screen writes a day', async () => {
    items.set([
      {
        ...unreadEntry,
        type: 'invoice.recurring_drafted',
        payload: { customer: 'Atelier', number: 'F-7', model: 'numbered', dueOn: '2026-10-08' },
      },
    ]);
    await open(render());
    expect(texts.open).not.toHaveBeenCalled();
    expect(text(all('notification-item')[0])).toContain('Copie de F-7 pour le 08/10/2026');
  });

  it('leads nowhere from a notice whose page the reader may not open', async () => {
    const opens = vi.spyOn(TestBed.inject(RouteGates), 'opens').mockReturnValue(true);
    items.set([{ ...unreadEntry, type: 'company.removal_near', payload: { company: 'Acme' } }]);
    const fixture = render();
    await open(fixture);
    expect(document.querySelector('a[href="/accounting-export"]')).not.toBeNull();
    TestBed.inject(MatDialog).closeAll();
    await settle(fixture);

    // Its module is off: the right alone opens nothing.
    opens.mockReturnValue(false);
    await open(fixture);
    expect(all('notification-item')).toHaveLength(1);
    expect(document.querySelector('a[href="/accounting-export"]')).toBeNull();
  });

  it('connects and loads the centre when it appears', () => {
    render();

    expect(facade.connect).toHaveBeenCalledOnce();
    expect(facade.refresh).toHaveBeenCalledOnce();
  });

  it('reconnects when the session moves to another company, and only then', () => {
    render();

    me.set(inCompany('c1'));
    TestBed.tick();
    expect(facade.connect).toHaveBeenCalledOnce();

    me.set(inCompany('c2'));
    TestBed.tick();
    expect(facade.connect).toHaveBeenCalledTimes(2);
  });

  it('reconnects once the company asked is proved, its channel then in the token', () => {
    me.set({ ...inCompany('c2'), companyProof: { passkey: false, code: false, password: true } });
    render();
    TestBed.tick();
    expect(facade.connect).toHaveBeenCalledOnce();

    me.set({ ...inCompany('c2'), companyProof: null });
    TestBed.tick();
    expect(facade.connect).toHaveBeenCalledTimes(2);
    expect(facade.refresh).toHaveBeenCalledTimes(2);
  });

  it('asks nothing of the API once the session ends, and closes the connection', () => {
    render();
    vi.clearAllMocks();

    me.set(null);
    TestBed.tick();

    expect(facade.connect).not.toHaveBeenCalled();
    expect(facade.refresh).not.toHaveBeenCalled();
    expect(facade.disconnect).toHaveBeenCalledOnce();
  });

  it('closes the connection when it goes away', () => {
    const fixture = render();

    fixture.destroy();

    expect(facade.disconnect).toHaveBeenCalledOnce();
  });

  it('carries the unread count for the badge and in its accessible name', async () => {
    unread.set(3);
    const fixture = render();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(bell(fixture).getAttribute('data-unread')).toBe('3');
    expect(bell(fixture).getAttribute('aria-label')).toBe('Notifications, 3 non lues');
  });

  it('marks its icon outside assistive technology, in either of its forms, the count being in its name', async () => {
    unread.set(3);
    const icon = render();
    await settle(icon);
    const row = TestBed.createComponent(NotificationBell);
    row.componentRef.setInput('variant', 'row');
    row.componentRef.setInput('folded', true);
    await settle(row);

    for (const fixture of [icon, row]) {
      const mark = bell(fixture).querySelector('.twes-bell-mark');
      expect(mark?.getAttribute('aria-hidden')).toBe('true');
      expect(mark?.querySelector('mat-icon')).not.toBeNull();
    }
    // Folded, a dot with no text: Material's small badge kept « 3 » as text the name does not say (WCAG 2.5.3).
    const dot = bell(row).querySelector('[data-testid="notification-dot"]');
    expect(dot).not.toBeNull();
    expect(dot?.textContent).toBe('');
    expect(bell(row).getAttribute('aria-label')).toBe('Notifications, 3 non lues');

    unread.set(0);
    await settle(row);
    expect(bell(row).querySelector('[data-testid="notification-dot"]')).toBeNull();
  });

  it('shows how many notifications are unread as a number, never a bare dot, and 9+ above nine', async () => {
    const count = (fixture: ReturnType<typeof render>) =>
      fixture.nativeElement.querySelector(
        '[data-testid="notification-count"]',
      ) as HTMLElement | null;
    unread.set(3);
    const fixture = render();
    await fixture.whenStable();
    fixture.detectChanges();
    expect(count(fixture)?.getAttribute('data-glyph')).toBe('3');

    unread.set(12);
    fixture.detectChanges();
    expect(count(fixture)?.getAttribute('data-glyph')).toBe('9+');
    expect(bell(fixture).getAttribute('aria-label')).toBe('Notifications, 12 non lues');

    unread.set(0);
    fixture.detectChanges();
    expect(count(fixture)).toBeNull();
  });

  it('draws its count rather than writing it, so the name is all a speech user reads off the bell', async () => {
    // WCAG 2.5.3: text shown in a named control is its label and must be in its name; « 9+ » is not in
    // « Notifications, 12 non lues ». Drawn by the stylesheet, the figure is no text of the bell's.
    unread.set(12);
    const icon = render();
    await settle(icon);
    const row = TestBed.createComponent(NotificationBell);
    row.componentRef.setInput('variant', 'row');
    row.componentRef.setInput('folded', false);
    await settle(row);

    // Only the icon's ligature is written on the phone's bell; on the row, the word the name starts with.
    expect(bell(icon).textContent?.trim()).toBe('notifications');
    const drawn = bell(row).querySelector('.twes-rail-count');
    expect(drawn?.textContent).toBe('');
    expect(drawn?.getAttribute('data-glyph')).toBe('9+');
    expect(bell(row).querySelector('.twes-rail-label')?.textContent?.trim()).toBe('Notifications');
  });

  it("slides the rail's panel over the start of the line, the right edge in right to left", async () => {
    document.documentElement.dir = 'rtl';
    try {
      TestBed.inject(DocumentDirection);
      await new Promise<void>((resolve) => setTimeout(resolve));
      const fixture = render();
      fixture.componentRef.setInput('variant', 'row');
      await open(fixture);

      const wrapper = document.querySelector<HTMLElement>('.cdk-global-overlay-wrapper');
      expect(wrapper?.style.justifyContent).toBe('flex-end');
    } finally {
      document.documentElement.dir = '';
    }
  });

  it('opens the centre as a named panel on the right, and Escape gives the focus back to the bell', async () => {
    const fixture = render();
    await open(fixture);

    const dialog = document.querySelector<HTMLElement>('[role="dialog"]');
    expect(bell(fixture).getAttribute('aria-haspopup')).toBe('dialog');
    expect(dialog).not.toBeNull();
    const title = document.getElementById(dialog?.getAttribute('aria-labelledby') ?? '');
    expect(text(title)).toBe('Notifications');
    expect(document.querySelector('.cdk-overlay-pane')?.classList).toContain('notification-panel');

    // The overlay reads keyCode, as a real browser sets it.
    document.activeElement?.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27, bubbles: true }),
    );
    await settle(fixture);

    expect(document.querySelector('[role="dialog"]')).toBeNull();
    expect(document.activeElement).toBe(bell(fixture));
  });

  it("groups the entries by the company's day, each with its words, its icon and how long ago", async () => {
    items.set([
      unreadEntry,
      // Half past midnight in Tunis: today there, still yesterday in UTC.
      {
        ...unreadEntry,
        id: 'n2',
        type: 'invitation.accepted',
        payload: { display_name: 'Salma' },
        createdAt: '2026-09-13T23:30:00+00:00',
        readAt: '2026-09-14T08:00:00+00:00',
      },
      {
        ...unreadEntry,
        id: 'n3',
        type: 'invoice.paid',
        createdAt: '2026-09-13T10:00:00+00:00',
        readAt: '2026-09-13T11:00:00+00:00',
      },
      {
        ...unreadEntry,
        id: 'n4',
        createdAt: '2026-09-12T10:00:00+00:00',
        readAt: '2026-09-12T11:00:00+00:00',
      },
    ]);
    unread.set(1);
    const fixture = render();
    await open(fixture);

    expect(all('notifications-day').map(text)).toEqual(['Aujourd’hui', 'Hier', '12/09/2026']);
    expect(all('notification-text').map(text)).toEqual([
      'Une invitation de Acme vous attend',
      'Salma a rejoint l’entreprise',
      'Nouvelle notification',
      'Une invitation de Acme vous attend',
    ]);
    expect(all('notification-icon').map(text)).toEqual([
      'mail',
      'group_add',
      'notifications',
      'mail',
    ]);
    expect(text(all('notification-time')[0])).toBe('il y a 5 minutes');
    expect(all('notification-time')[0].getAttribute('datetime')).toBe(unreadEntry.createdAt);
  });

  it('marks the unread entries, and reading one in place marks it read and keeps the panel open', async () => {
    items.set([unreadEntry, { ...unreadEntry, id: 'n2', readAt: '2026-09-14T08:56:00+00:00' }]);
    unread.set(1);
    const fixture = render();
    await open(fixture);

    const entries = all('notification-item');
    expect(text(entries[0].querySelector('[data-testid="notification-unread"]'))).toBe('Non lue');
    expect(entries[1].querySelector('[data-testid="notification-unread"]')).toBeNull();

    entries[1].click();
    expect(facade.markRead).not.toHaveBeenCalled();
    entries[0].click();
    await settle(fixture);

    expect(facade.markRead).toHaveBeenCalledWith('n1');
    expect(document.querySelector('[role="dialog"]')).not.toBeNull();
  });

  it('leads an entry to its record, closing the panel, when the person may open it', async () => {
    const joined: InboxEntry = {
      ...unreadEntry,
      id: 'n2',
      type: 'invitation.accepted',
      payload: { display_name: 'Salma' },
    };
    items.set([joined]);
    unread.set(1);
    const fixture = render();
    await open(fixture);

    const link = all('notification-item')[0];
    expect(link.tagName).toBe('A');
    expect(link.getAttribute('href')).toBe('/members');
    link.click();
    await settle(fixture);

    expect(facade.markRead).toHaveBeenCalledWith('n2');
    expect(TestBed.inject(Router).url).toBe('/members');
    expect(document.querySelector('[role="dialog"]')).toBeNull();
  });

  // « Me prévenir » (row 150): the payload names the module by its translation key, which the panel reads as its name.
  it('names the module that arrived in the words of the screen', async () => {
    items.set([
      {
        ...unreadEntry,
        id: 'n3',
        type: 'module.arrived',
        payload: { module: 'quotes', label_key: 'modules.quotes', company: 'Acme' },
      },
    ]);
    const fixture = render();
    await open(fixture);

    expect(text(all('notification-item')[0])).toContain(
      '« Devis et commandes » est arrivé pour Acme',
    );
  });

  // A refusal's code is an English word of the code's own: the reason picks the sentence, and a reason this tab does not
  // know yet keeps the plain one, without it.
  it('says why a late fee was not drafted in words', async () => {
    const told = { ...unreadEntry, type: 'invoice.late_fee_not_drafted' };
    items.set([
      { ...told, id: 'n6', payload: { number: 'F-7', reason: 'refused', code: 'line_date_order' } },
      { ...told, id: 'n7', payload: { number: 'F-8', reason: 'tax_retired', code: 'TVA19' } },
      { ...told, id: 'n8', payload: { number: 'F-9', reason: 'later', code: 'some_code' } },
    ]);
    const fixture = render();
    await open(fixture);

    expect(all('notification-text').map((item) => text(item))).toEqual([
      'Frais de retard de F-7 refusés par les règles des factures',
      'Frais de retard de F-8 non préparés, la taxe TVA19 est retirée',
      'Frais de retard de F-9 non préparés',
    ]);
  });

  // The API writes an amount with a point, and the limit always with three decimals: the bell writes both with the
  // screen's separator and the currency's decimals, and an older one sent without them as it came.
  it('writes the amounts it says as the screen writes amounts', async () => {
    const passed = {
      ...unreadEntry,
      type: 'invoice.credit_limit_passed',
      payload: {
        customer: 'Durand',
        owed: '1200.00',
        limit: '1000.000',
        currency: 'EUR',
        scale: 2,
      },
    };
    items.set([
      { ...passed, id: 'n4' },
      {
        ...passed,
        id: 'n5',
        payload: { customer: 'Carthage', owed: '1200.000', limit: '1000.000', currency: 'TND' },
      },
    ]);
    const fixture = render();
    await open(fixture);

    expect(all('notification-text').map((item) => text(item))).toEqual([
      'Durand doit 1 200,00 EUR pour 1 000,00',
      'Carthage doit 1 200,000 TND pour 1 000,000',
    ]);
  });

  // The API sends a quantity at its column's three decimals with the unit it is counted in, and a moment as the company's
  // day and hour: the bell writes the quantity without the zeros that say nothing and with its unit, the day in the
  // screen's order, and anything else as it came (an older notice with no unit says the number alone).
  // The answer to a declared payment says which it was; an older notice, which names none, keeps the general sentence.
  it('says whether a declared payment was confirmed or refused', async () => {
    const decided = (id: string, decision?: string) => ({
      ...unreadEntry,
      id,
      type: 'subscription.payment_decided',
      payload: {
        company: 'Acme',
        amount: '10.000',
        currency: 'TND',
        scale: 3,
        ...(decision === undefined ? {} : { decision }),
      },
    });
    items.set([
      decided('p1', 'confirmed'),
      decided('p2', 'refused'),
      decided('p3'),
      decided('p4', 'unheard_of'),
    ]);
    const fixture = render();
    await open(fixture);

    expect(all('notification-text').map((item) => text(item))).toEqual([
      'Règlement confirmé pour Acme',
      'Règlement non confirmé pour Acme',
      'Votre règlement a reçu une réponse',
      'Votre règlement a reçu une réponse',
    ]);
  });

  it('writes the quantities, moments and days it says as the screen writes them', async () => {
    items.set([
      {
        ...unreadEntry,
        id: 'n6',
        type: 'stock.low',
        payload: { product: 'Vis', on_hand: '1234.500', point: '2000.000', unit: 'kg' },
      },
      {
        ...unreadEntry,
        id: 'n7',
        type: 'support_access.granted',
        payload: { until: '2026-10-20 14:30' },
      },
      {
        ...unreadEntry,
        id: 'n8',
        type: 'stock.low',
        payload: { product: 'Clou', on_hand: 'beaucoup', point: '100' },
      },
      {
        ...unreadEntry,
        id: 'n9',
        type: 'support_access.granted',
        payload: { until: 'demain' },
      },
      {
        ...unreadEntry,
        id: 'n10',
        type: 'subscription.lapsing',
        payload: { covered_until: '2026-11-28', grace_until: 'bientôt' },
      },
    ]);
    const fixture = render();
    await open(fixture);

    expect(all('notification-text').map((item) => text(item))).toEqual([
      'Vis est tombé à 1 234,5 kg, seuil 2 000 kg',
      'Support ouvert jusqu’au 20/10/2026 14:30',
      'Clou est tombé à beaucoup, seuil 100',
      'Support ouvert jusqu’au demain',
      'Couvert jusqu’au 28/11/2026, restreint après le bientôt',
    ]);
  });

  it('does not link a record the person may not open', async () => {
    permitted.set(false);
    items.set([{ ...unreadEntry, type: 'invitation.accepted', payload: { display_name: 'S' } }]);
    const fixture = render();
    await open(fixture);

    expect(all('notification-item')[0].tagName).toBe('BUTTON');
    expect(all('notification-item')[0].getAttribute('href')).toBeNull();
  });

  it('shows only the unread entries under the unread tab', async () => {
    items.set([unreadEntry, { ...unreadEntry, id: 'n2', readAt: '2026-09-14T08:56:00+00:00' }]);
    unread.set(1);
    const fixture = render();
    await open(fixture);
    const tab = (id: string) => document.querySelector<HTMLElement>(`[data-testid="${id}"]`);

    expect(tab('notifications-filter-all')?.getAttribute('aria-selected')).toBe('true');
    expect(all('notification-item')).toHaveLength(2);

    tab('notifications-filter-unread')?.click();
    await settle(fixture);

    expect(tab('notifications-filter-unread')?.getAttribute('aria-selected')).toBe('true');
    expect(tab('notifications-filter-all')?.getAttribute('aria-selected')).toBe('false');
    expect(all('notification-item')).toHaveLength(1);

    items.set([{ ...unreadEntry, readAt: '2026-09-14T08:58:00+00:00' }]);
    unread.set(0);
    await settle(fixture);
    expect(text(tab('notifications-empty'))).toBe('Rien de non lu');
  });

  // The API answers the latest entries and counts every unread one: « rien de non lu » stood under a bell saying 1.
  it('says the unread ones are older than those shown, never that there are none, while some are counted', async () => {
    items.set([{ ...unreadEntry, readAt: '2026-09-14T08:58:00+00:00' }]);
    unread.set(1);
    const fixture = render();
    await open(fixture);
    document.querySelector<HTMLElement>('[data-testid="notifications-filter-unread"]')?.click();
    await settle(fixture);
    expect(text(document.querySelector('[data-testid="notifications-empty"]'))).toBe(
      'Les non lues sont plus anciennes',
    );

    unread.set(0);
    await settle(fixture);
    expect(text(document.querySelector('[data-testid="notifications-empty"]'))).toBe(
      'Rien de non lu',
    );
  });

  // A list that could not be read said « Aucune notification. », and a mark that failed said nothing (U4).
  it('says the notifications could not be read, rather than that there are none, and keeps what it showed', async () => {
    failed.set('network');
    const fixture = render();
    await open(fixture);
    expect(text(document.querySelector('[data-testid="notifications-failed"]'))).toBe(
      'Les notifications ne répondent pas',
    );
    expect(document.querySelector('[data-testid="notifications-empty"]')).toBeNull();

    items.set([unreadEntry]);
    await settle(fixture);
    expect(all('notification-item')).toHaveLength(1);
    expect(document.querySelector('[data-testid="notifications-failed"]')).not.toBeNull();
  });

  it('offers to read the notifications again when they could not be read', async () => {
    failed.set('network');
    const fixture = render();
    await open(fixture);
    const asked = facade.refresh.mock.calls.length;

    document.querySelector<HTMLElement>('[data-testid="notifications-retry"]')?.click();
    await settle(fixture);

    expect(facade.refresh).toHaveBeenCalledTimes(asked + 1);
  });

  it('says a mark that failed in its own words, with no « Réessayer », which reading again would not undo', async () => {
    markFailed.set(true);
    items.set([unreadEntry]);
    const fixture = render();
    await open(fixture);

    expect(text(document.querySelector('[data-testid="notifications-mark-failed"]'))).toBe(
      'Le marquage n’a pas abouti',
    );
    expect(document.querySelector('[data-testid="notifications-failed"]')).toBeNull();
    expect(document.querySelector('[data-testid="notifications-retry"]')).toBeNull();
    expect(all('notification-item')).toHaveLength(1);
  });

  it('offers to mark everything read only when something is unread', async () => {
    unread.set(1);
    items.set([unreadEntry]);
    const fixture = render();
    await open(fixture);

    document.querySelector<HTMLButtonElement>('[data-testid="notifications-read-all"]')?.click();

    expect(facade.markAllRead).toHaveBeenCalledOnce();
  });

  it('says so when there is nothing', async () => {
    const fixture = render();
    await open(fixture);

    expect(document.querySelector('[data-testid="notifications-empty"]')?.textContent).toContain(
      'Aucune notification',
    );
    expect(document.querySelector('[data-testid="notifications-read-all"]')).toBeNull();
  });

  it('says there is nothing only once the centre was read', async () => {
    answered.set(false);
    const fixture = render();
    await open(fixture);
    expect(document.querySelector('[data-testid="notifications-title"], h2')).not.toBeNull();
    expect(document.querySelector('[data-testid="notifications-empty"]')).toBeNull();

    answered.set(true);
    await settle(fixture);
    expect(document.querySelector('[data-testid="notifications-empty"]')).not.toBeNull();
  });
});
