// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatRadioModule } from '@angular/material/radio';
import { TranslatePipe } from '@ngx-translate/core';
import { type DialogSubject, DialogSubjectLine } from './dialog-subject';
import type { ReadFailure } from '../errors/unknown-refusal';
import { failureOf } from '../errors/unknown-refusal-api';
import { ReadFailed } from '../feedback/read-failed';
import { PickField, type PickOption } from '../form/pick-field';
import { AmountPipe } from '../i18n/format-pipes';

/** A document goods can be added to while it is a draft. */
export type AddToKind = 'invoice' | 'quote' | 'delivery_note' | 'purchase_order';

/** Whom a kind of document is written for, by whom its drafts are found. */
export type AddToParty = 'customer' | 'vendor';

/** An open draft as the picker names it. */
export interface AddToDraft {
  readonly id: string;
  /** Whom the draft is written for: its customer, or its vendor on an order to a vendor. */
  readonly customerName: string | null;
  readonly customerReference: string | null;
  /** Null on a draft that comes to no total yet, such as an order a line of which has no price. */
  readonly total: string | null;
  readonly lineCount: number;
}

/** A page of open drafts, and how many there are in all. */
export interface AddToDrafts {
  readonly rows: readonly AddToDraft[];
  readonly total: number;
}

/**
 * A kind of document the person may add to: whom it is written for, how its open drafts are read, one party's or every
 * party's, and how the parties it may be written for are found.
 */
export interface AddToTarget {
  readonly kind: AddToKind;
  readonly party: AddToParty;
  readonly drafts: (partyId: string | null, page: number) => Promise<AddToDrafts>;
  readonly customers: (words: string) => Promise<readonly PickOption[]>;
}

export interface AddToData {
  /** The document whose lines are added, or none for products, which the question counts. */
  readonly subject: DialogSubject;
  /** The question asked, a text key given the count. */
  readonly title: string;
  /** A text key saying more under the question, or null. */
  readonly help: string | null;
  /** The kinds offered, in the order shown: only those the person may write, in modules switched on. */
  readonly targets: readonly AddToTarget[];
  /** How many things are being added. */
  readonly count: number;
  /**
   * The customer the screen already knows, whose drafts alone are offered of a kind written for customers; null lets
   * the person pick one. It never binds an order to a vendor.
   */
  readonly customerId: string | null;
  /** The decimals of the company's currency. */
  readonly scale: number | null;
}

/** Where the goods go: a new draft of that kind, or one of its open drafts. */
export interface AddToChoice {
  readonly kind: AddToKind;
  readonly draftId: string | null;
}

/**
 * « Ajouter à… »: asks which document the goods go on, a new draft or an open one of the kind chosen, never an issued
 * document, which only a credit note corrects. It closes on the choice, or on `null` when nothing was chosen; the
 * document's own editor then shows the goods on its lines, unsaved.
 */
@Component({
  selector: 'app-add-to-dialog',
  imports: [
    DialogSubjectLine,
    AmountPipe,
    FormsModule,
    MatButtonModule,
    MatDialogModule,
    MatRadioModule,
    PickField,
    ReadFailed,
    TranslatePipe,
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title data-testid="add-to-title">
      {{ data.title | translate: { count: data.count } }}
      <app-dialog-subject [of]="data.subject" />
    </h2>
    <mat-dialog-content>
      <div class="flex flex-col gap-4">
        @if (data.help) {
          <p class="m-0 text-sm text-on-surface-variant">{{ data.help | translate }}</p>
        }
        @if (data.targets.length > 1) {
          <mat-radio-group
            class="flex flex-wrap gap-x-4"
            [attr.aria-label]="'documents.add_to.kind' | translate"
            [ngModel]="kind()"
            (ngModelChange)="choose($event)"
          >
            @for (target of data.targets; track target.kind) {
              <mat-radio-button
                [value]="target.kind"
                [attr.data-testid]="'add-to-kind-' + target.kind"
              >
                {{ 'documents.add_to.kinds.' + target.kind | translate }}
              </mat-radio-button>
            }
          </mat-radio-group>
        }
        <button mat-flat-button type="button" (click)="close(null)" data-testid="add-to-new">
          {{ 'documents.add_to.new.' + kind() | translate }}
        </button>
        @if (!bound()) {
          <!-- A draft is found by its party: a draft's number is given at issue, so its party is all it has. -->
          <app-pick-field
            [label]="'documents.add_to.' + party() | translate"
            [testId]="'add-to-' + party()"
            [search]="customers"
            [value]="chosen()"
            [clearable]="true"
            [noneLabel]="'documents.add_to.every_' + party() | translate"
            [noneFoundLabel]="'documents.add_to.no_' + party() | translate"
            (picked)="pick($event)"
          />
        }
        @if (unreadable()) {
          <app-read-failed
            testId="add-to-unreadable"
            [failure]="unreadable()"
            retryTestId="add-to-retry"
            (retry)="again()"
          >
            {{ 'documents.add_to.unreadable' | translate }}
          </app-read-failed>
        }
        @if (drafts(); as drafts) {
          @if (drafts.length === 0) {
            <p class="m-0 text-on-surface-variant" data-testid="add-to-none">
              {{ 'documents.add_to.none' | translate }}
            </p>
          } @else {
            <ul class="m-0 flex list-none flex-col gap-2 p-0" data-testid="add-to-list">
              @for (draft of drafts; track draft.id) {
                <li>
                  <button
                    mat-stroked-button
                    type="button"
                    class="w-full"
                    (click)="close(draft.id)"
                    [attr.data-testid]="'add-to-draft-' + draft.id"
                  >
                    <!-- One party's drafts need not name it on every row. -->
                    {{
                      (customerId() === null
                        ? 'documents.add_to.draft_of'
                        : 'documents.add_to.draft') + (draft.total === null ? '_bare' : '')
                        | translate
                          : {
                              customer: draft.customerName ?? '',
                              lines:
                                ('documents.add_to.lines' | translate: { count: draft.lineCount }),
                              total: (draft.total | amount: data.scale),
                            }
                    }}
                    @if (draft.customerReference) {
                      · <bdi>{{ draft.customerReference }}</bdi>
                    }
                  </button>
                </li>
              }
            </ul>
            @if (drafts.length < total()) {
              <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                <span class="text-sm text-on-surface-variant" data-testid="add-to-shown">
                  {{
                    'list.paginator.range'
                      | translate: { start: 1, end: drafts.length, total: total() }
                  }}
                </span>
                <button
                  mat-button
                  type="button"
                  [disabled]="readingMore()"
                  (click)="more()"
                  data-testid="add-to-more"
                >
                  {{ 'documents.add_to.more' | translate }}
                </button>
              </div>
            }
          }
        }
      </div>
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="ref.close(null)" data-testid="add-to-close">
        {{ 'documents.add_to.close' | translate }}
      </button>
    </mat-dialog-actions>
  `,
})
export class AddToDialog {
  protected readonly ref = inject<MatDialogRef<AddToDialog, AddToChoice | null>>(MatDialogRef);
  protected readonly data = inject<AddToData>(MAT_DIALOG_DATA);

  protected readonly kind = signal<AddToKind>(this.data.targets[0]!.kind);
  protected readonly party = computed<AddToParty>(() => this.target()?.party ?? 'customer');
  /** The screen's customer binds a kind written for customers: there is nobody to pick then. */
  protected readonly bound = computed(
    () => this.data.customerId !== null && this.party() === 'customer',
  );
  /** Whose drafts are read: the screen's customer, the one picked, or null for everybody's. */
  protected readonly customerId = signal<string | null>(this.boundId(this.data.targets[0]!.party));
  /** The party picked in the field, which it shows. */
  protected readonly chosen = signal<PickOption | null>(null);
  /** The open drafts read for the kind and customer shown; null while they are read. */
  protected readonly drafts = signal<readonly AddToDraft[] | null>(null);
  /** How many open drafts there are, of which `drafts` holds the pages read. */
  protected readonly total = signal(0);
  private page = 1;
  protected readonly readingMore = signal(false);
  protected readonly unreadable = signal<ReadFailure | null>(null);
  /** Only the last reading is shown: a choice changed quickly must not show an older answer over a newer one. */
  private reading = 0;

  constructor() {
    void this.read();
  }

  protected choose(kind: AddToKind): void {
    const before = this.party();
    this.kind.set(kind);
    // A customer picked names no vendor, nor the reverse: another party starts from everybody's drafts again.
    if (this.party() !== before) {
      this.chosen.set(null);
      this.customerId.set(this.boundId(this.party()));
    }
    void this.read();
  }

  /** The customers of the kind shown, the one choosing which drafts are offered. */
  protected readonly customers = (words: string): Promise<readonly PickOption[]> =>
    this.target()?.customers(words) ?? Promise.resolve([]);

  protected pick(customer: PickOption | null): void {
    this.chosen.set(customer);
    this.customerId.set(customer?.id ?? null);
    void this.read();
  }

  protected close(draftId: string | null): void {
    this.ref.close({ kind: this.kind(), draftId });
  }

  /** The next page of drafts under the ones shown. */
  protected async more(): Promise<void> {
    if (this.readingMore()) return;
    this.readingMore.set(true);
    await this.readPage(this.page + 1, this.reading);
  }

  /** The page that could not be read: the first, or the next one, those already listed staying. */
  protected again(): Promise<void> {
    return this.drafts() === null ? this.read() : this.more();
  }

  private read(): Promise<void> {
    this.drafts.set(null);
    return this.readPage(1, ++this.reading);
  }

  private async readPage(page: number, reading: number): Promise<void> {
    this.unreadable.set(null);
    try {
      const found = (await this.target()?.drafts(this.customerId(), page)) ?? {
        rows: [],
        total: 0,
      };
      if (reading !== this.reading) return;
      const shown = this.drafts() ?? [];
      // A draft made or issued meanwhile moves the pages: one already shown is not listed twice.
      const added = found.rows.filter((row) => !shown.some((each) => each.id === row.id));
      this.drafts.set([...shown, ...added]);
      // An empty page is the last one, whatever the count says.
      this.total.set(found.rows.length === 0 ? shown.length : found.total);
      this.page = page;
    } catch (error) {
      if (reading === this.reading) this.unreadable.set(failureOf(error));
    } finally {
      if (reading === this.reading) this.readingMore.set(false);
    }
  }

  private target(): AddToTarget | undefined {
    return this.data.targets.find((each) => each.kind === this.kind());
  }

  private boundId(party: AddToParty): string | null {
    return party === 'customer' ? this.data.customerId : null;
  }
}
