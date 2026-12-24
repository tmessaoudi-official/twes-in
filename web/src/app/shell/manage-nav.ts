// SPDX-License-Identifier: AGPL-3.0-or-later

import type { NavEntry } from './nav-manifest';

/*
 * Apart from the settings' entries, which only the settings' own routes read: what the first page's routes import is
 * loaded by every visit.
 */

/**
 * What the sidebar lists after the modules: « À surveiller » (docs/SPEC.md § 7, 2026-09-24 12:10), last of Gérer, for
 * whoever may read the company, each condition on it gated by its own module and permission.
 */
export const MANAGE_NAV: readonly NavEntry[] = [
  {
    key: 'watch',
    labelKey: 'nav.watch',
    icon: 'visibility',
    route: '/watch',
    section: 'manage',
    permission: 'company.read',
  },
];
