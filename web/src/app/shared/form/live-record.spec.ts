// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { FormControl, FormGroup } from '@angular/forms';
import { Feedback } from '../feedback/feedback';
import { type LiveChange, LiveChanges } from '../realtime/live-changes';
import { provideQuietFeedback, type RecordedFeedback } from '../testing/feedback';
import type { DescriptorFormGroup } from './form-builder';
import type { FieldValue, FormValues } from './form-types';
import { type LivePart, liveRecord } from './live-record';

function group(values: Record<string, FieldValue>): DescriptorFormGroup {
  return new FormGroup(
    Object.fromEntries(Object.entries(values).map(([id, value]) => [id, new FormControl(value)])),
  );
}

const nadia = { id: 'u2', name: 'Nadia' };
const saved = { name: 'Durand', phone: '0612' };

describe('liveRecord', () => {
  let handlers: { kinds: readonly string[]; handler: (changes: readonly LiveChange[]) => void }[];
  let readAgain: (() => void)[];
  let readsOn: { kinds: readonly string[]; reload: () => Promise<unknown> }[];
  let reloads: number;
  let version: ReturnType<typeof signal<number | null>>;

  function setUp(
    initial: FormValues = saved,
    parts: LivePart[] = [],
    matches?: (change: LiveChange) => boolean,
    kind: string | readonly string[] = 'customer',
  ) {
    handlers = [];
    readAgain = [];
    readsOn = [];
    reloads = 0;
    version = signal<number | null>(1);
    TestBed.configureTestingModule({
      providers: [
        ...provideQuietFeedback(),
        {
          provide: LiveChanges,
          useValue: {
            on: (kinds: readonly string[], handler: (changes: readonly LiveChange[]) => void) =>
              handlers.push({ kinds, handler }),
            onReadAgain: (read: () => void) => readAgain.push(read),
            reloadOn: (kinds: readonly string[], reload: () => Promise<unknown>) =>
              readsOn.push({ kinds, reload }),
          },
        },
      ],
    });
    const id = signal<string | null>('c1');
    const form = signal<DescriptorFormGroup | null>(group(initial));
    const current = signal<FormValues | null>(initial);
    let next: FormValues | null = initial;
    const sync = TestBed.runInInjectionContext(() =>
      liveRecord({
        kind,
        id,
        form,
        reload: async () => {
          reloads++;
          current.set(next);
        },
        saved: current,
        version,
        parts,
        ...(matches ? { matches } : {}),
      }),
    );
    TestBed.tick();
    const feedback = TestBed.inject(Feedback) as RecordedFeedback;
    return {
      id,
      form,
      sync,
      feedback,
      current,
      /** What the record holds when it is next read, with nothing said about it. */
      nowSaved: (values: FormValues) => {
        next = values;
      },
      savedElsewhere: async (values: FormValues | null, change: Partial<LiveChange> = {}) => {
        next = values;
        handlers[0].handler([
          { kind: 'customer', id: 'c1', action: 'customer.revised', actor: nadia, ...change },
        ]);
        await new Promise((resolve) => setTimeout(resolve));
      },
    };
  }

  it('listens to its own kind, and ignores another record of that kind', async () => {
    const page = setUp();

    await page.savedElsewhere({ ...saved, phone: '0698' }, { id: 'c2' });

    expect(handlers.map((listener) => listener.kinds)).toEqual([['customer']]);
    expect(reloads).toBe(0);
    expect(page.form()?.controls['phone'].value).toBe('0612');
  });

  it('listens to every kind a record is saved under, such as a product and its homes', async () => {
    const page = setUp(saved, [], undefined, ['product', 'product_home_location']);

    await page.savedElsewhere({ ...saved, phone: '0698' }, { kind: 'product_home_location' });

    expect(handlers.map((listener) => listener.kinds)).toEqual([
      ['product', 'product_home_location'],
    ]);
    expect(page.form()?.controls['phone'].value).toBe('0698');
  });

  describe('when a default the company shares moves, which the record as the API answers it may read', () => {
    it('reads the record again quietly and takes it, naming nobody, while what is typed stays', async () => {
      const page = setUp();
      page.form()?.controls['name'].setValue('Durant');
      page.nowSaved({ ...saved, phone: '0698' });

      expect(readsOn.map((reader) => reader.kinds)).toEqual([[]]);
      await readsOn[0]!.reload();

      expect(reloads).toBe(1);
      expect(page.form()?.controls['phone'].value).toBe('0698');
      expect(page.form()?.controls['name'].value).toBe('Durant');
      expect(page.feedback.said).toEqual([]);
    });

    it('leaves an editor of settings to hear them as its own record, saying who moved them', () => {
      setUp(saved, [], () => true, 'setting');

      expect(readsOn).toEqual([]);
    });
  });

  it('on a quiet form, reads the record again, takes it and says who changed it', async () => {
    const page = setUp();

    await page.savedElsewhere({ ...saved, phone: '0698' });

    expect(reloads).toBe(1);
    expect(page.form()?.controls['phone'].value).toBe('0698');
    expect([...page.sync.updated()]).toEqual(['phone']);
    expect(page.feedback.said).toEqual([
      { kind: 'notice', key: 'live.notice', params: { name: 'Nadia' } },
    ]);
  });

  it('stays silent when the other save changed nothing this form shows', async () => {
    const page = setUp();

    await page.savedElsewhere({ ...saved });

    expect(reloads).toBe(1);
    expect(page.feedback.said).toEqual([]);
  });

  it('hears the changes a page says are its own, whatever record they name', async () => {
    const page = setUp(saved, [], (change) => change.kind === 'customer');

    await page.savedElsewhere({ ...saved, phone: '0698' }, { id: 'setting-row-7' });

    expect(reloads).toBe(1);
    expect(page.form()?.controls['phone'].value).toBe('0698');
  });

  it('reads the record again on a change of many records of its kind, since it may be one of them', async () => {
    const page = setUp();

    await page.savedElsewhere({ ...saved, phone: '0698' }, { id: null, bulk: true, count: 40 });

    expect(reloads).toBe(1);
    expect(page.form()?.controls['phone'].value).toBe('0698');
    expect(page.feedback.said).toEqual([
      { kind: 'notice', key: 'live.notice', params: { name: 'Nadia' } },
    ]);
  });

  it('reads the record again on a change of many records, whatever the page says is its own', async () => {
    const page = setUp(saved, [], (change) => change.id === 'setting-row-7');

    await page.savedElsewhere({ ...saved, phone: '0698' }, { id: null, bulk: true, count: 40 });

    expect(reloads).toBe(1);
  });

  it('lets a change naming no record and not of many records pass by', async () => {
    const page = setUp();

    await page.savedElsewhere({ ...saved, phone: '0698' }, { id: null });

    expect(reloads).toBe(0);
  });

  it('says someone changed it when the actor has no name', async () => {
    const page = setUp();

    await page.savedElsewhere({ ...saved, phone: '0698' }, { actor: null });

    expect(page.feedback.said).toEqual([
      { kind: 'notice', key: 'live.notice_someone', params: {} },
    ]);
  });

  it('while typing, keeps the typed field and shows the banner instead of a toast', async () => {
    const page = setUp();
    page.form()?.controls['phone'].setValue('0613');

    await page.savedElsewhere({ ...saved, phone: '0698' });

    expect(page.form()?.controls['phone'].value).toBe('0613');
    expect(page.sync.changedBy()).toEqual(nadia);
    expect(page.feedback.said).toEqual([]);
  });

  describe('when the tab reads everything again, a delete having found nothing there', () => {
    async function readEverythingAgain(): Promise<void> {
      for (const read of readAgain) read();
      await new Promise((resolve) => setTimeout(resolve));
    }

    it('on a quiet form, takes what is saved without a word, as the person did it', async () => {
      const page = setUp();
      page.nowSaved({ ...saved, phone: '0698' });

      await readEverythingAgain();

      expect(reloads).toBe(1);
      expect(page.form()?.controls['phone'].value).toBe('0698');
      expect(page.sync.changedBy()).toBeNull();
      expect(page.feedback.said).toEqual([]);
    });

    it('while typing, keeps what is typed, takes what the person’s own delete moved and stands on its version, with no banner', async () => {
      const page = setUp();
      page.form()?.controls['phone'].setValue('0613');
      version.set(2);
      page.nowSaved({ ...saved, name: 'Dupont' });

      await readEverythingAgain();

      expect(reloads).toBe(1);
      expect(page.form()?.controls['phone'].value).toBe('0613');
      expect(page.form()?.controls['name'].value).toBe('Dupont');
      // The next save sends the version the delete moved to, never refused as another person's change.
      expect(page.sync.version()).toBe(2);
      expect(page.sync.changedBy()).toBeNull();
      expect(page.feedback.said).toEqual([]);
    });
  });

  describe('with the version a save sends back', () => {
    it('stands on the version its form was built from, not on one read since', () => {
      const page = setUp();

      version.set(2);

      expect(page.sync.version()).toBe(1);
    });

    it('moves to the version it merged, and to the one this tab saved', async () => {
      const page = setUp();
      version.set(2);
      await page.savedElsewhere({ ...saved, phone: '0698' });
      expect(page.sync.version()).toBe(2);

      version.set(3);
      page.sync.savedHere(page.form() as DescriptorFormGroup, page.sync.sending());

      expect(page.sync.version()).toBe(3);
    });

    it('after this tab saved something kept beside the form, stands on the version it left and keeps what is typed, quietly', async () => {
      const page = setUp();
      page.form()?.controls['name'].setValue('Durand & fils');
      version.set(2);
      page.nowSaved({ ...saved });

      await page.sync.savedBeside();

      expect(reloads).toBe(1);
      expect(page.form()?.controls['name'].value).toBe('Durand & fils');
      expect(page.sync.version()).toBe(2);
      expect(page.feedback.said).toEqual([]);
    });

    it('on « Réessayer » after a read that failed, takes what the record became, keeps what is typed and says nothing', async () => {
      const page = setUp();
      page.form()?.controls['name'].setValue('Durand & fils');
      version.set(2);
      page.nowSaved({ ...saved, phone: '0698' });

      await page.sync.readAgain();

      expect(page.form()?.value).toEqual({ name: 'Durand & fils', phone: '0698' });
      expect(page.sync.version()).toBe(2);
      expect(page.feedback.said).toEqual([]);
    });

    it('after a save refused as made over a version saved since, reads it again, merges it and says nothing was saved', async () => {
      const page = setUp();
      page.form()?.controls['name'].setValue('Durand & fils');
      version.set(2);
      page.nowSaved({ ...saved, phone: '0698' });

      expect(await page.sync.savedElsewhere(page.sync.sending())).toBe('theirs');

      expect(reloads).toBe(1);
      expect(page.form()?.controls['name'].value).toBe('Durand & fils');
      expect(page.form()?.controls['phone'].value).toBe('0698');
      expect(page.sync.version()).toBe(2);
      expect(page.feedback.said).toEqual([
        { kind: 'failure', key: 'live.saved_since', params: undefined },
      ]);
    });

    it('takes a version saved since that holds exactly what is typed here as this tab saving it, its answer lost, and says nothing itself', async () => {
      const page = setUp();
      page.form()?.controls['name'].setValue('Durand & fils');
      version.set(2);
      page.nowSaved({ ...saved, name: 'Durand & fils' });

      expect(await page.sync.savedElsewhere(page.sync.sending())).toBe('mine');

      expect(reloads).toBe(1);
      expect(page.form()?.pristine).toBe(true);
      expect(page.sync.version()).toBe(2);
      expect(page.sync.typedIn(page.form() as DescriptorFormGroup)).toBe(false);
      expect(page.feedback.said).toEqual([]);
    });

    it('reads a decimal as the API keeps it: 1350 typed is 1350.000 saved, and the form then shows what was kept', async () => {
      const page = setUp({ name: 'Durand', price: '1300.000' });
      page.form()?.controls['price'].setValue('1350');
      version.set(2);
      page.nowSaved({ name: 'Durand', price: '1350.000' });

      expect(await page.sync.savedElsewhere(page.sync.sending())).toBe('mine');

      expect(page.form()?.controls['price'].value).toBe('1350.000');
      expect(page.feedback.said).toEqual([]);
    });

    it('is not this tab’s save when another field changed beside what is typed, nor when nothing was typed', async () => {
      const typed = setUp();
      typed.form()?.controls['name'].setValue('Durand & fils');
      version.set(2);
      typed.nowSaved({ name: 'Durand & fils', phone: '0698' });
      expect(await typed.sync.savedElsewhere(typed.sync.sending())).toBe('theirs');

      TestBed.resetTestingModule();
      const quiet = setUp();
      version.set(2);
      quiet.nowSaved({ ...saved });
      expect(await quiet.sync.savedElsewhere(quiet.sync.sending())).toBe('theirs');
    });

    it('is not this tab’s save while a part shows what is not saved', async () => {
      let shown = 'line A';
      let kept = 'line A';
      const page = setUp(saved, [
        { field: 'lines', saved: () => kept, shown: () => shown, take: () => (shown = kept) },
      ]);
      page.form()?.controls['name'].setValue('Durand & fils');
      shown = 'line B';
      version.set(2);
      page.nowSaved({ ...saved, name: 'Durand & fils' });

      expect(await page.sync.savedElsewhere(page.sync.sending())).toBe('theirs');

      TestBed.resetTestingModule();
      shown = 'line A';
      kept = 'line A';
      const both = setUp(saved, [
        { field: 'lines', saved: () => kept, shown: () => shown, take: () => (shown = kept) },
      ]);
      both.form()?.controls['name'].setValue('Durand & fils');
      shown = 'line B';
      kept = 'line B';
      version.set(2);
      both.nowSaved({ ...saved, name: 'Durand & fils' });

      expect(await both.sync.savedElsewhere(both.sync.sending())).toBe('mine');
    });

    it('reads a part’s lines as the API keeps them: a price typed 2.50 is 2.5000 saved, a quantity 3 is 3.000', async () => {
      const line = (price: string, quantity: string): string =>
        JSON.stringify([{ description: 'Café ', price, quantity, discount: null }]);
      let shown = line('2.0000', '1.000');
      let kept = shown;
      const page = setUp(saved, [
        { field: 'lines', saved: () => kept, shown: () => shown, take: () => (shown = kept) },
      ]);
      shown = line('2.50', '3');
      kept = JSON.stringify([
        { description: 'Café', price: '2.5000', quantity: '3.000', discount: null },
      ]);
      version.set(2);
      page.nowSaved(saved);

      expect(await page.sync.savedElsewhere(page.sync.sending())).toBe('mine');

      TestBed.resetTestingModule();
      shown = line('2.0000', '1.000');
      kept = shown;
      const other = setUp(saved, [
        { field: 'lines', saved: () => kept, shown: () => shown, take: () => (shown = kept) },
      ]);
      shown = line('2.50', '3');
      kept = line('2.5001', '3.000');
      version.set(2);
      other.nowSaved(saved);

      expect(await other.sync.savedElsewhere(other.sync.sending())).toBe('theirs');
    });

    it('after a step refused for the state the record has moved to, reads it again and says the refusal, never a save since', async () => {
      const page = setUp();
      version.set(3);
      page.nowSaved({ ...saved, phone: '0698' });

      await page.sync.movedOn({
        key: 'import.rejections.invoice_no_longer_draft',
        params: { reference: 'F-7' },
      });

      expect(reloads).toBe(1);
      expect(page.form()?.controls['phone'].value).toBe('0698');
      expect(page.sync.version()).toBe(3);
      expect(page.feedback.said).toEqual([
        {
          kind: 'failure',
          key: 'import.rejections.invoice_no_longer_draft',
          params: { reference: 'F-7' },
        },
      ]);
    });
  });

  it('takes what this tab changed from another place, such as a toast’s action, without saying who', async () => {
    const page = setUp();

    await page.savedElsewhere({ ...saved, phone: '0698' }, { actor: null, own: true });

    expect(reloads).toBe(1);
    expect(page.form()?.controls['phone'].value).toBe('0698');
    expect(page.feedback.said).toEqual([]);
  });

  it('says nothing of a deletion this tab made, which the screen that made it says', async () => {
    const page = setUp();

    await page.savedElsewhere(null, { action: 'customer.deleted', actor: null, own: true });

    expect(page.feedback.said).toEqual([]);
  });

  it('says the record was deleted, and merges nothing', async () => {
    const page = setUp();

    await page.savedElsewhere(null, { action: 'customer.deleted' });

    expect(page.form()?.controls['phone'].value).toBe('0612');
    expect(page.feedback.said).toEqual([
      { kind: 'notice', key: 'live.deleted', params: { name: 'Nadia' } },
    ]);
  });

  it('resolves a conflict with the saved value or with what is typed', async () => {
    const page = setUp();
    const form = page.form() as DescriptorFormGroup;
    form.controls['phone'].setValue('0613');
    form.controls['name'].setValue('Durand & fils');
    await page.savedElsewhere({ name: 'Durand SARL', phone: '0698' });

    page.sync.resolve(form, { field: 'phone', choice: 'theirs' });
    page.sync.resolve(form, { field: 'name', choice: 'mine' });

    expect(form.getRawValue()).toEqual({ name: 'Durand & fils', phone: '0698' });
    expect(page.sync.conflicts()).toEqual([]);
  });

  it('shows a saved value as the API answered it, so a later save elsewhere highlights only what it changed', async () => {
    const page = setUp();
    const form = page.form() as DescriptorFormGroup;
    form.controls['name'].setValue('durand sarl');
    form.markAsDirty();
    page.current.set({ ...saved, name: 'DURAND SARL' });

    page.sync.savedHere(form, page.sync.sending());

    expect(form.controls['name'].value).toBe('DURAND SARL');
    expect(form.dirty).toBe(false);
    await page.savedElsewhere({ name: 'DURAND SARL', phone: '0698' });
    expect([...page.sync.updated()]).toEqual(['phone']);
  });

  it('stays silent when the other save changed nothing, after this tab saved a value the API reshaped', async () => {
    const page = setUp();
    const form = page.form() as DescriptorFormGroup;
    form.controls['name'].setValue('durand sarl');
    page.current.set({ ...saved, name: 'DURAND SARL' });
    page.sync.savedHere(form, page.sync.sending());

    await page.savedElsewhere({ ...saved, name: 'DURAND SARL' });

    expect(page.feedback.said).toEqual([]);
  });

  it('merges against the form it was rebuilt from, and against what this tab saved', async () => {
    const page = setUp();
    page.form.set(group({ ...saved, phone: '0600' }));
    TestBed.tick();

    await page.savedElsewhere({ ...saved, phone: '0600', name: 'Durand SARL' });
    expect(page.sync.conflicts()).toEqual([]);

    const form = page.form() as DescriptorFormGroup;
    form.controls['phone'].setValue('0611');
    form.markAsDirty();
    page.current.set({ name: 'Durand SARL', phone: '0611' });
    page.sync.savedHere(form, page.sync.sending());
    expect(form.dirty).toBe(false);

    await page.savedElsewhere({ name: 'Durand SARL', phone: '0611' });
    expect(page.sync.changedBy()).toBeNull();
    expect(page.sync.updated().size).toBe(0);
  });

  describe('while its save is on its way', () => {
    it('keeps what is typed meanwhile, unsaved over the version saved, and takes the rest as the API kept it', () => {
      const page = setUp({ name: 'Durand', notes: '' });
      const form = page.form() as DescriptorFormGroup;
      form.controls['name'].setValue('durand sarl');
      form.markAsDirty();
      const sent = page.sync.sending();
      form.controls['notes'].setValue('Rappeler lundi');
      page.current.set({ name: 'DURAND SARL', notes: '' });

      page.sync.savedHere(form, sent);

      expect(form.getRawValue()).toEqual({ name: 'DURAND SARL', notes: 'Rappeler lundi' });
      expect(page.sync.typedIn(form)).toBe(true);
      expect(form.dirty).toBe(true);
    });

    it('keeps a part changed meanwhile, and stands on the one saved', () => {
      const state = { saved: 'A', shown: 'A', taken: 0 };
      const page = setUp(saved, [
        {
          field: 'lines',
          saved: () => state.saved,
          shown: () => state.shown,
          take: () => state.taken++,
        },
      ]);
      state.shown = 'B';
      const sent = page.sync.sending();
      state.shown = 'B, C';
      state.saved = 'B as answered';

      page.sync.savedHere(page.form() as DescriptorFormGroup, sent);

      expect(state.taken).toBe(0);
      expect(page.sync.typedIn(page.form() as DescriptorFormGroup)).toBe(true);
    });

    it('takes a save of its own whose answer was lost for what it sent, whatever was typed since', async () => {
      const page = setUp({ name: 'Durand', notes: '' });
      const form = page.form() as DescriptorFormGroup;
      form.controls['name'].setValue('Durand & fils');
      const sent = page.sync.sending();
      form.controls['notes'].setValue('Rappeler lundi');
      page.nowSaved({ name: 'Durand & fils', notes: '' });

      expect(await page.sync.savedElsewhere(sent)).toBe('mine');
      expect(form.controls['notes'].value).toBe('Rappeler lundi');
      expect(page.sync.conflicts()).toEqual([]);
    });
  });

  it('lets a conflict go once the person types the saved value themselves', async () => {
    const page = setUp();
    const form = page.form() as DescriptorFormGroup;
    form.controls['phone'].setValue('0613');
    await page.savedElsewhere({ ...saved, phone: '0698' });
    expect(page.sync.conflicts()).toHaveLength(1);

    form.controls['phone'].setValue('0698');

    expect(page.sync.conflicts()).toEqual([]);
  });

  describe('with lines, which count as one field', () => {
    function lines(initial: string) {
      const state = { saved: initial, shown: initial, taken: 0 };
      const part: LivePart = {
        field: 'lines',
        saved: () => state.saved,
        shown: () => state.shown,
        take: () => {
          state.taken++;
          state.shown = state.saved;
        },
      };
      return { state, part };
    }

    it('takes saved lines nobody changed here, and highlights them', async () => {
      const { state, part } = lines('A');
      const page = setUp(saved, [part]);
      state.saved = 'B';

      await page.savedElsewhere(saved);

      expect(state.taken).toBe(1);
      expect([...page.sync.updated()]).toEqual(['lines']);
      expect(page.feedback.said).toEqual([
        { kind: 'notice', key: 'live.notice', params: { name: 'Nadia' } },
      ]);
    });

    it('stands on the saved lines when the form is built, before the page has finished showing them', async () => {
      const { state, part } = lines('A');
      state.shown = '';
      const page = setUp(saved, [part]);
      state.shown = 'A';

      await page.savedElsewhere({ ...saved, phone: '0698' });

      expect(page.sync.changedBy()).toBeNull();
    });

    it('shows the lines as the API answered once this tab saved them, and takes nothing more later', async () => {
      const { state, part } = lines('A');
      const page = setUp(saved, [part]);
      state.shown = 'B typed';
      state.saved = 'B as answered';
      page.sync.savedHere(page.form() as DescriptorFormGroup, page.sync.sending());
      expect(state.shown).toBe('B as answered');

      await page.savedElsewhere({ ...saved, phone: '0698' });

      expect(state.taken).toBe(1);
      expect([...page.sync.updated()]).toEqual(['phone']);
      expect(page.sync.changedBy()).toBeNull();
    });

    it('does nothing to lines the other save left as they were', async () => {
      const { state, part } = lines('A');
      const page = setUp(saved, [part]);

      await page.savedElsewhere({ ...saved, phone: '0698' });

      expect(state.taken).toBe(0);
      expect([...page.sync.updated()]).toEqual(['phone']);
    });

    it('keeps lines being edited here, and offers the saved ones when both changed', async () => {
      const { state, part } = lines('A');
      const page = setUp(saved, [part]);
      state.shown = 'mine';
      state.saved = 'theirs';

      await page.savedElsewhere(saved);

      expect(state.taken).toBe(0);
      expect(page.sync.changedBy()).toEqual(nadia);
      expect(page.sync.conflicts()).toEqual([{ field: 'lines', mine: '', theirs: '' }]);
      expect(page.feedback.said).toEqual([]);

      page.sync.resolve(page.form() as DescriptorFormGroup, { field: 'lines', choice: 'theirs' });
      expect(state.shown).toBe('theirs');
      expect(page.sync.conflicts()).toEqual([]);
    });

    it('has nothing left to choose once the lines saved later are those shown', async () => {
      const { state, part } = lines('A');
      const page = setUp(saved, [part]);
      state.shown = 'mine';
      state.saved = 'theirs';
      await page.savedElsewhere(saved);
      expect(page.sync.conflicts()).toHaveLength(1);

      state.saved = 'mine';
      await page.savedElsewhere(saved);

      expect(page.sync.conflicts()).toEqual([]);
    });

    it('counts lines being edited as typing, even when only the header was saved elsewhere', async () => {
      const { state, part } = lines('A');
      const page = setUp(saved, [part]);
      state.shown = 'mine';

      await page.savedElsewhere({ ...saved, phone: '0698' });

      expect(page.sync.changedBy()).toEqual(nadia);
      expect(page.sync.conflicts()).toEqual([]);
    });

    it('reloads the saved lines with the saved header, and starts again from what this tab saved', async () => {
      const { state, part } = lines('A');
      const page = setUp(saved, [part]);
      state.shown = 'mine';
      state.saved = 'theirs';
      await page.savedElsewhere(saved);

      page.sync.reloadSaved(page.form() as DescriptorFormGroup);
      expect(state.shown).toBe('theirs');
      expect(page.sync.changedBy()).toBeNull();

      state.shown = 'saved here';
      state.saved = 'saved here';
      page.sync.savedHere(page.form() as DescriptorFormGroup, page.sync.sending());
      await page.savedElsewhere(saved);
      expect(page.sync.changedBy()).toBeNull();
      expect(state.taken).toBe(1);
    });
  });
});
