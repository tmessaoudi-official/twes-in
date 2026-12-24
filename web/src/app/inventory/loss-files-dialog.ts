// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  inject,
  signal,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { Feedback } from '../shared/feedback/feedback';
import { FileDrop } from '../shared/form/file-drop';
import type { FieldError } from '../shared/form/form-builder';
import { FormStep } from '../shared/form/form-step';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { WebParameters } from '../shared/build/web-parameters';
import { MomentPipe } from '../shared/i18n/format-pipes';
import { InventoryFacade } from './inventory-facade';
import type { StockLossFile } from './inventory-types';
import { ReadFailed } from '../shared/feedback/read-failed';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { refusalKey } from '../shared/errors/unknown-refusal';
import { sayRefusal } from '../shared/form/refusal-words';
import { FileRemovals } from '../shared/records/file-removals';
import { saidAlready } from '../shared/errors/said-already';
import { FileSizePipe } from '../shared/files/file-size-pipe';
import { LatestRequest } from '../shared/feedback/request-state';

export interface LossFilesDialogData {
  companyId: string;
  movementId: string;
  /** What was lost, as the movements list names it. */
  product: string;
  /** Whether this person may add a file or take one off: stock.write. Anyone who sees the loss may open its files. */
  mayWrite: boolean;
}

/**
 * The files a loss keeps — the photo of what broke, the complaint filed for a theft, a destruction certificate —
 * opened by whoever sees the movements, added and taken off by whoever writes stock. A file taken off by mistake comes
 * back with « Annuler » on the toast that says so, so nothing here asks before doing it.
 */
@Component({
  selector: 'app-loss-files-dialog',
  imports: [
    RefusalPipe,
    ReadFailed,
    MatButtonModule,
    MatDialogModule,
    TranslatePipe,
    FileDrop,
    MomentPipe,
    FileSizePipe,
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title data-testid="loss-files-title">
      {{ 'inventory.loss.files.title' | translate }}
    </h2>
    <mat-dialog-content>
      <!-- Material's own display beats a layout class on mat-dialog-content: the column is laid out inside it. -->
      <div class="flex flex-col gap-4">
        <p class="font-semibold" data-testid="loss-files-product">
          <bdi>{{ data.product }}</bdi>
        </p>
        <p class="text-sm text-on-surface-variant">{{ 'inventory.loss.files.hint' | translate }}</p>
        @if (error(); as code) {
          <app-read-failed
            testId="loss-files-error"
            retryTestId="loss-files-retry"
            [retryable]="readFailed()"
            (retry)="readAgain()"
          >
            {{ code | refusal: 'inventory.errors' }}
          </app-read-failed>
        }
        @if (files(); as list) {
          @if (list.length === 0) {
            <p data-testid="loss-files-none">{{ 'inventory.loss.files.none' | translate }}</p>
          } @else {
            <ul class="flex flex-col gap-2" data-testid="loss-files">
              @for (file of list; track file.id) {
                <li class="flex flex-wrap items-center justify-between gap-2">
                  <a
                    [href]="url(file)"
                    target="_blank"
                    rel="noopener"
                    class="underline"
                    [attr.data-testid]="'loss-file-open-' + file.name"
                  >
                    <bdi>{{ file.name }}</bdi>
                  </a>
                  <span class="text-sm text-on-surface-variant">
                    {{ file.size | fileSize }} · {{ file.createdAt | moment }}
                  </span>
                  @if (data.mayWrite) {
                    <button
                      mat-button
                      type="button"
                      (click)="detach(file)"
                      [disabled]="busy()"
                      [attr.data-testid]="'loss-file-remove-' + file.name"
                      [attr.aria-label]="
                        'inventory.loss.files.remove' | translate: { name: file.name }
                      "
                    >
                      {{ 'inventory.loss.files.remove_short' | translate }}
                    </button>
                  }
                </li>
              }
            </ul>
          }
        }
        @if (data.mayWrite) {
          <app-file-drop
            [label]="'inventory.loss.files.add' | translate"
            [accept]="fileLimits().types.join(',')"
            [maxBytes]="fileLimits().maxBytes"
            [maxFiles]="fileLimits().perSubject"
            [disabled]="busy()"
            testId="loss-files-add"
            [refused]="fileRefused()"
            [several]="attach"
          />
        }
      </div>
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="ref.close()" data-testid="loss-files-close">
        {{ 'inventory.loss.files.close' | translate }}
      </button>
    </mat-dialog-actions>
  `,
})
export class LossFilesDialog {
  protected readonly data = inject<LossFilesDialogData>(MAT_DIALOG_DATA);
  protected readonly ref = inject<MatDialogRef<LossFilesDialog>>(MatDialogRef);
  private readonly facade = inject(InventoryFacade);
  private readonly feedback = inject(Feedback);
  private readonly fileRemovals = inject(FileRemovals);
  private readonly destroyRef = inject(DestroyRef);

  /** What a file attached here may be, as the operator set it. */
  protected readonly fileLimits = inject(WebParameters).attachments;
  /** Null until read, and again when they could not be. */
  protected readonly files = signal<readonly StockLossFile[] | null>(null);
  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  protected readonly readFailed = this.facade.readFailed;
  /** Read after each file added, taken off or put back: an older answer never lists what was since taken off. */
  private readonly reads = new LatestRequest();
  private readonly translate = inject(TranslateService);
  private readonly words = new FormStep(this.translate, inject(RefusalFigures));
  /** What the API refused of the file last sent, in its words, said where files are chosen until one is kept. */
  protected readonly fileRefused = computed((): FieldError | null => {
    const refusal = this.facade.fileRefusal();
    return refusal === null ? null : this.words.wordsOf(refusal);
  });

  constructor() {
    // What the page under it shows stays its own: a refusal said here leaves with the dialog, however it is closed.
    this.destroyRef.onDestroy(() => this.facade.clearError());
    this.facade.forgetFileRefusal();
    void this.read();
  }

  protected url(file: StockLossFile): string {
    return this.facade.lossFileUrl(this.data.companyId, this.data.movementId, file.id);
  }

  protected readonly attach = async (file: File): Promise<boolean> => {
    if (!(await this.facade.attachToLoss(this.data.companyId, this.data.movementId, file)))
      return false;
    this.feedback.success('inventory.loss.files.attached', { name: file.name });
    await this.read();
    return true;
  };

  protected async detach(file: StockLossFile): Promise<void> {
    if (this.busy()) return;
    if (await this.facade.detachFromLoss(this.data.companyId, this.data.movementId, file.id)) {
      await this.fileRemovals.said(file.name, () => void this.restore(file));
      await this.read();
    }
  }

  /** Put back where it was, whether this dialog is still open or not: the toast outlives it. */
  private async restore(file: StockLossFile): Promise<void> {
    const refused = await this.facade.restoreToLoss(
      this.data.companyId,
      this.data.movementId,
      file.id,
    );
    // A failure an interceptor has said in words (the demo's refusal, a write still being made) is not said again.
    if (refused !== null && saidAlready(refused)) return;
    const reason = refused?.refusals[0];
    if (refused === null) {
      this.feedback.success('inventory.loss.files.restored', { name: file.name });
      await this.read();
    } else if (reason !== undefined) {
      sayRefusal(this.feedback, this.translate, reason);
    } else {
      const said = refusalKey('inventory.errors', refused.code);
      this.feedback.failure(said.key, said.params);
    }
  }

  /** Nothing is read once the dialog is closed: the page behind it would say a failure of that read as its own. */
  private async read(): Promise<void> {
    const open = (): boolean => !this.destroyRef.destroyed;
    if (!open()) return;
    await this.reads.take(
      () => this.facade.lossFiles(this.data.companyId, this.data.movementId, open),
      (files) => this.files.set(files),
    );
  }

  /** « Réessayer », offered only after a read failed: read again as on opening. */
  protected readAgain(): void {
    void this.read();
  }
}
