// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { PurchasesApi, PurchasesRefused } from './purchases-api';
import { PurchasesFacade } from './purchases-facade';
import type {
  PurchaseOrderInput,
  PurchaseOrderRow,
  ReceiptInput,
  Receiving,
} from './purchases-types';

const draft: PurchaseOrderRow = {
  id: 'o1',
  version: 4,
  offersCancel: true,
  number: null,
  status: 'draft',
  vendorId: 'v1',
  vendorName: 'Sotumag',
  recordedVendorNumber: null,
  establishmentId: null,
  issueDate: null,
  expectedOn: null,
  late: false,
  remarksPrinted: null,
  notesInternal: null,
  lines: [],
  totalNet: '0.000',
  currencyScale: 3,
  receipts: [],
  receivers: null,
  receiverRule: 'optional',
  printable: true,
};
const sent: PurchaseOrderRow = { ...draft, version: 6, status: 'sent', number: 'BC-2026-0007' };
const input: PurchaseOrderInput = {
  vendorId: 'v1',
  establishmentId: null,
  expectedOn: null,
  remarksPrinted: 'Livrer au dépôt',
  notesInternal: null,
  lines: [],
};
const receipt: ReceiptInput = {
  receivedOn: '2026-10-12',
  supplierReference: null,
  apply: null,
  lines: [],
  receivedBy: null,
};
const receiving: Receiving = { places: [], homes: {}, asksCostBasis: false };

describe('PurchasesFacade', () => {
  const api = {
    order: vi.fn(),
    revise: vi.fn(),
    send: vi.fn(),
    cancel: vi.fn(),
    receiving: vi.fn(),
    receive: vi.fn(),
    correctReceiver: vi.fn(),
    pickVendors: vi.fn(),
  };
  let facade: PurchasesFacade;

  beforeEach(() => {
    Object.values(api).forEach((fn) => fn.mockReset());
    api.order.mockImplementation(async (_company: string, id: string) => ({ ...draft, id }));
    TestBed.configureTestingModule({ providers: [{ provide: PurchasesApi, useValue: api }] });
    facade = TestBed.inject(PurchasesFacade);
  });

  it('says an order it could not read as a read’s failure, and reads it again', async () => {
    api.order.mockRejectedValueOnce(new PurchasesRefused('network'));
    await facade.loadOrder('c1', 'o1');
    expect([facade.order(), facade.error(), facade.readFailed()]).toEqual([null, 'network', true]);

    await facade.loadOrder('c1', 'o1');
    expect([facade.order()?.id, facade.error(), facade.readFailed()]).toEqual(['o1', null, false]);
  });

  it('sends an order only once it is saved, telling the save was kept before sending answers', async () => {
    const order: string[] = [];
    api.revise.mockImplementation(async () => (order.push('revise'), { ...draft, version: 5 }));
    api.send.mockImplementation(async () => (order.push('send'), sent));

    expect(await facade.reviseAndSend('c1', 'o1', input, 4, () => order.push('revised'))).toEqual(
      sent,
    );

    expect(api.revise).toHaveBeenCalledWith('c1', 'o1', input, 4);
    expect(order).toEqual(['revise', 'revised', 'send']);
    expect(facade.order()).toEqual(sent);
  });

  // The next save sends the version shown: were the former one kept, it would be refused as saved by someone else.
  it('stands on what was saved when only the sending is refused, and says that refusal', async () => {
    await facade.loadOrder('c1', 'o1');
    const saved = { ...draft, version: 5, remarksPrinted: 'Livrer au dépôt' };
    const refusals = [
      { field: 'vendorId', reason: 'vendor_deactivated', params: { number: 'F1' } },
    ];
    api.revise.mockResolvedValue(saved);
    api.send.mockRejectedValue(new PurchasesRefused('invalid', 'vendorId', refusals));
    const shownWhenTold: unknown[] = [];

    expect(
      await facade.reviseAndSend('c1', 'o1', input, 4, () => shownWhenTold.push(facade.order())),
    ).toBeNull();

    expect(shownWhenTold).toEqual([saved]);
    expect(facade.order()).toEqual(saved);
    expect(facade.error()).toBe('invalid');
    expect(facade.refused()).toBe('vendorId');
    expect(facade.refusals()).toEqual(refusals);
    expect(facade.readFailed()).toBe(false);
  });

  it('sends nothing when the save is refused, and tells no save', async () => {
    const revised = vi.fn();
    api.revise.mockRejectedValue(new PurchasesRefused('record_changed'));

    expect(await facade.reviseAndSend('c1', 'o1', input, 4, revised)).toBeNull();

    expect(revised).not.toHaveBeenCalled();
    expect(api.send).not.toHaveBeenCalled();
    expect(facade.error()).toBe('record_changed');
  });

  it('holds the screen while a receipt is prepared, so a second press opens no second one', async () => {
    let answer: (value: Receiving) => void = () => undefined;
    api.receiving.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));

    const prepared = facade.receiving('c1', 'o1');
    expect(facade.busy()).toBe(true);
    answer(receiving);
    expect(await prepared).toEqual(receiving);
    expect(facade.busy()).toBe(false);

    api.receiving.mockRejectedValueOnce(new PurchasesRefused('conflict'));
    expect(await facade.receiving('c1', 'o1')).toBeNull();
    expect([facade.error(), facade.busy()]).toEqual(['conflict', false]);
  });

  it('names the line and the reason a receipt was refused on, until the next step', async () => {
    await facade.loadOrder('c1', 'o1');
    const refusals = [{ field: 'lines[2].lotCode', reason: 'lot_required', params: {} }];
    api.receive.mockRejectedValueOnce(
      new PurchasesRefused('invalid', 'lines[2].lotCode', refusals),
    );

    expect(await facade.receive('c1', 'o1', receipt)).toBeNull();
    expect([facade.refused(), facade.refusals()]).toEqual(['lines[2].lotCode', refusals]);
    expect(facade.order()?.status).toBe('draft');

    api.receive.mockResolvedValueOnce({ ...sent, status: 'received' });
    expect((await facade.receive('c1', 'o1', receipt))?.status).toBe('received');
    expect([facade.refused(), facade.refusals(), facade.error()]).toEqual([null, [], null]);
    expect(facade.order()?.status).toBe('received');
  });

  it('puts right who received an order left since, without showing it over the one open', async () => {
    await facade.loadOrder('c1', 'o1');
    await facade.loadOrder('c1', 'o2');
    const corrected = { ...sent, receivers: 'Sami Ben Ali' };
    api.correctReceiver.mockResolvedValue(corrected);

    expect(await facade.correctReceiver('c1', 'o1', 'r1', null)).toEqual({ kept: corrected });
    expect(facade.order()?.id).toBe('o2');

    await facade.loadOrder('c1', 'o1');
    expect(await facade.correctReceiver('c1', 'o1', 'r1', null)).toEqual({ kept: corrected });
    expect(facade.order()).toEqual(corrected);
  });

  it('hands the dialog what « Reçu par » was refused on, keeping it off the screen behind it', async () => {
    const refusals = [{ field: 'receivedBy', reason: 'receiver_required', params: {} }];
    api.correctReceiver.mockRejectedValueOnce(
      new PurchasesRefused('invalid', 'receivedBy', refusals),
    );

    expect(await facade.correctReceiver('c1', 'o1', 'r1', null)).toEqual({ refused: refusals });
    expect([facade.error(), facade.refusals()]).toEqual([null, []]);
  });

  it('answers a failed pick with nothing and says why, the screen left usable while it is asked', async () => {
    let refuse: (reason: unknown) => void = () => undefined;
    api.pickVendors.mockReturnValueOnce(new Promise((_, reject) => (refuse = reject)));

    const picked = facade.pickVendors('c1', { words: 'sotu' });
    expect(facade.busy()).toBe(false);
    refuse(new PurchasesRefused('network'));

    expect(await picked).toEqual([]);
    expect(facade.error()).toBe('network');
  });
});
