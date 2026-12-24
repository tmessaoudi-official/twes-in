// SPDX-License-Identifier: AGPL-3.0-or-later

import { typedText } from '../form/typed-text';
import type { ListPickRecord, ListPickSource } from './list-types';

/**
 * A list's picker over records its page keeps whole, its categories, its places or its people: searched in the browser
 * by their name and code, and named from what is held now.
 */
export function heldPicks(held: () => readonly ListPickRecord[]): ListPickSource {
  return {
    search: async (words) => {
      const wanted = typedText(words).toLocaleLowerCase();
      return held().filter((each) =>
        `${each.code} ${each.name}`.toLocaleLowerCase().includes(wanted),
      );
    },
    held,
  };
}
