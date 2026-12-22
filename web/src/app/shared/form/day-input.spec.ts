// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { By } from '@angular/platform-browser';
import { beforeEach, describe, expect, it } from 'vitest';
import { formatDay, type DateFormat } from '../i18n/format';
import { FormatFacade } from '../i18n/format-facade';
import { DayInput } from './day-input';

@Component({
  imports: [ReactiveFormsModule, DayInput],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<input appDay [formControl]="control" data-testid="day" />`,
})
class Host {
  readonly control = new FormControl<string>('2026-09-05', { nonNullable: true });
}

describe('DayInput', () => {
  const style = signal<DateFormat>('auto');
  const locale = signal('fr-TN');
  let fixture: ComponentFixture<Host>;
  let input: HTMLInputElement;

  const type = (text: string): void => {
    input.value = text;
    input.dispatchEvent(new Event('input'));
  };
  const day = (): DayInput =>
    fixture.debugElement.query(By.directive(DayInput)).injector.get(DayInput);
  const leave = (): void => {
    input.dispatchEvent(new Event('blur'));
  };

  beforeEach(async () => {
    style.set('auto');
    locale.set('fr-TN');
    TestBed.configureTestingModule({
      providers: [
        {
          provide: FormatFacade,
          useValue: {
            locale: () => locale(),
            dateFormat: () => style(),
            day: (value: string) => formatDay(value, locale(), style()),
          },
        },
      ],
    });
    fixture = TestBed.createComponent(Host);
    fixture.detectChanges();
    await fixture.whenStable();
    input = fixture.nativeElement.querySelector('input');
  });

  it('shows the day as the company writes it while the control keeps the ISO day', () => {
    expect(input.value).toBe('05/09/2026');
    expect(fixture.componentInstance.control.value).toBe('2026-09-05');
  });

  it('takes a typed day in the company order and keeps its ISO form, shown in full once left', () => {
    type('7-10-2026');
    expect(fixture.componentInstance.control.value).toBe('2026-10-07');
    expect(fixture.componentInstance.control.errors).toBeNull();
    leave();
    expect(input.value).toBe('07/10/2026');
  });

  it('flags what is not a day instead of dropping it, and keeps the text for the person to correct', () => {
    type('31/02/2026');
    leave();
    expect(fixture.componentInstance.control.errors).toEqual({ date: true });
    expect(input.value).toBe('31/02/2026');
  });

  // Year-first is taken in every company's order, so its shape alone would pass a day no calendar holds.
  it.each(['2026-02-31', '2026-13-01'])(
    'flags %s, a day no calendar holds, written year first',
    (text) => {
      type(text);
      leave();
      expect(fixture.componentInstance.control.errors).toEqual({ date: true });
      expect(input.value).toBe(text);
      expect(day().day()).toBe('');
    },
  );

  it('is empty, and valid, when cleared', () => {
    type('');
    expect(fixture.componentInstance.control.value).toBe('');
    expect(fixture.componentInstance.control.errors).toBeNull();
  });

  it('follows a chosen date format', async () => {
    style.set('ymd');
    fixture.componentInstance.control.setValue('2026-09-05');
    await fixture.whenStable();
    expect(input.value).toBe('2026-09-05');
  });

  // Arabic writes its direction marks inside the day, and a person correcting a digit leaves them there.
  it('takes one digit corrected in the very day it shows, on an Arabic screen', async () => {
    locale.set('ar-TN');
    fixture.componentInstance.control.setValue('2026-09-05');
    await fixture.whenStable();
    expect(input.value).toContain('\u200f');

    type(input.value.replace('2026', '2027'));

    expect(fixture.componentInstance.control.value).toBe('2027-09-05');
    expect(fixture.componentInstance.control.errors).toBeNull();
  });

  it('can be disabled with its control, and then takes no day chosen beside it either', () => {
    fixture.componentInstance.control.disable();
    expect(input.disabled).toBe(true);

    day().choose('2026-10-01');

    expect(fixture.componentInstance.control.value).toBe('2026-09-05');
    expect(input.value).toBe('05/09/2026');
  });
});
