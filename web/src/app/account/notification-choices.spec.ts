// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { NotificationsFacade } from '../notifications/notifications-facade';
import { Feedback } from '../shared/feedback/feedback';
import { LiveChanges } from '../shared/realtime/live-changes';
import { SESSION_KINDS } from '../shared/session/session-kinds';
import { provideQuietFeedback, RecordedFeedback } from '../shared/testing/feedback';
import { type NotificationChoice, NotificationChoicesApi } from './notification-choices-api';
import { NotificationChoices } from './notification-choices';
import { demoAnswer } from '../shared/testing/said-answers';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      account: {
        notifications: {
          title: 'Ce que la cloche compte',
          intro: 'Pour chaque entreprise, choisissez ce que la cloche compte.',
          account: 'Votre compte',
          kind: 'Notification',
          bell: 'Cloche',
          bell_of: 'Cloche : {{kind}}',
          email: 'E-mail',
          email_of: 'E-mail : {{kind}}',
          mailed_apart: {
            own_mail: 'Son propre e-mail',
            alert_address: 'Par l’installation, à son adresse d’alerte',
            alert_address_why: 'On ne l’arrête pas d’ici.',
            none: 'Pas d’e-mail',
          },
          failed: 'Le choix n’a pas pu être enregistré.',
          unreachable: 'Les notifications n’ont pas pu être lues.',
        },
      },
      notifications: {
        kinds: {
          stock_low: 'Stock sous le seuil de réapprovisionnement',
          invitation_accepted: 'Nouveau membre',
          invitation_received: 'Invitation reçue',
          unknown: 'Autre notification',
        },
      },
    });
  }
}

const told: NotificationChoice[] = [
  {
    companyId: 'c1',
    companyName: 'Acme',
    type: 'stock.low',
    bell: true,
    email: true,
    mailed: true,
    mailedApart: null,
  },
  {
    companyId: 'c1',
    companyName: 'Acme',
    type: 'invitation.accepted',
    bell: false,
    email: true,
    mailed: true,
    mailedApart: null,
  },
  {
    companyId: 'c2',
    companyName: 'Globex',
    type: 'stock.low',
    bell: true,
    email: false,
    mailed: true,
    mailedApart: null,
  },
  {
    companyId: null,
    companyName: null,
    type: 'invitation.received',
    bell: true,
    email: true,
    mailed: false,
    mailedApart: 'own_mail',
  },
  {
    companyId: null,
    companyName: null,
    type: 'something.newer',
    bell: true,
    email: true,
    mailed: true,
    mailedApart: null,
  },
];

// « Mon compte › Notifications »: each person chooses, kind by kind and company by company, what the bell counts.
describe('NotificationChoices', () => {
  const api = { list: vi.fn(), change: vi.fn() };
  const bell = { refresh: vi.fn() };
  const live = { reloadOn: vi.fn(), onReconnected: vi.fn() };
  let fixture: ComponentFixture<NotificationChoices>;

  async function render(): Promise<HTMLElement> {
    await TestBed.configureTestingModule({
      imports: [NotificationChoices],
      providers: [
        provideTranslateService({
          fallbackLang: 'fr',
          loader: provideTranslateLoader(StaticLoader),
        }),
        ...provideQuietFeedback(),
        { provide: NotificationChoicesApi, useValue: api },
        { provide: NotificationsFacade, useValue: bell },
        { provide: LiveChanges, useValue: live },
      ],
    }).compileComponents();
    fixture = TestBed.createComponent(NotificationChoices);
    fixture.detectChanges();
    await fixture.whenStable();
    // whenStable() does not wait for the mocked API's answer.
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  const byTestId = (root: HTMLElement, id: string) =>
    root.querySelector<HTMLElement>(`[data-testid="${id}"]`);
  const switchOf = (root: HTMLElement, id: string) =>
    byTestId(root, id)?.querySelector<HTMLButtonElement>('button[role="switch"]') ?? null;
  const text = (element: Element | null) => element?.textContent?.replace(/\s+/g, ' ').trim();

  beforeEach(() => {
    api.list.mockReset();
    api.change.mockReset();
    bell.refresh.mockReset();
    live.reloadOn.mockReset();
    api.list.mockResolvedValue(told.map((choice) => ({ ...choice })));
    api.change.mockResolvedValue(undefined);
  });

  // What each company tells is filtered by the person's role and modules there: raised, lowered or a module switched,
  // the list follows at once rather than at the next reload.
  it('reads again on every change of the session', async () => {
    await render();
    expect(live.reloadOn).toHaveBeenCalledTimes(1);
    expect(live.reloadOn.mock.calls[0]![0]).toEqual(
      expect.arrayContaining([...SESSION_KINDS, 'notification_preference']),
    );
    api.list.mockResolvedValue(told.slice(0, 1).map((choice) => ({ ...choice })));
    await (live.reloadOn.mock.calls[0]![1] as () => Promise<unknown>)();
    fixture.detectChanges();
    expect(api.list).toHaveBeenCalledTimes(2);
    const groups = (fixture.nativeElement as HTMLElement).querySelectorAll(
      '[data-testid^="notification-group-"]',
    );
    expect([...groups].map((group) => group.getAttribute('data-testid'))).toEqual([
      'notification-group-c1',
    ]);
  });

  it('lists what each company tells under its name, then what is about the account, each with its bell as chosen', async () => {
    const root = await render();
    const groups = [...root.querySelectorAll('[data-testid^="notification-group-"]')];
    expect(groups.map((group) => text(group.querySelector('h3')))).toEqual([
      'Acme',
      'Globex',
      'Votre compte',
    ]);
    expect(text(byTestId(root, 'notification-c1-stock.low'))).toContain(
      'Stock sous le seuil de réapprovisionnement',
    );
    expect(switchOf(root, 'notification-c1-stock.low-bell')?.getAttribute('aria-checked')).toBe(
      'true',
    );
    expect(
      switchOf(root, 'notification-c1-invitation.accepted-bell')?.getAttribute('aria-checked'),
    ).toBe('false');
    expect(switchOf(root, 'notification-account-invitation.received-bell')).not.toBeNull();
    expect(text(byTestId(root, 'notification-account-something.newer'))).toContain(
      'Autre notification',
    );
  });

  it('names each switch with the kind it rings for, since a row holds no other label for it', async () => {
    const root = await render();
    expect(switchOf(root, 'notification-c2-stock.low-bell')?.getAttribute('aria-label')).toBe(
      'Cloche : Stock sous le seuil de réapprovisionnement',
    );
  });

  it('mutes a kind in one company only, keeps its e-mail as it was, and has the bell count again', async () => {
    const root = await render();
    switchOf(root, 'notification-c2-stock.low-bell')!.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(api.change).toHaveBeenCalledWith({
      companyId: 'c2',
      companyName: 'Globex',
      type: 'stock.low',
      bell: false,
      email: false,
      mailed: true,
      mailedApart: null,
    });
    expect(bell.refresh).toHaveBeenCalled();
    expect(switchOf(root, 'notification-c2-stock.low-bell')?.getAttribute('aria-checked')).toBe(
      'false',
    );
    expect(switchOf(root, 'notification-c1-stock.low-bell')?.getAttribute('aria-checked')).toBe(
      'true',
    );
  });

  it('sends a kind by e-mail or not, in one company only, its bell left as it was', async () => {
    const root = await render();
    expect(switchOf(root, 'notification-c1-stock.low-email')?.getAttribute('aria-checked')).toBe(
      'true',
    );
    expect(switchOf(root, 'notification-c1-stock.low-email')?.getAttribute('aria-label')).toBe(
      'E-mail : Stock sous le seuil de réapprovisionnement',
    );
    switchOf(root, 'notification-c1-stock.low-email')!.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(api.change).toHaveBeenCalledWith({
      companyId: 'c1',
      companyName: 'Acme',
      type: 'stock.low',
      bell: true,
      email: false,
      mailed: true,
      mailedApart: null,
    });
    expect(switchOf(root, 'notification-c1-stock.low-email')?.getAttribute('aria-checked')).toBe(
      'false',
    );
    expect(switchOf(root, 'notification-c1-stock.low-bell')?.getAttribute('aria-checked')).toBe(
      'true',
    );
  });

  it('offers no e-mail switch for a kind that has a mail of its own, and says so', async () => {
    const root = await render();
    const row = byTestId(root, 'notification-account-invitation.received');
    expect(switchOf(root, 'notification-account-invitation.received-email')).toBeNull();
    expect(switchOf(root, 'notification-account-invitation.received-bell')).not.toBeNull();
    expect(text(row)).toContain('Son propre e-mail');
  });

  it.each([
    ['alert_address', 'Par l’installation, à son adresse d’alerte On ne l’arrête pas d’ici.'],
    ['none', 'Pas d’e-mail'],
  ] as const)(
    'says where a kind not mailed here goes instead (%s), with no e-mail switch',
    async (apart, words) => {
      api.list.mockResolvedValue([
        {
          companyId: null,
          companyName: null,
          type: 'installation.unhealthy',
          bell: true,
          email: true,
          mailed: false,
          mailedApart: apart,
        },
      ]);
      const root = await render();
      expect(switchOf(root, 'notification-account-installation.unhealthy-email')).toBeNull();
      expect(text(byTestId(root, 'notification-account-installation.unhealthy-apart'))).toContain(
        words,
      );
    },
  );

  it('puts the switch back and says so when the choice was not kept', async () => {
    api.change.mockRejectedValue(new HttpErrorResponse({ status: 0 }));
    const root = await render();
    const feedback = TestBed.inject(Feedback) as unknown as RecordedFeedback;
    switchOf(root, 'notification-c1-stock.low-bell')!.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(switchOf(root, 'notification-c1-stock.low-bell')?.getAttribute('aria-checked')).toBe(
      'true',
    );
    expect(feedback.said).toContainEqual({
      kind: 'failure',
      key: 'account.notifications.failed',
      params: undefined,
    });
    expect(bell.refresh).not.toHaveBeenCalled();
  });

  // Each change carries the whole row: two in flight at once let the first one's refusal put back what the second kept.
  describe('two changes of one row, the second made before the first is answered', () => {
    const answers: { keep: () => void; refuse: () => void }[] = [];
    let root: HTMLElement;
    const settle = async () => {
      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();
    };
    const shown = () =>
      ['bell', 'email'].map((channel) =>
        switchOf(root, `notification-c1-stock.low-${channel}`)?.getAttribute('aria-checked'),
      );

    beforeEach(async () => {
      answers.length = 0;
      api.change.mockImplementation(
        () =>
          new Promise<void>((resolve, reject) =>
            answers.push({
              keep: resolve,
              refuse: () => reject(new HttpErrorResponse({ status: 0 })),
            }),
          ),
      );
      root = await render();
      switchOf(root, 'notification-c1-stock.low-bell')!.click();
      await settle();
      switchOf(root, 'notification-c1-stock.low-email')!.click();
      await settle();
      expect(shown()).toEqual(['false', 'false']);
    });

    it('puts back the refused one alone', async () => {
      answers[0]!.refuse();
      await settle();
      answers[1]!.keep();
      await settle();

      expect(shown()).toEqual(['true', 'false']);
      expect(api.change).toHaveBeenCalledTimes(2);
      expect(api.change.mock.calls[1]![0]).toMatchObject({ bell: true, email: false });
    });

    it('sends the second on top of the first, once the first is kept', async () => {
      answers[0]!.keep();
      await settle();
      answers[1]!.keep();
      await settle();

      expect(shown()).toEqual(['false', 'false']);
      expect(api.change.mock.calls[1]![0]).toMatchObject({ bell: false, email: false });
    });
  });

  it('lets another row’s change go at once, whatever the first waits for', async () => {
    api.change.mockReturnValue(new Promise(() => undefined));
    const root = await render();
    switchOf(root, 'notification-c1-stock.low-bell')!.click();
    switchOf(root, 'notification-c2-stock.low-bell')!.click();
    await new Promise((resolve) => setTimeout(resolve));

    expect(api.change).toHaveBeenCalledTimes(2);
  });

  it('puts the switch back, and says nothing more, when an interceptor said the refusal already', async () => {
    api.change.mockRejectedValue(demoAnswer());
    const root = await render();
    switchOf(root, 'notification-c1-stock.low-bell')!.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(switchOf(root, 'notification-c1-stock.low-bell')?.getAttribute('aria-checked')).toBe(
      'true',
    );
    expect((TestBed.inject(Feedback) as unknown as RecordedFeedback).said).toEqual([]);
  });

  it('says the list could not be read', async () => {
    api.list.mockRejectedValue(new HttpErrorResponse({ status: 500 }));
    const root = await render();
    const said = text(byTestId(root, 'notification-choices-unreachable'));
    expect(said).toContain('Les notifications n’ont pas pu être lues.');
    // What the API answered is named after the sentence.
    expect(said).toContain('feedback.unknown_refusal');
    expect(root.querySelector('[data-testid^="notification-group-"]')).toBeNull();
  });

  it('reads the list again from the line saying it could not be read', async () => {
    api.list.mockRejectedValueOnce(new HttpErrorResponse({ status: 0 })).mockResolvedValue(told);
    const root = await render();

    byTestId(root, 'notification-choices-retry')!.click();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();

    expect(byTestId(root, 'notification-choices-unreachable')).toBeNull();
    expect(byTestId(root, 'notification-group-c1')).not.toBeNull();
  });
});
