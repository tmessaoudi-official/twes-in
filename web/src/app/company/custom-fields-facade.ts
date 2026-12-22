// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { requestState } from '../shared/feedback/request-state';
import { OpenSubject } from '../shared/feedback/open-subject';
import {
  CustomFieldsApi,
  CustomFieldsRefused,
  type CustomFieldsError,
} from '../shared/custom-fields/custom-fields-api';
import type {
  CustomFieldDefinition,
  CustomFieldEntity,
  CustomFieldInput,
} from '../shared/custom-fields/custom-fields-types';
import { sessionSignal } from '../shared/session/session-data';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** The custom fields the company being worked in adds to one kind of record, retired ones included. */
@Injectable({ providedIn: 'root' })
export class CustomFieldsFacade {
  private readonly api = inject(CustomFieldsApi);
  private readonly fieldsSignal = sessionSignal<readonly CustomFieldDefinition[]>([]);
  private readonly state = requestState(codeOf);
  /** The kind of record whose fields are held: another kind's are never left under its tab, nor a failed read's. */
  private readonly kind = new OpenSubject(() => this.fieldsSignal.set([]));

  readonly fields = this.fieldsSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, what a list says in place of its rows; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  /** The fields the last save was refused on, for the form to say under each. */
  readonly refusals = this.state.refusals;

  async load(companyId: string, entity: CustomFieldEntity): Promise<void> {
    await this.state.read(() =>
      this.kind.open(
        entity,
        () => this.api.list(companyId, entity),
        (fields) => this.fieldsSignal.set(fields),
      ),
    );
  }

  /** True when the API accepted it; the fields of its kind of record are read again. */
  async create(companyId: string, input: CustomFieldInput): Promise<boolean> {
    return this.write(companyId, input.entity, () => this.api.create(companyId, input));
  }

  async revise(
    companyId: string,
    id: string,
    input: CustomFieldInput,
    version: number | null,
  ): Promise<boolean> {
    return this.write(companyId, input.entity, () =>
      this.api.revise(companyId, id, input, version),
    );
  }

  clearError(): void {
    this.state.clearError();
  }

  private async write(
    companyId: string,
    entity: CustomFieldEntity,
    call: () => Promise<unknown>,
  ): Promise<boolean> {
    return this.state.write(call, {
      reread: () =>
        this.kind.again(
          entity,
          () => this.api.list(companyId, entity),
          (fields) => this.fieldsSignal.set(fields),
        ),
    });
  }
}

function codeOf(error: unknown): CustomFieldsError | UnknownRefusal {
  return error instanceof CustomFieldsRefused ? error.code : failureOf(error);
}
