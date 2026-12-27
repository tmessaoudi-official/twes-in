// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ActionGroup } from '../actions/record-action';
import type { ActionConfirm, ScreenAction } from '../actions/screen-action';
import type { IconName } from '../icons/icons';
import type { StatusTone } from '../theme/accent-theme';
import type { ExplainNone } from '../unoffered/unoffered-products';

export type SortDirection = 'asc' | 'desc';

export type CellValue = string | number | null;

/**
 * One column of a list screen, as configuration: a screen declares its columns, an installation may append
 * custom ones (withCustomColumns), and each person hides, reorders and resizes them (ListPreferences).
 */
export interface ListColumn<Row> {
  id: string;
  /** A translation key for declared columns; custom columns carry their configured label, as `ownWords`. */
  label: string;
  /** The label is a name somebody gave, said as it is and never looked up (`Words`). */
  ownWords?: boolean;
  value: (row: Row) => CellValue;
  /**
   * How the list writes a value stored for the machine, where no cell template does: a day or a moment as the reader
   * reads days, a figure with their decimal mark. The stored value is still what sorts.
   */
  written?: 'day' | 'decimal';
  /**
   * Whether this row has anything in the column, for a card, which names each field it shows: without it, a field
   * drawn by a cell template is always shown and a plain one is left out when its value is empty.
   */
  shown?: (row: Row) => boolean;
  sortable?: boolean;
  filterable?: boolean;
  /** False keeps the column on screen whatever a person hid; defaults to true. */
  hideable?: boolean;
  /** Hidden until a person places it. */
  defaultHidden?: boolean;
  /**
   * How long the column stays where the card is too narrow for every column whole: the lowest go first, and the
   * chooser names them hidden for width. `high` for what the list exists for (a quantity, an amount due), `low` for
   * what a person seldom reads across rows; `normal` when not given.
   */
  priority?: 'high' | 'normal' | 'low';
  width?: number;
  /**
   * A long value takes further lines rather than send a column away: for a name a person typed, never a code. The column
   * keeps at least its width, takes what the card leaves beside the others, and is never widened by its values.
   */
  wraps?: boolean;
  align?: 'start' | 'end';
}

/**
 * What a row's own controls do (docs/SPEC.md § 7, 2026-09-19 23:16, design review finding 1). A list declares its
 * actions once; the trailing column shows the frequent ones as buttons and folds the rest into a "⋮" menu, and
 * row 45 gives the same declaration to the toolbar, the palette, the shortcuts and the "?" sheet.
 *
 * `rare` is what sends an action into the menu: an action used on most visits is a button, one used occasionally is
 * not worth the width it costs every row. Anything destructive is `rare` whatever its frequency, because a button
 * sitting under the pointer is the wrong place for it.
 */
export interface RowAction<Row> {
  id: string;
  /** A translation key; the label names the action, and is the accessible name of its icon button. */
  label: string;
  /** The key a row chooses for itself, where the declaration's label depends on the record: a draft's PDF is a preview. */
  labelOf?: (row: Row) => string;
  /**
   * What the label interpolates, for a label that names its row. A screen reader reads a list of icon buttons one
   * after another, so "Delete Zone 1" tells somebody which row they are on where eleven identical "Delete" do not.
   */
  labelParams?: (row: Row) => Record<string, string>;
  icon: IconName;
  /** Where it goes, for an action that is a navigation; a `routerLink` array. */
  link?: (row: Row) => unknown[];
  /** What the link carries in the address beside its path — the movements of THIS product, not of every product. */
  linkQuery?: (row: Row) => Record<string, string>;
  /** What it does, for an action that is not. Exactly one of `link` and `run` is given. */
  run?: (row: Row) => void;
  /** Folded into the "⋮" menu rather than shown as a button, for every row or as the row says. Destructive actions are always rare. */
  rare?: boolean | ((row: Row) => boolean);
  /** The row's next step: drawn with its word where the row is wide enough, and first of the row's buttons. */
  next?: (row: Row) => boolean;
  /** Where « ⋮ » lists it; the groups follow `ACTION_GROUPS`. */
  group?: ActionGroup;
  /** A file the browser opens in its own tab, the row's PDF. Exactly one of `link`, `href` and `run` is given. */
  href?: (row: Row) => string;
  /** Drawn as destructive, and never a visible button. */
  destructive?: boolean;
  /** Taken back from its toast, so it asks nothing: « ⋮ » says it is annulable, as the record bar does. */
  undoable?: boolean;
  /** Hidden for a row it cannot apply to — a paid invoice has nothing to pay. */
  shown?: (row: Row) => boolean;
  /**
   * Offered but refused for now: a save in flight, a row another person is changing. Distinct from `shown` on
   * purpose — a control that disappears while something is saving is a control a person cannot learn.
   */
  disabled?: (row: Row) => boolean;
  /**
   * What to ask before it runs, or nothing to run it straight away — the same field `ScreenAction` carries, so a
   * row's own delete follows the one rule the toolbar, the keyboard and the palette follow (row 45, row 106). A
   * function of the row, so the question can NAME it: a list of eleven identical "Supprimer ?" says nothing about
   * which one is about to go.
   */
  confirm?: (row: Row) => ActionConfirm;
}

/**
 * What a list says in place of rows when there is nothing at all yet, not when a search or a filter matches nothing,
 * which the list says itself with a way back to every row. An empty list is the first thing a new company sees: it
 * names what will be here and offers the step that puts the first one there.
 */
export interface EmptyState {
  /** Drawn large and hidden from screen readers: the title says what the list holds. */
  icon: IconName;
  /** A translation key: what the list will hold, said as « none yet ». */
  title: string;
  /** A translation key: one sentence saying how the first one arrives. */
  sentence?: string;
  /**
   * The list's own create action, the same address or the same method its page's button runs, so the empty list and
   * the page never create two ways. Absent, or `shown: false`, where the person may not create.
   */
  action?: Pick<ScreenAction, 'id' | 'label' | 'icon' | 'link' | 'run' | 'shown'>;
}

export interface ListDescriptor<Row> {
  /** Also the preference key: `presentation.list.<id>`. */
  id: string;
  columns: ListColumn<Row>[];
  rowId: (row: Row) => string;
  /**
   * The size it opens at while the person keeps « Automatique », 25 when absent: every list offers the same sizes,
   * `LIST_PAGE_SIZES`, and opens at the one the person chose for every list.
   */
  opensAt?: number;
  /**
   * The most rows its API answers a page, where that is not API Platform's `API_PAGE_MAX`; a list the browser pages has
   * no cap. Sizes past it are not offered, and a person who chose more is told under the pages.
   */
  pageMax?: number;
  defaultSort?: ListSort;
  /** Choices shown beside the text filter, each narrowing the rows to one value. */
  filters?: ListFilter<Row>[];
  /**
   * What opens the record, as a `routerLink` array. The column named by `linkColumn` becomes a real link — so a
   * middle click, a copied address and a screen reader's link list all work, which an `(click)` handler on the row
   * gives none of. Selecting text and the row's own controls never open it (design review finding 1). Null for a row
   * whose page its reader may not open: its name is written, and links nowhere.
   */
  link?: (row: Row) => unknown[] | null;
  /**
   * What the record's link carries in the address, merged into the list's own (its page, search and filters), or null
   * for a plain address: a list whose record opens as a sheet over it links to itself with the record named
   * (docs/SPEC.md § 7, 2026-09-26).
   */
  linkQuery?: (row: Row) => Record<string, string> | null;
  /** Which column carries the link; the first column that cannot be hidden when not given. */
  linkColumn?: string;
  /**
   * What a phone's card leads with, by column id, for a list whose link column is a code: a card headed « FA-0412 »
   * says less than one headed with the customer it was made for. Row 1 is this name, the status at its end; the code
   * and its day follow in `cardSubtitle`. A list naming none keeps the card that lists every column.
   */
  cardTitle?: string;
  /** The parts of the card's second row, said in turn with « · » between: the number, then its day. */
  cardSubtitle?: readonly string[];
  /** The amount at the second row's end, never cut: the first of these columns the row has anything in. */
  cardAmount?: readonly string[];
  /** The status drawn at the end of the card's first row, through the column's own cell. */
  cardStatus?: string;
  /** The row's own actions; the trailing column renders them. */
  actions?: RowAction<Row>[];
  /** Whether a person may select rows, the page at most; the screen holds what is selected as ids. */
  selection?: ListSelection<Row>;
  /** Intervals of days or amounts, offered in the « Filtres » panel beside the pickers. */
  ranges?: ListRangeFilter[];
  /** Records picked by searching, offered in the « Filtres » panel. */
  picks?: ListPickFilter[];
}

/** How a list that selects rows says what is selected. */
export interface ListSelection<Row> {
  /**
   * A translation key taking `count`, the record's own noun inside it: a selection of invoices and one of products
   * agree differently in French (« 2 factures sélectionnées », « 2 produits sélectionnés »), and none can be « (s) ».
   */
  countKey: string;
  /**
   * What a row's box is named, where the column that names the row can be empty: a draft has no number yet. Without
   * it the box reads « Sélectionner » and that column's value.
   */
  labelOf?: (row: Row) => { key: string; params: Record<string, string> } | null;
}

/** A record a list may be narrowed by, as its picker offers it; its code is empty where such records carry none. */
export interface ListPickRecord {
  id: string;
  code: string;
  name: string;
}

/** What a list asks a screen for, to let a person pick records by searching and to name the ones an address holds. */
export type ListPickSource = {
  /** The few records matching these words. */
  search: (words: string) => Promise<readonly ListPickRecord[] | null>;
  /** Why `search` found nothing, where the screen can tell (a product filter, `UnofferedProducts`). */
  explainNone?: ExplainNone;
} & (
  | {
      /** Exactly these records, whether or not they are still offered by `search`; null where no answer came. */
      byIds: (ids: readonly string[]) => Promise<readonly ListPickRecord[] | null>;
      held?: undefined;
    }
  | {
      /**
       * Every record, which the page keeps itself (`heldPicks`), read as the list is drawn: an address opened before
       * they are read names its own once they are, and a name changed since follows.
       */
      held: () => readonly ListPickRecord[];
      byIds?: undefined;
    }
);

export interface ListFilterOption {
  value: string;
  /** A translation key for declared options; custom options carry their configured label, as `ownWords`. */
  label: string;
  /** The label is a name somebody gave, said as it is and never looked up (`Words`). */
  ownWords?: boolean;
  /** The status tone an option's dot is drawn in, for a filter over a lifecycle. */
  tone?: StatusTone;
  /** Raises the translated label's first letter, for a word translated lowercase to sit inside sentences. */
  capitalize?: boolean;
}

/**
 * One faceted filter of a list screen: the rows whose value equals the option a person picked, or, for a row holding
 * several (what a product lacks), one of whose values does.
 */
export interface ListFilter<Row> {
  id: string;
  label: string;
  value: (row: Row) => string | readonly string[] | null;
  options: ListFilterOption[];
  /**
   * Whether several options can be chosen at once (docs/SPEC.md § 7, 2026-10-06): the rows holding ANY of them are
   * listed, and different filters narrow together. The chosen options are a comma list in the one string a query keeps.
   */
  multiple?: boolean;
  /**
   * The words for « all » where the label's gender asks for others than `list.filter_any` (« Tous »): « Famille » and
   * « Active » read « Toutes ». A translation key.
   */
  anyLabel?: string;
  /**
   * The API's query parameters this filter is sent as, where they are not its id (`taxRegime` for `regime`): a read the
   * API refuses for a filter names the parameter as the API reads it, and the list names the filter set from it.
   */
  asked?: readonly string[];
}

/**
 * An interval a list can be narrowed to, as the two ends a person types: days (`from`, `to`) or amounts (`min`, `max`),
 * each end inclusive and either one open. A list the API pages sends the ends as they are (`issueDate[from]`).
 */
export interface ListRangeFilter {
  id: string;
  /** A translation key. */
  label: string;
  kind: 'day' | 'amount';
  /** As a facet's `asked`: the API's parameters the interval is sent as, where they are not its id. */
  asked?: readonly string[];
}

/**
 * Records a list can be narrowed to, picked by searching (a customer, a vendor): the chosen ids are a comma list in the
 * query. Where to search is the screen's, handed to the list as a `ListPickSource` under this id.
 */
export interface ListPickFilter {
  id: string;
  /** A translation key. */
  label: string;
  /** As a facet's `asked`: the API's parameters the picked records are sent as, where they are not its id. */
  asked?: readonly string[];
}

/**
 * How many rows each option of a filter would list, for a list the API pages: counted by the API under the list's
 * other choices, since the page holds only a part of the rows. Keyed by filter id, then by option value; an option
 * left out shows no count.
 */
export type ListFacetCounts = Readonly<
  Record<string, { readonly total: number; readonly options: Readonly<Record<string, number>> }>
>;

/** The option chosen per filter id; a filter with no entry shows every row. */
export type ListFilterValues = Record<string, string>;

export interface ListSort {
  column: string;
  direction: SortDirection;
}

/**
 * What one person chose for one list screen: columns they hid, the order they dragged them into, widths they set
 * and the sort they last used. Presentation only (docs/SPEC.md § 3 Settings); kept per user and per list.
 */
export interface ListPreferences {
  hidden: string[];
  order: string[];
  widths: Record<string, number>;
  sort: ListSort | null;
}

export const NO_LIST_PREFERENCES: ListPreferences = {
  hidden: [],
  order: [],
  widths: {},
  sort: null,
};

/**
 * A named snapshot of how one person looks at one list screen: the text filter, the chosen filter options and
 * the column layout with its sort. Kept per user and per list, under `presentation.list.<id>.views`.
 */
export interface ListView {
  id: string;
  name: string;
  query: string;
  filters: ListFilterValues;
  layout: ListPreferences;
}

export type ListViewDraft = Omit<ListView, 'id'>;

/**
 * What a list shown one page at a time by the API asks for (docs/SPEC.md § 7, lists at scale): the text filter, the
 * chosen filter options, the sort and the page. A screen turns it into its API's query.
 */
export interface ListQuery {
  query: string;
  filters: ListFilterValues;
  sort: ListSort | null;
  /** Numbered from 0, as the paginator counts. */
  pageIndex: number;
  pageSize: number;
}

/** One page of a list and how many rows the whole list holds. */
export interface ListPage<Row> {
  rows: Row[];
  total: number;
}

/** Whether a row's action waits in « ⋮ » for this row. */
export function rareOn<Row>(action: RowAction<Row>, row: Row): boolean {
  return (
    action.destructive === true ||
    (typeof action.rare === 'function' ? action.rare(row) : action.rare === true)
  );
}

/** The translation key a row's action is named by, for this row. */
export function labelOn<Row>(action: RowAction<Row>, row: Row): string {
  return action.labelOf?.(row) ?? action.label;
}
