// SPDX-License-Identifier: AGPL-3.0-or-later

import { CUSTOMERS_COMMANDS } from '../customers/customers-nav';
import { DELIVERY_NOTES_COMMANDS } from '../delivery-notes/delivery-notes-nav';
import { EXPENSES_COMMANDS } from '../expenses/expenses-nav';
import { INVOICES_COMMANDS } from '../invoices/invoices-nav';
import { PRODUCTS_COMMANDS } from '../products/products-nav';
import { QUOTES_COMMANDS } from '../quotes/quotes-nav';
import { VENDORS_COMMANDS } from '../vendors/vendors-nav';
import { PURCHASES_COMMANDS } from '../purchases/purchases-nav';
import type { ScreenAction } from '../shared/actions/screen-action';
import type { Gated, NavEntry } from './nav-manifest';
import type { IconName } from '../shared/icons/icons';
import type { Tour } from '../shared/tour/tour';

/**
 * Where a command sits in the palette: what the screen on view can do, then what it creates, then where it goes, then
 * the guides and what the application itself does. The screen's own actions come first because they are the half that
 * changes — everything below is on every page.
 */
export type CommandGroup = 'screen' | 'create' | 'goto' | 'guide' | 'app';
export const COMMAND_GROUPS: readonly CommandGroup[] = ['screen', 'create', 'goto', 'guide', 'app'];

/**
 * One line of the command palette (Ctrl K). A module declares its own beside its navigation, gated like a navigation
 * entry, and the shell adds a "go to" command for every entry the user may see (docs/SPEC.md § 7, 2026-09-16).
 */
interface CommandBase extends Gated {
  readonly key: string;
  readonly labelKey: string;
  readonly labelParams?: Record<string, string>;
  /** A Material Symbols ligature. */
  readonly icon: IconName;
  readonly group: CommandGroup;
}

/** A command that takes the person somewhere. */
export interface NavigateCommand extends CommandBase {
  readonly group: 'create' | 'goto';
  readonly route: string;
  /** A planned module's (row 150): marked « Bientôt », it opens the « En construction » page and creates nothing. */
  readonly coming?: true;
}

/**
 * A command that runs what the screen on view declared. It carries the declaration itself rather than a copy of
 * its label and a callback, so the palette cannot offer an action the toolbar would refuse.
 */
export interface ScreenCommand extends CommandBase {
  readonly group: 'screen';
  readonly action: ScreenAction;
}

/** A command that starts a guided tour, gated as its module declared it. */
export interface GuideCommand extends CommandBase {
  readonly group: 'guide';
  readonly tour: Tour;
}

/**
 * A command the application answers wherever the person is, such as installing it: run straight from the key or
 * click that chose it, which a browser's own dialog requires.
 */
export interface AppCommand extends CommandBase {
  readonly group: 'app';
  readonly run: () => void;
}

export type Command = NavigateCommand | ScreenCommand | GuideCommand | AppCommand;

/**
 * Every gate an entry declares, to carry onto the command made of it: one left behind offers a person a page that then
 * refuses them.
 */
function gatesOf({ permission, module, role, devOnly }: Gated): Gated {
  return {
    ...(permission === undefined ? {} : { permission }),
    ...(module === undefined ? {} : { module }),
    ...(role === undefined ? {} : { role }),
    ...(devOnly === undefined ? {} : { devOnly }),
  };
}

/** The tours as palette lines, after everything else: « Guide : … », which typing « guide » finds. */
export function guideCommands(tours: readonly Tour[]): readonly GuideCommand[] {
  return tours.map((tour) => ({
    key: `guide-${tour.key}`,
    labelKey: tour.commandKey,
    icon: 'help',
    group: 'guide' as const,
    tour,
    ...gatesOf(tour),
  }));
}

/**
 * The screen's declaration as palette lines. What it cannot run *for now* is left out rather than shown refused:
 * the palette is a way to search for an action, and a line that answers nothing when chosen reads as a broken one.
 */
export function screenCommands(actions: readonly ScreenAction[]): readonly ScreenCommand[] {
  return actions
    .filter((action) => action.disabled !== true)
    .map((action) => ({
      key: `screen-${action.id}`,
      labelKey: action.label,
      icon: action.icon ?? 'bolt',
      group: 'screen' as const,
      action,
      ...(action.labelParams === undefined ? {} : { labelParams: action.labelParams }),
    }));
}

/** Every module's commands, each declared by its module's web feature. */
export const MODULE_COMMANDS: readonly NavigateCommand[] = [
  ...INVOICES_COMMANDS,
  ...QUOTES_COMMANDS,
  ...CUSTOMERS_COMMANDS,
  ...PRODUCTS_COMMANDS,
  ...DELIVERY_NOTES_COMMANDS,
  ...VENDORS_COMMANDS,
  ...PURCHASES_COMMANDS,
  ...EXPENSES_COMMANDS,
];

export function navCommands(entries: readonly NavEntry[]): readonly NavigateCommand[] {
  return entries.map((entry) => ({
    key: `goto-${entry.key}`,
    labelKey: entry.labelKey,
    icon: entry.icon,
    route: entry.route,
    group: 'goto' as const,
    ...gatesOf(entry),
  }));
}

/** Lower case without accents: "Dépenses" and "DEPENSES" are the same word to someone typing fast. */
function fold(text: string): string {
  return text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
}

/**
 * The commands whose label holds every typed word, in any order, creations before destinations and otherwise in
 * the order given.
 */
export function matchCommands(
  commands: readonly Command[],
  label: (command: Command) => string,
  query: string,
): readonly Command[] {
  const words = fold(query).split(/\s+/).filter(Boolean);
  const matching = commands.filter((command) => {
    const text = fold(label(command));
    return words.every((word) => text.includes(word));
  });
  return COMMAND_GROUPS.flatMap((group) => matching.filter((command) => command.group === group));
}
