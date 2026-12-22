// SPDX-License-Identifier: AGPL-3.0-or-later

import { OpenSubject } from './open-subject';
import { LatestRequest } from './request-state';

/** A call that answers only when told to. */
function pending<T>() {
  let answer!: (value: T) => void;
  let refuse!: (error: unknown) => void;
  const promise = new Promise<T>((resolve, reject) => {
    answer = resolve;
    refuse = reject;
  });
  return { ask: () => promise, answer, refuse };
}

describe('OpenSubject', () => {
  let shown: string[];
  let left: number;
  let record: OpenSubject;
  const show = (answer: string) => {
    shown = [...shown, answer];
  };

  beforeEach(() => {
    shown = [];
    left = 0;
    record = new OpenSubject(() => (left += 1));
  });

  it('shows the record opened last, whichever answers last, and says nothing of the other’s failure', async () => {
    const a = pending<string>();
    const refused = pending<string>();
    const b = pending<string>();
    const reads = [
      record.open('a', a.ask, show),
      record.open('r', refused.ask, show),
      record.open('b', b.ask, show),
    ];
    b.answer('b');
    a.answer('a');
    refused.refuse(new Error('late'));

    expect(await Promise.all(reads)).toEqual([false, false, true]);
    expect(shown).toEqual(['b']);
  });

  it('lets the failure of the record still open through', async () => {
    await expect(record.open('a', () => Promise.reject(new Error('lost')), show)).rejects.toThrow(
      'lost',
    );
  });

  it('empties what is held once another is opened, never for the same one read again', async () => {
    await record.open('a', async () => 'a', show);
    await record.open('a', async () => 'a again', show);
    expect(left).toBe(0);

    const b = pending<string>();
    const opening = record.open('b', b.ask, show);
    expect(left).toBe(1);
    b.answer('b');
    await opening;
    expect(left).toBe(1);
  });

  it('reads again only the record still open', async () => {
    await record.open('b', async () => 'b', show);
    const ask = vi.fn(async () => 'a');

    expect(await record.again('a', ask, show)).toBe(false);
    expect(ask).not.toHaveBeenCalled();
    expect(await record.again('b', async () => 'b again', show)).toBe(true);
    expect(shown).toEqual(['b', 'b again']);
  });

  it('shows what a write answered only while its record is open, and answers it all the same', async () => {
    await record.open('b', async () => 'b', show);
    expect(await record.act('a', async () => 'a saved', show)).toBe('a saved');

    const saving = pending<string>();
    const saved = record.act('b', saving.ask, show);
    await record.open('c', async () => 'c', show);
    saving.answer('b saved');
    await saved;

    expect(shown).toEqual(['b', 'c']);
  });

  it('keeps what a write answered over a read of the record already on its way', async () => {
    await record.open('a', async () => 'a', show);
    const stale = pending<string>();
    const reading = record.open('a', stale.ask, show);
    await record.act('a', async () => 'a saved', show);
    stale.answer('a before the save');

    expect(await reading).toBe(false);
    expect(shown).toEqual(['a', 'a saved']);
  });

  it('empties what it held and drops the answer on its way once closed', async () => {
    const emptied = vi.fn();
    const panel = new OpenSubject(emptied);
    const late = pending<string>();
    const reading = panel.open('a', late.ask, show);
    emptied.mockClear();
    panel.close();
    expect(emptied).toHaveBeenCalledOnce();
    late.answer('a');
    expect(await reading).toBe(false);
    expect(await panel.again('a', async () => 'a', show)).toBe(false);
    expect(shown).toEqual([]);
  });

  it('reads a part on its own, in order and while its record is open, without dropping the record’s own read', async () => {
    const contacts = new LatestRequest();
    const whole = pending<string>();
    const reading = record.open('a', whole.ask, show);
    const early = pending<string>();
    const earlier = record.beside(contacts, 'a', early.ask, show);
    expect(await record.beside(contacts, 'a', async () => 'its contacts', show)).toBe(true);
    early.answer('its contacts before');
    whole.answer('a');
    expect(await Promise.all([reading, earlier])).toEqual([true, false]);
    expect(shown).toEqual(['its contacts', 'a']);

    const late = pending<string>();
    const lost = pending<string>();
    const answered = record.beside(contacts, 'a', late.ask, show);
    const refused = record.beside(new LatestRequest(), 'a', lost.ask, show);
    await record.open('b', async () => 'b', show);
    late.answer('the contacts of a');
    lost.refuse(new Error('late'));
    expect(await Promise.all([answered, refused])).toEqual([false, false]);
    expect(await record.beside(contacts, 'a', async () => 'the contacts of a', show)).toBe(false);
    expect(shown).toEqual(['its contacts', 'a', 'b']);
  });

  it('stands on the record a write opened: the one created, or a copy', async () => {
    await record.open(null, async () => 'new', show);
    await record.act(
      null,
      async () => 'x',
      show,
      (answer) => answer,
    );
    await record.act('x', async () => 'x saved', show);
    expect(shown).toEqual(['new', 'x', 'x saved']);
    expect(record.isOpen(null)).toBe(false);
    expect(left).toBe(0);
  });

  it('takes a write made before anything was opened as the screen’s', async () => {
    await record.act('a', async () => 'a saved', show);
    expect(shown).toEqual(['a saved']);
  });
});
