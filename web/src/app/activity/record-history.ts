// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  inject,
  input,
  OnInit,
  signal,
  untracked,
} from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { MomentPipe } from '../shared/i18n/format-pipes';
import { TextsParts } from '../shared/i18n/texts-part';
import { LiveChanges } from '../shared/realtime/live-changes';
import { ActivityApi, ActivityRefused } from './activity-api';
import { ActivityFieldsPipe } from './activity-fields-pipe';
import { actionKey } from './activity-list';
import { ACTIVITY_TEXTS } from './activity-texts';
import {
  unnamedActorKey,
  type ActivityError,
  type ActivityRow,
  type ActivitySearch,
} from './activity-types';
import { ReadFailed } from '../shared/feedback/read-failed';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { saidAlready } from '../shared/errors/said-already';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** How many of a record's latest entries its « Historique » shows; the journal holds the rest. */
export const HISTORY_SIZE = 20;

/**
 * A record's « Historique » (docs/SPEC.md § 7, 2026-09-26 23:04): its latest entries in the company's journal, newest
 * first, for a reader holding audit.read; the journal, narrowed to the record, holds the rest.
 */
@Component({
  selector: 'app-record-history',
  imports: [ReadFailed, RefusalPipe, ActivityFieldsPipe, RouterLink, TranslatePipe, MomentPipe],
  template: `
    @if (error(); as code) {
      <app-read-failed
        testId="record-history-error"
        retryTestId="record-history-retry"
        (retry)="readAgain()"
      >
        {{ code | refusal: 'activity.errors' }}
      </app-read-failed>
    } @else if (rows()?.length === 0) {
      <p class="text-on-surface-variant" data-testid="record-history-empty">
        {{ 'activity.history.none' | translate }}
      </p>
    } @else if (rows(); as entries) {
      <ol class="flex flex-col gap-2" data-testid="record-history">
        @for (row of entries; track row.id) {
          <li class="flex flex-wrap gap-x-2" data-testid="record-history-entry">
            <span class="text-on-surface-variant tabular-nums">{{ row.at | moment }}</span>
            <span class="font-medium"
              ><bdi>{{ row.actorName ?? (unnamedActorKey(row) | translate) }}</bdi></span
            >
            @if (actionKey(row.action); as key) {
              <span>{{ key | translate }}</span>
            } @else {
              <code>{{ row.action }}</code>
            }
            @if (row.fields.length > 0) {
              <!-- value-direction: a text in the screen's language, which reads in the screen's direction -->
              <span class="text-on-surface-variant"
                >({{ row.fields | activityFields: kind() }})</span
              >
            }
          </li>
        }
      </ol>
    }
    <a
      class="underline"
      routerLink="/company/activity"
      [queryParams]="{ kind: kind(), record: recordId() }"
      data-testid="record-history-all"
    >
      {{ 'activity.history.all' | translate }}
    </a>
  `,
  host: { class: 'flex flex-col gap-4' },
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class RecordHistory implements OnInit {
  private readonly api = inject(ActivityApi);
  private readonly auth = inject(AuthFacade);
  private readonly live = inject(LiveChanges);
  private readonly texts = inject(TextsParts);
  private readonly destroyRef = inject(DestroyRef);

  /** The kind of record, as the journal names it: `customer`, `invoice`. */
  readonly kind = input.required<string>();
  readonly recordId = input.required<string>();

  /** Null until the journal answered for this record: « rien » is said of what was read. */
  protected readonly rows = signal<readonly ActivityRow[] | null>(null);
  /** Why the journal could not be read, as it said it: only a lost connection is said as one. */
  protected readonly error = signal<ActivityError | UnknownRefusal | null>(null);
  protected readonly actionKey = actionKey;
  protected readonly unnamedActorKey = unnamedActorKey;
  private readonly companyId = computed(() => this.auth.me()?.company?.id ?? null);
  private request = 0;

  constructor() {
    effect(() => {
      const companyId = this.companyId();
      const kind = this.kind();
      const recordId = this.recordId();
      untracked(() => {
        this.rows.set(null);
        this.error.set(null);
        void this.load(companyId, kind, recordId);
      });
    });
  }

  /** A change to the record, by someone else, is a new line of its history. */
  ngOnInit(): void {
    // Drawn on every record's page: opened here rather than by each route, and said once they arrive.
    void this.texts.open(ACTIVITY_TEXTS);
    this.live.reloadOn(
      [this.kind()],
      () => this.load(this.companyId(), this.kind(), this.recordId()),
      this.destroyRef,
    );
  }

  /** « Réessayer »: the history read as on opening. */
  protected readAgain(): void {
    void this.load(this.companyId(), this.kind(), this.recordId());
  }

  private async load(companyId: string | null, kind: string, recordId: string): Promise<void> {
    if (companyId === null) return;
    const request = ++this.request;
    const search: ActivitySearch = {
      page: 1,
      itemsPerPage: HISTORY_SIZE,
      q: '',
      actorIds: [],
      entityTypes: [kind],
      entityId: recordId,
      intervals: {},
      direction: 'desc',
    };
    try {
      const page = await this.api.entries(companyId, search);
      if (request !== this.request) return;
      this.rows.set(page.rows);
      this.error.set(null);
    } catch (error) {
      if (request !== this.request || saidAlready(error)) return;
      this.error.set(error instanceof ActivityRefused ? error.code : failureOf(error));
    }
  }
}
