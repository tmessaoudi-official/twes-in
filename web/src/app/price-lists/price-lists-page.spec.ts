// SPDX-License-Identifier: AGPL-3.0-or-later

import { announceSaved } from '../shared/testing/live';
import { computed, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import { PRESENTATION } from '../shared/settings/settings-registry';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { Session } from '../shared/session/session';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { Feedback } from '../shared/feedback/feedback';
import { provideQuietFeedback, RecordedFeedback } from '../shared/testing/feedback';
import { RecordDeletes } from '../shared/records/record-deletes';
import { PriceListsFacade } from './price-lists-facade';
import { LastPress } from '../shared/a11y/last-press';
import { PriceListsPage } from './price-lists-page';
import type { ProductFigures } from './price-lists-figures';
import type { PriceListRow } from './price-lists-types';
import type { FieldRefusal } from '../shared/form/field-refusals';
import type { UnreadPart } from '../shared/errors/unknown-refusal';
import type { CustomerGroupRow } from '../customers/customers-types';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      live: { theirs: 'Leur version : {{value}}.' },
      price_lists: {
        scopes: {
          everyone: 'Tous les clients',
          group: 'Un groupe de clients',
          customer: 'Un client',
        },
        always: 'Toujours',
        validity: {
          between: 'du {{from}} au {{to}}',
          from: 'à partir du {{from}}',
          until: 'jusqu’au {{to}}',
        },
        active: 'Actif',
        inactive: 'Désactivé',
        errors: { invalid: 'Le tarif est refusé.' },
        prices: {
          figures: 'Prix actuel {{shelf}} · {{change}}',
          figures_cost: 'Prix actuel {{shelf}} · coût {{cost}} · marge {{margin}} · {{change}}',
          figures_cost_markup:
            'Prix actuel {{shelf}} · coût {{cost}} · majoration {{margin}} · {{change}}',
          below_cost: 'Sous le coût',
        },
      },
      import: {
        rejections: {
          last_day_before_first: 'Le dernier jour vient le premier jour ou après.',
          quantity_priced_twice: 'Ce produit a déjà un prix à partir de cette quantité.',
          invalid_price: 'Prix refusé.',
          name_taken: 'Ce nom est déjà pris ici.',
        },
      },
    });
  }
}

const everyone: PriceListRow = {
  id: 'l1',
  name: 'Public',
  customerGroupId: null,
  customerId: null,
  validFrom: null,
  validTo: null,
  isActive: true,
  itemCount: 0,
  version: 1,
  items: null,
};
const revendeurs: CustomerGroupRow = {
  id: 'g1',
  name: 'Revendeurs',
  description: null,
  customerCount: 3,
  version: 1,
};

const wholesale: PriceListRow = {
  ...everyone,
  id: 'l2',
  name: 'Gros',
  customerGroupId: 'g1',
  validFrom: '2026-01-01',
  validTo: '2026-12-31',
  itemCount: 1,
  version: 4,
};

/** A change to save: the bar offers its save once something differs from what is saved. */
function switchActive(query: <T extends HTMLElement>(id: string) => T | null): void {
  query('price-list-active')!.querySelector<HTMLButtonElement>('button')!.click();
}

describe('PriceListsPage', () => {
  const lists = signal<readonly PriceListRow[]>([everyone, wholesale]);
  const busy = signal(false);
  const error = signal<string | null>(null);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const unreadParts = signal<readonly UnreadPart[]>([]);
  const groups = signal<readonly CustomerGroupRow[]>([revendeurs]);
  const held = signal<(permission: string) => boolean>(() => true);
  const figures = signal<ReadonlyMap<string, ProductFigures>>(new Map());
  const facade = {
    lists: lists.asReadonly(),
    groups: groups.asReadonly(),
    busy: busy.asReadonly(),
    error: error.asReadonly(),
    readFailed: computed(() => error() !== null),
    refusals: refusals.asReadonly(),
    unreadParts: unreadParts.asReadonly(),
    figures: figures.asReadonly(),
    loadFigures: vi.fn(),
    load: vi.fn(),
    open: vi.fn(),
    // The open list read again, which answers what opening it does.
    openAgain: (companyId: string, id: string): unknown => facade.open(companyId, id),
    create: vi.fn(),
    revise: vi.fn(),
    clearError: vi.fn(),
    pickProducts: vi.fn(async () => [{ id: 'p1', code: 'REF-1', name: 'Stylo' }]),
    pickCustomers: vi.fn(async () => []),
    pickCustomerIds: vi.fn(async () => []),
  };

  const deletes = { remove: vi.fn() };

  beforeEach(async () => {
    deletes.remove.mockReset().mockResolvedValue(true);
    Object.values(facade)
      .filter((value) => typeof value === 'function' && 'mockReset' in value)
      .forEach((fn) => (fn as ReturnType<typeof vi.fn>).mockReset().mockResolvedValue(true));
    facade.revise.mockResolvedValue('saved');
    facade.pickProducts.mockResolvedValue([{ id: 'p1', code: 'REF-1', name: 'Stylo' }]);
    facade.pickCustomers.mockResolvedValue([]);
    facade.pickCustomerIds.mockResolvedValue([]);
    lists.set([everyone, wholesale]);
    unreadParts.set([]);
    groups.set([revendeurs]);
    figures.set(new Map());
    held.set(() => true);
    await TestBed.configureTestingModule({
      imports: [PriceListsPage],
      providers: [
        provideRouter([]),
        ...provideQuietFeedback(),
        { provide: PriceListsFacade, useValue: facade },
        { provide: RecordDeletes, useValue: deletes },
        {
          provide: AuthFacade,
          useValue: {
            me: () => ({
              user: { id: 'u1' },
              company: { id: 'c1', name: 'Acme', currency: 'TND' },
            }),
            hasPermission: (permission: string) => held()(permission),
          },
        },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    }).compileComponents();
  });

  async function render() {
    const fixture = TestBed.createComponent(PriceListsPage);
    await fixture.whenStable();
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const query = <T extends HTMLElement>(id: string) =>
      el.querySelector<T>(`[data-testid="${id}"]`);
    const settle = async () => {
      fixture.detectChanges();
      // The editor opens a turn after the press: what is typed in the one it replaces may be asked about first.
      await new Promise((resolve) => setTimeout(resolve));
      await fixture.whenStable();
      fixture.detectChanges();
    };
    return { fixture, query, settle };
  }

  it('loads the lists of the working company and shows who each is for and when', async () => {
    const { query } = await render();

    expect(facade.load).toHaveBeenCalledWith('c1');
    expect(query('price-list-Public')!.textContent).toContain('Tous les clients');
    expect(query('price-list-Public')!.textContent).toContain('Toujours');
    const line = query('price-list-Gros')!.textContent!.replace(/\s+/g, ' ');
    expect(line).toContain('Un groupe de clients · Revendeurs');
    expect(line).toContain('du 01/01/2026 au 31/12/2026');
  });

  it('says a period left open at one end as the end it has', async () => {
    lists.set([
      { ...everyone, validFrom: '2026-01-05', validTo: null },
      { ...wholesale, validFrom: null, validTo: '2026-02-28' },
    ]);
    const { query } = await render();

    expect(query('price-list-Public')!.textContent).toContain('à partir du 05/01/2026');
    expect(query('price-list-Gros')!.textContent).toContain('jusqu’au 28/02/2026');
  });

  it('keeps the lists when the customer groups could not be read, naming them under the title', async () => {
    unreadParts.set([{ unread: 'customer_groups', code: 'not_found' }]);
    const { query } = await render();

    expect(query('price-list-Public')!.textContent).toContain('Tous les clients');
    expect(query('price-lists-unread-customer_groups')?.textContent?.trim()).toBe(
      'unread.customer_groups',
    );
    expect(query('price-lists-error')).toBeNull();
  });

  // Audit 2026-10-06, C-7: a list a teammate changes elsewhere is read again here.
  it('reads the lists again when a teammate changes one', async () => {
    await render();
    facade.load.mockClear();

    await announceSaved('price_list', 'l9');

    expect(facade.load).toHaveBeenCalledWith('c1');
  });

  // The price, the cost and the loss said beside each price are the product's: a receipt moves them at any moment.
  it('reads the figures of the open list’s products again when one changes', async () => {
    facade.open.mockResolvedValue({
      ...wholesale,
      items: [
        {
          productId: 'p1',
          productReference: 'REF-1',
          productName: 'Stylo',
          minQuantity: '1.000',
          unitPriceNet: '6.0000',
        },
      ],
    });
    const { query, settle } = await render();
    await announceSaved('product', 'p1');
    expect(facade.loadFigures).not.toHaveBeenCalled();

    query<HTMLButtonElement>('row-action-edit-l2')!.click();
    await settle();
    expect(facade.loadFigures).toHaveBeenCalledExactlyOnceWith('c1', ['p1']);
    facade.load.mockClear();
    facade.loadFigures.mockClear();
    await announceSaved('product', 'p1');

    expect(facade.loadFigures).toHaveBeenCalledExactlyOnceWith('c1', ['p1']);
    expect(facade.load).not.toHaveBeenCalled();

    // Closed, the editor shows no price whose figures could be stale.
    query<HTMLButtonElement>('price-list-cancel')!.click();
    await settle();
    facade.loadFigures.mockClear();
    await announceSaved('product', 'p1');
    expect(facade.loadFigures).not.toHaveBeenCalled();
  });

  // A group renamed elsewhere changes the scope a list shows: its name is read again (S5.27d lf-stale).
  it('reads the groups again when a teammate renames one', async () => {
    await render();
    facade.load.mockClear();

    await announceSaved('customer_group', 'g1');

    expect(facade.load).toHaveBeenCalledWith('c1');
  });

  /** Opens a row's action, from the row or from its « ⋮ », whichever the width left it in. */
  async function rowAction(id: string, rowId: string, settle: () => Promise<void>): Promise<void> {
    const anywhere = (testId: string) =>
      document.querySelector<HTMLElement>(`[data-testid="${testId}"]`);
    const button = anywhere(`row-action-${id}-${rowId}`);
    if (button !== null) {
      button.click();
    } else {
      anywhere(`row-more-${rowId}`)!.click();
      await settle();
      anywhere(`row-menu-${id}-${rowId}`)!.click();
    }
    await settle();
  }

  it('deletes a list asking nothing, named by its name, as a record the toast takes back', async () => {
    const { settle } = await render();

    await rowAction('delete', 'l2', settle);

    expect(document.querySelector('[data-testid="confirm-run"]')).toBeNull();
    expect(deletes.remove).toHaveBeenCalledWith('c1', 'price_list', [{ id: 'l2', label: 'Gros' }]);
  });

  // A save from there would be refused, the list being no more.
  it('closes the editor of a list deleted from its own row, and leaves another’s open', async () => {
    facade.open.mockResolvedValue({ ...wholesale, items: [] });
    const { query, settle } = await render();
    await rowAction('edit', 'l2', settle);

    await rowAction('delete', 'l1', settle);
    expect(query('price-list-form')).not.toBeNull();

    await rowAction('delete', 'l2', settle);
    expect(query('price-list-form')).toBeNull();
  });

  it('offers no way to add a list to someone who may not write', async () => {
    held.set(() => false);

    const { query } = await render();

    expect(query('price-list-add')).toBeNull();
  });

  it('offers no delete to whoever may remove products but not change them, since only a writer takes one back', async () => {
    held.set((permission) => permission !== 'product.write');

    const { query } = await render();

    expect(query('price-list-Gros')).not.toBeNull();
    expect(query('row-more-l2')).toBeNull();
    expect(query('row-action-delete-l2')).toBeNull();
  });

  it('puts the cursor in the name when « Ajouter » opened the editor, as every editor a press opens', async () => {
    TestBed.inject(LastPress);
    const { fixture, query, settle } = await render();
    document.body.appendChild(fixture.nativeElement as HTMLElement);

    // Focused before the press, as a keyboard or a click leaves it; the button leaves the screen as the editor opens.
    query<HTMLButtonElement>('price-list-add')!.focus();
    query<HTMLButtonElement>('price-list-add')!.click();
    await settle();

    expect(document.activeElement?.getAttribute('data-testid')).toBe('price-list-name');
    (fixture.nativeElement as HTMLElement).remove();
  });

  // Two « Modifier » in a row: the first list's answer landing last put its name and prices over the second's id.
  it('opens the list pressed last, and saves its own values, whichever answers last', async () => {
    const vip: PriceListRow = { ...everyone, id: 'l3', name: 'VIP', customerId: 'k1', version: 7 };
    lists.set([vip, wholesale]);
    let names: (rows: never[]) => void = () => undefined;
    facade.pickCustomerIds.mockReturnValueOnce(new Promise((resolve) => (names = resolve)));
    facade.open.mockImplementation(async (_company: string, id: string) =>
      id === 'l3' ? { ...vip, items: [] } : { ...wholesale, items: [] },
    );
    const { query, settle } = await render();

    await rowAction('edit', 'l3', settle);
    await rowAction('edit', 'l2', settle);
    names([]);
    await settle();

    expect(query<HTMLInputElement>('price-list-name')!.value).toBe('Gros');
    switchActive(query);
    await settle();
    query<HTMLButtonElement>('price-list-save')!.click();
    await settle();
    expect(facade.revise).toHaveBeenCalledWith(
      'c1',
      'l2',
      expect.objectContaining({ name: 'Gros', customerId: null }),
      4,
    );
  });

  it('keeps the new list being written when one pressed before it answers late', async () => {
    let late: (row: PriceListRow) => void = () => undefined;
    facade.open.mockReturnValueOnce(new Promise((resolve) => (late = resolve)));
    const { query, settle } = await render();

    await rowAction('edit', 'l2', settle);
    query<HTMLButtonElement>('price-list-add')!.click();
    await settle();
    late({ ...wholesale, items: [] });
    await settle();

    expect(query<HTMLInputElement>('price-list-name')!.value).toBe('');
  });

  it('creates a list for everyone with a price row and says it was saved', async () => {
    const { query, settle } = await render();

    query<HTMLButtonElement>('price-list-add')!.click();
    await settle();
    const name = query<HTMLInputElement>('price-list-name')!;
    name.value = 'Promo';
    name.dispatchEvent(new Event('input'));
    query<HTMLButtonElement>('price-row-add')!.click();
    await settle();
    const price = query<HTMLInputElement>('price-row-0-price')!;
    price.value = '9.5';
    price.dispatchEvent(new Event('input'));
    await settle();
    query<HTMLButtonElement>('price-list-save')!.click();
    await settle();

    expect(facade.create).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({
        name: 'Promo',
        customerGroupId: null,
        customerId: null,
        validFrom: null,
        validTo: null,
        isActive: true,
        items: [expect.objectContaining({ productId: '', unitPriceNet: '9.5' })],
      }),
    );
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([
      { kind: 'success', key: 'price_lists.saved', params: undefined },
    ]);
    expect(query('price-list-form')).toBeNull();
  });

  it('takes the validity days as typed in the company format, sends them as ISO, and refuses what is not a day', async () => {
    const { query, settle } = await render();

    query<HTMLButtonElement>('price-list-add')!.click();
    await settle();
    const name = query<HTMLInputElement>('price-list-name')!;
    name.value = 'Soldes';
    name.dispatchEvent(new Event('input'));
    const from = query<HTMLInputElement>('price-list-from')!;
    from.value = '31/02/2026';
    from.dispatchEvent(new Event('input'));
    query<HTMLButtonElement>('price-row-add')!.click();
    await settle();
    query<HTMLButtonElement>('price-list-save')!.click();
    await settle();
    expect(facade.create).not.toHaveBeenCalled();

    from.value = '5/1/2027';
    from.dispatchEvent(new Event('input'));
    await settle();
    query<HTMLButtonElement>('price-list-save')!.click();
    await settle();
    expect(facade.create).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ validFrom: '2027-01-05', validTo: null }),
    );
  });

  it('creates a list for a customer group, chosen from the groups the company has', async () => {
    const { query, settle } = await render();

    query<HTMLButtonElement>('price-list-add')!.click();
    await settle();
    const name = query<HTMLInputElement>('price-list-name')!;
    name.value = 'Revendeurs été';
    name.dispatchEvent(new Event('input'));
    query('price-list-scope')!.click();
    await settle();
    document.body
      .querySelector<HTMLElement>('[data-testid="price-list-scope-option-group"]')!
      .click();
    await settle();
    expect(query('price-list-group')).not.toBeNull();
    query('price-list-group')!.click();
    await settle();
    document.body.querySelector<HTMLElement>('[data-testid="price-list-group-option-g1"]')!.click();
    await settle();
    query<HTMLButtonElement>('price-row-add')!.click();
    await settle();
    const price = query<HTMLInputElement>('price-row-0-price')!;
    price.value = '8';
    price.dispatchEvent(new Event('input'));
    await settle();
    query<HTMLButtonElement>('price-list-save')!.click();
    await settle();

    expect(facade.create).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ name: 'Revendeurs été', customerGroupId: 'g1', customerId: null }),
    );
  });

  // A list for « a client » or « a group » naming none was saved for every client, at a price meant for one.
  it.each([
    ['customer', 'price-list-customer'],
    ['group', 'price-list-group'],
  ])(
    'refuses to save a list for a %s nobody chose, saying so under the choice',
    async (scope, field) => {
      const { fixture, query, settle } = await render();
      document.body.appendChild(fixture.nativeElement as HTMLElement);
      query<HTMLButtonElement>('price-list-add')!.click();
      await settle();
      const name = query<HTMLInputElement>('price-list-name')!;
      name.value = 'Remise Trabelsi';
      name.dispatchEvent(new Event('input'));
      query('price-list-scope')!.click();
      await settle();
      document.body
        .querySelector<HTMLElement>(`[data-testid="price-list-scope-option-${scope}"]`)!
        .click();
      await settle();

      query<HTMLButtonElement>('price-list-save')!.click();
      await settle();
      expect(facade.create).not.toHaveBeenCalled();
      expect(query(`${field}-error`)?.textContent.trim()).toBe('form.errors.required');
      const chosen = query(field)!;
      expect(chosen.getAttribute('aria-invalid')).toBe('true');
      expect(chosen === document.activeElement || chosen.contains(document.activeElement)).toBe(
        true,
      );

      // Back on every client, nothing is left to choose and nothing refuses the save.
      query('price-list-scope')!.click();
      await settle();
      document.body
        .querySelector<HTMLElement>('[data-testid="price-list-scope-option-everyone"]')!
        .click();
      await settle();
      query<HTMLButtonElement>('price-list-save')!.click();
      await settle();
      expect(facade.create).toHaveBeenCalledWith(
        'c1',
        expect.objectContaining({ customerGroupId: null, customerId: null }),
      );
      (fixture.nativeElement as HTMLElement).remove();
    },
  );

  // A refusal said only by an untouched field: an emptied name saved nothing and said nothing under the name.
  it('says an emptied name is needed under its field, puts the cursor there and saves nothing', async () => {
    facade.open.mockResolvedValue({ ...wholesale, items: [] });
    const { query, settle } = await render();
    query<HTMLButtonElement>('row-action-edit-l2')!.click();
    await settle();

    const name = query<HTMLInputElement>('price-list-name')!;
    name.value = '';
    name.dispatchEvent(new Event('input'));
    await settle();
    query<HTMLButtonElement>('price-list-save')!.click();
    await settle();

    expect(facade.revise).not.toHaveBeenCalled();
    expect(query('price-list-name-error')?.textContent).toContain('form.errors.required');
    expect(document.activeElement).toBe(name);
  });

  it('says a name past what the API keeps with its count under the field, and saves nothing', async () => {
    facade.open.mockResolvedValue({ ...wholesale, items: [] });
    const { query, settle } = await render();
    query<HTMLButtonElement>('row-action-edit-l2')!.click();
    await settle();

    const name = query<HTMLInputElement>('price-list-name')!;
    name.value = 'a'.repeat(121);
    name.dispatchEvent(new Event('input'));
    await settle();
    query<HTMLButtonElement>('price-list-save')!.click();
    await settle();

    expect(facade.revise).not.toHaveBeenCalled();
    const said = query('price-list-name-error')?.textContent ?? '';
    expect(said).toContain('form.errors.max_length');
    expect(said).toContain('121 / 120');
    expect(name.value).toHaveLength(121);
  });

  it('sends a list back with its group while the customer groups could not be read', async () => {
    groups.set([]);
    unreadParts.set([{ unread: 'customer_groups', code: 'not_found' }]);
    facade.open.mockResolvedValue({ ...wholesale, items: [] });
    const { query, settle } = await render();

    query<HTMLButtonElement>('row-action-edit-l2')!.click();
    await settle();
    switchActive(query);
    await settle();
    query<HTMLButtonElement>('price-list-save')!.click();
    await settle();

    expect(facade.revise).toHaveBeenCalledWith(
      'c1',
      'l2',
      expect.objectContaining({ customerGroupId: 'g1' }),
      4,
    );
  });

  it('opens a list with the prices it holds and sends the whole list back, its group kept', async () => {
    facade.open.mockResolvedValue({
      ...wholesale,
      items: [
        {
          productId: 'p1',
          productReference: 'REF-1',
          productName: 'Stylo',
          minQuantity: '10.000',
          unitPriceNet: '0.9000',
        },
      ],
    });
    const { query, settle } = await render();

    query<HTMLButtonElement>('row-action-edit-l2')!.click();
    await settle();

    expect(facade.open).toHaveBeenCalledWith('c1', 'l2');
    expect(query<HTMLInputElement>('price-list-name')!.value).toBe('Gros');
    expect(query('price-row-0')).not.toBeNull();
    switchActive(query);
    await settle();
    query<HTMLButtonElement>('price-list-save')!.click();
    await settle();

    expect(facade.revise).toHaveBeenCalledWith(
      'c1',
      'l2',
      expect.objectContaining({
        customerGroupId: 'g1',
        validFrom: '2026-01-01',
        validTo: '2026-12-31',
        items: [
          expect.objectContaining({
            productId: 'p1',
            minQuantity: '10',
            unitPriceNet: '0.900',
          }),
        ],
      }),
      4,
    );
  });

  describe('while another person saves the open list', () => {
    const pen = {
      productId: 'p1',
      productReference: 'REF-1',
      productName: 'Stylo',
      minQuantity: '10.000',
      unitPriceNet: '0.9000',
    };
    const opened: PriceListRow = { ...wholesale, items: [pen] };

    async function openWholesale() {
      facade.open.mockResolvedValue(opened);
      const page = await render();
      page.query<HTMLButtonElement>('row-action-edit-l2')!.click();
      await page.settle();
      return page;
    }

    function type(input: HTMLInputElement, value: string) {
      input.value = value;
      input.dispatchEvent(new Event('input'));
    }

    async function theySave(list: PriceListRow, settle: () => Promise<void>) {
      facade.open.mockResolvedValue(list);
      await announceSaved('price_list', 'l2');
      await settle();
    }

    it('takes their name into a quiet editor, which then saves on their version', async () => {
      const { query, settle } = await openWholesale();
      facade.open.mockClear();

      await theySave({ ...opened, name: 'Gros 2027', version: 5 }, settle);

      expect(facade.open).toHaveBeenCalledWith('c1', 'l2');
      expect(query<HTMLInputElement>('price-list-name')!.value).toBe('Gros 2027');
      // Taken in, their save is what the editor stands on: nothing here is unsaved.
      expect(query('price-list-changes')).toBeNull();
      switchActive(query);
      await settle();
      query<HTMLButtonElement>('price-list-save')!.click();
      await settle();
      expect(facade.revise).toHaveBeenLastCalledWith(
        'c1',
        'l2',
        expect.objectContaining({ name: 'Gros 2027' }),
        5,
      );
    });

    it('keeps a name being typed over theirs, and offers theirs', async () => {
      const { query, settle } = await openWholesale();
      type(query<HTMLInputElement>('price-list-name')!, 'Grossistes');
      await settle();

      await theySave({ ...opened, name: 'Gros 2027', version: 5 }, settle);

      expect(query<HTMLInputElement>('price-list-name')!.value).toBe('Grossistes');
      expect(query('record-changed')).not.toBeNull();
      expect(query('field-conflict-name')).not.toBeNull();
      query<HTMLButtonElement>('field-take-theirs-name')!.click();
      await settle();
      expect(query<HTMLInputElement>('price-list-name')!.value).toBe('Gros 2027');
      expect(query('field-conflict-name')).toBeNull();
    });

    it('offers their name as they typed it, even one the texts hold words under', async () => {
      const { query, settle } = await openWholesale();
      type(query<HTMLInputElement>('price-list-name')!, 'Grossistes');
      await settle();

      await theySave({ ...opened, name: 'import', version: 5 }, settle);

      expect(query('field-conflict-name')?.textContent).toContain('Leur version : import.');
    });

    it('opens the quantity and the price without the zeros the API pads them with, nothing changed', async () => {
      // « 10,000 » in French reads as ten thousand.
      const { query } = await openWholesale();

      expect(query<HTMLInputElement>('price-row-0-min')!.value).toBe('10');
      expect(query<HTMLInputElement>('price-row-0-price')!.value).toBe('0,900');
      expect(query<HTMLButtonElement>('price-list-save')!.disabled).toBe(true);
    });

    it('takes their prices where none was typed', async () => {
      const { query, settle } = await openWholesale();

      await theySave(
        { ...opened, version: 5, items: [{ ...pen, unitPriceNet: '0.8500' }] },
        settle,
      );

      expect(query<HTMLInputElement>('price-row-0-price')!.value).toBe('0,850');
      expect(query('field-conflict-items')).toBeNull();
    });

    it('keeps a price being typed over theirs, and offers theirs', async () => {
      const { query, settle } = await openWholesale();
      type(query<HTMLInputElement>('price-row-0-price')!, '0,95');
      await settle();

      await theySave(
        { ...opened, version: 5, items: [{ ...pen, unitPriceNet: '0.8500' }] },
        settle,
      );

      expect(query<HTMLInputElement>('price-row-0-price')!.value).toBe('0,95');
      expect(query('field-conflict-items')).not.toBeNull();
      query<HTMLButtonElement>('field-take-theirs-items')!.click();
      await settle();
      expect(query<HTMLInputElement>('price-row-0-price')!.value).toBe('0,850');
    });

    it('takes their scope whole, so a group never lands unseen behind another scope', async () => {
      const { query, settle } = await openWholesale();
      expect(query('price-list-group')).not.toBeNull();

      await theySave({ ...opened, version: 5, customerGroupId: null }, settle);

      expect(query('price-list-group')).toBeNull();
      switchActive(query);
      await settle();
      query<HTMLButtonElement>('price-list-save')!.click();
      await settle();
      expect(facade.revise).toHaveBeenLastCalledWith(
        'c1',
        'l2',
        expect.objectContaining({ customerGroupId: null, customerId: null }),
        5,
      );
    });

    it('keeps a scope being chosen over theirs, and offers theirs whole', async () => {
      const { query, settle } = await openWholesale();
      query('price-list-scope')!.click();
      await settle();
      document.body
        .querySelector<HTMLElement>('[data-testid="price-list-scope-option-everyone"]')!
        .click();
      await settle();

      await theySave({ ...opened, version: 5, customerGroupId: 'g2' }, settle);

      expect(query('price-list-group')).toBeNull();
      expect(query('field-conflict-scope')).not.toBeNull();
      query<HTMLButtonElement>('field-take-theirs-scope')!.click();
      await settle();
      expect(query('price-list-group')).not.toBeNull();
      expect(query('field-conflict-scope')).toBeNull();
      switchActive(query);
      await settle();
      query<HTMLButtonElement>('price-list-save')!.click();
      await settle();
      expect(facade.revise).toHaveBeenLastCalledWith(
        'c1',
        'l2',
        expect.objectContaining({ customerGroupId: 'g2', customerId: null }),
        5,
      );
    });

    it('reads the list again and says nothing was saved when the save was refused as made over a version saved since', async () => {
      const { query, settle } = await openWholesale();
      facade.revise.mockResolvedValue('changed');
      facade.open.mockResolvedValue({ ...opened, name: 'Gros 2027', version: 5 });

      switchActive(query);
      await settle();
      query<HTMLButtonElement>('price-list-save')!.click();
      await settle();

      await vi.waitFor(() =>
        expect(query<HTMLInputElement>('price-list-name')!.value).toBe('Gros 2027'),
      );
      expect(query('price-list-form')).not.toBeNull();
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual({
        kind: 'failure',
        key: 'live.saved_since',
        params: undefined,
      });
    });
  });

  it('counts what changed beside the editor, holds the page while unsaved, and closes without asking', async () => {
    facade.open.mockResolvedValue({ ...wholesale, items: [] });
    const { query, settle } = await render();
    const unsaved = TestBed.inject(UnsavedChanges);
    query<HTMLButtonElement>('row-action-edit-l2')!.click();
    await settle();
    expect(query('price-list-bar')).not.toBeNull();
    expect(query<HTMLButtonElement>('price-list-save')!.disabled).toBe(true);
    expect(unsaved.count()).toBe(0);

    const name = query<HTMLInputElement>('price-list-name')!;
    name.value = 'Gros 2027';
    name.dispatchEvent(new Event('input'));
    query<HTMLButtonElement>('price-row-add')!.click();
    await settle();

    expect(query('price-list-changes')?.dataset['count']).toBe('2');
    expect(unsaved.count()).toBe(2);
    const leaving = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(leaving);
    expect(leaving.defaultPrevented).toBe(true);

    query<HTMLButtonElement>('price-list-cancel')!.click();
    await settle();
    expect(query('price-list-form')).toBeNull();
    expect(unsaved.count()).toBe(0);
    expect(facade.revise).not.toHaveBeenCalled();
  });

  it('removes a price row and says when none is left', async () => {
    const { query, settle } = await render();

    query<HTMLButtonElement>('price-list-add')!.click();
    await settle();
    query<HTMLButtonElement>('price-row-add')!.click();
    await settle();
    expect(query('price-rows-empty')).toBeNull();
    query<HTMLButtonElement>('price-row-0-remove')!.click();
    await settle();

    expect(query('price-rows-empty')).not.toBeNull();
  });

  it('puts the cursor in the product a price was refused for, when the save is pressed again', async () => {
    facade.open.mockResolvedValue({
      ...wholesale,
      items: [
        {
          productId: 'p1',
          productReference: 'REF-1',
          productName: 'Stylo',
          minQuantity: '1.000',
          unitPriceNet: '1.0000',
        },
      ],
    });
    facade.revise.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'items[0].productId', reason: 'invalid_price', params: {} }]);
      return 'refused';
    });
    const { query, settle } = await render();
    query<HTMLButtonElement>('row-action-edit-l2')!.click();
    await settle();
    switchActive(query);
    await settle();
    query<HTMLButtonElement>('price-list-save')!.click();
    await settle();
    expect(query('price-row-0-product-error')).not.toBeNull();
    expect(query('price-row-0-product')!.getAttribute('aria-invalid')).toBe('true');
    expect(document.activeElement).toBe(query('price-row-0-product'));
    query<HTMLButtonElement>('price-list-save')!.focus();

    query<HTMLButtonElement>('price-list-save')!.click();
    await settle();
    expect(facade.revise).toHaveBeenCalledOnce();
    expect(document.activeElement).toBe(query('price-row-0-product'));
    error.set(null);
    refusals.set([]);
  });

  it('puts the cursor in the customer a list was refused for', async () => {
    facade.open.mockResolvedValue({ ...wholesale, customerGroupId: null, customerId: 'k1' });
    facade.revise.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'customerId', reason: 'unknown_choice', params: {} }]);
      return 'refused';
    });
    const { query, settle } = await render();
    query<HTMLButtonElement>('row-action-edit-l2')!.click();
    await settle();
    switchActive(query);
    await settle();
    query<HTMLButtonElement>('price-list-save')!.focus();
    query<HTMLButtonElement>('price-list-save')!.click();
    await settle();

    expect(query('price-list-customer-error')).not.toBeNull();
    expect(document.activeElement).toBe(query('price-list-customer'));
    error.set(null);
    refusals.set([]);
  });

  it('says each refusal of a save under its field, a price on its row, until the next change', async () => {
    const pen = { productId: 'p1', productReference: 'REF-1', productName: 'Stylo' };
    facade.open.mockResolvedValue({
      ...wholesale,
      items: [
        { ...pen, minQuantity: '1.000', unitPriceNet: '1.0000' },
        { ...pen, minQuantity: '10.000', unitPriceNet: '0.9000' },
      ],
    });
    facade.revise.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([
        { field: 'validTo', reason: 'last_day_before_first', params: {} },
        { field: 'items.1.minQuantity', reason: 'quantity_priced_twice', params: {} },
        { field: 'items[0].unitPriceNet', reason: 'invalid_price', params: {} },
      ]);
      return 'refused';
    });
    const { fixture, query, settle } = await render();
    query<HTMLButtonElement>('row-action-edit-l2')!.click();
    await settle();
    switchActive(query);
    await settle();
    query<HTMLButtonElement>('price-list-save')!.click();
    await settle();

    expect(query('price-list-to-error')?.textContent).toContain(
      'Le dernier jour vient le premier jour ou après.',
    );
    expect(query('price-row-1-min-error')?.textContent).toContain(
      'Ce produit a déjà un prix à partir de cette quantité.',
    );
    expect(query('price-row-0-price-error')?.textContent).toContain('Prix refusé.');

    const min = query<HTMLInputElement>('price-row-1-min')!;
    min.value = '20';
    min.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    await settle();
    expect(query('price-row-1-min-error')).toBeNull();
    error.set(null);
    refusals.set([]);
  });

  it('keeps the form open and says a name already taken under the name', async () => {
    facade.create.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'name', reason: 'name_taken', params: {} }]);
      return false;
    });
    const { query, settle } = await render();

    query<HTMLButtonElement>('price-list-add')!.click();
    await settle();
    const name = query<HTMLInputElement>('price-list-name')!;
    name.value = 'Gros';
    name.dispatchEvent(new Event('input'));
    switchActive(query);
    await settle();
    query<HTMLButtonElement>('price-list-save')!.click();
    await settle();

    expect(facade.create).toHaveBeenCalled();
    expect(query('price-list-form')).not.toBeNull();
    expect(query('price-list-name-error')!.textContent).toContain('Ce nom est déjà pris ici.');
    expect(document.activeElement).toBe(query('price-list-name'));
    error.set(null);
    refusals.set([]);
  });

  it('shows the customer picker only for a list for one customer', async () => {
    const { query, settle } = await render();

    query<HTMLButtonElement>('price-list-add')!.click();
    await settle();
    expect(query('price-list-customer')).toBeNull();
    query('price-list-scope')!.click();
    await settle();
    document.body
      .querySelector<HTMLElement>('[data-testid="price-list-scope-option-customer"]')!
      .click();
    await settle();

    expect(query('price-list-customer')).not.toBeNull();
    expect(query('price-list-group')).toBeNull();
  });

  describe("starting a price from the product's own", () => {
    interface Row {
      controls: { unitPriceNet: { value: string; setValue(value: string): void } };
    }
    interface Inside {
      prices: { controls: { items: { at(index: number): Row } } };
      chooseProduct(row: Row, option: { id: string; code: string; name: string } | null): void;
    }
    const stylo = { id: 'p1', code: 'REF-1', name: 'Stylo' };

    async function withARow() {
      const view = await render();
      view.query<HTMLButtonElement>('price-list-add')!.click();
      await view.settle();
      view.query<HTMLButtonElement>('price-row-add')!.click();
      await view.settle();
      const page = view.fixture.componentInstance as unknown as Inside;
      return { ...view, page, row: page.prices.controls.items.at(0) };
    }

    it("fills the price with the product's price when it is picked, to be edited", async () => {
      figures.set(new Map([['p1', { unitPriceNet: '890.0000', costPrice: '534.0000' }]]));
      const { page, row, settle, query } = await withARow();

      page.chooseProduct(row, stylo);
      await settle();

      expect(row.controls.unitPriceNet.value).toBe('890.000');
      expect(query('price-row-0-figures')?.textContent).toContain('coût');
    });

    it('keeps a price already typed on the row when a product is picked', async () => {
      figures.set(new Map([['p1', { unitPriceNet: '890.0000', costPrice: '534.0000' }]]));
      const { page, row, settle } = await withARow();
      row.controls.unitPriceNet.setValue('700');

      page.chooseProduct(row, stylo);
      await settle();

      expect(row.controls.unitPriceNet.value).toBe('700');
    });

    it('takes the next product’s price when the product of a row is corrected, but keeps one typed', async () => {
      figures.set(
        new Map([
          ['p1', { unitPriceNet: '890.0000', costPrice: '534.0000' }],
          ['p2', { unitPriceNet: '0.2500', costPrice: '0.1000' }],
        ]),
      );
      const { page, row, settle } = await withARow();
      const screw = { id: 'p2', code: 'REF-2', name: 'Vis' };

      page.chooseProduct(row, stylo);
      page.chooseProduct(row, screw);
      await settle();
      expect(row.controls.unitPriceNet.value).toBe('0.250');

      row.controls.unitPriceNet.setValue('0.3');
      page.chooseProduct(row, stylo);
      await settle();
      expect(row.controls.unitPriceNet.value).toBe('0.3');
    });

    it('writes the change from the current price with its sign, a true minus or an explicit plus', async () => {
      figures.set(new Map([['p1', { unitPriceNet: '890.0000', costPrice: null }]]));
      const { page, row, settle, query } = await withARow();
      row.controls.unitPriceNet.setValue('700');
      page.chooseProduct(row, stylo);
      await settle();

      expect(query('price-row-0-figures')?.textContent?.replace(/\s/g, ' ')).toContain(
        '\u221221,3 %',
      );

      row.controls.unitPriceNet.setValue('1000');
      await settle();

      expect(query('price-row-0-figures')?.textContent?.replace(/\s/g, ' ')).toContain('+12,4 %');
    });

    it('says the margin as a share of the cost to a person who reads a markup', async () => {
      TestBed.inject(SettingsFacade).set(PRESENTATION.marginBasis, 'markup');
      figures.set(new Map([['p1', { unitPriceNet: '890.0000', costPrice: '534.0000' }]]));
      const { page, row, settle, query } = await withARow();
      row.controls.unitPriceNet.setValue('800');
      page.chooseProduct(row, stylo);
      await settle();

      expect(query('price-row-0-figures')?.textContent?.replace(/\s/g, ' ')).toContain(
        'majoration 49,8 %',
      );
    });

    it('warns when the price is under the cost, and only then', async () => {
      figures.set(new Map([['p1', { unitPriceNet: '890.0000', costPrice: '534.0000' }]]));
      const { page, row, settle, query } = await withARow();
      page.chooseProduct(row, stylo);
      await settle();
      expect(query('price-row-0-below-cost')).toBeNull();

      row.controls.unitPriceNet.setValue('400');
      await settle();

      expect(query('price-row-0-below-cost')?.textContent).toContain('Sous le coût');
    });

    it('shows no cost and no warning to someone who may not read costs', async () => {
      figures.set(new Map([['p1', { unitPriceNet: '890.0000', costPrice: null }]]));
      const { page, row, settle, query } = await withARow();
      page.chooseProduct(row, stylo);
      row.controls.unitPriceNet.setValue('400');
      await settle();

      const line = query('price-row-0-figures')?.textContent ?? '';
      expect(line).toContain('Prix actuel');
      expect(line).not.toContain('coût');
      expect(query('price-row-0-below-cost')).toBeNull();
    });
  });
});
