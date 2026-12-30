// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  inject,
  OnInit,
  signal,
  viewChild,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { MatDialog } from '@angular/material/dialog';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import type { ActionConfirm } from '../shared/actions/screen-action';
import { Feedback } from '../shared/feedback/feedback';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { buildFormGroup } from '../shared/form/form-builder';
import { sayRefusal } from '../shared/form/refusal-words';
import { unsavedChanges } from '../shared/form/dirty-count';
import type { FormValues } from '../shared/form/form-types';
import { dayKey } from '../shared/i18n/format';
import { FormatFacade } from '../shared/i18n/format-facade';
import { AmountPipe, DayPipe } from '../shared/i18n/format-pipes';
import { LiveChanges } from '../shared/realtime/live-changes';
import { declaredPayment, paymentForm, paymentFormValues } from './subscription-forms';
import { SubscriptionFacade } from './subscription-facade';
import { ReadFailed } from '../shared/feedback/read-failed';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { ConfirmDialog } from '../shared/ui/confirm-dialog';
import type { PaymentRow } from './subscription-types';

/**
 * The company's own subscription page: where it stands, what it costs, and the payments it declared. It is reachable
 * whatever the subscription says — a locked company reaches nothing else, and this is the way out (docs/SPEC.md § 7,
 * 2026-09-17). Nothing here takes money: the company says it paid, and an operator confirms it; typed wrong, it is
 * withdrawn while it waits and the right one declared.
 */
@Component({
  selector: 'app-subscription-page',
  imports: [
    RefusalPipe,
    ReadFailed,
    AmountPipe,
    DayPipe,
    MatButtonModule,
    MatCardModule,
    TranslatePipe,
    DescriptorForm,
  ],
  templateUrl: './subscription-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SubscriptionPage implements OnInit {
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  private readonly facade = inject(SubscriptionFacade);
  private readonly feedback = inject(Feedback);
  private readonly auth = inject(AuthFacade);
  private readonly dialog = inject(MatDialog);
  private readonly format = inject(FormatFacade);
  private readonly translate = inject(TranslateService);

  protected readonly subscription = this.facade.subscription;
  protected readonly managed = this.facade.managed;
  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  protected readonly readFailed = this.facade.readFailed;
  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  protected readonly declaring = signal(false);
  protected readonly descriptor = paymentForm();
  private readonly paymentForm = viewChild(DescriptorForm);
  /** Keyed on nothing the API answers, so what is typed survives a reload that changes the standing. */
  protected readonly form = computed(() => (this.declaring() ? this.group : null));

  /** What the form holds before anything is typed: its day is today's, taken again once a payment is declared. */
  private readonly blank = signal(paymentFormValues(this.company()?.timezone));
  private readonly group = buildFormGroup(paymentForm(), this.blank());
  /** A payment typed and not declared: leaving or reloading would lose it, so the page is held while it is there. */
  protected readonly changes = unsavedChanges(this.form, this.blank);

  /** What the payment is in: the subscription's currency where the terms name one, else the company's own. */
  protected readonly currency = computed(
    () => this.subscription()?.currency ?? this.company()?.currency ?? '',
  );

  /** The last day covered, in the company's own time zone: the API sends the last instant of that day. */
  protected coveredDay(moment: string): string {
    const company = this.company();
    return company === null ? '' : dayKey(moment, company.timezone);
  }

  /** « Réessayer », offered only after a read failed: read again as on opening. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId) void this.facade.load(companyId);
  }

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId) {
      this.live.reloadOn(
        ['subscription', 'payment_declaration'],
        () => this.facade.load(companyId),
        this.destroyRef,
      );
      await this.facade.load(companyId);
    }
  }

  protected declare(): void {
    this.declaring.set(true);
  }

  protected cancel(): void {
    this.declaring.set(false);
  }

  /** Asked first, since the hold it gives the company ends with it. */
  protected async withdraw(waiting: PaymentRow): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.busy()) return;
    const confirm: ActionConfirm = {
      kind: 'corrigeable',
      title: 'licensing.payment.withdraw_title',
      message: 'licensing.payment.withdraw_message',
      messageParams: {
        amount: this.format.amount(waiting.amount, null),
        currency: waiting.currency,
      },
      confirmLabel: 'licensing.payment.withdraw_confirm',
      keepLabel: 'licensing.payment.withdraw_keep',
    };
    const sure = await firstValueFrom(
      this.dialog
        .open<ConfirmDialog, ActionConfirm, boolean>(ConfirmDialog, { data: confirm })
        .afterClosed(),
    );
    if (sure !== true) return;
    if (await this.facade.withdraw(companyId, waiting.id)) {
      this.feedback.effect('licensing.payment.withdrawn', {}, 'corrigeable');
      return;
    }
    // Decided or withdrawn meanwhile by someone else: said as it is, and the page shows what became of it.
    const refusal = this.facade.refusals().find((one) => one.reason !== null);
    if (refusal === undefined) return;
    sayRefusal(this.feedback, this.translate, refusal);
    await this.facade.load(companyId);
  }

  protected async submit(values: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.busy()) return;
    const sent = JSON.stringify(this.group.getRawValue());
    if (await this.facade.declare(companyId, declaredPayment(values, this.currency()))) {
      this.feedback.success('licensing.payment.declared');
      // Typed again while it was on its way, the form holds something else than the payment just declared: it stays.
      if (JSON.stringify(this.group.getRawValue()) !== sent) return;
      this.declaring.set(false);
      this.blank.set(paymentFormValues(this.company()?.timezone));
      this.group.reset(this.blank());
    } else {
      // Each field the API refused says why under it; what no field carries is the error said above the form.
      this.paymentForm()?.showRefused(this.facade.refusals());
    }
  }
}
