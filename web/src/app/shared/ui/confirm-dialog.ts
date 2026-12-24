// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { ACTION_KIND_ICONS, isDanger, type ActionConfirm } from '../actions/screen-action';
import { DialogSubjectLine } from '../documents/dialog-subject';
import { RefusedField } from '../form/refused-field';
import { typedText } from '../form/typed-text';

/**
 * A typed word compared as a person means it: case, the spaces around and between words, the composition of an
 * accented letter and the apostrophe a keyboard produces (’ or ') make no difference.
 */
export function sameTyped(typed: string, expected: string): boolean {
  const plain = (text: string) =>
    typedText(
      text
        .normalize('NFC')
        .replace(/[\u2018\u2019\u02bc]/g, "'")
        .replace(/\s+/g, ' '),
    ).toLocaleLowerCase();
  return typedText(expected) !== '' && plain(typed) === plain(expected);
}

/**
 * The question asked before something destructive runs. A dialog rather than a second button appearing in place of
 * the first: the action now lives in a menu, and a menu entry that turns into two entries is a place to misclick.
 * Below the question it says whether what follows can be taken back (docs/SPEC.md § 7, 2026-09-25 22:17), apart
 * from the message, so the same words read the same on every confirmation. What cannot be taken back is confirmed
 * by a button in the danger colour, and the heaviest actions ask a word typed first (§ 7, 2026-10-13 16:43, 17:01).
 */
@Component({
  selector: 'app-confirm-dialog',
  imports: [
    DialogSubjectLine,
    MatButtonModule,
    MatDialogModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    RefusedField,
    TranslatePipe,
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title data-testid="confirm-title">
      {{ data.title | translate }}
      <app-dialog-subject [of]="data.subject ?? []" />
    </h2>
    <mat-dialog-content>
      <p data-testid="confirm-message">{{ data.message | translate: data.messageParams }}</p>
      @if (data.warning; as warning) {
        <p class="mt-3 flex items-start gap-2 text-sm" data-testid="confirm-warning">
          <mat-icon aria-hidden="true" class="shrink-0">error</mat-icon>
          <span>{{ warning.message | translate: warning.params }}</span>
        </p>
      }
      <p
        class="mt-3 flex items-start gap-2 text-sm"
        data-testid="confirm-kind"
        data-tour="action-kind"
        [attr.data-kind]="data.kind"
      >
        <mat-icon aria-hidden="true" class="shrink-0">{{ icons[data.kind] }}</mat-icon>
        <span
          ><strong>{{ 'actions.kind.' + data.kind | translate }}</strong> ·
          {{ 'actions.kind_help.' + data.kind | translate }}</span
        >
      </p>
      @if (expected(); as word) {
        <mat-form-field class="mt-3 w-full" subscriptSizing="dynamic">
          <mat-label>{{ 'actions.typed' | translate: { word } }}</mat-label>
          <input
            matInput
            autocomplete="off"
            spellcheck="false"
            [value]="typed()"
            (input)="typed.set($any($event.target).value)"
            (keydown.enter)="confirmTyped($event)"
            data-testid="confirm-typed"
          />
        </mat-form-field>
      }
      @if (data.note; as note) {
        <mat-form-field class="mt-3 w-full">
          <mat-label>{{ note.label | translate }}</mat-label>
          <textarea
            matInput
            rows="3"
            [appRefused]="tooLong()"
            [value]="written()"
            (input)="written.set($any($event.target).value)"
            data-testid="confirm-note"
          ></textarea>
          <!-- Material shows a field's errors in place of its hints, so the count goes with the error. -->
          @if (tooLong()) {
            <mat-error data-testid="confirm-note-too-long"
              >{{ 'form.errors.max_length' | translate: { max: note.maxLength } }}
              <bdi>{{ written().length }} / {{ note.maxLength }}</bdi></mat-error
            >
          }
          <mat-hint>{{ note.hint | translate }}</mat-hint>
          <mat-hint align="end"
            ><bdi>{{ written().length }} / {{ note.maxLength }}</bdi></mat-hint
          >
        </mat-form-field>
      }
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="ref.close(false)" data-testid="confirm-keep">
        {{ data.keepLabel | translate }}
      </button>
      <button
        mat-flat-button
        type="button"
        [class.twes-danger]="danger"
        [disabled]="!ready()"
        (click)="confirm()"
        data-testid="confirm-run"
      >
        {{ data.confirmLabel | translate }}
      </button>
    </mat-dialog-actions>
  `,
})
export class ConfirmDialog {
  protected readonly ref = inject<MatDialogRef<ConfirmDialog, boolean | string>>(MatDialogRef);
  protected readonly data = inject<ActionConfirm>(MAT_DIALOG_DATA);
  protected readonly icons = ACTION_KIND_ICONS;
  protected readonly danger = isDanger(this.data.kind);

  private readonly translate = inject(TranslateService);
  protected readonly typed = signal('');
  /** What was written in the note, when the action asks one. */
  protected readonly written = signal('');
  /** The word to type, in the reader's language, or the name as it is; null when nothing is to be typed. */
  protected readonly expected = signal<string | null>(this.expectedWord());
  /** A note past what it holds is kept whole and refused in words, never cut by the field where nobody sees it. */
  protected readonly tooLong = computed(() => {
    const note = this.data.note;
    return note !== undefined && this.written().length > note.maxLength;
  });
  protected readonly ready = computed(() => {
    const expected = this.expected();
    return !this.tooLong() && (expected === null || sameTyped(this.typed(), expected));
  });

  protected confirmTyped(event: Event): void {
    event.preventDefault();
    if (this.ready()) this.confirm();
  }

  /** Yes, or what was written when the action asks a note: an empty one still says yes. */
  protected confirm(): void {
    this.ref.close(this.data.note === undefined ? true : this.written());
  }

  private expectedWord(): string | null {
    const typed = this.data.typed;
    if (typed === undefined) return null;
    return 'name' in typed ? typed.name : this.translate.instant(typed.word);
  }
}
