// SPDX-License-Identifier: AGPL-3.0-or-later

import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { CompanyClosingActions } from './closing/company-closing-actions';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { Session } from '../shared/session/session';
import { ThemeFacade } from '../shared/theme/theme-facade';
import { CompanyProfileFacade } from './company-profile-facade';
import { CompanyProfilePage } from './company-profile-page';
import type { CompanyError, CompanyProfile } from './company-types';
import {
  failureToasts,
  provideQuietFeedback,
  type RecordedFeedback,
  successToasts,
} from '../shared/testing/feedback';
import { Feedback } from '../shared/feedback/feedback';
import { TextsParts } from '../shared/i18n/texts-part';
import { ChangeReach } from '../shared/change-reach/change-reach';
import { ChangeReachApi } from '../shared/change-reach/change-reach-api';
import type { FormValues } from '../shared/form/form-types';
import { announcePlatformSettingMoved, announceSaved } from '../shared/testing/live';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      company: { profile: { title: 'Profil', saved: 'Enregistré' } },
      import: {
        rejections: {
          invalid_email: 'E-mail refusé.',
          picture_too_wide:
            'Cette image dépasse {{pixels}} pixels de côté\u00a0: réduisez-la, puis recommencez.',
          identifier_shape: 'Ce numéro d’immatriculation n’a pas la forme attendue.',
        },
      },
    });
  }
}

const profile: CompanyProfile = {
  name: 'Demo',
  countryCode: 'TN',
  writable: true,
  logoVersion: null,
  version: 1,
  legalName: null,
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
  offersVatOnDebits: false,
  stampOnDeclaration: false,
  stampAuthorization: null,
  offersStampOnDeclaration: false,
  contactsToCheck: [],
  invoiceFooterText: null,
  latePenaltyText: null,
  identifierFields: [
    {
      key: 'matricule_fiscal',
      label: 'Matricule fiscal',
      pattern: '^[0-9]{7}[A-Z]/[A-Z]/[A-Z]/[0-9]{3}$',
      required: true,
    },
  ],
  vatRegimes: [{ code: 'standard', label: 'Régime normal' }],
};

describe('CompanyProfilePage', () => {
  const profileSignal = signal<CompanyProfile | null>(profile);
  const error = signal<CompanyError | null>(null);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const logoRefusal = signal<FieldRefusal | null>(null);
  const readFailed = signal(false);
  const facade = {
    profile: profileSignal.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: readFailed.asReadonly(),
    refusals: refusals.asReadonly(),
    logoRefusal: logoRefusal.asReadonly(),
    load: vi.fn(),
    forgetLogoRefusal: vi.fn(),
    refresh: vi.fn(async () => undefined),
    save: vi.fn(),
    clearError: vi.fn(),
    uploadLogo: vi.fn(),
    removeLogo: vi.fn(),
    restoreLogo: vi.fn(),
  };
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Demo' } }),
    hasPermission: vi.fn(),
  };
  let fixture: ComponentFixture<CompanyProfilePage>;
  const asking = signal(false);
  const reach = { confirmed: vi.fn(), asking: asking.asReadonly() };
  const reachApi = { ofVatRegime: vi.fn() };

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    // The removal's toast waits for its texts to open, a promise whenStable does not wait for.
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }

  async function open(): Promise<void> {
    TestBed.configureTestingModule({
      imports: [CompanyProfilePage],
      providers: [
        ...provideQuietFeedback(),
        // The closing section at the foot has its own spec.
        { provide: CompanyClosingActions, useValue: { close: vi.fn() } },
        // The record bar hides what is coming when « Montrer ce qui arrive » is off.
        { provide: ThemeFacade, useValue: { showComing: signal(true) } },
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: CompanyProfileFacade, useValue: facade },
        { provide: ChangeReach, useValue: reach },
        { provide: ChangeReachApi, useValue: reachApi },
        { provide: TextsParts, useValue: { open: async () => undefined } },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
      ],
    });
    fixture = TestBed.createComponent(CompanyProfilePage);
    await settle();
  }

  beforeEach(() => {
    readFailed.set(false);
    asking.set(false);
    profileSignal.set(profile);
    error.set(null);
    refusals.set([]);
    facade.load.mockReset().mockResolvedValue(undefined);
    facade.forgetLogoRefusal.mockClear();
    facade.save.mockReset().mockResolvedValue(true);
    reach.confirmed.mockReset().mockResolvedValue(true);
    reachApi.ofVatRegime.mockReset().mockResolvedValue({ uses: [], lacking: [] });
    facade.clearError.mockReset();
    facade.uploadLogo.mockReset().mockResolvedValue(true);
    facade.removeLogo.mockReset().mockResolvedValue({ id: 'a1', name: 'logo.png' });
    facade.restoreLogo.mockReset().mockResolvedValue(true);
    auth.hasPermission.mockReset().mockReturnValue(true);
  });

  it("loads the working company's profile and asks for its preset's identifiers", async () => {
    await open();

    expect(facade.load).toHaveBeenCalledWith('c1');
    expect(auth.hasPermission).toHaveBeenCalledWith('company.settings');
    expect((q('field-identifier__matricule_fiscal') as HTMLInputElement).value).toBe(
      '1234567A/B/M/000',
    );
  });

  it('says « À vérifier » with each contact field today’s rules refuse, kept from before them, and nothing once none is', async () => {
    profileSignal.set({ ...profile, contactsToCheck: ['email', 'phone'] });
    await open();

    const reasons = [...(q('profile-check-reasons')?.querySelectorAll('[data-reason]') ?? [])];
    expect(reasons.map((reason) => reason.getAttribute('data-reason'))).toEqual(['email', 'phone']);
    expect(reasons.map((reason) => reason.textContent?.trim())).toEqual([
      'check.reasons.kept_email',
      'check.reasons.kept_phone',
    ]);

    profileSignal.set({ ...profile, contactsToCheck: [] });
    await settle();
    expect(q('profile-check')).toBeNull();
  });

  it('says « À vérifier » for a phone the platform keeps outside its country’s ranges, in words of its own', async () => {
    profileSignal.set({ ...profile, contactsToCheck: ['phone_outside_ranges'] });
    await open();

    const reasons = [...(q('profile-check-reasons')?.querySelectorAll('[data-reason]') ?? [])];
    expect(reasons.map((reason) => reason.textContent?.trim())).toEqual([
      'check.reasons.kept_phone_outside_ranges',
    ]);
  });

  it('says « À vérifier » for a registration number kept with a letter its preset only marks', async () => {
    profileSignal.set({ ...profile, contactsToCheck: ['identifiers'] });
    await open();

    const reasons = [...(q('profile-check-reasons')?.querySelectorAll('[data-reason]') ?? [])];
    expect(reasons.map((reason) => reason.textContent?.trim())).toEqual([
      'check.reasons.kept_identifiers',
    ]);
  });

  // docs/SPEC.md § 7, 2026-09-26 22:24: each company uploads its logo in Paramètres › Entreprise.
  it('says there is no logo yet, and offers to choose a picture', async () => {
    await open();

    expect(q('profile-logo-none')).not.toBeNull();
    expect(q('profile-logo-image')).toBeNull();
    expect(q('profile-logo-remove')).toBeNull();
  });

  it('names the logo card before it shows the picture, wherever the window wraps it', async () => {
    // The preview box led the card, so on a phone it sat above its own « Logo » heading.
    await open();
    const heading = q('profile-logo-title');
    const preview = q('profile-logo-none');
    expect(heading).not.toBeNull();
    expect(
      heading!.compareDocumentPosition(preview!) & Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy();
  });

  it('shows the logo by the version the profile names, and offers to remove it', async () => {
    profileSignal.set({ ...profile, logoVersion: 'v1' });
    await open();

    expect(q('profile-logo-image')?.getAttribute('src')).toBe('/api/companies/c1/logo?v=v1');
    expect(q('profile-logo-none')).toBeNull();
    expect(q('profile-logo-remove')).not.toBeNull();
  });

  it('sends the chosen picture and says it was kept', async () => {
    await open();
    const input = q('profile-logo-input') as HTMLInputElement;
    const file = new File(['x'], 'logo.png', { type: 'image/png' });
    Object.defineProperty(input, 'files', { value: [file], configurable: true });
    input.dispatchEvent(new Event('change'));
    await settle();

    expect(facade.uploadLogo).toHaveBeenCalledWith('c1', file);
    expect(successToasts()).toContain('company.profile.logo.saved');
  });

  it('says what the API refused of a picture where the logo is chosen, with the limit it met', async () => {
    logoRefusal.set({ field: 'file', reason: 'picture_too_wide', params: { pixels: 4000 } });
    await open();

    expect(q('file-drop-refused')?.textContent?.trim()).toBe(
      'Cette image dépasse 4000 pixels de côté\u00a0: réduisez-la, puis recommencez.',
    );
    logoRefusal.set(null);
  });

  it('says nothing was kept when the picture is refused', async () => {
    facade.uploadLogo.mockResolvedValue(false);
    await open();
    const input = q('profile-logo-input') as HTMLInputElement;
    Object.defineProperty(input, 'files', {
      value: [new File(['x'], 'logo.png')],
      configurable: true,
    });
    input.dispatchEvent(new Event('change'));
    await settle();

    expect(successToasts()).not.toContain('company.profile.logo.saved');
  });

  it('removes the logo asking nothing, said as a file taken off, and « Annuler » puts that very logo back', async () => {
    profileSignal.set({ ...profile, logoVersion: 'v1' });
    await open();
    q('profile-logo-remove')!.click();
    await settle();

    expect(facade.removeLogo).toHaveBeenCalledWith('c1');
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    const removed = said.find((toast) => toast.key === 'records.file_removed');
    expect(removed?.params?.['name']).toBe('logo.png');
    expect(removed?.action?.key).toBe('records.undo');

    removed!.action!.run();
    await settle();
    expect(facade.restoreLogo).toHaveBeenCalledWith('c1', 'a1');
    expect(facade.uploadLogo).not.toHaveBeenCalled();
    expect(successToasts()).toContain('company.profile.logo.put_back');
  });

  it('says as a toast that a logo could not be put back once the page is left, which says it no more', async () => {
    profileSignal.set({ ...profile, logoVersion: 'v1' });
    await open();
    q('profile-logo-remove')!.click();
    await settle();
    const removed = (TestBed.inject(Feedback) as RecordedFeedback).said.at(-1);
    fixture.destroy();
    facade.clearError.mockImplementationOnce(() => error.set(null));
    facade.restoreLogo.mockImplementationOnce(async () => {
      error.set('network');
      return false;
    });

    removed!.action!.run();
    await vi.waitFor(() => expect(failureToasts()).toEqual(['company.profile.errors.network']));
    expect(error()).toBeNull();
  });

  it('says a logo already gone as gone, with nothing to put back', async () => {
    facade.removeLogo.mockResolvedValue(null);
    profileSignal.set({ ...profile, logoVersion: 'v1' });
    await open();
    q('profile-logo-remove')!.click();
    await settle();

    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    expect(
      said.find((toast) => toast.key === 'company.profile.logo.removed')?.action,
    ).toBeUndefined();
    expect(said.find((toast) => toast.key === 'records.file_removed')).toBeUndefined();
  });

  it('puts the person on the first field in error when the bar saves a form that cannot be sent', async () => {
    await open();
    const email = q('field-email') as HTMLInputElement;
    email.value = 'not an address';
    email.dispatchEvent(new Event('input'));
    await settle();
    q('record-save')!.click();
    await settle();

    const focused = document.activeElement as HTMLElement;
    expect(focused.getAttribute('data-testid')).toMatch(/^field-/);
    fixture.detectChanges();
    // Its error is shown and is what is said with it.
    expect(focused.classList).toContain('ng-invalid');
    expect(focused.getAttribute('aria-describedby')).toMatch(/mat-mdc-error/);
  });

  it('says each field the API refused on that field, and puts the person on the first', async () => {
    await open();
    facade.save.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([
        { field: 'identifier__matricule_fiscal', reason: 'identifier_shape', params: {} },
        { field: 'email', reason: 'invalid_email', params: {} },
      ]);
      return false;
    });
    const email = q('field-email') as HTMLInputElement;
    // An address the screen takes: what is tested is the API's refusal, said on its field.
    email.value = 'compta@carthage.tn';
    email.dispatchEvent(new Event('input'));
    await settle();
    q('record-save')!.click();
    await settle();

    expect(q('field-error-identifier__matricule_fiscal')?.textContent).toContain(
      'Ce numéro d’immatriculation n’a pas la forme attendue.',
    );
    expect(q('field-error-email')?.textContent).toContain('E-mail refusé.');
    expect(document.activeElement).toBe(q('field-identifier__matricule_fiscal'));
  });

  it('saves what the form holds', async () => {
    await open();
    const legalName = q('field-legalName') as HTMLInputElement;
    legalName.value = 'Demo SARL';
    legalName.dispatchEvent(new Event('input'));
    await settle();
    q('record-save')!.click();
    await settle();

    expect(facade.save).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({
        legalName: 'Demo SARL',
        identifiers: { matricule_fiscal: '1234567A/B/M/000' },
        vatRegime: 'standard',
      }),
      1,
    );
    expect(successToasts()).toContain('company.profile.saved');
    // The regime stays as it was: nothing is counted, nothing asked.
    expect(reach.confirmed).not.toHaveBeenCalled();
  });

  // FC#32: a new VAT regime counts the drafts it reaches before the save, and the person decides.
  it.each([
    [false, 0],
    [true, 1],
  ])('asks before a new VAT regime reaches the drafts (saved: %s)', async (yes, saves) => {
    reach.confirmed.mockImplementation(async (_change: string, read: () => unknown) => {
      await read();
      return yes;
    });
    await open();
    const page = fixture.componentInstance as unknown as {
      save(values: FormValues): Promise<void>;
    };
    await page.save({ vatRegime: 'forfaitaire' });
    await settle();

    expect(reach.confirmed).toHaveBeenCalledWith(
      'vat_regime',
      expect.any(Function),
      expect.any(Function),
    );
    expect(reachApi.ofVatRegime).toHaveBeenCalledWith('c1', 'forfaitaire');
    expect(facade.save).toHaveBeenCalledTimes(saves);
  });

  it('sends the version the question was asked about, so a save made meanwhile is not written over', async () => {
    let answer: (yes: boolean) => void = () => undefined;
    reach.confirmed.mockImplementation(() => new Promise<boolean>((resolve) => (answer = resolve)));
    await open();
    const page = fixture.componentInstance as unknown as {
      save(values: FormValues): Promise<void>;
    };
    const saving = page.save({ vatRegime: 'forfaitaire' });
    facade.load.mockImplementationOnce(async () =>
      profileSignal.set({ ...profile, version: 2, city: 'Sfax' }),
    );
    await announceSaved('company', 'c1');
    await settle();
    expect((q('field-city') as HTMLInputElement).value).toBe('Sfax');
    answer(true);
    await saving;

    expect(facade.save).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ vatRegime: 'forfaitaire' }),
      1,
    );
  });

  it('holds the save while the reach of a new regime is being asked, and asks nothing once the page is left', async () => {
    let wanted: () => boolean = () => false;
    reach.confirmed.mockImplementation(
      async (_change: string, _read: unknown, open: () => boolean) => {
        wanted = open;
        return false;
      },
    );
    await open();
    const legalName = q('field-legalName') as HTMLInputElement;
    legalName.value = 'Demo SARL';
    legalName.dispatchEvent(new Event('input'));
    await settle();
    expect((q('record-save') as HTMLButtonElement).disabled).toBe(false);
    asking.set(true);
    await settle();
    expect((q('record-save') as HTMLButtonElement).disabled).toBe(true);

    asking.set(false);
    const page = fixture.componentInstance as unknown as {
      save(values: FormValues): Promise<void>;
    };
    await page.save({ vatRegime: 'forfaitaire' });
    expect(wanted()).toBe(true);
    fixture.destroy();
    expect(wanted()).toBe(false);
  });

  it('after a save refused as made over a version saved since, merges what was saved, says nothing was, and saves on it next', async () => {
    await open();
    facade.save.mockImplementationOnce(async () => {
      error.set('record_changed');
      return false;
    });
    facade.clearError.mockImplementationOnce(() => error.set(null));
    facade.load.mockImplementationOnce(async () =>
      profileSignal.set({ ...profile, version: 2, city: 'Sfax' }),
    );

    const legalName = q('field-legalName') as HTMLInputElement;
    legalName.value = 'Demo SARL';
    legalName.dispatchEvent(new Event('input'));
    await settle();
    q('record-save')!.click();
    await settle();
    await vi.waitFor(() => expect((q('field-city') as HTMLInputElement).value).toBe('Sfax'));

    expect((q('field-legalName') as HTMLInputElement).value).toBe('Demo SARL');
    expect(error()).toBeNull();
    expect(failureToasts()).toEqual(['live.saved_since']);
    expect(successToasts()).not.toContain('company.profile.saved');

    q('record-save')!.click();
    await settle();
    expect(facade.save).toHaveBeenLastCalledWith(
      'c1',
      expect.objectContaining({ legalName: 'Demo SARL', city: 'Sfax' }),
      2,
    );
  });

  it('keeps what is typed when the profile is read again with the same content', async () => {
    await open();
    const legalName = q('field-legalName') as HTMLInputElement;
    legalName.value = 'Demo SARL';
    legalName.dispatchEvent(new Event('input'));

    profileSignal.set({ ...profile, identifierFields: [...profile.identifierFields] });
    await settle();

    expect((q('field-legalName') as HTMLInputElement).value).toBe('Demo SARL');
  });

  it('reads the profile again when the platform moves its settings, keeping what is typed', async () => {
    await open();
    const legalName = q('field-legalName') as HTMLInputElement;
    legalName.value = 'Demo SARL';
    legalName.dispatchEvent(new Event('input'));
    facade.load.mockClear();

    await announcePlatformSettingMoved();
    await settle();

    expect(facade.load).toHaveBeenCalledWith('c1');
    expect((q('field-legalName') as HTMLInputElement).value).toBe('Demo SARL');
  });

  it('takes what another person saved, and still shows what the API kept after saving here', async () => {
    await open();
    facade.load.mockImplementation(async () => {
      profileSignal.set({ ...profile, legalName: 'Demo Tunisie SA' });
    });

    await announceSaved('company', 'c1');
    await settle();
    expect((q('field-legalName') as HTMLInputElement).value).toBe('Demo Tunisie SA');

    facade.save.mockImplementation(async () => {
      profileSignal.set({ ...profile, legalName: 'DEMO TUNISIE SA' });
      return true;
    });
    // The bar saves only what has changed, so there has to be a change to save: a space at its end is none.
    const legalName = q('field-legalName') as HTMLInputElement;
    legalName.value = 'Demo Tunisie S.A.';
    legalName.dispatchEvent(new Event('input'));
    await settle();
    q('record-save')!.click();
    await settle();
    expect((q('field-legalName') as HTMLInputElement).value).toBe('DEMO TUNISIE SA');
  });

  it('does not send an identifier without the shape the preset expects', async () => {
    await open();
    const identifier = q('field-identifier__matricule_fiscal') as HTMLInputElement;
    identifier.value = '1234567';
    identifier.dispatchEvent(new Event('input'));
    await settle();
    q('record-save')!.click();
    await settle();

    expect(facade.save).not.toHaveBeenCalled();
  });

  it('neither loads nor offers the form without the settings permission', async () => {
    auth.hasPermission.mockReturnValue(false);
    await open();

    expect(facade.load).not.toHaveBeenCalled();
    expect(q('profile-forbidden')).not.toBeNull();
    expect(q('profile-form')).toBeNull();
  });

  it('offers « Réessayer » only after a read failed, never under a refused save, and reads again as on opening', async () => {
    await open();
    error.set('network');
    await settle();
    expect(q('profile-error')).not.toBeNull();
    expect(q('profile-retry')).toBeNull();

    readFailed.set(true);
    await settle();
    // What was refused of a picture is forgotten as the page opens, never as it is read again.
    expect(facade.forgetLogoRefusal).toHaveBeenCalledOnce();
    const before = facade.load.mock.calls.length;
    q('profile-retry')!.click();

    expect(facade.load).toHaveBeenCalledTimes(before + 1);
    expect(facade.forgetLogoRefusal).toHaveBeenCalledOnce();
  });

  it('takes what « Réessayer » read of the open profile into its form, and counts nothing nobody typed', async () => {
    await open();
    readFailed.set(true);
    error.set('network');
    await settle();
    facade.load.mockImplementationOnce(async () =>
      profileSignal.set({ ...profile, version: 2, city: 'Sfax' }),
    );

    q('profile-retry')!.click();
    await settle();
    await settle();

    expect((q('field-city') as HTMLInputElement).value).toBe('Sfax');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
  });
});
