// SPDX-License-Identifier: AGPL-3.0-or-later

import { InjectionToken } from '@angular/core';

/**
 * How long typing rests before what was typed is acted on (docs/SPEC.md § 7, 2026-09-17, ruling 3): words searched, a
 * document's figures, a price with its taxes, a preview drawn. Long enough that a word or a number is asked once
 * rather than letter by letter, short enough that the answer follows the hand. One pause for every screen; a spec
 * gives it 0 rather than wait it out.
 */
export const TYPING_PAUSE = new InjectionToken<number>('TYPING_PAUSE', {
  providedIn: 'root',
  factory: () => 300,
});
