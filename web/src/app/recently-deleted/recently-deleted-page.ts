// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  inject,
  type OnInit,
  signal,
} from '@angular/core';
import { TranslatePipe } from '@ngx-translate/core';
import { DurationPipe, DurationWords } from '../shared/i18n/duration-pipe';
import { AuthFacade } from '../auth/auth-facade';
import type { ReadFailure } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';
import { MomentPipe } from '../shared/i18n/format-pipes';
import { LiveChanges } from '../shared/realtime/live-changes';
import { DELETABLE_SUBJECTS, RecordDeletes } from '../shared/records/record-deletes';
import { RecordRemovalsApi, type RecordRemoval } from '../shared/records/record-removals-api';
import { RemovedFilesApi, type RemovedFile } from '../shared/records/removed-files-api';
import { DataList, DataListCell } from '../shared/list/data-list';
import type { EmptyState, ListDescriptor } from '../shared/list/list-types';
import { LatestRequest } from '../shared/feedback/request-state';

/** The record removal's own kind: a delete that became final leaves the list. */
const REMOVAL_KIND = 'record_removal';

/**
 * What a file is taken off and put back as, beyond the deletable subjects: a loss's proofs are said as its stock
 * movement, a logo as its company.
 */
const FILE_KINDS = ['stock_movement', 'company'] as const;

/** A row of the bin: records deleted, merged or taken by an import undone, or a file taken off a record. */
export type BinRow =
  | { readonly kind: 'removal'; readonly id: string; readonly removal: RecordRemoval }
  | { readonly kind: 'file'; readonly id: string; readonly file: RemovedFile };

/** What the restore of a removal is called: a delete is put back, a merge undone, an undone import restored. */
const RESTORE_LABELS: Record<RecordRemoval['kind'], string> = {
  delete: 'records.recent.restore',
  merge: 'records.recent.undo_merge',
  import: 'records.recent.redo_import',
};

/**
 * « Récemment supprimés »: every delete and merge still restorable, and every file taken off a record, of what the
 * person may write, the newest first. A file goes back through its record's own restore. A
 * delete is put back whole, as it was, and a merge undone, until its day is out; the API keeps the rest from the
 * person, so this only lists. It can grow long after an import undone or a busy day, so it is the shared list, sorted,
 * searched by what was taken and paged as every such list is.
 */
@Component({
  selector: 'app-recently-deleted-page',
  imports: [DataList, DataListCell, MomentPipe, TranslatePipe, DurationPipe],
  templateUrl: './recently-deleted-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class RecentlyDeletedPage implements OnInit {
  /** How long a delete stays here, the working company's window, never a fixed hour. */
  protected readonly durations = inject(DurationWords);
  private readonly api = inject(RecordRemovalsApi);
  private readonly deletes = inject(RecordDeletes);
  private readonly auth = inject(AuthFacade);
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);

  private readonly files = inject(RemovedFilesApi);

  /** Null until the first read answers. */
  protected readonly rows = signal<readonly BinRow[] | null>(null);
  /** Why the last read failed: the list then says it in place of rows it can no longer vouch for. */
  protected readonly failure = signal<ReadFailure | null>(null);
  protected readonly failed = computed(() => this.failure() !== null);
  /** The delete being put back: every button waits for it, so no second restore starts meanwhile. */
  protected readonly restoring = signal<string | null>(null);

  protected readonly list: ListDescriptor<BinRow> = {
    id: 'record-removals',
    rowId: (row) => row.id,
    defaultSort: { column: 'removedAt', direction: 'desc' },
    cardTitle: 'what',
    cardSubtitle: ['removedAt', 'until'],
    columns: [
      {
        id: 'what',
        label: 'records.recent.columns.what',
        // What a search finds: every record it took and the one a merge kept, or the file and its record.
        value: (row) =>
          row.kind === 'file'
            ? [row.file.name, row.file.parentLabel ?? ''].join(' ')
            : [...row.removal.items.map((item) => item.label), row.removal.kept?.label ?? ''].join(
                ' ',
              ),
        sortable: false,
        wraps: true,
        priority: 'high',
      },
      {
        id: 'removedAt',
        label: 'records.recent.columns.removed_at',
        value: (row) => (row.kind === 'file' ? row.file.removedAt : row.removal.removedAt),
        sortable: true,
      },
      {
        id: 'until',
        label: 'records.recent.columns.until',
        value: (row) => (row.kind === 'file' ? row.file.effectiveAt : row.removal.effectiveAt),
        sortable: true,
        priority: 'high',
      },
    ],
    actions: [
      {
        id: 'restore',
        label: 'records.recent.restore',
        labelOf: (row) =>
          row.kind === 'file' ? 'records.recent.restore' : RESTORE_LABELS[row.removal.kind],
        icon: 'undo',
        disabled: () => this.restoring() !== null,
        run: (row) => void this.restore(row),
      },
    ],
  };
  protected readonly rowTestId = (row: BinRow): string =>
    row.kind === 'file' ? `removed-file-${row.id}` : `removal-${row.id}`;
  /** Nothing is created here: a list empties as its deletes become final, so it offers no action. */
  protected readonly emptyState: EmptyState = { icon: 'history', title: 'records.recent.none' };

  async ngOnInit(): Promise<void> {
    const companyId = this.auth.me()?.company?.id;
    if (!companyId) return;
    this.live.reloadOn(
      [REMOVAL_KIND, ...DELETABLE_SUBJECTS, ...FILE_KINDS],
      () => this.load(companyId),
      this.destroyRef,
    );
    await this.load(companyId);
  }

  protected async restore(row: BinRow): Promise<void> {
    const companyId = this.auth.me()?.company?.id;
    if (!companyId) return;
    this.restoring.set(row.id);
    try {
      // The toast says what came back or why not. Read again either way: a refusal may mean its day ran out meanwhile.
      if (row.kind === 'file') await this.deletes.restoreFile(row.file);
      else await this.deletes.restore(companyId, row.removal);
      await this.load(companyId);
    } finally {
      this.restoring.set(null);
    }
  }

  /** « Réessayer »: the list read as on opening. */
  protected readAgain(): void {
    const companyId = this.auth.me()?.company?.id;
    if (companyId) void this.load(companyId);
  }

  /** Read again after each thing put back: an older answer never lists it once more. */
  private readonly reads = new LatestRequest();

  private async load(companyId: string): Promise<void> {
    try {
      await this.reads.take(
        () => Promise.all([this.api.pending(companyId), this.files.pending(companyId)]),
        ([removals, files]) => {
          this.rows.set([
            ...removals.map((removal): BinRow => ({ kind: 'removal', id: removal.id, removal })),
            ...files.map((file): BinRow => ({ kind: 'file', id: file.id, file })),
          ]);
          this.failure.set(null);
        },
      );
    } catch (error) {
      this.failure.set(failureOf(error));
    }
  }
}
