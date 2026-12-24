// SPDX-License-Identifier: AGPL-3.0-or-later

import { FormControl, Validators } from '@angular/forms';
import { afterEach, describe, expect, it } from 'vitest';
import { revealInvalid } from './reveal-invalid';

describe('revealInvalid', () => {
  let host: HTMLElement;

  /** A picked customer the screen holds without a control, then a typed field Angular has drawn as wrong. */
  function draw(): void {
    host = document.createElement('div');
    host.innerHTML =
      '<input id="customer" /><input id="quantity" class="ng-invalid" /><button id="save"></button>';
    document.body.append(host);
    document.getElementById('save')!.focus();
  }

  afterEach(() => host.remove());

  it('says nothing and moves nothing when every value is right', () => {
    draw();
    expect(revealInvalid(new FormControl('1'), host)).toBe(false);
    expect(document.activeElement?.id).toBe('save');
  });

  it('shows every error and puts the cursor in the first wrong field', () => {
    draw();
    const quantity = new FormControl('', Validators.required);
    expect(revealInvalid([new FormControl('x'), quantity], host)).toBe(true);
    expect(quantity.touched).toBe(true);
    expect(document.activeElement?.id).toBe('quantity');
  });

  it('puts the cursor in a missing field held without a control first, since it leads the form', () => {
    draw();
    const quantity = new FormControl('', Validators.required);
    expect(revealInvalid(quantity, host, '#customer')).toBe(true);
    expect(quantity.touched).toBe(true);
    expect(document.activeElement?.id).toBe('customer');
  });

  it('stops a save for a missing field alone, every control being right', () => {
    draw();
    expect(revealInvalid(new FormControl('1'), host, '#customer')).toBe(true);
    expect(document.activeElement?.id).toBe('customer');
  });

  it('puts the cursor on the button of the app’s own select, which carries the class on itself', () => {
    draw();
    document.getElementById('quantity')!.outerHTML =
      '<app-select class="ng-invalid"><button role="combobox" id="group"></button></app-select>';
    expect(revealInvalid(new FormControl('', Validators.required), host)).toBe(true);
    expect(document.activeElement?.id).toBe('group');
  });

  it('puts the cursor on the box of a checkbox, which carries the class on itself', () => {
    draw();
    document.getElementById('quantity')!.outerHTML =
      '<mat-checkbox class="ng-invalid"><input type="checkbox" id="returned" /></mat-checkbox>';
    expect(revealInvalid(new FormControl('', Validators.required), host)).toBe(true);
    expect(document.activeElement?.id).toBe('returned');
  });

  it.each([
    ['a colour', '<app-colour-field class="ng-invalid"><input id="in" /></app-colour-field>'],
    ['a phone', '<app-phone-field class="ng-invalid"><input id="in" /></app-phone-field>'],
    ['a record picked', '<app-pick-field data-wrong="true"><input id="in" /></app-pick-field>'],
    ['a value refused beside others of its line', '<input id="in" data-wrong="true" />'],
  ])('puts the cursor in %s, which carries no class of a wrong field itself', (_, drawn) => {
    draw();
    document.getElementById('quantity')!.outerHTML = drawn;
    expect(revealInvalid(new FormControl('', Validators.required), host)).toBe(true);
    expect(document.activeElement?.id).toBe('in');
  });
});
