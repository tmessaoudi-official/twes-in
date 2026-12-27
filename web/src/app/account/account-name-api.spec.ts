// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { AccountNameApi, AccountNameRefused } from './account-name-api';

describe('AccountNameApi', () => {
  let http: HttpTestingController;
  let api: AccountNameApi;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });
    http = TestBed.inject(HttpTestingController);
    api = TestBed.inject(AccountNameApi);
  });

  afterEach(() => http.verify());

  async function refusal(body: object, status: number): Promise<unknown> {
    const answer = api.save('Nadia').catch((error: unknown) => error);
    http.expectOne('/api/auth/account/name').flush(body, { status, statusText: 'Refused' });
    const refused = await answer;
    expect(refused).toBeInstanceOf(AccountNameRefused);
    return (refused as AccountNameRefused).code;
  }

  it('sends the name', async () => {
    const answer = api.save('Nadia Trabelsi');
    const sent = http.expectOne({ method: 'PUT', url: '/api/auth/account/name' });
    expect(sent.request.body).toEqual({ displayName: 'Nadia Trabelsi' });
    sent.flush(null, { status: 204, statusText: 'No Content' });
    await answer;
  });

  it('says why a name was refused', async () => {
    const refusing = (reason: string) => ({
      violations: [{ propertyPath: 'displayName', message: 'No.', payload: { reason } }],
    });
    expect(await refusal(refusing('value_required'), 422)).toBe('value_required');
    expect(await refusal(refusing('too_long'), 422)).toBe('too_long');
    expect(await refusal(refusing('of_tomorrow'), 422)).toBe('invalid');
    expect(await refusal({ error: 'demo_account' }, 403)).toEqual({ unknown: 'demo_account' });
  });

  it('keeps a lost connection for what it is', async () => {
    const answer = api.save('Nadia').catch((error: unknown) => error);
    http.expectOne('/api/auth/account/name').error(new ProgressEvent('error'));
    expect(((await answer) as AccountNameRefused).code).toBe('network');
  });
});
