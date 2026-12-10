// SPDX-License-Identifier: AGPL-3.0-or-later
import { PAGE_SIZE_CHOICES } from '../settings/settings-registry';

/** Every size a list offers, the same on every list: the choices of « Lignes par page », « Automatique » aside. */
export const LIST_PAGE_SIZES: readonly number[] = PAGE_SIZE_CHOICES.filter(
  (choice) => choice !== 'auto',
).map(Number);

/** The size a list opens at while the person keeps « Automatique », unless it says its own (`opensAt`). */
export const DEFAULT_OPENING_SIZE = 25;

/**
 * The most rows API Platform answers a page, its `pagination_maximum_items_per_page`: past it the API cuts the page
 * without a word, so a list it pages offers no larger size. `page-sizes.sh` holds the two equal.
 */
export const API_PAGE_MAX = 100;
