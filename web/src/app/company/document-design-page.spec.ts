// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { CompanySettings } from '../settings/company-settings-facade';
import type { SettingRow, SettingsError } from '../shared/settings/settings-types';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { Session } from '../shared/session/session';
import { announceSaved } from '../shared/testing/live';
import { failureToasts, provideQuietFeedback, successToasts } from '../shared/testing/feedback';
import { DocumentDesignFacade } from './document-design-facade';
import { DocumentDesignPage } from './document-design-page';
import { TYPING_PAUSE } from '../shared/time/typing-pause';
import type { PreviewState } from './document-design-types';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      documents: {
        title: 'Modèles de documents',
        saved: 'Enregistré',
        preview_states: { nothing: 'Aucune facture pour l’instant' },
        logo_room:
          'Largeur de {{widthMin}} à {{widthMax}} mm, hauteur de {{heightMin}} à {{heightMax}} mm.',
        logo_stretched: 'Le logo sera étiré à cette taille.',
      },
      settings: { forbidden: 'Réservé' },
    });
  }
}

const CHOICES: Readonly<Record<string, readonly string[]>> = {
  'document.layout': ['classic', 'modern', 'compact'],
  'document.watermark_intensity': ['discreet', 'normal', 'marked'],
  'document.watermark_copies': ['1', '3', '6', '12'],
  'document.watermark_spread': ['grouped', 'spread'],
  'document.watermark_turn': ['0', '30', '45'],
};

/** The watermark as documents always printed it, which every design here keeps unless a case changes it. */
const LOOK = {
  watermarkIntensity: 'normal',
  watermarkCopies: '1',
  watermarkSpread: 'grouped',
  watermarkTurn: '30',
} as const;

function row(
  key: string,
  defaultValue: string | number | boolean,
  company?: string | number | boolean,
): SettingRow {
  const bounds: Record<string, [number, number]> = {
    'document.logo_width': [10, 105],
    'document.logo_height': [5, 70],
  };
  return {
    key,
    chain: 'parties',
    type:
      key === 'document.accent'
        ? 'colour'
        : typeof defaultValue === 'number'
          ? 'int'
          : typeof defaultValue === 'boolean'
            ? 'bool'
            : 'enum',
    labelKey: `settings.${key}`,
    module: 'core',
    defaultValue,
    value: company ?? defaultValue,
    source: company === undefined ? null : 'company',
    levels: company === undefined ? [] : [{ level: 'company', value: company }],
    overridableLevels: ['company'],
    versions: company === undefined ? {} : { company: 1 },
    writableLevels: ['company'],
    choices: [...(CHOICES[key] ?? [])],
    min: bounds[key]?.[0] ?? null,
    max: bounds[key]?.[1] ?? null,
    maxLength: null,
    pattern: null,
  };
}

const LOOK_ROWS = [
  row('document.watermark_intensity', 'normal'),
  row('document.watermark_copies', '1'),
  row('document.watermark_spread', 'grouped'),
  row('document.watermark_turn', '30'),
];

describe('DocumentDesignPage', () => {
  const rows = signal<readonly SettingRow[]>([]);
  const error = signal<SettingsError | null>(null);
  const readFailed = signal(false);
  const settings = {
    rows: rows.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: readFailed.asReadonly(),
    refusals: signal([]).asReadonly(),
    load: vi.fn(),
    save: vi.fn(),
    clearError: vi.fn(() => error.set(null)),
  };
  const picture = signal<string | null>(null);
  const state = signal<PreviewState>('loading');
  const design = {
    picture: picture.asReadonly(),
    state: state.asReadonly(),
    preview: vi.fn(),
    without: vi.fn((why: PreviewState) => state.set(why)),
    logoRatio: signal<number | null>(3).asReadonly(),
    loadLogoRatio: vi.fn(),
  };
  const permissions = new Set<string>();
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasPermission: (permission: string) => permissions.has(permission),
  };
  let fixture: ComponentFixture<DocumentDesignPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const button = (testId: string): HTMLButtonElement => q(testId) as HTMLButtonElement;
  const layoutChecked = (): string | undefined =>
    (
      fixture.nativeElement.querySelector(
        'mat-radio-button.mat-mdc-radio-checked',
      ) as HTMLElement | null
    )?.dataset['testid'];

  async function settle(wait = 0): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve, wait));
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(async () => {
    readFailed.set(false);
    permissions.clear();
    permissions.add('company.settings');
    rows.set([]);
    error.set(null);
    picture.set(null);
    state.set('loading');
    settings.load.mockReset().mockImplementation(async () => {
      rows.set([
        row('document.layout', 'classic', 'modern'),
        row('document.accent', '#1f2328', '#1f6feb'),
        row('document.logo_width', 48),
        row('document.logo_height', 17),
        row('document.logo_keep_proportions', true),
        ...LOOK_ROWS,
      ]);
    });
    settings.save.mockReset().mockImplementation(async () => {
      rows.set([
        row('document.layout', 'classic', 'compact'),
        row('document.accent', '#1f2328', '#1f6feb'),
        row('document.logo_width', 48),
        row('document.logo_height', 17),
        row('document.logo_keep_proportions', true),
        ...LOOK_ROWS,
      ]);
      return true;
    });
    design.loadLogoRatio.mockReset().mockResolvedValue(undefined);
    design.preview.mockReset().mockImplementation(async () => {
      picture.set('data:image/png;base64,UE5H');
      state.set('ready');
    });
    TestBed.configureTestingModule({
      imports: [DocumentDesignPage],
      providers: [
        ...provideQuietFeedback(),
        provideRouter([]),
        { provide: TYPING_PAUSE, useValue: 0 },
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: CompanySettings, useValue: settings },
        { provide: DocumentDesignFacade, useValue: design },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
      ],
    });
  });

  async function open(): Promise<void> {
    fixture = TestBed.createComponent(DocumentDesignPage);
    await settle();
  }

  it('opens on the design the company saved, and shows it on its latest invoice', async () => {
    await open();

    expect(settings.load).toHaveBeenCalledWith('c1');
    expect(layoutChecked()).toBe('documents-layout-modern');
    expect(design.preview).toHaveBeenCalledExactlyOnceWith('c1', {
      layout: 'modern',
      accent: '#1f6feb',
      logoWidth: 48,
      logoHeight: 17,
      logoKeepsProportions: true,
      ...LOOK,
    });
    expect(q('documents-preview-image')?.getAttribute('src')).toBe('data:image/png;base64,UE5H');
    expect(q('documents-logo-link')?.getAttribute('href')).toBe('/company/profile');
    expect(button('record-save').disabled).toBe(true);
    expect(q('record-revert')).toBeNull();
  });

  it('counts what is chosen beside the title, holds the page while it is unsaved, and saves it from the bar', async () => {
    await open();
    const unsaved = TestBed.inject(UnsavedChanges);
    expect(
      q('documents-header')?.querySelector('[data-testid="record-bar"]') ?? null,
    ).not.toBeNull();
    expect(q('record-changes')).toBeNull();
    expect(unsaved.count()).toBe(0);
    expect(button('record-save').disabled).toBe(true);
    expect(q('documents-save')).toBeNull();

    (q('documents-layout-compact')?.querySelector('input') as HTMLInputElement).click();
    await settle();

    expect(q('record-changes')?.dataset['count']).toBe('1');
    expect(unsaved.count()).toBe(1);
    const leaving = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(leaving);
    expect(leaving.defaultPrevented).toBe(true);

    button('record-save').click();
    await settle();

    expect(settings.save).toHaveBeenCalledWith('c1', [
      { key: 'document.layout', value: 'compact', version: 1 },
    ]);
    expect(unsaved.count()).toBe(0);
    expect(q('record-changes')).toBeNull();
  });

  it('tries a layout once the choice rests, and saves only what changed', async () => {
    await open();
    design.preview.mockClear();

    (q('documents-layout-compact')?.querySelector('input') as HTMLInputElement).click();
    expect(design.preview).not.toHaveBeenCalled();
    await settle();

    expect(design.preview).toHaveBeenCalledExactlyOnceWith('c1', {
      layout: 'compact',
      accent: '#1f6feb',
      logoWidth: 48,
      logoHeight: 17,
      logoKeepsProportions: true,
      ...LOOK,
    });
    expect(button('record-save').disabled).toBe(false);

    button('record-save').click();
    await settle();

    expect(settings.save).toHaveBeenCalledWith('c1', [
      { key: 'document.layout', value: 'compact', version: 1 },
    ]);
    expect(successToasts()).toEqual(['documents.saved']);
    expect(layoutChecked()).toBe('documents-layout-compact');
    expect(button('record-save').disabled).toBe(true);
  });

  it('keeps what is chosen while a save is on its way, unsaved over the design just saved', async () => {
    await open();
    (q('documents-layout-compact')?.querySelector('input') as HTMLInputElement).click();
    await settle();
    let answered: (kept: boolean) => void = () => undefined;
    settings.save.mockImplementationOnce(async () => {
      const kept = await new Promise<boolean>((resolve) => (answered = resolve));
      rows.update((held) =>
        held.map((one) =>
          one.key === 'document.layout' ? row('document.layout', 'classic', 'compact') : one,
        ),
      );
      return kept;
    });
    button('record-save').click();
    await settle();

    const width = q('documents-logo-width') as HTMLInputElement;
    width.value = '60';
    width.dispatchEvent(new Event('input'));
    await settle();
    answered(true);
    await settle();

    expect((q('documents-logo-width') as HTMLInputElement).value).toBe('60');
    expect(layoutChecked()).toBe('documents-layout-compact');
    // The width typed, and the height the lock set from it.
    expect(q('record-changes')?.dataset['count']).toBe('2');
    expect(successToasts()).toEqual(['documents.saved']);
  });

  it('says an accent is needed when its field was emptied, rather than saving nothing unsaid', async () => {
    await open();
    const accent = fixture.nativeElement.querySelector(
      'app-colour-field input:not([type="color"])',
    ) as HTMLInputElement;
    accent.value = '';
    accent.dispatchEvent(new Event('input'));
    await settle();

    button('record-save').click();
    await settle();

    expect(settings.save).not.toHaveBeenCalled();
    expect(q('documents-accent-error')?.textContent).toContain('form.errors.required');
  });

  it('after a save refused as made since, shows the design as now saved, says nothing was, and saves on it next', async () => {
    await open();
    settings.save.mockImplementationOnce(async () => {
      error.set('record_changed');
      return false;
    });
    settings.load.mockImplementationOnce(async () => {
      rows.set([
        { ...row('document.layout', 'classic', 'classic'), versions: { company: 2 } },
        row('document.accent', '#1f2328', '#1f6feb'),
        row('document.logo_width', 48),
        row('document.logo_height', 17),
        row('document.logo_keep_proportions', true),
        ...LOOK_ROWS,
      ]);
    });
    (q('documents-layout-compact')?.querySelector('input') as HTMLInputElement).click();
    await settle();

    button('record-save').click();
    await settle();

    expect(layoutChecked()).toBe('documents-layout-classic');
    expect(error()).toBeNull();
    expect(failureToasts()).toEqual(['live.saved_since']);
    expect(successToasts()).toEqual([]);

    (q('documents-layout-compact')?.querySelector('input') as HTMLInputElement).click();
    await settle();
    button('record-save').click();
    await settle();
    expect(settings.save).toHaveBeenLastCalledWith('c1', [
      { key: 'document.layout', value: 'compact', version: 2 },
    ]);
  });

  it('takes a save sent again after its answer was lost, the design saved being what was chosen, as saved', async () => {
    await open();
    settings.save.mockImplementationOnce(async () => {
      error.set('record_changed');
      return false;
    });
    settings.load.mockImplementationOnce(async () => {
      rows.set([
        { ...row('document.layout', 'classic', 'compact'), versions: { company: 2 } },
        row('document.accent', '#1f2328', '#1f6feb'),
        row('document.logo_width', 48),
        row('document.logo_height', 17),
        row('document.logo_keep_proportions', true),
        ...LOOK_ROWS,
      ]);
    });
    (q('documents-layout-compact')?.querySelector('input') as HTMLInputElement).click();
    await settle();

    button('record-save').click();
    await settle();

    expect(layoutChecked()).toBe('documents-layout-compact');
    expect(successToasts()).toEqual(['documents.saved']);
    expect(failureToasts()).toEqual([]);
    expect(button('record-save').disabled).toBe(true);
  });

  it('holds nothing unsaved once the design chosen here is saved elsewhere, and saves the next one on it', async () => {
    await open();
    (q('documents-layout-compact')?.querySelector('input') as HTMLInputElement).click();
    await settle();
    expect(button('record-save').disabled).toBe(false);
    settings.load.mockImplementationOnce(async () => {
      rows.update((all) => [
        { ...row('document.layout', 'classic', 'compact'), versions: { company: 2 } },
        ...all.filter(({ key }) => key !== 'document.layout'),
      ]);
    });

    await announceSaved('setting', 's1');
    await settle();

    expect(button('record-save').disabled).toBe(true);
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
    (q('documents-layout-classic')?.querySelector('input') as HTMLInputElement).click();
    await settle();
    button('record-save').click();
    await settle();
    expect(settings.save).toHaveBeenLastCalledWith('c1', [
      { key: 'document.layout', value: 'classic', version: 2 },
    ]);
  });

  it('follows a logo changed elsewhere: its proportions read again, and the picture asked again with what is being chosen', async () => {
    await open();
    expect(design.loadLogoRatio).toHaveBeenCalledExactlyOnceWith('c1');
    const width = q('documents-logo-width') as HTMLInputElement;
    width.value = '60';
    width.dispatchEvent(new Event('input'));
    await settle();
    design.preview.mockClear();

    await announceSaved('company', 'c1');
    await settle();

    expect(design.loadLogoRatio).toHaveBeenCalledTimes(2);
    expect(design.preview).toHaveBeenCalledExactlyOnceWith(
      'c1',
      expect.objectContaining({ logoWidth: 60, logoHeight: 20 }),
    );
    expect(width.value).toBe('60');
  });

  it.each([
    { how: 'with « Annuler les changements »', by: () => button('record-revert').click() },
    {
      how: 'chosen by hand',
      by: () => (q('documents-layout-classic')?.querySelector('input') as HTMLInputElement).click(),
    },
  ])('saves over the design somebody saved meanwhile, once shown it $how', async ({ by }) => {
    await open();
    (q('documents-layout-compact')?.querySelector('input') as HTMLInputElement).click();
    await settle();
    settings.load.mockImplementationOnce(async () => {
      rows.set([
        { ...row('document.layout', 'classic', 'classic'), versions: { company: 2 } },
        row('document.accent', '#1f2328', '#1f6feb'),
        row('document.logo_width', 48),
        row('document.logo_height', 17),
        row('document.logo_keep_proportions', true),
        ...LOOK_ROWS,
      ]);
    });
    await announceSaved('setting', 'c1');
    await settle();
    expect(layoutChecked()).toBe('documents-layout-compact');

    by();
    await settle();
    expect(layoutChecked()).toBe('documents-layout-classic');
    (q('documents-layout-compact')?.querySelector('input') as HTMLInputElement).click();
    await settle();
    button('record-save').click();
    await settle();

    expect(settings.save).toHaveBeenLastCalledWith('c1', [
      { key: 'document.layout', value: 'compact', version: 2 },
    ]);
  });

  it('goes back to the saved design, and shows it again', async () => {
    await open();
    (q('documents-layout-classic')?.querySelector('input') as HTMLInputElement).click();
    await settle();
    design.preview.mockClear();

    button('record-revert').click();
    await settle();

    expect(layoutChecked()).toBe('documents-layout-modern');
    expect(design.preview).toHaveBeenCalledExactlyOnceWith('c1', {
      layout: 'modern',
      accent: '#1f6feb',
      logoWidth: 48,
      logoHeight: 17,
      logoKeepsProportions: true,
      ...LOOK,
    });
    expect(settings.save).not.toHaveBeenCalled();
  });

  it('tries the watermark, offers its spread only once it prints more than once, and saves what changed', async () => {
    await open();
    expect(q('documents-watermark-spread')).toBeNull();
    design.preview.mockClear();

    (q('documents-watermark-intensity-marked')?.querySelector('input') as HTMLInputElement).click();
    (q('documents-watermark-copies-6')?.querySelector('input') as HTMLInputElement).click();
    await settle();
    expect(q('documents-watermark-spread')).not.toBeNull();
    // Back to one copy, the spread has nothing to say and leaves the page; it comes back with the copies.
    (q('documents-watermark-copies-1')?.querySelector('input') as HTMLInputElement).click();
    await settle();
    expect(q('documents-watermark-spread')).toBeNull();
    (q('documents-watermark-copies-6')?.querySelector('input') as HTMLInputElement).click();
    await settle();
    (q('documents-watermark-spread-spread')?.querySelector('input') as HTMLInputElement).click();
    (q('documents-watermark-turn-45')?.querySelector('input') as HTMLInputElement).click();
    await settle();

    expect(design.preview).toHaveBeenLastCalledWith('c1', {
      layout: 'modern',
      accent: '#1f6feb',
      logoWidth: 48,
      logoHeight: 17,
      logoKeepsProportions: true,
      watermarkIntensity: 'marked',
      watermarkCopies: '6',
      watermarkSpread: 'spread',
      watermarkTurn: '45',
    });
    expect(layoutChecked()).toBe('documents-layout-modern');
    button('record-save').click();
    await settle();
    expect(settings.save).toHaveBeenCalledWith('c1', [
      { key: 'document.watermark_intensity', value: 'marked', version: 0 },
      { key: 'document.watermark_copies', value: '6', version: 0 },
      { key: 'document.watermark_spread', value: 'spread', version: 0 },
      { key: 'document.watermark_turn', value: '45', version: 0 },
    ]);
  });

  it('says what a colour that is none is refused for, under it, and outlines it', async () => {
    await open();
    const accent = q('documents-accent') as HTMLInputElement;
    accent.value = '#12';
    accent.dispatchEvent(new Event('input'));
    await settle();
    expect(q('documents-accent-error')).toBeNull();

    button('record-save').click();
    await settle();
    expect(settings.save).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(accent);
    expect(q('documents-accent-error')?.textContent).toContain('form.errors.colour');
    expect(accent.getAttribute('aria-invalid')).toBe('true');
  });

  it("sets the height from the logo's proportions while locked, refuses a size no page holds, and saves both", async () => {
    await open();
    design.preview.mockClear();
    const width = q('documents-logo-width') as HTMLInputElement;
    const height = q('documents-logo-height') as HTMLInputElement;
    expect(width.value).toBe('48');
    expect(q('documents-logo-lock')?.getAttribute('aria-pressed')).toBe('true');
    expect(q('documents-logo-room')?.textContent).toContain('10 à 105 mm');
    expect(q('documents-logo-stretched')).toBeNull();

    // Past the bounds, or between two millimetres, nothing is tried or saved.
    for (const refused of ['200', '60.5']) {
      width.value = refused;
      width.dispatchEvent(new Event('input'));
      await settle();
      expect(design.preview).not.toHaveBeenCalled();
      // The bar's save stays offered while something changed; pressing it shows why instead of saving.
      button('record-save').click();
      await settle();
      expect(settings.save).not.toHaveBeenCalled();
      expect(fixture.nativeElement.querySelector('.mat-form-field-invalid')).not.toBeNull();
      // And says why under the field, not only by its colour.
      expect(q('documents-logo-width-error')).not.toBeNull();
      expect(document.activeElement).toBe(width);
    }

    width.value = '60';
    width.dispatchEvent(new Event('input'));
    await settle();
    expect(height.value).toBe('20');
    expect(design.preview).toHaveBeenCalledExactlyOnceWith('c1', {
      layout: 'modern',
      accent: '#1f6feb',
      logoWidth: 60,
      logoHeight: 20,
      logoKeepsProportions: true,
      ...LOOK,
    });

    button('record-save').click();
    await settle();
    expect(settings.save).toHaveBeenCalledWith('c1', [
      { key: 'document.logo_width', value: 60, version: 0 },
      { key: 'document.logo_height', value: 20, version: 0 },
    ]);
  });

  it('frees the two sizes once unlocked, says the logo will be stretched, and saves the choice', async () => {
    await open();
    design.preview.mockClear();

    (q('documents-logo-lock') as HTMLButtonElement).click();
    await settle();
    expect(q('documents-logo-lock')?.getAttribute('aria-pressed')).toBe('false');
    expect(q('documents-logo-stretched')?.textContent).toContain('étiré');

    const height = q('documents-logo-height') as HTMLInputElement;
    height.value = '30';
    height.dispatchEvent(new Event('input'));
    await settle();
    expect((q('documents-logo-width') as HTMLInputElement).value).toBe('48');
    expect(design.preview).toHaveBeenLastCalledWith('c1', {
      layout: 'modern',
      accent: '#1f6feb',
      logoWidth: 48,
      logoHeight: 30,
      logoKeepsProportions: false,
      ...LOOK,
    });

    button('record-save').click();
    await settle();
    expect(settings.save).toHaveBeenCalledWith('c1', [
      { key: 'document.logo_height', value: 30, version: 0 },
      { key: 'document.logo_keep_proportions', value: false, version: 0 },
    ]);
  });

  it('says why there is no picture', async () => {
    design.preview.mockImplementation(async () => {
      picture.set(null);
      state.set('nothing');
    });
    await open();

    expect(q('documents-preview-image')).toBeNull();
    expect(q('documents-preview-message')?.textContent).toContain('Aucune facture pour l’instant');
  });

  it('says the preview failed, not that it is coming, when the settings never arrived', async () => {
    settings.load.mockImplementation(async () => rows.set([]));
    await open();

    expect(design.preview).not.toHaveBeenCalled();
    expect(q('documents-preview-loading')).toBeNull();
    expect(q('documents-preview-message')).not.toBeNull();
    expect(state()).toBe('failed');
  });

  it('is the settings page’s: without the permission it reads nothing', async () => {
    permissions.clear();
    await open();

    expect(q('documents-forbidden')?.textContent).toContain('Réservé');
    expect(settings.load).not.toHaveBeenCalled();
    expect(design.preview).not.toHaveBeenCalled();
  });

  it('offers « Réessayer » only after a read failed, never under a refused save, and reads again as on opening', async () => {
    await open();
    error.set('network');
    await settle();
    expect(q('documents-error')).not.toBeNull();
    expect(q('documents-retry')).toBeNull();

    readFailed.set(true);
    await settle();
    const before = settings.load.mock.calls.length;
    q('documents-retry')!.click();

    expect(settings.load).toHaveBeenCalledTimes(before + 1);
  });
});
