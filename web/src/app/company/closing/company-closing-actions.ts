// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { MatDialog } from '@angular/material/dialog';
import { firstValueFrom } from 'rxjs';
import { AuthFacade } from '../../auth/auth-facade';
import type { ActionConfirm } from '../../shared/actions/screen-action';
import { saidAlready } from '../../shared/errors/said-already';
import { refusalKey } from '../../shared/errors/unknown-refusal';
import { failureOf } from '../../shared/errors/unknown-refusal-api';
import { Feedback } from '../../shared/feedback/feedback';
import { FormatFacade } from '../../shared/i18n/format-facade';
import { TextsParts } from '../../shared/i18n/texts-part';
import { StepUp } from '../../shared/step-up/step-up';
import { ConfirmDialog } from '../../shared/ui/confirm-dialog';
import { askedForProof, CompanyClosingApi, CompanyClosingRefused } from './company-closing-api';
import { COMPANY_CLOSING_TEXTS } from './company-closing-texts';

/** The company acted on: its id and its name as the question and the toast say it. */
export interface ClosedCompany {
  readonly id: string;
  readonly name: string;
}

/**
 * « Fermer l'entreprise » and « Rouvrir l'entreprise », the same from the profile, the toast and the notice a closed
 * company's members read above every page. Closing is final once the days to reopen are over, so it is asked as
 * « Définitif à terme » with the company's name typed; reopening is the undo, asked nothing. Each proves who is at the screen only when the
 * API asks, and says the dates from its answer and the session's.
 */
@Injectable({ providedIn: 'root' })
export class CompanyClosingActions {
  private readonly api = inject(CompanyClosingApi);
  private readonly auth = inject(AuthFacade);
  private readonly dialog = inject(MatDialog);
  private readonly stepUp = inject(StepUp);
  private readonly feedback = inject(Feedback);
  private readonly format = inject(FormatFacade);
  private readonly texts = inject(TextsParts);

  /** True once closed; the person stays where they are, read-only, the shell's notice saying it with « Rouvrir ». */
  async close(company: ClosedCompany): Promise<boolean> {
    await this.texts.open(COMPANY_CLOSING_TEXTS);
    if (!(await this.confirmed(company))) return false;
    try {
      const terms = await this.stepUp.retrying(
        () => this.api.closeDown(company.id),
        askedForProof,
        'company.closing.step_up',
      );
      await this.auth.refresh();
      this.feedback.effect(
        'company.closing.done',
        {
          company: company.name,
          reopen: this.format.moment(terms.reopenUntil),
          retain: this.format.day(terms.retainUntil),
        },
        'definitif_a_terme',
        { key: 'company.closing.reopen', run: () => void this.reopen(company) },
      );
      return true;
    } catch (error) {
      this.refused(error, 'company.closing.failed');
      return false;
    }
  }

  /** True once open again: the session follows, and the shell's notice goes with the closing. */
  async reopen(company: ClosedCompany): Promise<boolean> {
    await this.texts.open(COMPANY_CLOSING_TEXTS);
    try {
      await this.stepUp
        .retrying(
          () => this.api.reopen(company.id),
          askedForProof,
          'company.closing.step_up_reopen',
        )
        .catch((error: unknown) => {
          // Open already, by an earlier sending whose answer was lost or by another owner: what was asked is so.
          if (!(error instanceof CompanyClosingRefused && error.code === 'not_closed_down')) {
            throw error;
          }
        });
      await this.auth.refresh();
      this.feedback.effect('company.closing.reopened', { company: company.name }, 'corrigeable');
      return true;
    } catch (error) {
      this.refused(error, 'company.closing.reopen_failed');
      return false;
    }
  }

  private refused(error: unknown, otherwise: string): void {
    if (saidAlready(error)) return;
    const code = error instanceof CompanyClosingRefused ? error.code : 'refused';
    if (code === 'owner_only' || code === 'reopen_period_over') {
      this.feedback.failure(`company.closing.${code}`);
    } else if (code === 'refused') {
      // An answer with no words of its own is named by its code; a lost connection, said by the activity bar, is the
      // closing failing.
      const failure = failureOf(error);
      if (failure === 'network') {
        this.feedback.failure(otherwise);
      } else {
        const { key, params } = refusalKey('company.closing', failure);
        this.feedback.failure(key, params);
      }
    } else if (code !== 'step_up_required') {
      // A proof refused is said by its own dialog: the person gave it up.
      this.feedback.failure(otherwise);
    }
  }

  private async confirmed(company: ClosedCompany): Promise<boolean> {
    const confirm: ActionConfirm = {
      kind: 'definitif_a_terme',
      title: 'company.closing.confirm_title',
      message: 'company.closing.confirm_message',
      messageParams: { company: company.name },
      confirmLabel: 'company.closing.confirm',
      keepLabel: 'company.closing.keep',
      typed: { name: company.name },
    };
    return (
      (await firstValueFrom(
        this.dialog
          .open<ConfirmDialog, ActionConfirm, boolean>(ConfirmDialog, {
            data: confirm,
            autoFocus: '[data-testid="confirm-typed"]',
          })
          .afterClosed(),
      )) === true
    );
  }
}
