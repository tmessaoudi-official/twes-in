// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import type { FormDescriptor, FormField, FormValues } from '../form-types';
import { keptForm } from './kept-form';
import { openedOn } from './opened-on';
import { fromSave, writeSaved } from './saved-writes';

const name: FormField = { id: 'name', kind: 'text', label: 'name' };
const note: FormField = { id: 'note', kind: 'text', label: 'note' };
const form = (...fields: FormField[]): FormDescriptor => ({
  id: 'thing',
  sections: [{ id: 'main', title: 'main', fields }],
});

describe('keptForm', () => {
  function setUp(id: string | null = 'a') {
    const of = signal(id);
    const state = signal('draft');
    const descriptor = signal<FormDescriptor | null>(form(name));
    const values = signal<FormValues | null>({ name: 'Durand' });
    const kept = TestBed.runInInjectionContext(() =>
      keptForm({ id: of, state, descriptor, values }),
    );
    return { of, state, descriptor, values, kept };
  }

  it('stays the form being typed in while its record is read again and what it offers moves', () => {
    const page = setUp();
    const opened = page.kept()!;
    opened.controls['name']!.setValue('Durand ');
    opened.controls['name']!.markAsDirty();

    page.values.set({ name: 'Dupont', note: 'vu' });
    page.descriptor.set(form({ ...name, required: true }, note));

    expect(page.kept()).toBe(opened);
    expect(opened.controls['name']!.value).toBe('Durand ');
    expect(opened.controls['name']!.dirty).toBe(true);
    expect(opened.controls['note']!.value).toBe('vu');
    opened.controls['name']!.setValue('');
    expect(opened.controls['name']!.hasError('required')).toBe(true);
  });

  it('drops a field its descriptor no longer declares', () => {
    const page = setUp();
    page.descriptor.set(form(name, note));
    expect(Object.keys(page.kept()!.controls)).toEqual(['name', 'note']);
    page.descriptor.set(form(name));
    expect(Object.keys(page.kept()!.controls)).toEqual(['name']);
  });

  it.each(['another record', 'another state'])('starts anew for %s', (moved) => {
    const page = setUp();
    page.kept()!.controls['name']!.setValue('Typed');
    page.values.set({ name: 'Dupont' });

    if (moved === 'another record') page.of.set('b');
    else page.state.set('issued');

    expect(page.kept()!.controls['name']!.value).toBe('Dupont');
  });

  it('shows nothing until its record and what it offers are read', () => {
    const page = setUp(null);
    expect(page.kept()).toBeNull();
    page.of.set('a');
    page.values.set(null);
    expect(page.kept()).toBeNull();
    page.values.set({ name: 'Durand' });
    page.descriptor.set(form(name, note));
    expect(page.kept()!.controls['name']!.value).toBe('Durand');
  });

  it('moves a new record’s default only where nobody typed, and what it is measured against with it', () => {
    const page = setUp('new');
    page.descriptor.set(form(name, note));
    page.kept()!.controls['name']!.setValue('Typed');
    page.values.set({ name: 'Default', note: 'default' });
    page.descriptor.set(form(name, { ...note, required: true }));

    expect(page.kept()!.getRawValue()).toEqual({ name: 'Typed', note: 'default' });
    expect(openedOn(page.kept()!)).toEqual({ name: 'Default', note: 'default' });
  });
});

describe('writeSaved', () => {
  it('tells a saved value being written from a person’s own, whatever the write does', () => {
    expect(fromSave()).toBe(false);
    writeSaved(() => {
      writeSaved(() => expect(fromSave()).toBe(true));
      expect(fromSave()).toBe(true);
    });
    expect(() =>
      writeSaved(() => {
        throw new Error('refused');
      }),
    ).toThrow('refused');
    expect(fromSave()).toBe(false);
  });
});
