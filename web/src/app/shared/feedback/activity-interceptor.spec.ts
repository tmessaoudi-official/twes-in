// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpContext, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { saidAlready } from '../errors/said-already';
import { activityInterceptor, SILENT } from './activity-interceptor';
import { RequestActivity } from './request-activity';

describe('activityInterceptor', () => {
  const activity = {
    started: vi.fn(),
    reached: vi.fn(),
    failed: vi.fn(),
    heardEnd: vi.fn(),
    quiet: vi.fn(() => false),
  };
  const done = vi.fn();

  beforeEach(() => {
    vi.clearAllMocks();
    activity.started.mockReturnValue(done);
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withInterceptors([activityInterceptor])),
        provideHttpClientTesting(),
        { provide: RequestActivity, useValue: activity },
      ],
    });
  });

  const http = () => TestBed.inject(HttpClient);
  const backend = () => TestBed.inject(HttpTestingController);

  it('tracks an API request from start to answer', () => {
    http().get('/api/customers').subscribe();
    expect(activity.started).toHaveBeenCalledOnce();
    expect(done).not.toHaveBeenCalled();

    backend().expectOne('/api/customers').flush([]);
    expect(activity.reached).toHaveBeenCalledOnce();
    expect(done).toHaveBeenCalledOnce();
  });

  it('reports a failure with its status and address, and still ends the request', () => {
    http()
      .get('/api/customers')
      .subscribe({ error: () => undefined });
    backend()
      .expectOne('/api/customers')
      .error(new ProgressEvent('error'), { status: 0, statusText: 'Unknown Error' });

    expect(activity.failed).toHaveBeenCalledWith(0, '/api/customers', null);
    expect(done).toHaveBeenCalledOnce();
  });

  it('counts a refusal the API answered as proof it is there', () => {
    http()
      .post('/api/customers', {})
      .subscribe({ error: () => undefined });
    backend().expectOne('/api/customers').flush({}, { status: 422, statusText: 'Unprocessable' });

    expect(activity.failed).toHaveBeenCalledWith(422, '/api/customers', null);
  });

  it('counts a 503 naming its reason as the API answering, never as the server out of reach', async () => {
    http()
      .get('/api/invoices/1/pdf', { responseType: 'blob' })
      .subscribe({ error: () => undefined });
    const body = {
      violations: [{ propertyPath: '', message: 'm', payload: { reason: 'renderer_unavailable' } }],
    };
    backend()
      .expectOne('/api/invoices/1/pdf')
      .flush(new Blob([JSON.stringify(body)], { type: 'application/json' }), {
        status: 503,
        statusText: 'Service Unavailable',
      });
    await vi.waitFor(() => expect(activity.reached).toHaveBeenCalledOnce());
    expect(activity.failed).not.toHaveBeenCalled();
  });

  it('still reports a 503 naming nothing, a gateway answering for a restarting API', async () => {
    http()
      .get('/api/customers')
      .subscribe({ error: () => undefined });
    backend()
      .expectOne('/api/customers')
      .flush('Bad gateway', { status: 503, statusText: 'Service Unavailable' });
    await vi.waitFor(() =>
      expect(activity.failed).toHaveBeenCalledWith(503, '/api/customers', null),
    );
    expect(activity.reached).not.toHaveBeenCalled();
  });

  it('marks a refusal taken for the session ending as said, so the screen asking says nothing more', () => {
    activity.failed.mockReturnValueOnce(true);
    let caught: unknown = null;
    http()
      .get('/api/companies/c1/customers')
      .subscribe({ error: (error: unknown) => (caught = error) });
    backend()
      .expectOne('/api/companies/c1/customers')
      .flush({ error: 'authentication_required' }, { status: 401, statusText: 'Unauthorized' });
    expect(activity.failed).toHaveBeenCalledWith(
      401,
      '/api/companies/c1/customers',
      'authentication_required',
    );
    expect(saidAlready(caught)).toBe(true);
  });

  it('hears from every 401 what ended the session, and from nothing else', () => {
    const answers = [
      { body: { done: 'password_changed' }, end: { done: 'password_changed', finalAt: null } },
      {
        body: { done: 'account_deletion', finalAt: '2026-10-20T15:00:00+00:00' },
        end: { done: 'account_deletion', finalAt: '2026-10-20T15:00:00+00:00' },
      },
      { body: { done: 'something_else' }, end: null },
      { body: null, end: null },
    ];
    for (const { body, end } of answers) {
      http()
        .get('/api/auth/me')
        .subscribe({ error: () => undefined });
      backend().expectOne('/api/auth/me').flush(body, { status: 401, statusText: 'Unauthorized' });
      expect(activity.heardEnd).toHaveBeenLastCalledWith(end);
    }
    http()
      .get('/api/auth/me')
      .subscribe({ error: () => undefined });
    backend()
      .expectOne('/api/auth/me')
      .flush({ done: 'password_changed' }, { status: 403, statusText: 'Forbidden' });
    expect(activity.heardEnd).toHaveBeenCalledTimes(answers.length);
  });

  it('leaves a refusal not taken for the session ending to the screen asking', () => {
    let caught: unknown = null;
    http()
      .post('/api/auth/login', {})
      .subscribe({ error: (error: unknown) => (caught = error) });
    backend().expectOne('/api/auth/login').flush({}, { status: 401, statusText: 'Unauthorized' });
    expect(saidAlready(caught)).toBe(false);
  });

  it('leaves a silent request out of the activity shown, while still watching its failures', () => {
    http()
      .put('/api/settings/x', {}, { context: new HttpContext().set(SILENT, true) })
      .subscribe({ error: () => undefined });
    expect(activity.started).not.toHaveBeenCalled();
    backend()
      .expectOne('/api/settings/x')
      .error(new ProgressEvent('error'), { status: 0, statusText: 'Unknown Error' });
    expect(activity.failed).toHaveBeenCalledWith(0, '/api/settings/x', null);
  });

  it('leaves out a request started while a quiet reload runs', () => {
    activity.quiet.mockReturnValueOnce(true);
    http().get('/api/customers').subscribe();
    backend().expectOne('/api/customers').flush([]);
    expect(activity.started).not.toHaveBeenCalled();
    expect(activity.reached).toHaveBeenCalledOnce();
  });

  it('ignores what is not the API, such as the translation files', () => {
    http().get('/i18n/fr.json').subscribe();
    backend().expectOne('/i18n/fr.json').flush({});
    expect(activity.started).not.toHaveBeenCalled();
    expect(activity.reached).not.toHaveBeenCalled();
  });
});
