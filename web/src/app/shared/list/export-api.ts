// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable, Injector } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { DEMO_REFUSED, isDemoRefused } from '../demo/demo-refused-interceptor';
import type { FieldRefusal } from '../form/field-refusals';
import { formRefusalsIn } from '../form/form-refusals-api';
import { saidAlready } from '../errors/said-already';
import { withJsonBody } from '../errors/unknown-refusal-api';
import { ImportJobs } from '../import/import-jobs';
import { ImportJobsApi } from '../import/import-jobs-api';

/** What the API refused the file for (a filter it cannot be made under), which fetching it again would meet again. */
export interface ExportRefused {
  readonly refusals: readonly FieldRefusal[];
}

/**
 * A file the import worker makes, a list's own or a selection printed: the company it is of is the address's.
 */
const LIST_FILE = /^\/api\/companies\/([^/?]+)\/exports\/[a-z-]+\.(?:csv|xlsx|pdf|zip)(?:\?|$)/;

/** The address a file is fetched from once made. */
export interface ExportMade {
  readonly made: string;
}

/**
 * A list's file, fetched by the page rather than followed as a link, so a refusal can be answered in the page: the API
 * answers `step_up_required` until the person proved who they are in the last few minutes (docs/SPEC.md § 7, audit H-b2).
 * A list's own file is made by the import worker, so a long list never holds a request: asked for, waited on as any
 * job, then fetched from the address the request named, where the proof is asked again.
 */
@Injectable({ providedIn: 'root' })
export class ExportApi {
  private readonly http = inject(HttpClient);
  private readonly injector = inject(Injector);

  /** Whether an address names a list's own file or a printed selection, which the worker makes before it is fetched. */
  listFile(address: string): boolean {
    return LIST_FILE.test(address);
  }

  /**
   * Where the made file is fetched from once the worker's job ended, or what stopped it being asked for, as `file`
   * answers; an address naming no list file is fetched from as it is.
   */
  async made(
    address: string,
  ): Promise<ExportMade | 'step_up' | typeof DEMO_REFUSED | 'said' | ExportRefused | 'failed'> {
    const list = LIST_FILE.exec(address);
    if (list === null) return { made: address };
    let asked: { id: string; file: string };
    try {
      asked = await firstValueFrom(this.http.post<{ id: string; file: string }>(address, null));
    } catch (error) {
      return this.failure(error);
    }
    const companyId = decodeURIComponent(list[1]);
    const jobs = this.injector.get(ImportJobsApi);
    try {
      const ended = await this.injector
        .get(ImportJobs)
        .until(asked.id, () => jobs.read(companyId, asked.id));
      // However the job ended, the file is fetched: what kept it (a filter, a full disk) is its answer, in its words.
      return ended === null ? 'failed' : { made: asked.file };
    } catch (error) {
      return saidAlready(error) ? 'said' : 'failed';
    }
  }

  /**
   * The file, `step_up` when the API wants the proof first, `demo_refused` when the demo hands out no such file, which
   * the interceptor has said already, `said` for any other failure an interceptor has said (a full disk), what it was
   * refused for, or `failed` for anything else.
   */
  async file(
    address: string,
  ): Promise<Blob | 'step_up' | typeof DEMO_REFUSED | 'said' | ExportRefused | 'failed'> {
    try {
      return await firstValueFrom(this.http.get(address, { responseType: 'blob' }));
    } catch (error) {
      return this.failure(error);
    }
  }

  private async failure(
    error: unknown,
  ): Promise<'step_up' | typeof DEMO_REFUSED | 'said' | ExportRefused | 'failed'> {
    if (isDemoRefused(error)) return DEMO_REFUSED;
    if (saidAlready(error)) return 'said';
    if (await stepUpAsked(error)) return 'step_up';
    const refusals = await formRefusalsIn(this.injector, await withJsonBody(error));
    return refusals.length > 0 ? { refusals } : 'failed';
  }
}

/** Whether a file's failure is the API waiting for who is at the screen to prove it again. */
export async function stepUpAsked(error: unknown): Promise<boolean> {
  if (!(error instanceof HttpErrorResponse) || error.status !== 403) return false;
  try {
    // A file's refusal comes as the file would have, a Blob; a request answering JSON hands its body read.
    const body: unknown =
      error.error instanceof Blob ? JSON.parse(await error.error.text()) : error.error;
    return (
      typeof body === 'object' &&
      body !== null &&
      (body as { error?: unknown }).error === 'step_up_required'
    );
  } catch {
    // failure-kept: a 403 whose body is not JSON is not the step-up's.
    return false;
  }
}
