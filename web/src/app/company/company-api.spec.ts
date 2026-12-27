// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { CompanyApi, CompanyRefused, companyLogoUrl } from './company-api';
import type { CompanyProfileChanges } from './company-types';
import { saidAlready } from '../shared/errors/said-already';
import { TextsParts } from '../shared/i18n/texts-part';
import { refusalBody } from '../shared/testing/refusal-body';

const changes: CompanyProfileChanges = {
  name: 'Demo',
  legalName: 'Demo SARL',
  legalForm: null,
  identifiers: { matricule_fiscal: '1234567' },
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

describe('CompanyApi, the profile', () => {
  let api: CompanyApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        // A refused save opens the texts its reasons are said in; their fetch is the texts part's own concern.
        { provide: TextsParts, useValue: { open: vi.fn(async () => undefined) } },
      ],
    });
    api = TestBed.inject(CompanyApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('reads a profile whose absent values the API left out', async () => {
    const reading = api.profile('c1');
    http.expectOne({ method: 'GET', url: '/api/companies/c1/profile' }).flush({
      name: 'Demo',
      countryCode: 'TN',
      writable: true,
      identifiers: {},
      vatRegime: 'standard',
      identifierFields: [
        { key: 'matricule_fiscal', label: 'Matricule fiscal', pattern: '^x$', required: true },
      ],
      vatRegimes: [{ code: 'standard', label: 'Régime normal' }],
    });

    const profile = await reading;
    expect(profile.legalName).toBeNull();
    expect(profile.iban).toBeNull();
    expect(profile.identifiers).toEqual({});
    expect(profile.identifierFields[0]?.required).toBe(true);
    expect(profile.vatRegimes).toEqual([{ code: 'standard', label: 'Régime normal' }]);
    expect([profile.vatOnDebits, profile.offersVatOnDebits]).toEqual([false, false]);
    expect([
      profile.stampOnDeclaration,
      profile.stampAuthorization,
      profile.offersStampOnDeclaration,
    ]).toEqual([false, null, false]);
    expect(profile.contactsToCheck).toEqual([]);
  });

  // The developer's ruling of 2026-10-29: a phone the platform keeps outside its country's ranges is said « À vérifier »
  // wherever a mark has a place, in words of its own, since today's rules do not refuse it.
  it('keeps the contacts to check the screens know, a phone kept outside the ranges among them', async () => {
    const reading = api.profile('c1');
    http.expectOne({ method: 'GET', url: '/api/companies/c1/profile' }).flush({
      name: 'Demo',
      countryCode: 'TN',
      writable: true,
      identifiers: {},
      vatRegime: 'standard',
      identifierFields: [],
      vatRegimes: [],
      contactsToCheck: ['identifiers', 'email', 'phone_outside_ranges', 'fax'],
    });

    expect((await reading).contactsToCheck).toEqual([
      'email',
      'phone_outside_ranges',
      'identifiers',
    ]);
  });

  it('names a value the preset refused as invalid, not as a member error', async () => {
    const revising = api.reviseProfile('c1', changes, 4);
    const request = http.expectOne({ method: 'PUT', url: '/api/companies/c1/profile' });
    expect(request.request.body).toEqual({ ...changes, version: 4 });
    request.flush(
      { detail: 'identifiers.matricule_fiscal: shape' },
      { status: 422, statusText: 'Unprocessable' },
    );

    await expect(revising).rejects.toEqual(new CompanyRefused('invalid'));
  });

  it('names a revision of a version saved since as changed, and keeps the status of another conflict', async () => {
    const changed = api.reviseProfile('c1', changes, 1);
    http
      .expectOne({ method: 'PUT', url: '/api/companies/c1/profile' })
      .flush(
        { type: '/problems/record-changed', status: 409 },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(changed).rejects.toEqual(new CompanyRefused('record_changed'));

    const other = api.reviseProfile('c1', changes, 1);
    http
      .expectOne({ method: 'PUT', url: '/api/companies/c1/profile' })
      .flush(null, { status: 409, statusText: 'Conflict' });
    await expect(other).rejects.toEqual(new CompanyRefused({ unknown: '409' }));
  });

  it('names each field a revision was refused on, a registration number on its own field', async () => {
    const revising = api.reviseProfile('c1', changes, 1);
    http.expectOne({ method: 'PUT', url: '/api/companies/c1/profile' }).flush(
      {
        violations: [
          {
            propertyPath: 'identifiers.matricule_fiscal',
            message: 'x',
            payload: { reason: 'identifier_shape', params: { identifier: 'matricule_fiscal' } },
          },
          { propertyPath: 'email', message: 'x', payload: { reason: 'invalid_email' } },
        ],
      },
      { status: 422, statusText: 'Unprocessable Content' },
    );

    await expect(revising).rejects.toMatchObject({
      code: 'invalid',
      refusals: [
        {
          field: 'identifier__matricule_fiscal',
          reason: 'identifier_shape',
          params: { identifier: 'matricule_fiscal' },
        },
        { field: 'email', reason: 'invalid_email', params: {} },
      ],
    });
  });
});

describe('CompanyApi, the members', () => {
  let api: CompanyApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        // A refused save opens the texts its reasons are said in; their fetch is the texts part's own concern.
        { provide: TextsParts, useValue: { open: vi.fn(async () => undefined) } },
      ],
    });
    api = TestBed.inject(CompanyApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it.each([
    ['role', 'unknown_choice', 'unknown_role'],
    ['email', 'invalid_email', 'invalid_email'],
    ['email', 'too_long', 'invalid_email'],
    ['somewhere', 'invalid_value', 'invalid'],
  ])('says what a refused invitation was refused on: %s, %s', async (field, reason, code) => {
    // One word for every 422 told somebody choosing a role deleted since that no account holds the address.
    const inviting = api.addMember('c1', 'joiner@example.test', 'Barista');
    http
      .expectOne({ method: 'POST', url: '/api/companies/c1/members' })
      .flush(
        { violations: [{ propertyPath: field, message: 'x', payload: { reason } }] },
        { status: 422, statusText: 'Unprocessable Content' },
      );

    await expect(inviting).rejects.toMatchObject({ code });
  });

  it('reads whether an invitation’s mail went out, a member’s row never failed', async () => {
    const reading = api.members('c1');
    http.expectOne({ method: 'GET', url: '/api/companies/c1/members' }).flush([
      { userId: 'u2', email: 'a@example.test', role: 'admin', status: 'joined' },
      {
        email: 'b@example.test',
        role: 'member',
        status: 'invited',
        invitationId: 'i1',
        mailFailed: true,
      },
    ]);

    expect((await reading).map((row) => row.mailFailed)).toEqual([false, true]);
  });

  it('changes a member’s role by its own address, answering their row', async () => {
    const changing = api.changeMemberRole('c1', 'u2', 'admin');
    const request = http.expectOne({ method: 'PUT', url: '/api/companies/c1/members/u2/role' });
    expect(request.request.body).toEqual({ role: 'admin' });
    request.flush({ userId: 'u2', email: 'a@example.test', role: 'admin', status: 'joined' });

    expect((await changing).role).toBe('admin');
  });

  it('names a removal the actor role does not reach as forbidden, not as invalid', async () => {
    const removing = api.removeMember('c1', 'u2');
    http
      .expectOne({ method: 'DELETE', url: '/api/companies/c1/members/u2' })
      .flush(
        { detail: 'Your role in this company does not remove an owner.' },
        { status: 403, statusText: 'Forbidden' },
      );

    await expect(removing).rejects.toEqual(new CompanyRefused('forbidden'));
  });

  it('tells the last owner from a member already there by its reason, never by a word of the detail', async () => {
    const last = api.removeMember('c1', 'u2');
    http.expectOne({ method: 'DELETE', url: '/api/companies/c1/members/u2' }).flush(
      {
        detail: 'member: A company keeps at least one owner.',
        violations: [{ propertyPath: 'member', message: 'x', payload: { reason: 'last_owner' } }],
      },
      { status: 409, statusText: 'Conflict' },
    );
    // The reason travels with the code, as every refusal a 409 names does; the members' screen says the code.
    await expect(last).rejects.toEqual(
      new CompanyRefused('last_owner', [{ field: 'member', reason: 'last_owner', params: {} }]),
    );

    const own = api.removeMember('c1', 'u2');
    http.expectOne({ method: 'DELETE', url: '/api/companies/c1/members/u2' }).flush(
      {
        detail: 'member: Nobody removes themselves from a company.',
        violations: [
          { propertyPath: 'member', message: 'x', payload: { reason: 'own_membership' } },
        ],
      },
      { status: 409, statusText: 'Conflict' },
    );
    await expect(own).rejects.toEqual(
      new CompanyRefused('own_membership', [
        { field: 'member', reason: 'own_membership', params: {} },
      ]),
    );

    const already = api.removeMember('c1', 'u2');
    http
      .expectOne({ method: 'DELETE', url: '/api/companies/c1/members/u2' })
      .flush(
        { detail: 'This owner is already a member.' },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(already).rejects.toEqual(new CompanyRefused('already_member'));
  });

  it("keeps the demo's answer under its refusal of an invitation, which the screen leaves to the toast", async () => {
    const adding = api.addMember('c1', 'someone@example.test', 'staff');
    http
      .expectOne({ method: 'POST', url: '/api/companies/c1/members' })
      .flush({ error: 'demo_refused' }, { status: 403, statusText: 'Forbidden' });

    await expect(adding).rejects.toSatisfy(
      (error) => error instanceof CompanyRefused && saidAlready(error),
    );
  });

  // docs/SPEC.md § 7, the step-up list: the refusal names its reason, for the screen to ask for the proof.
  it('tells a member change and new bank details that wait for the step-up proof, by its reason', async () => {
    const removing = api.removeMember('c1', 'u2');
    http
      .expectOne({ method: 'DELETE', url: '/api/companies/c1/members/u2' })
      .flush(refusalBody('', 'step_up_required'), { status: 403, statusText: 'Forbidden' });
    await expect(removing).rejects.toEqual(new CompanyRefused('step_up_required'));

    const saving = api.reviseProfile('c1', {} as never, 1);
    http
      .expectOne({ method: 'PUT', url: '/api/companies/c1/profile' })
      .flush(refusalBody('', 'step_up_required'), { status: 403, statusText: 'Forbidden' });
    await expect(saving).rejects.toEqual(new CompanyRefused('step_up_required'));
  });
});

// docs/SPEC.md § 7, 2026-09-25 09:03: « Entreprise à l’ouverture », the company every sign-in opens.
describe('CompanyApi, the company a sign-in opens', () => {
  let api: CompanyApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        // A refused save opens the texts its reasons are said in; their fetch is the texts part's own concern.
        { provide: TextsParts, useValue: { open: vi.fn(async () => undefined) } },
      ],
    });
    api = TestBed.inject(CompanyApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('says which company is pinned', async () => {
    const reading = api.companies();
    http.expectOne({ method: 'GET', url: '/api/me/companies' }).flush([
      { companyId: 'c1', name: 'Acme', status: 'active', role: 'owner', pinned: true },
      { companyId: 'c2', name: 'Globex', status: 'active', role: 'member' },
    ]);
    expect((await reading).map((company) => [company.id, company.pinned])).toEqual([
      ['c1', true],
      ['c2', false],
    ]);
  });

  it('says until when support may read a company, and nothing for a membership', async () => {
    const reading = api.companies();
    http.expectOne({ method: 'GET', url: '/api/me/companies' }).flush([
      { companyId: 'c1', name: 'Acme', status: 'active', role: 'owner' },
      {
        companyId: 'c2',
        name: 'Atlas',
        status: 'active',
        role: 'support',
        supportAccessUntil: '2026-10-27T10:00:00+01:00',
        supportAccessReason: 'La facture du 3 mars',
        access: 'full',
      },
    ]);
    expect(
      (await reading).map((company) => [
        company.id,
        company.supportAccessUntil,
        company.supportAccessReason,
      ]),
    ).toEqual([
      ['c1', null, null],
      ['c2', '2026-10-27T10:00:00+01:00', 'La facture du 3 mars'],
    ]);
  });

  it('pins a company, or none for the one last worked in', async () => {
    const pinning = api.pinAtSignIn('c2');
    const request = http.expectOne({ method: 'PUT', url: '/api/me/company-at-sign-in' });
    expect(request.request.body).toEqual({ companyId: 'c2' });
    request.flush({ companyId: 'c2' });
    await pinning;

    const unpinning = api.pinAtSignIn(null);
    const unpin = http.expectOne({ method: 'PUT', url: '/api/me/company-at-sign-in' });
    expect(unpin.request.body).toEqual({ companyId: null });
    unpin.flush({ companyId: null });
    await unpinning;
  });

  it('leaves the company the session works in, by deleting it from the session', async () => {
    const leaving = api.leave();
    http
      .expectOne({ method: 'DELETE', url: '/api/me/company' })
      .flush(null, { status: 204, statusText: 'No Content' });
    await leaving;
  });
});

describe('CompanyApi, the logo', () => {
  let api: CompanyApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        // A refused save opens the texts its reasons are said in; their fetch is the texts part's own concern.
        { provide: TextsParts, useValue: { open: vi.fn(async () => undefined) } },
      ],
    });
    api = TestBed.inject(CompanyApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('sends the picture as a multipart part named file and answers the new version', async () => {
    const file = new File(['png'], 'logo.png', { type: 'image/png' });
    const sending = api.uploadLogo('c1', file);
    const request = http.expectOne({ method: 'POST', url: '/api/companies/c1/logo' });
    expect((request.request.body as FormData).get('file')).toBeInstanceOf(File);
    request.flush({ logoVersion: 'v2' }, { status: 201, statusText: 'Created' });

    expect(await sending).toBe('v2');
  });

  it('hands over what the API refused of a picture, with the limit it met', async () => {
    const sending = api.uploadLogo('c1', new File(['x'], 'logo.jpg'));
    http.expectOne({ method: 'POST', url: '/api/companies/c1/logo' }).flush(
      {
        violations: [
          {
            propertyPath: 'file',
            message: 'A logo is at most 4000 pixels on a side.',
            payload: { reason: 'picture_too_wide', params: { pixels: 4000 } },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable Content' },
    );
    await expect(sending).rejects.toEqual(
      new CompanyRefused('logo_refused', [
        { field: 'file', reason: 'picture_too_wide', params: { pixels: 4000 } },
      ]),
    );
  });

  it("says a picture the API does not keep is refused, from its 422 or the proxy's 413", async () => {
    for (const status of [422, 413]) {
      const sending = api.uploadLogo('c1', new File(['x'], 'logo.png'));
      http
        .expectOne({ method: 'POST', url: '/api/companies/c1/logo' })
        .flush('', { status, statusText: 'Refused' });
      await expect(sending).rejects.toEqual(new CompanyRefused('logo_refused'));
    }
  });

  it('keeps the usual codes for the other failures', async () => {
    const missing = api.removeLogo('c1');
    http
      .expectOne({ method: 'DELETE', url: '/api/companies/c1/logo' })
      .flush('', { status: 404, statusText: 'Not Found' });
    await expect(missing).rejects.toEqual(new CompanyRefused('not_found'));

    const down = api.removeLogo('c1');
    http
      .expectOne({ method: 'DELETE', url: '/api/companies/c1/logo' })
      .error(new ProgressEvent('error'));
    await expect(down).rejects.toEqual(new CompanyRefused('network'));
  });

  it('names the logo taken off, and none when the company had none', async () => {
    const removing = api.removeLogo('c1');
    http
      .expectOne({ method: 'DELETE', url: '/api/companies/c1/logo' })
      .flush({ id: 'a1', name: 'logo.png' });
    expect(await removing).toEqual({ id: 'a1', name: 'logo.png' });

    const nothing = api.removeLogo('c1');
    http
      .expectOne({ method: 'DELETE', url: '/api/companies/c1/logo' })
      .flush(null, { status: 204, statusText: 'No Content' });
    expect(await nothing).toBeNull();
  });

  it('puts a logo taken off back through its own address, answering its version', async () => {
    const putting = api.restoreLogo('c1', 'a 1');
    http
      .expectOne({ method: 'POST', url: '/api/companies/c1/logo/a%201/restore' })
      .flush({ logoVersion: 'v3' });
    expect(await putting).toBe('v3');

    const gone = api.restoreLogo('c1', 'a1');
    http
      .expectOne({ method: 'POST', url: '/api/companies/c1/logo/a1/restore' })
      .flush('', { status: 404, statusText: 'Not Found' });
    await expect(gone).rejects.toEqual(new CompanyRefused('not_found'));
  });

  it('names the logo by its version, so a changed one is a new address', () => {
    expect(companyLogoUrl('c 1', 'v/2')).toBe('/api/companies/c%201/logo?v=v%2F2');
  });

  it('reads the version the profile names, and none when the company has no logo', async () => {
    const reading = api.profile('c1');
    http
      .expectOne({ method: 'GET', url: '/api/companies/c1/profile' })
      .flush({ name: 'Demo', countryCode: 'TN', logoVersion: 'v1' });
    expect((await reading).logoVersion).toBe('v1');

    const without = api.profile('c1');
    http
      .expectOne({ method: 'GET', url: '/api/companies/c1/profile' })
      .flush({ name: 'Demo', countryCode: 'TN' });
    expect((await without).logoVersion).toBeNull();
  });
});
