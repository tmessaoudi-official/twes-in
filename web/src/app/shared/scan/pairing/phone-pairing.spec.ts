// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FormatFacade } from '../../i18n/format-facade';
import { Session, type SessionState } from '../../session/session';
import { Feedback } from '../../feedback/feedback';
import { provideQuietFeedback, type RecordedFeedback } from '../../testing/feedback';
import { tabId } from '../../realtime/tab-interceptor';
import { PairingApi, PairingRefused } from './pairing-api';
import { PHONE_WAY_KEY } from './phone-way';
import { HEARTBEAT_MS, PhonePairing } from './phone-pairing';
import { type ScanOutcome, ScanBus } from '../scan-bus';
import { SCAN_DETAILS } from '../scan-details';
import { ScanOffers } from '../scan-offers';
import { refusedByTheDemo } from '../../testing/said-answers';

const SCAN = '0199aaaa-0000-4000-8000-000000000001';

describe('PhonePairing', () => {
  let api: {
    open: ReturnType<typeof vi.fn>;
    renew: ReturnType<typeof vi.fn>;
    end: ReturnType<typeof vi.fn>;
    endOnLeave: ReturnType<typeof vi.fn>;
    echo: ReturnType<typeof vi.fn>;
    takePhoto: ReturnType<typeof vi.fn>;
  };
  let pairing: PhonePairing;
  let bus: ScanBus;
  let handled: string[];
  let outcome: ScanOutcome;
  const me = signal<SessionState | null>({
    user: { id: 'u-1' },
    company: { id: 'c-1', countryCode: 'TN', currency: 'TND' },
  });

  const publication = (event: string, extra: Record<string, unknown> = {}, tab = tabId()) => ({
    type: 'pairing',
    event,
    pairing: 'p-1',
    tab,
    ...extra,
  });

  const said = () => (TestBed.inject(Feedback) as RecordedFeedback).said;

  beforeEach(async () => {
    vi.useFakeTimers();
    me.set({ user: { id: 'u-1' }, company: { id: 'c-1', countryCode: 'TN', currency: 'TND' } });
    api = {
      open: vi.fn(async () => ({
        id: 'p-1',
        link: 'a'.repeat(64),
        address: null as string | null,
        tailnetAddress: null as string | null,
      })),
      renew: vi.fn(async () => undefined),
      end: vi.fn(async () => undefined),
      endOnLeave: vi.fn(),
      echo: vi.fn(async () => undefined),
      takePhoto: vi.fn(async () => new Blob(['jpeg'], { type: 'image/jpeg' })),
    };
    TestBed.configureTestingModule({
      providers: [
        provideQuietFeedback(),
        { provide: PairingApi, useValue: api },
        { provide: Session, useValue: { me } },
        { provide: FormatFacade, useValue: { amount: (value: string) => `~${value}` } },
      ],
    });
    pairing = TestBed.inject(PhonePairing);
    bus = TestBed.inject(ScanBus);
    handled = [];
    outcome = { kind: 'done', key: 'scan.added', params: { name: 'Nutella' } };
    TestBed.runInInjectionContext(() =>
      bus.handle(async (scan) => {
        handled.push(`${scan.source}:${scan.code}`);
        return outcome;
      }),
    );
    await pairing.open();
  });

  afterEach(() => {
    pairing.end();
    vi.useRealTimers();
  });

  it('opens a link a phone reaches from this address, and says it is there every little while', async () => {
    expect(api.open).toHaveBeenCalledWith('c-1');
    expect(pairing.state()).toEqual({
      id: 'p-1',
      links: [{ way: 'network', url: `${location.origin}/pair#${'a'.repeat(64)}` }],
      way: 'network',
      phone: 'waiting',
    });

    await vi.advanceTimersByTimeAsync(HEARTBEAT_MS);
    await vi.advanceTimersByTimeAsync(HEARTBEAT_MS);

    expect(api.renew).toHaveBeenCalledTimes(2);
    expect(api.renew).toHaveBeenCalledWith('c-1', 'p-1');
  });

  it('builds the link on the address the API names, which a phone reaches when this tab is on localhost', async () => {
    api.open.mockResolvedValueOnce({
      id: 'p-2',
      link: 'b'.repeat(64),
      address: 'https://192.168.1.20:8443',
      tailnetAddress: null,
    });

    await pairing.open();

    expect(pairing.state()?.links).toEqual([
      { way: 'network', url: `https://192.168.1.20:8443/pair#${'b'.repeat(64)}` },
    ]);
  });

  describe('over Tailscale too', () => {
    const TAILNET = 'https://shop-pc.tail1234.ts.net';
    const opened = (address: string | null) => ({
      id: 'p-2',
      link: 'b'.repeat(64),
      address,
      tailnetAddress: TAILNET,
    });

    afterEach(() => localStorage.removeItem(PHONE_WAY_KEY));

    it('offers the same link both ways, the network first, and proposes the way chosen from then on', async () => {
      api.open.mockResolvedValue(opened('https://192.168.1.20'));
      await pairing.open();
      expect(pairing.state()?.links).toEqual([
        { way: 'network', url: `https://192.168.1.20/pair#${'b'.repeat(64)}` },
        { way: 'tailnet', url: `${TAILNET}/pair#${'b'.repeat(64)}` },
      ]);
      expect(pairing.state()?.way).toBe('network');

      pairing.comeBy('tailnet');
      expect(pairing.state()?.way).toBe('tailnet');
      expect(api.open).toHaveBeenCalledTimes(2);

      await pairing.open();
      expect(pairing.state()?.way).toBe('tailnet');
    });

    it('offers Tailscale alone where this tab is on localhost and no network address is named', async () => {
      localStorage.setItem(PHONE_WAY_KEY, 'network');
      api.open.mockResolvedValueOnce(opened(null));
      await pairing.open();

      expect(pairing.state()?.links.map((link) => link.way)).toEqual(['tailnet']);
      expect(pairing.state()?.way).toBe('tailnet');
    });

    it('starts on Tailscale on a page opened over it', async () => {
      api.open.mockResolvedValueOnce({
        ...opened('https://192.168.1.20'),
        tailnetAddress: location.origin,
      });
      await pairing.open();

      expect(pairing.state()?.way).toBe('tailnet');
    });
  });

  it('hears the phone arrive, and only for its own tab and pairing', () => {
    expect(pairing.receive(publication('claimed', {}, 'another-tab'))).toBe(true);
    expect(pairing.state()?.phone).toBe('waiting');
    expect(pairing.receive({ ...publication('claimed'), pairing: 'p-2' })).toBe(true);
    expect(pairing.state()?.phone).toBe('waiting');
    expect(pairing.receive({ type: 'changed', kind: 'product' })).toBe(false);

    pairing.receive(publication('claimed'));

    expect(pairing.state()?.phone).toBe('connected');
  });

  it('hands a phone scan to the screen once, and echoes what it made of it', async () => {
    outcome = {
      kind: 'done',
      key: 'scan.added',
      params: { name: 'Nutella', quantity: 2, ignored: { deep: true } },
      product: { name: 'Nutella', unitPrice: '12.500' },
    };

    pairing.receive(publication('scan', { scan: SCAN, code: '3017620422003' }));
    pairing.receive(publication('scan', { scan: SCAN, code: '3017620422003' }));
    await vi.waitFor(() => expect(api.echo).toHaveBeenCalled());

    expect(handled).toEqual(['phone:3017620422003']);
    const [companyId, id, echo] = api.echo.mock.calls[0];
    expect([companyId, id]).toEqual(['c-1', 'p-1']);
    expect(echo).toEqual({
      id: expect.any(String),
      scan: SCAN,
      outcome: 'done',
      message: 'scan.added',
      params: { name: 'Nutella', quantity: 2 },
      product: { name: 'Nutella', price: '~12.500 TND' },
      choices: [],
      details: [],
    });
  });

  it('adds the lines the details port gives for a product, and none when it fails or the scan named nothing', async () => {
    const details = {
      of: vi
        .spyOn(TestBed.inject(SCAN_DETAILS), 'of')
        .mockResolvedValue(['Stock: 14', 'Use by 2026-12-01']),
    };
    outcome = {
      kind: 'done',
      key: 'scan.added',
      params: {},
      product: { name: 'Nutella', unitPrice: '12.500' },
    };

    pairing.receive(publication('scan', { scan: SCAN, code: '3017620422003' }));
    await vi.waitFor(() => expect(api.echo).toHaveBeenCalledTimes(1));
    expect(api.echo.mock.calls[0][2].details).toEqual(['Stock: 14', 'Use by 2026-12-01']);
    expect(details.of).toHaveBeenCalledWith('3017620422003');

    details.of.mockRejectedValue(new Error('offline'));
    pairing.receive(
      publication('scan', { scan: 'b'.repeat(8) + '-0000-4000-8000-000000000002', code: '1' }),
    );
    await vi.waitFor(() => expect(api.echo).toHaveBeenCalledTimes(2));
    expect(api.echo.mock.calls[1][2].details).toEqual([]);

    outcome = { kind: 'refused', key: 'scan.serial_present', params: {} };
    details.of.mockClear();
    pairing.receive(
      publication('scan', { scan: 'c'.repeat(8) + '-0000-4000-8000-000000000003', code: '2' }),
    );
    await vi.waitFor(() => expect(api.echo).toHaveBeenCalledTimes(3));
    expect(details.of).not.toHaveBeenCalled();
  });

  it('tells the phone there was no answer, naming the code, when no card said what it is', async () => {
    outcome = { kind: 'unclaimed' };

    pairing.receive(publication('scan', { scan: SCAN, code: '999' }));
    await vi.advanceTimersByTimeAsync(5_000);

    expect(api.echo.mock.calls[0][2]).toMatchObject({
      outcome: 'unclaimed',
      message: 'scan.phone.no_answer',
      params: { code: '999' },
      choices: [],
    });
  });

  it('answers a scan no screen claims with what its card offers, and a tap on the phone runs the choice', async () => {
    outcome = { kind: 'unclaimed' };
    const choose = vi.fn();

    pairing.receive(publication('scan', { scan: SCAN, code: '999' }));
    await vi.advanceTimersByTimeAsync(0);
    TestBed.inject(ScanOffers).offer({
      code: '999',
      message: 'scan.phone.unknown',
      params: {},
      product: null,
      choices: [{ id: 'create', label: 'products.scan.actions.create' }],
      choose,
    });
    await vi.waitFor(() => expect(api.echo).toHaveBeenCalled());
    const echo = api.echo.mock.calls[0][2];
    expect(echo.choices).toEqual([{ id: 'create', label: 'products.scan.actions.create' }]);
    expect(echo.message).toBe('scan.phone.unknown');

    // A tap answering an echo this tab no longer stands by is dropped: it would act on another scan's card.
    pairing.receive(publication('choice', { echo: 'an-older-echo', choice: 'create' }));
    expect(choose).not.toHaveBeenCalled();
    pairing.receive(publication('choice', { echo: echo.id, choice: 'create' }));

    expect(choose.mock.calls).toEqual([['create']]);
  });

  it('puts a photo the phone took where the screen on view takes photos, and tells the phone what became of it', async () => {
    const took: File[] = [];
    TestBed.runInInjectionContext(() =>
      pairing.takePhotos(async (file) => {
        took.push(file);
        return {
          outcome: 'done',
          message: 'products.photos.from_phone',
          params: { name: 'Perceuse' },
        };
      }),
    );

    pairing.receive(publication('photo', { scan: SCAN, photo: 'ph-1' }));
    pairing.receive(publication('photo', { scan: SCAN, photo: 'ph-1' }));
    await vi.waitFor(() => expect(api.echo).toHaveBeenCalled());

    expect(api.takePhoto).toHaveBeenCalledExactlyOnceWith('c-1', 'p-1', 'ph-1');
    expect(took.map((file) => file.type)).toEqual(['image/jpeg']);
    const [, , echo] = api.echo.mock.calls[0];
    expect(echo).toMatchObject({
      scan: SCAN,
      outcome: 'done',
      message: 'products.photos.from_phone',
      params: { name: 'Perceuse' },
      product: null,
      choices: [],
    });
  });

  it('tells the phone where a photo goes when no screen on view takes one, and leaves none waiting', async () => {
    pairing.receive(publication('photo', { scan: SCAN, photo: 'ph-1' }));
    await vi.waitFor(() => expect(api.echo).toHaveBeenCalled());

    expect(api.takePhoto).toHaveBeenCalledWith('c-1', 'p-1', 'ph-1');
    expect(api.echo.mock.calls[0][2]).toMatchObject({
      outcome: 'refused',
      message: 'scan.phone.photo.nowhere',
    });
  });

  it('asks once more for a photo whose answer was lost, and puts it where the screen takes photos', async () => {
    const took: File[] = [];
    TestBed.runInInjectionContext(() =>
      pairing.takePhotos(async (file) => {
        took.push(file);
        return { outcome: 'done', message: 'products.photos.from_phone', params: {} };
      }),
    );
    api.takePhoto.mockRejectedValueOnce(new PairingRefused('network'));

    pairing.receive(publication('photo', { scan: SCAN, photo: 'ph-1' }));
    await vi.waitFor(() => expect(api.echo).toHaveBeenCalled());

    expect(api.takePhoto).toHaveBeenCalledTimes(2);
    expect(took).toHaveLength(1);
    expect(api.echo.mock.calls[0][2]).toMatchObject({ outcome: 'done' });
  });

  it('says a photo was lost when the network fails it twice', async () => {
    api.takePhoto.mockRejectedValue(new PairingRefused('network'));

    pairing.receive(publication('photo', { scan: SCAN, photo: 'ph-1' }));
    await vi.waitFor(() => expect(api.echo).toHaveBeenCalled());

    expect(api.takePhoto).toHaveBeenCalledTimes(2);
    expect(api.echo.mock.calls[0][2]).toMatchObject({ message: 'scan.phone.photo.lost' });
  });

  it('says a photo was lost when it can no longer be taken', async () => {
    const took: File[] = [];
    TestBed.runInInjectionContext(() =>
      pairing.takePhotos(async (file) => {
        took.push(file);
        return { outcome: 'done', message: 'products.photos.from_phone', params: {} };
      }),
    );
    api.takePhoto.mockRejectedValue(new PairingRefused('unknown'));

    pairing.receive(publication('photo', { scan: SCAN, photo: 'ph-1' }));
    await vi.waitFor(() => expect(api.echo).toHaveBeenCalled());

    expect(took).toEqual([]);
    expect(api.echo.mock.calls[0][2]).toMatchObject({
      outcome: 'refused',
      message: 'scan.phone.photo.lost',
    });
  });

  it('lets the phone go, saying nothing more, when an interceptor said why already', async () => {
    api.renew.mockRejectedValue(refusedByTheDemo(new PairingRefused('ended')));

    await vi.advanceTimersByTimeAsync(HEARTBEAT_MS);

    expect(pairing.state()).toBeNull();
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    expect(said.filter((each) => each.kind === 'failure')).toEqual([]);
  });

  it('lets the phone go when the API says the pairing is over', async () => {
    api.renew.mockRejectedValue(new PairingRefused('ended'));

    await vi.advanceTimersByTimeAsync(HEARTBEAT_MS);

    expect(pairing.state()).toBeNull();
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    expect(said.filter((each) => each.kind === 'failure').map((each) => each.key)).toEqual([
      'scan.phone.ended',
    ]);
  });

  it.each([
    ['a server error', { unknown: '500' }],
    ['too many requests', 'too_fast'],
    ['a refusal that is not of the pairing', 'invalid'],
  ] as const)(
    'keeps the phone through %s, and tries again at the next heartbeat',
    async (_, why) => {
      pairing.receive(publication('claimed'));
      api.renew.mockRejectedValueOnce(new PairingRefused(why));

      await vi.advanceTimersByTimeAsync(HEARTBEAT_MS);
      expect(pairing.state()?.phone).toBe('connected');
      expect(said().filter((each) => each.kind === 'failure')).toEqual([]);

      await vi.advanceTimersByTimeAsync(HEARTBEAT_MS);
      expect(api.renew).toHaveBeenCalledTimes(2);
    },
  );

  it('says the phone is gone once refused for as long as the API holds a silent pairing', async () => {
    api.renew.mockRejectedValue(new PairingRefused('invalid'));

    await vi.advanceTimersByTimeAsync(HEARTBEAT_MS * 2);
    expect(pairing.state()).not.toBeNull();
    await vi.advanceTimersByTimeAsync(HEARTBEAT_MS);

    expect(pairing.state()).toBeNull();
    expect(said().at(-1)).toMatchObject({ kind: 'failure', key: 'scan.phone.ended' });
  });

  it('does not let a new phone go for the refusal of the one before', async () => {
    let refuse: () => void = () => undefined;
    api.renew.mockImplementationOnce(
      () => new Promise((_, reject) => (refuse = () => reject(new PairingRefused('ended')))),
    );
    await vi.advanceTimersByTimeAsync(HEARTBEAT_MS);
    api.open.mockResolvedValueOnce({
      id: 'p-2',
      link: 'b'.repeat(64),
      address: null,
      tailnetAddress: null,
    });
    await pairing.open();

    refuse();
    await vi.advanceTimersByTimeAsync(0);

    expect(pairing.state()?.id).toBe('p-2');
  });

  it('lets the phone go when the session moves to another company, and says so', async () => {
    pairing.receive(publication('claimed'));

    me.set({ user: { id: 'u-1' }, company: { id: 'c-2', countryCode: 'FR', currency: 'EUR' } });
    TestBed.tick();
    await vi.advanceTimersByTimeAsync(0);

    expect(api.end).toHaveBeenCalledExactlyOnceWith('c-1', 'p-1');
    expect(pairing.state()).toBeNull();
    expect(said().at(-1)).toMatchObject({ kind: 'notice', key: 'scan.phone.ended' });
    await vi.advanceTimersByTimeAsync(HEARTBEAT_MS);
    expect(api.renew).not.toHaveBeenCalled();
  });

  it('keeps the phone while the same company is read again', async () => {
    me.set({ user: { id: 'u-1' }, company: { id: 'c-1', countryCode: 'TN', currency: 'TND' } });
    TestBed.tick();

    expect(api.end).not.toHaveBeenCalled();
    expect(pairing.state()?.id).toBe('p-1');
  });

  it('asks for one link when it is opened twice at once, and keeps one heartbeat', async () => {
    pairing.end();
    api.open.mockClear();
    let answer: () => void = () => undefined;
    api.open.mockImplementation(
      () =>
        new Promise((resolve) => {
          answer = () =>
            resolve({ id: 'p-3', link: 'c'.repeat(64), address: null, tailnetAddress: null });
        }),
    );

    const both = [pairing.ensure(), pairing.ensure()];
    await vi.advanceTimersByTimeAsync(0);
    expect(api.open).toHaveBeenCalledOnce();
    answer();
    await Promise.all(both);
    pairing.end();

    await vi.advanceTimersByTimeAsync(HEARTBEAT_MS * 2);
    expect(api.renew).not.toHaveBeenCalled();
  });

  it('ends a link that arrives after it was let go', async () => {
    pairing.end();
    api.end.mockClear();
    let answer: () => void = () => undefined;
    api.open.mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          answer = () =>
            resolve({ id: 'p-4', link: 'd'.repeat(64), address: null, tailnetAddress: null });
        }),
    );
    const opened = pairing.open();
    pairing.end();
    answer();
    await opened;

    expect(pairing.state()).toBeNull();
    expect(api.end).toHaveBeenCalledExactlyOnceWith('c-1', 'p-4');
    await vi.advanceTimersByTimeAsync(HEARTBEAT_MS);
    expect(api.renew).not.toHaveBeenCalled();
  });

  it('says the code lapsed when the API answers its heartbeat expired, and stops saying it is there', async () => {
    api.renew.mockRejectedValue(new PairingRefused('expired'));

    await vi.advanceTimersByTimeAsync(HEARTBEAT_MS);

    expect(pairing.state()).toEqual({
      id: 'p-1',
      links: [{ way: 'network', url: `${location.origin}/pair#${'a'.repeat(64)}` }],
      way: 'network',
      phone: 'expired',
    });
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([]);
    await vi.advanceTimersByTimeAsync(HEARTBEAT_MS * 2);
    expect(api.renew).toHaveBeenCalledOnce();
  });

  it('hears a phone that came too late, for its own tab and pairing only', () => {
    pairing.receive(publication('expired', {}, 'another-tab'));
    pairing.receive({ ...publication('expired'), pairing: 'p-2' });
    expect(pairing.state()?.phone).toBe('waiting');

    pairing.receive(publication('expired'));

    expect(pairing.state()?.phone).toBe('expired');
  });

  it('makes a new link on asking when the one held lapsed, and keeps one still alive', async () => {
    api.open.mockClear();
    await pairing.ensure();
    expect(api.renew).toHaveBeenCalledOnce();
    expect(api.open).not.toHaveBeenCalled();
    expect(pairing.state()?.phone).toBe('waiting');

    api.renew.mockRejectedValueOnce(new PairingRefused('expired'));
    api.open.mockResolvedValueOnce({
      id: 'p-2',
      link: 'b'.repeat(64),
      address: null,
      tailnetAddress: null,
    });
    await pairing.ensure();
    expect(api.end).toHaveBeenCalledWith('c-1', 'p-1');
    expect(pairing.state()).toEqual({
      id: 'p-2',
      links: [{ way: 'network', url: `${location.origin}/pair#${'b'.repeat(64)}` }],
      way: 'network',
      phone: 'waiting',
    });

    pairing.receive({ ...publication('claimed'), pairing: 'p-2' });
    api.renew.mockClear();
    await pairing.ensure();
    expect(api.renew).not.toHaveBeenCalled();
    expect(api.open).toHaveBeenCalledOnce();
  });

  it('opens a link on asking when none is held', async () => {
    pairing.end();
    api.open.mockClear();

    await pairing.ensure();

    expect(api.open).toHaveBeenCalledOnce();
    expect(pairing.state()?.phone).toBe('waiting');
  });

  it('ends the pairing and stops saying it is there', async () => {
    pairing.end();

    expect(api.end).toHaveBeenCalledWith('c-1', 'p-1');
    expect(pairing.state()).toBeNull();
    await vi.advanceTimersByTimeAsync(HEARTBEAT_MS * 2);
    expect(api.renew).not.toHaveBeenCalled();
  });

  it('says the phone could not be let go when the API does not take the end, which lapses by itself', async () => {
    api.end.mockRejectedValue(new Error('offline'));

    pairing.end();
    await vi.advanceTimersByTimeAsync(0);

    expect(pairing.state()).toBeNull();
    expect((TestBed.inject(Feedback) as RecordedFeedback).said.at(-1)).toEqual({
      kind: 'failure',
      key: 'scan.phone.not_released',
      params: undefined,
    });
  });

  it('lets the phone go through a keepalive call when the tab is closed, which a normal request would not outlive', () => {
    window.dispatchEvent(new Event('pagehide'));

    expect(api.endOnLeave).toHaveBeenCalledWith('c-1', 'p-1');
    expect(api.end).not.toHaveBeenCalled();
    expect(pairing.state()).toBeNull();
  });

  it('says nothing when the tab is closed with no phone lent', () => {
    pairing.end();
    api.endOnLeave.mockClear();

    window.dispatchEvent(new Event('pagehide'));

    expect(api.endOnLeave).not.toHaveBeenCalled();
  });
});
