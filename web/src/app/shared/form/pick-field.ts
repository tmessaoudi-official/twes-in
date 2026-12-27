// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  computed,
  effect,
  inject,
  input,
  output,
  signal,
  viewChild,
} from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import {
  MatAutocompleteModule,
  MatAutocompleteTrigger,
  type MatAutocompleteSelectedEvent,
} from '@angular/material/autocomplete';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { debounceTime } from 'rxjs';
import { ScanGap } from '../scan/scan-gap';
import { ReadFailed } from '../feedback/read-failed';
import type { ExplainNone, NoneFound } from '../unoffered/unoffered-products';
import { RefusedField } from './refused-field';
import type { SaidUnder } from './refused/said-of';
import { typedText } from './typed-text';
import { TYPING_PAUSE } from '../time/typing-pause';

/** One thing a person may pick: what they type to find it, and what they read to recognise it. */
export interface PickOption {
  id: string;
  /** A customer's number, a product's reference — the short thing people actually type. */
  code: string;
  name: string;
  /**
   * A picture to recognise it by, drawn beside its words: an address, or null for a row that could have one and has
   * none. Left out where the rows never carry one, so nothing is drawn.
   */
  picture?: string | null;
}

/**
 * What a picker asks for the words typed: the rows that match, none where nothing does, null where no answer came, so a
 * lost connection never reads as « no such customer ».
 */
export type PickSearch = (words: string) => Promise<readonly PickOption[] | null>;

/** A pick as its field, its chip and its filter say it: its code and name, or its name alone where it carries no code. */
export function pickText(pick: Pick<PickOption, 'code' | 'name'>): string {
  return pick.code === '' ? pick.name : `${pick.code} · ${pick.name}`;
}

/**
 * A field that asks the API for the few things a person means, instead of being handed every one of them
 * (docs/SPEC.md § 7, 2026-09-17, ruling 3: a 300 ms pause, 20 results).
 *
 * It owns no catalogue and no list: the page passes a `search` function, and what comes back is what is offered. What
 * it emits is the option itself, so the page can carry whatever else it knows about that row — a product's price, a
 * customer's regime — without this field knowing any of it.
 *
 * A record that was picked before is shown from `value`, which the page reads off the document rather than looking it
 * up: an invoice carries its customer's name and each line its product's, which is what lets this field exist at all.
 */
@Component({
  selector: 'app-pick-field',
  imports: [
    ReactiveFormsModule,
    MatFormFieldModule,
    MatInputModule,
    MatAutocompleteModule,
    RefusedField,
    RouterLink,
    TranslatePipe,
    ReadFailed,
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <!-- length-said: words searched for; what is kept is the choice -->
    <mat-form-field class="w-full">
      @if (labelInside()) {
        <!-- value-direction: a text in the screen's language, which reads in the screen's direction -->
        <mat-label>{{ label() }}</mat-label>
      }
      <!-- The id below is matInput's own input, as every other field of a descriptor form binds it: an
           attribute binding is overwritten by matInput's host binding, which leaves the form's label
           pointing at nothing. Material falls back to its own generated id when this is empty. -->
      <input
        #box
        matInput
        [formControl]="typed"
        [matAutocomplete]="list"
        [appRefused]="refused()"
        [id]="inputId()"
        [attr.data-testid]="testId()"
        [aria-describedby]="saidBy().join(' ')"
        autocomplete="off"
        (input)="clocked($event)"
        (keydown.enter)="resolve($event)"
        (focus)="entered()"
        (blur)="left()"
      />
      @if (hint() !== '') {
        <!-- value-direction: a text in the screen's language, which reads in the screen's direction -->
        <mat-hint [id]="testId() + '-hint'">{{ hint() }}</mat-hint>
      }
      <!--
        The first row is held ready so that Enter takes it — which is how a scanner, which presses Enter itself,
        can pick anything at all. That is also why "none of them" is written LAST and hidden mid-burst: offered
        first, it would be the row held ready, and every Enter would empty the field instead of filling it.
      -->
      <mat-autocomplete
        #list="matAutocomplete"
        [displayWith]="shown"
        [autoActiveFirstOption]="true"
        (optionSelected)="take($event)"
        (closed)="restoreIfLeft()"
        [attr.data-testid]="testId() + '-options'"
      >
        @for (option of offered(); track option.id) {
          <mat-option [value]="option" [attr.data-testid]="testId() + '-option-' + option.id">
            @if (option.picture !== undefined) {
              <!-- The words name the row; the picture only helps tell rows apart, so it says nothing more. -->
              <span
                class="me-2 inline-flex size-8 shrink-0 overflow-hidden rounded-sm bg-surface-container align-middle"
              >
                @if (option.picture) {
                  <img
                    class="size-full object-cover"
                    [src]="option.picture"
                    alt=""
                    width="32"
                    height="32"
                    loading="lazy"
                  />
                } @else {
                  <span [attr.data-testid]="testId() + '-picture-none'"></span>
                }
              </span>
            }
            @if (option.code !== '') {
              <bdi>{{ option.code }}</bdi> ·
            }
            <bdi>{{ option.name }}</bdi>
          </mat-option>
        }
        @if (clearable() && !scanning()) {
          <mat-option [value]="null" [attr.data-testid]="testId() + '-none'"
            ><bdi>{{ noneLabel() }}</bdi></mat-option
          >
        }
        @if (unanswered()) {
          <!-- value-direction: a sentence in the screen's language, which reads in the screen's direction -->
          <mat-option disabled [attr.data-testid]="testId() + '-option-unanswered'"
            ><span class="whitespace-normal">{{
              'form.search_unanswered' | translate
            }}</span></mat-option
          >
        } @else if (asked() && offered().length === 0) {
          <mat-option disabled [attr.data-testid]="testId() + '-none-found'">
            @if (noneFound(); as why) {
              <!-- value-direction: sentences in the screen's language, which read in the screen's direction -->
              <span class="whitespace-normal">{{ why.sentences.join(' ') }}</span>
            } @else {
              <bdi>{{ noneFoundLabel() }}</bdi>
            }
          </mat-option>
        }
      </mat-autocomplete>
    </mat-form-field>
    <!-- Said under the field too, where « Réessayer » can be reached; never before the person came to it. -->
    @if (unanswered() && visited()) {
      <app-read-failed
        class="mb-2"
        [testId]="testId() + '-unanswered'"
        [retryTestId]="testId() + '-search-again'"
        (retry)="retry()"
        >{{ 'form.search_unanswered' | translate }}</app-read-failed
      >
    }
    <!-- Under the field, where Tab reaches it: a row of the list cannot take the focus while the box keeps it. -->
    @if (noneFound()?.link; as link) {
      <!-- value-direction: a text in the screen's language, which reads in the screen's direction -->
      <a
        class="mb-2 block text-sm text-accent-text underline"
        [routerLink]="link.path"
        [queryParams]="link.query"
        [attr.data-testid]="testId() + '-unoffered-link'"
        >{{ link.label }}</a
      >
    }
  `,
})
export class PickField implements SaidUnder {
  readonly label = input.required<string>();
  readonly testId = input.required<string>();
  /** What the API answers for these words. It is asked once the typing stops, never on every keystroke. */
  readonly search = input.required<PickSearch>();
  /** What is picked now, as the record itself says it; null for a field nothing has been picked in. */
  readonly value = input<PickOption | null>(null);
  /**
   * The pick as the box follows it: the same row handed over again as a new object — a document line builds it from
   * its controls on every check — is the same pick, and must not put its words back over what the person is typing.
   */
  private readonly pick = computed(() => this.value(), {
    equal: (a, b) =>
      a === b ||
      (a !== null && b !== null && a.id === b.id && a.code === b.code && a.name === b.name),
  });
  readonly disabled = input(false);
  /**
   * Whether a sentence under the field says the pick is refused or missing: it holds no form control its box could read
   * that from, so the page that says the sentence says it here too.
   */
  readonly refused = input(false);
  /** The sentences the page draws under the box; Material adds the hint's, drawn inside it. */
  readonly saidBy = signal<readonly string[]>([]);
  /** Whether "none of them" is an answer: a line may name no product, a document must name a customer. */
  readonly clearable = input(false);
  readonly noneLabel = input('—');
  readonly noneFoundLabel = input('—');
  /**
   * Asked once an answer comes back empty for words typed, to say why rather than that nothing exists: a product
   * selector says the products switched off that the words match (`UnofferedProducts`). Left out, the field says
   * `noneFoundLabel` alone.
   */
  readonly explainNone = input<ExplainNone | null>(null);
  /** A line under the box saying what to type; left out, the input describes nothing, which is what axe asks. */
  readonly hint = input('');
  /**
   * Whether this field draws its own label inside the box. A picker standing alone does; one inside a descriptor
   * form does not, because that form already writes every field's label above its box, with "· optional" beside it.
   */
  readonly labelInside = input(true);
  /** The id the surrounding form's `<label for>` points at, when the label lives outside. */
  readonly inputId = input('');
  /** Whether the box empties once a row is taken, ready for the next: a field holding several records adds each. */
  readonly clearsAfterPick = input(false);
  /**
   * The page's own reader of scans, where the page reads them itself (a stock movement fills its product, lot, use-by
   * and location from one label): a scan typed into this box is handed to it whole, as one typed with no field focused
   * is, and the box keeps its words. Searching the code instead would take the product and drop the rest of the label.
   */
  readonly readsScan = input<((code: string) => void) | null>(null);

  readonly picked = output<PickOption | null>();
  /**
   * What a scanner read, emitted after `picked` when a scan took its one match: the screen can then ask what the code
   * counts — a pack enters twelve — which the row itself does not say.
   */
  readonly scanned = output<string>();

  private readonly box = viewChild.required<ElementRef<HTMLInputElement>>('box');
  private readonly trigger = viewChild.required(MatAutocompleteTrigger);

  protected readonly typed = new FormControl<string | PickOption>('', { nonNullable: true });
  protected readonly offered = signal<readonly PickOption[]>([]);
  /** Whether an answer has come back for what is typed, so "nothing found" is never shown before asking. */
  protected readonly asked = signal(false);
  /** Whether the last question got no answer, which must not read as an answer that nothing matches. */
  protected readonly unanswered = signal(false);
  /** Whether the person came to the field: a page opened with no connection says so itself, not once per picker. */
  protected readonly visited = signal(false);
  /** Moved to ask the same words again. */
  private readonly asksAgain = signal(0);
  /** Why the last answer was empty, when the screen could tell; null otherwise or once something is offered. */
  protected readonly noneFound = signal<NoneFound | null>(null);
  /** Whether the characters are arriving too fast for a hand — see `clocked` below. */
  protected readonly scanning = signal(false);
  private readonly scanGap = inject(ScanGap);
  private lastKeyAt = Number.NEGATIVE_INFINITY;
  /** Counts the questions asked; an answer to any but the latest is dropped. */
  private asking = 0;
  /**
   * Counts what a person or a scanner entered: a key, a row taken. A scan's answer is dropped once it moved, however
   * many questions the pause asked meanwhile for the very words scanned.
   */
  private entries = 0;

  private readonly words = toSignal(
    this.typed.valueChanges.pipe(
      debounceTime(inject(TYPING_PAUSE)),
      takeUntilDestroyed(inject(DestroyRef)),
    ),
    { initialValue: '' as string | PickOption },
  );
  private readonly wanted = computed(() => {
    const value = this.words();
    return typeof value === 'string' ? typedText(value) : '';
  });

  constructor() {
    // What the record says goes into the box, without asking the API: the document already carries the words.
    effect(() => {
      const value = this.pick();
      this.typed.setValue(value ?? '', { emitEvent: false });
    });
    effect(() => {
      if (this.disabled()) {
        this.typed.disable({ emitEvent: false });
      } else {
        this.typed.enable({ emitEvent: false });
      }
    });

    effect(async () => {
      const words = this.wanted();
      const search = this.search();
      this.asksAgain();
      const turn = ++this.asking;
      this.asked.set(false);
      this.unanswered.set(false);
      this.noneFound.set(null);
      const found = await this.answerOf(search, words);
      // A later keystroke may have asked again while this one was answering; its answer wins.
      if (turn !== this.asking) return;
      this.show(found);
      await this.explain(found, words, turn);
    });
  }

  /** What the search answers; null when it got no answer, whether its page says so or let the failure through. */
  private async answerOf(search: PickSearch, words: string): Promise<readonly PickOption[] | null> {
    try {
      return await search(words);
    } catch {
      // failure-kept: the field says the search got no answer, and offers to ask again.
      return null;
    }
  }

  private show(found: readonly PickOption[] | null): void {
    this.offered.set(found ?? []);
    this.asked.set(true);
    this.unanswered.set(found === null);
  }

  private askAgain(): void {
    this.asksAgain.update((times) => times + 1);
  }

  /** « Réessayer »: the same words again, back in the box, whose list shows what comes. */
  protected retry(): void {
    this.askAgain();
    this.box().nativeElement.focus();
  }

  /** Coming to a field whose question got no answer asks it again: the connection is often back by then. */
  protected entered(): void {
    this.visited.set(true);
    if (this.unanswered()) this.askAgain();
  }

  /**
   * Notes how fast the characters arrive. A hand leaves tens of milliseconds between two; a wedge leaves one or
   * two, so the pause the field waits for never elapses and, left alone, nothing is ever asked.
   *
   * Recognising a burst also CLEARS what was on offer: the rows below belong to what was typed before, and Enter
   * is about to arrive. With the list empty and "none of them" hidden, there is no row held ready for it, so the
   * answer comes from `resolve` below and never from a leftover.
   */
  protected clocked(event: Event): void {
    this.entries += 1;
    // When the key was typed, not when this ran: a page busy for a moment delivers a scanner's keys late and together,
    // and reading the clock here would split one burst into two at that moment.
    const now = event.timeStamp;
    const gap = now - this.lastKeyAt;
    this.lastKeyAt = now;
    this.scanning.set(gap < this.scanGap.gap());
    if (this.scanning()) {
      // A question still out was asked before the scan — on focus, on no words — and its rows must not come back
      // mid-burst with the first one held ready for the scanner's Enter.
      this.asking += 1;
      this.offered.set([]);
      this.asked.set(false);
      this.unanswered.set(false);
      this.noneFound.set(null);
    }
  }

  /**
   * The Enter a scanner presses itself. It is held back from the form around the field — which would read it as
   * "save this document" — and answered here: one match is taken without asking, several are offered as a
   * question, none leaves the code on screen to be dealt with. The words read are left selected, so the next scan
   * takes their place instead of being written after them.
   *
   * A person's Enter is left untouched: the list has a row held ready and Material takes it, as anywhere else.
   */
  protected async resolve(event: Event): Promise<void> {
    if (!this.scanning()) return;
    const typed = this.typed.value;
    const words = typeof typed === 'string' ? typedText(typed) : '';
    if (words === '') return;

    event.preventDefault();
    this.scanning.set(false);
    const reads = this.readsScan();
    if (reads !== null) {
      this.asking += 1;
      this.typed.setValue(this.pick() ?? '', { emitEvent: false });
      reads(words);
      return;
    }
    const entry = this.entries;
    this.asking += 1;
    this.noneFound.set(null);
    this.unanswered.set(false);
    this.visited.set(true);
    this.box().nativeElement.select();
    const found = await this.answerOf(this.search(), words);
    if (entry !== this.entries) return;
    // The pause's own question for these words, still out, has nothing to add.
    const turn = ++this.asking;
    this.show(found);
    void this.explain(found, words, turn);
    if (found?.length === 1) {
      this.typed.setValue(this.clearsAfterPick() ? '' : found[0], { emitEvent: false });
      this.picked.emit(found[0]);
      this.scanned.emit(words);
      // Material writes the row's words into the box a microtask later, which would let the selection go.
      await Promise.resolve();
      if (entry === this.entries && document.activeElement === this.box().nativeElement)
        this.box().nativeElement.select();
    }
  }

  /** Asks the screen why words typed found nothing; an answer for words since replaced is dropped, as a search's is. */
  private async explain(
    found: readonly PickOption[] | null,
    words: string,
    turn: number,
  ): Promise<void> {
    const explainNone = this.explainNone();
    if (found === null || found.length > 0 || words === '' || explainNone === null) return;
    const why = await explainNone(words);
    if (turn === this.asking) this.noneFound.set(why);
  }

  /**
   * Leaving a field that holds a pick without choosing puts the pick's own words back (docs/SPEC.md § 7, 2026-09-24,
   * overnight row 6):
   * the box never reads one thing while the record holds another. While the list is open the leaving may be a click
   * on one of its rows, which takes focus before the row is taken, so the words wait for the list to close.
   */
  protected left(): void {
    this.scanning.set(false);
    if (!this.trigger().panelOpen) this.restore();
  }

  /** The list closed: if the person has left the box by then and chose nothing, its words go back. */
  protected restoreIfLeft(): void {
    if (document.activeElement !== this.box().nativeElement) this.restore();
  }

  /**
   * Words typed where nothing is picked stay: there is nothing to put back, and they may be a code left to deal with.
   * Putting the words back also asks the API afresh with no words, so the list opens on the first few next time
   * rather than on what was abandoned.
   */
  private restore(): void {
    const pick = this.pick();
    if (pick === null || typeof this.typed.value !== 'string') return;
    this.typed.setValue(pick);
  }

  /** What the box reads once something is picked: the same two words the list showed. */
  protected readonly shown = (value: string | PickOption | null): string =>
    value === null || typeof value === 'string' ? (value ?? '') : pickText(value);

  protected take(event: MatAutocompleteSelectedEvent): void {
    const option = event.option.value as PickOption | null;
    this.entries += 1;
    this.picked.emit(option);
    if (this.clearsAfterPick()) this.typed.setValue('');
  }
}
