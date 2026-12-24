// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, DestroyRef, inject, type Signal, signal, untracked } from '@angular/core';
import { refusedFilterIn, type RefusedFilter } from '../errors/filter-refused';
import { saidAlready, sessionLeft } from '../errors/said-already';
import type { FieldRefusal } from '../form/field-refusals';
import { SessionData } from '../session/session-data';
import { QuietReads } from './quiet-reads';

/**
 * What a write asked from a form that stays open on a refusal (a dialog's, a form inline) answered: what the API kept,
 * or the fields it refused, which the form says under them; null for any other failure, which the screen says.
 */
export type FormAnswer<T> =
  { readonly kept: T } | { readonly refused: readonly FieldRefusal[] } | null;

/** What a facade does of a read's failure, beside the code the state keeps. */
export interface ReadOptions {
  /** Runs after the error is set, for what the facade keeps beside it (a list emptied, a detail). */
  readonly failed?: (error: unknown) => void;
}

/** What a write is followed by, once the API kept it. */
export interface Followed<T> {
  /**
   * The reads that show what the write did, handed what the API answered: the write stays marked busy until they end,
   * and is kept whatever they answer. A failure of theirs is said as a read's (`readFailed`), which « Réessayer »
   * answers: said as the write's own, a payment already recorded would be recorded again.
   */
  readonly reread?: (answer: T) => Promise<unknown>;
}

export interface WriteOptions<E, T = unknown> extends Followed<T> {
  /** This write's own code for a failure, such as a demo refusal already said, which shows no error (null). */
  readonly code?: (error: unknown) => E | null;
  /** Runs after the error is set, for what the facade keeps beside it (the entry of a list refused). */
  readonly failed?: (error: unknown) => void;
}

/** One value for « nothing refused », so a page comparing what it placed with what is held sees no change. */
const NONE: readonly FieldRefusal[] = [];

/** The refusals a feature's own error carries (`refusals`, on every `…Refused` built from a 422 or a 409), or none. */
function refusalsOn(error: unknown): readonly FieldRefusal[] {
  return error instanceof Error && 'refusals' in error && Array.isArray(error.refusals)
    ? error.refusals
    : NONE;
}

/**
 * What a facade says about its requests: whether the screen should wait (`busy`) and what the last one was refused
 * for (`error`, a code the screen translates). One count over every marked request, so busy holds until the last one
 * answers and a press is never sent twice. A read nobody asked for, run inside `QuietReads`, is not marked: marked, the
 * screen's actions would turn disabled for its moment and a click already on its way would be refused unseen. A write
 * is always marked. An error is cleared when the next request starts, and kept until then, but for a write's: a reload
 * nobody asked for (another member's change heard) is no act of the person, so it clears and replaces only what a read
 * said, and a refused save stays on the screen until they act again. Nor does it clear what an earlier read of that same
 * reload failed for: one reading on after a failure would say everything was read. A read's failure never replaces a save refused
 * while it was on its way either: the refusal is the later answer. A write ends at the write: the reads that follow it
 * go to `reread`, never into the write's own call, where their failure would say a kept write as refused; the lint rule
 * `write-ends-at-the-write` holds it. A failure an interceptor
 * has already said in words (`saidAlready`: the demo's refusal, a write still being made or whose answer was lost)
 * sets no error, so the screen never says it a second time, nor something else; `failed` still runs. An answer
 * dropped because the session moved while it was on its way (`SessionLeft`) is not this screen's at all: it sets nothing
 * and runs no `failed`, which would write into what the session just forgot; the error left from the company it was
 * asked in is forgotten with that company (`requestState`).
 */
export class RequestState<E> {
  private readonly busySignal = signal(false);
  private readonly errorSignal = signal<E | null>(null);
  /** Whether the error shown was a write's refusal, which only the person's own next request takes away. */
  private readonly writeRefusedSignal = signal(false);
  /** The reload whose read said the failure shown (`QuietReads.stretch`), or null when none did. */
  private failedInReload: number | null = null;
  private running = 0;

  readonly busy: Signal<boolean> = this.busySignal.asReadonly();
  readonly error: Signal<E | null> = this.errorSignal.asReadonly();
  private readonly refusedOn = signal(NONE);
  /**
   * What the failure `error` says was refused on, field by field or as a whole, with the API's reasons: always those
   * of that same failure, whichever call it came from. A facade keeping its own beside the state had to set them in
   * every call, and one that forgot said a later failure with an earlier step's reason. Gone when a write starts;
   * empty when a form that stays open was handed them (`writeOrRefuse`), and for a failure that names none.
   */
  readonly refusals: Signal<readonly FieldRefusal[]> = this.refusedOn.asReadonly();
  /** What the last read was refused for among the filters it asked for, or false; such a read sets no `error`. */
  private readonly filterRefusedSignal = signal<false | RefusedFilter>(false);
  /**
   * Whether the last read failed: what a list says in place of its rows, with « Réessayer » (or, for a refused filter,
   * « Effacer tout »). A refused save sets the same `error`, and reading again would not undo it, so a list bound to
   * `error` alone would call a refused save on an empty list a list it could not read.
   */
  readonly readFailed: Signal<boolean> = computed(
    () =>
      (this.errorSignal() !== null && !this.writeRefusedSignal()) ||
      this.filterRefusedSignal() !== false,
  );
  /**
   * Whether the read failed because a filter it asked for is refused (`isFilterRefused`): reading again would meet the
   * same refusal, so a list says to clear its filters rather than « Réessayer ». Such a read sets no `error`: the list
   * says it in place of its rows, and a page's own error line would say it a second time, in a facade's words for a
   * 422, which are a refused save's. It carries the API's parameters refused, from which the list names the filter.
   */
  readonly readRefusedFilter: Signal<false | RefusedFilter> = this.filterRefusedSignal.asReadonly();

  constructor(
    private readonly quietReads: QuietReads,
    private readonly code: (error: unknown) => E | null,
  ) {}

  /**
   * Reads; never throws. False when the read failed, or when `load` answers false: `LatestRequest.take` and
   * `OpenSubject` say so of an answer, or a failure, that a later question overtook, and nothing is said of it.
   */
  async read(load: () => Promise<unknown>, options: ReadOptions = {}): Promise<boolean> {
    const quiet = this.quietReads.quiet();
    const end = quiet ? () => undefined : this.begin();
    if (!(quiet && (this.writeStandsRefused() || this.reloadFailedAlready())))
      this.say(null, false);
    try {
      return (await load()) !== false;
    } catch (error) {
      // An answer for a session that moved is no longer this screen's.
      if (sessionLeft(error)) return false;
      this.sayReadAfter(error);
      options.failed?.(error);
      return false;
    } finally {
      end();
    }
  }

  /** Writes; never throws. True when the API kept it. */
  async write(call: () => Promise<unknown>, options: WriteOptions<E> = {}): Promise<boolean> {
    return (await this.attempt(call, options)).kept;
  }

  /** Writes, and answers what the API answered, or null when it refused. */
  async writeAnswer<T>(
    call: () => Promise<T>,
    options: WriteOptions<E, T> = {},
  ): Promise<T | null> {
    const outcome = await this.attempt(call, options);
    return outcome.kept ? outcome.answer : null;
  }

  /**
   * A write a form that stays open asked for. A refusal naming fields is handed back for the form to say, and nothing
   * is said on the screen around it, so it is never said twice; any other failure is said as `write` says one.
   */
  async writeOrRefuse<T>(
    call: () => Promise<T>,
    refusalsOf: (error: unknown) => readonly FieldRefusal[],
    followed: Followed<T> = {},
  ): Promise<FormAnswer<T>> {
    let refused: readonly FieldRefusal[] = [];
    const outcome = await this.attempt(call, {
      ...followed,
      code: (error) => {
        refused = refusalsOf(error);
        return refused.length > 0 ? null : this.code(error);
      },
    });
    if (outcome.kept) return { kept: outcome.answer };
    if (refused.length === 0) return null;
    this.refusedOn.set(NONE);
    return { refused };
  }

  /**
   * Reads what a write left, kept (`reread` runs here) or refused as saved since: marked busy as the write was, its
   * failure said as a read's, and a refusal standing left said, since it names what the person has to act on. False
   * when the read failed or was overtaken, as for `read`.
   */
  async readAfter(load: () => Promise<unknown>): Promise<boolean> {
    const end = this.begin();
    try {
      return (await load()) !== false;
    } catch (error) {
      if (!sessionLeft(error)) this.sayReadAfter(error);
      return false;
    } finally {
      end();
    }
  }

  /** Marks work busy and lets its failure through untouched, for a facade that keeps its own refusal. */
  async marked<T>(work: () => Promise<T>): Promise<T> {
    const end = this.begin();
    try {
      return await work();
    } finally {
      end();
    }
  }

  /**
   * A failure outside a marked request, such as a picker's search: said, busy left as it is. Inside a reload nobody
   * asked for it leaves a refused save as `read` does.
   */
  fail(error: unknown): void {
    if (sessionLeft(error)) return;
    if (this.quietReads.quiet()) this.sayReadAfter(error);
    else this.sayRead(error);
  }

  /**
   * A write's refusal a screen caught itself, around a call it marks on its own: said as `write` says one, so a reload
   * nobody asked for leaves it on the screen.
   */
  refuse(error: unknown): void {
    if (sessionLeft(error)) return;
    this.say(this.shown(error, this.code), true);
    this.refusedOn.set(refusalsOn(error));
  }

  clearError(): void {
    this.say(null, false);
  }

  /** What was said belongs to the company it was said in, its refusals included. */
  forget(): void {
    this.clearError();
    this.refusedOn.set(NONE);
  }

  private async attempt<T>(
    call: () => Promise<T>,
    options: WriteOptions<E, T>,
  ): Promise<{ kept: true; answer: T } | { kept: false }> {
    const end = this.begin();
    this.say(null, false);
    this.refusedOn.set(NONE);
    try {
      let answer: T;
      try {
        answer = await call();
      } catch (error) {
        if (sessionLeft(error)) return { kept: false };
        this.say(this.shown(error, options.code ?? this.code), true);
        this.refusedOn.set(refusalsOn(error));
        options.failed?.(error);
        return { kept: false };
      }
      const reread = options.reread;
      if (reread !== undefined) await this.readAfter(() => reread(answer));
      return { kept: true, answer };
    } finally {
      end();
    }
  }

  /** Whether a save stands refused. Untracked: a read started from an effect must not make that effect hang on it. */
  private writeStandsRefused(): boolean {
    return untracked(this.writeRefusedSignal);
  }

  private reloadFailedAlready(): boolean {
    return this.failedInReload === this.quietReads.stretch();
  }

  /** The failure of a read that was on its way: said, unless a save was refused by now, which the person has to see. */
  private sayReadAfter(error: unknown): void {
    if (!this.writeStandsRefused()) this.sayRead(error);
  }

  /** A read's failure: a refused filter as itself, with no code; any other as the facade's code. */
  private sayRead(error: unknown): void {
    const refused = refusedFilterIn(error);
    if (refused !== null) this.say(null, false, refused);
    else this.say(this.shown(error, this.code), false);
    this.refusedOn.set(refused !== null ? NONE : refusalsOn(error));
    if (this.quietReads.quiet()) this.failedInReload = this.quietReads.stretch();
  }

  private say(
    error: E | null,
    fromWrite: boolean,
    filterRefused: false | RefusedFilter = false,
  ): void {
    this.failedInReload = null;
    this.errorSignal.set(error);
    this.writeRefusedSignal.set(fromWrite && error !== null);
    this.filterRefusedSignal.set(fromWrite ? false : filterRefused);
  }

  /** What the screen says of a failure: nothing when an interceptor already said it. */
  private shown(error: unknown, code: (error: unknown) => E | null): E | null {
    return saidAlready(error) ? null : code(error);
  }

  /** Counts one marked request; what it returns ends it, once. */
  private begin(): () => void {
    this.running++;
    this.busySignal.set(true);
    let ended = false;
    return () => {
      if (ended) return;
      ended = true;
      if (--this.running === 0) this.busySignal.set(false);
    };
  }
}

/** A facade's request state, made where it is injected: `private readonly state = requestState(codeOf);`. */
export function requestState<E>(code: (error: unknown) => E | null): RequestState<E> {
  const state = new RequestState(inject(QuietReads), code);
  // What a read or a save was refused for belongs to the company it was asked in, as the values it sits beside do.
  inject(SessionData).keep(() => state.forget(), 'company', inject(DestroyRef));
  return state;
}

/**
 * Which of several requests of one kind is the latest: typing sends one search per pause and they need not come back
 * in order, so an earlier one answering late must not put back what the words no longer find.
 */
export class LatestRequest {
  private latest = 0;

  /** A new request; what it returns says whether it is still the latest. */
  next(): () => boolean {
    const mine = ++this.latest;
    return () => mine === this.latest;
  }

  /**
   * Asks, and shows the answer only while no later request of the kind began: false when one did, and a failure it
   * overtook is dropped with it, or an old search timing out would be said over the rows of the new one.
   */
  async take<T>(ask: () => Promise<T>, show: (answer: T) => void): Promise<boolean> {
    const current = this.next();
    let answer: T;
    try {
      answer = await ask();
    } catch (error) {
      if (!current()) return false;
      throw error;
    }
    if (!current()) return false;
    show(answer);
    return true;
  }
}
