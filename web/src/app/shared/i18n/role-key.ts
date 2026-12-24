// SPDX-License-Identifier: AGPL-3.0-or-later

import { Pipe, type PipeTransform } from '@angular/core';
import { TranslatePipe } from '@ngx-translate/core';
import type { Words } from './words/words';

/** The roles every company shares, and support's own, which the release translates under `roles.`. */
const SHIPPED = new Set(['owner', 'admin', 'member', 'clerk', 'accountant', 'support']);

/** What a role is called: a shipped role by its text, one a company made by the name it gave it, never looked up. */
export const roleWords = (name: string): Words =>
  // roles-key: held to the shipped ones, on the same line
  SHIPPED.has(name) ? { label: `roles.${name}` } : { label: name, ownWords: true };

/** `{{ company.role | roleKey }}`: the one way a role's name reaches a template. Impure, as the pipe it extends. */
@Pipe({ name: 'roleKey', pure: false })
export class RoleKeyPipe extends TranslatePipe implements PipeTransform {
  override transform(name: string): string {
    const words = roleWords(name);
    return words.ownWords === true ? words.label : (super.transform(words.label) as string);
  }
}
