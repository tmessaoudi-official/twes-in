// SPDX-License-Identifier: AGPL-3.0-or-later

import type { HomePanel } from '../shell/home-manifest';
import type { NavEntry } from '../shell/nav-manifest';
import type { PageTab } from '../shared/ui/page-tabs';

/** The key the API's module registry knows the inventory module by. */
export const INVENTORY_MODULE = 'inventory';

/** The inventory module's navigation, shown while the working company has the module on (docs/SPEC.md § 3 Modules). */
export const INVENTORY_NAV: readonly NavEntry[] = [
  {
    key: 'stock',
    labelKey: 'nav.stock',
    icon: 'warehouse',
    route: '/stock',
    section: 'manage',
    permission: 'stock.read',
    module: INVENTORY_MODULE,
  },
];

/**
 * What the module shows on the home: what the stock is worth to a reader of costs, and for every reader of the stock
 * the lines below zero and the lots past their day.
 */
export const INVENTORY_HOME: readonly HomePanel[] = [
  {
    key: 'stock',
    titleKey: 'nav.stock',
    permission: 'stock.read',
    module: INVENTORY_MODULE,
    span: 'half',
    load: () => import('./home/stock-home').then((feature) => feature.StockHome),
  },
];

/**
 * The stock screens as tabs: what is on hand, how it moved, and where it is kept. Counting writes the stock and the
 * valuation reads costs, so those two are shown only to whoever may.
 */
export const INVENTORY_TABS: readonly PageTab[] = [
  { labelKey: 'nav.stock', route: '/stock', testId: 'stock-tab' },
  { labelKey: 'nav.stock_movements', route: '/stock/movements', testId: 'stock-movements-tab' },
  {
    labelKey: 'nav.stock_count',
    route: '/stock/count',
    testId: 'stock-count-tab',
    permission: 'stock.write',
  },
  { labelKey: 'nav.stock_locations', route: '/stock/locations', testId: 'stock-locations-tab' },
  {
    labelKey: 'nav.stock_valuation',
    route: '/stock/valuation',
    testId: 'stock-valuation-tab',
    permission: 'product.cost.read',
  },
  { labelKey: 'nav.stock_plan', route: '/stock/plan', testId: 'stock-plan-tab' },
];
