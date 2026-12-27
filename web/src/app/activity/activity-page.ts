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
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { MatButtonModule } from '@angular/material/button';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { MembersFacade } from '../company/members-facade';
import { MomentPipe } from '../shared/i18n/format-pipes';
import { DataList, DataListCell } from '../shared/list/data-list';
import type { ExportFormat } from '../shared/list/export-address';
import { heldPicks } from '../shared/list/held-picks';
import { ListExport } from '../shared/list/list-export';
import type { EmptyState, ListPickSource, ListQuery } from '../shared/list/list-types';
import { LiveChanges } from '../shared/realtime/live-changes';
import { ActivityFacade } from './activity-facade';
import { ActivityFieldsPipe } from './activity-fields-pipe';
import {
  ACTIVITY_KINDS,
  actionKey,
  activityList,
  activitySearch,
  kindKey,
  recordLink,
} from './activity-list';
import { type ActivityRow, unnamedActorKey, type ActivitySearch } from './activity-types';
import { readFailureOf } from '../shared/errors/unknown-refusal';
import { ReadFailed } from '../shared/feedback/read-failed';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { RouteGates } from '../shell/permission-guard';

/**
 * « Journal d'activité » (docs/SPEC.md § 7, 2026-09-26 23:04): what was done in the company, by whom and to which
 * record, newest first, within what the company keeps. A record that has a page of its own opens from its line.
 */
@Component({
  selector: 'app-activity-page',
  imports: [
    ReadFailed,
    RefusalPipe,
    ActivityFieldsPipe,
    MatButtonModule,
    RouterLink,
    TranslatePipe,
    DataList,
    DataListCell,
    ListExport,
    MomentPipe,
  ],
  templateUrl: './activity-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ActivityPage implements OnInit {
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  private readonly facade = inject(ActivityFacade);
  private readonly members = inject(MembersFacade);
  private readonly auth = inject(AuthFacade);
  private readonly gates = inject(RouteGates);
  private readonly router = inject(Router);

  /** The sign-in address is offered only to a reader the API sends it to. */
  protected readonly list = computed(() =>
    activityList(this.auth.hasPermission('audit.address.read')),
  );
  protected readonly rows = this.facade.rows;
  protected readonly total = this.facade.total;
  protected readonly error = this.facade.error;
  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  /** What the list says before it holds anything. */
  protected readonly emptyState: EmptyState = { icon: 'history', title: 'activity.none' };
  protected readonly actionKey = actionKey;
  protected readonly unnamedActorKey = unnamedActorKey;
  protected readonly kindKey = kindKey;
  /** Where a line's record opens, or null: it has no page, or one this reader may not open, the journal naming them all. */
  protected openableRecord(row: ActivityRow): unknown[] | null {
    const link = recordLink(row);
    return link !== null && this.gates.opens(link) ? link : null;
  }

  protected readonly rowTestId = (row: { id: string }): string => `activity-${row.id}`;

  /** Who did it is picked among the members, for a reader allowed to see them. */
  protected readonly pickSources: Readonly<Record<string, ListPickSource>> = {
    actor: heldPicks(() => this.people()),
  };

  /** Why the members could not be read: the « who » filter would find nobody, as if nobody bore the name. */
  protected readonly membersUnread = computed(() =>
    this.members.readFailed() ? readFailureOf(this.members.error()) : null,
  );

  /** One record's history, when its « Historique » sent the reader here: `?record=<id>`. */
  protected readonly record = signal(
    recordOf(inject(ActivatedRoute).snapshot.queryParamMap.get('record')),
  );
  private query: ListQuery | null = null;
  private search: ActivitySearch | null = null;
  private readonly searched = signal<ActivitySearch | null>(null);
  protected readonly exporter = computed(() => {
    const companyId = this.company()?.id;
    const search = this.searched();
    return companyId && search !== null
      ? (format: ExportFormat) => this.facade.exportUrl(companyId, search, format)
      : null;
  });

  ngOnInit(): void {
    const companyId = this.company()?.id;
    if (!companyId) return;
    this.readMembers();
    // Every change is written in the journal under the kind of what it changed.
    this.live.reloadOn(
      ACTIVITY_KINDS,
      async () => {
        if (this.search !== null) await this.facade.loadPage(companyId, this.search);
      },
      this.destroyRef,
    );
  }

  protected readMembers(): void {
    const companyId = this.company()?.id;
    if (companyId && this.auth.hasPermission('user.read')) void this.members.load(companyId);
  }

  protected onQuery(query: ListQuery): void {
    const companyId = this.company()?.id;
    if (!companyId) return;
    this.query = query;
    this.search = activitySearch(query, this.record());
    this.searched.set(this.search);
    void this.facade.loadPage(companyId, this.search);
  }

  /** Back to the whole journal, under the filters already chosen. */
  protected everyRecord(): void {
    this.record.set(null);
    void this.router.navigate([], {
      queryParams: { record: null },
      queryParamsHandling: 'merge',
      replaceUrl: true,
    });
    if (this.query !== null) this.onQuery(this.query);
  }

  private people() {
    return this.members
      .members()
      .filter((member) => member.status === 'joined')
      .map((member) => ({ id: member.userId, code: member.email, name: member.displayName }));
  }
}

const ID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

/** A record id an address names, or null for none or for anything that is not one. */
function recordOf(value: string | null): string | null {
  return value !== null && ID.test(value) ? value : null;
}
