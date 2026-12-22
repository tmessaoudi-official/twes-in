// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { UnsavedChanges } from '../form/unsaved-changes';
import { DocumentCustomer } from './document-customer';

interface Customer {
  readonly id: string;
  readonly number: string;
  readonly name: string;
}

const row = (id: string, name = id): Customer => ({ id, number: id, name });

describe('DocumentCustomer', () => {
  function setUp(savedId: string | null = 'k1') {
    const of = signal<string | null>('d1|draft');
    const saved = signal(savedId);
    const read = vi.fn(async (ids: readonly string[]): Promise<readonly Customer[] | null> =>
      ids.map((id) => row(id)),
    );
    const shown = vi.fn();
    const customer = TestBed.runInInjectionContext(
      () => new DocumentCustomer<Customer>({ kind: 'customer', of, saved, read, shown }),
    );
    const settle = async () => {
      TestBed.tick();
      await customer.reading();
      TestBed.tick();
    };
    return { of, saved, read, shown, customer, settle };
  }

  it('reads the row of the customer the document names, once', async () => {
    const { customer, read, shown, settle, saved } = setUp();
    TestBed.tick();
    expect(customer.ready()).toBe(false);
    await settle();

    expect(customer.row()).toEqual(row('k1'));
    expect(customer.ready()).toBe(true);
    expect(customer.changes()).toBe(0);
    expect(shown).toHaveBeenCalledExactlyOnceWith(true);
    saved.set('k1');
    await settle();
    expect(read).toHaveBeenCalledOnce();
  });

  it('keeps a customer picked and not saved through every reading of the same document', async () => {
    const { customer, settle, saved } = setUp();
    await settle();
    customer.know([row('k2')]);
    customer.choose('k2');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(1);

    saved.set('k3');
    await settle();
    expect(customer.row()).toEqual(row('k2'));
    expect(customer.part.saved()).toBe('k3');
    expect(customer.part.shown()).toBe('k2');

    customer.part.take();
    await settle();
    expect(customer.row()).toEqual(row('k3'));
    expect(customer.changes()).toBe(0);
  });

  it('starts from the saved customer again for another document, or the same in another state', async () => {
    const { customer, settle, of } = setUp();
    await settle();
    customer.know([row('k2')]);
    customer.choose('k2');

    of.set('d1|issued');
    await settle();
    expect(customer.row()).toEqual(row('k1'));
  });

  it('drops the answer of a read somebody chose over', async () => {
    const { customer, settle, read } = setUp();
    let answer: (rows: readonly Customer[]) => void = () => undefined;
    read.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
    TestBed.tick();
    const reading = customer.reading();
    customer.know([row('k2')]);
    customer.choose('k2');
    answer([row('k1')]);
    await reading;
    await settle();

    expect(customer.row()).toEqual(row('k2'));
  });

  it('says a customer that could not be read, and reads it again when asked', async () => {
    const { customer, settle, read } = setUp();
    read.mockResolvedValueOnce(null);
    await settle();
    expect(customer.unread()).toBe(true);
    expect(customer.row()).toBeNull();

    customer.readAgain();
    await settle();
    expect(customer.unread()).toBe(false);
    expect(customer.row()).toEqual(row('k1'));
  });

  it('counts a customer picked on a new document, and puts it back to nobody', () => {
    const { customer, read } = setUp(null);
    TestBed.tick();
    expect(customer.ready()).toBe(true);
    customer.know([row('k2')]);
    customer.choose('k2');
    expect(customer.changes()).toBe(1);

    customer.takeSaved();
    expect(customer.changes()).toBe(0);
    expect(customer.row()).toBeNull();
    expect(read).not.toHaveBeenCalled();
  });
});
