// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideQuietFeedback } from '../testing/feedback';
import { announceSaved } from '../testing/live';
import { followPickedNames, type PickedRecord } from './picked-names';

interface Vendor extends PickedRecord {
  readonly terms: number;
}

const agil: Vendor = { id: 'v1', number: 'FRN-1', name: 'Agil', terms: 30 };
const steg: Vendor = { id: 'v2', number: 'FRN-2', name: 'STEG', terms: 0 };

describe('followPickedNames', () => {
  const picked = signal<Vendor | null>(null);
  let known: Map<string, Vendor>;
  let saved: string | null;
  const read = vi.fn<(ids: readonly string[]) => Promise<readonly Vendor[] | null>>();

  beforeEach(() => {
    vi.useFakeTimers();
    picked.set(agil);
    known = new Map([['v1', agil]]);
    saved = 'v1';
    read.mockReset().mockResolvedValue([{ ...agil, name: 'Agil Sfax', terms: 60 }]);
    TestBed.configureTestingModule({ providers: [...provideQuietFeedback()] });
    TestBed.runInInjectionContext(() =>
      followPickedNames({ kind: 'vendor', picked, known, saved: () => saved, read }),
    );
  });
  afterEach(() => vi.useRealTimers());

  async function renamed(): Promise<void> {
    const said = announceSaved('vendor', 'v1');
    await vi.runAllTimersAsync();
    await said;
  }

  it('shows the picked record by its new name, and leaves the rest of its row as it was picked', async () => {
    await renamed();
    expect(read.mock.calls).toEqual([[['v1']]]);
    expect(picked()).toEqual({ ...agil, name: 'Agil Sfax' });
    expect(known.get('v1')).toEqual({ ...agil, name: 'Agil Sfax' });
  });

  it('renames the saved record a pick would be undone to, and leaves the one picked since', async () => {
    known.set('v2', steg);
    picked.set(steg);
    await renamed();
    expect(read.mock.calls).toEqual([[['v2', 'v1']]]);
    expect(picked()).toEqual(steg);
    expect(known.get('v1')?.name).toBe('Agil Sfax');
  });

  it('leaves the record picked while the names were on their way', async () => {
    read.mockImplementation(async () => {
      picked.set(steg);
      return [{ ...agil, name: 'Agil Sfax' }];
    });
    await renamed();
    expect(picked()).toEqual(steg);
  });

  it('keeps the name it has when the read fails, and reads nothing where nobody is picked', async () => {
    read.mockResolvedValue(null);
    await renamed();
    expect(picked()).toEqual(agil);

    read.mockClear();
    picked.set(null);
    saved = null;
    await renamed();
    expect(read).not.toHaveBeenCalled();
  });
});
