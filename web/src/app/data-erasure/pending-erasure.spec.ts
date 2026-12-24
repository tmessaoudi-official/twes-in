// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { DataErasureApi, ErasureRefused, type Erasure } from './data-erasure-api';
import { PendingErasure } from './pending-erasure';
import { refusedFor } from '../shared/errors/said-already';
import { LiveChanges } from '../shared/realtime/live-changes';
import { SessionLeft } from '../shared/session/session-left';

describe('PendingErasure', () => {
  const pending = vi.fn<(companyId: string) => Promise<Erasure | null>>();
  const undo = vi.fn<(companyId: string, id: string) => Promise<Erasure>>();
  const shown = { id: 'e1' } as Erasure;

  beforeEach(() => {
    pending.mockReset();
    undo.mockReset();
    TestBed.configureTestingModule({
      providers: [{ provide: DataErasureApi, useValue: { pending, undo } }],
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

  // The first undo's answer was lost, or another owner undid it: what was asked is already so.
  it('takes an erasure undone already as undone, and reads every screen of the tab again', async () => {
    const readAgain = vi.spyOn(TestBed.inject(LiveChanges), 'readAgain');
    const banner = TestBed.inject(PendingErasure);
    banner.shown(shown);
    undo.mockRejectedValue(new ErasureRefused('erasure_undone'));

    expect(await banner.undo('c1')).toBe(shown);

    expect(banner.erasure()).toBeNull();
    expect(readAgain).toHaveBeenCalledOnce();
  });

  it('takes the banner down on an erasure become final, and says it never came back', async () => {
    const banner = TestBed.inject(PendingErasure);
    banner.shown(shown);
    undo.mockRejectedValue(new ErasureRefused('erasure_final'));

    await expect(banner.undo('c1')).rejects.toMatchObject({ code: 'erasure_final' });

    expect(banner.erasure()).toBeNull();
  });
});
