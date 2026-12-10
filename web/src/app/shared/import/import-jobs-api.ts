// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { listedEffects } from '../effects/effects';
import type { ImportJobKind, ImportJobState, ImportJobStatus } from './import-jobs';

/** The job reader every screen shares: a job is its sender's alone, 404 once forgotten or not theirs. */
@Injectable({ providedIn: 'root' })
export class ImportJobsApi {
  private readonly http = inject(HttpClient);

  async read(companyId: string, id: string): Promise<ImportJobState> {
    return jobOf(
      await firstValueFrom(
        this.http.get<Record<string, unknown>>(
          `/api/companies/${encodeURIComponent(companyId)}/import-jobs/${encodeURIComponent(id)}`,
        ),
      ),
    );
  }

  /** Queues the work an address names, answered 202 with its job (the same job while one is queued or running). */
  async queue(path: string, body: unknown = null): Promise<string> {
    const answer = await firstValueFrom(this.http.post<{ id: string }>(path, body));
    return answer.id;
  }
}

const STATUSES: readonly ImportJobStatus[] = [
  'queued',
  'running',
  'done',
  'refused',
  'step_up_required',
  'failed',
];

const KINDS: readonly ImportJobKind[] = ['run', 'undo', 'restore', 'export'];

function jobOf(answer: Record<string, unknown>): ImportJobState {
  const report = answer['report'];
  return {
    id: typeof answer['id'] === 'string' ? answer['id'] : '',
    kind: KINDS.find((known) => known === answer['kind']) ?? 'run',
    subject: typeof answer['subject'] === 'string' ? answer['subject'] : '',
    status: STATUSES.find((known) => known === answer['status']) ?? 'failed',
    reason: typeof answer['reason'] === 'string' ? answer['reason'] : null,
    report:
      report !== null && typeof report === 'object' && !Array.isArray(report)
        ? (report as Record<string, unknown>)
        : null,
    effects: listedEffects(answer['effects'] ?? null),
  };
}
