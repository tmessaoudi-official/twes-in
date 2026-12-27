// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { AccountEmailApi, AccountEmailRefused } from './account-email-api';

const CHANGE = '/api/auth/account/email-change';
const WAITING = { email: 'nadia@exemple.tn', expiresAt: '2026-12-26T20:15:00+00:00' };

describe('AccountEmailApi', () => {
  let http: HttpTestingController;
  let api: AccountEmailApi;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });
    http = TestBed.inject(HttpTestingController);
    api = TestBed.inject(AccountEmailApi);
  });

  afterEach(() => http.verify());

  it('reads the change that waits, asks for one, confirms it and takes it back', async () => {
    const read = api.waiting();
    http.expectOne({ method: 'GET', url: CHANGE }).flush({ pending: null });
    expect(await read).toBeNull();

    const asked = api.ask('nadia@exemple.tn');
    const sent = http.expectOne({ method: 'POST', url: CHANGE });
    expect(sent.request.body).toEqual({ email: 'nadia@exemple.tn' });
    sent.flush({ pending: WAITING });
    expect(await asked).toEqual(WAITING);

    const confirmed = api.confirm('123456');
    const code = http.expectOne({ method: 'POST', url: `${CHANGE}/confirm` });
    expect(code.request.body).toEqual({ code: '123456' });
    code.flush(null, { status: 204, statusText: 'No Content' });
    await confirmed;

    const back = api.takeBack();
    http
      .expectOne({ method: 'DELETE', url: CHANGE })
      .flush(null, { status: 204, statusText: 'No Content' });
    await back;
  });

  it('says why a change was refused, by its code or its reason', async () => {
    const refused = async (body: object, status: number): Promise<unknown> => {
      const answer = api.ask('nadia@exemple.tn').catch((error: unknown) => error);
      http.expectOne(CHANGE).flush(body, { status, statusText: 'Refused' });
      const error = await answer;
      expect(error).toBeInstanceOf(AccountEmailRefused);
      return (error as AccountEmailRefused).code;
    };
    const reason = (said: string) => ({
      violations: [{ propertyPath: 'email', message: 'No.', payload: { reason: said } }],
    });
    expect(await refused(reason('invalid_email'), 422)).toBe('invalid_email');
    expect(await refused(reason('unchanged'), 422)).toBe('unchanged');
    expect(await refused(reason('of_tomorrow'), 422)).toBe('invalid');
    expect(await refused({ error: 'step_up_required' }, 403)).toBe('step_up_required');
    expect(await refused({ error: 'too_many_attempts' }, 429)).toBe('too_many_attempts');
    expect(await refused({ error: 'invalid_code' }, 422)).toBe('invalid_code');
    expect(await refused({ error: 'email_change_over' }, 409)).toBe('email_change_over');
    expect(await refused({ error: 'email_taken' }, 409)).toBe('email_taken');
    expect(await refused({ error: 'demo_account' }, 403)).toEqual({ unknown: 'demo_account' });
  });

  it('keeps a lost connection for what it is', async () => {
    const answer = api.waiting().catch((error: unknown) => error);
    http.expectOne(CHANGE).error(new ProgressEvent('error'));
    expect(((await answer) as AccountEmailRefused).code).toBe('network');
  });
});
