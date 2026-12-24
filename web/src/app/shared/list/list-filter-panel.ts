// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  input,
  linkedSignal,
  output,
  signal,
} from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { TranslatePipe } from '@ngx-translate/core';
import { DayCalendarButton } from '../form/day-calendar-button';
import { DayInput } from '../form/day-input';
import { DecimalInput } from '../form/decimal-input';
import { PickField, type PickOption } from '../form/pick-field';
import { decimalSaid, type FieldError } from '../form/form-builder';
import { RefusedField } from '../form/refused-field';
import {
  AMOUNT_PATTERN,
  filterValues,
  invertedRange,
  joinValues,
  rangeKey,
  validRangeValue,
} from './list-filters';
import type {
  ListFilterValues,
  ListPickFilter,
  ListPickSource,
  ListRangeFilter,
} from './list-types';
import { typedText } from '../form/typed-text';
import { SaidOf } from '../form/refused/said-of';

/**
 * The « Filtres » panel of a list (docs/SPEC.md § 7, 2026-10-06): the pickers and the intervals that do not fit among
 * the quick facets. It only says what changed, as keys to patch in the list's query: the list owns the state, so the
 * chips, the address and the saved views all read the one place.
 */
@Component({
  selector: 'app-list-filter-panel',
  imports: [
    DayCalendarButton,
    DayInput,
    DecimalInput,
    FormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    PickField,
    RefusedField,
    TranslatePipe,
    SaidOf,
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div
      class="twes-list-filter-panel flex flex-wrap items-start gap-4"
      role="group"
      [attr.aria-label]="'list.filters' | translate"
      [attr.data-testid]="testId()"
    >
      @for (pick of picks(); track pick.id) {
        @if (sources()[pick.id]; as source) {
          @for (round of [rounds()[pick.id] ?? 0]; track round) {
            <!-- Beside an interval, whose legend stands above its fields, a picker keeps its label inside and so stood
                 a legend's height higher: it steps down by that height to share the fields' top. -->
            <app-pick-field
              class="w-full sm:w-72"
              [class.sm:pt-6]="ranges().length > 0"
              [label]="pick.label | translate"
              [testId]="testId() + '-' + pick.id"
              [search]="source.search"
              [explainNone]="source.explainNone ?? null"
              [value]="null"
              [hint]="'list.pick_hint' | translate"
              [noneFoundLabel]="'form.none_found' | translate"
              (picked)="add(pick, $event)"
            />
          }
        }
      }
      @for (range of ranges(); track range.id) {
        <!-- On a phone the two ends share the panel's width, as the fields above fill it; wider, each keeps its own. -->
        <fieldset #both class="flex w-full flex-wrap items-start gap-2 border-0 p-0 m-0 sm:w-auto">
          <legend class="text-sm text-on-surface-variant pb-1">
            {{ range.label | translate }}
          </legend>
          @for (end of ends(range); track end) {
            <!-- One field per kind: a suffix inside an @if beside the input is not projected, and the calendar
                 button fell under the label instead of closing the field. -->
            @if (range.kind === 'day') {
              <mat-form-field class="min-w-0 flex-1 sm:w-40 sm:flex-none" subscriptSizing="dynamic">
                <mat-label>{{ 'list.range.' + end | translate }}</mat-label>
                <input
                  matInput
                  appDay
                  #dayField="appDay"
                  type="text"
                  inputmode="numeric"
                  autocomplete="off"
                  [ngModel]="shown(range, end)"
                  (ngModelChange)="onRange(range, end, $event)"
                  [attr.data-testid]="testId() + '-' + range.id + '-' + end"
                />
                <app-day-calendar-button matSuffix [field]="dayField" />
                <mat-error [attr.data-testid]="testId() + '-' + range.id + '-' + end + '-error'">{{
                  'form.errors.date' | translate
                }}</mat-error>
              </mat-form-field>
            } @else {
              <mat-form-field class="min-w-0 flex-1 sm:w-40 sm:flex-none" subscriptSizing="dynamic">
                <mat-label>{{ 'list.range.' + end | translate }}</mat-label>
                <input
                  matInput
                  appDecimal
                  #amount="ngModel"
                  autocomplete="off"
                  [ngModel]="shown(range, end)"
                  (ngModelChange)="onRange(range, end, $event)"
                  [appRefused]="amount.touched === true && amountSaid(range, end) !== null"
                  [attr.data-testid]="testId() + '-' + range.id + '-' + end"
                />
                @if (amountSaid(range, end); as said) {
                  <mat-error
                    [attr.data-testid]="testId() + '-' + range.id + '-' + end + '-error'"
                    >{{ said.key | translate: said.params }}</mat-error
                  >
                }
              </mat-form-field>
            }
          }
          @if (inverted(range)) {
            <p
              [appRefusalOf]="both"
              class="basis-full text-sm text-error m-0"
              [attr.data-testid]="testId() + '-' + range.id + '-inverted'"
            >
              {{ 'list.range.inverted' | translate }}
            </p>
          }
        </fieldset>
      }
    </div>
  `,
})
export class ListFilterPanel {
  readonly ranges = input<readonly ListRangeFilter[]>([]);
  readonly picks = input<readonly ListPickFilter[]>([]);
  readonly sources = input<Readonly<Record<string, ListPickSource>>>({});
  readonly chosen = input.required<ListFilterValues>();
  /** Counts the times the list set its filters from elsewhere (a view, an address, « Effacer tout »), not from here. */
  readonly round = input(0);
  readonly testId = input('list-filter-panel');
  /** Keys to set, or null to clear, in the list's query. */
  readonly patch = output<Readonly<Record<string, string | null>>>();
  /** A record just picked, so the list can name it on its chip without asking again. */
  readonly named = output<PickOption>();

  /**
   * What is typed in an interval end that is not a day or an amount yet, which the list does not filter by; let go once
   * the filters are set from elsewhere, or the field would hide the value the list then filters by.
   */
  private readonly drafts = linkedSignal<number, Readonly<Record<string, string>>>({
    source: this.round,
    computation: () => ({}),
  });

  /** Each picker starts again from an empty box once it has taken a record: its round is what tells it so. */
  protected readonly rounds = signal<Readonly<Record<string, number>>>({});

  protected ends(range: ListRangeFilter): readonly ('from' | 'to' | 'min' | 'max')[] {
    return range.kind === 'day' ? ['from', 'to'] : ['min', 'max'];
  }

  protected key(range: ListRangeFilter, end: 'from' | 'to' | 'min' | 'max'): string {
    return rangeKey(range.id, end);
  }

  /**
   * What was typed is kept only once it is a day or an amount; until then the field shows it and the list ignores it,
   * an end it held before included, so the list never filters by a value the field no longer shows.
   */
  protected onRange(
    range: ListRangeFilter,
    end: 'from' | 'to' | 'min' | 'max',
    value: unknown,
  ): void {
    const key = this.key(range, end);
    const typed = typeof value === 'string' ? typedText(value) : '';
    const valid = typed !== '' && validRangeValue(range.kind, typed);
    this.drafts.update((drafts) => {
      const next = { ...drafts };
      if (valid || typed === '') delete next[key];
      else next[key] = typed;
      return next;
    });
    if (valid) this.patch.emit({ [key]: typed });
    else if (typed === '' || this.chosen()[key] !== undefined) this.patch.emit({ [key]: null });
  }

  /** Whether the interval's end comes before its start: the list leaves it out, and the panel says so. */
  protected inverted(range: ListRangeFilter): boolean {
    return invertedRange(this.chosen(), range);
  }

  /** What is wrong with an amount typed that the list does not filter by; null while there is none. */
  protected amountSaid(
    range: ListRangeFilter,
    end: 'from' | 'to' | 'min' | 'max',
  ): FieldError | null {
    const typed = this.drafts()[this.key(range, end)];
    if (typed === undefined) return null;
    return decimalSaid(typed, AMOUNT_PATTERN) ?? { key: 'form.errors.pattern' };
  }

  /** What an end's field shows: what is being typed, until it is a value, else the value the list filters by. */
  protected shown(range: ListRangeFilter, end: 'from' | 'to' | 'min' | 'max'): string {
    const key = this.key(range, end);
    return this.drafts()[key] ?? this.chosen()[key] ?? '';
  }

  protected add(pick: ListPickFilter, option: PickOption | null): void {
    if (option === null) return;
    const held = filterValues(this.chosen()[pick.id]);
    if (!held.includes(option.id)) this.patch.emit({ [pick.id]: joinValues([...held, option.id]) });
    this.named.emit(option);
    this.rounds.update((rounds) => ({ ...rounds, [pick.id]: (rounds[pick.id] ?? 0) + 1 }));
  }
}
