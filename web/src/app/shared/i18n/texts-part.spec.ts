// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { Component } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter, Router } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import {
  provideTranslateCompiler,
  provideTranslateService,
  TranslatePipe,
  TranslateService,
} from '@ngx-translate/core';
import { provideTranslateHttpLoader } from '@ngx-translate/http-loader';
import { Session } from '../session/session';
import { BrowserStorageSettings } from '../settings/browser-storage-settings';
import { PageMemoryStorage, SETTINGS_STORAGE, SettingsFacade } from '../settings/settings-facade';
import { LanguageFacade } from './language-facade';
import { PluralCompiler } from './plural-compiler';
import { type ScreenOverrides, TextOverrides } from './text-overrides';
import { TextsOverlay } from './texts-overlay';
import { TextsParts, textsOpened, textsPart } from './texts-part';

@Component({
  imports: [TranslatePipe],
  template: `<p>
    {{ 'part.remove' | translate }} · {{ 'shared.yes' | translate }} ·
    {{ 'part.items' | translate: { count: 2 } }}
  </p>`,
})
class PartPage {}

@Component({
  imports: [TranslatePipe],
  template: `<p>{{ 'often.every' | translate: { every: 2 } }} · {{ 'shared.yes' | translate }}</p>`,
})
class SharedPartPage {}

const ROOT = {
  fr: { shared: { yes: 'Oui' } },
  en: { shared: { yes: 'Yes' } },
};
/** Texts several screens and the dialogs over any of them read: a schedule's words, say. */
const OPENED = {
  fr: { often: { every: '{every, plural, =1 {Chaque mois} other {Tous les {{every}} mois}}' } },
  en: { often: { every: '{every, plural, =1 {Every month} other {Every {{every}} months}}' } },
};
const PART = {
  fr: {
    part: {
      remove: 'Supprimer',
      items: '{{count}} {count, plural, one {élément} other {éléments}}',
    },
  },
  en: { part: { remove: 'Delete', items: '{{count}} {count, plural, one {item} other {items}}' } },
};

/**
 * A page whose texts only it reads brings them itself, in a file of their own beside the language's, so the file
 * every page waits for stays small (docs/SPEC.md § 7, the screen texts budget). Its words are there before it shows,
 * and a language switch loads them before the page changes language, so it never shows a key or two languages at once.
 */
describe('textsPart', () => {
  let http: HttpTestingController;
  let harness: RouterTestingHarness;
  /** The texts the installation and the company word otherwise, as the API answers them. */
  let worded: ScreenOverrides;

  /** Lets the router and the loaders run up to their next request. */
  function settled(): Promise<void> {
    return new Promise((resolve) => setTimeout(resolve));
  }

  function text(): string {
    return harness.routeNativeElement?.textContent?.trim() ?? '';
  }

  beforeEach(async () => {
    worded = {};
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateHttpLoader({ prefix: '/i18n/', suffix: '.json' }),
          compiler: provideTranslateCompiler(PluralCompiler),
        }),
        provideRouter([
          { path: 'part', ...textsPart('part'), component: PartPage },
          { path: 'refused', ...textsPart('part', () => false), component: PartPage },
          { path: 'shared', canActivate: [textsOpened('shared-part')], component: SharedPartPage },
        ]),
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        { provide: Session, useValue: { me: () => null } },
        {
          provide: TextOverrides,
          useValue: { of: () => Promise.resolve(worded), forget: () => undefined },
        },
      ],
    });
    http = TestBed.inject(HttpTestingController);
    TestBed.inject(TranslateService);
    harness = await RouterTestingHarness.create();
    http.expectOne('/i18n/fr.json').flush(ROOT.fr);
  });

  afterEach(() => http.verify());

  it('loads the page’s own texts before showing it, beside the language’s', async () => {
    const navigation = TestBed.inject(Router).navigateByUrl('/part');
    await settled();
    harness.detectChanges();
    expect(text()).not.toContain('part.');
    http.expectOne('/i18n/part/fr.json').flush(PART.fr);
    await navigation;
    harness.detectChanges();

    expect(text()).toBe('Supprimer · Oui · 2 éléments');
  });

  it('refuses the page whose texts did not come, after asking once more, and asks again on the next visit', async () => {
    const down = { status: 500, statusText: 'Down' };
    const router = TestBed.inject(Router);
    const refused = router.navigateByUrl('/part').then(
      () => 'opened',
      () => 'refused',
    );
    // Asked twice, each as it comes: a turn of the clock may pass, on a busy machine, before the second is out.
    for (let asked = 0; asked < 2; asked++) {
      const [request] = await vi.waitFor(() => {
        const asking = http.match('/i18n/part/fr.json');
        expect(asking).toHaveLength(1);
        return asking;
      });
      request!.flush('down', down);
    }
    expect(await refused).toBe('refused');
    harness.detectChanges();
    expect(text()).toBe('');

    const again = router.navigateByUrl('/part');
    await settled();
    http.expectOne('/i18n/part/fr.json').flush(PART.fr);
    await again;
    harness.detectChanges();
    expect(text()).toBe('Supprimer · Oui · 2 éléments');
  });

  it('keeps the route’s own guards beside the texts’, so a refusal still refuses', async () => {
    const opened = await TestBed.inject(Router).navigateByUrl('/refused');
    for (const request of http.match('/i18n/part/fr.json')) request.flush(PART.fr);

    expect(opened).toBe(false);
    expect(text()).toBe('');
  });

  it('has the page’s texts in the new language before the language changes', async () => {
    const navigation = TestBed.inject(Router).navigateByUrl('/part');
    await settled();
    http.expectOne('/i18n/part/fr.json').flush(PART.fr);
    await navigation;
    harness.detectChanges();

    // Whichever file the network answers first, the language's own is answered first here: the page must still
    // show one language at every moment.
    const switching = TestBed.inject(LanguageFacade).use('en');
    const shown: string[] = [];
    for (const url of ['/i18n/en.json', '/i18n/part/en.json', '/i18n/en.json']) {
      await settled();
      for (const request of http.match(url)) {
        request.flush(url === '/i18n/en.json' ? ROOT.en : PART.en);
        await settled();
        harness.detectChanges();
        shown.push(text());
      }
    }
    await switching;
    harness.detectChanges();

    expect(
      shown.filter(
        (seen) => !['Supprimer · Oui · 2 éléments', 'Delete · Yes · 2 items'].includes(seen),
      ),
    ).toEqual([]);
    expect(text()).toBe('Delete · Yes · 2 items');
  });

  it('lends the page’s texts to what opens over it, a toast or a dialog, in either language', async () => {
    const navigation = TestBed.inject(Router).navigateByUrl('/part');
    await settled();
    http.expectOne('/i18n/part/fr.json').flush(PART.fr);
    await navigation;
    // A toast or a dialog is drawn from the root injector, and translates through the root service.
    const root = TestBed.inject(TranslateService);
    expect(root.instant('part.remove')).toBe('Supprimer');
    expect(root.instant('part.items', { count: 1 })).toBe('1 élément');
    expect(root.instant('shared.yes')).toBe('Oui');

    const switching = TestBed.inject(LanguageFacade).use('en');
    for (const url of ['/i18n/part/en.json', '/i18n/en.json']) {
      await settled();
      for (const request of http.match(url)) {
        request.flush(url === '/i18n/en.json' ? ROOT.en : PART.en);
      }
    }
    await switching;

    expect(root.instant('part.remove')).toBe('Delete');
    expect(root.instant('shared.yes')).toBe('Yes');
  });

  it('does not load the page’s texts while the page is not opened', () => {
    http.expectNone('/i18n/part/fr.json');
    http.expectNone('/i18n/shared-part/fr.json');
  });

  it('opens texts several screens read into the root, once, before what reads them shows', async () => {
    const parts = TestBed.inject(TextsParts);
    const root = TestBed.inject(TranslateService);
    const first = parts.open('shared-part');
    const again = parts.open('shared-part');
    await settled();
    http.expectOne('/i18n/shared-part/fr.json').flush(OPENED.fr);
    await Promise.all([first, again]);

    // A dialog over any screen translates through the root.
    expect(root.instant('often.every', { every: 2 })).toBe('Tous les 2 mois');

    // A route that reads them waits for them; already open, nothing is fetched again.
    await TestBed.inject(Router).navigateByUrl('/shared');
    harness.detectChanges();
    expect(text()).toBe('Tous les 2 mois · Oui');
  });

  it('has the opened texts in the new language once the language changes', async () => {
    const navigation = TestBed.inject(Router).navigateByUrl('/shared');
    await settled();
    await settled();
    http.expectOne('/i18n/shared-part/fr.json').flush(OPENED.fr);
    await navigation;
    harness.detectChanges();

    const switching = TestBed.inject(LanguageFacade).use('en');
    for (const url of ['/i18n/shared-part/en.json', '/i18n/en.json']) {
      await settled();
      for (const request of http.match(url)) {
        request.flush(url === '/i18n/en.json' ? ROOT.en : OPENED.en);
      }
    }
    await switching;
    harness.detectChanges();

    expect(text()).toBe('Every 2 months · Yes');
  });

  it('lays the texts worded otherwise over the page’s own, the rest as shipped', async () => {
    worded = { 'screen:part': { 'part.remove': 'Effacer' }, screen: { 'shared.yes': 'Non' } };
    const navigation = TestBed.inject(Router).navigateByUrl('/part');
    await settled();
    http.expectOne('/i18n/part/fr.json').flush(PART.fr);
    await navigation;
    harness.detectChanges();

    // The language's own file is the root loader's to word (`OverriddenLoader`); a page's part takes only its own.
    expect(text()).toBe('Effacer · Oui · 2 éléments');
  });

  it('lays a new wording over an opened page at once, never showing a key meanwhile', async () => {
    const navigation = TestBed.inject(Router).navigateByUrl('/part');
    await settled();
    http.expectOne('/i18n/part/fr.json').flush(PART.fr);
    await navigation;
    harness.detectChanges();

    worded = { 'screen:part': { 'part.remove': 'Effacer' } };
    const refreshing = TestBed.inject(TextsOverlay).refresh();
    await settled();
    harness.detectChanges();
    expect(text()).toBe('Supprimer · Oui · 2 éléments');
    http.expectOne('/i18n/fr.json').flush(ROOT.fr);
    await settled();
    http.expectOne('/i18n/part/fr.json').flush(PART.fr);
    await refreshing;
    harness.detectChanges();

    expect(text()).toBe('Effacer · Oui · 2 éléments');
  });

  it('lays a new wording over texts opened into the root as well', async () => {
    const parts = TestBed.inject(TextsParts);
    const root = TestBed.inject(TranslateService);
    const opening = parts.open('shared-part');
    await settled();
    http.expectOne('/i18n/shared-part/fr.json').flush(OPENED.fr);
    await opening;

    worded = { 'screen:shared-part': { 'often.every': 'Chaque période' } };
    const refreshing = TestBed.inject(TextsOverlay).refresh();
    await settled();
    http.expectOne('/i18n/fr.json').flush(ROOT.fr);
    await settled();
    http.expectOne('/i18n/shared-part/fr.json').flush(OPENED.fr);
    await refreshing;
    await settled();

    expect(root.instant('often.every', { every: 2 })).toBe('Chaque période');
  });
});
