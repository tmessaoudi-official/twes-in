// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Pipe, type PipeTransform } from '@angular/core';
import { RouteGates } from './permission-guard';

/**
 * A link's commands when the page they lead to opens for this person, else null: a record names others whose own page
 * another right or module holds, and it writes their name either way. Impure, as the session may change under it.
 */
@Pipe({ name: 'openable', pure: false })
export class OpenablePipe implements PipeTransform {
  private readonly gates = inject(RouteGates);

  transform(commands: unknown[]): unknown[] | null {
    return this.gates.opens(commands) ? commands : null;
  }
}
