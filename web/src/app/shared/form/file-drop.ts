// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  inject,
  input,
  output,
  signal,
  Injector,
} from '@angular/core';
import { MatIconModule } from '@angular/material/icon';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { sizeText, typeNames } from './file-limits';
import type { FieldError } from './form-builder';
import { typedText } from './typed-text';
import { FormatFacade } from '../i18n/format-facade';

/**
 * A file chosen by clicking or by dropping it on the zone, in place of the browser's own file button. It says what it
 * takes (the types and the size limit) before anything is chosen, and refuses a file of another type or over the limit
 * itself, so the person learns it at once rather than from the server. The real input stays in the zone, visually
 * hidden, so the keyboard and assistive technology reach it as a file button.
 */
@Component({
  selector: 'app-file-drop',
  imports: [MatIconModule, TranslatePipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { class: 'flex min-w-0 flex-col gap-1' },
  template: `
    <label
      class="flex cursor-pointer flex-col items-center gap-1 rounded-card border-2 border-dashed border-outline px-4 py-5 text-center text-sm focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-accent-text"
      [class.border-accent-indicator]="over()"
      [class.bg-surface-container]="over()"
      [class.opacity-60]="disabled()"
      [class.cursor-not-allowed]="disabled()"
      (dragover)="dragOver($event)"
      (dragleave)="over.set(false)"
      (drop)="dropped($event)"
      data-testid="file-drop-zone"
    >
      <mat-icon aria-hidden="true" class="text-accent-text">upload_file</mat-icon>
      <!-- value-direction: a text in the screen's language, which reads in the screen's direction -->
      <span class="font-medium">{{ label() }}</span>
      <span class="text-on-surface-variant">{{ 'form.file.drop' | translate }}</span>
      <span class="text-xs text-on-surface-variant" data-testid="file-drop-limits"
        ><bdi>{{ limits() }}</bdi></span
      >
      @if (chosenName(); as name) {
        <span class="break-all text-xs font-medium" data-testid="file-drop-chosen"
          ><bdi>{{ name }}</bdi></span
        >
      }
      <input
        type="file"
        class="sr-only"
        [accept]="accept()"
        [disabled]="disabled()"
        (change)="changed($event)"
        [attr.data-testid]="testId()"
      />
    </label>
    @if (refusal(); as message) {
      <span role="alert" class="px-2 text-xs text-error" data-testid="file-drop-refused"
        ><bdi>{{ message }}</bdi></span
      >
    } @else if (refused(); as sent) {
      <span role="alert" class="px-2 text-xs text-error" data-testid="file-drop-refused"
        ><bdi>{{ sent.key | translate: sent.params }}</bdi></span
      >
    }
  `,
})
export class FileDrop {
  readonly label = input.required<string>();
  readonly accept = input('');
  readonly maxBytes = input<number | null>(null);
  /** How many files the record keeps, said with the size when given (`app.files.attachments_per_subject`). */
  readonly maxFiles = input<number | null>(null);
  readonly disabled = input(false);
  readonly testId = input('');
  readonly chosenName = input<string | null>(null);
  /**
   * What the API refused of the file sent, in its reason's words, said where the zone says its own refusals; the page
   * lets it go when another file is chosen.
   */
  readonly refused = input<FieldError | null>(null);
  readonly picked = output<File>();

  protected readonly over = signal(false);
  protected readonly refusal = signal<string | null>(null);
  private readonly translate = inject(TranslateService);
  private readonly injector = inject(Injector);

  private readonly tokens = computed(() =>
    this.accept()
      .split(',')
      .map((token) => typedText(token).toLowerCase())
      .filter((token) => token !== ''),
  );

  private readonly typesText = computed(() => typeNames(this.tokens()));

  protected limits(): string {
    const types = this.typesText();
    const max = this.maxBytes();
    if (max === null) return types;
    const files = this.maxFiles();
    return files === null
      ? this.translate.instant('form.file.limits', { types, size: this.sizeText(max) })
      : this.translate.instant('form.file.limits_files', {
          types,
          size: this.sizeText(max),
          max: files,
        });
  }

  protected dragOver(event: DragEvent): void {
    event.preventDefault();
    if (!this.disabled()) this.over.set(true);
  }

  protected dropped(event: DragEvent): void {
    event.preventDefault();
    this.over.set(false);
    const file = event.dataTransfer?.files?.item(0);
    if (file && !this.disabled()) this.take(file);
  }

  protected changed(event: Event): void {
    const input = event.target as HTMLInputElement;
    const files = input.files as FileList | File[] | null;
    const file = files ? ((files as FileList).item?.(0) ?? (files as File[])[0]) : undefined;
    // Emptied so choosing the same file again is a change again.
    if (file) this.take(file);
    try {
      input.value = '';
    } catch {
      /* failure-kept: a test double's files cannot be reset; a real input always can */
    }
  }

  private take(file: File): void {
    if (!this.accepts(file)) {
      this.refusal.set(this.translate.instant('form.file.refused', { types: this.typesText() }));
      return;
    }
    const max = this.maxBytes();
    if (max !== null && file.size > max) {
      this.refusal.set(this.translate.instant('form.file.too_large', { size: this.sizeText(max) }));
      return;
    }
    this.refusal.set(null);
    this.picked.emit(file);
  }

  private accepts(file: File): boolean {
    const tokens = this.tokens();
    if (tokens.length === 0) return true;
    const name = file.name.toLowerCase();
    const type = file.type.toLowerCase();
    return tokens.some((token) => (token.startsWith('.') ? name.endsWith(token) : type === token));
  }

  private sizeText(bytes: number): string {
    // The format is read only for a limit that is no whole number of megabytes: most zones need no session.
    return sizeText(this.translate, bytes, (value) =>
      this.injector.get(FormatFacade).decimal(value),
    );
  }
}
