// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, Injectable, signal } from '@angular/core';

/** What the operator sets for the page itself, as `/api/health` says it (`app.client_errors.per_page`, …). */
export interface WebParameterValues {
  /** The errors one page load reports; 0 sends none. */
  errorReportsPerPage: number;
  /** The size in bytes past which the API refuses a report unread (`app.client_errors.max_body`). */
  errorReportBytes: number;
  /** The characters of a report's message the API keeps (`app.client_errors.max_message`). */
  errorMessageLength: number;
  /** The characters of a report's stack the API keeps (`app.client_errors.max_stack`). */
  errorStackLength: number;
  /** The minutes a write whose answer never came keeps its key for being sent again. */
  submissionRetryMinutes: number;
  /** How long a password reset link works, in seconds (`app.password_reset.valid_for`). */
  passwordResetSeconds: number;
  /** How long a signup link works, in seconds (`app.signup.valid_for`). */
  signupSeconds: number;
  /** How long a confirmed step-up proof holds, in seconds (`app.step_up.valid_for`). */
  stepUpSeconds: number;
  /** How long a delete, a merge or an import can be taken back, in seconds (`app.records.undoable_for`). */
  recordsUndoableSeconds: number;
  /** How long an erasure can be taken back, in seconds (`app.erasure.undoable_for`). */
  erasureUndoableSeconds: number;
  /** The most a file attached to a record holds, in bytes (`app.files.upload_max_bytes`). */
  attachmentMaxBytes: number;
  /** The media types such a file may be, read by the API from its bytes (`app.files.attachment_types`). */
  attachmentTypes: readonly string[];
  /** The most files one record keeps (`app.files.attachments_per_subject`). */
  attachmentsPerSubject: number;
}

/** What a file attached to a record may be, which the zone taking one states and checks before sending it. */
export interface AttachmentLimits {
  maxBytes: number;
  types: readonly string[];
  perSubject: number;
}

/**
 * The shipped values, which the page holds to until the API has said the operator's: the same numbers services.yaml
 * ships, so a page that never hears the API behaves as every page did before they were parameters.
 */
export const WEB_PARAMETERS_UNTIL_TOLD: WebParameterValues = {
  errorReportsPerPage: 5,
  errorReportBytes: 16384,
  errorMessageLength: 500,
  errorStackLength: 4000,
  submissionRetryMinutes: 15,
  passwordResetSeconds: 3600,
  signupSeconds: 86400,
  stepUpSeconds: 300,
  recordsUndoableSeconds: 86400,
  erasureUndoableSeconds: 86400,
  attachmentMaxBytes: 10485760,
  attachmentTypes: ['application/pdf', 'image/png', 'image/jpeg', 'image/webp'],
  attachmentsPerSubject: 10,
};

/**
 * The operator's values for the page, told by `/api/health`, which every page reads as it starts (`BuildInfo`), signed
 * out too. Holds no request of its own, so an interceptor may read it without building the HTTP client again.
 */
@Injectable({ providedIn: 'root' })
export class WebParameters {
  private readonly told = signal<WebParameterValues | null>(null);
  private readonly values = computed(() => this.told() ?? WEB_PARAMETERS_UNTIL_TOLD);

  /** How many errors this page load reports; 0 sends none. */
  readonly errorReportsPerPage = computed(
    () => (this.told() ?? WEB_PARAMETERS_UNTIL_TOLD).errorReportsPerPage,
  );
  /** What the API keeps of an error report, which the sender cuts it to before sending. */
  readonly errorReportBounds = computed(() => {
    const values = this.values();
    return {
      bytes: values.errorReportBytes,
      messageLength: values.errorMessageLength,
      stackLength: values.errorStackLength,
    };
  });
  /** How long a write whose answer never came keeps its key for being sent again, in milliseconds. */
  readonly submissionRetryMs = computed(
    () => (this.told() ?? WEB_PARAMETERS_UNTIL_TOLD).submissionRetryMinutes * 60 * 1000,
  );

  /**
   * The durations a screen states, in seconds, which it says through the `duration` pipe: a text never names a fixed
   * hour the operator may have changed.
   */
  readonly passwordResetSeconds = computed(() => this.values().passwordResetSeconds);
  readonly signupSeconds = computed(() => this.values().signupSeconds);
  readonly stepUpSeconds = computed(() => this.values().stepUpSeconds);
  readonly recordsUndoableSeconds = computed(() => this.values().recordsUndoableSeconds);
  readonly erasureUndoableSeconds = computed(() => this.values().erasureUndoableSeconds);

  /** What a file attached to a record may be: an expense's, a quote's, a loss's, never a fixed 10 MB. */
  readonly attachments = computed(
    (): AttachmentLimits => {
      const values = this.values();
      return {
        maxBytes: values.attachmentMaxBytes,
        types: values.attachmentTypes,
        perSubject: values.attachmentsPerSubject,
      };
    },
    {
      equal: (a, b) =>
        a.maxBytes === b.maxBytes &&
        a.perSubject === b.perSubject &&
        a.types.join(',') === b.types.join(','),
    },
  );

  /** What the API said; the last answer wins, so an operator's change reaches a page left open. */
  tell(values: WebParameterValues): void {
    this.told.set(values);
  }
}
