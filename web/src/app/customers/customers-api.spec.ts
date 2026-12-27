// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { CustomersApi } from './customers-api';
import type { CustomerInput, CustomerSearch } from './customers-types';
import { TextsParts } from '../shared/i18n/texts-part';

const everyCustomer: CustomerSearch = {
  page: 1,
  itemsPerPage: 25,
  q: '',
  kinds: [],
  groupIds: [],
  regimes: [],
  isActive: null,
  toCheck: null,
  intervals: {},
  order: null,
};

const carthage: CustomerInput = {
  number: 'CLI-0001',
  kind: 'company',
  customerGroupId: null,
  taxRegime: 'standard',
  name: 'Carthage Conseil',
  legalName: null,
  identifiers: { matricule_fiscal: '1234567A/B/M/000' },
  email: null,
  phone: null,
  website: null,
  billingAddress: {
    line1: '12, rue du Lac',
    line2: null,
    postalCode: null,
    city: 'Tunis',
    countryCode: 'TN',
  },
  shippingAddress: null,
  defaultTaxComponentIds: ['t1'],
  defaultDiscountRate: null,
  notes: null,
  isActive: true,
  customFields: {},
  toCheck: false,
  checkNote: null,
};

describe('CustomersApi', () => {
  let api: CustomersApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        // A refused save opens the texts its reasons are said in; their fetch is the texts part's own concern.
        { provide: TextsParts, useValue: { open: vi.fn(async () => undefined) } },
      ],
    });
    api = TestBed.inject(CustomersApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('reads a customer, gathering each address and leaving no shipping address when it has none', async () => {
    const pending = api.customer('c1', 'k 1');
    http.expectOne('/api/companies/c1/customers/k%201').flush({
      id: 'k 1',
      version: 4,
      number: 'CLI-0001',
      kind: 'company',
      taxRegime: 'standard',
      name: 'Carthage Conseil',
      identifiers: { matricule_fiscal: '1234567A/B/M/000' },
      billingAddressLine1: '12, rue du Lac',
      billingCity: 'Tunis',
      billingCountryCode: 'TN',
      defaultTaxComponentIds: ['t1'],
      isActive: true,
    });

    expect(await pending).toEqual({
      ...carthage,
      id: 'k 1',
      version: 4,
      mergedInto: null,
      checkReasons: [],
      missingIdentifiers: [],
    });
  });

  it('reads « À vérifier »: the mark, its note, what the customer lacks, and no reason it does not know', async () => {
    const pending = api.customer('c1', 'k1');
    http.expectOne('/api/companies/c1/customers/k1').flush({
      id: 'k1',
      version: 2,
      ...carthage,
      toCheck: true,
      checkNote: 'à relancer',
      checkReasons: ['identifier_missing', 'something_new'],
      missingIdentifiers: ['matricule_fiscal'],
    });

    expect(await pending).toMatchObject({
      toCheck: true,
      checkNote: 'à relancer',
      checkReasons: ['identifier_missing'],
      missingIdentifiers: ['matricule_fiscal'],
    });
  });

  it('writes the mark and its note, and never what the API works out', async () => {
    const created = api.createCustomer('c1', {
      ...carthage,
      toCheck: true,
      checkNote: 'à relancer',
    });
    const request = http.expectOne('/api/companies/c1/customers');
    expect(request.request.body).toMatchObject({ toCheck: true, checkNote: 'à relancer' });
    expect(request.request.body).not.toHaveProperty('checkReasons');
    expect(request.request.body).not.toHaveProperty('missingIdentifiers');
    request.flush({ id: 'k1', version: 1, ...carthage });
    await created;
  });

  it('reads the customer a customer merged away points at', async () => {
    const kept = { id: 'k1', number: 'CLI-0001', name: 'Carthage Conseil' };
    const pending = api.customer('c1', 'k2');
    http
      .expectOne('/api/companies/c1/customers/k2')
      .flush({ id: 'k2', version: 2, number: 'CLI-0002', name: 'Carthage Sfax', mergedInto: kept });

    expect((await pending).mergedInto).toEqual(kept);
  });

  it('sends a customer with flat address fields', async () => {
    const pending = api.createCustomer('c1', {
      ...carthage,
      shippingAddress: {
        line1: null,
        line2: null,
        postalCode: null,
        city: 'Sfax',
        countryCode: 'TN',
      },
      customFields: { sector: 'retail', vip: true },
    });
    const request = http.expectOne('/api/companies/c1/customers');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toMatchObject({
      number: 'CLI-0001',
      billingAddressLine1: '12, rue du Lac',
      billingCity: 'Tunis',
      shippingCity: 'Sfax',
      shippingAddressLine1: null,
      customFields: { sector: 'retail', vip: true },
    });
    expect(request.request.body).not.toHaveProperty('billingAddress');
    request.flush({ id: 'k1', ...request.request.body });

    expect((await pending).shippingAddress?.city).toBe('Sfax');
  });

  it('names a number another customer has, and a customer refused for what it says', async () => {
    const taken = api.createCustomer('c1', carthage);
    http
      .expectOne('/api/companies/c1/customers')
      .flush({}, { status: 409, statusText: 'Conflict' });
    await expect(taken).rejects.toMatchObject({ code: 'number_taken' });

    // The API names the field: the number is said under it, and above the form in the reader's own words.
    const named = api.reviseCustomer('c1', 'k1', carthage, 1);
    http.expectOne('/api/companies/c1/customers/k1').flush(
      {
        violations: [
          { propertyPath: 'number', message: 'x', payload: { reason: 'number_taken', params: {} } },
        ],
      },
      { status: 409, statusText: 'Conflict' },
    );
    await expect(named).rejects.toMatchObject({
      code: 'number_taken',
      refusals: [{ field: 'number', reason: 'number_taken', params: {} }],
    });

    const refused = api.reviseCustomer('c1', 'k1', carthage, 1);
    const request = http.expectOne('/api/companies/c1/customers/k1');
    expect(request.request.method).toBe('PUT');
    request.flush({ detail: 'taxRegime: no' }, { status: 422, statusText: 'Unprocessable' });
    await expect(refused).rejects.toMatchObject({ code: 'invalid', refusals: [] });
  });

  it('sends back the version revised, and tells a version saved since from a number taken', async () => {
    const changed = api.reviseCustomer('c1', 'k1', carthage, 3);
    const request = http.expectOne('/api/companies/c1/customers/k1');
    expect(request.request.body).toMatchObject({ version: 3, number: carthage.number });
    request.flush(
      { type: '/problems/record-changed', status: 409 },
      { status: 409, statusText: 'Conflict' },
    );
    await expect(changed).rejects.toMatchObject({ code: 'record_changed' });

    const taken = api.reviseCustomer('c1', 'k1', carthage, 3);
    http
      .expectOne('/api/companies/c1/customers/k1')
      .flush({ type: '/errors/409' }, { status: 409, statusText: 'Conflict' });
    await expect(taken).rejects.toMatchObject({ code: 'number_taken' });
  });

  it('carries each field a save was refused on, as the API named it', async () => {
    const refused = api.createCustomer('c1', carthage);
    http.expectOne('/api/companies/c1/customers').flush(
      {
        violations: [
          {
            propertyPath: 'identifiers.matricule_fiscal',
            message: 'This matricule_fiscal fails its check digits.',
            payload: { reason: 'identifier_checksum', params: { identifier: 'matricule_fiscal' } },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable' },
    );
    await expect(refused).rejects.toMatchObject({
      code: 'invalid',
      refusals: [
        {
          field: 'identifier__matricule_fiscal',
          reason: 'identifier_checksum',
          params: { identifier: 'matricule_fiscal' },
        },
      ],
    });
  });

  it('names the file of what the list shows, with its words, choices and order and no page', () => {
    expect(
      api.exportUrl(
        'c/1',
        {
          ...everyCustomer,
          q: ' mer ',
          kinds: ['company'],
          isActive: false,
          intervals: { 'createdAt.to': '2026-03-31' },
          order: { key: 'name', direction: 'desc' },
        },
        'xlsx',
      ),
    ).toBe(
      '/api/companies/c%2F1/exports/customers.xlsx?q=mer&kind%5B%5D=company&isActive=false&createdAt%5Bto%5D=2026-03-31&order%5Bname%5D=desc',
    );
    expect(api.exportUrl('c1', everyCustomer, 'csv')).toBe(
      '/api/companies/c1/exports/customers.csv',
    );
  });

  it('reads what the form offers', async () => {
    const pending = api.options('c1');
    http.expectOne('/api/companies/c1/customer-options').flush({
      countryCode: 'TN',
      identifiers: [
        {
          key: 'matricule_fiscal',
          label: 'Matricule fiscal',
          pattern: '^x$',
          requiredForBusiness: true,
        },
      ],
      regimes: [{ code: 'exempt', label: 'Exonéré', excludedFamilies: ['vat'] }],
      taxes: [{ id: 't1', code: 'TVA19', name: 'TVA 19 %', family: 'vat' }],
      retiredTaxes: [{ id: 't2', code: 'TVA13', name: 'TVA 13 %', family: 'vat' }],
    });

    const options = await pending;
    expect(options.identifiers[0]?.requiredForBusiness).toBe(true);
    expect(options.regimes[0]?.excludedFamilies).toEqual(['vat']);
    expect(options.taxes.map((tax) => tax.code)).toEqual(['TVA19']);
    expect(options.retiredTaxes.map((tax) => tax.code)).toEqual(['TVA13']);
  });

  it('names a group name already taken on its field', async () => {
    const taken = api.createGroup('c1', { name: 'Grossistes', description: null });
    http
      .expectOne('/api/companies/c1/customer-groups')
      .flush(
        { violations: [{ propertyPath: 'name', message: 'x', payload: { reason: 'name_taken' } }] },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(taken).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'name', reason: 'name_taken', params: {} }],
    });
  });

  it('revises a group with the version it was opened at, and tells one saved since from a name taken', async () => {
    const revised = api.reviseGroup('c1', 'g1', { name: 'Grossistes', description: null }, 3);
    const put = http.expectOne('/api/companies/c1/customer-groups/g1');
    expect([put.request.method, put.request.body]).toEqual([
      'PUT',
      { name: 'Grossistes', description: null, version: 3 },
    ]);
    put.flush({ id: 'g1', name: 'Grossistes', description: null, customerCount: 0, version: 4 });
    expect((await revised).version).toBe(4);

    const changed = api.reviseGroup('c1', 'g1', { name: 'Revendeurs', description: null }, 3);
    http
      .expectOne('/api/companies/c1/customer-groups/g1')
      .flush(
        { type: '/problems/record-changed', status: 409 },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(changed).rejects.toMatchObject({ code: 'record_changed' });

    const taken = api.reviseGroup('c1', 'g1', { name: 'Revendeurs', description: null }, 4);
    http
      .expectOne('/api/companies/c1/customer-groups/g1')
      .flush(
        { violations: [{ propertyPath: 'name', message: 'x', payload: { reason: 'name_taken' } }] },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(taken).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'name', reason: 'name_taken', params: {} }],
    });
  });

  it('adds a contact under its customer', async () => {
    const contact = {
      firstName: 'Leila',
      lastName: null,
      email: null,
      phone: null,
      role: null,
      isPrimary: true,
    };
    const added = api.addContact('c1', 'k1', contact);
    const post = http.expectOne('/api/companies/c1/customers/k1/contacts');
    expect(post.request.body).toEqual(contact);
    post.flush({ id: 'p1', ...contact });
    expect((await added).id).toBe('p1');
  });

  it('revises a contact on the version it was opened at, and reads the version saved', async () => {
    const contact = {
      firstName: 'Leila',
      lastName: null,
      email: null,
      phone: '71 000 000',
      role: null,
      isPrimary: true,
    };
    const revised = api.reviseContact('c1', 'k1', 'p1', contact, 3);
    const put = http.expectOne('/api/companies/c1/customers/k1/contacts/p1');
    expect([put.request.method, put.request.body]).toEqual(['PUT', { ...contact, version: 3 }]);
    put.flush({ id: 'p1', ...contact, version: 4 });

    expect((await revised).version).toBe(4);
  });

  it('tells a contact saved since from any other refusal', async () => {
    const revised = api.reviseContact(
      'c1',
      'k1',
      'p1',
      { firstName: 'Leila', lastName: null, email: null, phone: null, role: null, isPrimary: true },
      1,
    );
    http
      .expectOne('/api/companies/c1/customers/k1/contacts/p1')
      .flush({ type: '/problems/record-changed' }, { status: 409, statusText: 'Conflict' });

    await expect(revised).rejects.toMatchObject({ code: 'record_changed' });
  });

  it('says a contact revised after it was deleted is gone, never that its customer is not found', async () => {
    const contact = {
      firstName: 'Leila',
      lastName: null,
      email: null,
      phone: null,
      role: null,
      isPrimary: true,
    };
    const revised = api.reviseContact('c1', 'k1', 'p1', contact, 1);
    http
      .expectOne('/api/companies/c1/customers/k1/contacts/p1')
      .flush({}, { status: 404, statusText: 'Not Found' });
    await expect(revised).rejects.toMatchObject({ code: 'contact_gone' });

    // One added names no contact yet: what is missing is the customer.
    const added = api.addContact('c1', 'k1', contact);
    http
      .expectOne('/api/companies/c1/customers/k1/contacts')
      .flush({}, { status: 404, statusText: 'Not Found' });
    await expect(added).rejects.toMatchObject({ code: 'not_found' });
  });

  it('reads one page of customers as the API searched, narrowed and sorted it, with the total', async () => {
    const pending = api.customers('c1', {
      page: 2,
      itemsPerPage: 50,
      q: 'carthagé',
      kinds: ['company', 'individual'],
      groupIds: ['g1', 'g2'],
      regimes: ['exempt'],
      isActive: false,
      toCheck: true,
      intervals: { 'createdAt.from': '2026-03-01' },
      order: { key: 'customerGroup', direction: 'desc' },
    });
    const request = http.expectOne((req) => req.url === '/api/companies/c1/customers');
    expect(request.request.headers.get('Accept')).toBe('application/ld+json');
    expect(request.request.params.toString()).toBe(
      'page=2&itemsPerPage=50&q=carthag%C3%A9&kind%5B%5D=company&kind%5B%5D=individual&customerGroupId%5B%5D=g1&customerGroupId%5B%5D=g2&taxRegime%5B%5D=exempt&isActive=false&toCheck=true&createdAt%5Bfrom%5D=2026-03-01&order%5BcustomerGroup%5D=desc',
    );
    request.flush({ member: [{ id: 'k1', ...carthage }], totalItems: 51 });

    const page = await pending;
    expect(page.total).toBe(51);
    expect(page.rows.map((row) => row.name)).toEqual(['Carthage Conseil']);
  });

  it('leaves out of the query what the list does not narrow by', async () => {
    const pending = api.customers('c1', { ...everyCustomer });
    const request = http.expectOne((req) => req.url === '/api/companies/c1/customers');
    expect(request.request.params.toString()).toBe('page=1&itemsPerPage=25');
    request.flush({ member: [], totalItems: 0 });

    await expect(pending).resolves.toEqual({ rows: [], total: 0 });
  });

  it('says the server could not be reached', async () => {
    const pending = api.customers('c1', everyCustomer);
    http
      .expectOne((req) => req.url === '/api/companies/c1/customers')
      .error(new ProgressEvent('error'));

    await expect(pending).rejects.toMatchObject({ code: 'network' });
  });

  describe('statement', () => {
    const raw = {
      customerId: 'k1',
      customerName: 'Carthage Conseil',
      customerNumber: 'CLI-0001',
      currency: 'TND',
      currencyScale: 3,
      from: '2026-01-01',
      to: '2026-10-01',
      openingBalance: '70.000',
      totalDebit: '20.000',
      totalCredit: '0.000',
      closingBalance: '90.000',
      creditBalance: '300.000',
      lines: [
        {
          day: '2026-03-05',
          kind: 'invoice',
          number: 'FA-0002',
          documentId: 'i2',
          reference: null,
          fromCredit: false,
          debit: '20.000',
          credit: '0.000',
          balance: '90.000',
        },
      ],
    };

    it('asks for the period it is given and leaves out the one it is not', async () => {
      const pending = api.statement('c 1', 'k1', { from: '2026-02-01', to: '2026-12-31' });
      const request = http.expectOne(
        (req) => req.url === '/api/companies/c%201/customers/k1/statement',
      );
      expect(request.request.params.toString()).toBe('from=2026-02-01&to=2026-12-31');
      request.flush(raw);
      expect((await pending).openingBalance).toBe('70.000');

      const open = api.statement('c1', 'k1');
      const bare = http.expectOne((req) => req.url === '/api/companies/c1/customers/k1/statement');
      expect(bare.request.params.toString()).toBe('');
      bare.flush(raw);
      await open;

      const blank = api.statement('c1', 'k1', { from: '', to: '' });
      const empty = http.expectOne((req) => req.url === '/api/companies/c1/customers/k1/statement');
      expect(empty.request.params.toString()).toBe('');
      empty.flush(raw);
      await blank;
    });

    it('reads the account as the API worked it out, every amount kept as the string it came as', async () => {
      const pending = api.statement('c1', 'k1');
      http.expectOne((req) => req.url.endsWith('/statement')).flush(raw);

      const statement = await pending;
      expect(statement).toMatchObject({
        customerName: 'Carthage Conseil',
        currency: 'TND',
        currencyScale: 3,
        closingBalance: '90.000',
        creditBalance: '300.000',
      });
      expect(statement.lines).toEqual([
        {
          day: '2026-03-05',
          kind: 'invoice',
          number: 'FA-0002',
          documentId: 'i2',
          reference: null,
          fromCredit: false,
          debit: '20.000',
          credit: '0.000',
          balance: '90.000',
        },
      ]);
    });

    it('says a customer is not found, a period is refused and the server cannot be reached', async () => {
      for (const [status, code] of [
        [404, 'not_found'],
        [422, 'invalid'],
      ] as const) {
        const pending = api.statement('c1', 'k1');
        http
          .expectOne((req) => req.url.endsWith('/statement'))
          .flush({}, { status, statusText: 'refused' });
        await expect(pending).rejects.toMatchObject({ code });
      }
      const pending = api.statement('c1', 'k1');
      http.expectOne((req) => req.url.endsWith('/statement')).error(new ProgressEvent('error'));
      await expect(pending).rejects.toMatchObject({ code: 'network' });
    });
  });
});
