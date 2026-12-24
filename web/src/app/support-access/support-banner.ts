// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  inject,
  untracked,
} from '@angular/core';
import { MatIconModule } from '@angular/material/icon';
import { Router, RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { CompanyFacade } from '../company/company-facade';
import { Feedback } from '../shared/feedback/feedback';
import { FormatFacade } from '../shared/i18n/format-facade';
import { LiveChanges } from '../shared/realtime/live-changes';

/**
 * While the owner lets the platform's support read the company, every page says so and until when: to the operator
 * reading it, that nothing they do here is kept, and to its members, that someone outside the company may be looking,
 * with the way to close it for the owner. A state of the company, so a status line, not a toast that leaves. The
 * operator leaves from it, back to the platform: done reading, nothing they open after is journalled for the owner.
 * When the owner closes it while the operator reads, the banner says so and takes them back there, rather than leaving
 * the open page to answer « introuvable ».
 */
@Component({
  selector: 'app-support-banner',
  imports: [MatIconModule, RouterLink, TranslatePipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @if (until(); as end) {
      <p
        role="status"
        class="m-0 mb-4 flex flex-wrap items-center gap-2 rounded-lg border border-outline-variant bg-surface-container-high px-4 py-2 text-on-surface"
        data-testid="support-banner"
      >
        <mat-icon aria-hidden="true">support_agent</mat-icon>
        @if (reading()) {
          <span>{{
            'support_access.banner_support' | translate: { company: company(), until: end }
          }}</span>
          <button
            type="button"
            class="font-medium text-accent-text"
            (click)="leave()"
            [disabled]="companies.switching()"
            data-testid="support-banner-leave"
          >
            {{ 'support_access.leave' | translate }}
          </button>
          @if (reason(); as said) {
            <span class="basis-full" data-testid="support-banner-reason"
              >{{ 'support_access.reason_said' | translate }} <bdi>{{ said }}</bdi></span
            >
          }
        } @else {
          <span>{{ 'support_access.banner_members' | translate: { until: end } }}</span>
          @if (owner()) {
            <a
              routerLink="/company/support-access"
              class="font-medium text-accent-text"
              data-testid="support-banner-manage"
              >{{ 'support_access.manage' | translate }}</a
            >
          }
        }
      </p>
    }
  `,
})
export class SupportBanner {
  private readonly auth = inject(AuthFacade);
  private readonly format = inject(FormatFacade);
  private readonly router = inject(Router);
  protected readonly companies = inject(CompanyFacade);
  private readonly feedback = inject(Feedback);

  protected readonly reading = computed(() => this.auth.me()?.company?.role === 'support');
  protected readonly owner = computed(() => this.auth.me()?.company?.role === 'owner');
  protected readonly company = computed(() => this.auth.me()?.company?.name ?? '');
  /** What the owner said is wrong, which the API gives only to the support reading the company. */
  protected readonly reason = computed(() => this.auth.me()?.supportAccessReason ?? null);
  protected readonly until = computed(() => {
    const until = this.auth.me()?.supportAccessUntil ?? null;
    return until === null ? null : this.format.moment(until, this.auth.me()?.company?.timezone);
  });

  /** The company last read through support's access, until the session says it is left. */
  private read: { readonly id: string; readonly name: string } | null = null;
  /**
   * How many answers of the session there were when a grant last changed, or may have while the connection was away;
   * null once one came since. Every operator hears every grant of every company, the visit's own entry included: only
   * the answer that follows says whether this company's is gone.
   */
  private grantMovedAt: number | null = null;

  constructor() {
    // The operator hears every grant on the platform's channel, and one closed while the connection was away is never
    // said again. The shell reads the session again on both: whether this grant is gone is in its answer, not asked twice.
    const live = inject(LiveChanges);
    const destroyRef = inject(DestroyRef);
    const moved = (): void => {
      this.grantMovedAt = this.auth.answers();
    };
    live.on(['support_grant'], moved, destroyRef);
    live.onReconnected(moved, destroyRef);
    effect(() => {
      const company = this.auth.me()?.company ?? null;
      const answers = this.auth.answers();
      untracked(() => this.sessionRead(company, answers));
    });
  }

  protected async leave(): Promise<void> {
    if (await this.companies.leave()) await this.router.navigateByUrl('/platform');
  }

  /**
   * The session as just read: still in the company, or never under support, it says nothing; the company gone after a
   * grant moved, the owner closed it, said once. One left here (« Quitter », another company chosen) or from another
   * tab is no owner's doing.
   */
  private sessionRead(
    company: { id: string; name: string; role: string } | null,
    answers: number,
  ): void {
    const { read } = this;
    const grantMoved = this.grantMovedAt !== null && answers > this.grantMovedAt;
    this.read = company?.role === 'support' ? { id: company.id, name: company.name } : null;
    if (grantMoved) this.grantMovedAt = null;
    if (read === null || !grantMoved || company?.id === read.id) return;
    if (this.auth.me() === null || this.companies.movedHere()) return;
    this.feedback.notice('support_access.closed_by_owner', { company: read.name });
    void this.router.navigateByUrl('/platform');
  }
}
