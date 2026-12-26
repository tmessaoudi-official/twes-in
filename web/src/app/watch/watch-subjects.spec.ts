// SPDX-License-Identifier: AGPL-3.0-or-later

import ar from '../../../public/i18n/watch/ar.json';
import en from '../../../public/i18n/watch/en.json';
import fr from '../../../public/i18n/watch/fr.json';
import {
  hintKey,
  permittedElsewhere,
  permittedList,
  WATCH_SUBJECTS,
  withMarginBasis,
} from './watch-subjects';
import type { WatchRowView } from './watch-view';

/** The text at a dotted key of a texts file, or undefined. */
function at(texts: unknown, key: string): unknown {
  return key
    .split('.')
    .reduce<unknown>(
      (node, part) =>
        node !== null && typeof node === 'object'
          ? (node as Record<string, unknown>)[part]
          : undefined,
      texts,
    );
}

describe('hintKey', () => {
  // The key is built from the subject's kind, so no gate reading the templates finds it: each one a reader can be
  // shown is checked here, in every language the screens speak.
  it('names a text that exists, for a reader who may do every action and one who may do none', () => {
    const missing: string[] = [];
    for (const kind of Object.keys(WATCH_SUBJECTS)) {
      for (const may of [() => true, () => false]) {
        const key = hintKey(kind, may);
        for (const [language, texts] of [
          ['fr', fr],
          ['en', en],
          ['ar', ar],
        ] as const) {
          if (typeof at(texts, key) !== 'string') missing.push(`${language} ${key}`);
        }
      }
    }
    expect(missing).toEqual([]);
  });

  it('tells a reader who may not count who does, and one who may to count', () => {
    expect(hintKey('stock.below_zero', () => true)).toBe('watch.subjects.stock.below_zero.hint');
    expect(hintKey('stock.below_zero', (permission) => permission !== 'stock.write')).toBe(
      'watch.subjects.stock.below_zero.hint_reader',
    );
    // A subject asking nothing of its reader has one hint for everyone.
    expect(hintKey('stock.reorder_point', () => false)).toBe(
      'watch.subjects.stock.reorder_point.hint',
    );
  });
});

describe('a subject its reader may only look at', () => {
  // What each subject asks takes a right its own reading does not give: without it, the hint says who does it.
  it.each([
    ['invoices.instruments_due', 'open-invoice', 'payment.write'],
    ['stock.move_failed', 'open-document', 'stock.write'],
    ['stock.receipt_cost_to_complete', 'enter-cost', 'stock.write'],
    ['product.margin_moved', 'review-price', 'product.write'],
    ['product.to_check', 'open-product', 'product.write'],
    ['vendor.to_check', 'open-vendor', 'vendor.write'],
    ['customer.to_check', 'open-customer', 'customer.write'],
    ['delivery_note.to_validate', 'open-delivery-note', 'delivery_note.write'],
    ['expenses.amount_to_check', 'open-expense', 'expense.write'],
  ])('%s says who does it, and offers « %s » to whoever holds %s alone', (kind, action, right) => {
    const view = WATCH_SUBJECTS[kind]!;
    const without = (permission: string): boolean => permission !== right;
    expect(hintKey(kind, without)).toBe(`watch.subjects.${kind}.hint_reader`);
    expect(hintKey(kind, () => true)).toBe(`watch.subjects.${kind}.hint`);

    const offered = (may: (permission: string) => boolean): string[] =>
      (permittedList(view, may, () => true).actions ?? []).map((one) => one.id);
    expect(offered(() => true)).toContain(action);
    expect(offered(without)).not.toContain(action);
  });
});

describe('a subject naming records its reader may not open', () => {
  const row = (kind: string, params: Record<string, string> = {}): WatchRowView => ({
    id: '0',
    row: { kind, subjectId: 's1', params },
    cells: {},
  });
  const closed = (route: string) => (commands: readonly unknown[]) => commands[0] !== route;

  it('links neither the row nor its action to a page the role refuses', () => {
    const unsold = row('invoices.unsold_products');
    const view = WATCH_SUBJECTS['invoices.unsold_products']!;
    const open = permittedList(
      view,
      () => true,
      () => true,
    );
    expect(open.link?.(unsold)).toEqual(['/products', 's1']);
    expect(open.actions?.[0]?.shown?.(unsold)).toBe(true);

    const refused = permittedList(view, () => true, closed('/products'));
    expect(refused.link?.(unsold)).toBeNull();
    expect(refused.actions?.map((action) => action.shown?.(unsold))).toEqual([false]);
  });

  it('judges each row by the page it leads to', () => {
    const list = permittedList(
      WATCH_SUBJECTS['stock.move_failed']!,
      () => true,
      closed('/invoices'),
    );
    const note = row('stock.move_failed', { move: 'delivery_note_validated' });
    const invoice = row('stock.move_failed', { move: 'invoice_issued' });
    expect([list.link?.(note), list.link?.(invoice)]).toEqual([['/delivery-notes', 's1'], null]);
    expect(list.actions?.[0]?.shown?.(note)).toBe(true);
    expect(list.actions?.[0]?.shown?.(invoice)).toBe(false);
  });

  it('leaves out the ways elsewhere its reader may not open', () => {
    const view = WATCH_SUBJECTS['delivery_note.to_validate']!;
    expect(permittedElsewhere(view, () => true)).toEqual(view.elsewhere);
    expect(permittedElsewhere(view, () => false)).toEqual([]);
    expect(permittedElsewhere(WATCH_SUBJECTS['invoices.late_customer']!, () => true)).toEqual([]);
  });
});

describe('the contacts to check', () => {
  const row = (record: string, subjectId: string): WatchRowView => ({
    id: '0',
    row: { kind: 'company.contacts_to_check', subjectId, params: { record } },
    cells: {},
  });

  it('opens the page where each record is corrected', () => {
    const link = WATCH_SUBJECTS['company.contacts_to_check']?.list.link;
    expect([link?.(row('profile', 'c1')), link?.(row('establishment', 'e1'))]).toEqual([
      ['/company/profile'],
      ['/company/establishments'],
    ]);
  });

  it('says a moved margin as a markup in the same columns, so a layout that placed them keeps them', () => {
    const list = WATCH_SUBJECTS['product.margin_moved']!.list;
    const markup = withMarginBasis(list, 'markup');
    expect(markup.columns.map((column) => column.id)).toEqual(
      list.columns.map((column) => column.id),
    );
    const now = markup.columns.find((column) => column.id === 'margin');
    expect([now?.label, now?.width]).toEqual(['watch.columns.markup', 130]);
    const row = { cells: { margin: '12,0 %', markup: '13,6 %' } } as unknown as WatchRowView;
    expect(now?.value(row)).toBe('13,6 %');
    expect(markup.columns.find((column) => column.id === 'previousMargin')?.label).toBe(
      'watch.columns.previousMarkup',
    );
    expect(withMarginBasis(list, 'margin')).toBe(list);
  });
});
