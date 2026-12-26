// SPDX-License-Identifier: AGPL-3.0-or-later

import { toSignal } from '@angular/core/rxjs-interop';
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  inject,
  type OnInit,
  untracked,
} from '@angular/core';
import { MatIconModule } from '@angular/material/icon';
import { ActivatedRoute, RouterLink, RouterLinkActive } from '@angular/router';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { map } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { FormatFacade } from '../shared/i18n/format-facade';
import { DataList } from '../shared/list/data-list';
import type { EmptyState, ListQuery } from '../shared/list/list-types';
import { RouteGates } from '../shell/permission-guard';
import { LiveChanges } from '../shared/realtime/live-changes';
import { WatchFacade } from './watch-facade';
import {
  hintKey,
  permittedElsewhere,
  permittedList,
  subjectView,
  withMarginBasis,
} from './watch-subjects';
import { withSessionKinds } from '../shared/session/session-kinds';
import { WATCHED_KINDS } from './watch-types';
import { watchRowView } from './watch-view';
import { ReadFailed } from '../shared/feedback/read-failed';
import { SettingsFacade } from '../shared/settings/settings-facade';
import { PRESENTATION } from '../shared/settings/settings-registry';

/**
 * One subject of « À surveiller » (docs/SPEC.md § 7, the subject pages): what to act on in it, a page at a time, each
 * row with its way in. The other subjects sit above it as a switcher with their counts, so a person goes from late
 * customers to expired lots without going back.
 */
@Component({
  selector: 'app-watch-subject-page',
  imports: [ReadFailed, DataList, MatIconModule, RouterLink, RouterLinkActive, TranslatePipe],
  templateUrl: './watch-subject-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class WatchSubjectPage implements OnInit {
  /** What the list says before it holds anything. */
  protected readonly emptyState: EmptyState = { icon: 'visibility', title: 'watch.none' };
  private readonly facade = inject(WatchFacade);
  private readonly auth = inject(AuthFacade);
  private readonly gates = inject(RouteGates);
  /** Whether the reader reads a margin as a share of the price or of the cost. */
  private readonly marginBasis = inject(SettingsFacade).value(PRESENTATION.marginBasis);
  private readonly format = inject(FormatFacade);
  private readonly translate = inject(TranslateService);
  /** Read inside `rows`, so a row's kind is said again when the language changes. */
  private readonly language = toSignal(this.translate.onLangChange, { initialValue: null });
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  private readonly route = inject(ActivatedRoute);

  protected readonly kind = toSignal(
    this.route.paramMap.pipe(map((params) => params.get('kind') ?? '')),
    {
      initialValue: '',
    },
  );
  /** The subject as this reader is offered it: an action of its table they may not do is not drawn. */
  protected readonly view = computed(() => {
    const view = subjectView(this.kind());
    return view === undefined
      ? undefined
      : {
          ...view,
          elsewhere: permittedElsewhere(view, (commands) => this.gates.opens(commands)),
          list: withMarginBasis(
            permittedList(
              view,
              (permission) => this.auth.hasPermission(permission),
              (commands) => this.gates.opens(commands),
            ),
            this.marginBasis(),
          ),
        };
  });
  /** What the subject asks of this reader, or who does it when the reader may not. */
  protected readonly hint = computed(() =>
    hintKey(this.kind(), (permission) => this.auth.hasPermission(permission)),
  );
  protected readonly summary = this.facade.summary;
  protected readonly state = this.facade.rows;
  /** Why the rows could not be read; null otherwise. */
  protected readonly rowsFailure = computed(() => {
    const state = this.state();
    return state.status === 'unavailable' ? state.failure : null;
  });
  /** This subject's count as the summary says it, or null while the summary is unread or the subject has left it. */
  protected readonly count = computed(
    () => this.summary()?.subjects.find((subject) => subject.kind === this.kind())?.count ?? null,
  );
  protected readonly switcher = computed(() =>
    (this.summary()?.subjects ?? []).filter((subject) => subjectView(subject.kind) !== undefined),
  );
  protected readonly rows = computed(() => {
    const state = this.state();
    this.language();
    return state.status === 'ready'
      ? state.page.rows.map((row, index) =>
          watchRowView(row, index, this.format, (key) => this.translate.instant(key)),
        )
      : [];
  });
  protected readonly total = computed(() => {
    const state = this.state();
    return state.status === 'ready' ? state.page.total : 0;
  });

  /** The page the table last asked for; a change elsewhere reads it again. */
  private last: ListQuery | null = null;

  constructor() {
    // Another subject's rows, or one that could not be read, are never what this one opens on.
    effect(() => {
      const kind = this.kind();
      untracked(() => this.facade.enter(kind));
    });
    // Time alone moved the summary (a draft come due, the day turning): the rows under it are read with it.
    const opened = this.facade.renewed();
    effect(() => {
      if (this.facade.renewed() === opened) return;
      untracked(() => void this.readRows());
    });
  }

  async ngOnInit(): Promise<void> {
    const companyId = this.auth.me()?.company?.id;
    if (!companyId) return;
    this.live.reloadOn(
      withSessionKinds(WATCHED_KINDS),
      () => this.reload(companyId),
      this.destroyRef,
    );
    await this.facade.load(companyId);
  }

  protected onQuery(query: ListQuery): void {
    const companyId = this.auth.me()?.company?.id;
    if (!companyId) return;
    this.last = query;
    void this.facade.loadRows(companyId, this.kind(), query.pageIndex, query.pageSize);
  }

  /** « Réessayer »: the subject and the page of rows last asked, read as on opening. */
  protected readAgain(): void {
    const companyId = this.auth.me()?.company?.id;
    if (companyId) void this.reload(companyId);
  }

  private async reload(companyId: string): Promise<void> {
    await Promise.all([this.facade.load(companyId), this.readRows()]);
  }

  /** The page of rows last asked, read again; nothing before the table asked its first. */
  private async readRows(): Promise<void> {
    const companyId = this.auth.me()?.company?.id;
    const last = this.last;
    if (companyId && last !== null)
      await this.facade.loadRows(companyId, this.kind(), last.pageIndex, last.pageSize);
  }
}
