// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { AuthFacade } from '../auth/auth-facade';
import { Session } from '../shared/session/session';
import { StepUp } from '../shared/step-up/step-up';
import { SubscriptionApi, SubscriptionRefused } from './subscription-api';
import { SubscriptionFacade } from './subscription-facade';
import type { PaymentRow, SubscriptionView } from './subscription-types';
import { refusedByTheDemo } from '../shared/testing/said-answers';
import { PAGE_FAULT } from '../shared/errors/unknown-refusal';

const declared: PaymentRow = {
  id: 'p1',
  amount: '600.000',
  currency: 'TND',
  method: 'cash',
  paidOn: '2026-09-16',
  reference: null,
  note: null,
  status: 'declared',
  declaredAt: '2026-09-16T10:00:00+00:00',
  decidedAt: null,
  decisionNote: null,
  periodsCovered: null,
};

const unpaid: SubscriptionView = {
  companyId: 'c1',
  stage: 'unpaid',
  access: 'read_only',
  coveredUntil: '2026-08-18T23:59:59+01:00',
  graceEndsAt: '2026-08-25T23:59:59+01:00',
  daysLeft: null,
  trialEndsOn: null,
  paidThrough: '2026-08-18',
  periodCount: 1,
  periodUnit: 'month',
  price: '600.000',
  currency: 'TND',
  openPayment: null,
  payments: [],
  canDeclare: true,
  canWithdraw: false,
};
const held: SubscriptionView = {
  ...unpaid,
  stage: 'held',
  access: 'full',
  daysLeft: 7,
  openPayment: declared,
  payments: [declared],
  canDeclare: false,
  canWithdraw: true,
};

// The proof dialog is answered by the test; `retrying` itself is StepUp's own.
const stepUp = Object.assign(Object.create(StepUp.prototype) as StepUp, {
  request: vi.fn<(intro?: string) => Promise<boolean>>(),
});

describe('SubscriptionFacade', () => {
  const api = {
    ofCompany: vi.fn(),
    declare: vi.fn(),
    withdraw: vi.fn(),
    waiting: vi.fn(),
    confirm: vi.fn(),
    reject: vi.fn(),
  };
  const auth = { load: vi.fn(), refresh: vi.fn() };
  let facade: SubscriptionFacade;

  beforeEach(() => {
    Object.values(api).forEach((fn) => fn.mockReset());
    auth.load.mockReset();
    auth.refresh.mockReset();
    TestBed.configureTestingModule({
      providers: [
        { provide: SubscriptionApi, useValue: api },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: StepUp, useValue: stepUp },
      ],
    });
    facade = TestBed.inject(SubscriptionFacade);
  });

  it('reads the standing of the company it was given', async () => {
    api.ofCompany.mockResolvedValue(unpaid);

    await facade.load('c1');

    expect(api.ofCompany).toHaveBeenCalledWith('c1');
    expect(facade.subscription()).toEqual(unpaid);
    expect(facade.managed()).toBe(true);
    expect(facade.busy()).toBe(false);
  });

  it('tells a company licensing does not manage from one not read yet', async () => {
    api.ofCompany.mockResolvedValue(null);

    await facade.load('c1');

    expect(facade.subscription()).toBeNull();
    expect(facade.managed()).toBe(false);
    expect(facade.error()).toBeNull();
  });

  it('tells a queue of payments read and empty from one not read yet or that could not be', async () => {
    expect(facade.waitingRead()).toBe(false);
    api.waiting.mockRejectedValueOnce(new HttpErrorResponse({ status: 500 }));
    await facade.loadWaiting();
    expect(facade.waitingRead()).toBe(false);
    expect(facade.readFailed()).toBe(true);

    api.waiting.mockResolvedValueOnce([]);
    await facade.loadWaiting();
    expect(facade.waitingRead()).toBe(true);
    expect(facade.readFailed()).toBe(false);
  });

  it('reads the session again after declaring, because a declaration changes what the company may do', async () => {
    api.declare.mockResolvedValue(declared);
    api.ofCompany.mockResolvedValue(held);

    expect(await facade.declare('c1', { ...declared, currency: 'TND' })).toBe(true);

    expect(facade.subscription()?.stage).toBe('held');
    expect(auth.refresh).toHaveBeenCalled();
  });

  it('reads the session again after withdrawing, because the hold ended with the declaration', async () => {
    api.withdraw.mockResolvedValue({ ...declared, status: 'withdrawn' });
    api.ofCompany.mockResolvedValue(unpaid);

    expect(await facade.withdraw('c1', declared.id)).toBe(true);

    expect(api.withdraw).toHaveBeenCalledWith('c1', declared.id);
    expect(facade.subscription()?.stage).toBe('unpaid');
    expect(auth.refresh).toHaveBeenCalled();
  });

  it('keeps why a payment was not withdrawn, decided meanwhile, and leaves the session alone', async () => {
    const decided = { field: '', reason: 'payment_already_decided', params: {} };
    api.withdraw.mockRejectedValue(new SubscriptionRefused('invalid', [decided]));

    expect(await facade.withdraw('c1', declared.id)).toBe(false);

    expect(facade.refusals()).toEqual([decided]);
    expect(auth.refresh).not.toHaveBeenCalled();
  });

  it('keeps the refusal of a declaration and leaves the session alone', async () => {
    api.declare.mockRejectedValue(new SubscriptionRefused('already_declared'));

    expect(await facade.declare('c1', { ...declared, currency: 'TND' })).toBe(false);

    expect(facade.error()).toBe('already_declared');
    expect(auth.refresh).not.toHaveBeenCalled();
  });

  it('keeps what a refused declaration or decision named, until the next one is sent', async () => {
    const amount = { field: 'amount', reason: 'invalid_amount', params: { decimals: 3 } };
    api.declare.mockRejectedValue(new SubscriptionRefused('invalid', [amount]));
    expect(await facade.declare('c1', { ...declared, currency: 'TND' })).toBe(false);
    expect(facade.refusals()).toEqual([amount]);

    const decided = { field: '', reason: 'payment_already_decided', params: {} };
    api.reject.mockRejectedValue(new SubscriptionRefused('invalid', [decided]));
    expect(await facade.reject('p1', null)).toBe(false);
    expect(facade.refusals()).toEqual([decided]);

    api.reject.mockResolvedValue(declared);
    api.waiting.mockResolvedValue([]);
    expect(await facade.reject('p1', null)).toBe(true);
    expect(facade.refusals()).toEqual([]);
  });

  it("adds nothing of its own to the demo's refusal of a declaration, which the toast has said", async () => {
    api.declare.mockRejectedValue(refusedByTheDemo(new SubscriptionRefused('refused')));

    expect(await facade.declare('c1', { ...declared, currency: 'TND' })).toBe(false);

    expect(facade.error()).toBeNull();
  });

  it("reads the operator's queue again after each decision", async () => {
    api.waiting.mockResolvedValue([]);
    api.confirm.mockResolvedValue({ ...declared, status: 'confirmed' });

    expect(await facade.confirm('p1', 2, null)).toBe(true);

    expect(api.confirm).toHaveBeenCalledWith('p1', 2, null);
    expect(api.waiting).toHaveBeenCalled();
    expect(facade.waiting()).toEqual([]);
  });

  it('says a fault of the page as one, reported, and a lost connection as the network', async () => {
    const report = vi.spyOn(globalThis, 'reportError').mockImplementation(() => undefined);
    const fault = new Error('boom');
    api.waiting.mockRejectedValue(fault);

    await facade.loadWaiting();

    expect(facade.error()).toEqual({ unknown: PAGE_FAULT });
    expect(report).toHaveBeenCalledWith(fault);
    report.mockRestore();

    api.waiting.mockRejectedValue(new HttpErrorResponse({ status: 0 }));
    await facade.loadWaiting();
    expect(facade.error()).toBe('network');
  });

  // docs/SPEC.md § 7, the step-up list: an operator's decision on a payment is a platform write.
  it('asks the operator for the proof the platform wants, then records the decision', async () => {
    stepUp.request.mockReset().mockResolvedValue(true);
    api.waiting.mockResolvedValue([]);
    api.confirm
      .mockRejectedValueOnce(new SubscriptionRefused('step_up_required'))
      .mockResolvedValueOnce({ ...declared, status: 'confirmed' });

    expect(await facade.confirm('p1', 2, null)).toBe(true);

    expect(stepUp.request).toHaveBeenCalledWith('step_up.intro_change');
    expect(api.confirm).toHaveBeenCalledTimes(2);
  });

  it('records nothing when the operator does not give the proof', async () => {
    stepUp.request.mockReset().mockResolvedValue(false);
    api.reject.mockRejectedValue(new SubscriptionRefused('step_up_required'));

    expect(await facade.reject('p1', null)).toBe(false);

    expect(api.reject).toHaveBeenCalledTimes(1);
    expect(api.waiting).not.toHaveBeenCalled();
    expect(facade.error()).toBe('step_up_required');
  });
});
