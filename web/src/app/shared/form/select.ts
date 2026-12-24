// SPDX-License-Identifier: AGPL-3.0-or-later

import { Overlay, type OverlayRef } from '@angular/cdk/overlay';
import { TemplatePortal } from '@angular/cdk/portal';
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  TemplateRef,
  ViewContainerRef,
  computed,
  forwardRef,
  inject,
  input,
  signal,
  viewChild,
} from '@angular/core';
import { NG_VALUE_ACCESSOR, type ControlValueAccessor } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { toSignal } from '@angular/core/rxjs-interop';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { Label } from '../a11y/label';
import { languageOption } from '../i18n/language-options';
import { wordsOf } from '../i18n/words/words';
import type { IconName } from '../icons/icons';
import type { StatusTone } from '../theme/accent-theme';
import { CountBadge, type CountKind } from '../ui/count-badge';
import { WINDOW_CLASS } from '../ui/window-class';
import { RefusedControl } from './refused/refused-control';
import type { SaidUnder } from './refused/said-of';
import { typedText } from './typed-text';

/** One thing a Select offers: the value a control holds, and the words a person reads for it. */
export interface SelectOption {
  value: string;
  label: string;
  /** Under `translateLabels`, a label that is a name somebody gave, said as it is and never looked up (`Words`). */
  ownWords?: boolean;
  /** Names the option's row for a test that must pick it. */
  testId?: string;
  /** The language an option's words are in, when it is not the screen's: a language's own name (WCAG 3.1.2). */
  lang?: string;
  /** What a translated label is told, when it has a placeholder: « Camera {{number}} ». */
  params?: Record<string, unknown>;
  /** How many rows the option stands for, drawn at the end of its row and beside the chosen label. */
  count?: number | null;
  /** False keeps the count to the option's row, never beside the chosen label: « all » counts what the list shows. */
  triggerCount?: boolean;
  /** What the count is, a plain total unless it says otherwise: what waits for someone draws nothing at zero. */
  countKind?: CountKind;
  /** The screen text told `{{count}}` that names the count, « {{count}} à valider »: by default a plain number. */
  countLabel?: string;
  /** A status tone: a dot of that tone is drawn before the label, which still says the same in words. */
  tone?: StatusTone;
  /** Raises the translated label's first letter: a word translated lowercase to sit inside sentences, standing alone. */
  capitalize?: boolean;
  /** A second line under the label, which the search also reads: a language's name in the screen's language. */
  hint?: string;
  /** The language the second line is in, when the label's `lang` is another. */
  hintLang?: string;
  /**
   * What the closed box shows of the chosen option instead of its label, where the label is too long to sit there: a
   * phone's country as « 🇹🇳 TN +216 ». The search also reads it, and the box stays named by `shortSpoken`.
   */
  short?: string;
  /** What the box is named by beside `short`, read but not shown: the full name the short text stands for. */
  shortSpoken?: string;
}

/**
 * A trigger drawn as a small button rather than a field, where a bar has no room for one: an icon and a short text
 * (a language's code), named by `name`, which must contain that text (WCAG 2.5.3) and is also its tooltip.
 */
export interface SelectCompact {
  icon: IconName;
  text: string;
  name: string;
}

const shown = (label: string, capitalize: boolean | undefined): string =>
  capitalize === true ? label.charAt(0).toLocaleUpperCase() + label.slice(1) : label;

/** How long typed letters count as one word before they are forgotten. */
const TYPE_AHEAD_MS = 700;

/** Past this many options the panel gets a search box: fewer are quicker to read than to filter. */
export const SELECT_SEARCH_FROM = 8;
/** Past this many chosen values a multiple Select shows « +N » instead of one more chip. */
export const SELECT_CHIP_LIMIT = 3;

let nextId = 0;

/** What a person types and what an option reads as, compared without case or accents. */
function fold(text: string): string {
  return text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
}

/**
 * The one dropdown (docs/SPEC.md § 7, 2026-10-03 21:45, row 187): a button that opens a styled listbox, single or
 * multiple, in the place of every native and Material select. A search box appears past seven options; a multiple one
 * shows what is chosen as chips (then « +N ») and offers select-all and clear-all; the keyboard and a screen reader
 * get the combobox pattern; on a phone the panel is a sheet at the bottom of the window.
 *
 * It holds a value, never a record: a string, or an array of strings when `multiple`. Labels arrive already
 * translated, because the caller is the one who knows whether they are keys or a company's own words.
 */
@Component({
  selector: 'app-select',
  imports: [CountBadge, Label, MatIconModule, TranslatePipe],
  providers: [{ provide: NG_VALUE_ACCESSOR, useExisting: forwardRef(() => Select), multi: true }],
  hostDirectives: [{ directive: RefusedControl, inputs: ['refused'] }],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @if (labelInside() && label() !== '') {
      <!-- value-direction: a text in the screen's language, which reads in the screen's direction -->
      <span
        [id]="labelId"
        class="pointer-events-none absolute -top-2 inset-s-3 z-[1] max-w-[calc(100%-1.5rem)] truncate bg-surface px-1 text-xs leading-4 text-on-surface-variant"
        >{{ label() }}</span
      >
      @if (!compact()) {
        <!-- The label floats over the edge and takes no room, so this copy, flat and unseen, keeps the box from being
          narrower than the label where the box may grow; where it may not, the label is cut at the box's width.
          value-direction: the same text in the screen's language -->
        <span
          aria-hidden="true"
          data-label-sizer
          class="invisible block h-0 overflow-hidden whitespace-nowrap px-4 text-xs"
          >{{ label() }}</span
        >
      }
    }
    @if (compact(); as small) {
      <button
        #trigger
        type="button"
        role="combobox"
        class="inline-flex min-h-10 items-center gap-1.5 rounded-full px-3 text-sm text-on-surface hover:bg-surface-container-high focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent-text disabled:opacity-60"
        aria-haspopup="listbox"
        [appLabel]="small.name"
        [attr.aria-expanded]="open()"
        [attr.aria-controls]="open() ? listId : null"
        [attr.data-testid]="testId() || null"
        [disabled]="disabled()"
        (click)="toggle()"
        (keydown)="triggerKey($event)"
      >
        <mat-icon aria-hidden="true">{{ small.icon }}</mat-icon>
        <span aria-hidden="true" class="font-semibold uppercase"
          ><bdi>{{ small.text }}</bdi></span
        >
      </button>
    } @else {
      <button
        #trigger
        type="button"
        role="combobox"
        class="flex min-h-10 w-full items-center gap-1 rounded-control border border-outline bg-surface py-1.5 pe-2 ps-4 text-start text-base text-on-surface hover:border-on-surface focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent-text aria-invalid:border-error disabled:opacity-60"
        aria-haspopup="listbox"
        [id]="inputId() || null"
        [attr.aria-expanded]="open()"
        [attr.aria-controls]="open() ? listId : null"
        [attr.aria-labelledby]="ownLabel() ? ownLabel() + ' ' + valueId : null"
        [attr.aria-describedby]="described() || null"
        [attr.aria-required]="required() || null"
        [attr.aria-invalid]="refusal.said() || null"
        [attr.data-testid]="testId() || null"
        [disabled]="disabled()"
        (click)="toggle()"
        (keydown)="triggerKey($event)"
      >
        <span [id]="valueId" class="flex min-w-0 flex-1 flex-wrap items-center gap-1.5">
          @if (chosen().length === 0) {
            <span class="text-on-surface-variant">{{ emptyLabel() | translate }}</span>
          } @else if (multiple()) {
            @for (option of chipped(); track option.value) {
              <!-- value-direction: a text in the screen's language, which reads in the screen's direction -->
              <span
                data-chip
                class="rounded-full bg-secondary-container px-2.5 py-0.5 text-sm text-on-secondary-container"
                >{{ option.label }}</span
              >
            }
            @if (hiddenCount() > 0) {
              <span class="text-sm text-on-surface-variant">{{
                'select.more' | translate: { count: hiddenCount() }
              }}</span>
            }
          } @else {
            @if (chosen()[0].tone; as tone) {
              <span
                aria-hidden="true"
                class="size-2.5 shrink-0 rounded-full"
                data-tone-dot
                [style.background-color]="'var(--twes-status-' + tone + '-dot)'"
              ></span>
            }
            @if (chosen()[0].short; as short) {
              <!-- value-direction: a name in the screen's language, read and not shown -->
              <span class="sr-only">{{ chosen()[0].shortSpoken ?? chosen()[0].label }}</span>&ngsp;
              <span class="twes-value" dir="auto" data-short>{{ short }}</span>
            } @else {
              <span class="twes-value" dir="auto">{{ chosen()[0].label }}</span>
            }
            @if (chosen()[0].triggerCount !== false && hasCount(chosen()[0].count)) {
              <app-count-badge
                data-trigger-count
                [kind]="chosen()[0].countKind ?? 'total'"
                [count]="chosen()[0].count!"
                [label]="
                  chosen()[0].countLabel ?? 'select.count' | translate: { count: chosen()[0].count }
                "
              />
            }
          }
        </span>
        <mat-icon aria-hidden="true" class="shrink-0 text-on-surface-variant">expand_more</mat-icon>
      </button>
    }

    <ng-template #panel>
      <div
        class="flex max-h-[60vh] w-full flex-col overflow-hidden rounded-card border border-outline-variant bg-surface-container shadow-lg"
        [class.rounded-b-none]="sheetMode()"
        [class.border-b-0]="sheetMode()"
        [class.pb-[env(safe-area-inset-bottom)]]="sheetMode()"
        tabindex="-1"
        (keydown)="panelKey($event)"
      >
        @if (searchable()) {
          <div class="flex items-center gap-2 border-b border-outline-variant px-3">
            <mat-icon aria-hidden="true" class="shrink-0 text-on-surface-variant">search</mat-icon>
            <input
              #searchBox
              type="text"
              class="min-h-12 w-full bg-transparent outline-none"
              autocomplete="off"
              [attr.aria-label]="'select.search' | translate"
              [attr.aria-controls]="listId"
              [attr.aria-activedescendant]="activeId()"
              [attr.data-testid]="testId() + '-search'"
              [value]="query()"
              (input)="typed($event)"
            />
          </div>
        }
        @if (multiple()) {
          <div class="flex justify-between gap-2 border-b border-outline-variant px-2 py-1">
            <button
              type="button"
              class="rounded-sm px-3 py-2 text-sm text-accent-text hover:bg-accent-soft"
              [attr.data-testid]="testId() + '-select-all'"
              (click)="selectAll()"
            >
              {{ 'select.select_all' | translate }}
            </button>
            <button
              type="button"
              class="rounded-sm px-3 py-2 text-sm text-accent-text hover:bg-accent-soft"
              [attr.data-testid]="testId() + '-clear-all'"
              (click)="clearAll()"
            >
              {{ 'select.clear_all' | translate }}
            </button>
          </div>
        }
        <ul
          #listbox
          role="listbox"
          tabindex="-1"
          class="relative overflow-y-auto py-1 outline-none"
          [id]="listId"
          [attr.aria-multiselectable]="multiple() ? 'true' : null"
          [attr.aria-labelledby]="ownLabel() || null"
          [attr.aria-activedescendant]="activeId()"
        >
          @for (option of shown(); track option.value; let index = $index) {
            <li
              role="option"
              class="flex min-h-12 cursor-pointer items-center gap-3 px-4 py-2 hover:bg-surface-container-high"
              [class.bg-surface-container-highest]="index === active()"
              [id]="optionId(index)"
              [attr.data-testid]="option.testId ?? null"
              [attr.lang]="option.lang ?? null"
              [attr.aria-selected]="isChosen(option.value)"
              tabindex="-1"
              (click)="pick(option)"
              (keydown.enter)="pickByKey(option, $event)"
            >
              <mat-icon
                aria-hidden="true"
                class="shrink-0 text-accent-text"
                [class.invisible]="!isChosen(option.value)"
                >check</mat-icon
              >
              @if (option.tone; as tone) {
                <span
                  aria-hidden="true"
                  class="size-2.5 shrink-0 rounded-full"
                  data-tone-dot
                  [style.background-color]="'var(--twes-status-' + tone + '-dot)'"
                ></span>
              } @else if (anyTone()) {
                <!-- Keeps the words of an option with no tone (« all ») in line with the toned ones. -->
                <span aria-hidden="true" class="size-2.5 shrink-0"></span>
              }
              @if (option.hint) {
                <span class="flex min-w-0 flex-1 flex-col">
                  <!-- value-direction: a text in the screen's language, or a language's own name in its own lang -->
                  <span data-option-label [attr.lang]="option.lang ?? null">{{
                    option.label
                  }}</span>
                  <!-- value-direction: the option's name in the screen's language, which reads in the screen's direction -->
                  <span
                    data-option-hint
                    class="text-xs text-on-surface-variant"
                    [attr.lang]="option.hintLang ?? null"
                    >{{ option.hint }}</span
                  >
                </span>
              } @else {
                <!-- value-direction: a text in the screen's language, which reads in the screen's direction -->
                <span data-option-label class="min-w-0 flex-1">{{ option.label }}</span>
              }
              @if (hasCount(option.count)) {
                <app-count-badge
                  data-option-count
                  [kind]="option.countKind ?? 'total'"
                  [count]="option.count!"
                  [label]="option.countLabel ?? 'select.count' | translate: { count: option.count }"
                />
              }
            </li>
          } @empty {
            <li class="px-4 py-3 text-on-surface-variant" role="presentation">
              {{ 'select.none_found' | translate }}
            </li>
          }
        </ul>
      </div>
    </ng-template>
  `,
  host: { class: 'relative block min-w-0' },
})
export class Select implements ControlValueAccessor, SaidUnder {
  readonly options = input.required<readonly SelectOption[]>();
  readonly multiple = input(false);
  readonly labelledBy = input('');
  /** The ids of what explains the field, space-separated, read after its name and value. */
  readonly describedBy = input('');
  readonly saidBy = signal<readonly string[]>([]);
  protected readonly described = computed(() =>
    [this.describedBy(), ...this.saidBy()].filter((id) => id !== '').join(' '),
  );
  /** The label drawn on the control's top edge, as a Material outlined field does, for a row of such fields. */
  readonly label = input('');
  readonly labelInside = input(false);
  readonly inputId = input('');
  readonly testId = input('');
  readonly required = input(false);
  /** The labels are translation keys, but for those said to be somebody's own words (`SelectOption.ownWords`). */
  readonly translateLabels = input(false);
  /** What the field reads with nothing chosen, as a translation key: a list's filter says « Tous » there. */
  readonly emptyLabel = input('select.placeholder');
  /** Draws the trigger as a small button, for a bar: see `SelectCompact`. */
  readonly compact = input<SelectCompact | null>(null);
  /**
   * The options are language tags, and the Select names them: each in itself, with its name in the screen's language
   * under it, read again when the screen's language changes (`languageOption`). An option keeps its count and test id.
   */
  readonly languages = input(false);

  protected readonly open = signal(false);
  protected readonly disabled = signal(false);
  protected readonly query = signal('');
  protected readonly active = signal(-1);
  private readonly value = signal<readonly string[]>([]);

  protected readonly refusal = inject(RefusedControl, { self: true });
  private readonly uid = nextId++;
  protected readonly listId = `app-select-${this.uid}-list`;
  protected readonly valueId = `app-select-${this.uid}-value`;
  protected readonly sheetMode = signal(false);
  private ahead = '';
  private aheadTimer: ReturnType<typeof setTimeout> | undefined;
  protected readonly labelId = `app-select-${this.uid}-label`;
  protected readonly ownLabel = computed(() =>
    this.labelInside() && this.label() !== '' ? this.labelId : this.labelledBy(),
  );

  private readonly trigger = viewChild.required<ElementRef<HTMLButtonElement>>('trigger');
  private readonly panel = viewChild.required<TemplateRef<unknown>>('panel');

  private readonly overlay = inject(Overlay);
  private readonly container = inject(ViewContainerRef);
  private readonly windowClass = inject(WINDOW_CLASS);
  private ref: OverlayRef | null = null;

  private readonly translate = inject(TranslateService);
  /** Re-reads the labels when the translations arrive or the language changes. */
  private readonly language = toSignal(this.translate.onLangChange, { initialValue: null });

  /** The options with their words as a person reads them. */
  private readonly items = computed<readonly SelectOption[]>(() => {
    this.language();
    if (this.languages()) {
      const screen = this.translate.getCurrentLang() ?? this.translate.getFallbackLang() ?? '';
      return this.options().map((option) => ({
        ...option,
        ...languageOption(option.value, screen),
      }));
    }
    return this.translateLabels()
      ? this.options().map((option) => ({
          ...option,
          label: shown(
            wordsOf(this.translate, { ...option, labelParams: option.params }),
            option.capitalize,
          ),
        }))
      : this.options();
  });

  protected readonly anyTone = computed(() => this.items().some((option) => option.tone));

  protected readonly searchable = computed(() => this.items().length >= SELECT_SEARCH_FROM);

  /** The options the search lets through, in the order they were given. */
  protected readonly shown = computed(() => {
    const words = fold(typedText(this.query()));
    return words === ''
      ? this.items()
      : this.items().filter(
          (option) =>
            fold(option.label).includes(words) ||
            fold(option.hint ?? '').includes(words) ||
            fold(option.short ?? '').includes(words),
        );
  });

  /** What the control holds, as options, in the order the options were given. */
  protected readonly chosen = computed(() => {
    const held = new Set(this.value());
    return this.items().filter((option) => held.has(option.value));
  });
  protected readonly chipped = computed(() => this.chosen().slice(0, SELECT_CHIP_LIMIT));
  protected readonly hiddenCount = computed(() =>
    Math.max(0, this.chosen().length - SELECT_CHIP_LIMIT),
  );

  protected readonly activeId = computed(() =>
    this.open() && this.active() >= 0 && this.active() < this.shown().length
      ? this.optionId(this.active())
      : null,
  );

  private onChange: (value: string | string[] | null) => void = () => undefined;
  private onTouched: () => void = () => undefined;

  constructor() {
    inject(DestroyRef).onDestroy(() => this.ref?.dispose());
  }

  writeValue(value: unknown): void {
    this.value.set(
      Array.isArray(value)
        ? value.filter((v): v is string => typeof v === 'string')
        : typeof value === 'string' && value !== ''
          ? [value]
          : [],
    );
  }

  registerOnChange(fn: (value: string | string[] | null) => void): void {
    this.onChange = fn;
  }

  registerOnTouched(fn: () => void): void {
    this.onTouched = fn;
  }

  setDisabledState(disabled: boolean): void {
    this.disabled.set(disabled);
    if (disabled) {
      this.close(false);
    }
  }

  protected optionId(index: number): string {
    return `app-select-${this.uid}-option-${index}`;
  }

  protected isChosen(value: string): boolean {
    return this.value().includes(value);
  }

  protected toggle(): void {
    if (this.open()) {
      this.close(true);
    } else {
      this.openPanel();
    }
  }

  protected triggerKey(event: KeyboardEvent): void {
    if (!this.open() && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
      event.preventDefault();
      this.openPanel();
      return;
    }
    this.typeAhead(event);
  }

  /**
   * A letter goes to the option it begins, as a native select did: letters typed in a row read as one word, and the
   * word is forgotten after a short pause. A closed Select opens on it. A search box takes its own letters.
   */
  private typeAhead(event: KeyboardEvent): void {
    const target = event.target as Element | null;
    if (
      event.key.length !== 1 ||
      event.key === ' ' ||
      event.ctrlKey ||
      event.metaKey ||
      event.altKey ||
      target?.closest('input') != null
    ) {
      return;
    }
    clearTimeout(this.aheadTimer);
    this.ahead += fold(event.key);
    this.aheadTimer = setTimeout(() => (this.ahead = ''), TYPE_AHEAD_MS);

    const options = this.open() ? this.shown() : this.items();
    // One repeated letter walks the options that begin with it; a longer word starts from the top.
    const from = this.ahead.length === 1 ? this.active() + 1 : 0;
    const ordered = [...options.keys()].map((i) => (i + Math.max(from, 0)) % options.length);
    const found = ordered.find((i) => fold(options[i]!.label).startsWith(this.ahead));
    if (found === undefined) return;
    event.preventDefault();
    if (!this.open()) this.openPanel();
    this.active.set(found);
  }

  protected panelKey(event: KeyboardEvent): void {
    const last = this.shown().length - 1;
    switch (event.key) {
      case 'ArrowDown':
        event.preventDefault();
        this.active.set(Math.min(last, this.active() + 1));
        break;
      case 'ArrowUp':
        event.preventDefault();
        this.active.set(Math.max(0, this.active() - 1));
        break;
      case 'Home':
        event.preventDefault();
        this.active.set(last < 0 ? -1 : 0);
        break;
      case 'End':
        event.preventDefault();
        this.active.set(last);
        break;
      case 'Enter': {
        const option = this.shown()[this.active()];
        if (option) {
          event.preventDefault();
          this.pick(option);
        }
        break;
      }
      case 'Escape':
        event.preventDefault();
        event.stopPropagation();
        this.close(true);
        break;
      case 'Tab':
        this.close(false);
        break;
      default:
        this.typeAhead(event);
    }
  }

  protected typed(event: Event): void {
    this.query.set((event.target as HTMLInputElement).value);
    this.active.set(this.shown().length > 0 ? 0 : -1);
  }

  protected hasCount(count: number | null | undefined): boolean {
    return count !== null && count !== undefined;
  }

  /**
   * Enter on an option the pointer focused takes that option and goes no further: the panel's own Enter would take the
   * one the keyboard stood on as well, and in a multiple select toggle it unseen.
   */
  protected pickByKey(option: SelectOption, event: Event): void {
    event.preventDefault();
    event.stopPropagation();
    this.pick(option);
  }

  protected pick(option: SelectOption): void {
    if (this.multiple()) {
      const held = this.value();
      this.commit(
        held.includes(option.value)
          ? held.filter((v) => v !== option.value)
          : this.inOptionOrder([...held, option.value]),
      );
    } else {
      this.commit([option.value]);
      this.close(true);
    }
  }

  protected selectAll(): void {
    this.commit(this.inOptionOrder([...this.value(), ...this.shown().map((o) => o.value)]));
  }

  protected clearAll(): void {
    this.commit([]);
  }

  private inOptionOrder(values: readonly string[]): string[] {
    const wanted = new Set(values);
    return this.items()
      .map((o) => o.value)
      .filter((v) => wanted.has(v));
  }

  private commit(values: readonly string[]): void {
    this.value.set(values);
    this.onChange(this.multiple() ? [...values] : (values[0] ?? null));
  }

  private openPanel(): void {
    if (this.disabled() || this.open()) {
      return;
    }
    this.query.set('');
    const index = this.shown().findIndex((option) => this.isChosen(option.value));
    this.active.set(index);

    const sheet = this.windowClass() === 'compact';
    this.sheetMode.set(sheet);
    const origin = this.trigger().nativeElement;
    this.ref = this.overlay.create({
      positionStrategy: sheet
        ? this.overlay.position().global().bottom('0').centerHorizontally()
        : this.overlay
            .position()
            .flexibleConnectedTo(origin)
            .withPositions(
              // A compact trigger sits at a bar's end: its panel, wider than it, opens towards the page instead.
              (this.compact() === null
                ? (['start'] as const)
                : (['end', 'start'] as const)
              ).flatMap((side) => [
                {
                  originX: side,
                  originY: 'bottom' as const,
                  overlayX: side,
                  overlayY: 'top' as const,
                  offsetY: 4,
                },
                {
                  originX: side,
                  originY: 'top' as const,
                  overlayX: side,
                  overlayY: 'bottom' as const,
                  offsetY: -4,
                },
              ]),
            )
            .withPush(false),
      scrollStrategy: this.overlay.scrollStrategies.reposition(),
      hasBackdrop: sheet,
      backdropClass: 'cdk-overlay-dark-backdrop',
      width: sheet ? '100%' : origin.getBoundingClientRect().width,
      minWidth: sheet ? undefined : 200,
      panelClass: sheet ? ['twes-select-sheet'] : ['twes-select-panel'],
    });
    this.ref.attach(new TemplatePortal(this.panel(), this.container));
    this.ref.outsidePointerEvents().subscribe((event) => {
      if (!origin.contains(event.target as Node)) {
        this.close(false);
      }
    });
    this.ref.backdropClick().subscribe(() => this.close(true));
    this.open.set(true);

    queueMicrotask(() => {
      const root = this.ref?.overlayElement;
      const field = root?.querySelector<HTMLElement>('input[type="text"], [role="listbox"]');
      field?.focus({ preventScroll: true });
    });
  }

  private close(refocus: boolean): void {
    if (!this.open()) {
      return;
    }
    this.ref?.dispose();
    this.ref = null;
    this.open.set(false);
    this.onTouched();
    if (refocus) {
      this.trigger().nativeElement.focus();
    }
  }
}
