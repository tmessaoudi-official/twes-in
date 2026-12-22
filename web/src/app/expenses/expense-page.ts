// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  ElementRef,
  inject,
  input,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { Router, RouterLink } from '@angular/router';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { DescriptorForm } from '../shared/form/descriptor-form';
import type { PickOption } from '../shared/form/pick-field';
import { liveRecord } from '../shared/form/live-record';
import { followPickedNames } from '../shared/realtime/picked-names';
import { RecordChanged } from '../shared/form/record-changed';
import { buildFormGroup } from '../shared/form/form-builder';
import { keptForm } from '../shared/form/kept/kept-form';
import { fromSave } from '../shared/form/kept/saved-writes';
import type { FormValues } from '../shared/form/form-types';
import { todayIn } from '../shared/i18n/format';
import { AmountPipe, DayPipe, MomentPipe, QuantityPipe } from '../shared/i18n/format-pipes';
import { SCHEDULE_TEXTS } from '../shared/schedule/schedule-texts';
import { StatusBadge } from '../shared/ui/status-badge';
import {
  billGroup,
  billInput,
  billTaxName,
  expenseForm,
  expenseInput,
  expenseValues,
  classifyForm,
  paymentForm,
  paymentInput,
  paymentValues,
  shownExpenseStatus,
} from './expense-forms';
import { ExpensesFacade } from './expenses-facade';
import { RECURRING_EXPENSES_MODULE } from './expenses-nav';
import {
  RecurringExpenseDialog,
  type RecurringExpenseDialogData,
  recurringExpenseDraft,
  recurringExpenseFailure,
  recurringExpenseForm,
} from '../recurring-expenses/recurring-expense-form';
import { RecurringExpensesApi } from '../recurring-expenses/recurring-expenses-api';
import { FormatFacade } from '../shared/i18n/format-facade';
import { TextsParts } from '../shared/i18n/texts-part';
import type { FieldError } from '../shared/form/form-builder';
import { FormStep } from '../shared/form/form-step';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { MatDialog } from '@angular/material/dialog';
import { firstValueFrom } from 'rxjs';
import {
  EXPENSE_STATUS_TONES,
  type ExpenseAttachment,
  type ExpenseInput,
  type ExpenseVendorOption,
} from './expenses-types';
import { ExpenseBill } from './expense-bill';
import { PartConflict } from '../shared/form/part-conflict';
import { Feedback } from '../shared/feedback/feedback';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { revertToSaved, unsavedChanges } from '../shared/form/dirty-count';
import { ScreenActions } from '../shared/actions/screen-actions';
import { RecordDeletes } from '../shared/records/record-deletes';
import type { ScreenAction } from '../shared/actions/screen-action';
import { RecordBar } from '../shared/form/record-bar';
import { FileDrop } from '../shared/form/file-drop';
import { WebParameters } from '../shared/build/web-parameters';
import { StickyHeaderSize } from '../shared/ui/sticky-header-size';
import { ReadFailed } from '../shared/feedback/read-failed';
import { movedOnRefusal, RefusalLine } from '../shared/documents/refusal-line';
import { refusedError, sayRefusal } from '../shared/form/refusal-words';
import { saidAlready } from '../shared/errors/said-already';
import { refusalKey } from '../shared/errors/unknown-refusal';
import { FileRemovals } from '../shared/records/file-removals';
import { LatestRequest } from '../shared/feedback/request-state';

/**
 * One expense: a draft to fill in, revise, attach receipts to and record; a recorded one to pay. A new expense takes
 * the chosen vendor's usual category while no category is picked.
 */
@Component({
  selector: 'app-expense-page',
  imports: [
    ReadFailed,
    StickyHeaderSize,
    ExpenseBill,
    PartConflict,
    FileDrop,
    MatButtonModule,
    MatCardModule,
    RouterLink,
    TranslatePipe,
    DescriptorForm,
    RecordBar,
    RecordChanged,
    StatusBadge,
    AmountPipe,
    DayPipe,
    MomentPipe,
    QuantityPipe,
    FileSizePipe,
  ],
  templateUrl: './expense-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ExpensePage {
  /** What a file attached here may be, as the operator set it. */
  protected readonly fileLimits = inject(WebParameters).attachments;
  private readonly facade = inject(ExpensesFacade);
  private readonly unsaved = inject(UnsavedChanges);
  private readonly feedback = inject(Feedback);
  private readonly fileRemovals = inject(FileRemovals);
  private readonly translate = inject(TranslateService);
  private readonly auth = inject(AuthFacade);
  private readonly router = inject(Router);
  private readonly destroyRef = inject(DestroyRef);
  private readonly dialog = inject(MatDialog);
  private readonly recurring = inject(RecurringExpensesApi);
  private readonly format = inject(FormatFacade);
  private readonly texts = inject(TextsParts);
  private readonly words = new FormStep(inject(TranslateService), inject(RefusalFigures));
  /** What the API refused of the file last sent, in its words, said where the file is chosen until one is kept. */
  protected readonly fileRefused = computed((): FieldError | null => {
    const refusal = this.facade.fileRefusal();
    return refusal === null ? null : this.words.wordsOf(refusal);
  });
  private readonly deletes = inject(RecordDeletes);

  /** Bound from the route parameter by withComponentInputBinding(); absent on `expenses/new`. */
  readonly expenseId = input<string | undefined>(undefined);

  protected readonly tones = EXPENSE_STATUS_TONES;
  protected readonly shownOf = shownExpenseStatus;
  protected readonly id = computed(() => this.expenseId() ?? null);
  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  /** The line above the form: what no field took, a move the expense's state refuses among them, or the error's own words. */
  protected readonly refusalLine = new RefusalLine(
    this.facade.refusals,
    'expenses.errors.',
    inject(TranslateService),
    inject(RefusalFigures),
  );
  protected readonly readFailed = this.facade.readFailed;
  protected readonly attachments = this.facade.attachments;
  protected readonly options = this.facade.options;
  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  protected readonly mayWrite = computed(() => this.auth.hasPermission('expense.write'));
  protected readonly mayRemove = computed(() => this.auth.hasPermission('expense.remove'));

  /** Null while a new expense is filled in; undefined until the expense asked for has been read. */
  protected readonly current = computed(() => {
    const id = this.id();
    if (id === null) return null;
    const expense = this.facade.expense();
    return expense?.id === id ? expense : undefined;
  });
  protected readonly isDraft = computed(() => {
    const current = this.current();
    return current === null || current?.status === 'draft';
  });
  protected readonly descriptor = computed(() => {
    const options = this.facade.options();
    return options === null
      ? null
      : expenseForm(options, this.current() ?? null, this.auth.hasModule('vendors'));
  });
  /** The form is another one for another expense or a status change only; what it offers moves in the one being typed in. */
  protected readonly form = keptForm({
    id: () => {
      const current = this.current();
      return current === undefined ? null : (current?.id ?? 'new');
    },
    state: () => this.current()?.status ?? '',
    descriptor: this.descriptor,
    values: () => {
      const current = this.current();
      // The company's day, not this browser's: the API takes a date up to the company's today and refuses a later
      // one, so someone whose own day has already turned would be proposed a value it answers 422 to.
      return current === undefined
        ? null
        : expenseValues(current, todayIn(this.company()?.timezone));
    },
  });

  protected readonly isBillConflict = (conflict: { field: string }): boolean =>
    conflict.field === 'bill';
  /** Bumped to show the saved bill again in place of the one shown. */
  private readonly billVersion = signal(0);
  /** What the bill is of: the expense and its state, whatever the lists it picks from become. */
  private readonly billKey = computed(() => {
    const current = this.current();
    return this.options() === null || current === undefined
      ? null
      : `${current?.id ?? 'new'}|${current?.status ?? ''}`;
  });
  /** The supplier's bill, edited beside the form; null until the expense has been read. */
  protected readonly bill = computed(() => {
    if (this.billKey() === null) return null;
    this.billVersion();
    return untracked(() => {
      const options = this.options();
      const current = this.current();
      if (options === null || current === undefined) return null;
      return billGroup(current, options);
    });
  });
  /** The bill as it is saved, as the editor's values; a new expense's is the empty line it starts on. */
  private readonly savedBill = computed(() => {
    const options = this.options();
    const current = this.current();
    return options === null || current === undefined
      ? null
      : billGroup(current, options).getRawValue();
  });

  /** The saved version the form stands on, and what another person's save changed in it. */
  protected readonly sync = liveRecord({
    kind: 'expense',
    id: this.id,
    // The company's days of grace say whether it reads « En retard », and it names its vendor.
    readsAgainOn: ['setting', 'vendor'],
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      const id = this.id();
      if (companyId && id !== null) await this.facade.loadExpense(companyId, id);
    },
    saved: () => {
      const current = this.current();
      return current ? expenseValues(current, todayIn(this.company()?.timezone)) : null;
    },
    version: () => this.current()?.version ?? null,
    // The bill is one field: a line is never merged with another person's.
    parts: [
      {
        field: 'bill',
        saved: () => {
          const saved = this.savedBill();
          return saved === null ? null : JSON.stringify(saved);
        },
        shown: () => JSON.stringify(this.bill()?.getRawValue() ?? null),
        take: () => this.billVersion.update((version) => version + 1),
      },
    ],
  });

  /** What the form holds that the API has not been told yet; the bar beside the title shows it. */
  protected readonly savedValues = computed(() => {
    const current = this.current();
    return current ? expenseValues(current, todayIn(this.company()?.timezone)) : null;
  });
  private readonly headerChanges = unsavedChanges(this.form, this.savedValues);
  private readonly billChanges = unsavedChanges(this.bill, this.savedBill);
  protected readonly changes = computed(() => this.headerChanges() + this.billChanges());
  /** Each tax the saved bill charges, named; the figures list them under the totals. */
  protected readonly taxRows = computed(() => {
    const options = this.options();
    return (this.current()?.taxes ?? []).map((tax) => ({
      ...tax,
      name:
        options === null
          ? tax.code
          : billTaxName(options, tax, (rate) => this.format.percent(rate)),
    }));
  });
  /**
   * Which vendor the form names, as the picker answered it. The form carries the id; this is what the box READS,
   * which the form cannot know — an expense read from the API says it, and a search says it for a new one.
   */
  private readonly vendor = signal<ExpenseVendorOption | null>(null);
  protected readonly vendorShown = computed(() => {
    const vendor = this.vendor();
    return vendor === null ? null : { id: vendor.id, code: vendor.number, name: vendor.name };
  });
  private readonly vendorReads = new LatestRequest();
  /** Every vendor the picker has answered, so what the form names can be read back from its id. */
  private readonly known = new Map<string, ExpenseVendorOption>();
  /** The vendor last asked for, so a slow answer never replaces one named since. */
  private vendorAsked: unknown = null;
  protected readonly searchVendors = async (words: string): Promise<readonly PickOption[]> => {
    const companyId = this.company()?.id;
    if (!companyId) return [];
    const found = await this.facade.pickVendors(companyId, { words });
    for (const vendor of found) this.known.set(vendor.id, vendor);
    return found.map((vendor) => ({ id: vendor.id, code: vendor.number, name: vendor.name }));
  };

  protected readonly paymentDescriptor = computed(() => {
    const options = this.facade.options();
    return options === null ? null : paymentForm(options, this.format);
  });
  /** The payment's form, another one for another expense, state or suggested rate only. */
  protected readonly paymentFormGroup = keptForm({
    id: () => this.current()?.id ?? null,
    state: () => `${this.current()?.status}|${this.current()?.suggestedWithholdingRate ?? ''}`,
    descriptor: this.paymentDescriptor,
    values: () =>
      paymentValues(
        todayIn(this.company()?.timezone),
        this.current()?.suggestedWithholdingRate ?? null,
      ),
  });

  /**
   * The TEJ operation of a paid expense (docs/SPEC.md § 7, 2026-09-26 00:22): what was said, labelled as the
   * administration publishes it, or '' for nobody said. Null for a company that does not declare to TEJ.
   */
  protected readonly tejOperation = computed(
    () => {
      const operations = this.options()?.withholdingOperationCodes ?? [];
      const current = this.current();
      if (operations.length === 0 || current?.status !== 'paid') return null;
      const code = current.withholdingOperationCode;
      const found = operations.find((operation) => operation.code === code);
      return {
        code: code ?? '',
        label: found === undefined ? null : `${found.code} — ${found.label}`,
      };
    },
    // A reload that answers the same operation must not rebuild the form over what is being chosen.
    { equal: (a, b) => a?.code === b?.code && a?.label === b?.label },
  );
  protected readonly classifyDescriptor = computed(() => {
    const options = this.options();
    return options === null || !this.mayWrite() || this.tejOperation() === null
      ? null
      : classifyForm(options);
  });
  /** As the payment's: the operation being chosen stays, unless another code was said. */
  protected readonly classifyFormGroup = keptForm({
    id: () => this.current()?.id ?? null,
    state: () => this.tejOperation()?.code ?? '',
    descriptor: this.classifyDescriptor,
    values: () => ({ withholdingOperationCode: this.tejOperation()?.code ?? '' }),
  });

  constructor() {
    // The same list the bar draws also answers the keyboard, the palette and the "?" sheet (row 45).
    inject(ScreenActions).declare(this.recordActions);
    effect(() => {
      const companyId = this.company()?.id;
      const id = this.id();
      untracked(() => {
        if (companyId) {
          void this.facade.loadExpense(companyId, id);
        }
      });
    });
    // The picker shows what the form names, and choosing a vendor fills an empty category with that vendor's usual one.
    effect((onCleanup) => {
      const form = this.form();
      const companyId = this.company()?.id;
      if (form === null || !companyId) return;
      const show = (vendorId: unknown): void => {
        if (typeof vendorId !== 'string' || vendorId === '') {
          this.vendor.set(null);
          return;
        }
        if (this.vendor()?.id === vendorId) return;
        const known = this.known.get(vendorId);
        if (known) {
          this.vendor.set(known);
          return;
        }
        // Retired or not, a vendor is read back by id: the book is never read whole.
        void this.facade.pickVendors(companyId, { ids: [vendorId] }).then(([found]) => {
          if (found) this.known.set(found.id, found);
          if (form.controls['vendorId']?.value === vendorId) this.vendor.set(found ?? null);
        });
      };
      untracked(() => show(form.controls['vendorId']?.value));
      const subscription = form
        .get('vendorId')
        ?.valueChanges.pipe(takeUntilDestroyed(this.destroyRef))
        .subscribe((vendorId) => {
          const vendor = typeof vendorId === 'string' ? (this.known.get(vendorId) ?? null) : null;
          this.vendorReads.next();
          this.vendor.set(vendor);
          const category = form.get('categoryId');
          if (category && !category.value && vendor?.defaultExpenseCategoryId) {
            category.setValue(vendor.defaultExpenseCategoryId);
          }
        });
      onCleanup(() => subscription?.unsubscribe());
    });

    // An expense opened on an existing vendor is read back by id, retired or not: the book is never read whole.
    effect(() => {
      const companyId = this.company()?.id;
      const current = this.current();
      if (!companyId || current === undefined || current === null) return;
      const vendorId = current.vendorId;
      untracked(async () => {
        const latest = this.vendorReads.next();
        if (vendorId === null) {
          this.vendor.set(null);
          return;
        }
        if (this.vendor()?.id === vendorId) return;
        // Another expense's vendor is never shown on this one while its own is read.
        this.vendor.set(null);
        const known = this.known.get(vendorId);
        const [found] = known
          ? [known]
          : await this.facade.pickVendors(companyId, { ids: [vendorId] });
        if (found) this.known.set(found.id, found);
        // Another expense opened, or a vendor picked, meanwhile: the picker shows that one's.
        if (latest()) this.vendor.set(found ?? null);
      });
    });
    // An expense opened on an existing vendor is read back by id, retired or not: the book is never read whole. Read
    // again while another vendor is picked and not saved yet, the box goes on showing the one the form names.
    effect(() => {
      const current = this.current();
      const form = this.form();
      if (!this.company() || current === undefined || current === null) return;
      const named = form?.get('vendorId');
      untracked(() => void this.showVendor(named ? named.value : current.vendorId));
    });
  }

  /** Shows the vendor of that id in the picker, read by its id unless the picker has already answered it. */
  private async showVendor(vendorId: unknown): Promise<void> {
    const companyId = this.company()?.id;
    this.vendorAsked = vendorId;
    if (!companyId || typeof vendorId !== 'string' || vendorId === '') {
      this.vendor.set(null);
      return;
    }
    if (this.vendor()?.id === vendorId) return;
    const known = this.known.get(vendorId);
    const [found] = known ? [known] : await this.facade.pickVendors(companyId, { ids: [vendorId] });
    if (found) this.known.set(found.id, found);
    if (this.vendorAsked === vendorId) this.vendor.set(found ?? null);
  }

  /** Whole kilobytes, rounded up: a receipt of a few bytes is not shown as nothing. */
  protected kilobytes(size: number): number {
    return Math.max(1, Math.ceil(size / 1024));
  }

  protected attachmentUrl(attachment: ExpenseAttachment): string {
    const companyId = this.company()?.id ?? '';
    return this.facade.attachmentUrl(companyId, this.id() ?? '', attachment.id);
  }

  /**
   * What this page offers, declared once (row 45): the bar beside the title draws it, and the keyboard, the Ctrl K
   * palette and the "?" sheet read the same list — so "s" saves here as it does on a document.
   */
  protected readonly recordActions = computed<ScreenAction[]>(() => {
    const busy = this.busy();
    const changes = this.changes();
    const may = this.mayWrite() && this.isDraft();
    return [
      {
        id: 'save',
        label: 'form.save',
        icon: 'save',
        // Kept in a phone's bar, or a new expense there offers no way to save it.
        keep: true,
        shortcut: 's',
        // A save that is always available teaches nothing about whether there is anything to save.
        disabled: busy || changes === 0,
        run: () => this.saveFromBar(),
        shown: may,
      },
      {
        id: 'revert',
        label: 'form.revert',
        disabled: busy,
        run: () => this.revert(),
        shown: may && changes > 0,
      },
      // A document page keeps its next step in view, in the bar, on E and in Ctrl K: recording the draft, then paying it.
      {
        id: 'record',
        next: true,
        label: 'expenses.actions.record',
        icon: 'check',
        primary: true,
        disabled: busy,
        run: () => void this.record(),
        shown: may && this.current() != null,
      },
      {
        id: 'pay',
        next: true,
        label: 'expenses.actions.pay',
        icon: 'payments',
        primary: true,
        shortcut: 'p',
        disabled: busy,
        run: () => this.toPayment(),
        shown:
          this.mayWrite() &&
          this.current()?.status === 'recorded' &&
          this.paymentFormGroup() !== null,
      },
      {
        id: 'duplicate',
        label: 'document.duplicate',
        icon: 'content_copy',
        disabled: busy,
        run: () => void this.duplicate(),
        // Whatever its state: the copy is a new draft carrying what was typed, none of what the expense earned since.
        shown: this.mayWrite() && this.current() != null,
      },
      {
        id: 'make-recurring',
        label: 'expenses.recurring.make.action',
        icon: 'event_repeat',
        rare: true,
        disabled: busy,
        run: () => void this.makeRecurring(),
        // Any expense the company kept, whatever its state, may be the model: each draft is a copy, never the model.
        shown:
          this.mayWrite() &&
          this.current() != null &&
          this.auth.hasModule(RECURRING_EXPENSES_MODULE),
      },
      {
        id: 'delete',
        label: 'records.delete',
        icon: 'delete',
        // Asks nothing: the toast offers « Annuler », and « Récemment supprimés » keeps the draft a day, its lines,
        // taxes and receipts with it.
        destructive: true,
        undoable: true,
        disabled: busy,
        run: () => void this.remove(),
        shown: may && this.current() != null && this.mayRemove(),
      },
    ];
  });

  /** Asks when, makes it, and offers the recurring expenses in the toast that says so. */
  private async makeRecurring(): Promise<void> {
    const company = this.company();
    const current = this.current();
    if (!company || !current) return;
    await this.texts.open(SCHEDULE_TEXTS);
    const descriptor = recurringExpenseForm(this.format.locale(), todayIn(company.timezone));
    const data: RecurringExpenseDialogData = {
      descriptor,
      group: buildFormGroup(descriptor, {}),
      title: 'expenses.recurring.make.action',
      confirm: 'expenses.recurring.make.confirm',
    };
    const values = await firstValueFrom(
      this.dialog
        .open<RecurringExpenseDialog, RecurringExpenseDialogData>(RecurringExpenseDialog, {
          data,
          autoFocus: 'first-tabbable',
        })
        .afterClosed(),
    );
    if (!values) return;
    try {
      await this.recurring.create(company.id, recurringExpenseDraft(current.id, values));
      this.feedback.success(
        'expenses.recurring.made',
        {},
        {
          key: 'expenses.recurring.open',
          run: () => void this.router.navigate(['/expenses/recurring']),
        },
      );
    } catch (error) {
      if (saidAlready(error)) return;
      const said = recurringExpenseFailure(error);
      this.feedback.failure(said.key, said.params);
    }
  }

  /** The record's own form, which shows what a save from the bar refused and puts the person on it. */
  private readonly mainForm = viewChild<DescriptorForm>('mainForm');
  /** The bill beside it, which says a line's refusal under that line. */
  private readonly billView = viewChild(ExpenseBill);
  /** The payment's form, which says what the payment was refused on. */
  private readonly paymentView = viewChild<DescriptorForm>('paymentForm');
  private readonly paymentHost = viewChild<string, ElementRef<HTMLElement>>('paymentForm', {
    read: ElementRef,
  });

  /** « Payer » from the bar puts the cursor in the payment, which focusing brings into view: one answer is asked there. */
  private toPayment(): void {
    this.paymentHost()
      ?.nativeElement.querySelector<HTMLElement>('input, textarea, mat-select')
      ?.focus();
  }

  /** From the bar beside the title, which holds no form of its own. */
  protected saveFromBar(): void {
    const form = this.form();
    if (form === null) return;
    if (form.invalid) {
      const shown = this.mainForm();
      if (shown) shown.showErrors();
      else form.markAllAsTouched();
      this.bill()?.markAllAsTouched();
      return;
    }
    void this.save(form.getRawValue());
  }

  protected revert(): void {
    const form = this.form();
    if (form !== null) revertToSaved(form, this.savedValues());
    this.billVersion.update((version) => version + 1);
  }

  /** The expense as the API takes it: the form's fields and the bill; null while the bill is not as it may be sent. */
  private inputOf(values: FormValues): ExpenseInput | null {
    const bill = this.bill();
    const options = this.options();
    if (bill === null || options === null) return null;
    if (bill.invalid) {
      bill.markAllAsTouched();
      return null;
    }
    const current = this.current() ?? null;
    return {
      ...expenseInput(values, current?.vendorId ?? null),
      ...billInput(bill.getRawValue(), options, current),
    };
  }

  protected async save(values: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.busy()) return;
    const showed = this.sync.sending();
    const input = this.inputOf(values);
    if (input === null) return;
    const id = this.id();
    if (id === null) {
      const created = await this.facade.createExpense(companyId, input);
      if (created !== null) {
        this.feedback.success('expenses.saved');
        // It exists now: going to it is not leaving unsaved work, though the form still holds what was
        // typed and the record holds what the API answered (row 45's leave guard, 2026-09-20).
        this.unsaved.savedAndLeaving();
        await this.router.navigate(['/expenses', created.id], { replaceUrl: true });
      } else {
        this.showRefused();
      }
    } else if (
      (await this.facade.reviseExpense(companyId, id, input, this.sync.version())) !== null
    ) {
      const form = this.form();
      if (form !== null) this.sync.savedHere(form, showed);
      this.feedback.success('expenses.saved');
    } else {
      await this.refused(showed);
    }
  }

  /**
   * A step refused for the state the document has moved to reads it again and says that refusal; a save made over a
   * version saved since is merged and said; any other refusal stays as the screen shows it.
   */
  private async refused(showed: Shown): Promise<void> {
    const moved = movedOnRefusal(this.facade.error(), this.facade.refusals());
    if (moved !== null) {
      this.facade.clearError();
      await this.sync.movedOn(refusedError(this.translate, moved));
      return;
    }
    if (this.facade.error() === 'record_changed') {
      this.facade.clearError();
      if ((await this.sync.savedElsewhere(showed)) === 'mine')
        this.feedback.success('expenses.saved');
    } else {
      this.showRefused();
    }
  }

  /**
   * Each field the API refused said on that field, a line's under that line of the bill, and the person put on the
   * first; the line above the form stays for what names no field.
   */
  private showRefused(): void {
    const refused = this.facade.refusals();
    if (refused.length === 0) return;
    const form = this.mainForm();
    const left = form === undefined ? refused : form.showRefused(refused);
    const bill = this.billView();
    this.refusalLine.placed(
      refused,
      bill === undefined ? left : bill.showRefused(left, left.length === refused.length),
    );
  }

  /** Saves what the form shows first, so what is recorded is what was read on screen. */
  protected async record(): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    const form = this.form();
    if (!companyId || id === null || form === null || this.busy()) return;
    form.markAllAsTouched();
    if (form.invalid) return;
    const showed = this.sync.sending();
    const input = this.inputOf(form.getRawValue());
    if (input === null) return;
    if ((await this.facade.reviseExpense(companyId, id, input, this.sync.version())) === null) {
      // Nothing is recorded over a version this form never showed.
      await this.refused(showed);
      return;
    }
    const since = this.sync.typedSince(form, showed);
    this.sync.savedHere(form, showed);
    // Typed while the save was on its way: saved too, or recording would leave it behind.
    if (since) {
      await this.record();
      return;
    }
    if ((await this.facade.recordExpense(companyId, id)) === null) this.showRefused();
  }

  protected async pay(values: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    if (!companyId || id === null || this.busy()) return;
    if ((await this.facade.payExpense(companyId, id, paymentInput(values))) === null) {
      // What names no field of the payment stays on the line above the form.
      const refused = this.facade.refusals();
      const payment = this.paymentView();
      this.refusalLine.placed(
        refused,
        payment === undefined ? refused : payment.showRefused(refused),
      );
    }
  }

  protected async classify(values: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    const code = String(values['withholdingOperationCode'] ?? '');
    if (!companyId || id === null || code === '' || this.busy()) return;
    if ((await this.facade.classifyWithholding(companyId, id, code)) !== null) {
      this.feedback.success('expenses.tej.classified');
    }
  }

  /** A copy of the expense as a new draft, which is where the person then continues. */
  private async duplicate(): Promise<void> {
    const companyId = this.company()?.id;
    const current = this.current();
    if (!companyId || !current || this.busy()) return;
    // The copy takes this page's place, and is made of what is saved: what is typed here is asked about first.
    if (!(await firstValueFrom(this.unsaved.confirmLeave()))) return;
    const copy = await this.facade.duplicateExpense(companyId, current.id);
    if (copy === null) return;
    this.feedback.success('document.duplicated');
    await this.router.navigate(['/expenses', copy.id]);
  }

  /** Deletes the draft, then leaves its page for the list once it is gone; what was typed in it goes with it. */
  private async remove(): Promise<void> {
    const companyId = this.company()?.id;
    const current = this.current();
    if (!companyId || !current || this.busy()) return;
    const gone = await this.deletes.remove(companyId, 'expense', [
      { id: current.id, label: current.description },
    ]);
    if (!gone) return;
    // The record is GONE: asking whether to keep unsaved changes to it would be asking about something that no
    // longer exists, and the only answer that saves anything is the one nobody can take.
    this.unsaved.savedAndLeaving();
    await this.router.navigate(['/expenses'], { replaceUrl: true });
  }

  /** Keeps a file on the expense open when the files were chosen, whatever is open once the last one is sent. */
  protected readonly attaching = computed(() => {
    const companyId = this.company()?.id;
    const id = this.id();
    return !companyId || id === null
      ? null
      : (file: File): Promise<boolean> => this.facade.attach(companyId, id, file);
  });

  protected async detach(attachment: ExpenseAttachment): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    if (!companyId || id === null || this.busy()) return;
    if (await this.facade.detach(companyId, id, attachment.id)) {
      await this.fileRemovals.said(
        attachment.name,
        () => void this.restore(companyId, id, attachment),
      );
    }
  }

  /** A refusal, such as the expense having been recorded or filled up since, is said as a toast: the action was one. */
  private async restore(
    companyId: string,
    id: string,
    attachment: ExpenseAttachment,
  ): Promise<void> {
    const refused = await this.facade.restoreAttachment(companyId, id, attachment.id);
    // A failure an interceptor has said in words (the demo's refusal, a write still being made) is not said again.
    if (refused !== null && saidAlready(refused)) return;
    const reason = refused?.refusals[0];
    if (refused === null) {
      this.feedback.success('expenses.attachments.restored', { name: attachment.name });
    } else if (reason !== undefined) {
      sayRefusal(this.feedback, this.translate, reason);
    } else {
      const said = refusalKey('expenses.errors', refused.code);
      this.feedback.failure(said.key, said.params);
    }
  }

  /** « Réessayer », offered only after a read failed: read again as on opening. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId) void this.facade.loadExpense(companyId, this.id());
  }
}
