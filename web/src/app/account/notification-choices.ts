// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  inject,
  type OnInit,
  signal,
} from '@angular/core';
import { type MatSlideToggleChange, MatSlideToggleModule } from '@angular/material/slide-toggle';
import { TranslatePipe } from '@ngx-translate/core';
import { NotificationsFacade } from '../notifications/notifications-facade';
import { notificationKindKey } from '../notifications/notifications-types';
import { Feedback } from '../shared/feedback/feedback';
import type { ReadFailure } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';
import { ReadFailed } from '../shared/feedback/read-failed';
import { LiveChanges } from '../shared/realtime/live-changes';
import { SESSION_KINDS } from '../shared/session/session-kinds';
import {
  type MailedApart,
  type NotificationChoice,
  NotificationChoicesApi,
} from './notification-choices-api';
import { saidAlready } from '../shared/errors/said-already';
import { LatestRequest } from '../shared/feedback/request-state';

/** What stands where the e-mail switch would be, for a kind the notification centre does not mail. */
const APART_KEYS: Readonly<Record<MailedApart, string>> = {
  own_mail: 'account.notifications.mailed_apart.own_mail',
  alert_address: 'account.notifications.mailed_apart.alert_address',
  none: 'account.notifications.mailed_apart.none',
};

/** The kinds told in one company, or about the account when `companyId` is null. */
interface ChoiceGroup {
  readonly companyId: string | null;
  readonly companyName: string | null;
  readonly choices: readonly NotificationChoice[];
}

/**
 * « Mon compte › Notifications »: for each company, and for what is about the account, what the bell counts and what
 * is also sent by e-mail. A muted kind is still listed in the centre, only no longer counted. A switch is kept as soon
 * as it moves, as the other preferences of this page are, and put back when the API did not keep it. A kind that has a
 * mail of its own, such as an invitation, has no e-mail switch: it would change nothing.
 */
@Component({
  selector: 'app-notification-choices',
  imports: [MatSlideToggleModule, ReadFailed, TranslatePipe],
  templateUrl: './notification-choices.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class NotificationChoices implements OnInit {
  private readonly api = inject(NotificationChoicesApi);
  private readonly bell = inject(NotificationsFacade);
  private readonly feedback = inject(Feedback);
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);

  private readonly choices = signal<NotificationChoice[] | null>(null);
  protected readonly unreachable = signal<ReadFailure | null>(null);
  protected readonly kindKey = notificationKindKey;

  /** In the order the API answered: the companies as the switcher lists them, then the account. */
  protected readonly groups = computed<ChoiceGroup[]>(() => {
    const groups: ChoiceGroup[] = [];
    for (const choice of this.choices() ?? []) {
      const last = groups.at(-1);
      if (last !== undefined && last.companyId === choice.companyId) {
        groups[groups.length - 1] = { ...last, choices: [...last.choices, choice] };
      } else {
        groups.push({
          companyId: choice.companyId,
          companyName: choice.companyName,
          choices: [choice],
        });
      }
    }
    return groups;
  });

  ngOnInit(): void {
    // What each company tells is filtered by the person's role and modules there: a member raised, lowered or a module
    // switched sees the kinds follow at once, as does another tab of theirs a choice made here.
    this.live.reloadOn(
      [...SESSION_KINDS, 'notification_preference'],
      () => this.load(),
      this.destroyRef,
    );
    void this.load();
  }

  protected apartKey(choice: NotificationChoice): string {
    // The API names how every kind it does not mail reaches its reader; one naming nothing is said as no mail.
    return APART_KEYS[choice.mailedApart ?? 'none'];
  }

  protected testId(choice: NotificationChoice): string {
    return `notification-${choice.companyId ?? 'account'}-${choice.type}`;
  }

  protected async choose(
    choice: NotificationChoice,
    channel: 'bell' | 'email',
    event: MatSlideToggleChange,
  ): Promise<void> {
    const row = this.testId(choice);
    const wanted = event.checked;
    this.show(row, channel, wanted);
    // A list on its way may hold the switch as it was: it is dropped, and read again once this is kept.
    const overtaken = this.reading;
    const asked = this.asked;
    this.lists.next();
    this.reading = false;
    try {
      await this.inTurn(row, async () => {
        const changed = { ...(this.held.get(row) ?? choice), [channel]: wanted };
        await this.api.change(changed);
        this.held.set(row, changed);
      });
    } catch (error) {
      const kept = (this.held.get(row) ?? choice)[channel];
      this.show(row, channel, kept);
      // The binding reads the same value it last drew, so it would not move the switch back by itself.
      event.source.checked = kept;
      if (!saidAlready(error)) this.feedback.failure('account.notifications.failed');
      if (overtaken) void this.load();
      return;
    }
    this.show(row, channel, wanted);
    if (overtaken || asked !== this.asked) void this.load();
    // The bell counts on the API's side, and this tab hears no live change it caused itself.
    void this.bell.refresh();
  }

  private show(row: string, channel: 'bell' | 'email', on: boolean): void {
    this.choices.update((choices) =>
      (choices ?? []).map((each) =>
        this.testId(each) === row ? { ...each, [channel]: on } : each,
      ),
    );
  }

  /** Each row as the API holds it, which a refused change goes back to. */
  private held = new Map<string, NotificationChoice>();
  private readonly turns = new Map<string, Promise<void>>();

  /**
   * One change of a row at a time, each made on the row as the one before left it: a change carries both switches, so
   * two in flight would each send what the other had not been told was kept.
   */
  private inTurn(row: string, change: () => Promise<void>): Promise<void> {
    const mine = (this.turns.get(row) ?? Promise.resolve()).then(change);
    // failure-kept: the change says its own refusal, the next one only waits for it.
    const over = mine.catch(() => undefined);
    this.turns.set(row, over);
    return mine;
  }

  private readonly lists = new LatestRequest();
  /** How many times the list was asked for, and whether an answer is awaited: what a switch moved meanwhile overtakes. */
  private asked = 0;
  private reading = false;

  protected async load(): Promise<void> {
    this.asked++;
    this.reading = true;
    try {
      await this.lists.take(
        () => this.api.list(),
        (choices) => {
          this.reading = false;
          this.held = new Map(choices.map((choice) => [this.testId(choice), choice]));
          this.choices.set(choices);
          this.unreachable.set(null);
        },
      );
    } catch (error) {
      this.reading = false;
      this.unreachable.set(failureOf(error));
    }
  }
}
