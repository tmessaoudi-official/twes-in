// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { HealthApi, type PasskeyPlace } from './health-api';

describe('HealthApi', () => {
  const place = { host: 'localhost', address: 'http://localhost:8090' };
  let read: readonly PasskeyPlace[] | undefined;

  function asked() {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });
    read = undefined;
    TestBed.inject(HealthApi)
      .passkeys()
      .subscribe((places) => (read = places));
    return TestBed.inject(HttpTestingController).expectOne('/api/health');
  }

  it('reads where passkeys work', () => {
    asked().flush({ status: 'ok', passkeys: { places: [place] } });
    expect(read).toEqual([place]);
  });

  it('reads it from a degraded API', () => {
    asked().flush(
      { status: 'degraded', passkeys: { places: [place] } },
      { status: 503, statusText: 'Service Unavailable' },
    );
    expect(read).toEqual([place]);
  });

  it.each([
    ['the release before, which names one address alone', { status: 'ok', passkeys: place }],
    ['an answer naming none', { status: 'ok' }],
  ])('reads nothing from %s', (_which, body) => {
    asked().flush(body);
    expect(read).toEqual([]);
  });

  it('reads nothing when nobody answers', () => {
    asked().error(new ProgressEvent('error'));
    expect(read).toEqual([]);
  });
});
