// SPDX-License-Identifier: AGPL-3.0-or-later

import { NgTemplateOutlet } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  inject,
  signal,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { RouterLink } from '@angular/router';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { RouteGates } from '../shell/permission-guard';
import { FormatFacade } from '../shared/i18n/format-facade';
import { TextsParts } from '../shared/i18n/texts-part';
import { groupByDay, relativeTime } from './notification-days';
import { NotificationsFacade } from './notifications-facade';
import {
  type InboxEntry,
  notificationKey,
  notificationRecord,
  type NotificationRecord,
  sentenceKey,
  sentenceTexts,
} from './notifications-types';
import { Label } from '../shared/a11y/label';
import { typedText } from '../shared/form/typed-text';
import { ReadFailed } from '../shared/feedback/read-failed';

type Filter = 'all' | 'unread';

/**
 * The notification centre, opened by the bell as a panel against the right edge: the entries grouped by the company's
 * day, each with its icon, its words, how long ago and a link to its record where there is one, all or only unread.
 */
@Component({
  selector: 'app-notification-panel',
  imports: [
    ReadFailed,
    Label,
    MatButtonModule,
    MatDialogModule,
    MatIconModule,
    NgTemplateOutlet,
    RouterLink,
    TranslatePipe,
  ],
  templateUrl: './notification-panel.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { class: 'flex h-full flex-col' },
})
export class NotificationPanel {
  private readonly facade = inject(NotificationsFacade);
  private readonly auth = inject(AuthFacade);
  private readonly gates = inject(RouteGates);
  private readonly format = inject(FormatFacade);
  private readonly translate = inject(TranslateService);
  private readonly texts = inject(TextsParts);
  private readonly panel = inject<MatDialogRef<NotificationPanel>>(MatDialogRef);

  protected readonly unread = this.facade.unread;
  /** The last read failed: what shows is the list read before, or nothing. */
  protected readonly failed = this.facade.error;
  /** « Aucune notification » is said of a list that was read, never of one still on its way. */
  protected readonly answered = this.facade.answered;
  /** The last mark as read failed: said apart, since reading again would not undo it. */
  protected readonly markFailed = this.facade.markFailed;
  protected readonly filters: readonly Filter[] = ['all', 'unread'];
  protected readonly filter = signal<Filter>('all');
  /**
   * What an empty list says. The API answers the latest entries and counts every unread one, so none unread among those
   * held is « none » only when the count says so too.
   */
  protected readonly emptyKey = computed(() => {
    if (this.filter() === 'all') return 'notifications.empty';
    return this.unread() > 0 ? 'notifications.unread_older' : 'notifications.empty_unread';
  });
  /** Moves once a minute, so "il y a 5 minutes" keeps up while the panel stays open. */
  private readonly now = signal(new Date());

  /** The texts parts the sentences shown wait in, each once. */
  private readonly partsNeeded = computed(
    () =>
      [
        ...new Set(
          this.facade.items().map((entry) => sentenceTexts(entry, notificationRecord(entry.type))),
        ),
      ].filter((part) => part !== null),
    { equal: (one, other) => one.join() === other.join() },
  );
  /** Those that arrived: until its own does, an entry says its type's general sentence, never a key. */
  private readonly partsOpen = signal<ReadonlySet<string>>(new Set());

  protected readonly groups = computed(() => {
    const now = this.now();
    const open = this.partsOpen();
    const locale = this.format.locale();
    const timeZone =
      this.auth.me()?.company?.timezone ?? Intl.DateTimeFormat().resolvedOptions().timeZone;
    const entries =
      this.filter() === 'unread'
        ? this.facade.items().filter((entry) => entry.readAt === null)
        : this.facade.items();
    return groupByDay(entries, timeZone, now).map((group) => ({
      key: group.key,
      labelKey: group.when === 'earlier' ? null : `notifications.${group.when}`,
      day: this.format.day(group.key),
      rows: group.entries.map((entry) => {
        const record = notificationRecord(entry.type);
        const part = sentenceTexts(entry, record);
        const allowed =
          (record.permission === null || this.auth.hasPermission(record.permission)) &&
          (record.route === null || this.gates.opens([record.route]));
        return {
          entry,
          icon: record.icon,
          textKey:
            part === null || open.has(part)
              ? sentenceKey(entry, record)
              : notificationKey(entry.type),
          params: this.params(entry, record),
          route: allowed ? record.route : null,
          ago: relativeTime(entry.createdAt, now, locale, timeZone),
          at: this.format.moment(entry.createdAt, timeZone),
        };
      }),
    }));
  });

  constructor() {
    const timer = setInterval(() => this.now.set(new Date()), 60_000);
    inject(DestroyRef).onDestroy(() => clearInterval(timer));
    effect(() => {
      for (const part of this.partsNeeded()) void this.openPart(part);
    });
  }

  /** A part that cannot be fetched leaves the general sentence, and is asked for again when the panel next opens. */
  private async openPart(part: string): Promise<void> {
    try {
      await this.texts.open(part);
    } catch {
      // failure-kept: the general sentence stays, and the part is asked for again when the panel next opens.
      return;
    }
    this.partsOpen.update((open) => new Set([...open, part]));
  }

  /**
   * The words' parameters: the payload as the API sent it, each amount written as the screen writes amounts (at the
   * payload's `scale`, or as sent when an older one has none), each quantity without the zeros that say nothing and
   * followed by its unit when the payload names one (an older notice names none), each
   * moment and day in the screen's order of a day, and, when it names something by its translation key (`label_key`, such as
   * the module that arrived), that thing's name in the screen's language as `label`. A value that is not what it should
   * be is written as it came.
   */
  private params(entry: InboxEntry, record: NotificationRecord): Record<string, unknown> {
    const scale = entry.payload['scale'];
    const params: Record<string, unknown> = { ...entry.payload };
    const write = (keys: readonly string[] | undefined, as: (value: string) => string) => {
      for (const key of keys ?? []) {
        const value = entry.payload[key];
        if (typeof value === 'string') {
          params[key] = as(value);
        }
      }
    };
    write(record.amounts, (value) =>
      this.format.amount(value, typeof scale === 'number' ? scale : null),
    );
    const unit = record.unit === undefined ? undefined : entry.payload[record.unit];
    write(record.quantities, (value) =>
      typedText(`${this.format.quantity(value)} ${typeof unit === 'string' ? unit : ''}`),
    );
    write(record.moments, (value) => {
      const [, day, time] = /^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2})$/.exec(value) ?? [];
      return day === undefined ? value : `${this.format.day(day)} ${time}`;
    });
    write(record.days, (value) =>
      /^\d{4}-\d{2}-\d{2}$/.test(value) ? this.format.day(value) : value,
    );
    const labelKey = entry.payload['label_key'];
    if (typeof labelKey === 'string') {
      params['label'] = this.translate.instant(labelKey) as string;
    }
    return params;
  }

  /** « Réessayer »: the list read again, as the bell does on a live change. */
  protected readAgain(): void {
    void this.facade.refresh();
  }

  protected read(entry: InboxEntry): void {
    if (entry.readAt === null) {
      void this.facade.markRead(entry.id);
    }
  }

  /** Following an entry to its record reads it and gets the panel out of the way. */
  protected follow(entry: InboxEntry): void {
    this.read(entry);
    this.panel.close();
  }

  protected readAll(): void {
    void this.facade.markAllRead();
  }
}
