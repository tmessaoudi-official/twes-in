// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  type AbstractControl,
  FormControl,
  FormGroup,
  type ValidationErrors,
  type ValidatorFn,
  Validators,
} from '@angular/forms';
import type { FieldValue, FormDescriptor, FormField, FormValues } from './form-types';
import { onTypedText, typedText } from './typed-text';
import { emailRule } from './email-rule';
import { lengthSaidOf } from './length-said';
import { phoneRefusal } from './phone-numbers';
import { sameText } from './form-merge';
import { markOpened, openedOn } from './kept/opened-on';

/**
 * A form as a pure function of its descriptor: one control per declared field with the validators the field
 * declares, and one translated message per invalid field. DescriptorForm only renders what this builds.
 */

export class InvalidFormField extends Error {
  constructor(id: string, reason: string) {
    super(`form field "${id}": ${reason}`);
    this.name = 'InvalidFormField';
  }
}

export class DuplicateFormField extends Error {
  constructor(id: string) {
    super(`form field "${id}" is already declared`);
    this.name = 'DuplicateFormField';
  }
}

export class UnknownFormSection extends Error {
  constructor(id: string) {
    super(`form section "${id}" does not exist`);
    this.name = 'UnknownFormSection';
  }
}

export interface FieldError {
  /** A translation key: under `form.errors` for the form's own rules, `import.rejections` for what the API refused. */
  key: string;
  params?: Readonly<Record<string, number | string>>;
  /**
   * The field's hint, a translation key, when the error alone does not state the rule: Material hides the hint while
   * the error shows, and « not the expected format » says nothing about which one (MSG-03, WCAG 3.3.3).
   */
  hint?: string;
  /** How many characters are there out of how many fit (« 5003 / 5000 »), said beside a value too long. */
  count?: string;
}

export type DescriptorFormGroup = FormGroup<Record<string, FormControl<FieldValue>>>;

const isBlank = (value: unknown): boolean =>
  value === null ||
  value === undefined ||
  (typeof value === 'string' && typedText(value) === '') ||
  (Array.isArray(value) && value.length === 0);

/** The fields a person types a text into, whose ends a paste fills with spaces and invisible marks nobody meant. */
const TYPED_KINDS: ReadonlySet<FormField['kind']> = new Set([
  'text',
  'email',
  'tel',
  'url',
  'textarea',
]);

const typesText = (field: FormField): boolean =>
  TYPED_KINDS.has(field.kind) && field.readOnly !== true;

/**
 * A typed field's control keeps what the person typed, so a space before the next word is not eaten as it is typed,
 * and hands on what was typed without its ends: every screen reads a form through `getRawValue()`, from its own submit
 * or from the bar beside its title, so this is the one place a save is given the value the API keeps.
 */
function typedTextControl(start: FieldValue, validators: ValidatorFn): FormControl<FieldValue> {
  const control = new FormControl<FieldValue>(start, { validators });
  const asTyped = control.getRawValue.bind(control);
  control.getRawValue = () => {
    const value = asTyped();
    return typeof value === 'string' ? typedText(value) : value;
  };
  return control;
}

/** Unlike Validators.required, a value made only of spaces is missing too. */
const requiredValue: ValidatorFn = (control) =>
  isBlank(control.value) ? { required: true } : null;

function oneOf(field: FormField): ValidatorFn {
  const allowed = new Set((field.options ?? []).map((option) => option.value));
  return (control) => {
    const value: unknown = control.value;
    if (isBlank(value)) return null;
    // A multiselect holds a list, and every one of its values must be offered.
    const held = Array.isArray(value) ? value.map(String) : [String(value)];
    return held.every((each) => allowed.has(each)) ? null : { option: true };
  };
}

/**
 * A rule the API judges a revision's value by only once it differs from what the record holds (`ContactRule` with
 * onceChanged, row 208: an address or a phone kept from before today's rule): the value the form opened on passes it, so
 * a record holding one still saves its other fields, and any other value is judged. An empty start keeps nothing.
 */
function onceChanged(rule: ValidatorFn, start: FieldValue): ValidatorFn {
  const kept = typeof start === 'string' ? typedText(start) : '';
  if (kept === '') return rule;
  return (control) =>
    typeof control.value === 'string' && typedText(control.value) === kept ? null : rule(control);
}

/** The kinds whose rule the API applies once changed: an address and a phone (`onceChanged: true` in api/src). */
const KEPT_KINDS: ReadonlySet<FormField['kind']> = new Set(['email', 'tel']);

/**
 * A phone refused as the API's `TypedPhones` refuses it, for its length or its shape; empty is no phone. One outside the
 * ranges its country hands out is the field's to refuse (`PhoneField`), which reads the platform's policy from the session.
 */
const phoneRule: ValidatorFn = (control) => {
  const refused = typeof control.value === 'string' ? phoneRefusal(control.value, 'keep') : null;
  return refused === null ? null : { phone: refused };
};

function validatorsFor(field: FormField, start: FieldValue): ValidatorFn[] {
  const validators: ValidatorFn[] = [];
  // A required checkbox is one that must be ticked; requiredTrue reports the same `required` error.
  if (field.required)
    validators.push(field.kind === 'checkbox' ? Validators.requiredTrue : requiredValue);
  const typed = typesText(field) ? onTypedText : (validator: ValidatorFn) => validator;
  const shaped = KEPT_KINDS.has(field.kind)
    ? (rule: ValidatorFn) => onceChanged(typed(rule), start)
    : typed;
  if (field.kind === 'email') validators.push(shaped(emailRule));
  if (field.kind === 'tel') validators.push(shaped(phoneRule));
  // Choices that could not be read are not the record's: the value it holds stays and the API judges it.
  if ((field.kind === 'select' || field.kind === 'multiselect') && field.unread === undefined)
    validators.push(oneOf(field));
  // A string pattern is anchored at both ends by Validators.pattern, so it matches the whole value.
  if (field.pattern !== undefined) validators.push(shaped(Validators.pattern(field.pattern)));
  if (field.minLength !== undefined) validators.push(typed(Validators.minLength(field.minLength)));
  if (field.maxLength !== undefined) validators.push(typed(Validators.maxLength(field.maxLength)));
  if (field.min !== undefined) validators.push(Validators.min(field.min));
  if (field.max !== undefined) validators.push(Validators.max(field.max));
  return validators;
}

function assertValidField(field: FormField): void {
  if (field.kind === 'select' && (field.options ?? []).length === 0) {
    throw new InvalidFormField(field.id, 'a select needs at least one option');
  }
}

function emptyValue(field: FormField): FieldValue {
  if (field.kind === 'number') return null;
  if (field.kind === 'multiselect' || field.kind === 'picks') return [];
  return field.kind === 'checkbox' ? false : '';
}

/**
 * What each control is judged by, held beside it: a form being typed in takes the rules of the descriptor it now
 * follows, and keeps those its fields added themselves (a day that is none), which replacing its validators would drop.
 */
const rulesOf = new WeakMap<AbstractControl, { judges: ValidatorFn[] }>();

function controlFor(field: FormField, start: FieldValue): FormControl<FieldValue> {
  const rules = { judges: validatorsFor(field, start) };
  const judge: ValidatorFn = (control) => Validators.compose(rules.judges)?.(control) ?? null;
  const control = typesText(field)
    ? typedTextControl(start, judge)
    : new FormControl<FieldValue>(start, { validators: judge });
  rulesOf.set(control, rules);
  return control;
}

const startOf = (field: FormField, initial: FormValues): FieldValue =>
  Object.hasOwn(initial, field.id) ? initial[field.id] : (field.defaultValue ?? emptyValue(field));

/** The descriptor's fields, each one buildable and each condition naming a field the form holds. */
function soundFields(descriptor: FormDescriptor): readonly FormField[] {
  const fields = descriptor.sections.flatMap((section) => section.fields);
  const ids = new Set(fields.map((field) => field.id));
  for (const field of fields) {
    assertValidField(field);
    for (let condition = field.visibleWhen; condition !== undefined; condition = condition.and) {
      if (!ids.has(condition.field)) {
        throw new InvalidFormField(
          field.id,
          `its condition names "${condition.field}", which this form does not declare`,
        );
      }
    }
  }
  return fields;
}

/** Controls for every declared field, starting from `initial`, then the declared default, then empty. */
export function buildFormGroup(
  descriptor: FormDescriptor,
  initial: FormValues = {},
): DescriptorFormGroup {
  const form: DescriptorFormGroup = new FormGroup(
    Object.fromEntries(
      soundFields(descriptor).map((field) => [
        field.id,
        controlFor(field, startOf(field, initial)),
      ]),
    ),
  );
  markOpened(form);
  return form;
}

/**
 * Brings a form someone may be typing in to what its descriptor now declares, without building it again: its fields
 * come and go, each is judged by the rules it now has, and what is typed stays. A new record's field nobody touched
 * takes the default it would now open on (`isNew`); a saved record's fields move by its own saves alone (`liveRecord`).
 */
export function followDescriptor(
  form: DescriptorFormGroup,
  descriptor: FormDescriptor,
  initial: FormValues,
  isNew: boolean,
): void {
  const quietly = { emitEvent: false };
  const fields = soundFields(descriptor);
  const declared = new Set(fields.map((field) => field.id));
  const opened = openedOn(form) ?? {};
  for (const id of Object.keys(form.controls)) {
    if (!declared.has(id)) (form as FormGroup).removeControl(id, quietly);
  }
  for (const field of fields) {
    const start = startOf(field, initial);
    const control = form.controls[field.id];
    const rules = control === undefined ? undefined : rulesOf.get(control);
    if (control === undefined || rules === undefined) {
      form.setControl(field.id, controlFor(field, start), quietly);
      opened[field.id] = start;
      continue;
    }
    rules.judges = validatorsFor(field, start);
    if (isNew) {
      const untouched = sameText(control.value, opened[field.id] as FieldValue);
      if (untouched && !sameText(control.value, start)) control.setValue(start, quietly);
      // What was typed is measured against the default of now too, which « Annuler » then puts back.
      opened[field.id] = start;
    }
    // What the API refused stands until the person changes something, as DescriptorForm says.
    if (!control.hasError('refused')) control.updateValueAndValidity(quietly);
  }
  form.updateValueAndValidity(quietly);
}

/**
 * Each control's value as the person typed it, ends included, so a space typed before the next word is told from the
 * same text without it. A save reads `getRawValue()` instead.
 */
export function valuesAsTyped(form: DescriptorFormGroup): FormValues {
  return Object.fromEntries(
    Object.entries(form.controls).map(([id, control]) => [id, control.value]),
  );
}

/**
 * What is wrong with an amount no hint explains, read from the pattern it is outside of: no number, a decimal too many,
 * below zero or above the most it holds. Null when it is none of those.
 */
export function decimalSaid(typed: string, pattern: string): FieldError | null {
  const value = typedText(typed);
  const read = /^(-?)(\d+)(?:\.(\d+))?$/.exec(value);
  if (read === null) return { key: 'import.rejections.not_a_number' };
  const held = new RegExp(`^(?:${pattern})$`);
  const [, sign, , decimals = ''] = read;
  let most = 0;
  while (most < 12 && held.test(`1.${'1'.repeat(most + 1)}`)) most += 1;
  if (decimals.length > most)
    return { key: 'import.rejections.too_many_decimals', params: { max: most } };
  if (sign !== '') return held.test('-1') ? null : { key: 'form.errors.min', params: { min: 0 } };
  let digits = 1;
  while (digits < 15 && held.test('9'.repeat(digits + 1))) digits += 1;
  const ceiling = Number('9'.repeat(digits));
  return Number(value) > ceiling ? { key: 'form.errors.max', params: { max: ceiling } } : null;
}

/** The one message a person sees under a field, most fundamental problem first; null when the value is valid. */
export function fieldError(control: AbstractControl, field: FormField): FieldError | null {
  const errors: ValidationErrors | null = control.errors;
  if (!errors) return null;
  // What the API refused outranks the form's own rules: it is what the last save was told.
  if (errors['refused']) return errors['refused'] as FieldError;
  if (errors['required']) return { key: 'form.errors.required' };
  // A phone's length is said with an example of its own country, which the field's general sentence cannot give.
  if (errors['phone']) return errors['phone'] as FieldError;
  // The field's own sentence names the format and an example, which the browser's word for an address does not.
  if (errors['pattern'] && field.patternError) return { key: field.patternError };
  if (errors['email']) return { key: 'form.errors.email' };
  if (errors['date']) return { key: 'form.errors.date' };
  if (errors['colour']) return { key: 'form.errors.colour' };
  if (errors['option']) return { key: 'form.errors.option' };
  if (errors['pattern']) {
    if (field.hint) return { key: 'form.errors.pattern', hint: field.hint };
    const said =
      field.kind === 'decimal' && field.pattern !== undefined
        ? decimalSaid(String(control.value ?? ''), field.pattern)
        : null;
    return said ?? { key: 'form.errors.pattern' };
  }
  if (errors['minlength'])
    return { key: 'form.errors.min_length', params: { min: field.minLength! } };
  if (errors['maxlength']) return lengthSaidOf(control);
  if (errors['wholeNumber']) return { key: 'import.rejections.not_a_whole_number' };
  if (errors['min']) return { key: 'form.errors.min', params: { min: field.min! } };
  if (errors['max']) return { key: 'form.errors.max', params: { max: field.max! } };
  return null;
}

/** The one place configured fields join a form's declared ones. */
export function withCustomFields(
  descriptor: FormDescriptor,
  sectionId: string,
  fields: readonly FormField[],
): FormDescriptor {
  if (!descriptor.sections.some((section) => section.id === sectionId)) {
    throw new UnknownFormSection(sectionId);
  }
  const known = new Set(
    descriptor.sections.flatMap((section) => section.fields.map((field) => field.id)),
  );
  for (const field of fields) {
    if (known.has(field.id)) throw new DuplicateFormField(field.id);
    known.add(field.id);
  }
  return {
    ...descriptor,
    sections: descriptor.sections.map((section) =>
      section.id === sectionId ? { ...section, fields: [...section.fields, ...fields] } : section,
    ),
  };
}
