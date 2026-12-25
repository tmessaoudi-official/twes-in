// SPDX-License-Identifier: AGPL-3.0-or-later

import { DOCUMENT } from '@angular/common';
import { DestroyRef, effect, inject, Injectable, signal, untracked } from '@angular/core';
import { saidAlready } from '../../errors/said-already';
import { Feedback } from '../../feedback/feedback';
import { FormatFacade } from '../../i18n/format-facade';
import { tabId } from '../../realtime/tab-interceptor';
import { Session } from '../../session/session';
import {
  type PairingEcho,
  PairingApi,
  PairingRefused,
  type ScanPairingOpened,
} from './pairing-api';
import { ScanBus, type ScanOutcome } from '../scan-bus';
import { SCAN_DETAILS } from '../scan-details';
import { type ScanOffer, ScanOffers } from '../scan-offers';
import { typedText } from '../../form/typed-text';
import { isLoopback } from '../../build/loopback';
import {
  keepPhoneWay,
  lastPhoneWay,
  PHONE_WAY_STORAGE,
  type PhoneLink,
  type PhoneWay,
} from './phone-way';

/** How often the tab says it is still there; the API lets a pairing lapse after 90 seconds without a word. */
export const HEARTBEAT_MS = 30_000;

/** How long the API keeps a pairing without a word from its tab; refused for as long, the pairing is gone there. */
const LAPSE_MS = 90_000;

/** How long an unclaimed scan waits for its card to say what it offers before the phone hears it was not known. */
const OFFER_WAIT_MS = 4_000;

/** How many phone scan ids are remembered, so a publication heard twice acts once. */
const SEEN_MAX = 200;

/** What a screen made of a photo the phone took: said back to the phone, as a scan's outcome is. */
export interface PhotoOutcome {
  readonly outcome: 'done' | 'refused';
  /** A translation key the phone says. */
  readonly message: string;
  readonly params: Readonly<Record<string, string | number>>;
}

/** A screen that takes the phone's photos while it is on view, such as a product's photos. */
export type PhotoTaker = (photo: File) => Promise<PhotoOutcome>;

export interface PairingState {
  readonly id: string;
  /**
   * What the phone may open, one address for each way it can come, never none: the single-use link after `#`, which no
   * server log or Referer carries, is the same whichever is read.
   */
  readonly links: readonly PhoneLink[];
  /** The way shown, one of those. */
  readonly way: PhoneWay;
  readonly phone: 'waiting' | 'connected' | 'expired';
}

/**
 * This tab's phone, lent as a scanner (docs/SPEC.md § 7, 2026-09-23 09:45, slice 4). Each code the phone reads acts
 * here once, exactly as this tab's own scanner would, under this tab's session; the phone then hears what was made
 * of it — the sentence the toast said, the product's name and customer price, and the choices of the card when no
 * screen claimed the code — and a tap on one of those choices comes back to do it here.
 */
@Injectable({ providedIn: 'root' })
export class PhonePairing {
  private readonly api = inject(PairingApi);
  private readonly bus = inject(ScanBus);
  private readonly offers = inject(ScanOffers);
  private readonly details = inject(SCAN_DETAILS);
  private readonly session = inject(Session);
  private readonly format = inject(FormatFacade);
  private readonly feedback = inject(Feedback);
  private readonly location = inject(DOCUMENT).location;
  private readonly ways = inject(PHONE_WAY_STORAGE);
  private readonly current = signal<PairingState | null>(null);
  private companyId: string | null = null;
  private heartbeat: ReturnType<typeof setInterval> | null = null;
  /** The link being asked for: whoever asks meanwhile waits for that one, never for a second. */
  private opening: Promise<void> | null = null;
  /** The company the phone is lent under, from the moment its link is asked for. */
  private lentUnder: string | null = null;
  /** When the API last took a word of this tab's for the pairing. */
  private heardAt = 0;
  private readonly seen: string[] = [];
  private readonly takers: PhotoTaker[] = [];
  /** The last echo that offered choices, which is the only one a tap can answer. */
  private offered: { readonly echo: string; readonly offer: ScanOffer } | null = null;

  readonly state = this.current.asReadonly();

  constructor() {
    // Closing the tab ends the lending now, so the phone is told and stops instead of scanning into nothing.
    inject(DOCUMENT).defaultView?.addEventListener('pagehide', () => this.leave());
    // The phone was lent under one company: what it scans must never land in the next. Signed out, the shell ends it.
    effect(() => {
      const me = this.session.me();
      if (me) untracked(() => this.follow(me.company?.id ?? null));
    });
  }

  /** A new link; a phone already lent by this tab is let go first. */
  open(): Promise<void> {
    if (this.opening !== null) return this.opening;
    const companyId = this.session.me()?.company?.id;
    if (companyId === undefined) return Promise.resolve();
    this.end();
    this.lentUnder = companyId;
    const opening: Promise<void> = this.ask(companyId, () => this.opening === opening).finally(
      () => {
        if (this.opening === opening) this.opening = null;
      },
    );
    this.opening = opening;
    return opening;
  }

  private async ask(companyId: string, wanted: () => boolean): Promise<void> {
    const opened = await this.api.open(companyId);
    if (!wanted()) {
      // Let go before it arrived: nobody holds it, and no heartbeat may keep it alive.
      this.release(companyId, opened.id);
      return;
    }
    this.companyId = companyId;
    this.heardAt = Date.now();
    const links = this.linksOf(opened);
    this.current.set({ id: opened.id, links, way: this.wayAmong(links, opened), phone: 'waiting' });
    this.heartbeat = setInterval(() => void this.renew(), HEARTBEAT_MS);
  }

  /** Shows the link for a phone coming this way, which this computer proposes first from then on. */
  comeBy(way: PhoneWay): void {
    const state = this.current();
    if (state === null || !state.links.some((link) => link.way === way)) return;
    this.current.set({ ...state, way });
    keepPhoneWay(this.ways, way);
  }

  /**
   * The addresses a phone can follow. A tab on localhost shows a link no phone can: the API names the installation's
   * address on the network, and its Tailscale one while that is on. Where it names no network one, this page's stands
   * for it unless it is the computer's own or the Tailscale one; with nothing better, this page's all the same.
   */
  private linksOf(opened: ScanPairingOpened): PhoneLink[] {
    const { origin, hostname } = this.location;
    const own = isLoopback(hostname) || origin === opened.tailnetAddress ? null : origin;
    const network = opened.address ?? own;
    const links = (
      [
        ['network', network],
        ['tailnet', opened.tailnetAddress],
      ] as const
    ).flatMap(([way, address]) =>
      address === null ? [] : [{ way, url: `${address}/pair#${opened.link}` }],
    );
    return links.length > 0 ? links : [{ way: 'network', url: `${origin}/pair#${opened.link}` }];
  }

  /** The way last chosen on this computer; before any, Tailscale's on a page opened over it, else the network. */
  private wayAmong(links: readonly PhoneLink[], opened: ScanPairingOpened): PhoneWay {
    const first = this.location.origin === opened.tailnetAddress ? 'tailnet' : 'network';
    const wanted = lastPhoneWay(this.ways) ?? first;
    return links.find((link) => link.way === wanted)?.way ?? links[0].way;
  }

  /**
   * A link a phone can still claim: the one held while the phone is there or the API still awaits it, a new one when it
   * lapsed or none is held. Asked of the API at once rather than at the next heartbeat, so a dialog opened again just
   * after the lapse never shows a dead code as awaited.
   */
  async ensure(): Promise<void> {
    if (this.current()?.phone === 'waiting') await this.renew();
    const state = this.current();
    if (state === null || state.phone === 'expired') await this.open();
  }

  /**
   * The screen's own taking of the phone's photos, for as long as the screen lives; the screen declared last is the
   * one on view. Without a DestroyRef it must be called from an injection context.
   */
  takePhotos(taker: PhotoTaker, destroyRef: DestroyRef = inject(DestroyRef)): void {
    this.takers.push(taker);
    destroyRef.onDestroy(() => {
      const at = this.takers.indexOf(taker);
      if (at !== -1) this.takers.splice(at, 1);
    });
  }

  /**
   * Lets the phone go at once; it hears so and stops. An end the API did not take is said: the phone is not told, and
   * stops only once the pairing lapses without this tab's heartbeat.
   */
  end(): void {
    const state = this.current();
    const companyId = this.companyId;
    this.stop();
    if (state !== null && companyId !== null) this.release(companyId, state.id);
  }

  private release(companyId: string, id: string): void {
    void this.api.end(companyId, id).catch((error: unknown) => {
      if (!saidAlready(error)) this.feedback.failure('scan.phone.not_released');
    });
  }

  /** Lets the phone go once the session is under another company than the one it was lent under, and says so. */
  private follow(companyId: string | null): void {
    if (this.lentUnder === null || this.lentUnder === companyId) return;
    const connected = this.current()?.phone === 'connected';
    this.end();
    // Said after the company's own toast, which it must not cover.
    if (connected) void this.feedback.idle().then(() => this.feedback.notice('scan.phone.ended'));
  }

  private leave(): void {
    const state = this.current();
    const companyId = this.companyId;
    this.stop();
    if (state !== null && companyId !== null) this.api.endOnLeave(companyId, state.id);
  }

  /**
   * A realtime publication on this user's channel. True when it was a pairing's, which is for this tab alone to act
   * on, and for nobody (the notification centre included) to read as anything else.
   */
  receive(data: unknown): boolean {
    if (!isRecord(data) || data['type'] !== 'pairing') return false;
    const state = this.current();
    if (state === null || data['tab'] !== tabId() || data['pairing'] !== state.id) return true;
    const event = data['event'];
    if (event === 'claimed') {
      this.current.set({ ...state, phone: 'connected' });
      this.feedback.success('scan.phone.connected');
    } else if (
      event === 'scan' &&
      typeof data['scan'] === 'string' &&
      typeof data['code'] === 'string'
    ) {
      void this.scanned(data['scan'], data['code']);
    } else if (
      event === 'photo' &&
      typeof data['scan'] === 'string' &&
      typeof data['photo'] === 'string'
    ) {
      void this.photographed(data['scan'], data['photo']);
    } else if (
      event === 'choice' &&
      typeof data['echo'] === 'string' &&
      typeof data['choice'] === 'string'
    ) {
      this.chosen(data['echo'], data['choice']);
    } else if (event === 'expired') {
      // A phone came too late: the API refused it and says so here, where the code is still shown.
      this.expire();
    }
    return true;
  }

  private async scanned(scanId: string, code: string): Promise<void> {
    if (this.seen.includes(scanId)) return;
    this.seen.push(scanId);
    if (this.seen.length > SEEN_MAX) this.seen.shift();
    this.current.update((state) => (state === null ? null : { ...state, phone: 'connected' }));
    const outcome = await this.bus.receive(code, 'phone');
    const offer = outcome.kind === 'unclaimed' ? await this.offers.next(code, OFFER_WAIT_MS) : null;
    const lines = await this.detailsOf(code, outcome, offer);
    const echo = { ...this.echoOf(scanId, code, outcome, offer), details: lines };
    this.offered = offer !== null && echo.choices.length > 0 ? { echo: echo.id, offer } : null;
    await this.send(echo);
  }

  /**
   * A photo the phone took: taken at once, so none is left waiting, and handed to the screen on view that takes
   * photos; the phone hears what it made of it, or where to go when no screen on view takes one.
   */
  private async photographed(scanId: string, photoId: string): Promise<void> {
    const state = this.current();
    const companyId = this.companyId;
    if (state === null || companyId === null || this.seen.includes(scanId)) return;
    this.seen.push(scanId);
    if (this.seen.length > SEEN_MAX) this.seen.shift();
    let outcome: PhotoOutcome;
    try {
      const bytes = await this.taken(companyId, state.id, photoId);
      const taker = this.takers.at(-1);
      outcome =
        taker === undefined
          ? { outcome: 'refused', message: 'scan.phone.photo.nowhere', params: {} }
          : await taker(new File([bytes], 'photo.jpg', { type: bytes.type || 'image/jpeg' }));
    } catch {
      // Too late to take, or the network: either way the photo did not arrive, and the phone may take it again.
      outcome = { outcome: 'refused', message: 'scan.phone.photo.lost', params: {} };
    }
    await this.send({
      id: crypto.randomUUID(),
      scan: scanId,
      outcome: outcome.outcome,
      message: outcome.message,
      params: flat(outcome.params),
      product: null,
      choices: [],
    });
  }

  /** The photo's bytes, asked once more when the network lost the answer: the API keeps it for that. */
  private async taken(companyId: string, pairing: string, photoId: string): Promise<Blob> {
    try {
      return await this.api.takePhoto(companyId, pairing, photoId);
    } catch (error) {
      if (!(error instanceof PairingRefused) || error.reason !== 'network') throw error;
      return this.api.takePhoto(companyId, pairing, photoId);
    }
  }

  /** What the phone is told of a product the scan named; nothing for a refusal or a code nobody holds. */
  private async detailsOf(
    code: string,
    outcome: ScanOutcome,
    offer: ScanOffer | null,
  ): Promise<string[]> {
    const named = outcome.kind === 'done' ? outcome.product : offer?.product;
    if (!named) return [];
    try {
      return [...(await this.details.of(code))].slice(0, 6);
    } catch {
      // failure-kept: the lines are an extra: the sentence and the price already say what happened.
      return [];
    }
  }

  private chosen(echo: string, choice: string): void {
    const offered = this.offered;
    if (offered === null || offered.echo !== echo) return;
    if (!offered.offer.choices.some((each) => each.id === choice)) return;
    this.offered = null;
    offered.offer.choose(choice);
  }

  private echoOf(
    scanId: string,
    code: string,
    outcome: ScanOutcome,
    offer: ScanOffer | null,
  ): PairingEcho {
    const base = { id: crypto.randomUUID(), scan: scanId };
    if (outcome.kind === 'unclaimed') {
      return {
        ...base,
        outcome: 'unclaimed',
        // No card answered in time, which says nothing of the code: only the card knows a code is nobody's.
        message: offer?.message ?? 'scan.phone.no_answer',
        params: flat(offer?.params ?? { code }),
        product: offer?.product ? this.shown(offer.product) : null,
        choices: (offer?.choices ?? []).map(({ id, label }) => ({ id, label })),
      };
    }
    return {
      ...base,
      outcome: outcome.kind,
      message: outcome.key,
      params: flat(outcome.params ?? {}),
      product: outcome.kind === 'done' && outcome.product ? this.shown(outcome.product) : null,
      choices: [],
    };
  }

  /** The price as the screen writes it, in the company's currency: what a customer reads, never the cost. */
  private shown(product: { name: string; unitPrice: string }): { name: string; price: string } {
    const currency = this.session.me()?.company?.currency ?? '';
    return {
      name: product.name,
      price: typedText(`${this.format.amount(product.unitPrice, null)} ${currency}`),
    };
  }

  private async send(echo: PairingEcho): Promise<void> {
    const state = this.current();
    if (state === null || this.companyId === null) return;
    try {
      await this.api.echo(this.companyId, state.id, echo);
      this.heardAt = Date.now();
    } catch (error) {
      this.lapsed(state.id, error);
    }
  }

  private async renew(): Promise<void> {
    const state = this.current();
    if (state === null || this.companyId === null) return;
    try {
      await this.api.renew(this.companyId, state.id);
      this.heardAt = Date.now();
    } catch (error) {
      this.lapsed(state.id, error);
    }
  }

  /**
   * The API's word that the pairing is over (signed out elsewhere, let go), or that its link lapsed before a phone
   * claimed it. A lost network, a server error or too many sends says nothing of the pairing, and the next heartbeat
   * asks again; refused for as long as the API holds a silent pairing, it is gone whatever the refusals say.
   */
  private lapsed(id: string, error: unknown): void {
    if (this.current()?.id !== id) return;
    if (!(error instanceof PairingRefused) || error.reason === 'network') return;
    if (error.reason === 'expired') {
      this.expire();
      return;
    }
    const over = error.reason === 'ended' || error.reason === 'unknown';
    if (!over && Date.now() - this.heardAt < LAPSE_MS) return;
    this.stop();
    if (!saidAlready(error)) this.feedback.failure('scan.phone.ended');
  }

  /**
   * The link lapsed unclaimed: there is nothing to keep alive, and the code is shown as lapsed until a new one is asked
   * for. No toast: nothing was lost, and the dialog says it where the code was.
   */
  private expire(): void {
    const state = this.current();
    if (state === null || state.phone !== 'waiting') return;
    this.quiet();
    this.current.set({ ...state, phone: 'expired' });
  }

  private quiet(): void {
    if (this.heartbeat !== null) clearInterval(this.heartbeat);
    this.heartbeat = null;
  }

  private stop(): void {
    this.quiet();
    this.current.set(null);
    this.companyId = null;
    this.lentUnder = null;
    this.opening = null;
    this.offered = null;
  }
}

/** What an echo's parameters may hold: short text and whole numbers, one level deep. */
function flat(params: Readonly<Record<string, unknown>>): Record<string, string | number> {
  const kept: Record<string, string | number> = {};
  for (const [name, value] of Object.entries(params)) {
    if (!/^[a-z][a-zA-Z]{0,31}$/.test(name)) continue;
    if (typeof value === 'number' && Number.isInteger(value)) kept[name] = value;
    else if (typeof value === 'number') kept[name] = String(value);
    else if (typeof value === 'string') kept[name] = value.slice(0, 200);
  }
  return kept;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null;
}
