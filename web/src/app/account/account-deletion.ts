// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  inject,
  output,
  signal,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { Router } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { supportChannels } from '../auth/support-channels';
import { CompanyFacade } from '../company/company-facade';
import type { ActionConfirm } from '../shared/actions/screen-action';
import { saidAlready } from '../shared/errors/said-already';
import { refusalKey } from '../shared/errors/unknown-refusal';
import { Feedback } from '../shared/feedback/feedback';
import { FormatFacade } from '../shared/i18n/format-facade';
import { StepUp } from '../shared/step-up/step-up';
import { ConfirmDialog } from '../shared/ui/confirm-dialog';
import {
  AccountDeletionApi,
  AccountDeletionRefused,
  type OwnedAlone,
} from './account-deletion-api';

/** What still opens for a company the account owns alone, by what the platform holds of it. */
interface HeldCompany extends OwnedAlone {
  readonly state: 'open' | 'locked' | 'suspended';
}

const STEP_UP = 'account.deletion.step_up';

/**
 * « Supprimer mon compte »: the account closes at once and is deleted for good after the days the platform sets;
 * signing in before then takes it back, so the question calls it « Définitif à terme », asks a word typed, and the
 * toast gives the day. The only owner of a company is kept until it has another owner or is closed, and is led to
 * either, company by company; one the platform suspended opens neither, so whom to write to is said instead. An operator
 * is told at once: the API refuses their account whatever is confirmed.
 */
@Component({
  selector: 'app-account-deletion',
  imports: [MatButtonModule, MatIconModule, TranslatePipe],
  templateUrl: './account-deletion.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AccountDeletion {
  private readonly api = inject(AccountDeletionApi);
  private readonly stepUp = inject(StepUp);
  private readonly dialog = inject(MatDialog);
  private readonly auth = inject(AuthFacade);
  private readonly companies = inject(CompanyFacade);
  private readonly router = inject(Router);
  private readonly feedback = inject(Feedback);
  private readonly format = inject(FormatFacade);

  /** The account is closed, before the sign-in page opens: what is typed around this has nothing left to be saved to. */
  readonly deleted = output<void>();

  protected readonly busy = signal(false);
  /** The companies the account owns alone, once the API has named them. */
  private readonly refusedFor = signal<readonly OwnedAlone[]>([]);
  /**
   * What each still opens, as the person's own list says it: the account page reads that list and the shell reads it
   * again on every change. One it does not name keeps both ways in; one closed since, here or on another device, holds
   * the account no more.
   */
  protected readonly ownedAlone = computed<readonly HeldCompany[]>(() => {
    return this.refusedFor().flatMap((company): HeldCompany[] => {
      const listed = this.companies.companies().find((one) => one.id === company.id);
      if (listed?.status === 'closed') return [];
      if (listed !== undefined && listed.status !== 'active') {
        return [{ ...company, state: 'suspended' }];
      }
      return [{ ...company, state: listed?.access === 'locked' ? 'locked' : 'open' }];
    });
  });
  /** Whether one of them can be handed over or closed by its owner, which the refusal then asks for. */
  protected readonly someOpen = computed(() =>
    this.ownedAlone().some((company) => company.state !== 'suspended'),
  );
  /** Whether one of them waits on the platform's operators, so the ways to reach them are shown. */
  protected readonly asksContact = computed(() =>
    this.ownedAlone().some((company) => company.state !== 'open'),
  );
  protected readonly channels = computed(() => supportChannels(this.auth.me()?.support));
  protected readonly operator = signal(this.auth.isPlatformOperator());

  protected async delete(): Promise<void> {
    if (this.busy()) return;
    this.busy.set(true);
    try {
      // The proof is asked only when the API asks for it: what refuses the deletion is said before, never after a proof
      // given for nothing.
      if (!(await this.confirmed())) return;
      await this.attempt();
    } finally {
      this.busy.set(false);
    }
  }

  /** Opens the company as the working one, then the page where it is handed over. */
  protected async handOver(company: HeldCompany): Promise<void> {
    if (await this.companies.switchTo(company.id)) await this.router.navigateByUrl('/members');
  }

  /** Opens it, then where its owner closes it: its profile, or its waiting page while its subscription locks it. */
  protected async close(company: HeldCompany): Promise<void> {
    if (!(await this.companies.switchTo(company.id))) return;
    await this.router.navigateByUrl(
      company.state === 'locked' ? '/awaiting-approval' : '/company/profile',
    );
  }

  private async attempt(again = true): Promise<void> {
    try {
      const finalAt = await this.api.delete();
      this.auth.sessionEnded();
      this.deleted.emit();
      await this.router.navigateByUrl('/login');
      this.feedback.effect(
        'account.deletion.done',
        { day: this.format.day(finalAt) },
        'definitif_a_terme',
      );
    } catch (error) {
      if (saidAlready(error)) return;
      const code = error instanceof AccountDeletionRefused ? error.code : 'refused';
      // No proof, or one older than the API keeps it: asked where the person is, then the same request once more.
      if (code === 'step_up_required' && again) {
        if (await this.stepUp.request(STEP_UP)) await this.attempt(false);
      } else if (code === 'sole_owner' && error instanceof AccountDeletionRefused) {
        this.refusedFor.set(error.companies);
      } else if (code === 'platform_operator') {
        this.operator.set(true);
      } else if (typeof code === 'string') {
        this.feedback.failure('account.deletion.failed');
      } else {
        const said = refusalKey('account.deletion', code);
        this.feedback.failure(said.key, said.params);
      }
    }
  }

  private confirmed(): Promise<boolean | undefined> {
    const confirm: ActionConfirm = {
      kind: 'definitif_a_terme',
      title: 'account.deletion.confirm_title',
      message: 'account.deletion.confirm_message',
      confirmLabel: 'account.deletion.confirm',
      keepLabel: 'account.deletion.keep',
      typed: { word: 'account.deletion.typed_word' },
    };
    return firstValueFrom(
      this.dialog
        .open<ConfirmDialog, ActionConfirm, boolean>(ConfirmDialog, {
          data: confirm,
          autoFocus: '[data-testid="confirm-typed"]',
        })
        .afterClosed(),
    );
  }
}
