// SPDX-License-Identifier: AGPL-3.0-or-later
import { DOCUMENT, inject, Injectable } from '@angular/core';

/** What a person presses to open an editor: a button, a link, or a menu's item. */
const PRESSED_OPEN = 'button, a[href], [role="button"], [role="menuitem"]';

/**
 * A save, which the bars mark: it opens nothing, though a new record saved moves to its own address and draws its form
 * again, and taking that for an opening put the cursor in the first field, a customer's picker, whose list then lay
 * over the bar the person was about to press.
 */
const SAVES = '[data-saves]';

/** A tab of a strip, Material's tab links and tab group's alike. */
const TAB = '[role="tab"]';

/** The first place a person types or chooses in, the screen's own lead field included. */
const FIRST_FIELD = [
  'input:not([type="hidden"]):not([disabled]):not([readonly])',
  'textarea:not([disabled]):not([readonly])',
  '[role="combobox"]:not([aria-disabled="true"])',
].join(', ');

/**
 * The press that opened an editor, so the editor puts the cursor in its first field: what is typed next goes there,
 * not to the button pressed, which the editor's opening often takes off the screen (« Ajouter » hides while its editor
 * is open), leaving the cursor nowhere. A press is kept until the person does anything else, a key or a pointer down,
 * so an editor read from the API first still takes it, and one opened by itself (an address, another tab's change, a
 * page as it opens) never does. Started with the application, so it hears the first press.
 */
@Injectable({ providedIn: 'root' })
export class LastPress {
  private pressed: Element | null = null;

  constructor() {
    const document = inject(DOCUMENT);
    const forget = (): void => {
      this.pressed = null;
    };
    // Capture: a handler stopping the event still leaves the press seen. A click comes after its pointer down or its
    // Enter, so the press it makes is the one kept.
    document.addEventListener('pointerdown', forget, true);
    document.addEventListener('keydown', forget, true);
    document.addEventListener(
      'click',
      (event) => {
        const pressed = event.target instanceof Element ? event.target.closest(PRESSED_OPEN) : null;
        // A tab is a link or a button too, but choosing one shows a part of the page to be read, not an editor: its form
        // leaves the cursor on the strip, which a field below would scroll off a phone's screen.
        this.pressed = pressed?.closest(TAB) || pressed?.closest(SAVES) ? null : pressed;
      },
      true,
    );
  }

  /**
   * Puts the cursor in the first field of `within` when a press outside it opened it and the cursor is still where the
   * press left it: on what was pressed, on the menu's trigger it went back to, or on the page once the pressed button
   * left the screen. A place the page chose itself (a heading after a navigation, a tab) is left alone. The press is
   * used once.
   */
  focusFirstField(within: HTMLElement): void {
    const pressed = this.pressed;
    if (pressed === null || within.contains(pressed)) return;
    const document = within.ownerDocument;
    const at = document.activeElement;
    const leftByPress =
      at === null ||
      at === document.body ||
      (at instanceof HTMLElement &&
        !within.contains(at) &&
        at.getAttribute('tabindex') !== '-1' &&
        at.matches(PRESSED_OPEN));
    if (!leftByPress) return;
    this.pressed = null;
    within.querySelector<HTMLElement>(FIRST_FIELD)?.focus();
  }
}
