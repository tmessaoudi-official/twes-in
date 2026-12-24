// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  inject,
  OnInit,
  signal,
} from '@angular/core';
import { MatDialog } from '@angular/material/dialog';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { Feedback } from '../shared/feedback/feedback';
import { buildFormGroup, type DescriptorFormGroup } from '../shared/form/form-builder';
import { mergeSavedVersion, partKeptAs, type FieldConflict } from '../shared/form/form-merge';
import type { FormValues } from '../shared/form/form-types';
import { todayIn } from '../shared/i18n/format';
import { DayPipe } from '../shared/i18n/format-pipes';
import { FormatFacade } from '../shared/i18n/format-facade';
import { DataList, DataListCell } from '../shared/list/data-list';
import type { EmptyState, ListDescriptor } from '../shared/list/list-types';
import { LiveChanges } from '../shared/realtime/live-changes';
import { RecordDeletes } from '../shared/records/record-deletes';
import { SCHEDULE_UNITS, scheduleSentence } from '../shared/schedule/schedule';
import { type ScheduleAnswer, scheduleNotKept } from '../shared/schedule/schedule-ask';
import type { StatusTone } from '../shared/theme/accent-theme';
import { PageTabs } from '../shared/ui/page-tabs';
import { StatusBadge } from '../shared/ui/status-badge';
import {
  MakeRecurringDialog,
  type MakeRecurringData,
  makeRecurringForm,
  recurringFailure,
  recurringRevision,
  recurringValues,
} from './make-recurring';
import { RecurringApi, RecurringRefused } from './recurring-api';
import { RECURRING_TABS } from './recurring-nav';
import {
  recurringState,
  type RecurringError,
  type RecurringInvoiceRevision,
  type RecurringInvoiceRow,
} from './recurring-types';
import { LatestRequest, requestState } from '../shared/feedback/request-state';
import { wordsOf } from '../shared/documents/dialog-subject';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { failureOf } from '../shared/errors/unknown-refusal-api';

const STATE_TONES: Record<ReturnType<typeof recurringState>, StatusTone> = {
  active: 'success',
  paused: 'warning',
  ended: 'neutral',
};

/**
 * « Récurrentes », a tab of Factures: each recurring invoice, the invoice it copies, how often and when the next draft
 * is made, revised, paused or taken up again, and deleted, which keeps the drafts it made. One is made from an invoice,
 * with « Rendre récurrente ».
 */
@Component({
  selector: 'app-recurring-page',
  imports: [RefusalPipe, PageTabs, TranslatePipe, DayPipe, DataList, DataListCell, StatusBadge],
  templateUrl: './recurring-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class RecurringPage implements OnInit {
  private readonly api = inject(RecurringApi);
  private readonly auth = inject(AuthFacade);
  private readonly feedback = inject(Feedback);
  private readonly live = inject(LiveChanges);
  private readonly deletes = inject(RecordDeletes);
  private readonly destroyRef = inject(DestroyRef);
  private readonly dialog = inject(MatDialog);
  private readonly translate = inject(TranslateService);
  private readonly format = inject(FormatFacade);

  protected readonly tabs = RECURRING_TABS;
  protected readonly rows = signal<readonly RecurringInvoiceRow[]>([]);
  protected readonly loading = signal(true);
  /** What was refused; a reload after another person's change leaves a refused write on the screen. */
  private readonly reads = new LatestRequest();
  private readonly requests = requestState<RecurringError | UnknownRefusal>((error) =>
    error instanceof RecurringRefused ? error.code : failureOf(error),
  );
  protected readonly error = this.requests.error;
  protected readonly readFailed = this.requests.readFailed;
  protected readonly busy = signal(false);
  protected readonly company = computed(() => this.auth.me()?.company ?? null);

  /** « Réessayer » on the list that could not be read: read as on opening, the activity bar showing it. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId) void this.refresh(companyId);
  }
  /** What the list says before it holds anything. */
  protected readonly emptyState: EmptyState = { icon: 'event_repeat', title: 'recurring.none' };
  protected readonly mayWrite = computed(() => this.auth.hasPermission('invoice.write'));
  /** Only a writer can take a delete back, so nobody else is offered one its toast could not undo. */
  protected readonly mayRemove = computed(
    () => this.mayWrite() && this.auth.hasPermission('invoice.remove'),
  );
  protected readonly state = recurringState;
  protected readonly tone = (row: RecurringInvoiceRow): StatusTone =>
    STATE_TONES[recurringState(row)];
  protected readonly rowTestId = (row: RecurringInvoiceRow): string => `recurring-${row.id}`;

  /** When each one recurs, in a sentence of the screen's language, read again when the language changes. */
  private readonly sentences = computed(() => {
    const locale = this.format.locale();
    const say = (key: string, params?: Record<string, unknown>): string =>
      this.translate.instant(key, params) as string;
    return new Map(
      this.rows().map((row) => [row.id, scheduleSentence(row.schedule, row.startsOn, say, locale)]),
    );
  });
  protected readonly sentence = (row: RecurringInvoiceRow): string =>
    this.sentences().get(row.id) ?? '';

  protected readonly list = computed<ListDescriptor<RecurringInvoiceRow>>(() => ({
    id: 'recurring-invoices',
    rowId: (row) => row.id,
    defaultSort: { column: 'nextOn', direction: 'asc' },
    link: (row) => ['/invoices', row.modelInvoiceId],
    linkColumn: 'model',
    // A phone's card leads with the name, the code under it (design proposal § 4, « Phone card »).
    cardTitle: 'customer',
    cardSubtitle: ['model', 'nextOn'],
    cardStatus: 'state',
    columns: [
      {
        id: 'customer',
        label: 'recurring.columns.customer',
        value: (row) => row.customerName,
        sortable: true,
        filterable: true,
        hideable: false,
        wraps: true,
      },
      {
        id: 'model',
        label: 'recurring.columns.model',
        value: (row) => row.modelNumber,
        sortable: true,
        filterable: true,
      },
      {
        id: 'schedule',
        priority: 'high',
        label: 'recurring.columns.schedule',
        value: (row) => SCHEDULE_UNITS.indexOf(row.schedule.unit) * 100 + row.schedule.every,
        sortable: true,
      },
      {
        id: 'nextOn',
        priority: 'high',
        label: 'recurring.columns.next_on',
        value: (row) => row.nextOn,
        sortable: true,
        width: 150,
      },
      {
        id: 'drafted',
        priority: 'low',
        label: 'recurring.columns.drafted',
        value: (row) => row.drafted,
        sortable: true,
        align: 'end',
        width: 120,
        // History, not what the list is read for, as on the recurring expenses: shown on request.
        defaultHidden: true,
      },
      {
        id: 'state',
        label: 'recurring.columns.state',
        value: (row) => recurringState(row),
        sortable: true,
        width: 140,
      },
    ],
    filters: [
      {
        id: 'state',
        // Several states at once: « Active » and « En pause » together are what still runs.
        multiple: true,
        label: 'recurring.columns.state',
        value: (row) => recurringState(row),
        options: (['active', 'paused', 'ended'] as const).map((value) => ({
          value,
          label: `recurring.states.${value}`,
          tone: STATE_TONES[value],
        })),
      },
    ],
    actions: [
      {
        id: 'last-draft',
        label: 'recurring.last_draft',
        icon: 'receipt_long',
        link: (row) => ['/invoices', row.lastInvoiceId],
        shown: (row) => row.lastInvoiceId !== null,
      },
      {
        id: 'revise',
        label: 'recurring.revise.action',
        labelParams: (row) => ({ customer: row.customerName }),
        icon: 'edit',
        run: (row) => void this.revise(row),
        disabled: () => this.busy(),
        // One that is over too: a later last day, or a new schedule, takes it up again.
        shown: () => this.mayWrite(),
      },
      {
        id: 'pause',
        label: 'recurring.pause',
        labelParams: (row) => ({ customer: row.customerName }),
        icon: 'pause',
        run: (row) => void this.setPaused(row, true),
        disabled: () => this.busy(),
        shown: (row) => this.mayWrite() && recurringState(row) === 'active',
      },
      {
        id: 'resume',
        label: 'recurring.resume',
        labelParams: (row) => ({ customer: row.customerName }),
        icon: 'play_arrow',
        run: (row) => void this.setPaused(row, false),
        disabled: () => this.busy(),
        shown: (row) => this.mayWrite() && recurringState(row) === 'paused',
      },
      {
        id: 'delete',
        label: 'recurring.delete',
        labelParams: (row) => ({ customer: row.customerName }),
        icon: 'delete',
        // Asks nothing: the toast offers « Annuler », and « Récemment supprimés » keeps it a day. The drafts it made stay.
        destructive: true,
        undoable: true,
        run: (row) => void this.remove(row),
        disabled: () => this.busy(),
        shown: () => this.mayRemove(),
      },
    ],
  }));

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId) {
      this.loading.set(false);
      return;
    }
    // A draft it made, its model revised or the customer renamed elsewhere, changes what a row says as well.
    this.live.reloadOn(
      ['recurring_invoice', 'invoice', 'customer'],
      () => this.refresh(companyId),
      this.destroyRef,
    );
    await this.refresh(companyId);
  }

  private async refresh(companyId: string): Promise<void> {
    await this.requests.read(() =>
      this.reads.take(
        () => this.api.list(companyId),
        (rows) => this.rows.set(rows),
      ),
    );
    this.loading.set(false);
  }

  private replace(saved: RecurringInvoiceRow): void {
    this.rows.update((rows) => rows.map((one) => (one.id === saved.id ? saved : one)));
  }

  /** Asks the schedule again, its first day kept, in a dialog that stays open until it is kept. */
  private revise(row: RecurringInvoiceRow): void {
    const company = this.company();
    if (!company || this.busy()) return;
    const descriptor = makeRecurringForm(this.format.locale(), todayIn(company.timezone), row);
    const group = buildFormGroup(descriptor, recurringValues(row));
    // The version the form stands on: a later one, saved meanwhile, takes its place once merged into it.
    let base = row;
    const data: MakeRecurringData = {
      subject: wordsOf(row.modelNumber, row.customerName),
      descriptor,
      group,
      title: 'recurring.revise.title',
      confirm: 'recurring.revise.confirm',
      send: async (values) => {
        const answer = await this.sendRevision(company.id, base, group, values);
        if (answer !== null && 'saved' in answer) base = answer.saved;
        return answer;
      },
    };
    this.dialog.open<MakeRecurringDialog, MakeRecurringData>(MakeRecurringDialog, {
      data,
      autoFocus: 'first-tabbable',
    });
  }

  /**
   * Saves what was answered on the version the form stands on. Saved since, it is asked again over the version saved:
   * what was typed is kept, what they changed and was not typed here is taken, and a field both changed is offered
   * both ways.
   */
  private async sendRevision(
    companyId: string,
    row: RecurringInvoiceRow,
    group: DescriptorFormGroup,
    values: FormValues,
  ): Promise<ScheduleAnswer | { conflicts: readonly FieldConflict[]; saved: RecurringInvoiceRow }> {
    const revision = recurringRevision(row, values);
    this.busy.set(true);
    try {
      this.replace(await this.api.revise(companyId, row.id, revision));
      this.feedback.success('recurring.revised', { customer: row.customerName });
      return { kept: null };
    } catch (error) {
      if (!(error instanceof RecurringRefused) || error.code !== 'record_changed') {
        return scheduleNotKept(error, recurringFailure, this.feedback);
      }
      await this.refresh(companyId);
      const saved = this.rows().find((one) => one.id === row.id) ?? null;
      // Sent again after its answer was lost, the revision met the version its own first send moved on: the row holding
      // every value sent, it is this revision, said as made.
      if (saved !== null && heldAsSent(revision, saved)) {
        this.feedback.success('recurring.revised', { customer: row.customerName });
        return { kept: null };
      }
      // said-once: a changed version is the API's own refusal, which no interceptor says
      this.feedback.failure('live.saved_since');
      if (saved === null) return { kept: null };
      const { conflicts } = mergeSavedVersion(group, recurringValues(row), recurringValues(saved));
      return { conflicts, saved };
    } finally {
      this.busy.set(false);
    }
  }

  private async setPaused(row: RecurringInvoiceRow, paused: boolean): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.busy()) return;
    this.busy.set(true);
    this.requests.clearError();
    try {
      this.replace(
        await this.api.revise(companyId, row.id, {
          schedule: row.schedule,
          endsOn: row.endsOn,
          paused,
          version: row.version,
        }),
      );
      this.feedback.success(paused ? 'recurring.paused' : 'recurring.resumed', {
        customer: row.customerName,
      });
    } catch (error) {
      if (error instanceof RecurringRefused && error.code === 'record_changed') {
        // Saved since, by a person or a draft the run made: the row is read as it is now. Already as asked, this pause
        // sent again after its answer was lost is said done; otherwise nothing was written.
        await this.refresh(companyId);
        if (this.rows().find((one) => one.id === row.id)?.paused === paused) {
          this.feedback.success(paused ? 'recurring.paused' : 'recurring.resumed', {
            customer: row.customerName,
          });
        } else {
          // said-once: a changed version is the API's own refusal, which no interceptor says
          this.feedback.failure('live.saved_since');
        }
      } else {
        this.requests.refuse(error);
      }
    } finally {
      this.busy.set(false);
    }
  }

  private async remove(row: RecurringInvoiceRow): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.busy()) return;
    this.busy.set(true);
    try {
      if (
        await this.deletes.remove(companyId, 'recurring_invoice', [
          { id: row.id, label: row.customerName },
        ])
      ) {
        // answer-order: the one row deleted, taken out of whatever list is held.
        this.rows.update((rows) => rows.filter((one) => one.id !== row.id));
      }
    } finally {
      this.busy.set(false);
    }
  }
}

/** Whether the row holds what a revision sent, each value as the API keeps it, its version and pause aside. */
function heldAsSent(sent: RecurringInvoiceRevision, held: RecurringInvoiceRow): boolean {
  const kept = recurringRevision(held, recurringValues(held));
  return partKeptAs(
    JSON.stringify({ ...sent, paused: null, version: null }),
    JSON.stringify({ ...kept, paused: null, version: null }),
  );
}
