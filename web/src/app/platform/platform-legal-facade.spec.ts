// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { refusedFor } from '../shared/errors/said-already';
import { StepUp } from '../shared/step-up/step-up';
import { LegalIdentityRefused, LegalTextRefused, PlatformLegalApi } from './platform-legal-api';
import { PlatformLegalFacade } from './platform-legal-facade';
import { Feedback } from '../shared/feedback/feedback';
import { provideQuietFeedback, type RecordedFeedback } from '../shared/testing/feedback';
import { demoAnswer } from '../shared/testing/said-answers';

// The proof dialog is answered by the test; `retrying` itself is StepUp's own.
const stepUp = Object.assign(Object.create(StepUp.prototype) as StepUp, {
  request: vi.fn<(intro?: string) => Promise<boolean>>(),
});

/** What the API answers a text it refuses. */
const unprocessable = new HttpErrorResponse({ status: 422 });

/** The platform's wall, holding a write back until the operator proves who is at the screen again. */
const proofWanted = new HttpErrorResponse({ status: 403, error: { error: 'step_up_required' } });

// docs/SPEC.md § 7, the step-up list: writing, validating and the identity are platform writes.
describe('PlatformLegalFacade', () => {
  const api = {
    overview: vi.fn(async () => []),
    identity: vi.fn(async () => ({
      values: { 'publisher.name': 'twes' },
      versions: { 'publisher.name': 2 },
      country: 'FR' as string | null,
    })),
    saveIdentity: vi.fn(),
    versions: vi.fn(async () => []),
    write: vi.fn(),
    validate: vi.fn(),
    draft: vi.fn<() => Promise<string>>(),
  };
  let facade: PlatformLegalFacade;

  beforeEach(() => {
    api.identity.mockClear();
    api.saveIdentity.mockReset();
    api.write.mockReset();
    api.validate.mockReset();
    TestBed.configureTestingModule({
      providers: [
        { provide: PlatformLegalApi, useValue: api },
        { provide: StepUp, useValue: stepUp },
        provideQuietFeedback(),
      ],
    });
    facade = TestBed.inject(PlatformLegalFacade);
  });

  it("reads the open page's shipped text, and says once when it could not be read", async () => {
    const said = () => (TestBed.inject(Feedback) as RecordedFeedback).said.map((each) => each.key);
    expect(await facade.shippedDraft()).toBeNull();
    expect(api.draft).not.toHaveBeenCalled();

    await facade.open('privacy', 'fr');
    api.draft.mockResolvedValueOnce('## Données');
    expect(await facade.shippedDraft()).toBe('## Données');
    expect(api.draft).toHaveBeenCalledWith('privacy', 'fr');

    api.draft.mockRejectedValueOnce(new HttpErrorResponse({ status: 0 }));
    expect(await facade.shippedDraft()).toBeNull();
    expect(said()).toEqual(['platform.legal.shipped_failed']);

    api.draft.mockRejectedValueOnce(demoAnswer());
    expect(await facade.shippedDraft()).toBeNull();
    expect(said()).toEqual(['platform.legal.shipped_failed']);

    // An answer the API gave is named by its code, never said as a read to try again.
    api.draft.mockRejectedValueOnce(new HttpErrorResponse({ status: 500 }));
    expect(await facade.shippedDraft()).toBeNull();
    const last = (TestBed.inject(Feedback) as RecordedFeedback).said.at(-1);
    expect(last).toMatchObject({ key: 'feedback.unknown_refusal', params: { code: '500' } });
  });

  it('asks the operator for the proof the platform wants, then publishes the version', async () => {
    stepUp.request.mockReset().mockResolvedValue(true);
    api.write.mockRejectedValueOnce(proofWanted).mockResolvedValueOnce(undefined);
    await facade.open('mentions', 'fr');

    expect(await facade.write('## Éditeur')).toBe(true);

    expect(stepUp.request).toHaveBeenCalledWith('step_up.intro_change');
    expect(api.write).toHaveBeenCalledTimes(2);
    expect(facade.failed()).toBe(false);
  });

  it('validates the version read, and reads the versions again when another was published since', async () => {
    await facade.open('mentions', 'fr');
    api.validate.mockResolvedValueOnce('validated');
    expect(await facade.validate('v1')).toBe('validated');
    expect(api.validate).toHaveBeenLastCalledWith('mentions', 'fr', 'v1');

    const version = { id: 'v2' } as never;
    api.validate.mockResolvedValueOnce('published_since');
    api.versions.mockResolvedValueOnce([version]);
    expect(await facade.validate('v1')).toBe('published_since');
    expect(facade.versions()).toEqual([version]);

    api.validate.mockRejectedValueOnce(new HttpErrorResponse({ status: 0 }));
    expect(await facade.validate('v2')).toBe('failed');
  });

  it("reads the pages' overview and the open page's versions again when another operator wrote or validated one", async () => {
    await facade.open('mentions', 'fr');
    const row = { page: 'mentions', language: 'fr' } as never;
    const version = { id: 'v2' } as never;
    api.overview.mockResolvedValueOnce([row]);
    api.versions.mockResolvedValueOnce([version]);

    await facade.rereadTexts();

    expect(api.versions).toHaveBeenLastCalledWith('mentions', 'fr');
    expect(facade.overview()).toEqual([row]);
    expect(facade.versions()).toEqual([version]);
  });

  it("reads the platform's country again and leaves the identity and its versions as read", async () => {
    await facade.load();
    api.identity.mockResolvedValueOnce({
      values: { 'publisher.name': 'twes SARL' },
      versions: { 'publisher.name': 3 },
      country: 'TN',
    });

    await facade.rereadCountry();

    expect(facade.country()).toBe('TN');
    expect(facade.identity()).toEqual({ 'publisher.name': 'twes' });
  });

  it('changes nothing when the operator does not give the proof', async () => {
    stepUp.request.mockReset().mockResolvedValue(false);
    await facade.load();
    api.identity.mockClear();
    api.saveIdentity.mockRejectedValue(proofWanted);

    expect(await facade.saveIdentity({ 'publisher.name': 'Autre' })).toBe('failed');

    expect(api.saveIdentity).toHaveBeenCalledTimes(1);
    expect(api.identity).not.toHaveBeenCalled();
    // The operator's own choice, which no line calls a failure.
    expect(facade.saveFailed()).toBe(false);
    expect(facade.failed()).toBe(false);
  });

  it('says a save that did not reach the API apart from pages that could not be read', async () => {
    await facade.open('mentions', 'fr');
    api.write.mockRejectedValueOnce(new HttpErrorResponse({ status: 0 }));

    expect(await facade.write('## Éditeur')).toBe(false);

    expect(facade.saveFailed()).toBe(true);
    expect(facade.failed()).toBe(false);

    api.overview.mockRejectedValueOnce(
      new HttpErrorResponse({ status: 403, error: { error: 'quota_spent' } }),
    );
    await facade.load();

    expect(facade.failed()).toBe(true);
    expect(facade.failure()).toEqual({ unknown: 'quota_spent' });
    expect(facade.saveFailed()).toBe(false);
  });

  it('keeps why a version was refused in place of « not confirmed », until the text is typed again', async () => {
    await facade.open('mentions', 'fr');
    const empty = { field: 'body', reason: 'value_required', params: {} };
    api.write.mockRejectedValueOnce(refusedFor(unprocessable, new LegalTextRefused([empty])));

    expect(await facade.write('  ')).toBe(false);

    expect(facade.bodyRefusal()).toEqual(empty);
    expect(facade.saveFailed()).toBe(false);
    facade.forgetBodyRefusal();
    expect(facade.bodyRefusal()).toBeNull();
  });

  it('says nothing of the text left once another one is open, nor when an older one is taken back', async () => {
    const empty = { field: 'body', reason: 'value_required', params: {} };
    await facade.open('mentions', 'fr');
    api.write.mockRejectedValue(refusedFor(unprocessable, new LegalTextRefused([empty])));

    await facade.write('  ');
    await facade.open('privacy', 'fr');
    expect(facade.bodyRefusal()).toBeNull();
    expect(facade.saveFailed()).toBe(false);

    await facade.write('  ');
    facade.forgetBodyRefusal();
    expect(facade.bodyRefusal()).toBeNull();
    expect(facade.saveFailed()).toBe(false);
  });

  it('saves the facts changed with the versions read, and after one saved since shows what is saved', async () => {
    await facade.load();
    api.saveIdentity.mockResolvedValueOnce('saved_since');
    api.identity.mockResolvedValueOnce({
      values: { 'publisher.name': 'twes SARL' },
      versions: { 'publisher.name': 3 },
      country: 'TN',
    });

    expect(await facade.saveIdentity({ 'publisher.name': 'Autre' })).toBe('saved_since');

    expect(api.saveIdentity).toHaveBeenCalledWith([
      { placeholder: 'publisher.name', value: 'Autre', version: 2 },
    ]);
    expect(facade.identity()).toEqual({ 'publisher.name': 'twes SARL' });
    // The platform's country is read with it, which the identity's phones start on.
    expect(facade.country()).toBe('TN');

    api.saveIdentity.mockResolvedValueOnce('saved');
    expect(await facade.saveIdentity({ 'publisher.name': 'Autre' })).toBe('saved');
    expect(api.saveIdentity).toHaveBeenLastCalledWith([
      { placeholder: 'publisher.name', value: 'Autre', version: 3 },
    ]);
  });

  it('keeps nothing when the API refuses a field, saying which, until a save is kept', async () => {
    await facade.load();
    const refusal = { field: 'publisher.name', reason: 'invalid_text', params: { max: 200 } };
    api.saveIdentity.mockRejectedValueOnce(new LegalIdentityRefused([refusal]));

    expect(await facade.saveIdentity({ 'publisher.name': 'x'.repeat(201) })).toBe('refused');
    expect(facade.identityRefusals()).toEqual([refusal]);
    expect(facade.identity()).toEqual({ 'publisher.name': 'twes' });
    expect(facade.failed()).toBe(false);

    api.saveIdentity.mockResolvedValueOnce('saved');
    expect(await facade.saveIdentity({ 'publisher.name': 'Autre' })).toBe('saved');
    expect(facade.identityRefusals()).toEqual([]);
  });
});
