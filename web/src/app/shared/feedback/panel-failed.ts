// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, computed, input, output } from '@angular/core';
import { MatButton } from '@angular/material/button';
import { TranslatePipe } from '@ngx-translate/core';
import { Label } from '../a11y/label';
import { type ReadFailure, refusalKey } from '../errors/unknown-refusal';

/**
 * What a home panel says in its place when it could not be read: which panel, in its words and in its button's name,
 * since several can fail on one home, and what the API answered, by its code. `failure` is required, so no panel says
 * less by forgetting it: null says there was no answer to name.
 */
@Component({
  selector: 'app-panel-failed',
  imports: [Label, MatButton, TranslatePipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { class: 'block' },
  template: `
    @let panel = title() | translate;
    <div role="alert" class="flex flex-wrap items-center gap-2" [attr.data-testid]="testId()">
      <span class="text-error">
        {{ 'feedback.panel_failed' | translate: { panel } }}
        @if (named(); as said) {
          {{ said.key | translate: said.params }}
        }
      </span>
      <button
        mat-button
        type="button"
        (click)="retry.emit()"
        [appLabel]="'feedback.retry_panel' | translate: { panel }"
        [attr.data-testid]="retryTestId()"
      >
        {{ 'feedback.retry' | translate }}
      </button>
    </div>
  `,
})
export class PanelFailed {
  /** The panel's title, by its translation key. */
  readonly title = input.required<string>();
  readonly testId = input.required<string>();
  readonly retryTestId = input.required<string>();
  /** Why it could not be read; a lost connection adds nothing, the activity bar says it. */
  readonly failure = input.required<ReadFailure | null>();
  protected readonly named = computed(() => {
    const failure = this.failure();
    return failure === null || failure === 'network' ? null : refusalKey('feedback', failure);
  });
  readonly retry = output<void>();
}
