// SPDX-License-Identifier: AGPL-3.0-or-later

import { DEFAULT_SHORTCUTS, parseShellShortcuts, type ShellKeys } from '../actions/shortcuts';
import { DATE_FORMATS, type DateFormat, NUMBER_FORMATS, type NumberStyle } from '../i18n/format';
import { DEFAULT_LANGUAGE, INTERFACE_LANGUAGES, type Language } from '../i18n/languages';
import { assertAccentColour } from '../theme/accent-theme';
import { DEFAULT_THEME_PRESET, type ThemePreset } from '../theme/neutral-ramp';
import type { ListFilterValues, ListPreferences, ListSort, ListView } from '../list/list-types';
import { NO_LIST_PREFERENCES } from '../list/list-types';
import { type SettingDefinition, UnregisteredSetting } from './settings-facade';
import { typedText } from '../form/typed-text';

export type Density = 'comfortable' | 'compact';
/** What a person chose: a scheme, or Automatique, which follows the device (docs/SPEC.md § 7, 2026-09-16 review). */
export type SchemePreference = 'auto' | 'light' | 'dark';
/** The interface languages, those whose screen texts ship: the catalogue's to say (`shared/i18n/languages.json`). */
export const SUPPORTED_LANGUAGES = INTERFACE_LANGUAGES;
export type { Language };
/** The sidebar on a wide screen: icons and labels, or icons alone with the labels as tooltips. */
export type SidebarState = 'expanded' | 'rail';
/**
 * What the stock plan writes on a rectangle. Declared here and not beside the plan because `shared/` imports no
 * feature: the registry owns the value a key may hold, exactly as it owns `SidebarState` and `SUPPORTED_LANGUAGES`.
 */
export const PLAN_LABEL_MODES = ['code', 'name', 'both'] as const;
export type PlanLabelMode = (typeof PLAN_LABEL_MODES)[number];
/** How the stock map shows a floor: the plan, or the volume, which is for looking only. */
export const STOCK_MAP_VIEWS = ['plan', 'volume'] as const;
export type StockMapView = (typeof STOCK_MAP_VIEWS)[number];
/** What a margin in percent is a share of: the price (a margin), or the cost (a markup). */
export const MARGIN_BASES = ['margin', 'markup'] as const;
export type MarginBasis = (typeof MARGIN_BASES)[number];
/** What an expense line coming or going keeps of the others: their nets, or their totals typed taxes included. */
export const EXPENSE_LINE_CHANGES = ['nets', 'totals'] as const;
export type ExpenseLineChange = (typeof EXPENSE_LINE_CHANGES)[number];
/** How a piece kept by serial number is received: the numbers in one column, or one field per piece. */
export const RECEIVE_SERIALS = ['column', 'fields'] as const;
export type ReceiveSerials = (typeof RECEIVE_SERIALS)[number];

/** The rows a list shows per page, the same for every list: `auto` is each list's own first size. */
export const PAGE_SIZE_CHOICES = ['auto', '10', '25', '50', '100', '200'] as const;
export type PageSizeChoice = (typeof PAGE_SIZE_CHOICES)[number];

/**
 * The accent used until someone chooses one; the platform → company → role → user chain
 * answers before it. A declared default, not a hardcoded look.
 */
export const DEFAULT_ACCENT = '#1f6feb';

export function defineSetting<T>(
  key: string,
  fallback: T,
  parse: (raw: unknown) => T | undefined,
): SettingDefinition<T> {
  return { key, fallback, parse };
}

const oneOf =
  <T extends string>(...allowed: T[]) =>
  (raw: unknown): T | undefined =>
    allowed.find((value) => value === raw);

function parseBool(raw: unknown): boolean | undefined {
  return typeof raw === 'boolean' ? raw : undefined;
}

/** A whole number of milliseconds within the range the API declares; anything else falls back to the default. */
function parseWholeWithin(min: number, max: number) {
  return (raw: unknown): number | undefined =>
    typeof raw === 'number' && Number.isInteger(raw) && raw >= min && raw <= max ? raw : undefined;
}

/** Section names, each `<menu>.<section>`; anything else in the list is dropped rather than failing the whole list. */
function parseSectionNames(raw: unknown): readonly string[] | undefined {
  if (!Array.isArray(raw)) return undefined;
  return raw.filter(
    (item): item is string => typeof item === 'string' && /^[a-z]+\.[a-z0-9-]+$/.test(item),
  );
}

function parseAccent(raw: unknown): string | undefined {
  if (typeof raw !== 'string') return undefined;
  try {
    assertAccentColour(raw);
    return raw.toLowerCase();
  } catch {
    // failure-kept: no colour at all: the accent falls back on its default.
    return undefined;
  }
}

/** Every application-wide presentation preference. A key missing here cannot be read or written. */
export const PRESENTATION = {
  accent: defineSetting('presentation.accent', DEFAULT_ACCENT, parseAccent),
  scheme: defineSetting<SchemePreference>(
    'presentation.scheme',
    'auto',
    oneOf('auto', 'light', 'dark'),
  ),
  /** How strongly the accent colours the grounds, the person's own (docs/SPEC.md § 7, D1 and D2). */
  themePreset: defineSetting<ThemePreset>(
    'presentation.theme-preset',
    DEFAULT_THEME_PRESET,
    oneOf('calme', 'vif'),
  ),
  density: defineSetting<Density>(
    'presentation.density',
    'comfortable',
    oneOf('comfortable', 'compact'),
  ),
  sidebar: defineSetting<SidebarState>(
    'presentation.sidebar',
    'expanded',
    oneOf('expanded', 'rail'),
  ),
  /**
   * The settings area keeps its own answer, so folding the menu beside the settings list does not fold it everywhere
   * else. It opens labelled, as the round-6 settings board draws it (docs/SPEC.md § 7, 2026-09-25 17:22).
   */
  settingsSidebar: defineSetting<SidebarState>(
    'presentation.sidebar-settings',
    'expanded',
    oneOf('expanded', 'rail'),
  ),
  /** The Paramètres list itself, labelled or its 80 px rail (docs/SPEC.md § 7, 2026-09-26 11:17, row 151). */
  settingsList: defineSetting<SidebarState>(
    'presentation.settings-list',
    'expanded',
    oneOf('expanded', 'rail'),
  ),
  /**
   * What the stock plan writes on a rectangle: its code, its name, or both. Registered here with the other
   * application-wide preferences although one screen reads it, exactly as `sidebar-settings` is — the registry is
   * the list of keys that may exist, not a list of screens.
   */
  planLabels: defineSetting<PlanLabelMode>(
    'presentation.plan-labels',
    'code',
    oneOf<PlanLabelMode>(...PLAN_LABEL_MODES),
  ),
  /**
   * Whether the stock map opens on the plan or the volume, kept for each person everywhere they sign in. The plan
   * until someone chooses: the volume is offered on every screen, a phone's included, and never imposed.
   */
  stockMapView: defineSetting<StockMapView>(
    'presentation.stock-map-view',
    'plan',
    oneOf<StockMapView>(...STOCK_MAP_VIEWS),
  ),
  /**
   * How many rows a list shows per page, one choice for every list and kept for each person: a list that does not
   * offer it shows its own first size. A shared address's `size` still wins, so a link opens as it was taken.
   */
  pageSize: defineSetting<PageSizeChoice>(
    'presentation.page-size',
    'auto',
    oneOf<PageSizeChoice>(...PAGE_SIZE_CHOICES),
  ),
  /**
   * What a margin in percent is said as, on every screen saying one (the products list, a price review, « À
   * surveiller », a price list's line, the price calculator's first basis): a share of the price until someone
   * chooses a share of the cost.
   */
  marginBasis: defineSetting<MarginBasis>(
    'presentation.margin-basis',
    'margin',
    oneOf<MarginBasis>(...MARGIN_BASES),
  ),
  /**
   * What an expense line added or removed keeps of the others typed taxes included: their nets, each total said again
   * as the stamp moves, until a person chooses their totals, whose nets are worked out again.
   */
  expenseLineChange: defineSetting<ExpenseLineChange>(
    'presentation.expense-line-change',
    'nets',
    oneOf<ExpenseLineChange>(...EXPENSE_LINE_CHANGES),
  ),
  /** How the serial numbers of a piece received are typed: one column, as a scanner writes them, until someone chooses. */
  receiveSerials: defineSetting<ReceiveSerials>(
    'presentation.receive-serials',
    'column',
    oneOf<ReceiveSerials>(...RECEIVE_SERIALS),
  ),
  language: defineSetting<Language>(
    'presentation.language',
    DEFAULT_LANGUAGE,
    oneOf(...SUPPORTED_LANGUAGES),
  ),
  /**
   * How days and figures are written (docs/SPEC.md § 7, 2026-09-25 12:45, row 130): the locale's until someone
   * chooses, person then role then company, as the API declares them.
   */
  dateFormat: defineSetting<DateFormat>('presentation.date-format', 'auto', oneOf(...DATE_FORMATS)),
  numberFormat: defineSetting<NumberStyle>(
    'presentation.number-format',
    'auto',
    oneOf(...NUMBER_FORMATS),
  ),
  /** The beep and the buzz a camera scan gives (docs/SPEC.md § 7, 2026-09-24 12:40 row 13): on until turned off. */
  scanFeedback: defineSetting<boolean>('presentation.scan-feedback', true, parseBool),
  /**
   * How long a code must have left the camera's view before it counts again, in milliseconds (docs/SPEC.md § 7,
   * 2026-09-24 12:40 row 13): the company's pace at the counter.
   */
  scanRecountMs: defineSetting<number>(
    'presentation.scan-recount-ms',
    700,
    parseWholeWithin(200, 5000),
  ),
  /** « Montrer ce qui arrive »: the vision's parts not built yet, marked; hidden until someone shows them. */
  showComing: defineSetting<boolean>('presentation.show-coming', false, parseBool),
  /** The menu sections each person folded (docs/SPEC.md § 7, 2026-09-26 12:05, row 152), as `<menu>.<section>`. */
  foldedSections: defineSetting<readonly string[]>(
    'presentation.folded-sections',
    [],
    parseSectionNames,
  ),
  /** The shell's single keys (docs/SPEC.md § 7, 2026-09-24 22:51, row 125), each person's own; C, N, E and / until then. */
  shortcuts: defineSetting<ShellKeys>(
    'presentation.shortcuts',
    DEFAULT_SHORTCUTS,
    parseShellShortcuts,
  ),
} as const;

const LIST_ID = /^[a-z][a-z0-9-]*$/;
const LIST_KEY = /^presentation\.list\.[a-z][a-z0-9-]*(\.views)?$/;

const isStrings = (raw: unknown): raw is string[] =>
  Array.isArray(raw) && raw.every((item) => typeof item === 'string');

function parseSort(raw: unknown): ListSort | null | undefined {
  if (raw === null) return null;
  if (typeof raw !== 'object') return undefined;
  const { column, direction } = raw as Record<string, unknown>;
  return typeof column === 'string' && (direction === 'asc' || direction === 'desc')
    ? { column, direction }
    : undefined;
}

function parseListPreferences(raw: unknown): ListPreferences | undefined {
  if (typeof raw !== 'object' || raw === null) return undefined;
  const { hidden, order, widths, sort } = raw as Record<string, unknown>;
  if (!isStrings(hidden) || !isStrings(order) || typeof widths !== 'object' || widths === null)
    return undefined;
  const widthEntries = Object.entries(widths);
  if (
    !widthEntries.every(
      ([, width]) => typeof width === 'number' && Number.isFinite(width) && width > 0,
    )
  ) {
    return undefined;
  }
  const parsedSort = parseSort(sort);
  if (parsedSort === undefined) return undefined;
  return {
    hidden,
    order,
    widths: Object.fromEntries(widthEntries) as Record<string, number>,
    sort: parsedSort,
  };
}

/** One list screen's column, width and sort choices, under `presentation.list.<listId>`. */
export function listPreferencesSetting(listId: string): SettingDefinition<ListPreferences> {
  if (!LIST_ID.test(listId)) throw new UnregisteredSetting(`presentation.list.${listId}`);
  return defineSetting(`presentation.list.${listId}`, NO_LIST_PREFERENCES, parseListPreferences);
}

function parseFilterValues(raw: unknown): ListFilterValues | undefined {
  if (typeof raw !== 'object' || raw === null || Array.isArray(raw)) return undefined;
  const entries = Object.entries(raw);
  return entries.every(([, value]) => typeof value === 'string')
    ? (Object.fromEntries(entries) as ListFilterValues)
    : undefined;
}

function parseView(raw: unknown): ListView | undefined {
  if (typeof raw !== 'object' || raw === null) return undefined;
  const { id, name, query, filters, layout } = raw as Record<string, unknown>;
  if (typeof id !== 'string' || id === '' || typeof name !== 'string' || typedText(name) === '')
    return undefined;
  if (typeof query !== 'string') return undefined;
  const parsedFilters = parseFilterValues(filters);
  const parsedLayout = parseListPreferences(layout);
  if (!parsedFilters || !parsedLayout) return undefined;
  return { id, name, query, filters: parsedFilters, layout: parsedLayout };
}

/** Stored views that no longer parse are dropped one by one, so a single bad entry does not cost the others. */
function parseViews(raw: unknown): ListView[] | undefined {
  if (!Array.isArray(raw)) return undefined;
  return raw.map(parseView).filter((view): view is ListView => view !== undefined);
}

/** One list screen's saved views, under `presentation.list.<listId>.views`. */
export function listViewsSetting(listId: string): SettingDefinition<ListView[]> {
  if (!LIST_ID.test(listId)) throw new UnregisteredSetting(`presentation.list.${listId}.views`);
  return defineSetting(`presentation.list.${listId}.views`, [], parseViews);
}

const PRESENTATION_KEYS = new Set<string>(
  Object.values(PRESENTATION).map((setting) => setting.key),
);

export function isRegisteredSetting(key: string): boolean {
  return PRESENTATION_KEYS.has(key) || LIST_KEY.test(key);
}
