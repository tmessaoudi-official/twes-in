// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { Session } from '../shared/session/session';
import { provideQuietFeedback } from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { RecordDeletes } from '../shared/records/record-deletes';
import { VendorsFacade } from './vendors-facade';
import { VendorsPage } from './vendors-page';
import type { VendorRow } from './vendors-types';
import { exportEntry } from '../shared/testing/list-export';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      vendors: {
        title: 'Fournisseurs',
        add: 'Nouveau fournisseur',
        statuses: { active: 'Actif', inactive: 'Inactif' },
      },
    });
  }
}

const sotumag: VendorRow = {
  id: 'v1',
  version: 1,
  number: 'FRN-0001',
  name: 'Sotumag',
  legalName: null,
  identifiers: {},
  email: null,
  phone: null,
  website: null,
  address: { line1: null, line2: null, postalCode: null, city: 'Ben Arous', countryCode: 'TN' },
  iban: null,
  bic: null,
  paymentTermsDays: 30,
  notes: null,
  isActive: false,
  defaultExpenseCategoryId: null,
  mergedInto: null,
  toCheck: false,
  checkNote: null,
  nameDoubtful: false,
  checkReasons: [],
};

const sfax: VendorRow = { ...sotumag, id: 'v2', number: 'FRN-0002', name: 'Sotumag Sfax' };

describe('VendorsPage', () => {
  const facade = {
    vendors: signal<readonly VendorRow[]>([sotumag, sfax]).asReadonly(),
    total: signal(2).asReadonly(),
    busy: signal(false).asReadonly(),
    error: signal(null).asReadonly(),
    readFailed: signal(false).asReadonly(),
    readRefusedFilter: signal(false).asReadonly(),
    loadPage: vi.fn(),
    exportUrl: vi.fn(
      (companyId: string, _search: unknown, format: string) =>
        `/api/companies/${companyId}/exports/vendors.${format}`,
    ),
  };
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasPermission: vi.fn(),
  };
  const deletes = { offerMergeOf: vi.fn() };
  let fixture: ComponentFixture<VendorsPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(async () => {
    facade.loadPage.mockReset().mockResolvedValue(undefined);
    auth.hasPermission.mockReset().mockReturnValue(true);
    deletes.offerMergeOf.mockReset().mockResolvedValue(true);
    TestBed.configureTestingModule({
      imports: [VendorsPage],
      providers: [
        ...provideQuietFeedback(),
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: VendorsFacade, useValue: facade },
        { provide: AuthFacade, useValue: auth },
        { provide: RecordDeletes, useValue: deletes },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
    fixture = TestBed.createComponent(VendorsPage);
    await settle();
  });

  it('offers what the list shows as a CSV or an Excel file', () => {
    expect(exportEntry(fixture, 'vendors-export', 'csv')?.getAttribute('data-address')).toBe(
      '/api/companies/c1/exports/vendors.csv',
    );
    expect(exportEntry(fixture, 'vendors-export', 'xlsx')?.getAttribute('data-address')).toBe(
      '/api/companies/c1/exports/vendors.xlsx',
    );
  });

  it("lists the company's vendors with their city, terms and status in words", () => {
    expect(facade.loadPage).toHaveBeenCalledWith('c1', {
      page: 1,
      itemsPerPage: 25,
      q: '',
      isActive: null,
      toCheck: null,
      intervals: {},
      order: { key: 'number', direction: 'asc' },
    });
    const row = q('vendor-FRN-0001')?.textContent ?? '';
    expect(row).toContain('Sotumag');
    expect(row).toContain('Ben Arous');
    expect(row).toContain('30');
    expect(row).toContain('Inactif');
    expect(q('vendor-FRN-0001')?.querySelector('app-status-badge')?.getAttribute('data-tone')).toBe(
      'neutral',
    );
    expect(q('list-link-v1')?.getAttribute('href')).toBe('/vendors/v1');
  });

  it('reads the page shown again when vendors change elsewhere', async () => {
    facade.loadPage.mockClear();

    await announceSaved('vendor', 'v9');

    expect(facade.loadPage).toHaveBeenCalledWith('c1', expect.objectContaining({ page: 1 }));
  });

  it('names the key that opens a new vendor from here, as N does on this list', () => {
    expect(q('vendor-add')?.getAttribute('aria-keyshortcuts')).toBe('n');
    expect(q('vendor-add')?.querySelector('kbd')?.textContent).toBe('N');
  });

  it('offers a new vendor to a writer only', async () => {
    expect(q('vendor-add')?.getAttribute('href')).toBe('/vendors/new');

    auth.hasPermission.mockReturnValue(false);
    fixture = TestBed.createComponent(VendorsPage);
    await settle();

    expect(q('vendor-add')).toBeNull();
    expect(q('list-link-v1')).not.toBeNull();
  });

  const tick = async (id: string): Promise<void> => {
    (q(`list-select-row-${id}`)!.querySelector('input') as HTMLInputElement).click();
    await settle();
  };

  it('offers to merge once two vendors are ticked, the one merged away staying as an alias, and clears the ticks after', async () => {
    await tick('v2');
    expect(q('vendors-merge')).toBeNull();
    await tick('v1');

    q('vendors-merge')!.click();
    await settle();

    expect(deletes.offerMergeOf).toHaveBeenCalledWith('c1', 'vendor', ['v2', 'v1'], {
      settings: false,
      aliased: true,
    });
    expect(q('vendors-merge')).toBeNull();
  });

  it('offers no ticks to whoever may remove vendors but not change them, since only a writer takes a merge back', async () => {
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'vendor.write');
    fixture = TestBed.createComponent(VendorsPage);
    await settle();

    expect(q('list-link-v1')).not.toBeNull();
    expect(q('list-select-row-v1')).toBeNull();
  });

  it('lets nobody but a person who may change vendors tick them', async () => {
    auth.hasPermission.mockReturnValue(false);
    fixture = TestBed.createComponent(VendorsPage);
    await settle();

    expect(q('list-select-row-v1')).toBeNull();
  });
});
