// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, input } from '@angular/core';

/**
 * What a dialog acts on, in the words its list names it by, the number first: a document's number and its customer.
 * Empty where the dialog acts on no one thing, such as products counted in its question.
 */
export type DialogSubject = readonly string[];

/** A document written for a customer: its number once it has one, and the customer as it recorded them, or today. */
export function documentSubject(
  document:
    | {
        readonly number: string | null;
        readonly recordedCustomerName: string | null;
        readonly customerName: string;
      }
    | null
    | undefined,
): DialogSubject {
  return document
    ? wordsOf(document.number, document.recordedCustomerName ?? document.customerName)
    : [];
}

/** The words there are, those missing or empty left out. */
export function wordsOf(...words: readonly (string | null | undefined)[]): DialogSubject {
  return words.filter((word): word is string => word !== null && word !== undefined && word !== '');
}

/**
 * The line under a dialog's title naming what it acts on. A dialog covers the page on a phone, and opens from a list's
 * row or from a toast's next step once another document is on screen: without it nothing says which one is paid. It sits
 * inside the title, so the dialog is announced with it.
 */
@Component({
  selector: 'app-dialog-subject',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @if (of().length > 0) {
      <span
        class="block text-sm font-normal break-words text-on-surface-variant"
        data-testid="dialog-subject"
      >
        @for (word of of(); track $index) {
          @if (!$first) {
            &ngsp;·&ngsp;
          }
          <bdi>{{ word }}</bdi>
        }
      </span>
    }
  `,
})
export class DialogSubjectLine {
  readonly of = input.required<DialogSubject>();
}
