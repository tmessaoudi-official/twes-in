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
import { SaidOf } from './refused/said-of';

/** The files of a drop or of an input, whichever of the two list shapes it holds them in. */
function filesOf(list: FileList | File[] | null | undefined): File[] {
  return Array.from({ length: list?.length ?? 0 }, (_, at) =>
    Array.isArray(list) ? list[at] : (list?.item(at) ?? undefined),
  ).filter((file): file is File => file !== undefined);
}

/**
 * A file chosen by clicking or by dropping it on the zone, in place of the browser's own file button. It says what it
 * takes (the types and the size limit) before anything is chosen, and refuses a file of another type or over the limit
 * itself, so the person learns it at once rather than from the server. The real input stays in the zone, visually
 * hidden, so the keyboard and assistive technology reach it as a file button.
 *
 * Several files are never cut down to the first in silence: a zone given `several` hands them over one after another
 * and names those that were not kept, and a zone for one file refuses more than one, saying so.
 */
@Component({
  selector: 'app-file-drop',
  imports: [MatIconModule, TranslatePipe, SaidOf],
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
        #file
        type="file"
        class="sr-only"
        [accept]="accept()"
        [multiple]="several() !== null"
        [disabled]="disabled() || sending()"
        (change)="changed($event)"
        [attr.data-testid]="testId()"
      />
    </label>
    @if (refusal(); as message) {
      <span
        [appRefusalOf]="file"
        role="alert"
        class="px-2 text-xs text-error"
        data-testid="file-drop-refused"
        ><bdi>{{ message }}</bdi></span
      >
    } @else if (refused(); as sent) {
      <span
        [appRefusalOf]="file"
        role="alert"
        class="px-2 text-xs text-error"
        data-testid="file-drop-refused"
        ><bdi>{{ sent.key | translate: sent.params }}</bdi></span
      >
    }
    @if (leftOut(); as names) {
      <span
        [appRefusalOf]="file"
        role="alert"
        class="px-2 text-xs break-words text-error"
        data-testid="file-drop-left-out"
        ><bdi>{{ 'form.file.not_kept' | translate: { names } }}</bdi></span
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
  /** The file chosen, in a zone for one. */
  readonly picked = output<File>();
  /**
   * What a zone for several files does with each, in turn, true once it is kept; `picked` then says nothing. The first
   * one refused ends the turn, so its reason stays said under the zone. The function the zone held when the files came
   * takes them all: it names its record itself, so a page moved on meanwhile never receives the rest.
   */
  readonly several = input<((file: File) => Promise<boolean>) | null>(null);

  protected readonly over = signal(false);
  protected readonly refusal = signal<string | null>(null);
  /** The names of the files not kept, when several came at once. */
  protected readonly leftOut = signal<string | null>(null);
  /** Files are being handed over one after another. */
  protected readonly sending = signal(false);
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
    if (!this.disabled() && !this.sending()) this.take(filesOf(event.dataTransfer?.files));
  }

  protected changed(event: Event): void {
    const input = event.target as HTMLInputElement;
    this.take(filesOf(input.files));
    // Emptied so choosing the same file again is a change again.
    try {
      input.value = '';
    } catch {
      /* failure-kept: a test double's files cannot be reset; a real input always can */
    }
  }

  private take(files: readonly File[]): void {
    if (files.length === 0) return;
    this.leftOut.set(null);
    const keep = this.several();
    if (keep !== null) {
      void this.handOver(files, keep);
      return;
    }
    const why =
      files.length > 1
        ? (this.translate.instant('form.file.one_only') as string)
        : this.whyNot(files[0]!);
    this.refusal.set(why);
    if (why === null) this.picked.emit(files[0]!);
  }

  private async handOver(
    files: readonly File[],
    keep: (file: File) => Promise<boolean>,
  ): Promise<void> {
    this.sending.set(true);
    this.refusal.set(null);
    const left = new Set<File>(files);
    let why: string | null = null;
    let sent = true;
    for (const file of files) {
      const refused = this.whyNot(file);
      why ??= refused;
      if (refused !== null || !sent) continue;
      sent = await keep(file);
      if (sent) left.delete(file);
    }
    // What the API refused is said by the page, in its own place, and is the reason that ended the turn.
    if (sent) this.refusal.set(why);
    if (files.length > 1 && left.size > 0) {
      this.leftOut.set([...left].map((file) => `\u2068${file.name}\u2069`).join(', '));
    }
    this.sending.set(false);
  }

  /** Why this zone does not take a file, null when it does. */
  private whyNot(file: File): string | null {
    if (!this.accepts(file)) {
      return this.translate.instant('form.file.refused', { types: this.typesText() }) as string;
    }
    const max = this.maxBytes();
    return max !== null && file.size > max
      ? (this.translate.instant('form.file.too_large', { size: this.sizeText(max) }) as string)
      : null;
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
