// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  inject,
  type OnInit,
  signal,
} from '@angular/core';
import { TranslatePipe } from '@ngx-translate/core';
import { DurationPipe, DurationWords } from '../shared/i18n/duration-pipe';
import { AuthFacade } from '../auth/auth-facade';
import { MomentPipe } from '../shared/i18n/format-pipes';
import { LiveChanges } from '../shared/realtime/live-changes';
import { DELETABLE_SUBJECTS, RecordDeletes } from '../shared/records/record-deletes';
import { RecordRemovalsApi, type RecordRemoval } from '../shared/records/record-removals-api';
import { DataList, DataListCell } from '../shared/list/data-list';
import type { EmptyState, ListDescriptor } from '../shared/list/list-types';

/** The record removal's own kind: a delete that became final leaves the list. */
const REMOVAL_KIND = 'record_removal';

/** What the restore of a removal is called: a delete is put back, a merge undone, an undone import restored. */
const RESTORE_LABELS: Record<RecordRemoval['kind'], string> = {
  delete: 'records.recent.restore',
  merge: 'records.recent.undo_merge',
  import: 'records.recent.redo_import',
};

/**
 * « Récemment supprimés »: every delete and merge still restorable, of what the person may write, the newest first. A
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

  /** Null until the first read answers. */
  protected readonly removals = signal<readonly RecordRemoval[] | null>(null);
  /** A read that failed: the list then shows its failure in place of rows it can no longer vouch for. */
  protected readonly failed = signal(false);
  /** The delete being put back: every button waits for it, so no second restore starts meanwhile. */
  protected readonly restoring = signal<string | null>(null);

  protected readonly list: ListDescriptor<RecordRemoval> = {
    id: 'record-removals',
    rowId: (removal) => removal.id,
    defaultSort: { column: 'removedAt', direction: 'desc' },
    cardTitle: 'what',
    cardSubtitle: ['removedAt', 'until'],
    columns: [
      {
        id: 'what',
        label: 'records.recent.columns.what',
        // What a search finds: every record it took, and the one a merge kept.
        value: (removal) =>
          [...removal.items.map((item) => item.label), removal.kept?.label ?? ''].join(' '),
        sortable: false,
        wraps: true,
        priority: 'high',
      },
      {
        id: 'removedAt',
        label: 'records.recent.columns.removed_at',
        value: (removal) => removal.removedAt,
        sortable: true,
      },
      {
        id: 'until',
        label: 'records.recent.columns.until',
        value: (removal) => removal.effectiveAt,
        sortable: true,
        priority: 'high',
      },
    ],
    actions: [
      {
        id: 'restore',
        label: 'records.recent.restore',
        labelOf: (removal) => RESTORE_LABELS[removal.kind],
        icon: 'undo',
        disabled: () => this.restoring() !== null,
        run: (removal) => void this.restore(removal),
      },
    ],
  };
  protected readonly rowTestId = (removal: RecordRemoval): string => `removal-${removal.id}`;
  /** Nothing is created here: a list empties as its deletes become final, so it offers no action. */
  protected readonly emptyState: EmptyState = { icon: 'history', title: 'records.recent.none' };

  async ngOnInit(): Promise<void> {
    const companyId = this.auth.me()?.company?.id;
    if (!companyId) return;
    this.live.reloadOn(
      [REMOVAL_KIND, ...DELETABLE_SUBJECTS],
      () => this.load(companyId),
      this.destroyRef,
    );
    await this.load(companyId);
  }

  protected async restore(removal: RecordRemoval): Promise<void> {
    const companyId = this.auth.me()?.company?.id;
    if (!companyId) return;
    this.restoring.set(removal.id);
    try {
      // The toast says what came back or why not. Read again either way: a refusal may mean its day ran out meanwhile.
      await this.deletes.restore(companyId, removal);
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

  private async load(companyId: string): Promise<void> {
    try {
      this.removals.set(await this.api.pending(companyId));
      this.failed.set(false);
    } catch {
      this.failed.set(true);
    }
  }
}
