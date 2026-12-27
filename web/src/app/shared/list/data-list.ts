// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  type CdkDragDrop,
  CdkDrag,
  CdkDragHandle,
  CdkDropList,
  moveItemInArray,
} from '@angular/cdk/drag-drop';
import { Directionality } from '@angular/cdk/bidi';
import { NgTemplateOutlet } from '@angular/common';
import {
  afterNextRender,
  ChangeDetectionStrategy,
  Component,
  computed,
  contentChild,
  contentChildren,
  DestroyRef,
  Directive,
  DOCUMENT,
  effect,
  ElementRef,
  inject,
  Injector,
  input,
  linkedSignal,
  model,
  type OnInit,
  output,
  signal,
  TemplateRef,
  untracked,
  viewChild,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatDividerModule } from '@angular/material/divider';
import { MatMenuModule } from '@angular/material/menu';
import { MatPaginatorIntl, MatPaginatorModule, type PageEvent } from '@angular/material/paginator';
import { MatSortModule, type Sort } from '@angular/material/sort';
import { MatTableModule } from '@angular/material/table';
import {
  ActivatedRoute,
  convertToParamMap,
  type ParamMap,
  type Params,
  Router,
  RouterLink,
} from '@angular/router';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { WordsPipe } from '../i18n/words/words';
import { FormatFacade } from '../i18n/format-facade';
import { arrowAlongLine, scrolledFromStart, towardsEnd } from '../i18n/inline-direction';
import { SettingsFacade } from '../settings/settings-facade';
import { Feedback } from '../feedback/feedback';
import {
  listPreferencesSetting,
  listViewsSetting,
  PAGE_SIZE_CHOICES,
  type PageSizeChoice,
  PRESENTATION,
} from '../settings/settings-registry';
import { API_PAGE_MAX, DEFAULT_OPENING_SIZE, LIST_PAGE_SIZES } from './page-sizes';
import type {
  CellValue,
  EmptyState,
  ListColumn,
  ListDescriptor,
  ListFacetCounts,
  ListFilter,
  ListFilterOption,
  ListFilterValues,
  ListPickSource,
  ListPreferences,
  ListQuery,
  ListSort,
  ListView,
  RowAction,
} from './list-types';
import { labelOn, rareOn } from './list-types';
import {
  applyFilters,
  FIT_PRIORITY,
  filterHolds,
  filterRows,
  fitColumns,
  fittedWidth,
  wrapWidths,
  isColumnVisible,
  keepingUndrawn,
  orderColumns,
  paginate,
  removeView,
  resolveColumns,
  saveView,
  sortRows,
} from './list-view';
import { Label } from '../a11y/label';
import { FormsModule } from '@angular/forms';
import { Select, type SelectOption } from '../form/select';
import { type PickOption, pickText } from '../form/pick-field';
import { lengthSaid } from '../form/length-said';
import { RefusedField } from '../form/refused-field';
import { ListFilterPanel } from './list-filter-panel';
import { TranslatedPaginatorIntl } from './translated-paginator-intl';
import {
  activeFilterChips,
  filterValues,
  idValues,
  joinValues,
  patchFilters,
  rangeKey,
  refusedFilterOf,
  validRangeValue,
  type FilterChip,
  type RefusedListFilter,
} from './list-filters';
import type { RefusedFilter } from '../errors/filter-refused';
import { type ReadFailure, refusalKey } from '../errors/unknown-refusal';
import { menuOrder } from '../actions/record-action';
import { isControlKeystroke } from '../actions/shortcuts';
import { runAction } from '../actions/run-action';
import { ConfirmDialog } from '../ui/confirm-dialog';
import type { ActionConfirm } from '../actions/screen-action';
import { TextFactor, WINDOW_CLASS } from '../ui/window-class';
import { typedText } from '../form/typed-text';
import { TYPING_PAUSE } from '../time/typing-pause';

/** `<ng-template appDataListCell="columnId" let-row>`: how one column's cell renders instead of its plain value. */
@Directive({ selector: 'ng-template[appDataListCell]' })
export class DataListCell {
  readonly column = input.required<string>({ alias: 'appDataListCell' });
  readonly template = inject<TemplateRef<{ $implicit: unknown }>>(TemplateRef);
}

/**
 * `<ng-template appDataListSelection>`: what a screen offers on the rows a person selected, drawn in the selection bar
 * beside the count. The screen holds the selection (`[(selected)]`), so it knows which rows its actions act on.
 */
@Directive({ selector: 'ng-template[appDataListSelection]' })
export class DataListSelection {
  readonly template = inject<TemplateRef<unknown>>(TemplateRef);
}

const ACTIONS_COLUMN = '__actions';
const SELECT_COLUMN = '__select';
/** The box's own cell, exactly Material's 40 px target: any wider, it cut the invoices' dates at 1440 px. */
const SELECT_WIDTH = 40;
/** How long a finger rests on a card before it selects, as a phone's own long press does. */
const LONG_PRESS_MS = 500;
/** How far a finger may move and still be pressing: further, it is scrolling. */
const LONG_PRESS_SLOP = 10;
/** The Select's value for « all » of a facet, which no option value is. */
const ANY_FACET = '*';
const RESIZE_STEP = 16;
const MIN_WIDTH = 48;
const MAX_WIDTH = 960;
/** What a saved view's name keeps. */
const VIEW_NAME_MAX = 60;
export const FALLBACK_WIDTH = 160;
/** How many of a row's actions stand as buttons: « one or two », the rest in « ⋮ ». */
const ROW_BUTTONS = 2;
/** An icon button, « ⋮ » among them. */
const ACTION_SLOT = 40;
/** The actions cell's own padding, either side: past it, Material's cell clips its content behind an ellipsis. */
const ACTIONS_PADDING = 32;
/** What the next step's word adds to its icon: a word of about twelve letters. */
const ACTION_WORD = 104;

const clampWidth = (width: number): number => Math.min(MAX_WIDTH, Math.max(MIN_WIDTH, width));

/**
 * How wide a cell's value, or a header's label, draws whole, its padding included. A cell that does not wrap lays its
 * text out on one line however narrow the column: a range over each text measures it whole even where an ellipsis cuts
 * what is painted, and an inline box (a chip, an icon) by its own box. A block box would measure the column, not its
 * value.
 */
function valueWidth(cell: HTMLElement, range: Range): number {
  let start = Number.POSITIVE_INFINITY;
  let end = Number.NEGATIVE_INFINITY;
  const take = (rect: DOMRect): void => {
    if (rect.width === 0) return;
    start = Math.min(start, rect.left);
    end = Math.max(end, rect.right);
  };
  // jsdom lays nothing out and has no rectangle for a range.
  if (typeof range.getBoundingClientRect !== 'function') return 0;
  const texts = cell.ownerDocument.createTreeWalker(cell, NodeFilter.SHOW_TEXT);
  for (let text = texts.nextNode(); text !== null; text = texts.nextNode()) {
    if (typedText(text.textContent ?? '') === '') continue;
    range.selectNodeContents(text);
    take(range.getBoundingClientRect());
  }
  // A box of its own width, a badge or an icon, counts whole. A plain inline element does not: its words are counted
  // above, and one around a block (a link around a two-line number) has the block's box, which the table stretches to
  // fill the card, so counting it widened the column by the room it was given.
  for (const element of cell.querySelectorAll('*')) {
    const display = getComputedStyle(element).display;
    if (display.startsWith('inline-') || (display === 'inline' && element instanceof SVGSVGElement))
      take(element.getBoundingClientRect());
  }
  // A header's sort arrow is a block beside its label, there whether or not the column is sorted.
  const arrow = cell.querySelector('.mat-sort-header-arrow');
  if (arrow !== null) take(arrow.getBoundingClientRect());
  if (end < start) return 0;
  const style = getComputedStyle(cell);
  return Math.ceil(
    end - start + parseFloat(style.paddingInlineStart) + parseFloat(style.paddingInlineEnd),
  );
}

function sameWidths(a: ReadonlyMap<string, number>, b: ReadonlyMap<string, number>): boolean {
  return a.size === b.size && [...a].every(([id, width]) => b.get(id) === width);
}

/** Unique enough for one person's views of one list; `crypto.randomUUID` needs a secure context. */
const newViewId = (): string =>
  `v${Date.now().toString(36)}${Math.random().toString(36).slice(2, 8)}`;

/** What a view restores, in a comparable form: filter options in id order, so key order never matters. */
const viewState = (query: string, filters: ListFilterValues, layout: ListPreferences): string =>
  JSON.stringify([query, Object.entries(filters).sort(([a], [b]) => a.localeCompare(b)), layout]);

/**
 * Every list screen: a text filter and filters offered as counted choices, saved views, sortable columns a person may hide, reorder (by dragging or with buttons) and
 * resize (by pointer or keyboard), pages, and an empty state. What it shows comes from the screen's descriptor
 * and the pure functions in list-view.ts; what a person chose is kept through the presentation settings.
 *
 * A list the API pages (docs/SPEC.md § 7, lists at scale) is given its `total`: the rows are then one page, shown as
 * they come, and the list says through `queryChange` which words, filter options, sort and page it wants. That state
 * also lives in the address (`q`, one parameter per filter, `sort` as `name` or `-name`, `page` from 1, `size`), so a
 * reload, a bookmark or a shared link opens the same page; each change replaces the address rather than adding to
 * the history, and an address changed under the open list is followed.
 */
@Component({
  selector: 'app-data-list',
  imports: [
    Label,
    FormsModule,
    Select,
    ListFilterPanel,
    NgTemplateOutlet,
    CdkDropList,
    CdkDrag,
    CdkDragHandle,
    MatTableModule,
    MatSortModule,
    MatPaginatorModule,
    MatFormFieldModule,
    MatInputModule,
    RefusedField,
    MatIconModule,
    MatButtonModule,
    MatCheckboxModule,
    MatDividerModule,
    MatMenuModule,
    RouterLink,
    TranslatePipe,
    WordsPipe,
  ],
  templateUrl: './data-list.html',
  // What only a list draws: an empty list's circle and its icon, larger than Material's 24 px, a phone card's slots and
  // an active filter's remove button. Here rather than in styles.scss or as utilities no other screen uses, so the
  // rules travel with the lists, which no first page draws.
  styles: `
    .twes-empty-circle {
      background-color: var(--twes-accent-soft-raised);
    }
    .mat-icon.twes-empty-icon {
      width: var(--text-4xl);
      height: var(--text-4xl);
      font-size: var(--text-4xl);
    }
    /* A card laid out by its slots (cardTitle): the whole card is the title's link, its box and controls above it; the
       amount at the second row's end is never cut, and goes under the subtitle when both do not fit. */
    .twes-list-card-slotted {
      position: relative;
      min-block-size: 4.5rem;
    }
    .twes-list-card-slotted:has(.twes-list-card-link:focus-visible) {
      outline: 2px solid var(--twes-focus);
      outline-offset: 2px;
    }
    .twes-list-card-link {
      outline: none;
    }
    .twes-list-card-link::after {
      content: '';
      position: absolute;
      inset: 0;
      border-radius: inherit;
    }
    /* The head wraps rather than run past a narrow card: at 125 % in a 320 px window the status and the row's controls
       cannot shrink, so the controls go under the title, at the inline end (WCAG 1.4.10 reflow). */
    .twes-list-card-head-slotted .twes-list-card-title {
      flex-basis: 8rem;
    }
    .twes-list-card-title {
      font-size: var(--text-body);
      font-weight: var(--font-weight-semibold);
      line-height: var(--text-body--line-height);
    }
    .twes-list-card-slotted .twes-list-card-control {
      position: relative;
      z-index: 1;
    }
    .twes-list-card-line {
      display: flex;
      flex-wrap: wrap;
      grid-column: 1 / -1;
      align-items: baseline;
      column-gap: 0.75rem;
    }
    /* Each part beside the last, a part a cell draws on two lines (a number over its kind) beside its day, not above it.
       A part with no place to break (a city of 120 letters) breaks anywhere and stays whole inside the card: a flex
       part is never narrower than its longest word, and that word widened the page by 1,079 px on a phone. */
    .twes-list-card-subtitle {
      display: flex;
      flex-wrap: wrap;
      align-items: baseline;
      column-gap: 0.25rem;
      min-width: 0;
      margin: 0;
      overflow-wrap: anywhere;
    }
    .twes-list-card-amount {
      margin-inline-start: auto;
      font-size: var(--text-figure-cell);
      font-weight: var(--font-weight-strong);
      line-height: var(--text-figure-cell--line-height);
      white-space: nowrap;
    }

    /* An active filter's own remove button, inside its 2 rem chip: 1.75 rem, above the 24 px a target needs. */
    .mat-mdc-icon-button.twes-chip-remove {
      --mat-icon-button-state-layer-size: 1.75rem;
      width: 1.75rem;
      height: 1.75rem;
      padding: 0.25rem;
    }
    .twes-chip-remove .mat-icon {
      width: 1.25rem;
      height: 1.25rem;
      font-size: var(--text-xl);
    }
  `,
  // The list brings its paginator's texts itself: provided at the root, they put Material's paginator, its select and
  // the whole forms package on the first page.
  providers: [{ provide: MatPaginatorIntl, useClass: TranslatedPaginatorIntl }],
  // Escape anywhere inside the list lets its selection go.
  host: { '(keydown)': 'onListKey($event)' },
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DataList<Row> implements OnInit {
  private readonly settings = inject(SettingsFacade);
  /** Optional: a list drawn where no toast is provided (a dialog's preview, a spec) still deletes its views. */
  private readonly feedback = inject(Feedback, { optional: true });
  private readonly router = inject(Router, { optional: true });
  private readonly route = inject(ActivatedRoute, { optional: true });
  private readonly document = inject(DOCUMENT);
  private readonly direction = inject(Directionality);
  private readonly destroyRef = inject(DestroyRef);
  private readonly dialog = inject(MatDialog);
  private readonly translate = inject(TranslateService);
  private readonly format = inject(FormatFacade);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly injector = inject(Injector);
  private readonly typingPause = inject(TYPING_PAUSE);

  readonly descriptor = input.required<ListDescriptor<Row>>();
  readonly rows = input.required<readonly Row[]>();
  /**
   * Whether the screen is reading its rows. Required, so no list can say « vide » before its first answer: a shop owner
   * reads an empty list as lost data.
   */
  readonly loading = input.required<boolean>();
  /** Whether the last read failed, which the list says instead of calling itself empty. */
  readonly failed = input.required<boolean>();
  /**
   * Why, for a page whose own line does not say it: an answer the API gave is named after the list's sentence, a lost
   * connection adds nothing.
   */
  readonly failure = input<ReadFailure | null>(null);
  protected readonly failureNamed = computed(() => {
    const failure = this.failure();
    return failure === null || failure === 'network' ? null : refusalKey('feedback', failure);
  });
  /**
   * Whether that read failed because the API refused a filter it asked for (a facade's `readRefusedFilter()`): an
   * address kept from before, or typed by hand. Reading again would meet the same refusal, so the list says so and offers
   * to clear the search and the filters instead of « Réessayer ». Given the API's parameters refused, it names the filter
   * a person set under them (`refusedFilterOf`) and offers to take out that one alone.
   */
  readonly refusedFilter = input<boolean | RefusedFilter>(false);
  readonly testId = input('data-list');
  readonly rowTestId = input<((row: Row) => string) | null>(null);
  /** What the list says when there is nothing at all yet; null says a plain « nothing yet ». */
  readonly empty = input<EmptyState | null>(null);
  readonly emptyTestId = input('data-list-empty');
  /** How many rows the whole list holds when the API pages it; null when `rows` is the whole list. */
  readonly total = input<number | null>(null);
  /** What the API counted for each filter's options, shown on the chips of a paged list (docs/SPEC.md § 7, 2026-09-26). */
  readonly facetCounts = input<ListFacetCounts | null>(null);
  /** Where each picker of the « Filtres » panel searches, and how it names the records an address holds. */
  readonly pickSources = input<Readonly<Record<string, ListPickSource>>>({});
  /** The row whose record is open beside the list, marked so the eye and a screen reader find it (docs/SPEC.md § 7, 2026-09-26). */
  readonly activeRowId = input<string | null>(null);
  /** What a list the API pages wants shown: emitted on opening and on every change a person makes. */
  readonly queryChange = output<ListQuery>();
  /**
   * « Réessayer » pressed on a list that could not be read: the screen reads it again by the way it reads it on a live
   * change. A list the API pages also asks its page again through `queryChange`.
   */
  readonly retry = output<void>();
  /** The rows a person selected, by id: rows are read again on every live change, ids stay the same. */
  readonly selected = model<readonly string[]>([]);

  private readonly cells = contentChildren(DataListCell);
  protected readonly selectionActions = contentChild(DataListSelection);
  private readonly windowClass = inject(WINDOW_CLASS);
  /**
   * How much larger the text is than at 100 %. Every width here, declared, chosen or measured, is kept in 100 % pixels
   * and drawn times it, so a width saved at 125 % reads back the same at 100 %.
   */
  private readonly textFactor = inject(TextFactor).factor;

  private readonly setting = computed(() => listPreferencesSetting(this.descriptor().id));
  private readonly stored = computed(() => this.settings.value(this.setting()));
  protected readonly preferences = computed(() => this.stored()());
  private readonly viewsSetting = computed(() => listViewsSetting(this.descriptor().id));
  protected readonly views = computed(() => this.settings.value(this.viewsSetting())());

  protected readonly query = signal('');
  /** The words a list the API pages asked for: what was typed, once typing paused. */
  private readonly searched = signal('');
  private searchTimer: ReturnType<typeof setTimeout> | null = null;
  private lastQuery: string | null = null;
  protected readonly byApi = computed(() => this.total() !== null);
  protected readonly chosenFilters = signal<ListFilterValues>({});
  /** Moves on each time the filters are set other than by typing in the panel, which then lets go of a half-typed end. */
  protected readonly filtersRound = signal(0);
  /**
   * Whether the list holds a search or a filter to clear. A refused filter it does not hold (one the page's address adds
   * on its own, such as a lot) is said without the offer, which would ask the same question again.
   */
  protected readonly clearable = computed(
    () => this.query() !== '' || Object.keys(this.chosenFilters()).length > 0,
  );
  protected readonly viewsOpen = signal(false);
  protected readonly panelOpen = signal(false);
  /** What each picked record is called, by id, as it was picked or as the API answered it. */
  private readonly pickNames = signal<Readonly<Record<string, string>>>({});
  /** What each chip calls its record: one the page holds is named from there, so it is named once they are read. */
  private readonly namedPicks = computed(() => {
    const names: Record<string, string> = { ...this.pickNames() };
    for (const pick of this.descriptor().picks ?? []) {
      const held = this.pickSources()[pick.id]?.held;
      const chosen = filterValues(this.chosenFilters()[pick.id]);
      if (held === undefined || chosen.length === 0) continue;
      for (const record of held()) {
        if (chosen.includes(record.id)) names[record.id] = pickText(record);
      }
    }
    return names;
  });
  protected readonly viewName = signal('');
  protected readonly typedText = typedText;
  /** A view's name past its limit, kept whole as pasted and said under the field; saving waits until it fits. */
  protected readonly viewNameTooLong = computed(() => lengthSaid(this.viewName(), VIEW_NAME_MAX));
  protected readonly pageIndex = signal(0);
  private readonly chosenPageSize = this.settings.value(PRESENTATION.pageSize);
  /** The most rows a page holds here: what the list's API answers at most; none where the browser pages the rows. */
  private readonly pageCap = computed(
    () => this.descriptor().pageMax ?? (this.byApi() ? API_PAGE_MAX : Number.POSITIVE_INFINITY),
  );
  /** The sizes offered, the same on every list up to its cap. */
  protected readonly pageSizes = computed(() =>
    LIST_PAGE_SIZES.filter((size) => size <= this.pageCap()),
  );
  /**
   * The size a list opens at: the one the person chose for every list; past what this list's API answers, the largest
   * it does; on « Automatique », the list's own.
   */
  private readonly openingPageSize = computed(() => {
    const sizes = this.pageSizes();
    const chosen = Number(this.chosenPageSize());
    if (sizes.includes(chosen)) return chosen;
    if (chosen > this.pageCap()) return sizes.at(-1) ?? DEFAULT_OPENING_SIZE;
    return this.descriptor().opensAt ?? DEFAULT_OPENING_SIZE;
  });
  /** What this list holds at most, where the person chose more for every list: said under its pages. */
  protected readonly cappedAt = computed(() =>
    Number(this.chosenPageSize()) > this.pageCap() ? this.pageCap() : null,
  );
  /**
   * A size the address named: it wins over the one the person chose for every list until they pick another here, that
   * choice being read, on a cold start, after the list opened.
   */
  private readonly addressSize = signal<number | null>(null);
  protected readonly pageSize = linkedSignal(() => this.addressSize() ?? this.openingPageSize());
  protected readonly chooserOpen = signal(false);
  private readonly liveWidth = signal<{ id: string; width: number } | null>(null);
  private readonly tableBox = viewChild<ElementRef<HTMLElement>>('tableBox');
  private readonly cardList = viewChild<ElementRef<HTMLElement>>('cardList');
  private readonly toolbar = viewChild<ElementRef<HTMLElement>>('toolbar');
  /**
   * The toolbar's height as last drawn: on a wide window the bar standing in its place keeps it, so the rows stay under
   * the pointer between one box and the next. Null before it is measured, and where there is no layout.
   */
  protected readonly toolbarHeight = signal<number | null>(null);
  /** How wide the table's card is, once measured; null before, and where there is no layout. */
  private readonly boxWidth = signal<number | null>(null);
  /** The card's width in 100 % pixels, what the columns' widths are weighed against. */
  private readonly cardWidth = computed(() => {
    const box = this.boxWidth();
    return box === null ? null : box / this.textFactor();
  });
  /**
   * How wide each column's widest value drew, its padding included, by column id: a column hidden for width keeps
   * what it last measured, so it comes back only once the card has room for it, until other rows replace those it
   * was measured on.
   */
  private readonly widest = signal<ReadonlyMap<string, number>>(new Map(), { equal: sameWidths });
  /** Whether columns sit past the card's end edge, under the pinned actions: a shadow then says so. */
  protected readonly scrollsOn = signal(false);

  /** The columns a person shows: what the chooser ticks and a phone's cards list. */
  protected readonly columns = computed(() =>
    resolveColumns(this.descriptor(), this.preferences()),
  );
  /**
   * The columns shown that the card is too narrow for (`fitColumns`): each gives way whole rather than be cut, the
   * lowest priority first, and the chooser says so. Never the column a row opens on, nor one that cannot be hidden;
   * a phone's cards hide nothing. Weighed against the actions as icons, since their word gives way first.
   */
  private readonly squeezed = computed<ReadonlySet<string>>(() => {
    if (this.asCards()) return new Set();
    const link = this.linkColumnId();
    return fitColumns(
      this.columns().map((column) => ({
        id: column.id,
        width: this.columnWidth(column),
        priority: FIT_PRIORITY[column.priority ?? 'normal'],
        hideable: column.hideable !== false && column.id !== link,
      })),
      (this.hasRowControls() ? this.iconActionsWidth() : 0) + this.selectWidth(),
      this.cardWidth(),
    );
  });
  /** What the table draws: the columns shown that fit, each at its own width. */
  protected readonly shownColumns = computed(() => {
    const squeezed = this.squeezed();
    return this.columns().filter((column) => !squeezed.has(column.id));
  });
  /**
   * The row's own buttons: what this row can take that is not rare, its next step first, at most two; the rest waits
   * in « ⋮ ». Destructive is never a button, whatever its frequency: a button under the pointer is the wrong place
   * for it.
   */
  protected rowButtons(row: Row): readonly RowAction<Row>[] {
    return this.rowOffered(row).buttons;
  }
  /** A phone card's next step, written out at its foot, where the card's whole width is the button's. */
  protected cardNext(row: Row): RowAction<Row> | null {
    return this.rowButtons(row).find((action) => action.next?.(row) === true) ?? null;
  }
  /** What a phone card's head keeps beside its title: the buttons but the next step, as icons. */
  protected cardHead(row: Row): readonly RowAction<Row>[] {
    return this.rowButtons(row).filter((action) => action.next?.(row) !== true);
  }
  /** The row's « ⋮ »: the rare, what the buttons had no room for, by group, what is final last. */
  protected rowMenu(row: Row): readonly RowAction<Row>[] {
    return this.rowOffered(row).menu;
  }
  /** What a « ⋮ » entry does to the row's record, as the record bar says it: what it asks, or annulable, or nothing. */
  protected kindOn(action: RowAction<Row>, row: Row): string | null {
    return action.confirm?.(row).kind ?? (action.undoable === true ? 'annulable' : null);
  }
  private rowOffered(row: Row): { buttons: RowAction<Row>[]; menu: RowAction<Row>[] } {
    const shown = this.shownActions(this.descriptor().actions ?? [], row);
    const visible = shown.filter((action) => !rareOn(action, row));
    const ordered = [
      ...visible.filter((action) => action.next?.(row) === true),
      ...visible.filter((action) => action.next?.(row) !== true),
    ];
    const buttons = ordered.slice(0, ROW_BUTTONS);
    const folded = [
      ...ordered.slice(ROW_BUTTONS),
      ...shown.filter((action) => rareOn(action, row)),
    ];
    return {
      buttons,
      menu: [
        ...menuOrder(folded.filter((action) => action.destructive !== true)),
        ...folded.filter((action) => action.destructive === true),
      ],
    };
  }
  /**
   * A row's next step shows its word beside its icon on a wide window, and only where every column shown keeps its
   * place beside it: the word gives way before any column does. Unmeasured, as before the first layout, it shows.
   */
  protected readonly rowWords = computed(() => {
    const actions = this.descriptor().actions ?? [];
    if (this.windowClass() !== 'expanded' || !actions.some((action) => action.next !== undefined)) {
      return false;
    }
    const card = this.cardWidth();
    return (
      card === null ||
      (this.squeezed().size === 0 &&
        this.selectWidth() + this.declaredColumns() + this.iconActionsWidth() + ACTION_WORD <= card)
    );
  });
  protected readonly labelOn = labelOn;
  protected readonly isNext = (action: RowAction<Row>, row: Row): boolean =>
    action.next?.(row) === true;
  /** Whether the row has a trailing column at all: a list that declares no action does not pay for one. */
  protected readonly hasRowControls = computed(() => (this.descriptor().actions ?? []).length > 0);

  /** Whether rows can be selected on this list at all. */
  protected readonly selectable = computed(() => this.descriptor().selection !== undefined);
  /** A phone selects once « Sélectionner » is pressed or a card held: its cards carry no box before. */
  protected readonly selecting = signal(false);
  private readonly selectedIds = computed(() => new Set(this.selected()));
  /** Selecting: the bar stands where the toolbar was, and the rows' own actions wait. */
  protected readonly selectionOn = computed(
    () => this.selectable() && (this.selected().length > 0 || this.selecting()),
  );
  /** A table always leads with the boxes; a card only while selecting. */
  protected readonly showBoxes = computed(
    () => this.selectable() && (!this.asCards() || this.selectionOn()),
  );
  private readonly pageIds = computed(() => this.page().rows.map(this.descriptor().rowId));
  /** The header box: ticked when every row of the page is, half-ticked when some are. */
  protected readonly pageTicked = computed(() => {
    const ids = this.pageIds();
    const chosen = this.selectedIds();
    const count = ids.filter((id) => chosen.has(id)).length;
    return { all: ids.length > 0 && count === ids.length, some: count > 0 && count < ids.length };
  });
  /** The table's leading cell, on a list that selects. */
  private readonly selectWidth = computed(() =>
    this.selectable() && !this.asCards() ? SELECT_WIDTH : 0,
  );
  /**
   * What the rows shown are, as one string: a computed of it notifies only when it changes, so settings read again
   * with the same values never let a selection go.
   */
  private readonly shownRows = computed(() =>
    JSON.stringify([
      this.query(),
      this.chosenFilters(),
      this.sort(),
      this.pageIndex(),
      this.pageSize(),
    ]),
  );
  private pressTimer: ReturnType<typeof setTimeout> | null = null;
  private pressAt: { x: number; y: number } | null = null;
  /** A long press selected: the click its release makes must not open the record. */
  private pressSelected = false;

  /**
   * Which column carries the link that opens the record: the one the list named, else the first that cannot be
   * hidden — a link a person can hide is a record they can no longer open.
   */
  protected readonly linkColumnId = computed(() => {
    const descriptor = this.descriptor();
    if (descriptor.link === undefined) return null;
    return (
      descriptor.linkColumn ??
      descriptor.columns.find((column) => column.hideable === false)?.id ??
      descriptor.columns[0]?.id ??
      null
    );
  });

  /** Where the row's record opens, or null: a list that opens none, or a row whose page its reader may not open. */
  protected rowLink(row: Row): unknown[] | null {
    return this.descriptor().link?.(row) ?? null;
  }

  /**
   * On a phone the list stops being a table (design review finding 1): the same rows, laid out as cards. The
   * boundary is the shell's own, so a list and the shell cannot disagree about where a phone ends.
   */
  protected readonly asCards = computed(() => this.windowClass() === 'compact');

  /**
   * The column a card leads with: the one carrying the link, else the first that cannot be hidden — a card whose
   * heading a person could hide is a record they can no longer tell apart.
   */
  protected readonly titleColumn = computed(() => {
    const columns = this.columns();
    const named = this.linkColumnId();
    return (
      columns.find((column) => column.id === named) ??
      columns.find((column) => column.hideable === false) ??
      columns[0] ??
      null
    );
  });

  /** What the card lists under its heading: every visible column but the one already in the heading. */
  protected readonly cardColumns = computed(() => {
    const title = this.titleColumn();
    return this.columns().filter((column) => column.id !== title?.id);
  });

  /**
   * The phone card's slots (`cardTitle`, `cardSubtitle`, `cardAmount`, `cardStatus`), as columns, or null for a list
   * naming none, whose card keeps every column as a pair. A slot reads its column whether or not a person hid it from
   * the table: the card is laid out by the list, and the record is one tap away.
   */
  protected readonly cardSlots = computed(() => {
    const descriptor = this.descriptor();
    if (descriptor.cardTitle === undefined) return null;
    const known = new Map(descriptor.columns.map((column) => [column.id, column] as const));
    const pick = (ids: readonly string[] | undefined): ListColumn<Row>[] =>
      (ids ?? []).flatMap((id) => known.get(id) ?? []);
    const title = known.get(descriptor.cardTitle) ?? this.titleColumn();
    const subtitle = pick(descriptor.cardSubtitle);
    const amount = pick(descriptor.cardAmount);
    const status =
      descriptor.cardStatus === undefined ? undefined : known.get(descriptor.cardStatus);
    const slotted = new Set(
      [title, ...subtitle, ...amount, status].flatMap((column) => (column ? [column.id] : [])),
    );
    // One more pair at most (the proposal's row 3): the first visible column the slots leave, in the person's order.
    const rest = this.columns().filter((column) => !slotted.has(column.id));
    return { title, subtitle, amount, status, rest };
  });

  /** The parts of a card's second row this row has anything in. */
  protected cardParts(row: Row): ListColumn<Row>[] {
    return (this.cardSlots()?.subtitle ?? []).filter((column) => this.inCard(column, row));
  }

  /** The amount a card shows for this row: the first of its columns the row has anything in. */
  protected cardAmountOf(row: Row): ListColumn<Row> | null {
    return (this.cardSlots()?.amount ?? []).find((column) => this.inCard(column, row)) ?? null;
  }

  /** The one further pair a slotted card names, if the row has anything in what the slots leave. */
  protected cardExtra(row: Row): ListColumn<Row> | null {
    return (this.cardSlots()?.rest ?? []).find((column) => this.inCard(column, row)) ?? null;
  }

  /**
   * On a phone the choices wait behind « Filtres (n) » with the intervals and pickers, so the toolbar keeps to the search
   * and its tools and the first card stays on the first screen.
   */
  protected readonly foldsFacets = computed(() => this.asCards() && this.filters().length > 0);
  /** Whether the toolbar offers « Filtres »: something waits behind it. */
  protected readonly hasFilterButton = computed(() => this.hasPanel() || this.foldsFacets());

  /** Whether a card names this field for the row: a label with nothing under it reads as data that is missing. */
  protected inCard(column: ListColumn<Row>, row: Row): boolean {
    if (column.shown) return column.shown(row);
    if (this.cellTemplates().has(column.id)) return true;
    const value = column.value(row);
    return value !== null && value !== '';
  }

  /** A cell with no template of its own: a day or a figure stored for the machine is written as the reader reads it. */
  protected written(column: ListColumn<Row>, row: Row): CellValue {
    const value = column.value(row);
    if (value === null || value === '' || column.written === undefined) return value;
    return column.written === 'day'
      ? this.format.day(String(value))
      : this.format.decimal(String(value));
  }

  protected readonly columnIds = computed(() => [
    ...(this.selectWidth() > 0 ? [SELECT_COLUMN] : []),
    ...this.shownColumns().map((column) => column.id),
    ...(this.hasRowControls() ? [ACTIONS_COLUMN] : []),
  ]);

  /** The actions of one row, with those it cannot take left out rather than shown disabled. */
  protected shownActions(actions: readonly RowAction<Row>[], row: Row): readonly RowAction<Row>[] {
    return actions.filter((action) => action.shown?.(row) ?? true);
  }

  /**
   * Delegated to the same `runAction` the toolbar, the keyboard and the palette use, so a row's own delete cannot
   * be the one destructive control on the screen that never asks (row 106). This knows only how to ASK.
   */
  protected runAction(action: RowAction<Row>, row: Row): void {
    runAction(
      {
        disabled: action.disabled?.(row),
        run: () => action.run?.(row),
        confirm: action.confirm?.(row),
      },
      (confirm) =>
        this.dialog
          .open<ConfirmDialog, ActionConfirm, boolean>(ConfirmDialog, {
            data: confirm,
            autoFocus: 'dialog',
          })
          .afterClosed(),
    );
  }
  /** Every column with the person's choice, and whether the card is too narrow to draw it now. */
  protected readonly chooser = computed(() =>
    orderColumns(this.descriptor(), this.preferences()).map((column) => ({
      column,
      visible: isColumnVisible(column, this.preferences()),
      squeezed: this.squeezed().has(column.id),
    })),
  );
  /** A sort the address named: it wins over the one a person saved until they pick another. */
  private readonly addressSort = signal<ListSort | null>(null);
  protected readonly sort = computed<ListSort | null>(
    () => this.addressSort() ?? this.preferences().sort ?? this.descriptor().defaultSort ?? null,
  );
  /** The layout as the screen draws it: the person's, sorted as the address says while it does. */
  private readonly shownLayout = computed<ListPreferences>(() => {
    const sort = this.addressSort();
    return sort === null ? this.preferences() : { ...this.preferences(), sort };
  });
  protected readonly filterable = computed(() =>
    this.descriptor().columns.some((column) => column.filterable),
  );
  protected readonly filters = computed(() => this.descriptor().filters ?? []);
  /**
   * Each filter's choices with how many rows each would show: counted over the rows the text filter and the other
   * filters leave, so a number never promises rows the next click cannot deliver. The rows are all on the page, so
   * the count is exact.
   */
  protected readonly facets = computed(() => {
    const chosen = this.chosenFilters();
    if (this.byApi()) {
      // The page holds a part of the rows only: a count over it would be wrong, so only what the API counted is shown.
      const counted = this.facetCounts();
      return this.filters().map((filter) => ({
        filter,
        chosen: chosen[filter.id] ?? '',
        chosenList: filterValues(chosen[filter.id]),
        total: counted?.[filter.id]?.total ?? null,
        options: filter.options.map((option) => ({
          option,
          count: counted?.[filter.id]?.options[option.value] ?? null,
        })),
      }));
    }
    const searched = filterRows(this.rows(), this.descriptor().columns, this.query());
    return this.filters().map((filter) => {
      const others = Object.fromEntries(Object.entries(chosen).filter(([id]) => id !== filter.id));
      const base = applyFilters(searched, this.filters(), others);
      return {
        filter,
        chosen: chosen[filter.id] ?? '',
        chosenList: filterValues(chosen[filter.id]),
        total: base.length,
        options: filter.options.map((option) => ({
          option,
          count: base.filter((row) => filterHolds(filter, row, option.value)).length,
        })),
      };
    });
  });
  protected readonly chips = computed(() =>
    activeFilterChips(this.descriptor(), this.chosenFilters(), this.namedPicks()),
  );
  protected readonly hasPanel = computed(
    () => (this.descriptor().ranges ?? []).length + (this.descriptor().picks ?? []).length > 0,
  );
  /** What the « Filtres » button counts: the chips a person could take off, so the number and the row of chips agree. */
  protected readonly activeCount = computed(() => this.chips().length);
  /** The saved view that matches what the screen shows now, if any. */
  protected readonly currentViewId = computed(() => {
    // A layout naming no sort is sorted as the list declares, so it is the same view as one naming that sort.
    const sorted = (layout: ListPreferences): ListPreferences => ({
      ...layout,
      sort: layout.sort ?? this.descriptor().defaultSort ?? null,
    });
    const now = viewState(this.query(), this.chosenFilters(), sorted(this.shownLayout()));
    return (
      this.views().find((view) => viewState(view.query, view.filters, sorted(view.layout)) === now)
        ?.id ?? null
    );
  });
  protected readonly cellTemplates = computed(
    () => new Map(this.cells().map((cell) => [cell.column(), cell.template] as const)),
  );
  protected readonly page = computed(() => {
    const total = this.total();
    if (total !== null) {
      return { rows: this.rows(), pageIndex: this.pageIndex(), total };
    }
    const columns = this.descriptor().columns;
    const narrowed = applyFilters(this.rows(), this.filters(), this.chosenFilters());
    const shown = sortRows(filterRows(narrowed, columns, this.query()), columns, this.sort());
    return paginate(shown, this.pageIndex(), this.pageSize());
  });
  /** Whenever a list can be paged at all: the rows-per-page chooser stays reachable even when every row fits. */
  protected readonly paged = computed(() => {
    const sizes = this.pageSizes();
    const total = this.page().total;
    return total > 0 && (sizes.length > 1 || total > (sizes[0] ?? Infinity));
  });
  /** A page the API answered with no row while it counts some: one past the last, left for the last one. */
  private readonly pastTheRows = computed(
    () => this.rows().length === 0 && (this.total() ?? 0) > 0,
  );
  /** Nothing to show because there is nothing at all, not because of what a person asked for. */
  protected readonly nothingAtAll = computed(
    () =>
      this.rows().length === 0 &&
      (!this.byApi() || (this.searched() === '' && Object.keys(this.chosenFilters()).length === 0)),
  );
  /** What the list says in place of rows when it shows none. */
  protected readonly blank = computed<'loading' | 'failed' | 'empty' | 'no-match'>(() => {
    if (this.loading()) return 'loading';
    if (this.failed()) return 'failed';
    if (this.pastTheRows()) return 'loading';
    return this.nothingAtAll() ? 'empty' : 'no-match';
  });
  protected readonly actionsColumn = ACTIONS_COLUMN;
  protected readonly selectColumn = SELECT_COLUMN;
  protected readonly selectWidthPx = SELECT_WIDTH;
  /** As wide as the most a row can hold as icons: its buttons, and « ⋮ » when anything can fold into it. */
  private readonly iconActionsWidth = computed(() => {
    const actions = this.descriptor().actions ?? [];
    const standing = actions.filter((action) => action.rare !== true).length;
    const folds =
      standing > ROW_BUTTONS ||
      actions.some((action) => action.rare !== undefined && action.rare !== false);
    return ACTIONS_PADDING + ACTION_SLOT * (Math.min(standing, ROW_BUTTONS) + (folds ? 1 : 0));
  });
  /** The same, and the next step's word where it shows. */
  protected readonly actionsWidth = computed(
    () => this.iconActionsWidth() + (this.rowWords() ? ACTION_WORD : 0),
  );
  protected readonly minWidth = MIN_WIDTH;
  protected readonly maxWidth = MAX_WIDTH;
  private readonly declaredColumns = computed(() =>
    this.shownColumns().reduce((sum, column) => sum + this.columnWidth(column), 0),
  );
  /** At least the sum of the columns, so a narrow screen scrolls the list's own container and never the page. */
  protected readonly tableWidth = computed(
    () =>
      this.selectWidth() +
      this.shownColumns().reduce((sum, column) => sum + this.widthOf(column), 0) +
      (this.hasRowControls() ? this.actionsWidth() : 0),
  );

  private stopResize: (() => void) | null = null;
  /** The rows this list has shown since it opened, by id; null until it first has some (docs/SPEC.md § 7, 2026-09-17). */
  private seen: Set<string> | null = null;
  /** The rows that arrived last while the list was open: another tab or person added them. */
  protected readonly arrived = signal<ReadonlySet<string>>(new Set());
  /** How many of those the page does not show, sorted onto another page or hidden by a filter. */
  protected readonly arrivedElsewhere = computed(() => {
    const arrived = this.arrived();
    if (arrived.size === 0 || this.byApi()) return 0;
    const rowId = this.descriptor().rowId;
    const onPage = new Set(this.page().rows.map(rowId));
    return this.rows().filter((row) => arrived.has(rowId(row)) && !onPage.has(rowId(row))).length;
  });

  constructor() {
    this.destroyRef.onDestroy(() => {
      this.stopResize?.();
      if (this.searchTimer !== null) clearTimeout(this.searchTimer);
      this.cancelPress();
    });
    effect((onCleanup) => {
      const bar = this.toolbar()?.nativeElement;
      if (bar === undefined || typeof ResizeObserver === 'undefined') return;
      const observer = new ResizeObserver(() => this.toolbarHeight.set(bar.offsetHeight));
      observer.observe(bar);
      onCleanup(() => observer.disconnect());
    });
    effect((onCleanup) => {
      const cards = this.cardList()?.nativeElement;
      if (cards === undefined) return;
      cards.addEventListener('click', this.swallowPressClick, true);
      onCleanup(() => cards.removeEventListener('click', this.swallowPressClick, true));
    });
    // A selection is of the page as it was chosen on: another page, order, words or filters let it go whole, even where
    // a selected row is still shown, so an action never runs on a selection made under other conditions.
    effect(() => {
      this.shownRows();
      untracked(() => this.dropSelection());
    });
    // A column given way keeps the width it measured, so it does not come and go as the card moves; but that width is
    // its rows'. Once the page shows other rows (a filter, another page), it is forgotten, and the column is measured
    // again on them if the card has room for what it declares. A live reload answering the same rows keeps it.
    let rowsMeasured: string | null = null;
    effect(() => {
      const rows = this.pageIds().join('\n');
      if (this.loading() || rows === rowsMeasured) return;
      rowsMeasured = rows;
      untracked(() => {
        const shown = new Set(this.shownColumns().map((column) => column.id));
        this.widest.set(new Map([...this.widest()].filter(([id]) => shown.has(id))));
      });
    });
    // A row that left the page leaves the selection, once the page has been read: while it is read the rows may be the
    // last answer's, and a selection must survive a live reload that answers the same rows.
    effect(() => {
      const ids = new Set(this.pageIds());
      if (this.loading()) return;
      untracked(() => {
        const kept = this.selected().filter((id) => ids.has(id));
        if (kept.length !== this.selected().length) this.selected.set(kept);
      });
    });
    // The card's width moves with the window, the menu folding and the panel beside the list; the table's with the
    // columns shown. jsdom has no ResizeObserver, and no layout to fit either.
    effect((onCleanup) => {
      const box = this.tableBox()?.nativeElement;
      if (box === undefined || typeof ResizeObserver === 'undefined') return;
      const measure = (): void => {
        this.boxWidth.set(box.clientWidth);
        this.scrollsOn.set(scrolledFromStart(box) + box.clientWidth < box.scrollWidth - 1);
      };
      const observer = new ResizeObserver(measure);
      observer.observe(box);
      if (box.firstElementChild !== null) observer.observe(box.firstElementChild);
      box.addEventListener('scroll', measure, { passive: true });
      // The values are measured again whenever the rows' text changes (another page, another language, a live
      // reload) and once a font has loaded, which redraws every text; once a frame at most.
      const view = this.document.defaultView;
      let frame = 0;
      const remeasure = (): void => {
        if (frame !== 0 || view === null) return;
        frame = view.requestAnimationFrame(() => {
          frame = 0;
          this.measureValues(box);
        });
      };
      const values = new MutationObserver(remeasure);
      values.observe(box, { childList: true, subtree: true, characterData: true });
      this.document.fonts?.addEventListener('loadingdone', remeasure);
      remeasure();
      onCleanup(() => {
        observer.disconnect();
        values.disconnect();
        this.document.fonts?.removeEventListener('loadingdone', remeasure);
        if (frame !== 0) view?.cancelAnimationFrame(frame);
        box.removeEventListener('scroll', measure);
      });
    });
    // A page whose last row was deleted, here or elsewhere, and one an address names past the end: the last page is
    // asked for in its place, as `paginate` lands on it where the browser pages the rows.
    effect(() => {
      if (this.loading() || this.failed() || !this.pastTheRows()) return;
      const last = Math.ceil((this.total() ?? 0) / this.pageSize()) - 1;
      if (this.pageIndex() > last) untracked(() => this.pageIndex.set(last));
    });
    effect(() => {
      if (!this.byApi()) return;
      const query = this.wanted();
      untracked(() => this.ask(query));
    });
    effect(() => {
      // A record named by the address only has its id: ask for its name once, whatever the picker offers now.
      const names = this.pickNames();
      const sources = this.pickSources();
      for (const pick of this.descriptor().picks ?? []) {
        const missing = filterValues(this.chosenFilters()[pick.id]).filter((id) => !(id in names));
        const byIds = sources[pick.id]?.byIds;
        if (missing.length > 0 && byIds) untracked(() => void this.nameRecords(byIds, missing));
      }
    });
    effect(() => {
      const rows = this.rows();
      untracked(() => this.noteArrivals(rows));
    });
  }

  /** What the address last said of this list, and what the list wrote into it that has not landed yet. */
  private addressSeen = '';
  private addressWritten: string | null = null;

  /**
   * A list the API pages opens on what the address names, and follows it while it stays open: a link to this same list
   * (a scan's « Rechercher », its own menu entry) or « Précédent » changes the address without opening the page again.
   */
  ngOnInit(): void {
    const route = this.route;
    if (!this.byApi() || !route) return;
    this.addressSeen = this.saidOfList(route.snapshot.queryParamMap);
    this.readAddress(route.snapshot.queryParamMap);
    route.queryParamMap.pipe(takeUntilDestroyed(this.destroyRef)).subscribe((params) => {
      const said = this.saidOfList(params);
      // Changed for the page alone (a record opened over the list): what is typed and chosen here stays.
      if (said === this.addressSeen) return;
      this.addressSeen = said;
      const own = said === this.addressWritten;
      this.addressWritten = null;
      if (!own) this.readAddress(params);
    });
  }

  /** The part of an address this list reads, to tell a change of it from a change of anything else. */
  private saidOfList(params: ParamMap): string {
    const keys = ['q', 'sort', 'page', 'size', ...this.filterKeys(this.descriptor())];
    return JSON.stringify(
      keys
        .filter((key) => params.has(key))
        .sort()
        .map((key) => [key, params.get(key)]),
    );
  }

  /** Takes up the state an address names, and nothing of the former one; what it does not recognise is left out. */
  private readAddress(params: ParamMap): void {
    const descriptor = this.descriptor();
    this.search(params.get('q') ?? '', false);
    const chosen: ListFilterValues = {};
    for (const filter of descriptor.filters ?? []) {
      // A facet offering nothing yet is one whose options are the company's own (its groups, its establishments), read
      // after the list opens: what the address names stays, and the API, which refuses or finds nothing, judges it.
      const held = filterValues(params.get(filter.id) ?? undefined).filter(
        (value) =>
          filter.options.length === 0 || filter.options.some((option) => option.value === value),
      );
      // A single-choice filter takes the first value an address names, as it took the only one before.
      const kept = filter.multiple ? held : held.slice(0, 1);
      if (kept.length > 0) chosen[filter.id] = joinValues(kept);
    }
    for (const range of descriptor.ranges ?? []) {
      for (const end of range.kind === 'day'
        ? (['from', 'to'] as const)
        : (['min', 'max'] as const)) {
        const value = params.get(rangeKey(range.id, end));
        if (value !== null && validRangeValue(range.kind, value))
          chosen[rangeKey(range.id, end)] = value;
      }
    }
    for (const pick of descriptor.picks ?? []) {
      const ids = idValues(params.get(pick.id) ?? undefined);
      if (ids.length > 0) chosen[pick.id] = joinValues(ids);
    }
    this.setFilters(chosen);
    const sort = params.get('sort');
    const column = sort?.replace(/^-/, '');
    this.addressSort.set(
      sort && descriptor.columns.some((known) => known.id === column && known.sortable)
        ? { column: column!, direction: sort.startsWith('-') ? 'desc' : 'asc' }
        : null,
    );
    const size = Number(params.get('size'));
    this.addressSize.set(this.pageSizes().includes(size) ? size : null);
    const page = Number(params.get('page'));
    this.pageIndex.set(Number.isSafeInteger(page) && page > 1 ? page - 1 : 0);
  }

  /** The page a person's choices ask for. */
  private readonly wanted = computed<ListQuery>(() => ({
    query: this.searched(),
    filters: this.chosenFilters(),
    sort: this.sort(),
    pageIndex: this.pageIndex(),
    pageSize: this.pageSize(),
  }));

  /** Reads a list that failed again: the same page, asked once more though it was asked already. */
  protected tryAgain(): void {
    if (this.byApi()) {
      this.lastQuery = null;
      this.ask(this.wanted());
    }
    this.retry.emit();
  }

  /**
   * Asks for another page unless it is the one already asked for, as an option picked again or a view with the same
   * choices would. The next rows answer a new question, so none of them "arrived".
   */
  private ask(query: ListQuery): void {
    const key = JSON.stringify([
      query.query,
      Object.entries(query.filters).sort(([a], [b]) => a.localeCompare(b)),
      query.sort,
      query.pageIndex,
      query.pageSize,
    ]);
    if (key === this.lastQuery) return;
    this.lastQuery = key;
    this.seen = null;
    this.arrived.set(new Set());
    this.queryChange.emit(query);
    this.keepInAddress(query);
  }

  /** Writes the state into the address, leaving it untouched when it already says so (as on opening). */
  private keepInAddress(query: ListQuery): void {
    if (!this.router || !this.route) return;
    const descriptor = this.descriptor();
    const defaultSort = descriptor.defaultSort ?? null;
    const sorted =
      query.sort === null ||
      (query.sort.column === defaultSort?.column && query.sort.direction === defaultSort.direction)
        ? null
        : `${query.sort.direction === 'desc' ? '-' : ''}${query.sort.column}`;
    const queryParams: Params = {
      q: query.query === '' ? null : query.query,
      ...Object.fromEntries(
        this.filterKeys(descriptor).map((key) => [key, query.filters[key] ?? null]),
      ),
      sort: sorted,
      page: query.pageIndex === 0 ? null : String(query.pageIndex + 1),
      size: query.pageSize === this.openingPageSize() ? null : String(query.pageSize),
    };
    const current = this.route.snapshot.queryParamMap;
    if (Object.entries(queryParams).every(([key, value]) => current.get(key) === value)) return;
    this.addressWritten = this.saidOfList(
      convertToParamMap(
        Object.fromEntries(Object.entries(queryParams).filter(([, value]) => value !== null)),
      ),
    );
    void this.router.navigate([], {
      relativeTo: this.route,
      queryParams,
      queryParamsHandling: 'merge',
      replaceUrl: true,
    });
  }

  /** Every key a list's query can hold for its filters: the facets, both ends of each interval, the pickers. */
  private filterKeys(descriptor: ListDescriptor<Row>): string[] {
    return [
      ...(descriptor.filters ?? []).map((filter) => filter.id),
      ...(descriptor.ranges ?? []).flatMap((range) =>
        (range.kind === 'day' ? (['from', 'to'] as const) : (['min', 'max'] as const)).map((end) =>
          rangeKey(range.id, end),
        ),
      ),
      ...(descriptor.picks ?? []).map((pick) => pick.id),
    ];
  }

  private async nameRecords(
    byIds: NonNullable<ListPickSource['byIds']>,
    ids: readonly string[],
  ): Promise<void> {
    // Marked as asked first, so a failing lookup is not repeated on every change; the chip then shows the id.
    this.pickNames.update((names) => ({
      ...Object.fromEntries(ids.map((id) => [id, id])),
      ...names,
    }));
    try {
      const records = await byIds(ids);
      this.pickNames.update((names) => ({
        ...names,
        ...Object.fromEntries((records ?? []).map((record) => [record.id, pickText(record)])),
      }));
    } catch {
      // failure-kept: the id stays as the chip's text; the filter itself still applies.
    }
  }

  /** The words take effect at once on a list with every row, after a pause on a list the API pages. */
  private search(words: string, pause: boolean): void {
    this.query.set(words);
    this.pageIndex.set(0);
    if (this.searchTimer !== null) clearTimeout(this.searchTimer);
    this.searchTimer = null;
    if (!pause || !this.byApi()) {
      this.searched.set(words);
      return;
    }
    this.searchTimer = setTimeout(() => {
      this.searchTimer = null;
      this.searched.set(words);
    }, this.typingPause);
  }

  protected isActive(row: Row): boolean {
    const active = this.activeRowId();
    return active !== null && this.descriptor().rowId(row) === active;
  }

  protected isArrived(row: Row): boolean {
    return this.arrived().has(this.descriptor().rowId(row));
  }

  protected isSelected(row: Row): boolean {
    return this.selectedIds().has(this.descriptor().rowId(row));
  }

  /** What a row's box is named: the record it selects, so a reader hears which of twenty-five boxes this is. */
  protected selectLabel(row: Row): { key: string; params: Record<string, string> } {
    const own = this.descriptor().selection?.labelOf?.(row);
    if (own) return own;
    const value = this.titleColumn()?.value(row);
    return { key: 'list.select_row', params: { name: value === null ? '' : String(value ?? '') } };
  }

  protected toggleRow(row: Row): void {
    const id = this.descriptor().rowId(row);
    this.selected.update((ids) =>
      ids.includes(id) ? ids.filter((each) => each !== id) : [...ids, id],
    );
  }

  /** The header box: the whole page when any of it is left, else none of it. */
  protected togglePage(): void {
    const ids = this.pageIds();
    this.selected.set(this.pageTicked().all ? [] : ids);
  }

  protected startSelecting(): void {
    this.selecting.set(true);
  }

  /** « Tout désélectionner » or Escape: the bar goes, so the focus goes where selecting starts again. */
  protected clearSelection(): void {
    this.dropSelection();
    afterNextRender(
      () => {
        const target = this.asCards()
          ? this.host.nativeElement.querySelector<HTMLElement>('[data-testid="list-select-mode"]')
          : this.host.nativeElement.querySelector<HTMLElement>(
              '[data-testid="list-select-page"] input',
            );
        target?.focus();
      },
      { injector: this.injector },
    );
  }

  private dropSelection(): void {
    this.selecting.set(false);
    if (this.selected().length > 0) this.selected.set([]);
  }

  /** Escape lets a selection go; taken, it goes no further, so the sheet or the sidebar behind keeps itself. */
  protected onListKey(event: KeyboardEvent): void {
    if (event.key !== 'Escape' || !this.selectionOn()) return;
    event.preventDefault();
    event.stopPropagation();
    this.clearSelection();
  }

  /** A finger resting on a card selects it, as a phone's own long press does; a mouse never does. */
  protected pressStart(event: PointerEvent, row: Row): void {
    if (!this.selectable() || event.pointerType === 'mouse') return;
    this.cancelPress();
    this.pressSelected = false;
    this.pressAt = { x: event.clientX, y: event.clientY };
    this.pressTimer = setTimeout(() => {
      this.pressTimer = null;
      this.pressSelected = true;
      this.selecting.set(true);
      if (!this.isSelected(row)) this.toggleRow(row);
    }, LONG_PRESS_MS);
  }

  protected pressMove(event: PointerEvent): void {
    const at = this.pressAt;
    if (at === null) return;
    if (Math.hypot(event.clientX - at.x, event.clientY - at.y) > LONG_PRESS_SLOP)
      this.cancelPress();
  }

  protected cancelPress(): void {
    if (this.pressTimer !== null) clearTimeout(this.pressTimer);
    this.pressTimer = null;
    this.pressAt = null;
  }

  /** The browser's own menu for a link would open over the cards at the moment a long press selects. */
  protected onCardMenu(event: Event): void {
    if (this.pressTimer !== null || this.pressSelected) event.preventDefault();
  }

  /**
   * The release of a long press clicks the card's link: caught before the link sees it, so selecting never opens the
   * record. Listened in the capture phase, ahead of the link's own handler.
   */
  protected readonly swallowPressClick = (event: Event): void => {
    if (!this.pressSelected) return;
    this.pressSelected = false;
    event.preventDefault();
    event.stopPropagation();
  };

  /** Shows the page holding the first row that arrived out of sight, clearing the filters if they hide it. */
  protected showArrivals(): void {
    const rowId = this.descriptor().rowId;
    const onPage = new Set(this.page().rows.map(rowId));
    const target = this.rows().find(
      (row) => this.arrived().has(rowId(row)) && !onPage.has(rowId(row)),
    );
    if (target === undefined) return;
    const columns = this.descriptor().columns;
    const shownWith = (query: string, chosen: ListFilterValues): readonly Row[] =>
      sortRows(
        filterRows(applyFilters(this.rows(), this.filters(), chosen), columns, query),
        columns,
        this.sort(),
      );
    let shown = shownWith(this.query(), this.chosenFilters());
    if (!shown.includes(target)) {
      this.search('', false);
      this.setFilters({});
      shown = shownWith('', {});
    }
    this.pageIndex.set(Math.floor(shown.indexOf(target) / this.pageSize()));
  }

  private noteArrivals(rows: readonly Row[]): void {
    const ids = rows.map(this.descriptor().rowId);
    if (this.seen === null) {
      if (ids.length > 0) this.seen = new Set(ids);
      return;
    }
    const seen = this.seen;
    const fresh = ids.filter((id) => !seen.has(id));
    for (const id of fresh) seen.add(id);
    if (fresh.length > 0) this.arrived.set(new Set(fresh));
  }

  protected testIdOf(row: Row): string | null {
    return this.rowTestId()?.(row) ?? null;
  }

  protected trackRow = (_index: number, row: Row): string => this.descriptor().rowId(row);

  /** A width kept in 100 % pixels, as drawn at the device's text size. */
  protected drawn(width: number): number {
    return width * this.textFactor();
  }

  /** The width a column occupies: a live drag, then the chosen width, else the declared one widened to its values. */
  protected widthOf(column: ListColumn<Row>): number {
    const live = this.liveWidth();
    if (live?.id === column.id) return live.width;
    return this.wrapped().get(column.id) ?? this.columnWidth(column);
  }

  /**
   * The columns shown whose long values wrap, at what the card leaves them beside the others; a width a person chose
   * holds. Weighed after the fit, at their floors, so a long name takes another line before any column gives way.
   */
  private readonly wrapped = computed<ReadonlyMap<string, number>>(() => {
    const chosen = this.preferences().widths;
    const shown = this.shownColumns();
    const wraps = shown.filter(
      (column) => column.wraps === true && chosen[column.id] === undefined,
    );
    if (wraps.length === 0) return new Map();
    const others = shown
      .filter((column) => !wraps.includes(column))
      .reduce((sum, column) => sum + this.columnWidth(column), 0);
    return wrapWidths(
      new Map(wraps.map((column) => [column.id, this.columnWidth(column)])),
      others + this.selectWidth() + (this.hasRowControls() ? this.actionsWidth() : 0),
      this.cardWidth(),
    );
  });

  /**
   * A cell its column cuts gets its whole text as a title on hover or focus, so the five serials an ellipsis made alike can
   * be told apart. One listener for the table, not a tooltip per cell: a page holds hundreds of cells.
   */
  protected titleIfCut(event: Event): void {
    const cell = (event.target as Element | null)?.closest<HTMLElement>('td.mat-mdc-cell');
    if (!cell || cell.classList.contains('twes-row-actions')) return;
    if (cell.scrollWidth > cell.clientWidth) cell.title = typedText(cell.textContent ?? '');
    else cell.removeAttribute('title');
  }

  /** The chosen or declared width, then the fallback: what is saved, before any fitting. */
  private declaredWidth(column: ListColumn<Row>): number {
    return column.width ?? FALLBACK_WIDTH;
  }

  /** The declared width widened to the column's widest value, unless a person chose the width. */
  private columnWidth(column: ListColumn<Row>): number {
    const chosen = this.preferences().widths[column.id] !== undefined;
    return fittedWidth(this.declaredWidth(column), this.widest().get(column.id), chosen, MAX_WIDTH);
  }

  /**
   * Measures every column's header and the values its rows show; the columns not shown keep what they last measured.
   */
  private measureValues(box: HTMLElement): void {
    // A cell that wraps draws as wide as its column, not its value: its header alone floors the column.
    const cells = box.querySelectorAll<HTMLElement>(
      'tr.mat-mdc-header-row > th[data-column], tr.mat-mdc-row > td[data-column]:not([data-wraps])',
    );
    if (cells.length === 0) return;
    const range = this.document.createRange();
    const factor = this.textFactor();
    const measured = new Map<string, number>();
    for (const cell of cells) {
      const id = cell.dataset['column'];
      if (id === undefined) continue;
      measured.set(id, Math.max(measured.get(id) ?? 0, valueWidth(cell, range) / factor));
    }
    this.widest.set(new Map([...this.widest(), ...measured]));
  }

  protected onFilter(event: Event): void {
    this.search((event.target as HTMLInputElement).value, true);
  }

  protected clearFilter(): void {
    this.search('', false);
  }

  /** Picks one option of a filter; the empty value shows every row again. */
  protected readonly ANY_FACET = ANY_FACET;

  /** A facet as the Select offers it: « all » first with the total, then each option with its count. */
  protected facetOptions(facet: {
    filter: ListFilter<Row>;
    total: number | null;
    options: { option: ListFilterOption; count: number | null }[];
  }): SelectOption[] {
    const id = facet.filter.id;
    // A multiple Select clears itself with its own « Effacer tout »: an « all » entry would be one more value to hold.
    return [
      ...(facet.filter.multiple
        ? []
        : [
            {
              value: ANY_FACET,
              label: facet.filter.anyLabel ?? 'list.filter_any',
              count: facet.total,
              // Chosen, its count is the list's own total, and « Tous 0 » beside the value read as a contradiction.
              triggerCount: false,
              testId: `list-facet-${id}-all`,
            },
          ]),
      ...facet.options.map((entry) => ({
        value: entry.option.value,
        label: entry.option.label,
        ownWords: entry.option.ownWords,
        tone: entry.option.tone,
        capitalize: entry.option.capitalize,
        count: entry.count,
        testId: `list-facet-${id}-${entry.option.value}`,
      })),
    ];
  }

  protected onFacet(filterId: string, value: string): void {
    this.chosenFilters.update((chosen) => ({
      ...Object.fromEntries(Object.entries(chosen).filter(([id]) => id !== filterId)),
      ...(value === '' ? {} : { [filterId]: value }),
    }));
    this.pageIndex.set(0);
  }

  protected onFacetMany(filterId: string, values: readonly string[]): void {
    this.patch({ [filterId]: joinValues(values) });
  }

  /** Sets every filter at once: a view, an address, or none of them. */
  private setFilters(filters: ListFilterValues): void {
    this.chosenFilters.set(filters);
    this.filtersRound.update((round) => round + 1);
  }

  /** Sets or takes off the named keys of the query, from the panel or a chip, and goes back to the first page. */
  protected patch(change: Readonly<Record<string, string | null>>): void {
    this.chosenFilters.update((chosen) => patchFilters(chosen, change));
    this.pageIndex.set(0);
  }

  /** What a chip says for its value, as one string: a range reads « from … to … », a facet's option in the language shown. */
  protected chipValue(chip: FilterChip): string {
    if (chip.kind === 'range') return this.chipRange(chip);
    return chip.valueKey === undefined
      ? (chip.valueText ?? '')
      : this.translate.instant(chip.valueKey);
  }

  protected chipRange(chip: FilterChip): string {
    const from = chip.from ?? '';
    const to = chip.to ?? '';
    if (chip.rangeKind === 'amount') return this.chipAmounts(from, to);
    const shown = (value: string): string => this.format.day(value);
    if (from !== '' && to !== '')
      return this.translate.instant('list.chip_range', { from: shown(from), to: shown(to) });
    return from !== ''
      ? this.translate.instant('list.chip_from', { from: shown(from) })
      : this.translate.instant('list.chip_to', { to: shown(to) });
  }

  /** Sums read as sums, « au moins », « au plus », written as the screen writes amounts (audit 2026-10-06, B-4). */
  private chipAmounts(min: string, max: string): string {
    const shown = (value: string): string => this.format.amount(value.replace(',', '.'), null);
    if (min !== '' && max !== '')
      return this.translate.instant('list.chip_amounts', { min: shown(min), max: shown(max) });
    return min !== ''
      ? this.translate.instant('list.chip_min', { min: shown(min) })
      : this.translate.instant('list.chip_max', { max: shown(max) });
  }

  protected removeChip(chip: FilterChip): void {
    this.patch(chip.remove);
    // Its other end may hold a half-typed value, and the two are taken out together.
    if (chip.kind === 'range') this.filtersRound.update((round) => round + 1);
  }

  /** The filter the API refused, named by its label, when the list declares one sent as what it named. */
  protected readonly refusedNamed = computed(() => {
    const refused = this.refusedFilter();
    return typeof refused === 'object' ? refusedFilterOf(this.descriptor(), refused.asked) : null;
  });

  /** The way back from a filter refused: that one taken out, the search and the other filters kept. */
  protected clearRefused(refused: RefusedListFilter): void {
    this.patch(refused.clear);
  }

  protected clearAllFilters(): void {
    this.setFilters({});
    this.pageIndex.set(0);
  }

  /** Every row again, from a list whose search and filters matched nothing: the way back from « no match ». */
  protected clearSearchAndFilters(): void {
    this.search('', false);
    this.clearAllFilters();
  }

  protected onNamed(option: PickOption): void {
    this.pickNames.update((names) => ({
      ...names,
      [option.id]: pickText(option),
    }));
  }

  protected onViewName(event: Event): void {
    this.viewName.set((event.target as HTMLInputElement).value);
  }

  /** Saves the text filter, the filter options and the column layout under the typed name. */
  protected onSaveView(event: Event): void {
    event.preventDefault();
    if (typedText(this.viewName()) === '' || this.viewNameTooLong() !== null) return;
    const draft = {
      name: this.viewName(),
      query: this.query(),
      filters: this.chosenFilters(),
      layout: this.shownLayout(),
    };
    this.settings.set(this.viewsSetting(), saveView(this.views(), draft, newViewId()));
    this.viewName.set('');
  }

  protected applyView(view: ListView): void {
    this.search(view.query, false);
    this.setFilters({ ...view.filters });
    this.addressSort.set(null);
    this.settings.set(this.setting(), view.layout);
  }

  /** Never silent: the toast names the view and offers it back where it stood, so nothing asks first. */
  protected deleteView(id: string): void {
    const before = this.views();
    const at = before.findIndex((view) => view.id === id);
    this.settings.set(this.viewsSetting(), removeView(before, id));
    if (at < 0) return;
    const gone = before[at];
    this.feedback?.success(
      'list.view_deleted',
      { name: gone.name },
      {
        key: 'list.view_undo',
        run: () => {
          const now = this.views();
          if (now.some((view) => view.id === gone.id)) return;
          this.settings.set(this.viewsSetting(), [...now.slice(0, at), gone, ...now.slice(at)]);
        },
      },
    );
  }

  protected onSort(sort: Sort): void {
    this.addressSort.set(null);
    this.pageIndex.set(0);
    this.save({
      sort: sort.direction === '' ? null : { column: sort.active, direction: sort.direction },
    });
  }

  protected onPage(event: PageEvent): void {
    this.pageIndex.set(event.pageIndex);
    if (event.pageSize !== this.pageSize()) {
      this.addressSize.set(null);
      const choice = String(event.pageSize);
      if ((PAGE_SIZE_CHOICES as readonly string[]).includes(choice)) {
        this.settings.set(PRESENTATION.pageSize, choice as PageSizeChoice);
      }
    }
    this.pageSize.set(event.pageSize);
  }

  protected toggleColumn(id: string): void {
    const entries = this.chooser().map((entry) =>
      entry.column.id === id && entry.column.hideable !== false
        ? { ...entry, visible: !entry.visible }
        : entry,
    );
    this.saveLayout(
      entries.map((entry) => entry.column.id),
      entries,
    );
  }

  protected move(id: string, delta: -1 | 1): void {
    const ids = this.chooser().map((entry) => entry.column.id);
    const from = ids.indexOf(id);
    const to = from + delta;
    if (from < 0 || to < 0 || to >= ids.length) return;
    moveItemInArray(ids, from, to);
    this.saveLayout(ids, this.chooser());
  }

  protected drop(event: CdkDragDrop<unknown>): void {
    const ids = this.chooser().map((entry) => entry.column.id);
    moveItemInArray(ids, event.previousIndex, event.currentIndex);
    this.saveLayout(ids, this.chooser());
  }

  protected resetColumns(): void {
    this.settings.reset(this.setting());
    this.addressSort.set(null);
    this.pageIndex.set(0);
  }

  protected onResizeKey(event: KeyboardEvent, column: ListColumn<Row>): void {
    if (!isControlKeystroke(event)) return;
    // The handle sits at the column's end: the arrow towards the end of the line widens it, the left one in Arabic.
    const delta = arrowAlongLine(event.key, this.direction.value) * RESIZE_STEP;
    if (delta === 0) return;
    event.preventDefault();
    event.stopPropagation();
    // The column as it stands now, not as the header last drew it: a held key repeats faster than the redraw. From
    // the width drawn, which for a column that wraps is its share of the card, never the floor under it.
    const current = this.columns().find((each) => each.id === column.id) ?? column;
    this.saveWidth(column.id, this.widthOf(current) + delta);
  }

  protected startResize(event: PointerEvent, column: ListColumn<Row>): void {
    event.preventDefault();
    event.stopPropagation();
    this.stopResize?.();
    const startX = event.clientX;
    const startWidth = this.renderedWidth(column, event);
    const view = this.document.defaultView;
    if (!view) return;

    const move = (moved: PointerEvent) =>
      this.liveWidth.set({
        id: column.id,
        width: clampWidth(
          Math.round(
            startWidth +
              towardsEnd(moved.clientX - startX, this.direction.value) / this.textFactor(),
          ),
        ),
      });
    const up = () => {
      const live = this.liveWidth();
      this.stopResize?.();
      // What was drawn is saved as the column's width: a chosen width makes a free column a declared one.
      if (live) this.saveWidth(live.id, live.width);
    };
    view.addEventListener('pointermove', move);
    view.addEventListener('pointerup', up);
    this.stopResize = () => {
      view.removeEventListener('pointermove', move);
      view.removeEventListener('pointerup', up);
      this.liveWidth.set(null);
      this.stopResize = null;
    };
  }

  /**
   * Where a pointer drag starts: the header as drawn, which a full-width table may have stretched past its
   * declared width. The cell hosts MatSortHeader, so a template variable would name that, not the element.
   */
  private renderedWidth(column: ListColumn<Row>, event: Event): number {
    const header = (event.currentTarget as HTMLElement | null)?.closest('th');
    return (
      Math.round((header?.getBoundingClientRect().width ?? 0) / this.textFactor()) ||
      this.widthOf(column)
    );
  }

  private saveWidth(id: string, width: number): void {
    this.save({ widths: { ...this.preferences().widths, [id]: clampWidth(width) } });
  }

  /**
   * The chooser writes the whole layout, so a column hidden by default stays hidden once others are placed; a column it
   * does not draw yet (a custom field's, until its definitions are read) keeps what was saved of it.
   */
  private saveLayout(
    order: string[],
    entries: readonly { column: ListColumn<Row>; visible: boolean }[],
  ): void {
    this.save(
      keepingUndrawn(
        this.preferences(),
        this.descriptor().columns.map((column) => column.id),
        {
          order,
          hidden: entries.filter((entry) => !entry.visible).map((entry) => entry.column.id),
        },
      ),
    );
  }

  private save(patch: Partial<ListPreferences>): void {
    this.settings.set(this.setting(), { ...this.preferences(), ...patch });
  }
}
