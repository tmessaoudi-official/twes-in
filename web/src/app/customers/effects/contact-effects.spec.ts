// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { Feedback } from '../../shared/feedback/feedback';
import { provideQuietFeedback, type RecordedFeedback } from '../../shared/testing/feedback';
import { ContactEffects, MAIN_CONTACT_KEPT } from './contact-effects';

describe('ContactEffects', () => {
  beforeEach(() => {
    TestBed.configureTestingModule({ providers: [provideQuietFeedback()] });
  });

  const said = () =>
    (TestBed.inject(Feedback) as RecordedFeedback).said.map(({ kind, key, params }) => ({
      kind,
      key,
      params,
    }));

  it('says how many contacts came back beside the main contact chosen since, as a notice', async () => {
    await TestBed.inject(ContactEffects).say([
      { kind: MAIN_CONTACT_KEPT, id: 'r1', params: { count: 2 } },
    ]);

    expect(said()).toEqual([
      { kind: 'notice', key: 'customers.main_contact_kept', params: { count: 2 } },
    ]);
  });

  it('counts a folded answer by how many it folded, and says nothing of none', async () => {
    const effects = TestBed.inject(ContactEffects);
    await effects.say([{ kind: MAIN_CONTACT_KEPT, id: null, params: {}, count: 3 }]);
    await effects.say([{ kind: 'records.links_cleared', id: 'r1', params: { count: 1 } }]);

    expect(said()).toEqual([
      { kind: 'notice', key: 'customers.main_contact_kept', params: { count: 3 } },
    ]);
  });
});
