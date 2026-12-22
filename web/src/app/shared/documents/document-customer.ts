// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  computed,
  effect,
  inject,
  linkedSignal,
  type Signal,
  signal,
  untracked,
} from '@angular/core';
import type { LivePart } from '../form/live-record';
import { UnsavedChanges } from '../form/unsaved-changes';
import { followPickedNames, type PickedRecord } from '../realtime/picked-names';

export interface DocumentCustomerOptions<C> {
  /** The kind a change of such a customer is said as, whose new name the picker then shows. */
  readonly kind: string;
  /** The document on the page, by its id and its state; null until it is read. */
  readonly of: () => string | null;
  /** The customer the saved document names; null for a document nobody saved yet. */
  readonly saved: () => string | null;
  /** The rows of these ids, or null when they could not be read. */
  readonly read: (ids: readonly string[]) => Promise<readonly C[] | null>;
  /**
   * The customer the document names is on screen, after the document was read; `another` when it is not the one shown
   * before.
   */
  readonly shown?: (another: boolean) => void;
}

/**
 * Who a document is for: a picker beside the form and no field of it, so what the form does for its fields is done
 * here. The document names its customer by id, whose row is read for the picker and for what the customer changes (its
 * regime, its discount). A customer picked and not saved yet stays through every reading of the same document, counts
 * as unsaved, and is a part of the live record (`part`): another person's choice comes in only where nobody chose here.
 * Call it in the page's injection context.
 */
export class DocumentCustomer<C extends PickedRecord> {
  /** The id the document names on the screen, saved or picked; '' for nobody. */
  private readonly named = linkedSignal<string | null, string>({
    source: () => this.options.of(),
    computation: () => untracked(() => this.options.saved() ?? ''),
  });
  private readonly rowSignal = signal<C | null>(null);
  private readonly unreadSignal = signal(false);
  private readonly known = new Map<string, C>();
  private underWay: Promise<void> | null = null;

  /** The row of the customer named; null for nobody, or until it is read. */
  readonly row = this.rowSignal.asReadonly();
  /** Whether the customer named could not be read, which the page says with a way to read it again. */
  readonly unread = this.unreadSignal.asReadonly();
  /** Whether that row is the one of the customer named: what depends on it waits for it. */
  readonly ready = computed(() => (this.rowSignal()?.id ?? '') === this.named());
  /** One when somebody else than the saved customer is named, nobody included. */
  readonly changes: Signal<number> = computed(() =>
    this.options.of() !== null && this.named() !== (this.options.saved() ?? '') ? 1 : 0,
  );
  readonly part: LivePart = {
    field: 'customerId',
    saved: () => this.options.saved(),
    shown: () => this.named(),
    take: () => this.takeSaved(),
  };

  constructor(private readonly options: DocumentCustomerOptions<C>) {
    inject(UnsavedChanges).declare(this.changes);
    followPickedNames({
      kind: options.kind,
      picked: this.rowSignal,
      known: this.known,
      saved: options.saved,
      read: options.read,
    });
    // Each reading of the document tries again a customer that could not be read.
    effect(() => {
      const named = this.named();
      if (this.options.of() === null || this.options.saved() === null || named === '') return;
      untracked(() => this.readNamed(named));
    });
  }

  /**
   * The read of the customer named while it is under way, which lands after the document: a save pressed meanwhile waits
   * for it, or it is refused as naming nobody. Null once read, so that nothing waits a turn for no reason.
   */
  reading(): Promise<void> | null {
    return this.underWay;
  }

  /** Rows a picker answered, so what is chosen is found again from its id. */
  know(rows: readonly C[]): void {
    for (const row of rows) this.known.set(row.id, row);
  }

  /** The customer a person picked by id, or nobody; answers its row. */
  choose(id: string | null): C | null {
    const row = id === null ? null : (this.known.get(id) ?? null);
    this.rowSignal.set(row);
    this.named.set(row?.id ?? '');
    // Picked by the person: the one the page could not read no longer matters.
    if (row !== null) this.unreadSignal.set(false);
    return row;
  }

  /** Back to the customer the saved document names, nobody on a new one. */
  takeSaved(): void {
    const saved = this.options.saved() ?? '';
    this.named.set(saved);
    const known = this.known.get(saved);
    if (saved === '' || known !== undefined) this.rowSignal.set(known ?? null);
  }

  /** « Relire », once the customer named could not be read. */
  readAgain(): void {
    if (this.named() !== '') this.readNamed(this.named());
  }

  private readNamed(id: string): void {
    const read = (async () => {
      const another = this.rowSignal()?.id !== id;
      if (another) {
        const known = this.known.get(id);
        // The row shown is another customer's: nobody is named until this one is read.
        if (known === undefined) this.rowSignal.set(null);
        const found = known ? [known] : await this.options.read([id]);
        // Somebody else was named while it was read.
        if (this.named() !== id) return;
        this.unreadSignal.set(found === null);
        if (found === null) return;
        this.know(found);
        this.rowSignal.set(found[0] ?? null);
      }
      this.options.shown?.(another);
    })();
    this.underWay = read;
    const done = (): void => {
      if (this.underWay === read) this.underWay = null;
    };
    void read.then(done, done);
  }
}

/** What a document's lines look at when the customer on screen may have changed. */
export interface CustomerOnScreen {
  /** The customer whose row is read; null for nobody, or while it is being read. */
  readonly id: string | null;
  /** The customer the saved document names. */
  readonly savedId: string | null;
  /** The lines on screen, one array for each document drawn. */
  readonly lines: unknown;
  readonly readOnly: boolean;
}

/**
 * Tells a customer a person named from one that was read. The saved customer's row arrives after the document, so it
 * looks like a change though nobody chose anything: a regime set since the document was written would then take off the
 * taxes it charges, on an issued document and on a credit note giving those taxes back. `another` says the row on
 * screen changed, which the prices follow; `named` that a person named that customer, which the taxes follow.
 */
export class CustomerNamed {
  private id: string | null | undefined;
  private drawn: unknown;
  private left = false;

  read(now: CustomerOnScreen): { readonly another: boolean; readonly named: boolean } {
    const another = this.id !== undefined && this.id !== now.id;
    if (this.drawn !== now.lines) this.left = false;
    else if (another && now.id !== null && now.id !== now.savedId) this.left = true;
    this.drawn = now.lines;
    this.id = now.id;
    // Back on the saved customer after another one was named is a choice too: the other's regime took its taxes off.
    const named =
      another && !now.readOnly && now.id !== null && (now.id !== now.savedId || this.left);
    return { another, named };
  }
}
