// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  inject,
  OnInit,
} from '@angular/core';
import { LiveChanges } from '../shared/realtime/live-changes';
import { MatSlideToggleChange, MatSlideToggleModule } from '@angular/material/slide-toggle';
import { Router } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { CompanySecurityFacade } from './company-security-facade';
import { Feedback } from '../shared/feedback/feedback';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { ReadFailed } from '../shared/feedback/read-failed';

/**
 * The company's sign-in requirements, two switches: whether every member needs a second factor, and whether a passkey
 * is offered to enter the company. Turning the first on while this very account has none sends it to set one up, since
 * nothing else will work for it until then.
 */
@Component({
  selector: 'app-company-security-page',
  imports: [ReadFailed, RefusalPipe, MatSlideToggleModule, TranslatePipe],
  templateUrl: './company-security-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CompanySecurityPage implements OnInit {
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  private readonly facade = inject(CompanySecurityFacade);
  private readonly feedback = inject(Feedback);
  private readonly auth = inject(AuthFacade);
  private readonly router = inject(Router);

  protected readonly security = this.facade.security;
  protected readonly passkeyEntry = this.facade.passkeyEntry;
  /** The installation lets anyone sign in with a passkey: only then has the company a say in it. */
  protected readonly passkeysOffered = computed(
    () => this.auth.me()?.mfa.passkeySignInAllowed === true,
  );
  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  protected readonly readFailed = this.facade.readFailed;
  protected readonly company = computed(() => this.auth.me()?.company ?? null);

  /** « Réessayer », offered only after a read failed: read again as on opening. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId) void this.facade.load(companyId);
  }

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId) {
      // The company's settings hear `setting`: a passkey entry another owner changed is read again.
      this.live.reloadOn(
        ['company', 'setting'],
        () => this.facade.load(companyId),
        this.destroyRef,
      );
      await this.facade.load(companyId);
    }
  }

  protected async toggle(change: MatSlideToggleChange): Promise<void> {
    const companyId = this.company()?.id;
    // The switch says what is so until the change is saved, which may first wait for a proof of who is at the screen;
    // the saved value then moves it.
    change.source.checked = this.security()?.mfaRequired ?? false;
    if (!companyId || this.busy()) return;
    if (!(await this.facade.requireSecondFactor(companyId, change.checked))) return;
    if (this.auth.needsEnrolment()) {
      await this.router.navigateByUrl('/two-factor');
      return;
    }
    this.feedback.success('company.security.saved');
  }

  protected async togglePasskeys(change: MatSlideToggleChange): Promise<void> {
    const companyId = this.company()?.id;
    // The switch says what is so until the change is saved; the saved value then moves it.
    change.source.checked = this.passkeyEntry()?.on ?? false;
    if (!companyId || this.busy()) return;
    if (await this.facade.takePasskeys(companyId, change.checked))
      this.feedback.success('company.security.saved');
  }
}
