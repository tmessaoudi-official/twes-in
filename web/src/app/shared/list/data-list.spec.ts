// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { ActivatedRoute, convertToParamMap, provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import type { RefusedFilter } from '../errors/filter-refused';
import type { ReadFailure } from '../errors/unknown-refusal';
import { Session } from '../session/session';
import { provideQuietFeedback, RecordedFeedback } from '../testing/feedback';
import { Feedback } from '../feedback/feedback';
import { BrowserStorageSettings } from '../settings/browser-storage-settings';
import { PageMemoryStorage, SETTINGS_STORAGE, SettingsFacade } from '../settings/settings-facade';
import {
  listPreferencesSetting,
  listViewsSetting,
  PRESENTATION,
} from '../settings/settings-registry';
import { DataList, DataListCell, DataListSelection } from './data-list';
import { TextFactor, WINDOW_CLASS, type WindowClass } from '../ui/window-class';
import type {
  ListDescriptor,
  ListFacetCounts,
  ListPreferences,
  ListQuery,
  ListView,
} from './list-types';
import { NO_LIST_PREFERENCES } from './list-types';
import type { EmptyState } from './list-types';

const NO_CUSTOMERS: EmptyState = { icon: 'group', title: 'c.none' };

interface Customer {
  id: string;
  name: string;
  city: string;
  balance: number;
  status: 'active' | 'archived';
}

const all: Customer[] = Array.from({ length: 30 }, (_, index) => ({
  id: String(index + 1),
  name: `Customer ${String(index + 1).padStart(2, '0')}`,
  city: index % 3 === 0 ? 'Sfax' : 'Paris',
  balance: index * 10,
  status: index % 2 === 0 ? 'active' : 'archived',
}));

const descriptor: ListDescriptor<Customer> = {
  id: 'customers',
  rowId: (row) => row.id,
  opensAt: 10,
  columns: [
    {
      id: 'name',
      label: 'c.name',
      value: (row) => row.name,
      sortable: true,
      filterable: true,
      hideable: false,
    },
    { id: 'city', label: 'c.city', value: (row) => row.city, sortable: true, filterable: true },
    {
      id: 'balance',
      label: 'c.balance',
      value: (row) => row.balance,
      sortable: true,
      align: 'end',
      width: 120,
    },
    { id: 'status', label: 'c.status', value: (row) => row.status },
  ],
  filters: [
    {
      id: 'status',
      label: 'c.status',
      value: (row) => row.status,
      options: [
        { value: 'active', label: 'c.active' },
        { value: 'archived', label: 'c.archived' },
      ],
    },
  ],
};

@Component({
  imports: [DataList, DataListCell],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <app-data-list
      [descriptor]="descriptor()"
      [rows]="rows()"
      [loading]="loading()"
      [failed]="failed()"
      [failure]="failure()"
      (retry)="retries.push(1)"
      testId="customers-table"
      [rowTestId]="rowTestId"
      [empty]="empty()"
      emptyTestId="customers-empty"
    >
      <ng-template appDataListCell="status" let-row>
        <b data-testid="status-cell">{{ row.status === 'active' ? 'ACTIVE' : 'ARCHIVED' }}</b>
      </ng-template>
    </app-data-list>
  `,
})
class Host {
  readonly descriptor = signal<ListDescriptor<Customer>>(descriptor);
  readonly added: string[] = [];
  readonly empty = signal<EmptyState | null>({
    icon: 'group',
    title: 'c.none',
    sentence: 'c.none_sentence',
    action: { id: 'add', label: 'c.add', icon: 'add', run: () => this.added.push('add') },
  });
  readonly rows = signal<Customer[]>(all);
  readonly loading = signal(false);
  readonly failed = signal(false);
  readonly failure = signal<ReadFailure | null>(null);
  readonly retries: number[] = [];
  readonly rowTestId = (row: Customer) => `customer-${row.id}`;
}

/** A screen whose API pages the list: it hands over one page and the total, and reads what the list asks for. */
@Component({
  imports: [DataList],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <app-data-list
      [descriptor]="descriptor"
      [rows]="rows()"
      [total]="total()"
      [facetCounts]="facetCounts()"
      [loading]="false"
      [failed]="failed()"
      [refusedFilter]="refusedFilter()"
      (queryChange)="queries.push($event)"
      testId="customers-table"
      [rowTestId]="rowTestId"
      [empty]="emptyState"
      emptyTestId="customers-empty"
    />
  `,
})
class ServerHost {
  readonly descriptor = descriptor;
  readonly emptyState = NO_CUSTOMERS;
  readonly rows = signal<Customer[]>([...all].reverse().slice(0, 10));
  readonly total = signal(30);
  readonly facetCounts = signal<ListFacetCounts | null>(null);
  readonly failed = signal(false);
  readonly refusedFilter = signal<boolean | RefusedFilter>(false);
  readonly queries: ListQuery[] = [];
  readonly rowTestId = (row: Customer) => `customer-${row.id}`;
}

const ran: string[] = [];

/** A list declaring what finding 1 asks for: the row a real link, and its actions declared once. */
const declared: ListDescriptor<Customer> = {
  ...descriptor,
  link: (row) => ['/customers', row.id],
  actions: [
    {
      id: 'call',
      label: 'c.call',
      icon: 'chat',
      run: (row) => ran.push(`call:${row.id}`),
      disabled: (row) => row.id === '3',
    },
    {
      id: 'invoice',
      label: 'c.invoice',
      icon: 'receipt_long',
      link: () => ['/invoices/new'],
      linkQuery: (row) => ({ customerId: row.id }),
    },
    {
      id: 'export',
      label: 'c.export',
      icon: 'download',
      rare: true,
      run: (row) => ran.push(`export:${row.id}`),
    },
    {
      id: 'archive',
      label: 'c.archive',
      icon: 'delete',
      destructive: true,
      run: (row) => ran.push(`archive:${row.id}`),
      shown: (row) => row.status === 'active',
      // A function of the row, so the question can name it: "Archiver Customer 01 ?" rather than a list of
      // eleven identical questions.
      confirm: (row) => ({
        kind: 'definitif',
        title: 'c.archive_title',
        message: 'c.archive_message',
        messageParams: { name: row.name },
        confirmLabel: 'c.archive_confirm',
        keepLabel: 'c.keep',
      }),
    },
    {
      id: 'forget',
      label: 'c.forget',
      icon: 'delete',
      destructive: true,
      // Taken back from its toast, so it asks nothing.
      undoable: true,
      run: (row) => ran.push(`forget:${row.id}`),
    },
  ],
};

@Component({
  imports: [DataList, DataListCell],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <app-data-list
      [descriptor]="descriptor()"
      [rows]="rows()"
      testId="customers-table"
      [rowTestId]="rowTestId"
      [activeRowId]="active()"
      [loading]="false"
      [failed]="false"
      [empty]="emptyState"
      emptyTestId="customers-empty"
    >
      <ng-template appDataListCell="name" let-row>
        {{ row.name }}<b data-testid="name-extra">!</b>
      </ng-template>
    </app-data-list>
  `,
})
class DeclaredHost {
  readonly emptyState = NO_CUSTOMERS;
  readonly descriptor = signal<ListDescriptor<Customer>>(declared);
  readonly rows = signal<Customer[]>(all.slice(0, 3));
  readonly rowTestId = (row: Customer) => `customer-${row.id}`;
  readonly active = signal<string | null>(null);
}

/** A list whose rows can be selected, the selection held by the screen as ids. */
@Component({
  imports: [DataList, DataListSelection],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <app-data-list
      [descriptor]="descriptor"
      [rows]="rows()"
      [loading]="loading()"
      [failed]="false"
      [(selected)]="selected"
      testId="customers-table"
      [rowTestId]="rowTestId"
      [empty]="emptyState"
      emptyTestId="customers-empty"
    >
      <ng-template appDataListSelection>
        <button type="button" data-testid="host-bulk">Act on {{ selected().length }}</button>
      </ng-template>
    </app-data-list>
  `,
})
class SelectHost {
  readonly emptyState = NO_CUSTOMERS;
  readonly descriptor: ListDescriptor<Customer> = {
    ...declared,
    selection: { countKey: 'c.selected' },
  };
  readonly rows = signal<Customer[]>(all);
  readonly loading = signal(false);
  readonly selected = signal<readonly string[]>([]);
  readonly rowTestId = (row: Customer) => `customer-${row.id}`;
}

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      c: {
        name: 'Name',
        city: 'City',
        balance: 'Balance',
        status: 'Status',
        call: 'Call',
        invoice: 'Invoice',
        export: 'Export',
        archive: 'Archive',
        none: 'No customers.',
        none_sentence: 'Your customers show here once the first one is added.',
        add: 'New customer',
        active: 'Active',
        archived: 'Archived',
        any_status: 'Every status',
        archive_title: 'Archive?',
        archive_message: 'Archive {{name}}?',
        archive_confirm: 'Archive',
        keep: 'Keep',
        selected: '{{count}} selected',
      },
      list: {
        filter: 'Filter',
        filter_clear: 'Clear',
        columns: 'Columns',
        columns_reset: 'Reset columns',
        move_column: 'Move {{column}}',
        resize_column: 'Resize {{column}}',
        hidden_for_width: 'hidden: not enough room',
        no_match: 'Nothing matches {{query}}',
        no_match_filters: 'Nothing matches these filters',
        filter_any: 'All',
        views: 'Views',
        views_none: 'No saved views',
        view_name: 'View name',
        view_save: 'Save view',
        view_apply: 'Apply {{name}}',
        view_delete: 'Delete {{name}}',
        actions: 'Actions',
        more_actions: 'More actions',
        new_row: '{{count}} new row',
        new_rows: '{{count}} new rows',
        select_row: 'Select {{name}}',
        select_page: 'Select this page',
        select_mode: 'Select',
        selection_clear: 'Clear selection',
        loading: 'Loading…',
        failed: 'The list could not be loaded.',
        filter_refused: 'A filter in this page’s address is no longer valid.',
        filter_refused_named: 'The filter “{{name}}” in this page’s address is no longer valid.',
        filter_refused_clear: 'Clear this filter',
        filters_clear_all: 'Clear all',
        nothing_yet: 'Nothing here yet.',
        page_size_capped: 'This list shows at most {{max}} rows a page.',
        paginator: {
          items_per_page: 'Rows a page',
          next: 'Next page',
          previous: 'Previous page',
          first: 'First page',
          last: 'Last page',
          range: '{{start}} to {{end}}, {{total}} in all',
          empty: 'none of {{total}}',
        },
      },
    });
  }
}

describe('DataList', () => {
  let storage: PageMemoryStorage;
  let fixture: ComponentFixture<Host>;

  const q = (testId: string): HTMLElement | null =>
    document.body.querySelector(`[data-testid="${testId}"]`) as HTMLElement | null;
  const all$ = (selector: string): HTMLElement[] =>
    Array.from(fixture.nativeElement.querySelectorAll(selector)) as HTMLElement[];
  const headers = () =>
    all$('[data-testid^="list-header-"]').map((cell) =>
      cell.getAttribute('data-testid')!.replace('list-header-', ''),
    );
  const rowIds = () =>
    all$('[data-testid^="customer-"]').map((row) =>
      row.getAttribute('data-testid')!.replace('customer-', ''),
    );
  const preferences = (): ListPreferences =>
    TestBed.inject(SettingsFacade).value(listPreferencesSetting('customers'))();

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  const views = (): ListView[] =>
    TestBed.inject(SettingsFacade).value(listViewsSetting('customers'))();

  async function type(testId: string, value: string): Promise<void> {
    const field = q(testId) as HTMLInputElement;
    field.value = value;
    field.dispatchEvent(new Event('input'));
    await settle();
  }

  /** Opens a facet's Select and takes one of its options, as a person does. */
  async function chooseFacet(
    value: string,
    settleFn: () => Promise<void> = settle,
    filter = 'status',
  ): Promise<void> {
    q(`list-facet-${filter}`)!.click();
    await settleFn();
    q(`list-facet-${filter}-${value}`)!.click();
    await settleFn();
  }

  /** What a facet's Select reads as: its trigger, then each option as « label count ». */
  async function facetReads(filter = 'status'): Promise<{ trigger: string; options: string[] }> {
    const trigger = q(`list-facet-${filter}`)!;
    const words = (el: Element, selectors: string[]) =>
      selectors
        .map((selector) => el.querySelector(selector)?.textContent?.trim() ?? '')
        .filter((part) => part !== '')
        .join(' ');
    trigger.click();
    await settle();
    const options = Array.from(document.body.querySelectorAll('[role="option"]')).map((option) =>
      words(option, ['[data-option-label]', '[data-option-count] [data-count]']),
    );
    const reads = {
      trigger: words(trigger, ['.twes-value', '[data-trigger-count] [data-count]']),
      options,
    };
    trigger.click();
    await settle();
    return reads;
  }

  /** How much larger the text is than at 100 %: 1.25 at the largest text size. */
  let textFactor = 1;

  async function mount(
    saved?: ListPreferences,
    savedViews?: ListView[],
    initialRows: Customer[] = all,
    queryParams: Record<string, string> = {},
    pageSize?: string,
  ): Promise<void> {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [Host],
      providers: [
        provideTranslateService({
          lang: 'en',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        provideRouter([]),
        {
          provide: ActivatedRoute,
          useValue: {
            queryParamMap: of(convertToParamMap(queryParams)),
            snapshot: { queryParamMap: convertToParamMap(queryParams) },
          },
        },
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: storage },
        { provide: Session, useValue: { me: () => ({ user: { id: 'u1' } }) } },
        // jsdom's window is 1,024 px wide: the rail class, as the real factor reads it.
        {
          provide: TextFactor,
          useValue: { factor: signal(textFactor), windowClass: signal<WindowClass>('medium') },
        },
        ...provideQuietFeedback(),
      ],
    });
    if (saved) TestBed.inject(SettingsFacade).set(listPreferencesSetting('customers'), saved);
    if (savedViews) TestBed.inject(SettingsFacade).set(listViewsSetting('customers'), savedViews);
    if (pageSize) TestBed.inject(SettingsFacade).set(PRESENTATION.pageSize, pageSize);
    fixture = TestBed.createComponent(Host);
    fixture.componentInstance.rows.set(initialRows);
    await settle();
  }

  // The page's first render on a fresh worker costs several cases' time, and under a loaded machine it outran the first
  // case's five seconds: it is paid here, once, under the hook's own limit.
  beforeAll(async () => {
    storage = new PageMemoryStorage();
    await mount();
    fixture.destroy();
    TestBed.resetTestingModule();
  });

  beforeEach(async () => {
    storage = new PageMemoryStorage();
    await mount();
  });

  afterEach(() => {
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  it('shows the visible columns and the first page of rows, with the test ids the screen asked for', () => {
    expect(q('customers-table')).not.toBeNull();
    expect(headers()).toEqual(['name', 'city', 'balance', 'status']);
    expect(rowIds()).toEqual(['1', '2', '3', '4', '5', '6', '7', '8', '9', '10']);
    // Each cell names its column, so a reader finds a value by what it is rather than where it stands.
    const cells = Array.from(
      (fixture.nativeElement as HTMLElement).querySelectorAll(
        'tbody tr:first-child td[data-column]',
      ),
    ).map((cell) => cell.getAttribute('data-column'));
    expect(cells).toEqual(['name', 'city', 'balance', 'status']);
  });

  it('renders a cell through the template the screen gave, and gives a list without actions no trailing column', () => {
    expect(q('customer-1')?.querySelector('[data-testid="status-cell"]')?.textContent?.trim()).toBe(
      'ACTIVE',
    );
    expect(q('customer-1')?.querySelector('.twes-row-actions')).toBeNull();
  });

  it('narrows the rows as a person types a filter, and says when nothing matches', async () => {
    const filter = q('list-filter') as HTMLInputElement;

    filter.value = 'sfax';
    filter.dispatchEvent(new Event('input'));
    await settle();
    expect(rowIds()).toEqual(['1', '4', '7', '10', '13', '16', '19', '22', '25', '28']);

    filter.value = 'nowhere';
    filter.dispatchEvent(new Event('input'));
    await settle();
    expect(rowIds()).toEqual([]);
    expect(q('list-no-match')?.textContent).toContain('nowhere');
    expect(q('customers-empty')).toBeNull();
  });

  it("shows the empty state when there are no rows at all: its icon, title, sentence and the list's own create action", async () => {
    fixture.componentInstance.rows.set([]);
    await settle();

    expect(q('customers-empty')?.textContent?.trim()).toBe('No customers.');
    expect(q('list-empty-sentence')?.textContent?.trim()).toBe(
      'Your customers show here once the first one is added.',
    );
    expect(q('list-empty-icon')?.textContent?.trim()).toBe('group');
    expect(q('list-empty-icon')?.getAttribute('aria-hidden')).toBe('true');
    expect(q('list-no-match')).toBeNull();
    expect(q('list-no-match-clear')).toBeNull();

    const action = q('list-empty-action');
    expect(action?.textContent?.trim()).toContain('New customer');
    // Material's tonal button, not a bare element: `matButton` is an attribute, and a wrong one would draw unstyled.
    expect(action?.classList).toContain('mat-tonal-button');
    action!.click();
    expect(fixture.componentInstance.added).toEqual(['add']);
  });

  it("draws an empty state's action as a link when the list's own create action is an address", async () => {
    fixture.componentInstance.empty.set({
      icon: 'group',
      title: 'c.none',
      action: { id: 'add', label: 'c.add', link: ['/customers', 'new'] },
    });
    fixture.componentInstance.rows.set([]);
    await settle();

    const action = q('list-empty-action');
    expect(action?.tagName).toBe('A');
    expect(action?.getAttribute('href')).toBe('/customers/new');
    expect(action?.classList).toContain('mat-tonal-button');
    expect(q('list-empty-sentence')).toBeNull();
  });

  it('offers no action on an empty state whose screen offers none, or hides it while the action is not shown', async () => {
    fixture.componentInstance.empty.set({ icon: 'group', title: 'c.none' });
    fixture.componentInstance.rows.set([]);
    await settle();
    expect(q('customers-empty')?.textContent?.trim()).toBe('No customers.');
    expect(q('list-empty-action')).toBeNull();

    fixture.componentInstance.empty.set({
      icon: 'group',
      title: 'c.none',
      action: { id: 'add', label: 'c.add', run: () => undefined, shown: false },
    });
    await settle();
    expect(q('list-empty-action')).toBeNull();
  });

  it('says something even when the screen declared no empty state, never a blank list', async () => {
    fixture.componentInstance.empty.set(null);
    fixture.componentInstance.rows.set([]);
    await settle();

    expect(q('customers-empty')?.textContent?.trim()).toBe('Nothing here yet.');
  });

  it('says that nothing matches, not that the list is empty, and offers to clear the search and the filters', async () => {
    await chooseFacet('archived');
    await type('list-filter', 'nowhere');
    expect(rowIds()).toEqual([]);
    expect(q('list-no-match')?.textContent).toContain('nowhere');
    expect(q('customers-empty')).toBeNull();
    expect(q('list-empty-action')).toBeNull();

    const clear = q('list-no-match-clear');
    expect(clear?.textContent?.trim()).toBe('Clear all');
    expect(clear?.classList).toContain('mat-tonal-button');
    clear!.click();
    await settle();

    expect((q('list-filter') as HTMLInputElement).value).toBe('');
    expect(rowIds()).toEqual(['1', '2', '3', '4', '5', '6', '7', '8', '9', '10']);
    expect(q('list-no-match')).toBeNull();
  });

  it('says the list is loading, never that it is empty, until its first answer', async () => {
    fixture.componentInstance.rows.set([]);
    fixture.componentInstance.loading.set(true);
    await settle();

    expect(q('list-loading')?.textContent?.trim()).toBe('Loading…');
    expect(q('customers-empty')).toBeNull();

    fixture.componentInstance.loading.set(false);
    await settle();

    expect(q('list-loading')).toBeNull();
    expect(q('customers-empty')?.textContent?.trim()).toBe('No customers.');
  });

  it('says a list holds nothing yet in the status region it had while it held rows', async () => {
    const status = q('list-status');
    expect(status?.textContent?.trim()).toBe('');

    fixture.componentInstance.rows.set([]);
    await settle();

    expect(q('list-status')).toBe(status);
    expect(status?.textContent?.trim()).toBe(q('customers-empty')?.textContent?.trim());
  });

  it('says the list could not be loaded, never that it is empty, when the read failed', async () => {
    fixture.componentInstance.rows.set([]);
    fixture.componentInstance.failed.set(true);
    await settle();

    expect(q('list-failed')?.textContent?.trim()).toBe('The list could not be loaded.');
    expect(q('customers-empty')).toBeNull();
  });

  it('names what the API answered after its sentence, and adds nothing for a lost connection', async () => {
    fixture.componentInstance.rows.set([]);
    fixture.componentInstance.failed.set(true);
    fixture.componentInstance.failure.set({ unknown: 'quota_spent' });
    await settle();
    expect(q('list-failed')?.textContent?.trim()).toMatch(
      /^The list could not be loaded\.\s+feedback\.unknown_refusal$/,
    );

    fixture.componentInstance.failure.set('network');
    await settle();
    expect(q('list-failed')?.textContent?.trim()).toBe('The list could not be loaded.');
  });

  // A list that could not be read offers to read it again where it says so, as the home panels do, rather than sending
  // the person to reload the whole page (conf-44).
  it('offers to read a list that failed again, and shows its rows once they come', async () => {
    fixture.componentInstance.rows.set([]);
    fixture.componentInstance.failed.set(true);
    await settle();

    expect(q('list-failed-state')?.getAttribute('role')).toBe('alert');
    q('list-retry')!.click();
    await settle();
    expect(fixture.componentInstance.retries).toHaveLength(1);

    fixture.componentInstance.failed.set(false);
    fixture.componentInstance.rows.set(all);
    await settle();
    expect(q('list-retry')).toBeNull();
    expect(rowIds()).toHaveLength(10);
  });

  it('keeps the rows it shows while it reads them again', async () => {
    fixture.componentInstance.loading.set(true);
    await settle();

    expect(rowIds()).toHaveLength(10);
    expect(q('list-loading')).toBeNull();
  });

  it('sorts on a header click and remembers the sort', async () => {
    q('list-header-name')!.click();
    await settle();
    q('list-header-name')!.click();
    await settle();

    expect(rowIds()[0]).toBe('30');
    expect(preferences().sort).toEqual({ column: 'name', direction: 'desc' });
  });

  it('hides a column from the chooser and remembers it', async () => {
    q('list-columns')!.click();
    await settle();
    q('list-column-toggle-city')!.click();
    await settle();

    expect(headers()).toEqual(['name', 'balance', 'status']);
    expect(preferences().hidden).toEqual(['city']);
  });

  // A custom field's column is not drawn until its definitions are read: a layout change made meanwhile keeps its place
  // and its hiding, or it comes back hidden or out of place once read.
  it('keeps the place and the hiding of a column it does not draw when the layout changes', async () => {
    await mount({
      ...NO_LIST_PREFERENCES,
      order: ['name', 'cf_late', 'city', 'balance', 'status'],
      hidden: ['cf_gone'],
    });
    q('list-columns')!.click();
    await settle();
    q('list-column-toggle-city')!.click();
    await settle();

    expect(preferences().order).toEqual(['name', 'cf_late', 'city', 'balance', 'status']);
    expect(preferences().hidden).toEqual(['city', 'cf_gone']);

    q('list-column-up-balance')!.click();
    await settle();

    expect(preferences().order).toEqual(['name', 'cf_late', 'balance', 'city', 'status']);
  });

  it('offers no way to hide a column the screen says must stay', async () => {
    q('list-columns')!.click();
    await settle();

    expect((q('list-column-toggle-name') as HTMLInputElement | null)?.disabled ?? true).toBe(true);
  });

  it('moves a column without dragging, and keeps the order', async () => {
    q('list-columns')!.click();
    await settle();
    q('list-column-up-balance')!.click();
    await settle();

    expect(headers()).toEqual(['name', 'balance', 'city', 'status']);
    expect(preferences().order).toEqual(['name', 'balance', 'city', 'status']);
  });

  it('resizes a column from the keyboard and keeps the width', async () => {
    q('list-resize-balance')!.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }),
    );
    await settle();

    expect(preferences().widths).toEqual({ balance: 136 });
    expect(q('list-header-balance')!.style.width).toBe('136px');
  });

  it('leaves Alt and an arrow on a column’s handle to the browser', async () => {
    const back = new KeyboardEvent('keydown', {
      key: 'ArrowRight',
      altKey: true,
      bubbles: true,
      cancelable: true,
    });
    q('list-resize-balance')!.dispatchEvent(back);
    await settle();

    expect(back.defaultPrevented).toBe(false);
    expect(q('list-header-balance')!.style.width).not.toBe('136px');
  });

  // A held arrow key repeats faster than the header redraws: each press widens what the last one chose, never the
  // width the header was last drawn at, or a step is lost.
  it('counts every press of the arrow, however fast they come', async () => {
    const handle = q('list-resize-balance')!;
    handle.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
    handle.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
    handle.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
    await settle();

    expect(preferences().widths).toEqual({ balance: 168 });
  });

  // A value holding no letter of its own (a phone, « 1000 Tunis », a code) takes the direction of the line it sits in,
  // and in Arabic its parts change places: each plain cell isolates its value, which reads in its own direction.
  it('puts each plain value in a box reading its own way, at the end of the cell in an end column', () => {
    // A box cuts at the end of its own direction: one reading the screen's would cut a Latin code's start in Arabic.
    const city = q('customer-1')!.querySelector('td[data-column="city"]')!;
    const box = city.querySelector('.twes-value');
    expect(box?.getAttribute('dir')).toBe('auto');
    expect(box?.textContent?.trim()).toBe(city.textContent?.trim());
    expect(box?.classList.contains('twes-value-end')).toBe(false);
    const balance = q('customer-1')!.querySelector('td[data-column="balance"] .twes-value');
    expect(balance?.getAttribute('dir')).toBe('auto');
    expect(balance?.classList.contains('twes-value-end')).toBe(true);
  });

  it('lets a column that wraps take further lines, and cuts every other column', async () => {
    fixture.componentInstance.descriptor.set({
      ...descriptor,
      columns: descriptor.columns.map((column) =>
        column.id === 'city' ? { ...column, wraps: true } : column,
      ),
    });
    await settle();
    const city = q('customer-1')!.querySelector<HTMLElement>('td[data-column="city"]')!;
    expect(city.classList.contains('truncate')).toBe(false);
    expect(city.hasAttribute('data-wraps')).toBe(true);
    expect(city.querySelector('.twes-value')?.classList.contains('twes-value-wraps')).toBe(true);
    const balance = q('customer-1')!.querySelector<HTMLElement>('td[data-column="balance"]')!;
    expect(balance.classList.contains('truncate')).toBe(true);
    expect(balance.hasAttribute('data-wraps')).toBe(false);
    expect(balance.querySelector('.twes-value')?.classList.contains('twes-value-wraps')).toBe(
      false,
    );
  });

  describe('right to left', () => {
    beforeEach(async () => {
      document.documentElement.dir = 'rtl';
      await mount();
    });

    afterEach(() => {
      document.documentElement.dir = '';
    });

    it('widens a column with the arrow towards the end of the line, the left one', async () => {
      q('list-resize-balance')!.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'ArrowLeft', bubbles: true }),
      );
      await settle();

      expect(preferences().widths).toEqual({ balance: 136 });
    });

    it('widens a column dragged towards the end of the line, leftwards', async () => {
      q('list-resize-balance')!.dispatchEvent(
        new PointerEvent('pointerdown', { bubbles: true, clientX: 300 }),
      );
      window.dispatchEvent(new PointerEvent('pointermove', { bubbles: true, clientX: 280 }));
      await settle();

      expect(q('list-header-balance')!.style.width).toBe('140px');
      window.dispatchEvent(new PointerEvent('pointerup', { bubbles: true }));
    });
  });

  it('narrows a column dragged leftwards, left to right', async () => {
    q('list-resize-balance')!.dispatchEvent(
      new PointerEvent('pointerdown', { bubbles: true, clientX: 300 }),
    );
    window.dispatchEvent(new PointerEvent('pointermove', { bubbles: true, clientX: 280 }));
    await settle();

    expect(q('list-header-balance')!.style.width).toBe('100px');
    window.dispatchEvent(new PointerEvent('pointerup', { bubbles: true }));
  });

  // Widths are kept at 100 % and drawn times the text factor, so a width saved at 125 % reads back the same at 100 %.
  describe('at 125 % text', () => {
    beforeEach(async () => {
      textFactor = 1.25;
      await mount();
    });

    afterEach(() => {
      textFactor = 1;
    });

    it('draws each declared width times the factor', () => {
      expect(q('list-header-balance')!.style.width).toBe('150px');
      expect(q('customers-table')!.style.minWidth).toBe('750px');
      // What a separator says is the width kept, at 100 %.
      expect(q('list-resize-balance')!.getAttribute('aria-valuenow')).toBe('120');
    });

    it('keeps a width chosen from the keyboard at 100 %', async () => {
      q('list-resize-balance')!.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }),
      );
      await settle();

      expect(preferences().widths).toEqual({ balance: 136 });
      expect(q('list-header-balance')!.style.width).toBe('170px');
    });

    it('keeps a drag of 25 screen pixels as 20 at 100 %', async () => {
      q('list-resize-balance')!.dispatchEvent(
        new PointerEvent('pointerdown', { bubbles: true, clientX: 300 }),
      );
      window.dispatchEvent(new PointerEvent('pointermove', { bubbles: true, clientX: 275 }));
      await settle();
      expect(q('list-header-balance')!.style.width).toBe('125px');
      window.dispatchEvent(new PointerEvent('pointerup', { bubbles: true }));
      await settle();

      expect(preferences().widths).toEqual({ balance: 100 });
    });
  });

  it('starts from what a person saved', async () => {
    await mount({
      ...NO_LIST_PREFERENCES,
      hidden: ['balance'],
      sort: { column: 'balance', direction: 'desc' },
    });

    expect(headers()).toEqual(['name', 'city', 'status']);
    expect(rowIds()[0]).toBe('30');
  });

  it('resets the columns to the declared layout', async () => {
    await mount({ ...NO_LIST_PREFERENCES, hidden: ['city'] });
    q('list-columns')!.click();
    await settle();
    q('list-columns-reset')!.click();
    await settle();

    expect(headers()).toEqual(['name', 'city', 'balance', 'status']);
    expect(preferences()).toEqual(NO_LIST_PREFERENCES);
  });

  it('pages through the rows', async () => {
    (
      fixture.nativeElement.querySelector('.mat-mdc-paginator-navigation-next') as HTMLButtonElement
    ).click();
    await settle();

    expect(rowIds()[0]).toBe('11');
  });

  it('gives every resize handle the width it controls, as a focusable separator must', () => {
    const handles = all$('[data-testid^="list-resize-"]');

    expect(handles).toHaveLength(4);
    for (const handle of handles) {
      expect(Number(handle.getAttribute('aria-valuenow'))).toBeGreaterThan(0);
      expect(handle.getAttribute('aria-valuemin')).not.toBeNull();
      expect(handle.getAttribute('aria-valuemax')).not.toBeNull();
    }
    expect(q('list-resize-balance')!.getAttribute('aria-valuenow')).toBe('120');
  });

  it('keeps the table as wide as its columns, so a narrow screen scrolls the list and not the page', () => {
    // name, city and status declare no width (160 each), balance declares 120; a list that declares no action
    // has no trailing column and does not pay for one.
    expect(q('customers-table')!.style.minWidth).toBe('600px');
  });

  it('gives a cell cut by its column its whole text on hover, and a cell shown whole none', () => {
    const cell = q('customer-1')!.querySelector<HTMLElement>('td[data-column="name"]')!;
    const room = (scroll: number) => {
      Object.defineProperty(cell, 'scrollWidth', { configurable: true, value: scroll });
      Object.defineProperty(cell, 'clientWidth', { configurable: true, value: 100 });
    };

    room(180);
    cell.dispatchEvent(new Event('pointerover', { bubbles: true }));
    expect(cell.getAttribute('title')).toBe(cell.textContent?.trim());

    room(100);
    cell.dispatchEvent(new Event('pointerover', { bubbles: true }));
    expect(cell.hasAttribute('title')).toBe(false);
  });

  it('offers each filter as a Select of choices, each saying how many rows it would show', async () => {
    expect(q('list-facet-status')?.getAttribute('role')).toBe('combobox');
    expect(document.body.textContent).toContain('Status');
    // « All » chosen gives no count beside it: the list's own total, which « Tous 0 » read as a contradiction.
    expect(await facetReads()).toEqual({
      trigger: 'All',
      options: ['All 30', 'Active 15', 'Archived 15'],
    });

    await type('list-filter', 'sfax');
    expect((await facetReads()).options).toEqual(['All 10', 'Active 5', 'Archived 5']);

    await chooseFacet('archived');
    expect((await facetReads()).trigger).toBe('Archived 5');
    expect((await facetReads()).options[0]).toBe('All 10');

    await chooseFacet('all');
    expect(rowIds()).toHaveLength(10);
    expect((await facetReads()).trigger).toBe('All');
  });

  /** French agrees « tous » with its noun: « Active : Tous » read wrong, « Famille : Toutes » reads right. */
  it('says « all » in the words a filter gives for it', async () => {
    fixture.componentInstance.descriptor.set({
      ...descriptor,
      filters: descriptor.filters!.map((filter) => ({ ...filter, anyLabel: 'c.any_status' })),
    });
    await settle();
    expect(await facetReads()).toEqual({
      trigger: 'Every status',
      options: ['Every status 30', 'Active 15', 'Archived 15'],
    });
  });

  it('narrows the rows to the option picked in a filter, and says when the filters match nothing', async () => {
    await chooseFacet('archived');

    expect(rowIds()).toEqual(['2', '4', '6', '8', '10', '12', '14', '16', '18', '20']);

    await type('list-filter', 'Customer 01');
    expect(rowIds()).toEqual([]);
    expect(q('list-no-match')?.textContent).toContain('Customer 01');

    await type('list-filter', '');
    fixture.componentInstance.rows.set(all.filter((row) => row.status === 'active'));
    await settle();
    expect(q('list-no-match')?.textContent?.trim()).toBe('Nothing matches these filters');
  });

  it('saves what is shown as a named view, and brings it back after the screen changed', async () => {
    await type('list-filter', 'sfax');
    q('list-columns')!.click();
    await settle();
    q('list-column-toggle-city')!.click();
    await settle();

    q('list-views')!.click();
    await settle();
    expect((q('list-view-save') as HTMLButtonElement).disabled).toBe(true);
    await type('list-view-name', '  Sfax only ');
    q('list-view-save')!.click();
    await settle();

    const [saved] = views();
    expect(views()).toHaveLength(1);
    expect(saved).toMatchObject({ name: 'Sfax only', query: 'sfax', filters: {} });
    expect(saved.layout.hidden).toEqual(['city']);

    q('list-columns-reset')!.click();
    await type('list-filter', '');
    expect(headers()).toEqual(['name', 'city', 'balance', 'status']);

    q(`list-view-apply-${saved.id}`)!.click();
    await settle();
    expect(headers()).toEqual(['name', 'balance', 'status']);
    expect((q('list-filter') as HTMLInputElement).value).toBe('sfax');
    expect(rowIds()).toEqual(['1', '4', '7', '10', '13', '16', '19', '22', '25', '28']);
    expect(q(`list-view-apply-${saved.id}`)!.getAttribute('aria-pressed')).toBe('true');
  });

  it('applies a saved view that picked a filter option', async () => {
    await mount(undefined, [
      {
        id: 'v1',
        name: 'Archived',
        query: '',
        filters: { status: 'archived' },
        layout: NO_LIST_PREFERENCES,
      },
    ]);
    q('list-views')!.click();
    await settle();
    q('list-view-apply-v1')!.click();
    await settle();

    expect((await facetReads()).trigger).toContain('Archived');
    expect(rowIds()[0]).toBe('2');
  });

  it('deletes a saved view', async () => {
    const view: ListView = {
      id: 'v1',
      name: 'Mine',
      query: '',
      filters: {},
      layout: NO_LIST_PREFERENCES,
    };
    await mount(undefined, [view, { ...view, id: 'v2', name: 'Theirs' }]);
    q('list-views')!.click();
    await settle();
    q('list-view-delete-v1')!.click();
    await settle();

    expect(views().map((kept) => kept.id)).toEqual(['v2']);
    expect(q('list-view-apply-v1')).toBeNull();

    // Never silent: the toast names the view, and « Annuler » puts it back where it stood.
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    expect(said).toEqual([
      expect.objectContaining({ key: 'list.view_deleted', params: { name: 'Mine' } }),
    ]);
    said[0].action!.run();
    await settle();
    expect(views().map((kept) => kept.id)).toEqual(['v1', 'v2']);
  });

  // The rows-per-page chooser is always reachable, and the size a person picks is theirs on every list.
  describe('rows per page', () => {
    it('offers the chooser even when every row fits on the smallest page', async () => {
      await mount(undefined, undefined, all.slice(0, 5));

      expect(q('list-paginator')).not.toBeNull();
      expect(rowIds()).toEqual(['1', '2', '3', '4', '5']);
    });

    // One page per case: the browser pages these rows, so every size is offered and none is capped.
    it.each<{ chosen: string; shown: number; named: string }>([
      { chosen: '25', shown: 25, named: 'the size the person chose for every list' },
      { chosen: '200', shown: 30, named: 'the largest size, which no API caps here' },
      { chosen: 'auto', shown: 10, named: 'its own size on « Automatique »' },
    ])('opens at $named', async ({ chosen, shown }) => {
      await mount(undefined, undefined, all, {}, chosen);

      expect(rowIds()).toHaveLength(shown);
      expect(q('list-page-capped')).toBeNull();
    });

    it('remembers the size a person picks, for every list', async () => {
      fixture.debugElement
        .query((element) => element.attributes['data-testid'] === 'list-paginator')
        .triggerEventHandler('page', { pageIndex: 0, pageSize: 25, length: 30 });
      await settle();

      expect(rowIds()).toHaveLength(25);
      expect(TestBed.inject(SettingsFacade).value(PRESENTATION.pageSize)()).toBe('25');
    });
  });

  describe('when the API pages the list', () => {
    let server: ComponentFixture<ServerHost>;
    const queries = (): ListQuery[] => server.componentInstance.queries;
    const lastQuery = (): ListQuery | undefined => queries().at(-1);
    const serverRowIds = () =>
      (
        Array.from(
          server.nativeElement.querySelectorAll('[data-testid^="customer-"]'),
        ) as HTMLElement[]
      ).map((row) => row.getAttribute('data-testid')!.replace('customer-', ''));
    const pause = () => new Promise((resolve) => setTimeout(resolve, 350));

    async function settleServer(): Promise<void> {
      server.detectChanges();
      await server.whenStable();
      server.detectChanges();
    }

    beforeEach(async () => {
      fixture.destroy();
      server = TestBed.createComponent(ServerHost);
      await settleServer();
    });

    afterEach(() => server.destroy());

    it("says its pages in the screen's words, with nothing provided at the root", () => {
      // The list brings its own paginator texts: at the root they put Material's paginator, its select and the whole
      // forms package on the first page.
      expect(q('list-paginator')?.textContent).toContain('1 to 10, 30 in all');
      expect(q('list-paginator')?.textContent).toContain('Rows a page');
    });

    it('shows the page it was given as it is, counts the pages by the total, and asks for the first page', () => {
      expect(serverRowIds()).toEqual(['30', '29', '28', '27', '26', '25', '24', '23', '22', '21']);
      expect(q('list-paginator')?.textContent).toContain('30');
      expect(queries()).toEqual([
        { query: '', filters: {}, sort: null, pageIndex: 0, pageSize: 10 },
      ]);
    });

    it('asks again for every row at once when « Effacer tout » clears a search that matched nothing', async () => {
      const field = q('list-filter') as HTMLInputElement;
      field.value = 'nowhere';
      field.dispatchEvent(new Event('input'));
      await pause();
      await settleServer();
      server.componentInstance.rows.set([]);
      server.componentInstance.total.set(0);
      await settleServer();
      expect(q('customers-empty')).toBeNull();

      q('list-no-match-clear')!.click();
      await settleServer();

      expect(lastQuery()).toMatchObject({ query: '', filters: {}, pageIndex: 0 });
      expect(field.value).toBe('');
    });

    it('asks for the words a person typed once they pause, from the first page', async () => {
      const field = q('list-filter') as HTMLInputElement;
      field.value = 'sfa';
      field.dispatchEvent(new Event('input'));
      field.value = 'sfax';
      field.dispatchEvent(new Event('input'));
      await settleServer();
      expect(queries()).toHaveLength(1);

      await pause();
      await settleServer();

      expect(queries()).toHaveLength(2);
      expect(lastQuery()).toMatchObject({ query: 'sfax', pageIndex: 0 });
    });

    it('asks for a sort, a filter option and another page, and counts no choice it cannot see', async () => {
      q('list-header-name')!.click();
      await settleServer();
      expect(lastQuery()?.sort).toEqual({ column: 'name', direction: 'asc' });

      expect((await facetReads()).options[1]).toBe('Active');
      await chooseFacet('active', settleServer);
      expect(lastQuery()).toMatchObject({ filters: { status: 'active' }, pageIndex: 0 });

      (
        q('list-paginator')!.querySelector(
          '.mat-mdc-paginator-navigation-next',
        ) as HTMLButtonElement
      ).click();
      await settleServer();
      expect(lastQuery()?.pageIndex).toBe(1);

      // Another order makes other pages: what was read on the second one is no longer on it.
      q('list-header-name')!.click();
      await settleServer();
      expect(lastQuery()).toMatchObject({
        sort: { column: 'name', direction: 'desc' },
        pageIndex: 0,
      });
    });

    it('shows the counts the page was given for a paged list, and none for an option it was not', async () => {
      // docs/SPEC.md § 7, 2026-09-26: the API counts what each option would list; the page is only a part of it.
      server.componentInstance.facetCounts.set({ status: { total: 30, options: { active: 21 } } });
      await settleServer();

      expect((await facetReads()).options).toEqual(['All 30', 'Active 21', 'Archived']);
    });

    it('asks for the same page again when a person tries a list that failed again', async () => {
      // A list that could not be read has no rows to show: the failure stands in their place.
      server.componentInstance.rows.set([]);
      server.componentInstance.failed.set(true);
      await settleServer();
      const before = queries().length;

      q('list-retry')!.click();
      await settleServer();

      expect(queries()).toHaveLength(before + 1);
      expect(queries().at(-1)).toEqual(queries().at(-2));
    });

    // A filter the API refuses (an address kept from before) would be refused again: the list says so and offers to clear
    // the search and the filters, the way back « no match » offers, rather than « Réessayer ».
    it('says a filter of the address is refused and asks again without the search and the filters', async () => {
      await chooseFacet('active', settleServer);
      server.componentInstance.rows.set([]);
      server.componentInstance.failed.set(true);
      server.componentInstance.refusedFilter.set(true);
      await settleServer();

      expect(q('list-failed-state')?.getAttribute('role')).toBe('alert');
      expect(q('list-failed')?.textContent?.trim()).toBe(
        'A filter in this page’s address is no longer valid.',
      );
      expect(q('list-retry')).toBeNull();
      expect(q('list-filter-refused-clear')?.textContent?.trim()).toBe('Clear all');

      q('list-filter-refused-clear')!.click();
      await settleServer();
      expect(queries().at(-1)?.filters).toEqual({});
      expect(queries().at(-1)?.query).toBe('');
    });

    // The API names the parameter it refused; the list names the filter a person set under it, by its own label, and
    // offers to take out that one, keeping the search and the other filters, beside « Effacer tout ».
    it('names the filter of the address the API refused and asks again without that one alone', async () => {
      const field = q('list-filter') as HTMLInputElement;
      field.value = 'Tunis';
      field.dispatchEvent(new Event('input'));
      await pause();
      await settleServer();
      await chooseFacet('active', settleServer);
      server.componentInstance.rows.set([]);
      server.componentInstance.failed.set(true);
      server.componentInstance.refusedFilter.set({ asked: ['status'] });
      await settleServer();

      expect(q('list-failed')?.textContent?.trim()).toBe(
        'The filter “Status” in this page’s address is no longer valid.',
      );
      expect(q('list-filter-refused-clear-one')?.textContent?.trim()).toBe('Clear this filter');
      expect(q('list-filter-refused-clear')?.textContent?.trim()).toBe('Clear all');

      q('list-filter-refused-clear-one')!.click();
      await settleServer();
      expect(queries().at(-1)?.filters).toEqual({});
      expect(queries().at(-1)?.query).toBe('Tunis');
    });

    it('says a filter is refused without naming one when no filter of the list is sent as what the API names', async () => {
      await chooseFacet('active', settleServer);
      server.componentInstance.rows.set([]);
      server.componentInstance.failed.set(true);
      server.componentInstance.refusedFilter.set({ asked: ['taxRegime'] });
      await settleServer();

      expect(q('list-failed')?.textContent?.trim()).toBe(
        'A filter in this page’s address is no longer valid.',
      );
      expect(q('list-filter-refused-clear-one')).toBeNull();
      expect(q('list-filter-refused-clear')).not.toBeNull();
    });

    it('says a refused filter it does not hold without offering what would ask the same again', async () => {
      server.componentInstance.rows.set([]);
      server.componentInstance.failed.set(true);
      server.componentInstance.refusedFilter.set(true);
      await settleServer();

      expect(q('list-failed')?.textContent?.trim()).toBe(
        'A filter in this page’s address is no longer valid.',
      );
      expect(q('list-filter-refused-clear')).toBeNull();
      expect(q('list-retry')).toBeNull();
    });

    it('offers to try again for any other failure of a paged list', async () => {
      server.componentInstance.rows.set([]);
      server.componentInstance.failed.set(true);
      await settleServer();

      expect(q('list-failed')?.textContent?.trim()).toBe('The list could not be loaded.');
      expect(q('list-retry')).not.toBeNull();
      expect(q('list-filter-refused-clear')).toBeNull();
    });

    it('asks nothing again for what it already asked, such as an option picked twice', async () => {
      await chooseFacet('active', settleServer);
      expect(queries()).toHaveLength(2);

      await chooseFacet('active', settleServer);
      q('list-resize-city')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight' }));
      await settleServer();

      expect(queries()).toHaveLength(2);
    });

    it('highlights a row a reload brought onto the page, and none once a person asked for another page', async () => {
      server.componentInstance.rows.set([{ ...all[0], id: 'n1' }, ...all.slice(0, 9)]);
      await settleServer();
      expect(q('customer-n1')?.classList).toContain('twes-row-new');

      (
        q('list-paginator')!.querySelector(
          '.mat-mdc-paginator-navigation-next',
        ) as HTMLButtonElement
      ).click();
      await settleServer();
      server.componentInstance.rows.set(all.slice(10, 20));
      await settleServer();

      expect(server.nativeElement.querySelectorAll('.twes-row-new')).toHaveLength(0);
      expect(q('list-new')).toBeNull();
    });

    // One page per case: two in one outran the five seconds under a loaded machine.
    it.each<{
      address: Record<string, string>;
      chosen: string;
      asked: number[];
      capped: string | null;
      named: string;
    }>([
      {
        address: {},
        chosen: '25',
        asked: [25],
        capped: null,
        named: 'the size the person chose for every list',
      },
      {
        address: { size: '10' },
        chosen: '25',
        asked: [10],
        capped: null,
        named: 'the size a shared address names, over the person’s',
      },
      {
        address: {},
        chosen: '200',
        asked: [100],
        capped: 'This list shows at most 100 rows a page.',
        named: 'the largest page the API answers, saying so, when the person chose more',
      },
      {
        address: { size: '200' },
        chosen: '25',
        asked: [25],
        capped: null,
        named: 'the person’s size when an address names one the API cuts',
      },
    ])('asks for $named', async ({ address, chosen, asked, capped }) => {
      server.destroy();
      await mount(undefined, undefined, all, address, chosen);
      fixture.destroy();
      server = TestBed.createComponent(ServerHost);
      await settleServer();
      expect(queries().map((query) => query.pageSize)).toEqual(asked);
      expect(q('list-page-capped')?.textContent?.trim() ?? null).toBe(capped);
    });

    it('opens on the page, words, filter options, sort and size the address names', async () => {
      // two-pages: the address is set by mounting the plain list, and the server's own is then opened on it
      server.destroy();
      await mount(undefined, undefined, all, {
        q: 'sfax',
        status: 'archived',
        sort: '-name',
        page: '2',
        size: '25',
        unknown: 'x',
      });
      fixture.destroy();
      server = TestBed.createComponent(ServerHost);
      await settleServer();

      expect(queries()).toEqual([
        {
          query: 'sfax',
          filters: { status: 'archived' },
          sort: { column: 'name', direction: 'desc' },
          pageIndex: 1,
          pageSize: 25,
        },
      ]);
      expect((q('list-filter') as HTMLInputElement).value).toBe('sfax');
      expect((await facetReads()).trigger).toContain('Archived');
    });

    it('opens on the first page when the address names one no list counts to', async () => {
      // two-pages: the address is set by mounting the plain list, and the server's own is then opened on it
      server.destroy();
      await mount(undefined, undefined, all, { page: '9223372036854775807' });
      fixture.destroy();
      server = TestBed.createComponent(ServerHost);
      await settleServer();

      expect(queries().map((query) => query.pageIndex)).toEqual([0]);
    });

    it('keeps what the address names for a facet whose options the screen has not read yet', async () => {
      // two-pages: the address is set by mounting the plain list, and the server's own is then opened on it
      server.destroy();
      await mount(undefined, undefined, all, { status: 'archived,gone', city: 'Sfax,Tunis' });
      fixture.destroy();
      server = TestBed.createComponent(ServerHost);
      // The company's own values (its groups, its establishments) arrive after the list opens; the API judges them.
      (server.componentInstance as { descriptor: ListDescriptor<Customer> }).descriptor = {
        ...descriptor,
        filters: [
          ...(descriptor.filters ?? []),
          { id: 'city', label: 'c.city', multiple: true, value: (row) => row.city, options: [] },
        ],
      };
      await settleServer();

      expect(queries()[0]?.filters).toEqual({ status: 'archived', city: 'Sfax,Tunis' });
    });

    it('keeps what a person chose in the address, in place of the previous one', async () => {
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);

      await chooseFacet('active', settleServer);
      q('list-header-name')!.click();
      await settleServer();

      expect(navigate).toHaveBeenLastCalledWith([], {
        relativeTo: TestBed.inject(ActivatedRoute),
        queryParams: { q: null, status: 'active', sort: 'name', page: null, size: null },
        queryParamsHandling: 'merge',
        replaceUrl: true,
      });
    });

    it('says the list is empty, or that nothing matches what a person asked for', async () => {
      server.componentInstance.rows.set([]);
      server.componentInstance.total.set(0);
      await settleServer();
      expect(q('customers-empty')).not.toBeNull();

      await chooseFacet('archived', settleServer);
      expect(q('customers-empty')).toBeNull();
      expect(q('list-no-match')).not.toBeNull();
    });

    // A screen reader hears a live region only when it was there before its words changed: rows giving way to « no
    // match » were drawn new and said nothing (WCAG 2.2 SC 4.1.3, RGAA 7.5, review conf-25).
    it('says that nothing matches in a status region that was there while the rows were', async () => {
      const status = q('list-status');
      expect(status?.getAttribute('role')).toBe('status');
      expect(status?.textContent?.trim()).toBe('');

      server.componentInstance.rows.set([]);
      server.componentInstance.total.set(0);
      await chooseFacet('archived', settleServer);

      expect(q('list-status')).toBe(status);
      expect(status?.textContent?.trim()).toBe(q('list-no-match')?.textContent?.trim());
    });
  });

  describe('while it is open and rows arrive', () => {
    const arrived = (overrides: Partial<Customer>): Customer => ({
      id: 'n1',
      name: 'Customer 00',
      city: 'Paris',
      balance: 0,
      status: 'active',
      ...overrides,
    });

    it('highlights a row that arrived, and none of the rows already shown', async () => {
      fixture.componentInstance.rows.set([arrived({}), ...all]);
      await settle();

      expect(q('customer-n1')?.classList).toContain('twes-row-new');
      expect(q('customer-1')?.classList).not.toContain('twes-row-new');
      expect(q('list-new')).toBeNull();
    });

    it('highlights nothing when the rows are first read', async () => {
      await mount(undefined, undefined, []);

      fixture.componentInstance.rows.set(all);
      await settle();

      expect(all$('.twes-row-new')).toHaveLength(0);
    });

    it('says how many arrived beyond the page shown, and shows them on request', async () => {
      fixture.componentInstance.rows.set([...all, arrived({ name: 'Customer 99' })]);
      await settle();

      expect(q('list-new')?.textContent).toContain('1');
      q('list-new')!.click();
      await settle();

      expect(rowIds()).toContain('n1');
      expect(q('customer-n1')?.classList).toContain('twes-row-new');
      expect(q('list-new')).toBeNull();
    });

    it('clears the filters that hide a row which arrived when asked to show it', async () => {
      await type('list-filter', 'sfax');
      fixture.componentInstance.rows.set([arrived({ city: 'Tunis' }), ...all]);
      await settle();

      q('list-new')!.click();
      await settle();

      expect((q('list-filter') as HTMLInputElement).value).toBe('');
      expect(rowIds()).toContain('n1');
    });
  });

  describe('the row as a link and its declared actions', () => {
    let host: ComponentFixture<DeclaredHost>;
    const inRow = (id: string, selector: string): HTMLElement | null =>
      host.nativeElement.querySelector(`[data-testid="customer-${id}"] ${selector}`);

    beforeEach(async () => {
      ran.length = 0;
      host = TestBed.createComponent(DeclaredHost);
      host.detectChanges();
      await host.whenStable();
      host.detectChanges();
    });

    it('pays for the trailing column only where actions are declared, as wide as what a row holds', () => {
      // The width has to include the actions column, or a table at its minimum width clips the controls it just
      // pinned to its right edge: here two buttons and « ⋮ », 40 px each, and the cell's own 16 px either side.
      expect(
        (host.nativeElement.querySelector('[data-testid="customers-table"]') as HTMLElement).style
          .minWidth,
      ).toBe('752px');
    });

    it('opens the record through a real link on the row, not a click handler', async () => {
      // Design review finding 1: a real link is what makes a middle click, a copied address and a screen reader's
      // list of links work. A row that opens on (click) gives none of those.
      const link = inRow('1', 'a[data-testid="list-link-1"]');
      expect(link?.tagName).toBe('A');
      expect(link?.getAttribute('href')).toBe('/customers/1');
      expect(link?.textContent).toContain('Customer 01');
      // The link sits on the row's name, the column that cannot be hidden — not on every cell.
      expect(inRow('1', '[data-testid="list-link-1"]')?.closest('td')?.textContent).toContain(
        'Customer 01',
      );
      expect(host.nativeElement.querySelectorAll('a[data-testid^="list-link-"]')).toHaveLength(3);
    });

    // docs/SPEC.md § 7, 2026-09-26: a list whose record opens as a sheet over it links to itself, the record named in
    // the address beside the list's own state; a row that has no sheet keeps its record's address.
    it('carries in the link the query a row names, and a plain address for a row that names none', async () => {
      host.componentInstance.descriptor.set({
        ...declared,
        link: (row) => (row.id === '2' ? ['/customers', row.id] : ['/customers']),
        linkQuery: (row) => (row.id === '2' ? null : { open: row.id }),
      });
      host.detectChanges();
      expect(inRow('1', 'a[data-testid="list-link-1"]')?.getAttribute('href')).toBe(
        '/customers?open=1',
      );
      expect(inRow('2', 'a[data-testid="list-link-2"]')?.getAttribute('href')).toBe('/customers/2');
    });

    it('writes the name of a row that leads nowhere without a link', () => {
      host.componentInstance.descriptor.set({
        ...declared,
        link: (row) => (row.id === '2' ? null : ['/customers', row.id]),
      });
      host.detectChanges();
      expect(inRow('1', 'a[data-testid="list-link-1"]')).not.toBeNull();
      expect(inRow('2', 'a[data-testid="list-link-2"]')).toBeNull();
      expect(inRow('2', '[data-column="name"]')?.textContent).toContain('Customer 02');
    });

    // docs/SPEC.md § 7, 2026-09-26: the row whose record is open beside the list says so, to the eye and to a reader.
    it('marks the row whose record is open beside the list, and only that one', () => {
      host.componentInstance.active.set('2');
      host.detectChanges();
      const row = (id: string) =>
        host.nativeElement.querySelector(`[data-testid="customer-${id}"]`) as HTMLElement;
      expect(row('2').classList).toContain('twes-row-active');
      expect(row('2').getAttribute('aria-current')).toBe('true');
      expect(row('1').classList).not.toContain('twes-row-active');
      expect(row('1').getAttribute('aria-current')).toBeNull();

      host.componentInstance.active.set(null);
      host.detectChanges();
      expect(row('2').getAttribute('aria-current')).toBeNull();
    });

    it('wraps the cell template rather than replacing it, since the naming column usually has one', async () => {
      // The column that names a record is the one most likely to carry a template (a number beside its type, a
      // name beside a badge). A link that replaced the cell would silently drop that.
      const link = inRow('1', 'a[data-testid="list-link-1"]');
      expect(link?.querySelector('[data-testid="name-extra"]')?.textContent).toBe('!');
    });

    it('shows the frequent actions as buttons and folds the rest into a menu', async () => {
      expect(inRow('1', '[data-testid="row-action-call-1"]')).not.toBeNull();
      expect(inRow('1', '[data-testid="row-action-invoice-1"]')).not.toBeNull();
      // Rare and destructive ones cost no width in every row.
      expect(inRow('1', '[data-testid="row-action-export-1"]')).toBeNull();
      expect(inRow('1', '[data-testid="row-action-archive-1"]')).toBeNull();
      expect(inRow('1', '[data-testid="row-more-1"]')).not.toBeNull();

      (inRow('1', '[data-testid="row-more-1"]') as HTMLElement).click();
      host.detectChanges();
      await host.whenStable();
      expect(q('row-menu-export-1')).not.toBeNull();
      expect(q('row-menu-archive-1')).not.toBeNull();
    });

    it('says in « ⋮ » what each entry does to the record, as the record bar does', async () => {
      (inRow('1', '[data-testid="row-more-1"]') as HTMLElement).click();
      host.detectChanges();
      await host.whenStable();
      expect(
        ['export', 'archive', 'forget'].map((id) =>
          q(`row-menu-${id}-1`)?.getAttribute('data-kind'),
        ),
      ).toEqual([null, 'definitif', 'annulable']);

      // Annulable: it runs on the click, the toast offering to take it back.
      (q('row-menu-forget-1') as HTMLElement).click();
      host.detectChanges();
      await host.whenStable();
      expect(document.querySelector('[data-testid="confirm-message"]')).toBeNull();
      expect(ran).toEqual(['forget:1']);
    });

    it('names each icon button, and runs what it declares', async () => {
      const call = inRow('2', '[data-testid="row-action-call-2"]') as HTMLElement;
      expect(call.getAttribute('aria-label')).toBe('Call');
      call.click();
      expect(ran).toEqual(['call:2']);

      // An action that is a navigation is a link, so it behaves like one — carrying which row it came from,
      // since the address is what says whose invoice this is.
      const invoice = inRow('2', '[data-testid="row-action-invoice-2"]') as HTMLElement;
      expect(invoice.tagName).toBe('A');
      expect(invoice.getAttribute('href')).toBe('/invoices/new?customerId=2');
    });

    it('refuses an action for now without taking it off the screen', async () => {
      // A control that vanishes while something is saving is a control nobody can learn; `disabled` is the state
      // for "not now", `shown` for "never here".
      const call = inRow('3', '[data-testid="row-action-call-3"]') as HTMLButtonElement;
      expect(call.disabled).toBe(true);
      call.click();
      expect(ran).toEqual([]);
    });

    it('leaves out an action the row cannot take', async () => {
      // Customer 2 is archived, so there is nothing to archive: the entry is absent rather than disabled.
      (inRow('2', '[data-testid="row-more-2"]') as HTMLElement).click();
      host.detectChanges();
      await host.whenStable();
      expect(q('row-menu-archive-2')).toBeNull();
      expect(q('row-menu-export-2')).not.toBeNull();
    });

    it('asks before running a row action that says to ask, and runs nothing when the answer is no', async () => {
      // The same rule the toolbar, the keyboard and the palette follow (row 45): a row's own delete is not a
      // lesser kind of destruction, and it used to happen on the click with no question at all.
      (inRow('1', '[data-testid="row-more-1"]') as HTMLElement).click();
      host.detectChanges();
      await host.whenStable();
      (q('row-menu-archive-1') as HTMLElement).click();
      host.detectChanges();
      await host.whenStable();

      // Named, not a bare "Archive?": over a list of rows that question is unanswerable.
      expect(document.querySelector('[data-testid="confirm-message"]')?.textContent).toContain(
        'Archive Customer 01?',
      );
      expect(ran).toEqual([]);

      (document.querySelector('[data-testid="confirm-keep"]') as HTMLElement).click();
      host.detectChanges();
      await host.whenStable();
      expect(ran).toEqual([]);

      (inRow('1', '[data-testid="row-more-1"]') as HTMLElement).click();
      host.detectChanges();
      await host.whenStable();
      (q('row-menu-archive-1') as HTMLElement).click();
      host.detectChanges();
      await host.whenStable();
      (document.querySelector('[data-testid="confirm-run"]') as HTMLElement).click();
      host.detectChanges();
      await host.whenStable();
      expect(ran).toEqual(['archive:1']);
    });

    it('runs an action with no question straight away', async () => {
      const call = inRow('1', '[data-testid="row-action-call-1"]') as HTMLElement;
      call.click();
      expect(ran).toEqual(['call:1']);
      expect(document.querySelector('[data-testid="confirm-message"]')).toBeNull();
    });

    it('keeps a row control from opening the record', async () => {
      // The row is a link only on its name; a button inside the row must not navigate as well.
      const call = inRow('1', '[data-testid="row-action-call-1"]') as HTMLElement;
      expect(call.closest('a')).toBeNull();
    });
  });
  describe('on a wide window, where the card is measured', () => {
    let host: ComponentFixture<DeclaredHost>;
    let card = 0;
    const factor = signal(1);
    const realObserver = globalThis.ResizeObserver;
    const realWidth = Object.getOwnPropertyDescriptor(Element.prototype, 'clientWidth')!;

    /** The list on a card `width` wide, its first action the rows' next step. */
    async function measured(width: number): Promise<void> {
      card = width;
      host = TestBed.createComponent(DeclaredHost);
      host.componentInstance.descriptor.set({
        ...declared,
        actions: declared.actions!.map((action) =>
          action.id === 'call' ? { ...action, next: () => true } : action,
        ),
      });
      host.detectChanges();
      await host.whenStable();
      host.detectChanges();
    }

    const header = (id: string): string | null =>
      (host.nativeElement.querySelector(`[data-testid="list-header-${id}"]`) as HTMLElement | null)
        ?.style.width ?? null;
    const chooserEntry = (id: string): string => {
      const toggle = host.nativeElement.querySelector(
        `[data-testid="list-column-toggle-${id}"]`,
      ) as HTMLInputElement;
      return toggle.closest('li')?.textContent?.replace(/\s+/g, ' ').trim() ?? '';
    };
    async function openChooser(): Promise<void> {
      (host.nativeElement.querySelector('[data-testid="list-columns"]') as HTMLElement).click();
      host.detectChanges();
      await host.whenStable();
      host.detectChanges();
    }
    const call = (): HTMLElement =>
      host.nativeElement.querySelector('[data-testid="row-action-call-1"]') as HTMLElement;

    beforeEach(() => {
      ran.length = 0;
      // jsdom measures nothing: the card reports the width each case gives it, as soon as it is observed.
      globalThis.ResizeObserver = class {
        constructor(private readonly measure: ResizeObserverCallback) {}
        observe(): void {
          this.measure([], this as unknown as ResizeObserver);
        }
        unobserve(): void {
          // Nothing is kept to let go of.
        }
        disconnect(): void {
          // Nothing is kept to let go of.
        }
      } as unknown as typeof ResizeObserver;
      Object.defineProperty(Element.prototype, 'clientWidth', {
        configurable: true,
        get: () => card,
      });
      TestBed.resetTestingModule();
      TestBed.configureTestingModule({
        imports: [DeclaredHost],
        providers: [
          provideTranslateService({
            lang: 'en',
            loader: provideTranslateLoader(() => new StaticLoader()),
          }),
          provideRouter([]),
          {
            provide: ActivatedRoute,
            useValue: {
              queryParamMap: of(convertToParamMap({})),
              snapshot: { queryParamMap: convertToParamMap({}) },
            },
          },
          { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
          { provide: SettingsFacade, useClass: BrowserStorageSettings },
          { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
          { provide: Session, useValue: { me: () => ({ user: { id: 'u1' } }) } },
          { provide: WINDOW_CLASS, useValue: signal<WindowClass>('expanded') },
          {
            provide: TextFactor,
            useValue: { factor, windowClass: signal<WindowClass>('expanded') },
          },
        ],
      });
    });

    afterEach(() => {
      factor.set(1);
      globalThis.ResizeObserver = realObserver;
      Object.defineProperty(Element.prototype, 'clientWidth', realWidth);
    });

    it('words the next step where every column keeps its own width beside it', async () => {
      // 600 px of columns, and the actions two buttons, « ⋮ » and a word: 256 px.
      await measured(900);
      expect(call().classList).toContain('mat-mdc-button');
      expect(call().textContent).toContain('Call');
      expect(header('balance')).toBe('120px');
    });

    it('draws the next step as an icon before a column gives way, then hides the last column rather than cut one', async () => {
      await measured(700);
      expect(call().classList).toContain('mat-mdc-icon-button');
      expect(call().getAttribute('aria-label')).toBe('Call');
      // 600 px of columns and 152 px of icons on 700: the status goes whole, and every column left keeps its width.
      expect(header('status')).toBeNull();
      expect(header('name')).toBe('160px');
      expect(header('city')).toBe('160px');
      expect(header('balance')).toBe('120px');
      // The chooser keeps it ticked, the person's choice, and says why it is not drawn.
      await openChooser();
      const toggle = host.nativeElement.querySelector(
        '[data-testid="list-column-toggle-status"]',
      ) as HTMLInputElement;
      expect(toggle.checked).toBe(true);
      expect(chooserEntry('status')).toContain('hidden: not enough room');
      expect(chooserEntry('city')).not.toContain('hidden: not enough room');
    });

    // A card 875 px wide at 125 % holds what a 700 px card holds at 100 %: the same column gives way, each drawn larger.
    it('fits the columns on the card in effective pixels', async () => {
      factor.set(1.25);
      await measured(875);
      expect(header('status')).toBeNull();
      expect(header('name')).toBe('200px');
      expect(header('balance')).toBe('150px');
    });

    it('hides the lowest priority first, and never the column the row opens on', async () => {
      card = 500;
      host = TestBed.createComponent(DeclaredHost);
      host.componentInstance.descriptor.set({
        ...declared,
        columns: declared.columns.map((column) =>
          column.id === 'city' ? { ...column, priority: 'low' as const } : column,
        ),
      });
      host.detectChanges();
      await host.whenStable();
      host.detectChanges();
      // 600 px of columns and 152 px of icons on 500: the low city goes first, then the status, the last declared.
      expect(header('city')).toBeNull();
      expect(header('status')).toBeNull();
      expect(header('name')).toBe('160px');
      expect(header('balance')).toBe('120px');
    });

    it('widens a column that wraps from the width it is drawn at, never from its floor', async () => {
      card = 1000;
      host = TestBed.createComponent(DeclaredHost);
      host.componentInstance.descriptor.set({
        ...declared,
        columns: declared.columns.map((column) =>
          column.id === 'name' ? { ...column, wraps: true } : column,
        ),
      });
      host.detectChanges();
      await host.whenStable();
      host.detectChanges();
      const handle = host.nativeElement.querySelector(
        '[data-testid="list-resize-name"]',
      ) as HTMLElement;
      // What the card leaves beside the other columns and the actions goes to the name: wider than its 160 px floor.
      const drawn = Number(handle.getAttribute('aria-valuenow'));
      expect(drawn).toBeGreaterThan(160);
      expect(header('name')).toBe(`${drawn}px`);
      handle.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
      host.detectChanges();
      await host.whenStable();
      host.detectChanges();
      expect(header('name')).toBe(`${drawn + 16}px`);
    });
  });

  describe('selecting rows', () => {
    let host: ComponentFixture<SelectHost>;

    async function mountSelecting(windowClass: WindowClass): Promise<void> {
      ran.length = 0;
      TestBed.resetTestingModule();
      TestBed.configureTestingModule({
        imports: [SelectHost],
        providers: [
          provideTranslateService({
            lang: 'en',
            loader: provideTranslateLoader(() => new StaticLoader()),
          }),
          provideRouter([]),
          {
            provide: ActivatedRoute,
            useValue: {
              queryParamMap: of(convertToParamMap({})),
              snapshot: { queryParamMap: convertToParamMap({}) },
            },
          },
          { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
          { provide: SettingsFacade, useClass: BrowserStorageSettings },
          { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
          { provide: Session, useValue: { me: () => ({ user: { id: 'u1' } }) } },
          { provide: WINDOW_CLASS, useValue: signal<WindowClass>(windowClass) },
        ],
      });
      host = TestBed.createComponent(SelectHost);
      await stable();
    }

    async function stable(): Promise<void> {
      host.detectChanges();
      await host.whenStable();
      host.detectChanges();
    }

    const el = (testId: string): HTMLElement | null =>
      host.nativeElement.querySelector(`[data-testid="${testId}"]`);
    const box = (testId: string): HTMLInputElement =>
      el(testId)!.querySelector('input[type="checkbox"]') as HTMLInputElement;
    async function tick(testId: string): Promise<void> {
      box(testId).click();
      await stable();
    }
    const selected = (): readonly string[] => host.componentInstance.selected();

    describe('on a wide window', () => {
      beforeEach(async () => mountSelecting('expanded'));

      it('leads each row with a box named after its record, and leaves a list that declares no selection alone', async () => {
        expect(box('list-select-row-1').getAttribute('aria-label')).toBe('Select Customer 01');
        expect(
          host.nativeElement.querySelector('tr [data-testid="list-select-row-1"]')?.closest('td'),
        ).toBe(host.nativeElement.querySelector('tbody tr:first-child td:first-child'));
        expect(el('list-selection')).toBeNull();
      });

      it("selects the rows ticked, says how many in a bar that takes the toolbar's place, and clears them", async () => {
        await tick('list-select-row-2');
        await tick('list-select-row-4');
        expect(selected()).toEqual(['2', '4']);
        expect(el('list-selection')?.textContent).toContain('2 selected');
        expect(el('list-filter')).toBeNull();
        // Ticking never opens: the row's link is still where it was, and nothing navigated.
        expect(el('list-link-2')).not.toBeNull();

        await tick('list-select-row-2');
        expect(selected()).toEqual(['4']);

        el('list-selection-clear')!.click();
        await stable();
        expect(selected()).toEqual([]);
        expect(el('list-selection')).toBeNull();
        expect(el('list-filter')).not.toBeNull();
        // The bar it was in is gone: the focus goes to the page's box, not to the body.
        expect(document.activeElement).toBe(box('list-select-page'));
      });

      it('draws what the screen offers on the selected rows in the bar, before its close, and only while rows are selected', async () => {
        expect(el('host-bulk')).toBeNull();

        await tick('list-select-row-3');
        const bar = el('list-selection')!;
        expect(bar.contains(el('host-bulk'))).toBe(true);
        expect(el('host-bulk')!.textContent).toContain('Act on 1');
        const order = [...bar.querySelectorAll('[data-testid]')].map((each) =>
          each.getAttribute('data-testid'),
        );
        expect(order.indexOf('host-bulk')).toBeGreaterThan(order.indexOf('list-selection-count'));
        expect(order.indexOf('host-bulk')).toBeLessThan(order.indexOf('list-selection-clear'));

        el('list-selection-clear')!.click();
        await stable();
        expect(el('host-bulk')).toBeNull();
      });

      it("ticks the page's rows from the header box, half-ticked while only some are, and never another page's", async () => {
        await tick('list-select-row-1');
        expect(box('list-select-page').indeterminate).toBe(true);
        expect(box('list-select-page').getAttribute('aria-label')).toBe('Select this page');

        await tick('list-select-page');
        expect(selected()).toEqual(['1', '2', '3', '4', '5', '6', '7', '8', '9', '10']);
        expect(box('list-select-page').checked).toBe(true);

        await tick('list-select-page');
        expect(selected()).toEqual([]);
      });

      it('lets the selection go when another page is shown, and keeps the words and filters behind the bar meanwhile', async () => {
        await tick('list-select-row-1');
        // What is selected cannot be narrowed away unseen: the search and the filters wait behind the bar.
        expect(el('list-filter')).toBeNull();
        expect(el('list-facet-status')).toBeNull();
        (
          host.nativeElement.querySelector('.mat-mdc-paginator-navigation-next') as HTMLElement
        ).click();
        await stable();
        expect(selected()).toEqual([]);
        expect(el('list-select-row-11')).not.toBeNull();
      });

      it('lets the selection go when the order changes, though the rows selected are still on the page', async () => {
        await tick('list-select-row-1');
        // Row 1 holds the lowest balance: sorted by balance it stays first, still on screen.
        (el('list-header-balance') as HTMLElement).click();
        await stable();
        expect(el('list-select-row-1')).not.toBeNull();
        expect(selected()).toEqual([]);
      });

      it('keeps the selection through a reload that answers the same rows, and drops a row that left once it has', async () => {
        await tick('list-select-row-2');
        await tick('list-select-row-3');

        host.componentInstance.loading.set(true);
        host.componentInstance.rows.set(all.map((row) => ({ ...row })));
        await stable();
        expect(selected()).toEqual(['2', '3']);

        host.componentInstance.rows.set(all.filter((row) => row.id !== '3'));
        await stable();
        // Still reading: a row missing from a page being read is not yet a row that left.
        expect(selected()).toEqual(['2', '3']);

        host.componentInstance.loading.set(false);
        await stable();
        expect(selected()).toEqual(['2']);
      });

      it("greys the rows' own actions while rows are selected, the record's link staying", async () => {
        await tick('list-select-row-1');
        expect((el('row-action-call-2') as HTMLButtonElement).disabled).toBe(true);
        expect((el('row-more-2') as HTMLButtonElement).disabled).toBe(true);
        expect(el('list-link-2')?.getAttribute('href')).toBe('/customers/2');

        el('list-selection-clear')!.click();
        await stable();
        expect((el('row-action-call-2') as HTMLButtonElement).disabled).toBe(false);
      });

      it('clears the selection on Escape inside the list, and lets Escape through when nothing is selected', async () => {
        const passed: KeyboardEvent[] = [];
        const listen = (event: Event) => passed.push(event as KeyboardEvent);
        document.addEventListener('keydown', listen);
        try {
          await tick('list-select-row-1');
          box('list-select-row-1').dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
          );
          await stable();
          expect(selected()).toEqual([]);
          // Taken: the sheet or the sidebar behind the list must not close on the same key.
          expect(passed).toHaveLength(0);

          box('list-select-row-1').dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
          );
          expect(passed).toHaveLength(1);
        } finally {
          document.removeEventListener('keydown', listen);
        }
      });
    });

    describe('on a phone', () => {
      beforeEach(async () => mountSelecting('compact'));

      const card = (id: string): HTMLElement =>
        host.nativeElement.querySelector(`[data-testid="customer-${id}"]`) as HTMLElement;

      it('shows no box until « Select » is pressed, then one per card and the bar', async () => {
        expect(el('list-select-row-1')).toBeNull();
        el('list-select-mode')!.click();
        await stable();
        expect(card('1').querySelector('[data-testid="list-select-row-1"]')).not.toBeNull();
        expect(el('list-selection')?.textContent).toContain('0 selected');

        await tick('list-select-row-1');
        expect(selected()).toEqual(['1']);

        el('list-selection-clear')!.click();
        await stable();
        expect(selected()).toEqual([]);
        expect(el('list-select-row-1')).toBeNull();
        expect(document.activeElement).toBe(el('list-select-mode'));
      });

      it('starts a selection on a long press of a card, and the release does not open the record', async () => {
        vi.useFakeTimers();
        try {
          const link = card('2').querySelector('a[data-testid="list-link-2"]') as HTMLElement;
          const opened: string[] = [];
          link.addEventListener('click', () => opened.push('2'));
          link.dispatchEvent(
            new PointerEvent('pointerdown', {
              bubbles: true,
              pointerType: 'touch',
              clientX: 10,
              clientY: 10,
            }),
          );
          vi.advanceTimersByTime(600);
          host.detectChanges();
          expect(selected()).toEqual(['2']);
          const menu = new MouseEvent('contextmenu', { bubbles: true, cancelable: true });
          link.dispatchEvent(menu);
          // The browser's own menu for the link would sit over the cards.
          expect(menu.defaultPrevented).toBe(true);
          link.dispatchEvent(
            new PointerEvent('pointerup', { bubbles: true, pointerType: 'touch' }),
          );
          link.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
          expect(opened).toEqual([]);
        } finally {
          vi.useRealTimers();
        }
      });

      it('does not select on a press that moves, as a scroll does, or that is let go early', async () => {
        vi.useFakeTimers();
        try {
          const link = card('2').querySelector('a[data-testid="list-link-2"]') as HTMLElement;
          link.dispatchEvent(
            new PointerEvent('pointerdown', {
              bubbles: true,
              pointerType: 'touch',
              clientX: 10,
              clientY: 10,
            }),
          );
          link.dispatchEvent(
            new PointerEvent('pointermove', {
              bubbles: true,
              pointerType: 'touch',
              clientX: 10,
              clientY: 40,
            }),
          );
          vi.advanceTimersByTime(600);
          link.dispatchEvent(
            new PointerEvent('pointerdown', {
              bubbles: true,
              pointerType: 'touch',
              clientX: 10,
              clientY: 10,
            }),
          );
          vi.advanceTimersByTime(200);
          link.dispatchEvent(
            new PointerEvent('pointerup', { bubbles: true, pointerType: 'touch' }),
          );
          vi.advanceTimersByTime(600);
          host.detectChanges();
          expect(selected()).toEqual([]);
        } finally {
          vi.useRealTimers();
        }
      });
    });
  });

  describe('on a phone, where a table cannot be read', () => {
    let host: ComponentFixture<DeclaredHost>;

    beforeEach(async () => {
      ran.length = 0;
      TestBed.resetTestingModule();
      TestBed.configureTestingModule({
        imports: [DeclaredHost],
        providers: [
          provideTranslateService({
            lang: 'en',
            loader: provideTranslateLoader(() => new StaticLoader()),
          }),
          provideRouter([]),
          {
            provide: ActivatedRoute,
            useValue: {
              queryParamMap: of(convertToParamMap({})),
              snapshot: { queryParamMap: convertToParamMap({}) },
            },
          },
          { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
          { provide: SettingsFacade, useClass: BrowserStorageSettings },
          { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
          { provide: Session, useValue: { me: () => ({ user: { id: 'u1' } }) } },
          { provide: WINDOW_CLASS, useValue: signal<WindowClass>('compact') },
        ],
      });
      host = TestBed.createComponent(DeclaredHost);
      host.detectChanges();
      await host.whenStable();
      host.detectChanges();
    });

    const card = (id: string): HTMLElement | null =>
      host.nativeElement.querySelector(`[data-testid="customer-${id}"]`);

    it('lays each row out as a card instead of a table row', () => {
      // A table 752 px wide in a 390 px window is read by scrolling sideways, which is how the columns that matter
      // end up off screen. Below 600 px the same rows are cards, one under the other, and nothing scrolls sideways.
      expect(host.nativeElement.querySelector('table')).toBeNull();
      expect(host.nativeElement.querySelector('[data-testid="list-cards"]')).not.toBeNull();
      expect(card('1')?.tagName).not.toBe('TR');
    });

    it('keeps the row test id, its link and its actions exactly as the table had them', async () => {
      // Every screen's own specs and scenarios find a row by this id; a phone must not be a second vocabulary.
      expect(card('1')).not.toBeNull();
      const link = card('1')!.querySelector('a[data-testid="list-link-1"]') as HTMLElement | null;
      expect(link?.getAttribute('href')).toBe('/customers/1');

      (card('2')!.querySelector('[data-testid="row-action-call-2"]') as HTMLElement).click();
      expect(ran).toEqual(['call:2']);
      expect(card('2')!.querySelector('[data-testid="row-more-2"]')).not.toBeNull();
    });

    it("words a row's next step at the card's foot, where the title keeps the head", async () => {
      // A phone card has the width a table row shares among its columns: the step a person takes next is written
      // out under the values, once, and the head keeps only its icons and « ⋮ ».
      host.componentInstance.descriptor.set({
        ...declared,
        actions: declared.actions!.map((action) =>
          action.id === 'call' ? { ...action, next: (row) => row.id === '1' } : action,
        ),
      });
      host.detectChanges();
      await host.whenStable();
      host.detectChanges();

      const steps = card('1')!.querySelectorAll('[data-testid="row-action-call-1"]');
      expect(steps).toHaveLength(1);
      const step = steps[0] as HTMLElement;
      expect(step.classList).toContain('mat-mdc-button');
      expect(step.textContent).toContain('Call');
      expect(step.closest('[data-testid="list-card-next-1"]')).not.toBeNull();
      expect(
        card('1')!.querySelector('[data-testid="row-more-1"]')?.closest('.twes-list-card-head'),
      ).not.toBeNull();
      step.click();
      expect(ran).toContain('call:1');

      // A row whose next step is another keeps the action as an icon in its head, and has no foot.
      const other = card('2')!.querySelector('[data-testid="row-action-call-2"]') as HTMLElement;
      expect(other.classList).toContain('mat-mdc-icon-button');
      expect(other.closest('.twes-list-card-head')).not.toBeNull();
      expect(card('2')!.querySelector('[data-testid="list-card-next-2"]')).toBeNull();
    });

    it('names every value it shows, since a card has no header row to read it from', () => {
      // A cell under a column header needs no label; the same cell in a card does, or "Sfax" says nothing.
      const pairs = card('1')!.querySelectorAll('[data-testid^="list-card-value-"]');
      expect(pairs.length).toBeGreaterThan(0);
      for (const value of Array.from(pairs)) {
        const id = value.getAttribute('data-testid')!.replace('list-card-value-', '');
        expect(card('1')!.querySelector(`[data-testid="list-card-label-${id}"]`)).not.toBeNull();
      }
    });

    it('leaves out a field the row has nothing in, or that its column says the row does not show', async () => {
      // A label with nothing under it (« Échéance » on a credit note, « Lot » on goods kept by none) reads as missing data.
      host.componentInstance.descriptor.set({
        ...declared,
        columns: declared.columns.map((column) =>
          column.id === 'city'
            ? { ...column, value: (row: Customer) => (row.city === 'Sfax' ? '' : row.city) }
            : column.id === 'balance'
              ? { ...column, shown: (row: Customer) => row.status === 'active' }
              : column,
        ),
      });
      host.detectChanges();
      await host.whenStable();
      host.detectChanges();

      expect(card('1')!.querySelector('[data-testid="list-card-label-city"]')).toBeNull();
      expect(card('1')!.querySelector('[data-testid="list-card-value-balance"]')).not.toBeNull();
      expect(
        card('2')!.querySelector('[data-testid="list-card-value-city"]')?.textContent,
      ).toContain('Paris');
      expect(card('2')!.querySelector('[data-testid="list-card-label-balance"]')).toBeNull();
      expect(card('1')!.querySelector('[data-testid="list-card-label-status"]')).not.toBeNull();
    });

    it('leads with the column that names the record, and does not repeat it below', () => {
      expect(card('1')?.querySelector('[data-testid="list-card-title-1"]')?.textContent).toContain(
        'Customer 01',
      );
      expect(card('1')?.querySelector('[data-testid="list-card-value-name"]')).toBeNull();
    });
  });
});
