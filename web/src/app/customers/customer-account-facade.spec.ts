// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { refusedFor } from '../shared/errors/said-already';
import { SessionLeft } from '../shared/session/session-left';
import { CustomerAccountFacade } from './customer-account-facade';
import { CustomersApi, CustomersRefused } from './customers-api';

describe('CustomerAccountFacade', () => {
  const account = vi.fn();

  beforeEach(() => {
    account.mockReset();
    TestBed.configureTestingModule({
      providers: [{ provide: CustomersApi, useValue: { account } }],
    });
  });

  it('says why an account could not be read', async () => {
    const facade = TestBed.inject(CustomerAccountFacade);
    account.mockRejectedValueOnce(new CustomersRefused('not_found'));
    await facade.load('c1', 'u1');
    expect(facade.error()).toBe('not_found');
    expect(facade.account()).toBeNull();
  });

  it('says nothing of an answer dropped because the session moved', async () => {
    const facade = TestBed.inject(CustomerAccountFacade);
    account.mockRejectedValueOnce(
      refusedFor(
        new SessionLeft('/api/companies/c1/customers/u1/account'),
        new CustomersRefused('network'),
      ),
    );
    await facade.load('c1', 'u1');
    expect(facade.error()).toBeNull();
  });
});
