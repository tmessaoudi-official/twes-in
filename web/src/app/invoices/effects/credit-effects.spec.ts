// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { EFFECT_TEXTS } from '../../shared/effects/effects';
import { Feedback } from '../../shared/feedback/feedback';
import { FormatFacade } from '../../shared/i18n/format-facade';
import { TextsParts } from '../../shared/i18n/texts-part';
import { provideQuietFeedback, type RecordedFeedback } from '../../shared/testing/feedback';
import { CREDIT_GIVEN_BACK, CreditEffects, KEPT_ON_CREDIT } from './credit-effects';

describe('CreditEffects', () => {
  const texts = { open: vi.fn() };

  beforeEach(() => {
    texts.open.mockReset().mockResolvedValue(undefined);
    TestBed.configureTestingModule({
      providers: [
        provideQuietFeedback(),
        { provide: TextsParts, useValue: texts },
        { provide: FormatFacade, useValue: { amount: (value: string) => `${value} TND` } },
      ],
    });
  });

  const said = () =>
    (TestBed.inject(Feedback) as RecordedFeedback).said.map(({ key, params }) => ({ key, params }));

  it('says the credit a deleted payment gave back to the customer, in its own texts', async () => {
    await TestBed.inject(CreditEffects).say([
      { kind: CREDIT_GIVEN_BACK, id: 'i1', params: { amount: '250.000' } },
    ]);

    expect(texts.open).toHaveBeenCalledWith(EFFECT_TEXTS);
    expect(said()).toEqual([
      { key: 'effects.credit.given_back', params: { amount: '250.000 TND' } },
    ]);
  });

  it('says it without a figure when the answer folded it', async () => {
    await TestBed.inject(CreditEffects).say([
      { kind: CREDIT_GIVEN_BACK, id: null, params: {}, count: 2 },
    ]);

    expect(said()).toEqual([{ key: 'effects.credit.given_back_unnamed', params: {} }]);
  });

  it('says what of a cashed cheque went on the customer’s credit, each kind in its own words', async () => {
    await TestBed.inject(CreditEffects).say([
      { kind: KEPT_ON_CREDIT, id: 'i1', params: { amount: '40.000' } },
      { kind: CREDIT_GIVEN_BACK, id: null, params: {}, count: 2 },
    ]);
    await TestBed.inject(CreditEffects).say([
      { kind: KEPT_ON_CREDIT, id: null, params: {}, count: 2 },
    ]);

    expect(said()).toEqual([
      { key: 'effects.credit.given_back_unnamed', params: {} },
      { key: 'effects.credit.kept', params: { amount: '40.000 TND' } },
      { key: 'effects.credit.kept_unnamed', params: {} },
    ]);
  });
});
