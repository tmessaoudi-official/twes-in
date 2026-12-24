// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatRadioModule } from '@angular/material/radio';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { DurationPipe, DurationWords } from '../i18n/duration-pipe';
import { FormatFacade } from '../i18n/format-facade';
import type { MergeCarry, RemovedItem, TableCount } from './record-removals-api';
import { tableCounts } from './record-tables';

/**
 * A record offered for a merge, with what names it that a merge moves to the record kept, by table, and what names it
 * and stays, for a subject whose records stay as aliases.
 */
export interface MergeCandidate extends RemovedItem {
  readonly moves: readonly TableCount[];
  readonly stays?: readonly TableCount[];
  /** What its module carries beyond the rows, a product's stock, said before the merge runs. */
  readonly carries?: readonly MergeCarry[];
}

/** What refuses the merge whichever record is kept, so it is said of the one kept too. */
const REFUSED_WHICHEVER_KEPT: ReadonlySet<string> = new Set(['cost_pending', 'main_contacts']);
/** What refuses the merge when its record is merged away, and only then. */
const REFUSED_WHEN_MERGED_AWAY: ReadonlySet<string> = new Set(['stock_unseen']);

export interface RecordMergeDialogData {
  /** The subject's table, which names the records in the title. */
  readonly subject: string;
  /** In the order they were ticked; the first is kept unless the person picks another. */
  readonly candidates: readonly MergeCandidate[];
  /** Whether the records carry defaults of their own, which move too unless the record kept sets them. */
  readonly settings: boolean;
  /** Whether a record merged away stays, switched off and pointing at the one kept, rather than going. */
  readonly aliased?: boolean;
}

/**
 * Asks which of the records ticked is kept, and says before anything runs what the merge does to each of the others
 * (a bulk change previews what it does): it goes, and what names it moves to the one kept. The dialog answers with the
 * record kept, or null to merge nothing; the merge itself is undone from its toast or « Récemment supprimés ».
 */
@Component({
  selector: 'app-record-merge-dialog',
  imports: [MatButtonModule, MatDialogModule, MatRadioModule, TranslatePipe, DurationPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title data-testid="record-merge-title">
      {{ 'records.merge.title' | translate: { what: what } }}
    </h2>
    <mat-dialog-content>
      <div class="flex flex-col gap-4">
        <!-- First, since nothing else here will happen until it is lifted; heard again when another pick changes it. -->
        <div aria-live="polite">
          @if (refusals(); as lines) {
            <div
              class="flex flex-col gap-1 rounded-card border border-error p-3"
              data-testid="record-merge-refused"
            >
              <p class="m-0 font-medium">{{ 'records.merge.refused' | translate }}</p>
              <ul class="m-0 flex list-none flex-col gap-1 p-0">
                @for (line of lines; track line.id) {
                  <!-- value-direction: a text in the screen's language, which reads in the screen's direction -->
                  <li>{{ line.text }}</li>
                }
              </ul>
              @if (mainContacts()) {
                <p class="m-0">{{ 'records.merge.main_contacts_lift' | translate }}</p>
              }
            </div>
          }
        </div>
        <mat-radio-group
          [value]="keptId()"
          (change)="keptId.set($event.value)"
          [attr.aria-label]="'records.merge.keep' | translate"
          class="flex flex-col"
          data-testid="record-merge-kept"
        >
          <span class="font-medium">{{ 'records.merge.keep' | translate }}</span>
          @for (candidate of data.candidates; track candidate.id) {
            <mat-radio-button
              [value]="candidate.id"
              [attr.data-testid]="'record-merge-keep-' + candidate.id"
            >
              <bdi>{{ candidate.label }}</bdi>
            </mat-radio-button>
          }
        </mat-radio-group>
        @if (refusals() === null) {
          <ul class="m-0 flex list-none flex-col gap-1 p-0" data-testid="record-merge-preview">
            @for (line of preview(); track line.id) {
              <!-- value-direction: a text in the screen's language, which reads in the screen's direction -->
              <li>{{ line.text }}</li>
            }
          </ul>
          @if (data.settings) {
            <p class="m-0">{{ 'records.merge.settings' | translate }}</p>
          }
          <p class="m-0 text-sm text-on-surface-variant">
            {{
              (data.aliased ? 'records.merge.undo_hint_alias' : 'records.merge.undo_hint')
                | translate: { duration: durations.recordsUndoableSeconds() | duration }
            }}
          </p>
        }
      </div>
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="ref.close(null)" data-testid="record-merge-cancel">
        {{ 'records.merge.cancel' | translate }}
      </button>
      <!-- A merge the preview already says is refused is not offered: it would only be refused once proved. -->
      @if (refusals() === null) {
        <button
          mat-flat-button
          type="button"
          (click)="ref.close(kept())"
          data-testid="record-merge-confirm"
        >
          {{ 'records.merge.confirm' | translate }}
        </button>
      }
    </mat-dialog-actions>
  `,
})
export class RecordMergeDialog {
  protected readonly ref =
    inject<MatDialogRef<RecordMergeDialog, RemovedItem | null>>(MatDialogRef);
  protected readonly data = inject<RecordMergeDialogData>(MAT_DIALOG_DATA);
  private readonly translate = inject(TranslateService);
  private readonly format = inject(FormatFacade);
  /** How long the merge can be taken back, the working company's window. */
  protected readonly durations = inject(DurationWords);

  protected readonly what: string = this.translate.instant(
    `records.recent.subjects.${this.data.subject}`,
    { count: this.data.candidates.length },
  );
  protected readonly keptId = signal(this.data.candidates[0].id);
  protected readonly kept = computed(() => {
    const kept = this.data.candidates.find((candidate) => candidate.id === this.keptId());
    return kept === undefined ? null : { id: kept.id, label: kept.label };
  });

  /** Why each record refuses this merge, in words, with the record kept as picked; null when none does. */
  protected readonly refusals = computed(() => {
    const lines = this.data.candidates.flatMap((candidate) => {
      const said = this.refusing(candidate).map((carry) => this.carried(candidate.label, carry));
      return said.length === 0 ? [] : [{ id: candidate.id, text: said.join(' ') }];
    });
    return lines.length === 0 ? null : lines;
  });

  /** Whether the refusal is the main contacts', which neither its line nor another pick says how to lift. */
  protected readonly mainContacts = computed(() =>
    this.data.candidates.some((candidate) =>
      this.refusing(candidate).some((carry) => carry.kind === 'main_contacts'),
    ),
  );

  private refusing(candidate: MergeCandidate): readonly MergeCarry[] {
    return (candidate.carries ?? []).filter(
      (carry) =>
        REFUSED_WHICHEVER_KEPT.has(carry.kind) ||
        (candidate.id !== this.keptId() && REFUSED_WHEN_MERGED_AWAY.has(carry.kind)),
    );
  }

  /** What happens to each record but the one kept, in words, with what its module carries beyond the rows. */
  protected readonly preview = computed(() =>
    this.data.candidates
      .filter((candidate) => candidate.id !== this.keptId())
      .map((candidate) => ({
        id: candidate.id,
        text: [
          this.said(candidate),
          ...(candidate.carries ?? []).map((carry) => this.carried(candidate.label, carry)),
        ].join(' '),
      })),
  );

  /**
   * One record's fate: it goes, or it stays switched off as an alias of the one kept; what names it moves; and, for an
   * alias, what names it stays as the books and the stock recorded it.
   */
  private said(candidate: MergeCandidate): string {
    const name = candidate.label;
    const moves = this.counted(candidate.moves);
    const [moved, still] = this.data.aliased ? ['alias', 'alias_empty'] : ['goes', 'goes_empty'];
    const fate =
      moves === null
        ? this.translate.instant(`records.merge.${still}`, { name })
        : this.translate.instant(`records.merge.${moved}`, { name, moves });
    const stays = this.data.aliased ? this.counted(candidate.stays ?? []) : null;
    return stays === null
      ? fate
      : `${fate} ${this.translate.instant('records.merge.alias_stays', { name, stays })}`;
  }

  /**
   * One thing a record carries, in words: a product's goods with their places and, to whoever reads costs, their worth;
   * or why the merge will be refused. A kind this screen has no words for is still said, as something more carried.
   */
  private carried(name: string, carry: MergeCarry): string {
    const quantity = carry.params['quantity'];
    const value = carry.params['value'];
    const figures =
      typeof quantity === 'string'
        ? {
            name,
            quantity: this.format.quantity(quantity),
            places: carry.params['places'] ?? 1,
          }
        : null;
    const say = (key: string, params: Record<string, string | number>): string =>
      this.translate.instant(`records.merge.carries.${key}`, params) as string;
    switch (carry.kind) {
      case 'stock':
        if (figures === null) return say('stock_held', { name });
        return typeof value === 'string'
          ? say('stock', { ...figures, value: this.format.amount(value, null) })
          : say('stock_units', figures);
      case 'stock_unseen':
        return figures === null ? say('stock_unseen_held', { name }) : say('stock_unseen', figures);
      case 'cost_pending':
        return say('cost_pending', { name });
      case 'main_contacts':
        return say('main_contacts', { name });
      default:
        return say('other', { name });
    }
  }

  /** « 2 produits et 1 sous-catégorie », or null when no table counts a row. */
  private counted(tables: readonly TableCount[]): string | null {
    const counted = tableCounts(tables);
    return counted.length === 0
      ? null
      : this.list(counted.map(({ key, count }) => this.translate.instant(key, { count })));
  }

  /** « a, b et c » as the screen's language joins a list. */
  private list(parts: readonly string[]): string {
    const language =
      this.translate.getCurrentLang() ?? this.translate.getFallbackLang() ?? undefined;
    return new Intl.ListFormat(language, { type: 'conjunction' }).format(parts);
  }
}
