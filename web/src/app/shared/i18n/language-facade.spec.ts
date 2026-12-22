// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
  TranslateService,
} from '@ngx-translate/core';
import { firstValueFrom, of } from 'rxjs';
import { LiveChanges } from '../realtime/live-changes';
import { Session } from '../session/session';
import { BrowserStorageSettings } from '../settings/browser-storage-settings';
import { PageMemoryStorage, SETTINGS_STORAGE, SettingsFacade } from '../settings/settings-facade';
import { PRESENTATION } from '../settings/settings-registry';
import { failureToasts, provideQuietFeedback } from '../testing/feedback';
import {
  LANGUAGE_DIRECTION,
  LANGUAGE_NAMES,
  LanguageFacade,
  SUPPORTED_LANGUAGES,
} from './language-facade';
import { TextsParts } from './texts-part';

class StaticLoader implements TranslateLoader {
  getTranslation(lang: string) {
    return of({ greeting: lang === 'en' ? 'Hello' : 'Bonjour' });
  }
}

describe('LanguageFacade', () => {
  let storage: PageMemoryStorage;

  beforeEach(() => {
    TestBed.resetTestingModule();
    document.documentElement.lang = '';
    document.documentElement.dir = '';
    storage = new PageMemoryStorage();
    TestBed.configureTestingModule({
      providers: [
        ...provideQuietFeedback(),
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: storage },
        { provide: Session, useValue: { me: () => ({ user: { id: 'u1' } }) } },
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    });
  });

  it('ships French first, then English and Arabic', () => {
    expect(SUPPORTED_LANGUAGES).toEqual(['fr', 'en', 'ar']);
  });

  it('names each language in itself, never with a flag', () => {
    expect(LANGUAGE_NAMES).toEqual({ fr: 'Français', en: 'English', ar: 'العربية' });
  });

  it('starts in French', () => {
    expect(TestBed.inject(LanguageFacade).current()).toBe('fr');
  });

  it('gives the document its language and direction as it starts, before any switch', () => {
    TestBed.inject(LanguageFacade);

    expect(document.documentElement.lang).toBe('fr');
    expect(document.documentElement.dir).toBe('ltr');
  });

  it('turns the document right to left for a language written that way, and back', async () => {
    TestBed.overrideProvider(LANGUAGE_DIRECTION, {
      useValue: (tag: string) => (tag === 'en' ? 'rtl' : 'ltr'),
    });
    const facade = TestBed.inject(LanguageFacade);

    await facade.use('en');
    expect(document.documentElement.dir).toBe('rtl');

    await facade.use('fr');
    expect(document.documentElement.dir).toBe('ltr');
  });

  it('switches the translations and the document language together', async () => {
    const facade = TestBed.inject(LanguageFacade);
    const translate = TestBed.inject(TranslateService);

    await facade.use('en');

    expect(facade.current()).toBe('en');
    expect(document.documentElement.lang).toBe('en');
    expect(await firstValueFrom(translate.get('greeting'))).toBe('Hello');
  });

  it('refuses a language it does not ship and stays where it was', async () => {
    const facade = TestBed.inject(LanguageFacade);

    await expect(facade.use('de')).rejects.toThrow('"de"');

    expect(facade.current()).toBe('fr');
    expect(document.documentElement.lang).toBe('fr');
    expect(document.documentElement.dir).toBe('ltr');
  });

  it('remembers the choice as a presentation setting, so the next page load starts in it', async () => {
    const facade = TestBed.inject(LanguageFacade);
    await facade.use('en');

    expect(TestBed.inject(SettingsFacade).value(PRESENTATION.language)()).toBe('en');
  });

  // A file asked before the language wanted now may come after it: a late one never takes the screen back.
  it('keeps the language asked last when an older one’s files come after it', async () => {
    const facade = TestBed.inject(LanguageFacade);
    const files = new Map<string, () => void>();
    const parts = TestBed.inject(TextsParts);
    vi.spyOn(parts, 'load').mockImplementation(
      (language) => new Promise<void>((resolve) => files.set(language, resolve)),
    );

    const first = facade.use('en');
    const last = facade.use('ar');
    files.get('ar')?.();
    await last;
    files.get('en')?.();
    await first;

    expect(facade.current()).toBe('ar');
    expect(TestBed.inject(TranslateService).getCurrentLang()).toBe('ar');
    expect(document.documentElement.lang).toBe('ar');
    expect(document.documentElement.dir).toBe('rtl');
  });

  it('stays in its language when another’s files do not come, and asks for them again once back', async () => {
    const facade = TestBed.inject(LanguageFacade);
    TestBed.tick();
    const load = vi
      .spyOn(TestBed.inject(TextsParts), 'load')
      .mockImplementation(() => Promise.reject(new Error('offline')));

    TestBed.inject(SettingsFacade).set(PRESENTATION.language, 'en');
    TestBed.tick();
    await vi.waitFor(() => expect(load).toHaveBeenCalledTimes(1));
    await new Promise((resolve) => setTimeout(resolve));
    expect(facade.current()).toBe('fr');

    load.mockImplementation(() => undefined);
    TestBed.inject(LiveChanges).reconnected();
    await vi.waitFor(() => expect(facade.current()).toBe('en'));
  });

  it('says a language a person picked could not be loaded, and loads it when picked again', async () => {
    const facade = TestBed.inject(LanguageFacade);
    const load = vi
      .spyOn(TestBed.inject(TextsParts), 'load')
      .mockImplementation(() => Promise.reject(new Error('offline')));

    await facade.use('en');
    expect(failureToasts()).toEqual(['feedback.language_failed']);
    expect(facade.current()).toBe('fr');

    load.mockImplementation(() => undefined);
    await facade.use('en');
    expect(facade.current()).toBe('en');
  });

  it('applies a language the settings answer later, such as the one a person chose before signing in', async () => {
    const facade = TestBed.inject(LanguageFacade);
    const translate = TestBed.inject(TranslateService);
    TestBed.tick();

    TestBed.inject(SettingsFacade).set(PRESENTATION.language, 'en');
    TestBed.tick();

    await vi.waitFor(() => expect(facade.current()).toBe('en'));
    expect(document.documentElement.lang).toBe('en');
    expect(await firstValueFrom(translate.get('greeting'))).toBe('Hello');
  });
});
