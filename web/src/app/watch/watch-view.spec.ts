// SPDX-License-Identifier: AGPL-3.0-or-later

import { figuresIn } from '../shared/testing/format';
import { subjectView, WATCH_SUBJECTS } from './watch-subjects';
import { type WatchRowView, watchRowView } from './watch-view';

const figures = figuresIn('fr-FR');

describe('watchRowView', () => {
  it('writes the figures of a late customer as the screen writes figures', () => {
    const view = watchRowView(
      {
        kind: 'invoices.late_customer',
        subjectId: 'c1',
        params: {
          customer: 'Carthage',
          invoices: '2',
          amount: '1190.000',
          currency: 'TND',
          days: 40,
        },
      },
      3,
      figures,
    );

    expect(view.id).toBe('3');
    expect(view.cells['customer']).toBe('Carthage');
    expect(view.cells['invoices']).toBe(2);
    expect(String(view.cells['amount']).replace(/\s/g, '')).toBe('1190,000TND');
    expect(view.cells['days']).toBe(40);
  });

  it('writes a draft waiting to be validated with its customer, its lines and the hours it has waited', () => {
    const view = watchRowView(
      {
        kind: 'delivery_note.to_validate',
        subjectId: 'n1',
        params: { customer: 'Carthage Conseil', lines: 2, hours: 5 },
      },
      0,
      figures,
    );

    expect(view.cells).toEqual({ customer: 'Carthage Conseil', lines: 2, hours: 5 });
    expect(subjectView('delivery_note.to_validate')?.list.link?.(view)).toEqual([
      '/delivery-notes',
      'n1',
    ]);
  });

  it('writes an order whose goods are due with its number, its vendor, the day expected and the days since', () => {
    const view = watchRowView(
      {
        kind: 'purchase_order.to_receive',
        subjectId: 'o1',
        params: {
          number: 'BC-2026-00004',
          vendor: 'Quincaillerie du Sud',
          expectedOn: '2026-10-24',
          days: 2,
        },
      },
      0,
      figures,
    );

    expect(view.cells).toEqual({
      number: 'BC-2026-00004',
      vendor: 'Quincaillerie du Sud',
      expectedOn: '24/10/2026',
      days: 2,
    });
    expect(subjectView('purchase_order.to_receive')?.list.link?.(view)).toEqual([
      '/purchases',
      'o1',
    ]);
  });

  it('writes a draft whose amount is to check with what it is, who is paid, its amount and its date', () => {
    const view = watchRowView(
      {
        kind: 'expenses.amount_to_check',
        subjectId: 'e1',
        params: {
          description: 'Électricité',
          payee: 'STEG',
          amount: '180.500',
          currency: 'TND',
          date: '2026-10-31',
        },
      },
      0,
      figures,
    );

    expect(view.cells['description']).toBe('Électricité');
    expect(view.cells['payee']).toBe('STEG');
    expect(String(view.cells['amount']).replace(/\s/g, '')).toBe('180,500TND');
    expect(view.cells['date']).toBe('31/10/2026');
  });

  it('writes a lot quantity as a person counts it and its date in the locale', () => {
    const view = watchRowView(
      {
        kind: 'stock.lot_expiring',
        subjectId: 'p1',
        params: {
          product: 'Colle',
          lot: 'L-1',
          quantity: '3.000',
          expiresOn: '2026-10-05',
          days: -2,
        },
      },
      0,
      figures,
    );

    expect(view.cells['quantity']).toBe('3');
    expect(view.cells['expiresOn']).toBe('05/10/2026');
    expect(view.cells['days']).toBe(-2);
  });

  // A quantity is said in its unit, below zero as anywhere.
  it('writes a quantity below zero with the unit the product is counted in', () => {
    const view = watchRowView(
      {
        kind: 'stock.below_zero',
        subjectId: 'p1',
        params: { product: 'Câble', onHand: '-2.500', unit: 'mètre' },
      },
      0,
      figures,
    );

    expect(String(view.cells['onHand']).replace(/\s/g, ' ')).toBe('-2,5 mètre');
    // The unit says what the quantity is in; it is no cell of its own.
    expect(view.cells['unit']).toBeUndefined();

    const point = watchRowView(
      {
        kind: 'stock.reorder_point',
        subjectId: 'p1',
        params: { product: 'Vis', onHand: '4.000', point: '10.000', unit: 'Unité' },
      },
      0,
      figures,
    );
    expect([point.cells['onHand'], point.cells['point']]).toEqual(['4 Unité', '10 Unité']);
  });

  it('writes an unsent invitation with its address, its role as the members page names it and its days', () => {
    const say = (key: string): string => (key === 'roles.member' ? 'membre' : key);
    const shipped = watchRowView(
      {
        kind: 'members.invitation_unsent',
        subjectId: 'i1',
        params: {
          email: 'sami@example.tn',
          role: 'member',
          roleBuiltIn: 1,
          invitedOn: '2026-10-06',
          expiresOn: '2026-10-13',
        },
      },
      0,
      figures,
      say,
    );
    expect([
      shipped.cells['email'],
      shipped.cells['role'],
      shipped.cells['invitedOn'],
      shipped.cells['expiresOn'],
    ]).toEqual(['sami@example.tn', 'Membre', '06/10/2026', '13/10/2026']);

    const own = watchRowView(
      {
        kind: 'members.invitation_unsent',
        subjectId: 'i2',
        params: { email: 'a@b.tn', role: 'Comptable', roleBuiltIn: 0, invitedOn: '2026-10-06' },
      },
      1,
      figures,
      say,
    );
    expect(own.cells['role']).toBe('Comptable');
  });

  it('writes a contact to check with the record holding it and each field as its page names it', () => {
    const say = (key: string): string =>
      ({
        'nav.company_profile': 'Profil de l’entreprise',
        'check.reasons.kept_email': 'Adresse refusée',
        'check.reasons.kept_phone_outside_ranges': 'Téléphone hors plan',
      })[key] ?? key;
    const profile = watchRowView(
      {
        kind: 'company.contacts_to_check',
        subjectId: 'c1',
        params: { record: 'profile', name: 'Acme', contacts: 'email,phone_outside_ranges' },
      },
      0,
      figures,
      say,
    );
    expect([profile.cells['record'], profile.cells['reasons']]).toEqual([
      'Profil de l’entreprise',
      'Adresse refusée, Téléphone hors plan',
    ]);
    const establishment = watchRowView(
      {
        kind: 'company.contacts_to_check',
        subjectId: 'e1',
        params: {
          record: 'establishment',
          name: 'Agence de Sfax',
          code: '001',
          contacts: 'phone_outside_ranges',
        },
      },
      1,
      figures,
      say,
    );
    expect([establishment.cells['record'], establishment.cells['reasons']]).toEqual([
      'Agence de Sfax',
      'Téléphone hors plan',
    ]);
  });

  it('writes a document whose stock move failed with its number, the move named and the day it failed', () => {
    const say = (key: string): string =>
      key === 'watch.moves.delivery_note_cancelled' ? 'Annulation du bon de livraison' : key;
    const view = watchRowView(
      {
        kind: 'stock.move_failed',
        subjectId: 'd1',
        params: { number: 'BL-2026-0007', move: 'delivery_note_cancelled', date: '2026-10-26' },
      },
      0,
      figures,
      say,
    );
    expect([view.cells['number'], view.cells['move'], view.cells['date']]).toEqual([
      'BL-2026-0007',
      'Annulation du bon de livraison',
      '26/10/2026',
    ]);
  });

  it('writes a receipt whose cost is to complete with its place and the day it arrived', () => {
    const view = watchRowView(
      {
        kind: 'stock.receipt_cost_to_complete',
        subjectId: 'm1',
        params: {
          productId: 'p1',
          product: 'Portable',
          reference: 'ART-1',
          quantity: '10.000',
          unit: 'Unité',
          location: 'Réserve',
          receivedOn: '2026-10-06',
        },
      },
      0,
      figures,
    );

    expect(view.cells).toEqual({
      product: 'Portable',
      reference: 'ART-1',
      quantity: '10 Unité',
      location: 'Réserve',
      receivedOn: '06/10/2026',
    });
  });

  it("writes a cheque fallen due with its kind said in the screen's language and its day count", () => {
    const view = watchRowView(
      {
        kind: 'invoices.instruments_due',
        subjectId: 'i1',
        params: {
          customer: 'Carthage',
          invoice: 'FAC-2026-10-00007',
          kind: 'check',
          number: 'CHQ-1',
          bank: 'BT',
          amount: '250.500',
          currency: 'TND',
          days: 3,
        },
      },
      0,
      figures,
      (key) => `«${key}»`,
    );

    expect(view.cells['invoice']).toBe('FAC-2026-10-00007');
    expect(view.cells['kind']).toBe('«invoices.instruments.kinds.check»');
    expect(view.cells['number']).toBe('CHQ-1');
    expect(view.cells['bank']).toBe('BT');
    expect(String(view.cells['amount']).replace(/\s/g, '')).toBe('250,500TND');
    expect(view.cells['days']).toBe(3);
  });

  it("writes what a product lacks in the screen's language, its mark first, and its note", () => {
    const say = (key: string) => `«${key}»`;
    const view = watchRowView(
      {
        kind: 'product.to_check',
        subjectId: 'p1',
        params: {
          product: 'Vis 4x40',
          reference: 'VIS-440',
          reasons: 'price_missing,to_count',
          marked: 1,
          note: 'Prix à confirmer',
        },
      },
      0,
      figures,
      say,
    );

    expect(view.cells['reasons']).toBe(
      '«check.marked», «check.reasons.price_missing», «check.reasons.to_count»',
    );
    expect(view.cells['note']).toBe('Prix à confirmer');
    const unmarked = watchRowView(
      {
        kind: 'product.to_check',
        subjectId: 'p2',
        params: { product: 'Colle', reference: 'COL', reasons: '', marked: 1, note: '' },
      },
      1,
      figures,
      say,
    );
    expect(unmarked.cells['reasons']).toBe('«check.marked»');
    expect(
      watchRowView(
        {
          kind: 'product.to_check',
          subjectId: 'p3',
          params: {
            product: 'Gant',
            reference: 'GNT',
            reasons: 'barcode_missing',
            marked: 0,
            note: '',
          },
        },
        2,
        figures,
        say,
      ).cells['reasons'],
    ).toBe('«check.reasons.barcode_missing»');
  });

  it('leaves a cell out when the API sent no such figure', () => {
    const view = watchRowView(
      { kind: 'k', subjectId: null, params: { product: 'Colle' } },
      0,
      figures,
    );

    expect(Object.keys(view.cells)).toEqual(['product']);
  });

  it('leads a failed move to its delivery note, or to its invoice or credit note', () => {
    const link = subjectView('stock.move_failed')?.list.link;
    const row = (move: string): WatchRowView => ({
      id: '0',
      row: { kind: 'stock.move_failed', subjectId: 'd1', params: { move } },
      cells: {},
    });
    expect(
      ['delivery_note', 'delivery_note_cancelled', 'invoice', 'credit_note'].map((move) =>
        link?.(row(move)),
      ),
    ).toEqual([
      ['/delivery-notes', 'd1'],
      ['/delivery-notes', 'd1'],
      ['/invoices', 'd1'],
      ['/invoices', 'd1'],
    ]);
  });

  /** A column whose figure the row never copied read blank on every line, on the list and on a phone's card alike. */
  it.each(Object.entries(WATCH_SUBJECTS))('fills every column %s declares', (kind, { list }) => {
    const params = Object.fromEntries(
      list.columns.map(({ id }) => [id, /On$|^date$|^validUntil$/.test(id) ? '2026-12-31' : '3']),
    );
    const view = watchRowView(
      { kind, subjectId: 's1', params: { name: 'X', days: '3', ...params } },
      0,
      figures,
    );

    expect(
      list.columns.filter((column) => String(column.value(view)) === '').map(({ id }) => id),
    ).toEqual([]);
  });

  it('writes the day a quote stops holding, and the taxes a draft may not carry', () => {
    const row = (params: Record<string, string>) =>
      watchRowView({ kind: 'k', subjectId: 's1', params }, 0, figures).cells;

    expect(row({ validUntil: '2026-12-31' })['validUntil']).toBe(figures.day('2026-12-31'));
    expect(row({ taxes: 'TVA 19 %' })['taxes']).toBe('TVA 19 %');
  });
});
