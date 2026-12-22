// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  effect,
  inject,
  input,
  signal,
  untracked,
} from '@angular/core';
import { TranslatePipe } from '@ngx-translate/core';
import { LatestRequest } from '../shared/feedback/request-state';
import { AmountPipe } from '../shared/i18n/format-pipes';
import { LiveChanges } from '../shared/realtime/live-changes';
import { DeliveryNotesFacade } from './delivery-notes-facade';
import type { DeliveryNoteCredit } from './delivery-notes-types';

/**
 * Says so when delivering a note would take its customer past their credit limit (docs/SPEC.md § 7). It warns and
 * never blocks: the person delivering decides. When the position could not be read it says the limit was not checked,
 * rather than nothing, which would read as « within the limit ». Read again whenever what the answer depends on changes:
 * the note's customer, total or status, and what that customer owes or may owe.
 */
@Component({
  selector: 'app-delivery-note-credit-notice',
  imports: [TranslatePipe, AmountPipe],
  template: `
    @if (credit(); as c) {
      @if (c.over) {
        <p role="alert" class="text-error" data-testid="delivery-note-credit-over">
          {{
            'delivery_notes.credit_over'
              | translate
                : {
                    owed: c.owed | amount: scale(),
                    total: c.noteTotal | amount: scale(),
                    limit: c.limit | amount: scale(),
                    currency: currency(),
                  }
          }}
        </p>
      }
    } @else if (credit() === null) {
      <p class="text-sm text-on-surface-variant" data-testid="delivery-note-credit-unchecked">
        {{ 'delivery_notes.credit_unchecked' | translate }}
      </p>
    }
  `,
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DeliveryNoteCreditNotice {
  private readonly facade = inject(DeliveryNotesFacade);

  readonly companyId = input.required<string>();
  readonly noteId = input.required<string>();
  /** Whose limit it is: the former customer's answer says nothing of this one. */
  readonly customerId = input.required<string>();
  /** Only here to read again when the note changes. */
  readonly status = input.required<string>();
  readonly total = input.required<string>();
  readonly currency = input.required<string>();
  readonly scale = input.required<number>();

  /** The position; null when it could not be read, which is said, since the warning exists to stop a delivery. */
  protected readonly credit = signal<DeliveryNoteCredit | null | undefined>(undefined);
  private readonly requests = new LatestRequest();

  constructor() {
    effect(() => {
      const companyId = this.companyId();
      const noteId = this.noteId();
      this.customerId();
      this.status();
      this.total();
      untracked(() => void this.read(companyId, noteId));
    });
    effect(() => {
      this.noteId();
      this.customerId();
      untracked(() => this.credit.set(undefined));
    });
    // An invoice issued, a payment recorded (said as its invoice's change) or a limit moved changes what is left of it.
    inject(LiveChanges).reloadOn(
      ['invoice', 'customer'],
      () => this.read(this.companyId(), this.noteId()),
      inject(DestroyRef),
    );
  }

  /** Only the latest question's answer is kept, as for every read that a change can send twice. */
  private async read(companyId: string, noteId: string): Promise<void> {
    await this.requests.take(
      () => this.facade.credit(companyId, noteId),
      (credit) => this.credit.set(credit),
    );
  }
}
