// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { provideQuietFeedback } from '../testing/feedback';
import type { FormDescriptor } from './form-types';
import { keptForm } from './kept/kept-form';
import { editedId, listRecord } from './list-record';
import { UnsavedChanges } from './unsaved-changes';

interface Unit {
  readonly id: string;
  readonly version: number;
  readonly name: string;
}

const kilo: Unit = { id: 'a', version: 1, name: 'Kilo' };
const NAME: FormDescriptor = {
  id: 'unit',
  sections: [
    { id: 'main', title: 'main', fields: [{ id: 'name', kind: 'text', label: 'units.name' }] },
  ],
};

describe('listRecord, an editor opened inside a list', () => {
  function setUp() {
    TestBed.configureTestingModule({ providers: [...provideQuietFeedback()] });
    const editing = signal<Unit | 'new' | null>(kilo);
    const rows = signal<readonly Unit[]>([kilo]);
    const beside = signal(0);
    const values = (row: Unit) => ({ name: row.name });
    const page = TestBed.runInInjectionContext(() => {
      const form = keptForm({
        id: () => editedId(editing()),
        descriptor: () => NAME,
        values: () => {
          const row = editing();
          return row === null || row === 'new' ? {} : values(row);
        },
      });
      const sync = listRecord({
        kind: 'unit',
        editing,
        rows,
        form,
        reload: async () => undefined,
        values,
        beside,
      });
      return { form, sync };
    });
    TestBed.tick();
    const asked = vi.spyOn(TestBed.inject(UnsavedChanges), 'confirmLeave');
    return { ...page, editing, rows, beside, asked, went: vi.fn() };
  }

  it('leaves an editor nobody typed in at once, asking nothing', () => {
    const { sync, asked, went } = setUp();

    void sync.leaving(went);

    expect(went).toHaveBeenCalledOnce();
    expect(asked).not.toHaveBeenCalled();
  });

  it('asks before what is typed is lost, and stays when told to', async () => {
    const { form, sync, asked, went, beside } = setUp();
    form()!.controls['name']!.setValue('Gramme');
    beside.set(2);
    asked.mockReturnValue(of(false));

    expect(await sync.leaving(went)).toBe(false);
    expect(asked).toHaveBeenCalledExactlyOnceWith(3);
    expect(went).not.toHaveBeenCalled();

    asked.mockReturnValue(of(true));
    expect(await sync.leaving(went)).toBe(true);
    expect(went).toHaveBeenCalledOnce();
  });

  it('gives its own form up with « Annuler », asking only for what is typed beside it', async () => {
    const { form, sync, asked, went, beside } = setUp();
    form()!.controls['name']!.setValue('Gramme');
    await sync.closing(went);
    expect(asked).not.toHaveBeenCalled();
    expect(went).toHaveBeenCalledOnce();

    beside.set(1);
    asked.mockReturnValue(of(false));
    await sync.closing(went);
    expect(asked).toHaveBeenCalledExactlyOnceWith(1);
    expect(went).toHaveBeenCalledOnce();
  });

  it('stays open once saved while something is typed beside its form', () => {
    const { form, sync, rows, beside, went } = setUp();
    form()!.controls['name']!.setValue('Gramme');
    beside.set(1);
    const sent = sync.sending();
    rows.set([{ ...kilo, version: 2, name: 'Gramme' }]);

    sync.closeSaved(form(), sent, went);
    expect(went).not.toHaveBeenCalled();
    expect(sync.version()).toBe(2);
    expect(sync.changes()).toBe(0);

    beside.set(0);
    sync.closeSaved(form(), null, went);
    expect(went).toHaveBeenCalledOnce();
  });

  it('measures a new row against what its form opened on', () => {
    const { form, sync, editing } = setUp();
    editing.set('new');
    TestBed.tick();
    expect(sync.changes()).toBe(0);

    form()!.controls['name']!.setValue('Litre');
    expect(sync.changes()).toBe(1);
  });
});
