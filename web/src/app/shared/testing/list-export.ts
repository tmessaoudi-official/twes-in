// SPDX-License-Identifier: AGPL-3.0-or-later

import type { HttpTestingController } from '@angular/common/http/testing';
import type { ComponentFixture } from '@angular/core/testing';
import type { ExportFormat } from '../list/export-address';

/**
 * Opens a list's « Exporter ▾ » and finds one format's entry, which the menu draws over the page rather than inside the
 * component; null where the list offers no export at all.
 */
export function exportEntry(
  fixture: ComponentFixture<unknown>,
  testId: string,
  format: ExportFormat,
): HTMLElement | null {
  const trigger = (fixture.nativeElement as HTMLElement).querySelector<HTMLElement>(
    `[data-testid="${testId}"]`,
  );
  if (trigger === null) return null;
  if (trigger.getAttribute('aria-expanded') !== 'true') {
    trigger.click();
    fixture.detectChanges();
  }
  return document.body.querySelector<HTMLElement>(`[data-testid="${testId}-${format}"]`);
}

/**
 * Answers a list's file as the API does once the page asked for it: the request that queues it, the job read as ended,
 * then the file itself from the address the request named. `settle` lets the page take each answer before the next.
 */
export async function answerListFile(
  http: HttpTestingController,
  address: string,
  file: Blob,
  settle: () => Promise<void>,
): Promise<void> {
  const company = /^\/api\/companies\/([^/]+)\//.exec(address)?.[1] ?? '';
  const made = `/api/companies/${company}/export-jobs/job-1/file`;
  http
    .expectOne({ method: 'POST', url: address })
    .flush(
      { id: 'job-1', job: `/api/companies/${company}/import-jobs/job-1`, file: made },
      { status: 202, statusText: 'Accepted' },
    );
  await settle();
  http
    .expectOne(`/api/companies/${company}/import-jobs/job-1`)
    .flush({ id: 'job-1', kind: 'export', subject: 'x', status: 'done' });
  await settle();
  http.expectOne({ method: 'GET', url: made }).flush(file);
  await settle();
}
