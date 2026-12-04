// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { StepUp } from '../shared/step-up/step-up';
import { CompanyApi, CompanyRefused } from './company-api';
import { CompanyProfileFacade } from './company-profile-facade';
import type { CompanyProfile, CompanyProfileChanges } from './company-types';

const changes: CompanyProfileChanges = {
  legalName: 'Demo SARL',
  legalForm: null,
  identifiers: { matricule_fiscal: '1234567A/B/M/000' },
  addressLine1: null,
  addressLine2: null,
  postalCode: null,
  city: null,
  email: null,
  phone: null,
  website: null,
  iban: null,
  bic: null,
  vatRegime: 'standard',
  vatOnDebits: false,
  stampOnDeclaration: false,
  stampAuthorization: null,
  invoiceFooterText: null,
  latePenaltyText: null,
};
const saved: CompanyProfile = {
  ...changes,
  offersVatOnDebits: false,
  offersStampOnDeclaration: false,
  contactsToCheck: [],
  name: 'Demo',
  countryCode: 'TN',
  writable: true,
  logoVersion: null,
  version: 1,
  identifierFields: [],
  vatRegimes: [{ code: 'standard', label: 'Régime normal' }],
};

// The proof dialog is answered by the test; `retrying` itself is StepUp's own.
const stepUp = Object.assign(Object.create(StepUp.prototype) as StepUp, {
  request: vi.fn<(intro?: string) => Promise<boolean>>(),
});

describe('CompanyProfileFacade', () => {
  const api = {
    profile: vi.fn(),
    reviseProfile: vi.fn(),
    uploadLogo: vi.fn(),
    removeLogo: vi.fn(),
    logoFile: vi.fn(),
  };
  let facade: CompanyProfileFacade;

  beforeEach(() => {
    Object.values(api).forEach((fn) => fn.mockReset());
    TestBed.configureTestingModule({
      providers: [
        { provide: CompanyApi, useValue: api },
        { provide: StepUp, useValue: stepUp },
      ],
    });
    facade = TestBed.inject(CompanyProfileFacade);
  });

  it('reads the profile of the company it was given', async () => {
    api.profile.mockResolvedValue(saved);

    await facade.load('c1');

    expect(api.profile).toHaveBeenCalledWith('c1');
    expect(facade.profile()).toEqual(saved);
    expect(facade.error()).toBeNull();
  });

  it('shows what the API kept after a revision', async () => {
    api.reviseProfile.mockResolvedValue(saved);

    expect(await facade.save('c1', changes, 1)).toBe(true);

    expect(api.reviseProfile).toHaveBeenCalledWith('c1', changes, 1);
    expect(facade.profile()).toEqual(saved);
  });

  it('names what the API refused and keeps the profile it had', async () => {
    api.profile.mockResolvedValue(saved);
    await facade.load('c1');
    api.reviseProfile.mockRejectedValue(new CompanyRefused('invalid'));

    expect(await facade.save('c1', changes, 1)).toBe(false);

    expect(facade.error()).toBe('invalid');
    expect(facade.profile()).toEqual(saved);
  });

  it('keeps the fields a save was refused on until the next save', async () => {
    const email = { field: 'email', reason: 'invalid_email', params: {} };
    api.reviseProfile.mockRejectedValueOnce(new CompanyRefused('invalid', [email]));
    expect(await facade.save('c1', changes, 1)).toBe(false);
    expect(facade.refusals()).toEqual([email]);

    api.reviseProfile.mockResolvedValueOnce(saved);
    await facade.save('c1', changes, 1);
    expect(facade.refusals()).toEqual([]);
  });

  it('names the new logo on the profile it holds, and none once it is removed', async () => {
    api.profile.mockResolvedValue(saved);
    await facade.load('c1');
    api.uploadLogo.mockResolvedValue('v2');
    api.removeLogo.mockResolvedValue(undefined);

    expect(await facade.uploadLogo('c1', new File(['x'], 'logo.png'))).toBe(true);
    expect(facade.profile()?.logoVersion).toBe('v2');

    expect(await facade.removeLogo('c1')).toBe(true);
    expect(facade.profile()?.logoVersion).toBeNull();
  });

  it('reads the logo shown before a removal, and nothing when there is none or it cannot be read', async () => {
    api.profile.mockResolvedValue(saved);
    await facade.load('c1');
    expect(await facade.currentLogo('c1')).toBeNull();
    expect(api.logoFile).not.toHaveBeenCalled();

    api.profile.mockResolvedValue({ ...saved, logoVersion: 'v1' });
    await facade.load('c1');
    const shown = new File(['x'], 'logo.png', { type: 'image/png' });
    api.logoFile.mockResolvedValueOnce(shown);
    expect(await facade.currentLogo('c1')).toBe(shown);
    expect(api.logoFile).toHaveBeenCalledWith('c1', 'v1');

    api.logoFile.mockRejectedValueOnce(new CompanyRefused('network'));
    expect(await facade.currentLogo('c1')).toBeNull();
  });

  it('keeps the logo it had when the picture is refused, and says why', async () => {
    api.profile.mockResolvedValue({ ...saved, logoVersion: 'v1' });
    await facade.load('c1');
    api.uploadLogo.mockRejectedValue(new CompanyRefused('logo_refused'));

    expect(await facade.uploadLogo('c1', new File(['x'], 'logo.png'))).toBe(false);

    expect(facade.error()).toBe('logo_refused');
    expect(facade.profile()?.logoVersion).toBe('v1');
  });

  it('keeps what the API refused of a picture for the zone to say, and lets it go once one is kept', async () => {
    api.profile.mockResolvedValue({ ...saved, logoVersion: 'v1' });
    await facade.load('c1');
    const refusal = { field: 'file', reason: 'file_empty', params: {} };
    api.uploadLogo.mockRejectedValueOnce(new CompanyRefused('logo_refused', [refusal]));

    expect(await facade.uploadLogo('c1', new File([''], 'logo.png'))).toBe(false);
    expect([facade.logoRefusal(), facade.error()]).toEqual([refusal, null]);

    api.uploadLogo.mockResolvedValue('v2');
    expect(await facade.uploadLogo('c1', new File(['x'], 'logo.png'))).toBe(true);
    expect(facade.logoRefusal()).toBeNull();
  });

  // docs/SPEC.md § 7, the step-up list: new bank details wait for the person to prove who they are again.
  it('asks for the proof the API wants, then saves the profile', async () => {
    stepUp.request.mockReset().mockResolvedValue(true);
    api.reviseProfile
      .mockRejectedValueOnce(new CompanyRefused('step_up_required'))
      .mockResolvedValueOnce(saved);

    expect(await facade.save('c1', changes, 1)).toBe(true);
    expect(stepUp.request).toHaveBeenCalledWith('step_up.intro_sensitive');
    expect(facade.profile()).toEqual(saved);
  });

  it('keeps the profile and says why when the person does not give the proof', async () => {
    stepUp.request.mockReset().mockResolvedValue(false);
    api.reviseProfile.mockRejectedValue(new CompanyRefused('step_up_required'));

    expect(await facade.save('c1', changes, 1)).toBe(false);
    expect(facade.error()).toBe('step_up_required');
  });
});
