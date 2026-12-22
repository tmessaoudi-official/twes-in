// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { of } from 'rxjs';
import { TextsParts } from '../i18n/texts-part';
import { SessionLeft } from '../session/session-left';
import { ChangeReach } from './change-reach';

describe('ChangeReach', () => {
  const dialog = { open: vi.fn() };
  const texts = { open: vi.fn() };

  beforeEach(() => {
    dialog.open.mockReset();
    texts.open.mockReset().mockResolvedValue(undefined);
    TestBed.configureTestingModule({
      providers: [
        { provide: MatDialog, useValue: dialog },
        { provide: TextsParts, useValue: texts },
      ],
    });
  });

  const answering = (answer: boolean | undefined) =>
    dialog.open.mockReturnValue({ afterClosed: () => of(answer) });
  const reached = { uses: [{ kind: 'invoice.draft', count: 2 }], lacking: [] };

  it('saves unasked when the change reaches nothing', async () => {
    const asked = await TestBed.inject(ChangeReach).confirmed('tax', () =>
      Promise.resolve({ uses: [], lacking: [] }),
    );
    expect(asked).toBe(true);
    expect(dialog.open).not.toHaveBeenCalled();
  });

  it.each([
    [true, true],
    [false, false],
    [undefined, false],
  ])(
    'asks when it reaches something, and saves only on the person’s yes (%s)',
    async (answer, saved) => {
      answering(answer);
      expect(
        await TestBed.inject(ChangeReach).confirmed('vat_regime', () => Promise.resolve(reached)),
      ).toBe(saved);
      expect(texts.open).toHaveBeenCalledWith('change-reach');
      expect(dialog.open.mock.calls[0][1].data).toEqual({
        change: 'vat_regime',
        uses: reached.uses,
        lacking: [],
        unread: false,
      });
    },
  );

  it('says a reach it could not read rather than taking it for nothing', async () => {
    answering(true);
    expect(
      await TestBed.inject(ChangeReach).confirmed('customer_regime', () =>
        Promise.reject(new Error('offline')),
      ),
    ).toBe(true);
    expect(dialog.open.mock.calls[0][1].data).toEqual({
      change: 'customer_regime',
      uses: [],
      lacking: [],
      unread: true,
    });
  });

  it('asks once for a save pressed twice while the reach is being read, and says it is asking meanwhile', async () => {
    answering(true);
    const reach = TestBed.inject(ChangeReach);
    let answer: (counts: typeof reached) => void = () => undefined;
    const read = () => new Promise<typeof reached>((resolve) => (answer = resolve));

    expect(reach.asking()).toBe(false);
    const first = reach.confirmed('tax', read);
    expect(reach.asking()).toBe(true);
    const second = reach.confirmed('tax', () => Promise.resolve(reached));
    expect(await second).toBe(false);
    answer(reached);

    expect(await first).toBe(true);
    expect(dialog.open).toHaveBeenCalledTimes(1);
    expect(reach.asking()).toBe(false);
  });

  it('asks nothing and saves nothing once the form it was read for is gone', async () => {
    answering(true);
    let open = true;
    const asked = TestBed.inject(ChangeReach).confirmed(
      'tax',
      async () => {
        open = false;
        return reached;
      },
      () => open,
    );

    expect(await asked).toBe(false);
    expect(dialog.open).not.toHaveBeenCalled();
  });

  it('asks nothing and saves nothing for a session that moved', async () => {
    expect(
      await TestBed.inject(ChangeReach).confirmed('tax', () =>
        Promise.reject(new SessionLeft('/api/companies/c1/tax-components/t1/uses')),
      ),
    ).toBe(false);
    expect(dialog.open).not.toHaveBeenCalled();
  });
});
