// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { HttpClient } from '@angular/common/http';
import { effect } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { TranslateService } from '@ngx-translate/core';
import type { Me } from './api/types.gen';
import { appConfig } from './app.config';
import { AuthFacade } from './auth/auth-facade';
import { InvoicesApi, InvoicesRefused } from './invoices/invoices-api';
import { REPORT_CLIENT_ERROR } from './shared/errors/reporting-error-handler';
import { saidAlready } from './shared/errors/said-already';
import { PAGE_FAULT } from './shared/errors/unknown-refusal';
import { failureOf } from './shared/errors/unknown-refusal-api';
import { Feedback } from './shared/feedback/feedback';
import { TextsParts } from './shared/i18n/texts-part';
import { RecordedFeedback } from './shared/testing/feedback';
import { SessionData } from './shared/session/session-data';
import { SessionLeft } from './shared/session/session-left';

// The texts are fetched through HttpClient, so through every interceptor, while the texts service is still being built:
// an interceptor that builds, on its way, anything needing the texts service (or HttpClient) closes a cycle, and the
// whole application stops at start on NG0200 with every text a key. ngx-translate only warns of it, and unit specs give
// each interceptor its own providers, so neither sees it; this one builds the application's own and asks that the texts
// request leaves.
describe('the application configuration', () => {
  it('sends the texts request through the whole interceptor chain without a cycle', () => {
    TestBed.configureTestingModule({
      providers: [...appConfig.providers, provideHttpClientTesting()],
    });

    TestBed.inject(TranslateService);

    const sent = TestBed.inject(HttpTestingController)
      .match(() => true)
      .map((request) => request.request.url);
    expect(sent.some((url) => url.includes('/i18n/'))).toBe(true);
  });

  it('reports a fault of the page through the browser’s error path, as failureOf says it, to the error log', () => {
    const report = vi.fn(() => Promise.resolve());
    TestBed.configureTestingModule({
      providers: [
        ...appConfig.providers,
        provideHttpClientTesting(),
        { provide: REPORT_CLIENT_ERROR, useValue: report },
      ],
    });
    TestBed.inject(TranslateService);
    const logged = vi.spyOn(console, 'error').mockImplementation(() => undefined);
    // The page's own listener still hears it; this one keeps the test runner's browser from printing it too.
    const unprinted = (event: ErrorEvent): void => event.preventDefault();
    window.addEventListener('error', unprinted);
    const fault = new TypeError("Cannot read properties of null (reading 'map')");

    expect(failureOf(fault)).toEqual({ unknown: PAGE_FAULT });
    window.removeEventListener('error', unprinted);

    expect(report).toHaveBeenCalledWith(
      expect.objectContaining({ message: `TypeError: ${fault.message}` }),
    );
    logged.mockRestore();
  });

  it("drops a company's answer arriving once the session moved to another, through the whole chain", () => {
    TestBed.configureTestingModule({
      providers: [...appConfig.providers, provideHttpClientTesting()],
    });
    const session = TestBed.inject(SessionData);
    session.heard({ user: { id: 'ann' }, company: { id: 'x' } });
    let outcome: unknown = null;
    TestBed.inject(HttpClient)
      .get('/api/companies/x/invoices/summary')
      .subscribe({ next: (body) => (outcome = body), error: (error) => (outcome = error) });
    session.heard({ user: { id: 'ann' }, company: { id: 'y' } });

    TestBed.inject(HttpTestingController).expectOne('/api/companies/x/invoices/summary').flush({});

    expect(outcome).toBeInstanceOf(SessionLeft);
  });

  it('drops the old company’s answer and hands over the new one’s, the session moved by the real signed-in state', async () => {
    TestBed.configureTestingModule({
      providers: [...appConfig.providers, provideHttpClientTesting()],
    });
    const auth = TestBed.inject(AuthFacade);
    const http = TestBed.inject(HttpTestingController);
    const client = TestBed.inject(HttpClient);
    const asked = (url: string): { body?: unknown; error?: unknown } => {
      const outcome: { body?: unknown; error?: unknown } = {};
      client.get(url).subscribe({
        next: (body) => (outcome.body = body),
        error: (error) => (outcome.error = error),
      });
      return outcome;
    };
    // What a screen does on the session's change: read the company it now works in.
    const readsOnChange: string[] = [];
    let onChange: { body?: unknown; error?: unknown } = {};
    TestBed.runInInjectionContext(() =>
      effect(() => {
        const company = auth.me()?.company?.id;
        if (company === undefined) return;
        readsOnChange.push(company);
        onChange = asked(`/api/companies/${company}/first-steps`);
      }),
    );

    const signedIn = auth.load();
    http.expectOne('/api/auth/me').flush(meIn('x'));
    await signedIn;
    TestBed.tick();
    http.expectOne('/api/companies/x/first-steps').flush({ steps: 'x' });
    const late = asked('/api/companies/x/invoices/summary');

    const moved = auth.load();
    http.expectOne('/api/auth/me').flush(meIn('y'));
    await moved;
    TestBed.tick();

    http.expectOne('/api/companies/x/invoices/summary').flush({ rows: 'x' });
    expect(late.error).toBeInstanceOf(SessionLeft);
    // Sent by the effect once the state said y, after SessionData heard it: asked for y, so handed over.
    http.expectOne('/api/companies/y/first-steps').flush({ steps: 'y' });
    expect(readsOnChange).toEqual(['x', 'y']);
    expect(onChange).toEqual({ body: { steps: 'y' } });
  });

  it('says a delete that found nothing there once, through the whole chain, and the reader’s refusal as said', async () => {
    TestBed.configureTestingModule({
      providers: [
        ...appConfig.providers,
        provideHttpClientTesting(),
        { provide: Feedback, useClass: RecordedFeedback },
        // Its words come from a texts part; what this case reads is who says what, not how the words are fetched.
        { provide: TextsParts, useValue: { open: () => Promise.resolve() } },
      ],
    });
    const address = '/api/companies/a/invoices/i1/payments/p1';
    let refusal: unknown = null;
    const deleted = TestBed.inject(InvoicesApi)
      .deletePayment('a', 'i1', 'p1')
      .catch((error: unknown) => (refusal = error));

    // What the API answers a payment already deleted: a problem naming no code of its own.
    TestBed.inject(HttpTestingController)
      .expectOne(address)
      .flush(
        { title: 'An error occurred', status: 404, type: '/errors/404' },
        { status: 404, statusText: 'Not Found' },
      );
    await deleted;
    await Promise.resolve();
    await Promise.resolve();

    expect(refusal).toBeInstanceOf(InvoicesRefused);
    expect(saidAlready(refusal)).toBe(true);
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said.map(({ kind, key }) => ({
      kind,
      key,
    }));
    expect(said).toEqual([{ kind: 'notice', key: 'delete_gone.said' }]);
  });
});

/** The session's own document, working in `company`: what `/api/auth/me` answers. */
function meIn(company: string): Me {
  return {
    user: {
      id: 'ann',
      email: 'ann@example.test',
      displayName: 'Ann',
      locale: 'fr',
      isPlatformOperator: false,
      demo: false,
    },
    company: {
      id: company,
      name: `Company ${company}`,
      countryCode: 'TN',
      currency: 'TND',
      locale: 'fr',
      timezone: 'Africa/Tunis',
      status: 'active',
      role: 'owner',
      access: 'full',
      subscription: null,
      logoVersion: null,
      closing: null,
      refused: false,
      suspensionReason: null,
      recordsUndoableSeconds: 7200,
      eInvoicingFormats: [],
    },
    permissions: ['*'],
    mfa: {
      enrolled: false,
      required: false,
      totp: false,
      passkeys: 0,
      recoveryCodes: 0,
      passkeySignIn: false,
      passkeySignInAllowed: true,
      passkeysHere: 0,
      passkeysGone: 0,
    },
    modules: [],
    plannedModules: [],
    customerScreenCompanyId: null,
    supportAccessUntil: null,
    supportAccessReason: null,
    companyProof: null,
    support: { phone: null, whatsapp: null, email: null },
    phonesOutsideRanges: 'refuse',
    stepUpProof: { passkey: false, code: false, password: true },
    phoneAddress: null,
  };
}
