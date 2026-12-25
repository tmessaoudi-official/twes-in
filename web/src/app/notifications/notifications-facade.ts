// SPDX-License-Identifier: AGPL-3.0-or-later

import { LatestRequest } from '../shared/feedback/request-state';
import { DOCUMENT } from '@angular/common';
import { sessionLeft } from '../shared/errors/said-already';
import { inject, Injectable } from '@angular/core';
import { LiveChanges, readLiveChange } from '../shared/realtime/live-changes';
import { tabId } from '../shared/realtime/tab-interceptor';
import {
  REALTIME_CONNECTOR,
  SESSION_ENDED_CLOSE,
  type RealtimeConnection,
} from '../shared/realtime/realtime-connector';
import { PhonePairing } from '../shared/scan/pairing/phone-pairing';
import { NotificationsApi } from './notifications-api';
import type { InboxEntry } from './notifications-types';
import { sessionSignal } from '../shared/session/session-data';
import { failureOf } from '../shared/errors/unknown-refusal-api';
import type { ReadFailure } from '../shared/errors/unknown-refusal';

/**
 * The notification centre as signals, and the one realtime connection of the tab, which `keepConnected` opens. The API's rows are
 * the truth (docs/SPEC.md § 7, 2026-09-13): a notification carries no state here, it only says "read the centre
 * again"; a change to data goes to LiveChanges for the screens showing it (§ 7, 2026-09-17), and what a paired phone
 * sends goes to PhonePairing.
 */
@Injectable({ providedIn: 'root' })
export class NotificationsFacade {
  private readonly api = inject(NotificationsApi);
  private readonly connector = inject(REALTIME_CONNECTOR);
  private readonly live = inject(LiveChanges);
  private readonly pairing = inject(PhonePairing);
  private readonly document = inject(DOCUMENT);
  private readonly itemsSignal = sessionSignal<readonly InboxEntry[]>([]);
  private readonly unreadSignal = sessionSignal(0);
  // What waits in each of the person's companies: kept across a switch, forgotten at sign-out.
  private readonly unreadByCompanySignal = sessionSignal<Readonly<Record<string, number>>>(
    {},
    'person',
  );
  private readonly errorSignal = sessionSignal<ReadFailure | null>(null);
  private readonly answeredSignal = sessionSignal(false);
  private readonly markFailedSignal = sessionSignal(false);
  private readonly lists = new LatestRequest();
  private readonly counts = new LatestRequest();
  private connection: RealtimeConnection | null = null;

  readonly items = this.itemsSignal.asReadonly();
  readonly unread = this.unreadSignal.asReadonly();
  /** What waits in each of the person's companies, which the company switcher shows beside each name. */
  readonly unreadByCompany = this.unreadByCompanySignal.asReadonly();
  /** The last read of the list failed; what is shown is the last list that loaded. */
  readonly error = this.errorSignal.asReadonly();
  /** Whether the list was read at all: until then an empty one is not « no notification ». */
  readonly answered = this.answeredSignal.asReadonly();
  /** The last mark as read failed, which reading the list again would not undo; a mark or a read that goes through ends it. */
  readonly markFailed = this.markFailedSignal.asReadonly();

  async refresh(): Promise<void> {
    try {
      await this.lists.take(
        () => this.api.list(),
        (page) => {
          this.itemsSignal.set(page.items);
          this.answeredSignal.set(true);
          this.unreadSignal.set(page.unread);
          this.errorSignal.set(null);
          this.markFailedSignal.set(false);
        },
      );
    } catch (error) {
      // An answer for a session that moved is not this one's: what is shown stays, and nothing is said.
      // answer-order: `take` lets only the latest question's failure through.
      if (!sessionLeft(error)) this.errorSignal.set(failureOf(error));
    }
    // Secondary to the bell: when only this request fails, the switcher keeps the counts it last had and the bell is
    // not marked in error, since the list it draws did load.
    try {
      await this.counts.take(
        () => this.api.unreadByCompany(),
        (counts) => this.unreadByCompanySignal.set(counts),
      );
    } catch {
      /* failure-kept: the last counts stay */
    }
  }

  /**
   * Opens the connection, closing any previous one: its token named the previous company's channel. A screen showing no
   * centre (`centre: false`) hears only what changed: while the customer screen holds the sign-in, the API refuses it
   * the notifications.
   */
  connect({ centre = true }: { readonly centre?: boolean } = {}): void {
    this.disconnect();
    const { protocol, host } = this.document.location;
    const scheme = protocol === 'https:' ? 'wss' : 'ws';
    // Counted per connection: another company's opens as a first one.
    let connectedBefore = false;
    this.connection = this.connector(
      `${scheme}://${host}/connection/websocket`,
      () => this.api.realtimeToken(),
      (data) => {
        // A paired phone's scan is for the tab that lent it (docs/SPEC.md § 7, 2026-09-23 09:45), not a notification.
        if (centre && this.pairing.receive(data)) return;
        if (isChange(data)) {
          this.live.receive(data);
          // Read by another tab or device of the person, or a kind silenced there: this one's counts are not theirs.
          if (centre && MOVES_THE_COUNT.has(readLiveChange(data, tabId())?.kind ?? '')) {
            void this.refresh();
          }
        } else if (centre) {
          void this.refresh();
        }
      },
      (code) => {
        // Every session of the person ended: said as the API says it, should the message itself have been lost.
        if (code === SESSION_ENDED_CLOSE) this.live.receive(SESSION_ENDED);
      },
      () => {
        // Back after losing it (a laptop asleep, a phone out of reach, the API restarted): what was published meanwhile
        // is never sent again and nothing names it, so every screen of the tab and the bell read again.
        if (connectedBefore) {
          this.live.reconnected();
          if (centre) void this.refresh();
        }
        connectedBefore = true;
      },
    );
  }

  disconnect(): void {
    this.connection?.disconnect();
    this.connection = null;
  }

  async markRead(id: string): Promise<void> {
    await this.guarded(() => this.api.markRead(id));
  }

  async markAllRead(): Promise<void> {
    await this.guarded(() => this.api.markAllRead());
  }

  private async guarded(call: () => Promise<void>): Promise<void> {
    try {
      await call();
    } catch (error) {
      if (!sessionLeft(error)) this.markFailedSignal.set(true);
      return;
    }
    this.markFailedSignal.set(false);
    await this.refresh();
  }
}

/** What the API says to the person alone, whichever tab they acted in, once their unread moved. */
const MOVES_THE_COUNT: ReadonlySet<string> = new Set(['inbox_item', 'notification_preference']);

const SESSION_ENDED = {
  type: 'changed',
  kind: 'session',
  id: null,
  action: 'session.ended',
  actor: null,
  origin: null,
};

function isChange(data: unknown): boolean {
  return (
    typeof data === 'object' && data !== null && (data as { type?: unknown }).type === 'changed'
  );
}
