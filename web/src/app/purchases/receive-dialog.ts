// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  afterNextRender,
  ChangeDetectionStrategy,
  Component,
  computed,
  ElementRef,
  inject,
  Injector,
  signal,
} from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { locationLabels } from '../inventory/inventory-forms';
import { LOT_CODE_LENGTH } from '../products/products-types';
import { type DialogSubject, DialogSubjectLine } from '../shared/documents/dialog-subject';
import { DayCalendarButton } from '../shared/form/day-calendar-button';
import { DayInput } from '../shared/form/day-input';
import { DecimalInput } from '../shared/form/decimal-input';
import type { FieldRefusal } from '../shared/form/field-refusals';
import type { FieldError } from '../shared/form/form-builder';
import { lengthSaid } from '../shared/form/length-said';
import { RefusedField } from '../shared/form/refused-field';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { refusedError, worded } from '../shared/form/refusal-words';
import { firstWrongShown, revealInvalid } from '../shared/form/reveal-invalid';
import { SettingsFacade } from '../shared/settings/settings-facade';
import { PRESENTATION } from '../shared/settings/settings-registry';
import { type ReceiverContact, receiverChoice, receiverForm } from '../shared/receivers/receiver';
import { ReceiverField } from '../shared/receivers/receiver-field';
import { QuantityPipe } from '../shared/i18n/format-pipes';
import { isIsoDay, todayIn } from '../shared/i18n/format';
import type {
  CostBasis,
  PurchaseOrderLine,
  PurchasesError,
  ReceiptInput,
  Receiving,
} from './purchases-types';
import {
  type ReceiveRow,
  receiptInput,
  receiptRefusal,
  receiveRows,
  rowProblem,
  serialsOf,
  SUPPLIER_REFERENCE_MAX,
} from './receipt-forms';
import { typedText } from '../shared/form/typed-text';
import { SaidOf } from '../shared/form/refused/said-of';

export interface ReceiveDialogData {
  /** The order received. */
  readonly subject: DialogSubject;
  readonly lines: readonly PurchaseOrderLine[];
  readonly receiving: Receiving;
  /** Whether a cost is asked: a receipt's cost is a cost, read and written only by whoever may read costs. */
  readonly seesCost: boolean;
  /** The company's clock, whose today is the latest day goods can have come. */
  readonly timeZone: string | null;
  /** The day the order was sent, the earliest day its goods can have come. */
  readonly issueDate: string | null;
  /**
   * « Reçu par », asked unless the company's receipts name nobody: whether a receipt must name someone, and the
   * company's members, offered once read, the person recording first and never chosen for them.
   */
  readonly receiver?: {
    readonly required: boolean;
    readonly members: Promise<readonly ReceiverContact[]>;
  };
  /**
   * Records the receipt: nothing when it was kept, otherwise why not, the field the API named and its refusal. A null
   * code is a refusal said elsewhere already (a receipt still being recorded, or recorded with its answer lost).
   */
  readonly receive: (input: ReceiptInput) => Promise<{
    code: PurchasesError | UnknownRefusal | null;
    field: string | null;
    refusal: FieldRefusal | null;
  } | null>;
}

/** The label each field the API may refuse is shown by. */
const FIELD_LABELS: Readonly<Record<string, string>> = {
  quantity: 'inventory.stock.fields.quantity',
  locationId: 'inventory.stock.fields.location',
  lotCode: 'inventory.stock.fields.lot',
  lotExpiresOn: 'purchases.receive.expires',
  unitCost: 'inventory.stock.fields.unitCost',
  receivedOn: 'purchases.receive.received_on',
  supplierReference: 'inventory.stock.fields.supplierReference',
};

/** The end of the test id each field of a row is found by. */
const ROW_BOXES: Readonly<Record<string, string>> = {
  quantity: 'quantity',
  locationId: 'place',
  lotCode: 'lot',
  lotExpiresOn: 'expires',
  unitCost: 'cost',
};

/**
 * The goods that came against an order: the day, the vendor's delivery reference, and for each line still expected how
 * much came, where it goes and the lot it came in. It records the receipt itself and stays open on a refusal, so what
 * was typed — a column of scanned serial numbers — is never lost to one wrong line; it closes on `true` once kept.
 */
@Component({
  selector: 'app-receive-dialog',
  imports: [
    DialogSubjectLine,
    FormsModule,
    DayInput,
    DayCalendarButton,
    DecimalInput,
    MatButtonModule,
    MatDialogModule,
    MatFormFieldModule,
    MatInputModule,
    MatSelectModule,
    ReceiverField,
    RefusedField,
    RefusalPipe,
    TranslatePipe,
    QuantityPipe,
    SaidOf,
  ],
  templateUrl: './receive-dialog.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ReceiveDialog {
  protected readonly ref = inject<MatDialogRef<ReceiveDialog, boolean>>(MatDialogRef);
  protected readonly data = inject<ReceiveDialogData>(MAT_DIALOG_DATA);

  protected readonly referenceMax = SUPPLIER_REFERENCE_MAX;
  protected readonly lengthSaid = lengthSaid;
  protected readonly typedText = typedText;
  /** A reference past its limit, kept whole as pasted and said under its field. */
  protected readonly referenceTooLong = computed(() =>
    lengthSaid(typedText(this.supplierReference()), SUPPLIER_REFERENCE_MAX),
  );
  protected readonly lotMax = LOT_CODE_LENGTH;
  private readonly today = todayIn(this.data.timeZone);
  protected readonly receivedOn = signal(this.today);
  protected readonly supplierReference = signal('');
  protected readonly apply = signal<CostBasis | ''>('');
  protected readonly rows = signal<ReceiveRow[]>(receiveRows(this.data.lines, this.data.receiving));
  protected readonly places = [...locationLabels(this.data.receiving.places)].map(
    ([id, label]) => ({ id, label }),
  );
  protected readonly asksCostBasis = this.data.seesCost && this.data.receiving.asksCostBasis;
  protected readonly busy = signal(false);
  /** Why the last attempt was refused: the API's code, the row it named, the field there and its reason's words. */
  protected readonly refused = signal<{
    code: PurchasesError | UnknownRefusal;
    row: number | null;
    field: string | null;
    words: FieldError | null;
  } | null>(null);
  private readonly translate = inject(TranslateService);
  private readonly figures = inject(RefusalFigures);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private readonly injector = inject(Injector);
  private readonly showFirstWrong = firstWrongShown();
  /** Who received, empty: nothing is prefilled; null where the company's receipts name nobody. */
  protected readonly receiver =
    this.data.receiver === undefined ? null : receiverForm(null, this.data.receiver.required);
  protected readonly members = signal<readonly ReceiverContact[]>([]);

  constructor() {
    void this.data.receiver?.members.then((members) => this.members.set(members));
  }

  protected readonly problems = computed(() =>
    this.rows().map((row) => rowProblem(row, this.data.seesCost)),
  );
  /** Why the day cannot be the day the goods came: not a day, before the order was sent, or after today. */
  protected readonly dayProblem = computed((): 'day' | 'before' | 'after' | null => {
    const day = this.receivedOn();
    if (!isIsoDay(day)) return 'day';
    if (this.data.issueDate !== null && day < this.data.issueDate) return 'before';
    return day > this.today ? 'after' : null;
  });
  private readonly built = computed(() =>
    receiptInput(
      this.receivedOn(),
      this.supplierReference(),
      this.apply() === '' ? null : (this.apply() as CostBasis),
      this.rows(),
      this.data.seesCost,
    ),
  );
  /** How many receipt lines would be sent, a piece per serial number. */
  protected readonly bringing = computed(() => this.built().input.lines.length);
  protected readonly valid = computed(
    () =>
      this.bringing() > 0 &&
      this.dayProblem() === null &&
      typedText(this.supplierReference()).length <= SUPPLIER_REFERENCE_MAX &&
      this.problems().every((problem) => problem === null),
  );

  protected update(index: number, patch: Partial<Omit<ReceiveRow, 'line'>>): void {
    this.rows.update((rows) => rows.map((row, at) => (at === index ? { ...row, ...patch } : row)));
    if (this.refused()?.row === index) this.refused.set(null);
  }

  /** The first serial number of the column past what one may hold. */
  protected serialTooLong(row: ReceiveRow): FieldError | null {
    return (
      serialsOf(row)
        .map((serial) => lengthSaid(serial, LOT_CODE_LENGTH))
        .find((said) => said !== null) ?? null
    );
  }

  protected serialCount(row: ReceiveRow): number {
    return serialsOf(row).length;
  }

  /** How a person types the serial numbers of a piece received: one column, or one field per piece. */
  protected readonly serialEntry = inject(SettingsFacade).value(PRESENTATION.receiveSerials);

  /** One field for each whole piece that may still arrive, when the person types each piece in its own. */
  protected pieces(row: ReceiveRow): number[] {
    return Array.from({ length: Math.floor(Number(row.line.receivable)) }, (_, at) => at);
  }

  protected serialAt(row: ReceiveRow, piece: number): string {
    return row.serials.split(/\r?\n/)[piece] ?? '';
  }

  /** A piece's field writes its own line of the same column, so what is checked and sent stays one. */
  protected setSerial(index: number, piece: number, value: string): void {
    const parts = this.rows()[index]!.serials.split(/\r?\n/);
    while (parts.length <= piece) parts.push('');
    parts[piece] = value;
    this.update(index, { serials: parts.join('\n') });
  }

  /** A scanner ends each code with Enter: the next piece's field takes the next one, and the dialog is not sent. */
  protected nextPiece(event: Event, index: number, piece: number): void {
    event.preventDefault();
    this.host
      .querySelector<HTMLInputElement>(`[data-testid="receive-row-${index}-serial-${piece + 1}"]`)
      ?.focus();
  }

  /** Why the API refused a row, in its reason's words, when it gave one. */
  protected refusedWords(index: number): FieldError | null {
    const refused = this.refused();
    return refused !== null && refused.row === index ? refused.words : null;
  }

  /** What the API refused on a row, by its field's label; for a serial, the serial number's. */
  protected refusedLabel(index: number): string | null {
    const refused = this.refused();
    if (refused === null || refused.row !== index || refused.field === null) return null;
    const row = this.rows()[index];
    if (row?.line.productTracking === 'serial' && refused.field === 'lotCode') {
      return 'inventory.stock.fields.serial';
    }
    return FIELD_LABELS[refused.field] ?? 'purchases.receive.the_line';
  }

  /** A refusal of the receipt itself, not of one of its rows. */
  protected readonly receiptRefused = computed(() => {
    const refused = this.refused();
    if (refused === null || refused.row !== null) return null;
    const label = refused.field === null ? null : (FIELD_LABELS[refused.field] ?? null);
    return { code: refused.code, label, words: refused.words };
  });

  protected async submit(): Promise<void> {
    if (!this.valid() || this.busy()) return;
    const receiver = this.receiver;
    if (receiver !== null && revealInvalid(receiver, this.host)) return;
    const { input, sources } = this.built();
    this.busy.set(true);
    this.refused.set(null);
    try {
      const outcome = await this.data.receive({
        ...input,
        receivedBy: receiver === null ? null : receiverChoice(receiver),
      });
      if (outcome === null) {
        this.ref.close(true);
        return;
      }
      // Who received is refused under « Reçu par », in its reason's words.
      if (outcome.field === 'receivedBy' && receiver !== null && outcome.refusal !== null) {
        receiver.controls.name.setErrors({
          refused: refusedError(
            this.translate,
            outcome.refusal,
            outcome.refusal.params,
            this.figures,
          ),
        });
        receiver.controls.name.markAsTouched();
        this.showFirstWrong();
        return;
      }
      if (outcome.code === null) return;
      const place =
        outcome.field === null
          ? { row: null, field: null }
          : receiptRefusal(outcome.field, sources);
      // A reason the screens word is said in its words; one they do not is named by its field, as it always was.
      const refusal = outcome.refusal;
      this.refused.set({
        code: outcome.code,
        row: place.row,
        field: place.field,
        words:
          refusal !== null && worded(this.translate, refusal)
            ? refusedError(this.translate, refusal, refusal.params, this.figures)
            : null,
      });
      this.showRefused(place.row, place.field);
    } finally {
      this.busy.set(false);
    }
  }

  /**
   * The cursor in the field the API refused, once the screen says it: the button pressed lies below every row. A serial
   * number refused is in the row's column of them, and a field the row does not show leaves the cursor in its first.
   */
  private showRefused(row: number | null, field: string | null): void {
    const of = (start: string) => `[data-testid="receive-row-${row}${start}"]`;
    const boxes =
      row === null
        ? field === 'receivedOn'
          ? ['[data-testid="receive-day"]']
          : field === 'supplierReference'
            ? ['[data-testid="receive-reference"]']
            : []
        : [
            of(`-${ROW_BOXES[field ?? ''] ?? field}`),
            of('-serials'),
            of('-serial-0'),
            `${of('')} input`,
          ];
    afterNextRender(
      () =>
        boxes
          .map((box) => this.host.querySelector<HTMLElement>(box))
          .find((box) => box !== null)
          ?.focus(),
      { injector: this.injector },
    );
  }
}
