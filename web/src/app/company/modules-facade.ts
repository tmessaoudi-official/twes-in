// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { AuthFacade } from '../auth/auth-facade';
import { LatestRequest, requestState } from '../shared/feedback/request-state';
import { ModulesApi, ModulesRefused, type ModulesError } from './modules-api';
import type { ModuleRow } from './modules-types';
import { sessionSignal } from '../shared/session/session-data';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** The modules of the company being worked in, and switching them. */
@Injectable({ providedIn: 'root' })
export class ModulesFacade {
  private readonly api = inject(ModulesApi);
  private readonly auth = inject(AuthFacade);
  private readonly modulesSignal = sessionSignal<readonly ModuleRow[]>([]);
  private readonly state = requestState(codeOf);
  private readonly reads = new LatestRequest();

  readonly modules = this.modulesSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, which « Réessayer » answers; a refused save is not. */
  readonly readFailed = this.state.readFailed;

  async load(companyId: string): Promise<void> {
    await this.state.read(() => this.read(companyId));
  }

  /**
   * True when the API accepted it. The modules are read again, and so is the signed-in state, which names the
   * modules the company has on: the navigation and the module pages follow it.
   */
  async switch(companyId: string, key: string, enabled: boolean): Promise<boolean> {
    return this.state.write(() => this.api.switch(companyId, key, enabled), {
      reread: async () => {
        // `refresh`, never `load`: the write succeeded, so a moment without the API afterwards must not sign
        // the person out of a session that is still perfectly valid.
        await this.auth.refresh();
        await this.read(companyId);
      },
    });
  }

  /**
   * « Me prévenir » on a planned module, or its withdrawal. True when the API accepted it; the module's row then
   * reads what the API kept.
   */
  async setInterest(companyId: string, key: string, interested: boolean): Promise<boolean> {
    return this.state.write(async () => {
      const row = await this.api.setInterest(companyId, key, interested);
      // answer-order: one row merged by its key, over whatever list is held.
      this.modulesSignal.update((rows) => rows.map((each) => (each.key === row.key ? row : each)));
    });
  }

  private read(companyId: string): Promise<boolean> {
    return this.reads.take(
      () => this.api.list(companyId),
      (modules) => this.modulesSignal.set(modules),
    );
  }

  clearError(): void {
    this.state.clearError();
  }
}

function codeOf(error: unknown): ModulesError | UnknownRefusal {
  return error instanceof ModulesRefused ? error.code : failureOf(error);
}
