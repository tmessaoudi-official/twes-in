// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  type AfterContentChecked,
  Directive,
  inject,
  Injector,
  input,
  signal,
} from '@angular/core';
import { NgControl } from '@angular/forms';

/**
 * Whether the value a control of the app's own holds is refused, for the box it draws itself: Material's fields turn
 * red and set `aria-invalid` by asking their form control at every check of the page around them, and a control drawn by
 * hand asks the same here, so its marks come with the sentence under it. A page that holds the refusal beside the
 * control, as a signal, says so through `refused`.
 */
@Directive()
export class RefusedControl implements AfterContentChecked {
  readonly refused = input(false);

  private readonly injector = inject(Injector);
  private readonly wrong = signal(false);

  /** Read by the box: wrong and left, or refused by its page. */
  readonly said = (): boolean => this.refused() || this.wrong();

  ngAfterContentChecked(): void {
    // Asked for here and not injected: the control's directive is made with the very component this one sits on.
    const control = this.injector.get(NgControl, null, { self: true, optional: true })?.control;
    this.wrong.set(control?.invalid === true && control.touched);
  }
}
