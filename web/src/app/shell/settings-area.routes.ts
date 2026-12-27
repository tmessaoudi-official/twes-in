// SPDX-License-Identifier: AGPL-3.0-or-later

import type { Routes } from '@angular/router';
import { guardUnsaved } from '../shared/form/unsaved-changes';
import { textsOpened, textsPart } from '../shared/i18n/texts-part';
import { permissionGuard } from './permission-guard';
import { SETTINGS_NAV } from './settings-nav';
import { ACTIVITY_TEXTS } from '../activity/activity-texts';
import { COMPANY_CLOSING_TEXTS } from '../company/closing/company-closing-texts';
import { COMPANY_SETUP_TEXTS } from '../company/setup/company-setup-texts';
import { MEMBERS_TEXTS } from '../company/members-texts';
import { ROLES_TEXTS } from '../company/roles-texts';
import { CHECK_TEXTS } from '../shared/check/check-texts';
import { RECORDS_TEXTS } from '../shared/records/records-texts';
import { SETTINGS_TEXTS } from '../shared/settings/settings-texts';
import { SUPPORT_ACCESS_TEXTS } from '../support-access/support-access-texts';

/**
 * The pages of the company settings, fetched with the first one opened rather than with the first page, which every
 * visit loads. Guarded as one list, as the shell's own pages are: the shell's guard does not reach pages it has not read.
 */
export const SETTINGS_AREA_ROUTES: Routes = guardUnsaved([
  {
    // The list of settings on its own, which the gear opens on a phone.
    path: 'company',
    title: 'shell.settings',
    pathMatch: 'full',
    loadComponent: () => import('./settings-index').then((m) => m.SettingsIndex),
  },
  {
    path: 'members',
    title: 'nav.members',
    canActivate: [permissionGuard(SETTINGS_NAV, '/members'), textsOpened(MEMBERS_TEXTS)],
    loadComponent: () => import('../company/members-page').then((m) => m.MembersPage),
  },
  {
    // A settings entry not built yet opens beside the settings list (docs/SPEC.md § 7, 2026-09-25 17:22).
    path: 'company/coming/:key',
    title: 'titles.coming',
    loadComponent: () => import('./pages/coming-page').then((m) => m.ComingPage),
  },
  {
    path: 'company/roles',
    title: 'nav.roles',
    canActivate: [
      permissionGuard(SETTINGS_NAV, '/company/roles'),
      textsOpened(ROLES_TEXTS),
      textsOpened(SETTINGS_TEXTS),
    ],
    loadComponent: () => import('../company/roles-page').then((m) => m.RolesPage),
  },
  {
    path: 'company/activity',
    title: 'nav.activity',
    canActivate: [permissionGuard(SETTINGS_NAV, '/company/activity'), textsOpened(ACTIVITY_TEXTS)],
    loadComponent: () => import('../activity/activity-page').then((m) => m.ActivityPage),
  },
  {
    path: 'fiscal/taxes',
    title: 'nav.taxes',
    ...textsPart('fiscal', permissionGuard(SETTINGS_NAV, '/fiscal/taxes')),
    loadComponent: () => import('../fiscal/fiscal-taxes-page').then((m) => m.FiscalTaxesPage),
  },
  {
    path: 'fiscal/units',
    title: 'nav.units',
    ...textsPart('fiscal', permissionGuard(SETTINGS_NAV, '/fiscal/units')),
    loadComponent: () => import('../fiscal/fiscal-units-page').then((m) => m.FiscalUnitsPage),
  },
  {
    path: 'settings',
    title: 'nav.settings',
    canActivate: [permissionGuard(SETTINGS_NAV, '/settings'), textsOpened(SETTINGS_TEXTS)],
    loadComponent: () => import('../settings/settings-page').then((m) => m.SettingsPage),
  },
  {
    path: 'company/profile',
    title: 'nav.company_profile',
    // route-open: « Fermer l'entreprise » sits on this page, and the owner of a company its subscription made
    // read-only, which narrows company.settings away, must still reach it to close the company.
    canActivate: [textsOpened(CHECK_TEXTS), textsOpened(COMPANY_CLOSING_TEXTS)],
    loadComponent: () =>
      import('../company/company-profile-page').then((m) => m.CompanyProfilePage),
  },
  {
    path: 'company/security',
    title: 'nav.company_security',
    canActivate: [permissionGuard(SETTINGS_NAV, '/company/security')],
    loadComponent: () =>
      import('../company/company-security-page').then((m) => m.CompanySecurityPage),
  },
  {
    path: 'company/support-access',
    title: 'nav.support_access',
    canActivate: [
      permissionGuard(SETTINGS_NAV, '/company/support-access'),
      textsOpened(SUPPORT_ACCESS_TEXTS),
    ],
    loadComponent: () =>
      import('../support-access/support-access-page').then((m) => m.SupportAccessPage),
  },
  {
    path: 'company/recently-deleted',
    title: 'nav.recently_deleted',
    canActivate: [
      permissionGuard(SETTINGS_NAV, '/company/recently-deleted'),
      textsOpened(RECORDS_TEXTS),
    ],
    loadComponent: () =>
      import('../recently-deleted/recently-deleted-page').then((m) => m.RecentlyDeletedPage),
  },
  {
    path: 'company/data-erasure',
    title: 'nav.data_erasure',
    // Only the banner's words stay with the language's file: the banner shows on every page.
    ...textsPart('data-erasure', permissionGuard(SETTINGS_NAV, '/company/data-erasure')),
    loadComponent: () => import('../data-erasure/data-erasure-page').then((m) => m.DataErasurePage),
  },
  {
    path: 'company/closing',
    title: 'nav.closing',
    canActivate: [
      permissionGuard(SETTINGS_NAV, '/company/closing'),
      textsOpened(COMPANY_CLOSING_TEXTS),
    ],
    loadComponent: () => import('../company/closing/closing-page').then((m) => m.ClosingPage),
  },
  {
    path: 'company/establishments',
    title: 'nav.establishments',
    canActivate: [
      permissionGuard(SETTINGS_NAV, '/company/establishments'),
      textsOpened(COMPANY_SETUP_TEXTS),
      textsOpened(CHECK_TEXTS),
      textsOpened(SETTINGS_TEXTS),
    ],
    loadComponent: () => import('../company/establishments-page').then((m) => m.EstablishmentsPage),
  },
  {
    path: 'company/numbering',
    title: 'nav.numbering',
    canActivate: [
      permissionGuard(SETTINGS_NAV, '/company/numbering'),
      textsOpened(COMPANY_SETUP_TEXTS),
    ],
    loadComponent: () => import('../company/numbering-page').then((m) => m.NumberingPage),
  },
  {
    path: 'company/documents',
    title: 'nav.document_templates',
    canActivate: [permissionGuard(SETTINGS_NAV, '/company/documents'), textsOpened(SETTINGS_TEXTS)],
    loadComponent: () =>
      import('../company/document-design-page').then((m) => m.DocumentDesignPage),
  },
  {
    path: 'company/custom-fields',
    title: 'nav.custom_fields',
    canActivate: [
      permissionGuard(SETTINGS_NAV, '/company/custom-fields'),
      textsOpened(COMPANY_SETUP_TEXTS),
    ],
    loadComponent: () => import('../company/custom-fields-page').then((m) => m.CustomFieldsPage),
  },
  {
    path: 'company/modules',
    title: 'nav.modules',
    canActivate: [
      permissionGuard(SETTINGS_NAV, '/company/modules'),
      textsOpened(COMPANY_SETUP_TEXTS),
    ],
    loadComponent: () => import('../company/modules-page').then((m) => m.ModulesPage),
  },
  {
    // The application's texts as the company words them, over the installation's.
    path: 'company/texts',
    title: 'nav.texts',
    ...textsPart('texts', permissionGuard(SETTINGS_NAV, '/company/texts')),
    loadComponent: () => import('../texts/texts-page').then((m) => m.TextsPage),
  },
  {
    // Reachable whatever the subscription says: a locked company reaches nothing else, and this is the
    // way out of it (docs/SPEC.md § 7, 2026-09-17).
    path: 'company/subscription',
    title: 'nav.subscription',
    ...textsPart('licensing', permissionGuard(SETTINGS_NAV, '/company/subscription')),
    loadComponent: () => import('../licensing/subscription-page').then((m) => m.SubscriptionPage),
  },
]);
