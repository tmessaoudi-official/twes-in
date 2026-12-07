// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { WEB_PARAMETERS_UNTIL_TOLD, WebParameters } from './web-parameters';

describe('WebParameters', () => {
  it('holds to the shipped values until the API said the operator’s', () => {
    const parameters = TestBed.inject(WebParameters);

    expect(WEB_PARAMETERS_UNTIL_TOLD).toEqual({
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
    });
    expect(parameters.errorReportsPerPage()).toBe(5);
    expect(parameters.errorReportBounds()).toEqual({
      bytes: 16384,
      messageLength: 500,
      stackLength: 4000,
    });
    expect(parameters.submissionRetryMs()).toBe(15 * 60 * 1000);
    expect(parameters.passwordResetSeconds()).toBe(3600);
    expect(parameters.attachments()).toEqual({
      maxBytes: 10485760,
      types: ['application/pdf', 'image/png', 'image/jpeg', 'image/webp'],
      perSubject: 10,
    });
  });

  it('takes what the API last said', () => {
    const parameters = TestBed.inject(WebParameters);

    parameters.tell({
      ...WEB_PARAMETERS_UNTIL_TOLD,
      errorReportsPerPage: 0,
      submissionRetryMinutes: 2,
    });
    parameters.tell({
      errorReportsPerPage: 12,
      errorReportBytes: 8192,
      errorMessageLength: 200,
      errorStackLength: 1000,
      submissionRetryMinutes: 30,
      passwordResetSeconds: 900,
      signupSeconds: 7200,
      stepUpSeconds: 90,
      recordsUndoableSeconds: 172800,
      erasureUndoableSeconds: 3600,
      attachmentMaxBytes: 5242880,
      attachmentTypes: ['application/pdf'],
      attachmentsPerSubject: 3,
    });

    expect(parameters.errorReportsPerPage()).toBe(12);
    expect(parameters.errorReportBounds()).toEqual({
      bytes: 8192,
      messageLength: 200,
      stackLength: 1000,
    });
    expect(parameters.submissionRetryMs()).toBe(30 * 60 * 1000);
    // The durations the screens state are the operator's, never the shipped hour.
    expect(parameters.passwordResetSeconds()).toBe(900);
    expect(parameters.signupSeconds()).toBe(7200);
    expect(parameters.stepUpSeconds()).toBe(90);
    expect(parameters.recordsUndoableSeconds()).toBe(172800);
    expect(parameters.erasureUndoableSeconds()).toBe(3600);
    // What a file attached to a record may be is the operator's too, never the shipped 10 MB.
    expect(parameters.attachments()).toEqual({
      maxBytes: 5242880,
      types: ['application/pdf'],
      perSubject: 3,
    });
  });
});
