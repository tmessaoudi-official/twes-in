// SPDX-License-Identifier: AGPL-3.0-or-later

import { addAriaReferencedId, removeAriaReferencedId } from '@angular/cdk/a11y';
import {
  afterRenderEffect,
  Directive,
  ElementRef,
  inject,
  input,
  type WritableSignal,
} from '@angular/core';
import type { MatCheckbox } from '@angular/material/checkbox';

/** A control of the app's own: it binds the ids of what is said under it itself, beside those it describes itself by. */
export interface SaidUnder {
  readonly saidBy: WritableSignal<readonly string[]>;
}

type Said = HTMLElement | Pick<MatCheckbox, '_inputElement'> | SaidUnder;

let nextId = 0;

/**
 * Ties a sentence drawn beside a control to it, by its template reference, so that a screen reader landing on the
 * control reads the sentence after its name: `appRefusalOf` why its value is refused, `appHintOf` what to type. Material
 * does so for what sits inside its fields, `<mat-error>` and `<mat-hint>`; a sentence under one, or under a control the
 * app draws itself, was read once as it appeared, and by nobody coming back to the field. A checkbox Material draws has
 * no refused state either: its refusal marks it here.
 */
@Directive({ selector: '[appRefusalOf], [appHintOf]' })
export class SaidOf {
  /** The control it says is wrong, or each of them where it is said of two, a period's days. */
  readonly appRefusalOf = input<Said | readonly Said[]>();
  readonly appHintOf = input<Said>();

  constructor() {
    const sentence = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
    // Once drawn: Material's checkbox makes its input after the sentence beside it is created.
    afterRenderEffect((onCleanup) => {
      const refused = this.appRefusalOf();
      const said = refused ?? this.appHintOf();
      if (said === undefined) return;
      if (sentence.id === '') sentence.id = `twes-said-${nextId++}`;
      const untie = (isSeveral(said) ? said : [said]).map((control) =>
        tie(control, sentence.id, refused !== undefined),
      );
      onCleanup(() => untie.forEach((each) => each()));
    });
  }
}

function isSeveral(said: Said | readonly Said[]): said is readonly Said[] {
  return Array.isArray(said);
}

/** Adds the sentence to what describes the control, and hands back what takes it off. */
function tie(control: Said, id: string, refused: boolean): () => void {
  if ('saidBy' in control) {
    control.saidBy.update((ids) => [...ids, id]);
    return () => control.saidBy.update((ids) => ids.filter((each) => each !== id));
  }
  const checkbox = '_inputElement' in control ? control._inputElement.nativeElement : null;
  const field = checkbox ?? (control as HTMLElement);
  addAriaReferencedId(field, 'aria-describedby', id);
  if (refused) checkbox?.setAttribute('aria-invalid', 'true');
  return () => {
    removeAriaReferencedId(field, 'aria-describedby', id);
    if (refused) checkbox?.removeAttribute('aria-invalid');
  };
}
