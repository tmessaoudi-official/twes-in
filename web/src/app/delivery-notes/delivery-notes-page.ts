// SPDX-License-Identifier: AGPL-3.0-or-later

import { withdrawn } from '../shared/theme/lifecycle-tones';
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  inject,
  OnInit,
  signal,
} from '@angular/core';
import { LiveChanges } from '../shared/realtime/live-changes';
import { MatButtonModule } from '@angular/material/button';
import { RouterLink } from '@angular/router';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { AmountPipe, DayPipe } from '../shared/i18n/format-pipes';
import { DataList, DataListCell, DataListSelection } from '../shared/list/data-list';
import type { ExportFormat } from '../shared/list/export-address';
import { ListExport } from '../shared/list/list-export';
import type { StatusTone } from '../shared/theme/accent-theme';
import { StatusBadge } from '../shared/ui/status-badge';
import type { PickAsked } from '../shared/form/pick-api';
import type {
  EmptyState,
  ListDescriptor,
  ListFacetCounts,
  ListPickSource,
  ListQuery,
} from '../shared/list/list-types';
import { keyName } from '../shared/actions/shortcuts-sheet';
import { SettingsFacade } from '../shared/settings/settings-facade';
import { PRESENTATION } from '../shared/settings/settings-registry';
import {
  DELIVERY_NOTES_LIST,
  type DeliveryNoteListRow,
  deliveryNoteListRows,
  deliveryNoteSearch,
} from './delivery-note-forms';
import { DeliveryNoteBulk } from './delivery-note-bulk';
import { DeliveryNotesFacade } from './delivery-notes-facade';
import { RefusalLine } from '../shared/documents/refusal-line';
import { RefusalFigures } from '../shared/form/refusal-figures';
import {
  DELIVERY_NOTE_STATUS_TONES,
  DELIVERY_NOTE_STATUS_STAGES,
  type DeliveryNoteSearch,
  type DeliveryNoteStatus,
  invoicedUndelivered,
} from './delivery-notes-types';

/** The delivery notes of the company being worked in. */
@Component({
  selector: 'app-delivery-notes-page',
  imports: [
    MatButtonModule,
    RouterLink,
    TranslatePipe,
    AmountPipe,
    DayPipe,
    DataList,
    DataListCell,
    DataListSelection,
    DeliveryNoteBulk,
    ListExport,
    StatusBadge,
  ],
  templateUrl: './delivery-notes-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DeliveryNotesPage implements OnInit {
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  private readonly facade = inject(DeliveryNotesFacade);
  private readonly auth = inject(AuthFacade);

  /**
   * Rows are selected only where something can be done with them: « Facturer » several notes at once, for whoever may
   * draft an invoice while invoices are on.
   */
  protected readonly list = computed((): ListDescriptor<DeliveryNoteListRow> =>
    this.mayInvoice()
      ? {
          ...DELIVERY_NOTES_LIST,
          selection: {
            countKey: 'delivery_notes.selected',
            labelOf: (row) =>
              row.number === null
                ? { key: 'delivery_notes.select_draft', params: { customer: row.customer } }
                : null,
          },
        }
      : DELIVERY_NOTES_LIST,
  );
  protected readonly mayInvoice = computed(
    () => this.auth.hasModule('invoices') && this.auth.hasPermission('invoice.write'),
  );
  /** The rows ticked on the page shown, by id: what the selection bar's « Facturer » acts on. */
  protected readonly selected = signal<readonly string[]>([]);
  /** A list cell's row is untyped, so the tone is looked up through a typed function. */
  protected readonly struckOf = (status: DeliveryNoteStatus): boolean =>
    withdrawn(DELIVERY_NOTE_STATUS_STAGES[status]);
  protected readonly toneOf = (status: DeliveryNoteStatus): StatusTone =>
    DELIVERY_NOTE_STATUS_TONES[status];
  /** An invoiced note whose goods nobody recorded leaving says so where its delivery day would be. */
  protected readonly undelivered = (row: DeliveryNoteListRow): boolean => invoicedUndelivered(row);
  protected readonly rows = computed(() => deliveryNoteListRows(this.facade.notes()));
  protected readonly scale = computed(() => this.facade.options()?.currencyScale ?? null);
  protected readonly total = this.facade.total;
  protected readonly error = this.facade.error;
  /** A row's step refused for its note's state (cancelling one invoiced since) said in its reason's words. */
  protected readonly refusalLine = new RefusalLine(
    this.facade.refusals,
    'delivery_notes.errors.',
    inject(TranslateService),
    inject(RefusalFigures),
  );
  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  /** What the list says before it holds anything, offering the page's own create action where it is offered. */
  protected readonly emptyState = computed<EmptyState>(() => ({
    icon: 'local_shipping',
    title: 'delivery_notes.none',
    sentence: 'delivery_notes.none_sentence',
    action: {
      id: 'create',
      label: 'delivery_notes.add',
      icon: 'add',
      link: ['/delivery-notes/new'],
      shown: this.mayWrite() && this.company() !== null,
    },
  }));
  protected readonly mayWrite = computed(() => this.auth.hasPermission('delivery_note.write'));
  protected readonly rowTestId = (row: DeliveryNoteListRow): string => `delivery-note-${row.id}`;
  /** What each status chip would list, as the API counted it. */
  protected readonly facetCounts = computed((): ListFacetCounts | null => {
    const counts = this.facade.statusCounts();
    return counts === null ? null : { status: { total: counts.all, options: counts.statuses } };
  });
  /** Where the « Filtres » panel finds a customer to narrow by, and names the ones an address holds. */
  protected readonly pickSources: Readonly<Record<string, ListPickSource>> = {
    customer: {
      search: (words) => this.pickCustomers({ words }),
      byIds: (ids) => this.pickCustomers({ ids }),
    },
  };
  private async pickCustomers(asked: PickAsked) {
    const companyId = this.company()?.id;
    if (!companyId) return [];
    const found = await this.facade.pickCustomers(companyId, asked);
    return (
      found?.map((customer) => ({
        id: customer.id,
        code: customer.number,
        name: customer.name,
      })) ?? null
    );
  }
  /** The person's key for a new note, named on the button. */
  protected readonly newKey = computed(() => this.keys().new);
  protected readonly keyName = keyName;
  private readonly keys = inject(SettingsFacade).value(PRESENTATION.shortcuts);

  /** What the list last asked the API for; the page is not read until the list has said what it wants. */
  private search: DeliveryNoteSearch | null = null;
  private readonly searched = signal<DeliveryNoteSearch | null>(null);
  /** What the list shows now, as a file: null until the list has asked for its first page. */
  protected readonly exporter = computed(() => {
    const companyId = this.company()?.id;
    const search = this.searched();
    return companyId && search !== null
      ? (format: ExportFormat) => this.facade.exportUrl(companyId, search, format)
      : null;
  });

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId) {
      this.live.reloadOn(
        ['delivery_note', 'customer', 'invoice'],
        () => this.reload(companyId),
        this.destroyRef,
      );
      await this.facade.loadListContext(companyId);
    }
  }

  protected onQuery(query: ListQuery): void {
    const companyId = this.company()?.id;
    if (!companyId) return;
    this.search = deliveryNoteSearch(query);
    this.searched.set(this.search);
    void this.facade.loadPage(companyId, this.search);
    void this.facade.loadStatusCounts(companyId, this.search);
  }

  private async reload(companyId: string): Promise<void> {
    await Promise.all([
      this.facade.loadListContext(companyId),
      this.search === null ? Promise.resolve() : this.facade.loadPage(companyId, this.search),
      this.search === null
        ? Promise.resolve()
        : this.facade.loadStatusCounts(companyId, this.search),
    ]);
  }
}
