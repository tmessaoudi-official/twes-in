// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import {
  provideTranslateService,
  type TranslationObject,
  TranslateService,
} from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { LiveChanges } from '../realtime/live-changes';
import { Session, type SessionState } from '../session/session';
import { provideOverriddenLoader } from './overridden-loader';
import { MAIN_TEXTS, type ScreenOverrides, TextOverrides } from './text-overrides';
import { TEXT_CHANGES, TextsOverlay } from './texts-overlay';
import { TextsParts } from './texts-part';

/**
 * The screens keep the wording in force: a company entered, or a text worded otherwise elsewhere, lays the wording again
 * over the language's file and every page's part, at once and without emptying anything first.
 */
describe('TextsOverlay', () => {
  const me = signal<SessionState | null>(null);
  let http: HttpTestingController;
  let worded: ScreenOverrides;
  /** The wording as the API answers it, at once unless a case holds it back. */
  let wording: () => Promise<ScreenOverrides>;
  let heard: (() => void) | undefined;
  let reconnected: (() => void) | undefined;
  const forget = vi.fn();

  function settled(): Promise<void> {
    return new Promise((resolve) => setTimeout(resolve));
  }

  beforeEach(async () => {
    TestBed.resetTestingModule();
    me.set(null);
    worded = {};
    wording = () => Promise.resolve(worded);
    heard = undefined;
    reconnected = undefined;
    forget.mockClear();
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideOverriddenLoader('/i18n/', MAIN_TEXTS),
        }),
        { provide: Session, useValue: { me } },
        { provide: TextOverrides, useValue: { of: () => wording(), forget } },
        {
          provide: LiveChanges,
          useValue: {
            on: (kinds: readonly string[], handler: () => void) => {
              if (kinds.includes(TEXT_CHANGES)) heard = handler;
            },
            onReconnected: (read: () => void) => {
              reconnected = read;
            },
          },
        },
      ],
    });
    http = TestBed.inject(HttpTestingController);
    const root = TestBed.inject(TranslateService);
    const loading = firstValueFrom(root.use('fr'));
    await settled();
    http.expectOne('/i18n/fr.json').flush({ home: { title: 'Accueil' } });
    await loading;
    TestBed.inject(TextsOverlay);
    TestBed.tick();
  });

  afterEach(() => http.verify());

  it('lays the company’s wording over the language’s file once a company is entered, and over every part', async () => {
    const root = TestBed.inject(TranslateService);
    worded = { screen: { 'home.title': 'Tableau de bord' } };

    me.set({ user: { id: 'u' }, company: { id: 'c1', countryCode: 'TN', currency: 'TND' } });
    TestBed.tick();
    await settled();
    expect(root.instant('home.title')).toBe('Accueil');
    http.expectOne('/i18n/fr.json').flush({ home: { title: 'Accueil' } });
    await settled();

    expect(forget).toHaveBeenCalled();
    expect(root.instant('home.title')).toBe('Tableau de bord');
  });

  /** Opens a part several screens read into the root, in the language on screen. */
  async function openShared(texts: TranslationObject): Promise<void> {
    const opening = TestBed.inject(TextsParts).open('shared');
    await settled();
    http.expectOne('/i18n/shared/fr.json').flush(texts);
    await opening;
  }

  it('lays it over the parts opened into the root, whose words never leave the screen meanwhile', async () => {
    const root = TestBed.inject(TranslateService);
    await openShared({ often: { monthly: 'Chaque mois' } });
    worded = { 'screen:shared': { 'often.monthly': 'Tous les mois' } };

    reconnected?.();
    await settled();
    http.expectOne('/i18n/fr.json').flush({ home: { title: 'Accueil' } });
    await settled();
    expect(root.instant('often.monthly')).toBe('Chaque mois');
    http.expectOne('/i18n/shared/fr.json').flush({ often: { monthly: 'Chaque mois' } });
    await settled();

    expect(root.instant('often.monthly')).toBe('Tous les mois');
    expect(root.instant('home.title')).toBe('Accueil');
  });

  it('keeps every word on screen when a file does not come', async () => {
    const root = TestBed.inject(TranslateService);
    await openShared({ often: { monthly: 'Chaque mois' } });

    reconnected?.();
    await settled();
    http.expectOne('/i18n/fr.json').flush({ home: { title: 'Accueil' } });
    await settled();
    http
      .expectOne('/i18n/shared/fr.json')
      .flush('down', { status: 500, statusText: 'Internal Server Error' });
    await settled();

    expect(root.instant('often.monthly')).toBe('Chaque mois');
    expect(root.instant('home.title')).toBe('Accueil');
  });

  it('lays it over every language held, so a switch back shows no older word', async () => {
    const root = TestBed.inject(TranslateService);
    const switching = firstValueFrom(root.use('en'));
    await settled();
    http.expectOne('/i18n/en.json').flush({ home: { title: 'Home' } });
    await switching;
    worded = { screen: { 'home.title': 'Début' } };

    heard?.();
    await settled();
    for (const request of http.match('/i18n/fr.json')) {
      request.flush({ home: { title: 'Accueil' } });
    }
    for (const request of http.match('/i18n/en.json')) request.flush({ home: { title: 'Home' } });
    await settled();
    await firstValueFrom(root.use('fr'));

    expect(root.instant('home.title')).toBe('Début');
  });

  it('drops the wording of the company just left when it answers after the one entered', async () => {
    const root = TestBed.inject(TranslateService);
    const answers: ((wording: ScreenOverrides) => void)[] = [];
    wording = () => new Promise((resolve) => answers.push(resolve));
    for (const id of ['c1', 'c2']) {
      me.set({ user: { id: 'u' }, company: { id, countryCode: 'TN', currency: 'TND' } });
      TestBed.tick();
      await settled();
      http.expectOne('/i18n/fr.json').flush({ home: { title: 'Accueil' } });
    }

    answers[1]({ screen: { 'home.title': 'B' } });
    await settled();
    expect(root.instant('home.title')).toBe('B');
    answers[0]({ screen: { 'home.title': 'A' } });
    await settled();

    expect(root.instant('home.title')).toBe('B');
  });

  it('lays it again when a text is worded otherwise in another tab or by another person', async () => {
    const root = TestBed.inject(TranslateService);
    worded = { screen: { 'home.title': 'Début' } };

    expect(heard).toBeDefined();
    heard?.();
    await settled();
    http.expectOne('/i18n/fr.json').flush({ home: { title: 'Accueil' } });
    await settled();

    expect(root.instant('home.title')).toBe('Début');
  });

  it('lays it again once the connection is back, a wording changed meanwhile never being said', async () => {
    const root = TestBed.inject(TranslateService);
    worded = { screen: { 'home.title': 'Début' } };

    expect(reconnected).toBeDefined();
    reconnected?.();
    await settled();
    http.expectOne('/i18n/fr.json').flush({ home: { title: 'Accueil' } });
    await settled();

    expect(root.instant('home.title')).toBe('Début');
  });

  it('reads nothing again at start, nor while the company stays the same', async () => {
    await settled();
    http.expectNone('/i18n/fr.json');
    expect(forget).not.toHaveBeenCalled();

    const acme = { id: 'c1', countryCode: 'TN', currency: 'TND' };
    me.set({ user: { id: 'u' }, company: acme });
    TestBed.tick();
    await settled();
    http.expectOne('/i18n/fr.json').flush({ home: { title: 'Accueil' } });
    await settled();
    forget.mockClear();

    // The session read again, a new answer naming the same company.
    me.set({ user: { id: 'u' }, company: { ...acme } });
    TestBed.tick();
    await settled();

    http.expectNone('/i18n/fr.json');
    expect(forget).not.toHaveBeenCalled();
  });
});
