// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { DOCUMENT } from '@angular/common';
import { TestBed } from '@angular/core/testing';
import { SessionLeft } from '../shared/session/session-left';
import { NotificationsApi } from './notifications-api';
import { NotificationsFacade } from './notifications-facade';
import type { InboxEntry, InboxPage } from './notifications-types';
import { notificationKey } from './notifications-types';
import { LiveChanges } from '../shared/realtime/live-changes';
import { tabId } from '../shared/realtime/tab-interceptor';
import { PhonePairing } from '../shared/scan/pairing/phone-pairing';
import { REALTIME_CONNECTOR, type RealtimeConnector } from '../shared/realtime/realtime-connector';

const added: InboxEntry = {
  id: 'n1',
  type: 'invitation.received',
  payload: { company: 'Acme' },
  companyId: null,
  createdAt: '2026-09-13T10:00:00+00:00',
  readAt: null,
};

const page = (items: InboxEntry[], unread: number): InboxPage => ({ items, unread });

describe('NotificationsFacade', () => {
  const api = {
    list: vi.fn(),
    markRead: vi.fn(),
    markAllRead: vi.fn(),
    realtimeToken: vi.fn(),
    unreadByCompany: vi.fn(),
  };
  const opened: {
    url: string;
    getToken: () => Promise<string>;
    onPublication: (data: unknown) => void;
    onClosed: ((code: number) => void) | undefined;
    onConnected: (() => void) | undefined;
    disconnect: ReturnType<typeof vi.fn>;
  }[] = [];
  const connector: RealtimeConnector = (url, getToken, onPublication, onClosed, onConnected) => {
    const connection = { url, getToken, onPublication, onClosed, onConnected, disconnect: vi.fn() };
    opened.push(connection);
    return connection;
  };
  const live = { receive: vi.fn(), reconnected: vi.fn() };
  const pairing = { receive: vi.fn((data: { type?: string }) => data.type === 'pairing') };
  let facade: NotificationsFacade;

  beforeEach(() => {
    Object.values(api).forEach((fn) => fn.mockReset());
    live.receive.mockReset();
    live.reconnected.mockReset();
    pairing.receive.mockClear();
    api.unreadByCompany.mockResolvedValue({});
    opened.length = 0;
    TestBed.configureTestingModule({
      providers: [
        { provide: NotificationsApi, useValue: api },
        { provide: REALTIME_CONNECTOR, useValue: connector },
        { provide: LiveChanges, useValue: live },
        { provide: PhonePairing, useValue: pairing },
      ],
    });
    facade = TestBed.inject(NotificationsFacade);
  });

  it("keeps each company's unread count beside the list, and the last counts when asking fails", async () => {
    api.list.mockResolvedValue(page([added], 3));
    api.unreadByCompany.mockResolvedValue({ c1: 2, c2: 1 });

    await facade.refresh();
    expect(facade.unreadByCompany()).toEqual({ c1: 2, c2: 1 });

    api.unreadByCompany.mockRejectedValue(new Error('offline'));
    await facade.refresh();
    expect(facade.unreadByCompany()).toEqual({ c1: 2, c2: 1 });
    expect(facade.error()).toBeNull();
  });

  it('shows what the API returned', async () => {
    api.list.mockResolvedValue(page([added], 1));

    await facade.refresh();

    expect(facade.items()).toEqual([added]);
    expect(facade.unread()).toBe(1);
    expect(facade.error()).toBeNull();
  });

  it('keeps the last list and flags the failure when a refresh fails', async () => {
    api.list
      .mockResolvedValueOnce(page([added], 1))
      .mockRejectedValueOnce(
        new HttpErrorResponse({ status: 403, error: { error: 'quota_spent' } }),
      );

    await facade.refresh();
    await facade.refresh();

    expect(facade.items()).toEqual([added]);
    expect(facade.error()).toEqual({ unknown: 'quota_spent' });
  });

  it('says a mark that failed apart from a list that could not be read, until a mark or a read goes through', async () => {
    api.list.mockResolvedValue(page([added], 1));
    await facade.refresh();
    api.markRead.mockRejectedValueOnce(new Error('offline'));

    await facade.markRead('n1');

    expect(facade.markFailed()).toBe(true);
    expect(facade.error()).toBeNull();
    expect(facade.items()).toEqual([added]);

    api.markRead.mockResolvedValueOnce(undefined);
    await facade.markRead('n1');

    expect(facade.markFailed()).toBe(false);

    api.markAllRead.mockRejectedValueOnce(new Error('offline'));
    await facade.markAllRead();
    expect(facade.markFailed()).toBe(true);

    await facade.refresh();
    expect(facade.markFailed()).toBe(false);
  });

  it('says the centre was read only once it answered, never while asked nor after a failure', async () => {
    api.list.mockRejectedValueOnce(new HttpErrorResponse({ status: 0 }));
    const asked = facade.refresh();
    expect(facade.answered()).toBe(false);
    await asked;
    expect(facade.answered()).toBe(false);

    api.list.mockResolvedValue(page([], 0));
    await facade.refresh();
    expect(facade.answered()).toBe(true);
  });

  it('connects to the websocket on this origin and takes its token from the API', async () => {
    api.realtimeToken.mockResolvedValue('a-token');
    const location = TestBed.inject(DOCUMENT).location;
    const scheme = location.protocol === 'https:' ? 'wss' : 'ws';

    facade.connect();

    expect(opened).toHaveLength(1);
    expect(opened[0].url).toBe(`${scheme}://${location.host}/connection/websocket`);
    await expect(opened[0].getToken()).resolves.toBe('a-token');
  });

  it('refreshes when a notification is published', async () => {
    api.list.mockResolvedValue(page([added], 1));
    facade.connect();

    opened[0].onPublication({ type: 'invitation.received', payload: {} });
    await vi.waitFor(() => expect(facade.unread()).toBe(1));

    expect(api.list).toHaveBeenCalledOnce();
    expect(live.receive).not.toHaveBeenCalled();
  });

  it('hears only what changed for a screen that shows no centre, which may not even read it', () => {
    facade.connect({ centre: false });
    const change = { type: 'changed', kind: 'product', id: 'p1' };

    opened[0].onPublication(change);
    opened[0].onPublication({ type: 'invitation.received', payload: {} });
    opened[0].onPublication({ type: 'pairing' });
    opened[0].onConnected?.();
    opened[0].onConnected?.();

    expect(live.receive).toHaveBeenCalledExactlyOnceWith(change);
    expect(live.reconnected).toHaveBeenCalledOnce();
    expect(pairing.receive).not.toHaveBeenCalled();
    expect(api.list).not.toHaveBeenCalled();
  });

  // Every session of the person ended: the server closes the connection for good, and the screens ask whether this
  // tab's session still stands, as they do when they hear it said; any other close says nothing.
  it('hands the screens a session ended when the server closes the connection for that reason', () => {
    facade.connect();

    opened[0].onClosed?.(3000);
    expect(live.receive).not.toHaveBeenCalled();

    opened[0].onClosed?.(4501);
    expect(live.receive).toHaveBeenCalledWith(
      expect.objectContaining({ type: 'changed', kind: 'session', action: 'session.ended' }),
    );
  });

  // What was published while the connection was away (a laptop asleep, a phone out of reach, the API restarted) is
  // never sent again: once it is back, every screen of the tab and the bell read again, as nothing names what changed.
  it('reads every screen and the centre again once the connection is back, never on its first connection', async () => {
    api.list.mockResolvedValue(page([added], 1));
    facade.connect();

    opened[0].onConnected?.();
    expect(live.reconnected).not.toHaveBeenCalled();
    expect(api.list).not.toHaveBeenCalled();

    opened[0].onConnected?.();
    expect(live.reconnected).toHaveBeenCalledOnce();
    await vi.waitFor(() => expect(facade.unread()).toBe(1));

    // Another company's connection is a first connection of its own.
    facade.connect();
    opened[1].onConnected?.();
    expect(live.reconnected).toHaveBeenCalledOnce();
  });

  it('hands a change to data to the screens instead of reading the centre again', () => {
    facade.connect();
    const change = { type: 'changed', kind: 'customer', id: 'c1', action: 'customer.revised' };

    opened[0].onPublication(change);

    expect(live.receive).toHaveBeenCalledWith(change);
    expect(api.list).not.toHaveBeenCalled();
  });

  // Another tab or device of the person read one, or silenced a kind: what this one's bell and switcher count moved.
  it.each(['inbox_item', 'notification_preference'])(
    'reads the centre again when another tab of the person moved what is unread (%s)',
    async (kind) => {
      api.list.mockResolvedValue(page([added], 1));
      facade.connect();
      const change = { type: 'changed', kind, id: null, action: `${kind}.moved`, actor: null };

      opened[0].onPublication({ ...change, origin: 'another-tab' });
      await vi.waitFor(() => expect(facade.unread()).toBe(1));
      expect(live.receive).toHaveBeenCalledOnce();

      opened[0].onPublication({ ...change, origin: tabId() });
      facade.connect({ centre: false });
      opened[1].onPublication({ ...change, origin: 'another-tab' });
      expect(api.list, "this tab's own echo, or a screen showing no centre").toHaveBeenCalledOnce();
    },
  );

  it("hands a paired phone's publication to the pairing, and neither reads the centre nor tells the screens", () => {
    facade.connect();
    const scan = { type: 'pairing', event: 'scan', pairing: 'p-1', tab: 't', scan: 's', code: '1' };

    opened[0].onPublication(scan);

    expect(pairing.receive).toHaveBeenCalledWith(scan);
    expect(api.list).not.toHaveBeenCalled();
    expect(live.receive).not.toHaveBeenCalled();
  });

  it('closes the previous connection before opening another, so a company switch hears only the new channels', () => {
    facade.connect();
    facade.connect();

    expect(opened).toHaveLength(2);
    expect(opened[0].disconnect).toHaveBeenCalledOnce();
    expect(opened[1].disconnect).not.toHaveBeenCalled();
  });

  it('closes the connection on disconnect', () => {
    facade.connect();

    facade.disconnect();

    expect(opened[0].disconnect).toHaveBeenCalledOnce();
  });

  it('marks one read and shows the new state', async () => {
    api.markRead.mockResolvedValue(undefined);
    api.list.mockResolvedValue(page([{ ...added, readAt: '2026-09-13T10:05:00+00:00' }], 0));

    await facade.markRead('n1');

    expect(api.markRead).toHaveBeenCalledWith('n1');
    expect(facade.unread()).toBe(0);
  });

  it('marks all read and shows the new state', async () => {
    api.markAllRead.mockResolvedValue(undefined);
    api.list.mockResolvedValue(page([], 0));

    await facade.markAllRead();

    expect(api.markAllRead).toHaveBeenCalledOnce();
    expect(facade.unread()).toBe(0);
  });
  it('says nothing of an answer dropped because the session moved, a read or a mark', async () => {
    api.list.mockRejectedValueOnce(new SessionLeft('/api/me/notifications'));
    await facade.refresh();
    expect(facade.error()).toBeNull();

    api.markRead.mockRejectedValueOnce(new SessionLeft('/api/me/notifications/n1'));
    await facade.markRead('n1');
    expect(facade.markFailed()).toBe(false);
    expect(api.list).toHaveBeenCalledTimes(1);
  });
});

describe('notificationKey', () => {
  it('names a known type under notifications.types', () => {
    expect(notificationKey('invitation.accepted')).toBe('notifications.types.invitation_accepted');
    expect(notificationKey('invitation.accepted')).toBe('notifications.types.invitation_accepted');
  });

  it('falls back to the generic line for a type this client does not know yet', () => {
    expect(notificationKey('invoice.paid')).toBe('notifications.types.unknown');
  });
});
