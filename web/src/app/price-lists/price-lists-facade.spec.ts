// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { CustomersApi, CustomersRefused } from '../customers/customers-api';
import { ProductsApi } from '../products/products-api';
import { PriceListsApi, PriceListsRefused } from './price-lists-api';
import { PriceListsFacade } from './price-lists-facade';
import { SessionLeft } from '../shared/session/session-left';
import type { PriceListInput, PriceListRow } from './price-lists-types';

const row: PriceListRow = {
  id: 'l1',
  name: 'Gros',
  customerGroupId: null,
  customerId: null,
  validFrom: null,
  validTo: null,
  isActive: true,
  itemCount: 0,
  version: 1,
  items: null,
};
const input: PriceListInput = {
  name: row.name,
  customerGroupId: null,
  customerId: null,
  validFrom: null,
  validTo: null,
  isActive: true,
  items: [],
};

describe('PriceListsFacade', () => {
  const api = {
    list: vi.fn(),
    get: vi.fn(),
    create: vi.fn(),
    revise: vi.fn(),
  };
  const products = { products: vi.fn(), product: vi.fn() };
  const customers = { groups: vi.fn(), customers: vi.fn(), customer: vi.fn() };
  let facade: PriceListsFacade;

  beforeEach(() => {
    [...Object.values(api), products.products, ...Object.values(customers)].forEach((fn) =>
      fn.mockReset(),
    );
    api.list.mockResolvedValue([row]);
    customers.groups.mockResolvedValue([{ id: 'g1', name: 'Revendeurs', description: null }]);
    TestBed.configureTestingModule({
      providers: [
        { provide: PriceListsApi, useValue: api },
        { provide: ProductsApi, useValue: products },
        { provide: CustomersApi, useValue: customers },
      ],
    });
    facade = TestBed.inject(PriceListsFacade);
  });

  it('loads the lists and the customer groups they can be for', async () => {
    await facade.load('c1');

    expect(facade.lists()).toEqual([row]);
    expect(facade.groups().map((group) => group.name)).toEqual(['Revendeurs']);
    expect(facade.error()).toBeNull();
    expect(facade.busy()).toBe(false);
  });

  it('keeps the lists when the customer groups could not be read, naming them, and the network only when it was', async () => {
    customers.groups.mockRejectedValueOnce(new CustomersRefused('invalid'));
    await facade.load('c1');
    expect(facade.error()).toBeNull();
    expect(facade.readFailed()).toBe(false);
    expect(facade.lists()).toEqual([row]);
    expect(facade.groups()).toEqual([]);
    expect(facade.unreadParts()).toEqual([{ unread: 'customer_groups', code: 'invalid' }]);

    await facade.load('c1');
    expect(facade.unreadParts()).toEqual([]);

    customers.groups.mockRejectedValueOnce(new CustomersRefused('network'));
    await facade.load('c1');
    expect(facade.error()).toBe('network');
  });

  it('keeps the customer groups it already read when a re-read could not read them, still naming them', async () => {
    await facade.load('c1');
    customers.groups.mockRejectedValueOnce(new CustomersRefused('invalid'));
    await facade.load('c1');

    expect(facade.groups().map((group) => group.name)).toEqual(['Revendeurs']);
    expect(facade.unreadParts()).toEqual([{ unread: 'customer_groups', code: 'invalid' }]);
  });

  it('reads the lists again after a save or a revision', async () => {
    api.create.mockResolvedValue(row);
    api.revise.mockResolvedValue(row);

    expect(await facade.create('c1', input)).toBe(true);
    expect(await facade.revise('c1', 'l1', input, 1)).toBe('saved');

    expect(api.revise).toHaveBeenCalledWith('c1', 'l1', input, 1);
    expect(api.list).toHaveBeenCalledTimes(2);
  });

  /** The page reads the open list again and says it; nothing is kept here as a refusal to show. */
  it('says a list saved since without keeping it as a refusal', async () => {
    api.revise.mockRejectedValue(new PriceListsRefused('record_changed'));

    expect(await facade.revise('c1', 'l1', input, 1)).toBe('changed');

    expect(facade.error()).toBeNull();
    expect(facade.busy()).toBe(false);
  });

  it('keeps any other refusal of a revision to say', async () => {
    api.revise.mockRejectedValue(new PriceListsRefused('name_taken'));

    expect(await facade.revise('c1', 'l1', input, 1)).toBe('refused');

    expect(facade.error()).toBe('name_taken');
  });

  it('keeps the fields a save was refused on until the next save', async () => {
    const twice = { field: 'items.1.minQuantity', reason: 'quantity_priced_twice', params: {} };
    api.revise.mockRejectedValueOnce(new PriceListsRefused('invalid', [twice]));
    expect(await facade.revise('c1', 'l1', input, 1)).toBe('refused');
    expect(facade.refusals()).toEqual([twice]);

    api.create.mockResolvedValueOnce(row);
    await facade.create('c1', input);
    expect(facade.refusals()).toEqual([]);
  });

  it('names a refusal and keeps the lists it had', async () => {
    await facade.load('c1');
    api.create.mockRejectedValue(new PriceListsRefused('name_taken'));

    expect(await facade.create('c1', input)).toBe(false);

    expect(facade.error()).toBe('name_taken');
    expect(facade.lists()).toEqual([row]);
    expect(facade.busy()).toBe(false);
  });

  it('opens one list with its prices, or null with the refusal named', async () => {
    api.get.mockResolvedValueOnce({ ...row, items: [] });
    expect((await facade.open('c1', 'l1'))?.items).toEqual([]);

    api.get.mockRejectedValueOnce(new PriceListsRefused('not_found'));
    expect(await facade.open('c1', 'gone')).toBeNull();
    expect(facade.error()).toBe('not_found');
  });

  it('offers the few active products and customers the words name, as picks', async () => {
    products.products.mockResolvedValue({
      rows: [{ id: 'p1', reference: 'REF-1', name: 'Stylo' }],
      total: 1,
    });
    customers.customers.mockResolvedValue({
      rows: [{ id: 'k1', number: 'CLI-0001', name: 'Acme' }],
      total: 1,
    });

    expect(await facade.pickProducts('c1', 'sty')).toEqual([
      { id: 'p1', code: 'REF-1', name: 'Stylo' },
    ]);
    expect(products.products).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ q: 'sty', isActive: true, itemsPerPage: 20 }),
    );
    expect(await facade.pickCustomers('c1', 'acme')).toEqual([
      { id: 'k1', code: 'CLI-0001', name: 'Acme' },
    ]);
  });

  it('names a customer a list is for, and leaves one that cannot be read out', async () => {
    customers.customer.mockImplementation(async (_company: string, id: string) => {
      if (id === 'gone') throw new Error('404');
      return { id, number: 'CLI-0001', name: 'Acme' };
    });

    expect(await facade.pickCustomerIds('c1', ['k1', 'gone'])).toEqual([
      { id: 'k1', code: 'CLI-0001', name: 'Acme' },
    ]);
  });

  it('remembers the price and cost of the products a picker offered', async () => {
    products.products.mockResolvedValue({
      rows: [
        {
          id: 'p1',
          reference: 'REF-1',
          name: 'Stylo',
          unitPriceNet: '890.0000',
          costPrice: '534.0000',
        },
      ],
    });

    await facade.pickProducts('c1', 'sty');

    expect(facade.figures().get('p1')).toEqual({ unitPriceNet: '890.0000', costPrice: '534.0000' });
  });

  it("reads the figures of a list's products once a product, and shows none for one it cannot read", async () => {
    products.product.mockImplementation(async (_company: string, id: string) => {
      if (id === 'p2') throw new Error('gone');
      return { id, unitPriceNet: '10.0000', costPrice: null };
    });

    await facade.loadFigures('c1', ['p1', 'p1', 'p2']);

    expect(products.product).toHaveBeenCalledTimes(2);
    expect([...facade.figures().keys()]).toEqual(['p1']);
  });

  it('reads the figures again each time a list is opened, those held shown meanwhile', async () => {
    let cost = '5.0000';
    let answer: () => void = () => undefined;
    products.product.mockReset().mockImplementation(async (_company: string, id: string) => {
      await new Promise<void>((resolve) => (answer = resolve));
      return { id, unitPriceNet: '10.0000', costPrice: cost };
    });
    const first = facade.loadFigures('c1', ['p1']);
    answer();
    await first;

    cost = '7.0000';
    const again = facade.loadFigures('c1', ['p1']);
    expect(facade.figures().get('p1')?.costPrice).toBe('5.0000');
    answer();
    await again;
    expect(facade.figures().get('p1')?.costPrice).toBe('7.0000');
  });

  it('keeps the figures asked for last, whichever answer comes last', async () => {
    const answers: ((cost: string) => void)[] = [];
    products.product.mockReset().mockImplementation(async (_company: string, id: string) => ({
      id,
      unitPriceNet: '10.0000',
      costPrice: await new Promise<string>((resolve) => answers.push(resolve)),
    }));
    const before = facade.loadFigures('c1', ['p1']);
    const after = facade.loadFigures('c1', ['p1']);

    answers[1]('7.0000');
    await after;
    answers[0]('5.0000');
    await before;

    expect(facade.figures().get('p1')?.costPrice).toBe('7.0000');
  });

  it('reads the figures of every product a long list holds, a hundred at a time', async () => {
    let asked = 0;
    let most = 0;
    products.product.mockReset().mockImplementation(async (_company: string, id: string) => {
      asked++;
      most = Math.max(most, asked);
      await Promise.resolve();
      asked--;
      return { id, unitPriceNet: '10.0000', costPrice: '12.0000' };
    });
    const ids = Array.from({ length: 250 }, (_, at) => `p${at + 1}`);

    await facade.loadFigures('c1', ids);

    expect(facade.figures().size).toBe(250);
    expect(facade.figures().get('p120')).toEqual({ unitPriceNet: '10.0000', costPrice: '12.0000' });
    expect(products.product).toHaveBeenCalledTimes(250);
    expect(most).toBeLessThanOrEqual(100);
  });

  it('keeps none of the figures read before the session moved, a cost among them', async () => {
    products.product.mockImplementation(async (_company: string, id: string) => {
      if (id === 'p2') throw new SessionLeft('/api/companies/c1/products/p2');
      return { id, unitPriceNet: '10.0000', costPrice: '6.0000' };
    });

    await facade.loadFigures('c1', ['p1', 'p2']);

    expect(facade.figures().size).toBe(0);
  });
});
