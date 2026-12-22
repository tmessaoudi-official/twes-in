// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  Directive,
  effect,
  ElementRef,
  forwardRef,
  inject,
  Renderer2,
  signal,
  untracked,
} from '@angular/core';
import {
  type AbstractControl,
  type ControlValueAccessor,
  NG_VALIDATORS,
  NG_VALUE_ACCESSOR,
  type ValidationErrors,
  type Validator,
} from '@angular/forms';
import { isIsoDay, parseDay } from '../i18n/format';
import { FormatFacade } from '../i18n/format-facade';
import { typedText } from './typed-text';

/**
 * A day as a person reads and types it: the field shows it in the company's day format ("05/09/2026") and takes it in
 * that order with any separator, while the control keeps the API's ISO day. Text that is not a day stays in the field,
 * and in the control, with a `date` error, so it can be corrected rather than lost.
 */
@Directive({
  selector: 'input[appDay]',
  providers: [
    { provide: NG_VALUE_ACCESSOR, useExisting: forwardRef(() => DayInput), multi: true },
    { provide: NG_VALIDATORS, useExisting: forwardRef(() => DayInput), multi: true },
  ],
  exportAs: 'appDay',
  host: { '(input)': 'typed()', '(blur)': 'left()' },
})
export class DayInput implements ControlValueAccessor, Validator {
  private readonly element = inject<ElementRef<HTMLInputElement>>(ElementRef);
  private readonly renderer = inject(Renderer2);
  private readonly format = inject(FormatFacade);
  private value = '';
  private readonly disabledSignal = signal(false);
  /** Whether the field takes nothing now, which what stands beside it (the calendar) follows. */
  readonly disabled = this.disabledSignal.asReadonly();
  private changed: (value: string) => void = () => undefined;
  private touched: () => void = () => undefined;

  constructor() {
    effect(() => this.show());
  }

  writeValue(value: unknown): void {
    this.value = typeof value === 'string' ? value : '';
    untracked(() => this.show());
  }

  registerOnChange(changed: (value: string) => void): void {
    this.changed = changed;
  }

  registerOnTouched(touched: () => void): void {
    this.touched = touched;
  }

  setDisabledState(disabled: boolean): void {
    this.disabledSignal.set(disabled);
    this.renderer.setProperty(this.element.nativeElement, 'disabled', disabled);
  }

  validate(control: AbstractControl): ValidationErrors | null {
    const value: unknown = control.value;
    if (typeof value !== 'string' || value === '') return null;
    return isIsoDay(value) ? null : { date: true };
  }

  /** The ISO day the field holds, or '' when it holds nothing or text that is not a day. */
  day(): string {
    return isIsoDay(this.value) ? this.value : '';
  }

  /** A day chosen elsewhere (the calendar): taken as if typed, and shown in full; a disabled field takes none. */
  choose(day: string): void {
    if (this.disabled()) return;
    this.value = day;
    this.changed(day);
    this.show();
    this.touched();
  }

  /** The text box, which the calendar lines itself up with. */
  box(): HTMLInputElement {
    return this.element.nativeElement;
  }

  focus(): void {
    this.element.nativeElement.focus();
  }

  protected typed(): void {
    const text = typedText(this.element.nativeElement.value);
    this.value =
      text === '' ? '' : (parseDay(text, this.format.locale(), this.format.dateFormat()) ?? text);
    this.changed(this.value);
  }

  protected left(): void {
    this.show();
    this.touched();
  }

  /** Reads the locale and the chosen format, so the effect shows the field again when either moves. */
  private show(): void {
    const shown = isIsoDay(this.value) ? this.format.day(this.value) : this.value;
    this.renderer.setProperty(this.element.nativeElement, 'value', shown);
  }
}
