// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatMenuModule } from '@angular/material/menu';
import { TranslatePipe } from '@ngx-translate/core';
import { Label } from '../a11y/label';
import { TEXT_SIZES } from './text-size';
import { ThemeFacade } from './theme-facade';

/**
 * The text size of this device, offered before anyone signs in beside the language and the scheme: someone who needs
 * larger text cannot first read a sign-in page at the small size to reach « Mon compte ». Same sizes, same storage.
 */
@Component({
  selector: 'app-text-size-menu',
  imports: [MatButtonModule, MatIconModule, MatMenuModule, TranslatePipe, Label],
  template: `
    <button
      mat-icon-button
      type="button"
      [matMenuTriggerFor]="menu"
      [appLabel]="
        'appearance.text_size_menu'
          | translate: { current: ('appearance.text_sizes.' + theme.textSize() | translate) }
      "
      data-testid="text-size-menu"
    >
      <mat-icon aria-hidden="true">format_size</mat-icon>
    </button>
    <mat-menu #menu="matMenu" xPosition="before">
      @for (size of sizes; track size) {
        <button
          mat-menu-item
          type="button"
          role="menuitemradio"
          [attr.aria-checked]="theme.textSize() === size"
          (click)="theme.setTextSize(size)"
          [attr.data-testid]="'text-size-' + size"
        >
          <span class="flex items-center gap-6">
            <span class="flex-1">{{ 'appearance.text_sizes.' + size | translate }}</span>
            <span
              aria-hidden="true"
              class="material-symbols-outlined text-accent-text"
              [class.invisible]="theme.textSize() !== size"
              >check</span
            >
          </span>
        </button>
      }
    </mat-menu>
  `,
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class TextSizeMenu {
  protected readonly theme = inject(ThemeFacade);
  protected readonly sizes = TEXT_SIZES;
}
