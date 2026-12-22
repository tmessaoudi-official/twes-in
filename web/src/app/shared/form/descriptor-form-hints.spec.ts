// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { decimalShown, formatAmount } from '../i18n/format';
import { FormatFacade } from '../i18n/format-facade';
import { DescriptorForm } from './descriptor-form';
import { buildFormGroup } from './form-builder';
import type { FieldKind, FormDescriptor, FormField } from './form-types';
import { figuresIn } from '../testing/format';

/** Every kind a form draws without a picker or a country of its own, each given a hint. */
const KINDS: readonly FieldKind[] = [
  'text',
  'textarea',
  'number',
  'decimal',
  'date',
  'checkbox',
  'select',
  'multiselect',
  'colour',
];

const fieldOf = (kind: FieldKind): FormField => ({
  id: kind,
  label: 'f.label',
  kind,
  hint: 'f.hint',
  hintParams: { kind },
  ...(kind === 'select' || kind === 'multiselect'
    ? { options: [{ value: 'a', label: 'f.option' }] }
    : {}),
});

const descriptor: FormDescriptor = {
  id: 'hints',
  sections: [{ id: 'all', title: 'f.section', fields: KINDS.map(fieldOf) }],
};

@Component({
  imports: [DescriptorForm],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<app-descriptor-form [descriptor]="descriptor" [form]="form" testId="hints-form" />`,
})
class Host {
  readonly descriptor = descriptor;
  readonly form = buildFormGroup(descriptor, { colour: '#336699', select: 'a' });
}

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      f: {
        label: 'Label',
        hint: 'What the {{kind}} setting does.',
        option: 'An option',
        section: 'Section',
      },
    });
  }
}

describe('DescriptorForm hints', () => {
  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [Host],
      providers: [
        provideTranslateService({ fallbackLang: 'en', lang: 'en' }),
        provideTranslateLoader(StaticLoader),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        {
          provide: FormatFacade,
          useValue: {
            ...figuresIn(),
            locale: signal('en-GB'),
            amount: (value: string, scale: number | null) => formatAmount(value, scale, 'en-GB'),
            decimal: (value: string) => decimalShown(value, 'en-GB'),
          },
        },
      ],
    }).compileComponents();
  });

  // A hint a form declares says what its field does: a kind that dropped it left a choice unexplained, the settings'
  // selects and colours among them, while their texts were written.
  it.each(KINDS)('says the hint of a %s field once, under it', async (kind) => {
    const fixture = TestBed.createComponent(Host);
    fixture.detectChanges();
    await fixture.whenStable();
    const wrapper = (fixture.nativeElement as HTMLElement).querySelector(
      `[data-testid="field-wrapper-${kind}"]`,
    );
    const said = `What the ${kind} setting does.`;
    expect(wrapper?.textContent?.split(said).length).toBe(2);
  });
});
