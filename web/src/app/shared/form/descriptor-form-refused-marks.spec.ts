// SPDX-License-Identifier: AGPL-3.0-or-later

import { Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideTranslateService } from '@ngx-translate/core';
import { FormatFacade } from '../i18n/format-facade';
import { DescriptorForm, type PickSource } from './descriptor-form';
import { buildFormGroup } from './form-builder';
import type { FieldKind, FieldValue, FormDescriptor } from './form-types';
import { figuresIn } from '../testing/format';

/**
 * What each kind is wrong with: a value it cannot be, since Material leaves `aria-invalid` off a required field left
 * empty, or nothing where the app draws a choice and one is required.
 */
const WRONG: Readonly<Record<FieldKind, FieldValue>> = {
  text: 'a',
  email: 'a',
  tel: '',
  url: 'a',
  number: 1,
  decimal: 'a',
  date: 'a',
  textarea: 'a',
  select: '',
  multiselect: [],
  pick: '',
  picks: [],
  checkbox: false,
  colour: 'red',
};

const KINDS = Object.keys(WRONG) as FieldKind[];

const descriptor: FormDescriptor = {
  id: 'marks',
  sections: [
    {
      id: 'every',
      title: 'marks.every',
      fields: KINDS.map((kind) => ({
        id: kind,
        label: `marks.${kind}`,
        kind,
        required: true,
        ...(['text', 'url', 'textarea'].includes(kind) ? { minLength: 3 } : {}),
        ...(kind === 'number' ? { min: 3 } : {}),
        ...(kind === 'decimal' ? { pattern: '^[0-9]+$' } : {}),
        options: [{ value: 'a', label: 'marks.a' }],
      })),
    },
  ],
};

@Component({
  imports: [DescriptorForm],
  template: `
    <app-descriptor-form
      [descriptor]="descriptor"
      [form]="form"
      [pickers]="{ pick: source, picks: source }"
    >
      <button type="submit" data-testid="save">ok</button>
    </app-descriptor-form>
  `,
})
class Host {
  readonly descriptor = descriptor;
  readonly form = buildFormGroup(descriptor);
  readonly source: PickSource = { search: async () => [], value: null, values: [] };
}

/**
 * A refused field says so twice beside its sentence: its box turns red, and `aria-invalid` tells a screen reader. A
 * control the app draws itself had its sentence alone.
 */
describe('the marks of a refused field, whatever draws it', () => {
  let fixture: ComponentFixture<Host>;
  const field = (kind: FieldKind): HTMLElement => {
    const drawn = (fixture.nativeElement as HTMLElement).querySelector<HTMLElement>(
      `[data-testid="field-${kind}"]`,
    )!;
    return drawn.matches('mat-checkbox') ? drawn.querySelector('input')! : drawn;
  };
  const said = (kind: FieldKind): Element | null =>
    (fixture.nativeElement as HTMLElement).querySelector(`[data-testid="field-error-${kind}"]`);
  /** Red where Material draws the box, and where the app draws its own, whose class reads the attribute itself. */
  const outlined = (kind: FieldKind): boolean =>
    field(kind).closest('.mat-form-field-invalid') !== null ||
    field(kind).classList.contains('aria-invalid:border-error');

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(async () => {
    TestBed.configureTestingModule({
      providers: [
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        provideTranslateService(),
        {
          provide: FormatFacade,
          useValue: { ...figuresIn(), locale: signal('en-GB') },
        },
      ],
    });
    fixture = TestBed.createComponent(Host);
    await settle();
  });

  it('marks nothing before anything is refused', () => {
    expect(KINDS.filter((kind) => field(kind).getAttribute('aria-invalid') === 'true')).toEqual([]);
  });

  it('marks every field a save is refused for', async () => {
    // Typed, not opened on: a value kept from before a rule is judged only once it changes.
    fixture.componentInstance.form.patchValue(WRONG);
    await settle();
    (fixture.nativeElement as HTMLElement)
      .querySelector<HTMLButtonElement>('[data-testid="save"]')!
      .click();
    await settle();

    expect(KINDS.filter((kind) => said(kind) === null)).toEqual([]);
    // Material draws the checkbox, and gives its box neither mark: its sentence alone says it.
    const boxed = KINDS.filter((kind) => kind !== 'checkbox');
    expect(boxed.filter((kind) => field(kind).getAttribute('aria-invalid') !== 'true')).toEqual([]);
    expect(boxed.filter((kind) => !outlined(kind))).toEqual([]);
  });

  it('takes the marks off once the value is right', async () => {
    fixture.componentInstance.form.patchValue(WRONG);
    fixture.componentInstance.form.markAllAsTouched();
    await settle();
    fixture.componentInstance.form.patchValue({
      select: 'a',
      multiselect: ['a'],
      pick: 'p1',
      picks: ['p1'],
      colour: '#1f6feb',
      tel: '+21671234567',
    });
    await settle();

    for (const kind of ['select', 'multiselect', 'pick', 'picks', 'colour', 'tel'] as const) {
      expect(field(kind).getAttribute('aria-invalid'), kind).not.toBe('true');
    }
    expect(field('text').getAttribute('aria-invalid')).toBe('true');
  });
});
