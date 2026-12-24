// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter, Router } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { Session } from '../session/session';
import { BrowserStorageSettings } from '../settings/browser-storage-settings';
import { PageMemoryStorage, SETTINGS_STORAGE, SettingsFacade } from '../settings/settings-facade';
import {
  listPreferencesSetting,
  listViewsSetting,
  PRESENTATION,
} from '../settings/settings-registry';
import { provideQuietFeedback } from '../testing/feedback';
import { DataList } from './data-list';
import type { EmptyState, ListDescriptor, ListQuery, ListSort, ListView } from './list-types';
import { NO_LIST_PREFERENCES } from './list-types';

interface Customer {
  id: string;
  name: string;
  city: string;
}

const rowsNamed = (count: number): Customer[] =>
  Array.from({ length: count }, (_, index) => ({
    id: String(index + 1),
    name: `Customer ${index + 1}`,
    city: 'Sfax',
  }));

const descriptor: ListDescriptor<Customer> = {
  id: 'customers',
  rowId: (row) => row.id,
  opensAt: 10,
  defaultSort: { column: 'name', direction: 'asc' },
  columns: [
    {
      id: 'name',
      label: 'c.name',
      value: (row) => row.name,
      sortable: true,
      filterable: true,
      hideable: false,
    },
    { id: 'city', label: 'c.city', value: (row) => row.city, sortable: true },
  ],
  filters: [
    {
      id: 'status',
      label: 'c.status',
      value: () => 'active',
      options: [
        { value: 'active', label: 'c.active' },
        { value: 'archived', label: 'c.archived' },
      ],
    },
  ],
};

const view = (sort: ListSort | null): ListView => ({
  id: 'v1',
  name: 'Mine',
  query: '',
  filters: {},
  layout: { ...NO_LIST_PREFERENCES, sort },
});

/** A screen whose API pages the list, at an address of its own: it answers what each case gives it. */
@Component({
  imports: [DataList],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <app-data-list
      [descriptor]="descriptor"
      [rows]="rows()"
      [total]="total()"
      [loading]="false"
      [failed]="false"
      (queryChange)="queries.push($event)"
      testId="customers-table"
      [rowTestId]="rowTestId"
      [empty]="none"
      emptyTestId="customers-empty"
    />
  `,
})
class CustomersScreen {
  readonly descriptor = descriptor;
  readonly none: EmptyState = { icon: 'group', title: 'c.none' };
  readonly rows = signal<Customer[]>(rowsNamed(10));
  readonly total = signal(200);
  readonly queries: ListQuery[] = [];
  readonly rowTestId = (row: Customer) => `customer-${row.id}`;
}

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({});
  }
}

describe('a paged list and its address', () => {
  let harness: RouterTestingHarness;
  let screen: CustomersScreen;

  const q = (testId: string): HTMLElement | null =>
    document.body.querySelector(`[data-testid="${testId}"]`);
  const last = (): ListQuery => screen.queries.at(-1)!;
  const address = (): string => TestBed.inject(Router).url;
  const settings = (): SettingsFacade => TestBed.inject(SettingsFacade);

  async function settle(): Promise<void> {
    harness.detectChanges();
    await harness.fixture.whenStable();
    harness.detectChanges();
  }

  async function open(url: string, before: () => void = () => undefined): Promise<void> {
    TestBed.configureTestingModule({
      providers: [
        provideTranslateService({
          lang: 'en',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        provideRouter([{ path: 'customers', component: CustomersScreen }]),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        { provide: Session, useValue: { me: () => ({ user: { id: 'u1' } }) } },
        ...provideQuietFeedback(),
      ],
    });
    before();
    harness = await RouterTestingHarness.create();
    screen = await harness.navigateByUrl(url, CustomersScreen);
    await settle();
  }

  async function press(testId: string): Promise<void> {
    q(testId)!.click();
    await settle();
  }

  async function goTo(url: string): Promise<void> {
    await harness.navigateByUrl(url, CustomersScreen);
    await settle();
  }

  // The first render on a fresh worker costs several cases' time: it is paid here, under the hook's own limit.
  beforeAll(async () => {
    await open('/customers');
    TestBed.resetTestingModule();
  });

  afterEach(() => {
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  describe('past its last page', () => {
    it('steps back to the last page once the rows of the one shown are gone', async () => {
      await open('/customers?page=3');
      expect(last().pageIndex).toBe(2);

      screen.rows.set([]);
      screen.total.set(20);
      await settle();

      expect(last().pageIndex).toBe(1);
      expect(address()).toBe('/customers?page=2');
      // Its rows are on their way: neither « there are none » nor « nothing matches ».
      expect(q('customers-empty')).toBeNull();
      expect(q('list-no-match')).toBeNull();
      expect(q('list-loading')).not.toBeNull();
    });

    it('says the list is empty once it holds nothing at all', async () => {
      await open('/customers?page=3');

      screen.rows.set([]);
      screen.total.set(0);
      await settle();

      expect(q('customers-empty')).not.toBeNull();
    });
  });

  describe('a sort the address named', () => {
    it('gives way to the sort of a view a person applies', async () => {
      await open('/customers?sort=city', () =>
        settings().set(listViewsSetting('customers'), [
          view({ column: 'name', direction: 'desc' }),
        ]),
      );
      expect(last().sort).toEqual({ column: 'city', direction: 'asc' });

      await press('list-views');
      expect(q('list-view-apply-v1')!.getAttribute('aria-pressed')).toBe('false');
      await press('list-view-apply-v1');

      expect(last().sort).toEqual({ column: 'name', direction: 'desc' });
      expect(address()).toBe('/customers?sort=-name');
      expect(q('list-view-apply-v1')!.getAttribute('aria-pressed')).toBe('true');
    });

    it('gives way to the declared one when the columns are reset', async () => {
      await open('/customers?sort=city');

      await press('list-columns');
      await press('list-columns-reset');

      expect(last().sort).toEqual({ column: 'name', direction: 'asc' });
      expect(address()).toBe('/customers');
    });

    it('is the one a view saved now keeps, and the one a view is compared with', async () => {
      await open('/customers?sort=city', () =>
        settings().set(listPreferencesSetting('customers'), {
          ...NO_LIST_PREFERENCES,
          sort: { column: 'name', direction: 'desc' },
        }),
      );

      await press('list-views');
      const name = q('list-view-name') as HTMLInputElement;
      name.value = 'By city';
      name.dispatchEvent(new Event('input'));
      await settle();
      await press('list-view-save');

      const [saved] = settings().value(listViewsSetting('customers'))();
      expect(saved.layout.sort).toEqual({ column: 'city', direction: 'asc' });
      expect(q(`list-view-apply-${saved.id}`)!.getAttribute('aria-pressed')).toBe('true');
    });

    it('is the same view when it is the declared one and the view names none', async () => {
      await open('/customers?sort=name', () =>
        settings().set(listViewsSetting('customers'), [view(null)]),
      );

      await press('list-views');

      expect(q('list-view-apply-v1')!.getAttribute('aria-pressed')).toBe('true');
    });
  });

  describe('a page size the address named', () => {
    it('stays when the size a person chose for every list is read after the list opened', async () => {
      await open('/customers?size=100&page=2');

      settings().set(PRESENTATION.pageSize, '50');
      await settle();

      expect(last()).toMatchObject({ pageIndex: 1, pageSize: 100 });
      expect(address()).toBe('/customers?size=100&page=2');
    });

    it('gives way to the size a person picks on the list', async () => {
      await open('/customers?size=100');

      harness.fixture.debugElement
        .query((element) => element.attributes['data-testid'] === 'list-paginator')
        .triggerEventHandler('page', { pageIndex: 0, pageSize: 25, length: 200 });
      await settle();
      expect(last().pageSize).toBe(25);

      settings().set(PRESENTATION.pageSize, '50');
      await settle();
      expect(last().pageSize).toBe(50);
    });
  });

  describe('while it is open', () => {
    it('follows an address that asks something else of it', async () => {
      await open('/customers?status=archived&page=2&sort=city');

      await goTo('/customers?q=6191234567890');

      expect(last()).toEqual({
        query: '6191234567890',
        filters: {},
        sort: { column: 'name', direction: 'asc' },
        pageIndex: 0,
        pageSize: 10,
      });
      expect((q('list-filter') as HTMLInputElement).value).toBe('6191234567890');
      expect(address()).toBe('/customers?q=6191234567890');
    });

    it('lets go of its filters when its own menu entry is pressed again, and takes back those an address names', async () => {
      await open('/customers?status=archived');

      await goTo('/customers');
      expect(last().filters).toEqual({});
      expect(q('list-chip-status:archived')).toBeNull();

      await goTo('/customers?status=archived');
      expect(last().filters).toEqual({ status: 'archived' });
    });

    it('keeps what is being typed, and asks nothing again, when the address changes for the page alone', async () => {
      await open('/customers?status=archived');
      const asked = screen.queries.length;
      const field = q('list-filter') as HTMLInputElement;
      field.value = 'sfa';
      field.dispatchEvent(new Event('input'));
      harness.detectChanges();

      await harness.navigateByUrl('/customers?status=archived&open=7', CustomersScreen);
      harness.detectChanges();

      expect(field.value).toBe('sfa');
      expect(screen.queries).toHaveLength(asked);
    });

    it('follows again an address it had written itself, once another was followed', async () => {
      await open('/customers');
      await press('list-header-city');
      expect(address()).toBe('/customers?sort=city');

      await goTo('/customers?q=b&sort=-name');
      expect(last()).toMatchObject({ query: 'b', sort: { column: 'name', direction: 'desc' } });

      await goTo('/customers?sort=city');
      expect(last()).toMatchObject({ query: '', sort: { column: 'city', direction: 'asc' } });
    });
  });
});
