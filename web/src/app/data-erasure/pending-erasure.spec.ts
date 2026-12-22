// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { DataErasureApi, ErasureRefused, type Erasure } from './data-erasure-api';
import { PendingErasure } from './pending-erasure';
import { refusedFor } from '../shared/errors/said-already';
import { SessionLeft } from '../shared/session/session-left';

describe('PendingErasure', () => {
  const pending = vi.fn<(companyId: string) => Promise<Erasure | null>>();
  const shown = { id: 'e1' } as Erasure;

  beforeEach(() => {
    pending.mockReset();
    TestBed.configureTestingModule({
      providers: [{ provide: DataErasureApi, useValue: { pending } }],
    });
  });

  it.each([
    ['the network lost', new ErasureRefused('network')],
    ['an answer the screen has no words for', new ErasureRefused({ unknown: 'brand_new' })],
  ])('keeps the banner it showed when %s', async (_, refused) => {
    const banner = TestBed.inject(PendingErasure);
    banner.shown(shown);
    pending.mockRejectedValue(refused);
    await banner.load('c1');
    expect(banner.erasure()).toBe(shown);
  });

  it('never brings back an erasure another read has since taken down', async () => {
    const banner = TestBed.inject(PendingErasure);
    let late: (erasure: Erasure) => void = () => undefined;
    pending.mockReturnValueOnce(new Promise((resolve) => (late = resolve)));
    const asked = banner.load('c1');
    banner.shown(null);
    late(shown);
    await asked;
    expect(banner.erasure()).toBeNull();
  });

  it('takes the banner down on a refusal it knows, such as the reader not being the owner', async () => {
    const banner = TestBed.inject(PendingErasure);
    banner.shown(shown);
    pending.mockRejectedValue(new ErasureRefused('owner_only'));
    await banner.load('c1');
    expect(banner.erasure()).toBeNull();
  });

  it.each([
    ['as it came', new SessionLeft('/api/companies/c1/erasures/pending')],
    [
      'under the refusal read from it',
      refusedFor(new SessionLeft('/x'), new ErasureRefused('owner_only')),
    ],
  ])('keeps the banner for an answer dropped because the session moved, %s', async (_, left) => {
    const banner = TestBed.inject(PendingErasure);
    banner.shown(shown);
    pending.mockRejectedValue(left);
    await banner.load('c1');
    expect(banner.erasure()).toBe(shown);
  });
});
