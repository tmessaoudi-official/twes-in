// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  HttpClient,
  HttpContext,
  HttpErrorResponse,
  provideHttpClient,
  withInterceptors,
} from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { refusedFor, saidAlready, sessionLeft } from '../errors/said-already';
import { SessionData } from './session-data';
import { SESSION_ITSELF, sessionAnswersInterceptor } from './session-answers-interceptor';
import { SessionLeft } from './session-left';

const OF_X = '/api/companies/x/invoices/summary';
const OF_ME = '/api/me/notifications';

function at(person: string | null, company: string | null = null): void {
  TestBed.inject(SessionData).heard(
    person === null
      ? null
      : { user: { id: person }, company: company === null ? null : { id: company } },
  );
}

/** What the caller was handed: the body, or the error. */
function asked(url: string, context?: HttpContext): { body?: unknown; error?: unknown } {
  const outcome: { body?: unknown; error?: unknown } = {};
  TestBed.inject(HttpClient)
    .get(url, { context })
    .subscribe({
      next: (body) => (outcome.body = body),
      error: (error) => (outcome.error = error),
    });
  return outcome;
}

function answer(url: string, body: object = { rows: 1 }): void {
  TestBed.inject(HttpTestingController).expectOne(url).flush(body);
}

describe('sessionAnswersInterceptor', () => {
  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withInterceptors([sessionAnswersInterceptor])),
        provideHttpClientTesting(),
      ],
    });
  });

  afterEach(() => TestBed.inject(HttpTestingController).verify());

  it('hands over an answer while the session stays where it asked', () => {
    at('ann', 'x');
    const outcome = asked(OF_X);
    answer(OF_X);
    expect(outcome).toEqual({ body: { rows: 1 } });
  });

  it("drops a company's answer arriving once the session moved to another company", () => {
    at('ann', 'x');
    const outcome = asked(OF_X);
    at('ann', 'y');
    answer(OF_X);
    expect(outcome.body).toBeUndefined();
    expect(outcome.error).toBeInstanceOf(SessionLeft);
  });

  it('drops an answer for a company the session had already left when it asked', () => {
    at('ann', 'x');
    at('ann', 'y');
    const outcome = asked(OF_X);
    answer(OF_X);
    expect(outcome.error).toBeInstanceOf(SessionLeft);
  });

  it("drops an answer naming no company once the session's company moved, as the API answered for the old one", () => {
    at('ann', 'x');
    const outcome = asked(OF_ME);
    at('ann', 'y');
    answer(OF_ME);
    expect(outcome.error).toBeInstanceOf(SessionLeft);
  });

  it('drops an answer once the person signed out, and once another signed in', () => {
    at('ann', 'x');
    const out = asked(OF_ME);
    at(null);
    answer(OF_ME);
    expect(out.error).toBeInstanceOf(SessionLeft);

    at('ann', 'x');
    const replaced = asked(OF_X);
    at('bob', 'x');
    answer(OF_X);
    expect(replaced.error).toBeInstanceOf(SessionLeft);
  });

  it('drops a refusal too, which would otherwise be said on the next company', () => {
    at('ann', 'x');
    const outcome = asked(OF_X);
    at('ann', 'y');
    TestBed.inject(HttpTestingController)
      .expectOne(OF_X)
      .flush({ detail: 'no' }, { status: 500, statusText: 'Server Error' });
    expect(outcome.error).toBeInstanceOf(SessionLeft);
  });

  it('lets a refusal through untouched while the session stays', () => {
    at('ann', 'x');
    const outcome = asked(OF_X);
    TestBed.inject(HttpTestingController)
      .expectOne(OF_X)
      .flush({ detail: 'no' }, { status: 500, statusText: 'Server Error' });
    expect(outcome.error).toBeInstanceOf(HttpErrorResponse);
  });

  it('hands over the answer when the session came back to the company it asked for', () => {
    at('ann', 'x');
    const outcome = asked(OF_X);
    at('ann', 'y');
    at('ann', 'x');
    answer(OF_X);
    expect(outcome).toEqual({ body: { rows: 1 } });
  });

  it("never drops the session's own requests, whose answers decide the session", () => {
    at('ann', 'x');
    const outcome = asked('/api/auth/me', new HttpContext().set(SESSION_ITSELF, true));
    at(null);
    answer('/api/auth/me');
    expect(outcome).toEqual({ body: { rows: 1 } });
  });

  it('never drops what was asked with nobody signed in, the phone lent as a scanner among them', () => {
    at(null);
    const outcome = asked('/api/scan-pairings/p1/choices');
    at('ann', 'x');
    answer('/api/scan-pairings/p1/choices');
    expect(outcome).toEqual({ body: { rows: 1 } });
  });

  it('is said already, under a feature refusal built from it, so no screen says it', () => {
    const refusal = refusedFor(new SessionLeft(OF_X), new Error('network'));
    expect(sessionLeft(refusal)).toBe(true);
    expect(saidAlready(refusal)).toBe(true);
    expect(sessionLeft(new Error('network'))).toBe(false);
  });
});
