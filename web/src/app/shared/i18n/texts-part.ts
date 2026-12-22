// SPDX-License-Identifier: AGPL-3.0-or-later

import { effect, inject, Injectable, Injector, untracked } from '@angular/core';
import type { CanActivateFn, Route } from '@angular/router';
import {
  provideChildTranslateService,
  provideTranslateCompiler,
  TranslateService,
  type TranslationObject,
} from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { provideOverriddenLoader } from './overridden-loader';
import { PluralCompiler } from './plural-compiler';
import { laid, partTexts, TextOverrides } from './text-overrides';
import { TextsApi } from './texts-api';

/** An opened part's texts in one language: their fetch, and the texts themselves once it answered. */
interface OpenedTexts {
  readonly fetch: Promise<TranslationObject>;
  held?: TranslationObject;
}

/**
 * The texts parts opened so far. A language switch loads each of them in the new language before the language
 * changes, so an opened page never shows its words in the old language beside the rest in the new one.
 */
@Injectable({ providedIn: 'root' })
export class TextsParts {
  private readonly parts = new Set<TranslateService>();
  /** Each page's part by the name of its files, which its wording is read by. */
  private readonly names = new Map<TranslateService, string>();
  private readonly root = inject(TranslateService);
  private readonly api = inject(TextsApi);
  private readonly overrides = inject(TextOverrides);
  private readonly injector = inject(Injector);
  /** The parts opened into the root, by name, each language's texts as fetched. */
  private readonly opened = new Map<string, Map<string, OpenedTexts>>();

  add(part: TranslateService, name: string): void {
    this.parts.add(part);
    this.names.set(part, name);
  }

  /**
   * Opens texts several screens read, and the dialogs over any of them, into the root service: a schedule's words, read
   * on two lists and in a dialog an invoice opens wherever it is shown. Fetched once per language; a language switch
   * fetches them in the new one with the other parts.
   */
  async open(name: string): Promise<void> {
    await this.loaded(this.root);
    const language = this.root.getCurrentLang() ?? this.root.getFallbackLang();
    if (language === null) return;
    await this.fetch(name, language);
    this.share(language);
  }

  /** Once a service has nothing left loading, whether its files came or not. */
  loaded(texts: TranslateService): Promise<void> {
    if (!untracked(texts.isLoading)) return Promise.resolve();
    return new Promise((resolve) => {
      // Untracked: a caller may be an effect itself, which may not create another.
      const watch = untracked(() =>
        effect(
          () => {
            if (texts.isLoading()) return;
            watch.destroy();
            resolve();
          },
          { injector: this.injector },
        ),
      );
    });
  }

  private fetch(name: string, language: string): Promise<TranslationObject> {
    const languages = this.languagesOf(name);
    let texts = languages.get(language);
    if (texts === undefined) {
      texts = this.keep(name, language, this.laidPart(name, language));
      // A failed fetch is not kept, so the next screen that needs the texts asks again.
      const asked = texts;
      asked.fetch.catch(() => {
        if (languages.get(language) === asked) languages.delete(language);
      });
    }
    return texts.fetch;
  }

  private keep(name: string, language: string, fetch: Promise<TranslationObject>): OpenedTexts {
    const texts: OpenedTexts = { fetch };
    void fetch.then(
      (held) => (texts.held = held),
      () => undefined, // failure-kept: whoever asked is told by the same promise.
    );
    this.languagesOf(name).set(language, texts);
    return texts;
  }

  private languagesOf(name: string): Map<string, OpenedTexts> {
    const languages = this.opened.get(name) ?? new Map<string, OpenedTexts>();
    this.opened.set(name, languages);
    return languages;
  }

  /**
   * Lends every opened part's texts to the root service, which a toast or a dialog translates through: both are drawn
   * from the root injector, never the page's, so a page's own words would otherwise reach them as keys. Only once the
   * root holds the language, or the root would take the part for the whole language and never load its own file. A part
   * still being fetched is lent by whoever waits for it.
   */
  share(language: string): void {
    if (this.root.getTranslations(language) === undefined) return;
    for (const part of this.parts) {
      const texts = part.getTranslations(language);
      if (texts !== undefined) this.root.setCompiledTranslation(language, texts, true);
    }
    for (const languages of this.opened.values()) {
      const texts = languages.get(language)?.held;
      if (texts !== undefined) this.root.setTranslation(language, texts, true);
    }
  }

  /** Every language a part holds, which a new wording is laid over: the one on screen and those switched to before. */
  languages(): readonly string[] {
    return [
      ...new Set([
        ...[...this.parts].flatMap((part) => part.getLangs()),
        ...[...this.opened.values()].flatMap((languages) => [...languages.keys()]),
      ]),
    ];
  }

  /**
   * Fetches again, worded as now in force, every part's texts in a language they hold, and hands back what lays them:
   * another company entered, or a text changed. Nothing on screen moves until it is called, so whoever asked may drop
   * an answer that a later one overtook, and no page shows a key meanwhile.
   */
  async again(language: string): Promise<() => void> {
    // A part still loading may be loading the wording just left: its texts are asked again once it is done.
    await Promise.all([...this.parts].map((part) => this.loaded(part)));
    const [parts, opened] = await Promise.all([
      Promise.all(
        [...this.names]
          .filter(([part]) => part.getTranslations(language) !== undefined)
          .map(async ([part, name]) => ({ part, texts: await this.laidPart(name, language) })),
      ),
      Promise.all(
        [...this.opened]
          .filter(([, languages]) => languages.has(language))
          .map(async ([name]) => ({ name, texts: await this.laidPart(name, language) })),
      ),
    ]);
    return () => {
      for (const { part, texts } of parts) part.setTranslation(language, texts, false);
      for (const { name, texts } of opened) {
        this.keep(name, language, Promise.resolve(texts)).held = texts;
      }
    };
  }

  private async laidPart(name: string, language: string): Promise<TranslationObject> {
    // The wording first: it answers whatever happens, where a file asked for and then left alone would fail unheard.
    const overrides = this.overrides.of(language);
    const texts = await this.api.part(name, language);
    return laid(texts, (await overrides)[partTexts(name)]);
  }

  /** Nothing when every opened part already has the language, so a switch waits no longer than it did without them. */
  load(language: string): Promise<unknown> | undefined {
    const missing = [...this.parts].filter((part) => part.getTranslations(language) === undefined);
    const unopened = [...this.opened].filter(([, languages]) => !languages.has(language));
    return missing.length === 0 && unopened.length === 0
      ? undefined
      : Promise.all([
          ...missing.map((part) => firstValueFrom(part.reloadLang(language))),
          ...unopened.map(([name]) => this.fetch(name, language)),
        ]);
  }
}

/**
 * The route waits for its texts in the current language, so the page never shows a key. Loading them may fail without
 * a word from the translate service: the file is then asked once more, and a second failure refuses the navigation,
 * which `trackNavigation` says; the next visit asks again.
 */
function textsLoaded(name: string): CanActivateFn {
  return async () => {
    const part = inject(TranslateService);
    const parts = inject(TextsParts);
    parts.add(part, name);
    await parts.loaded(part);
    const language = part.getCurrentLang();
    if (language === null) return true;
    if (part.getTranslations(language) === undefined) {
      await firstValueFrom(part.reloadLang(language));
    }
    parts.share(language);
    return true;
  };
}

/** The route waits for texts several screens read, opened into the root (`TextsParts.open`). */
export function textsOpened(name: string): CanActivateFn {
  return () =>
    inject(TextsParts)
      .open(name)
      .then(() => true);
}

/**
 * The texts only one page reads, in `/i18n/<name>/<language>.json` beside the language's own file, loaded when the
 * page is first opened rather than with the file every page waits for (the screen texts budget). ngx-translate's child
 * service: the page's keys first, every other key from the language's file, the language always the root's. The route's
 * own guards come with it, ahead of the texts', so a route reads `...textsPart(name, guard)`: one call, as the routes
 * sit on the first page and its budget.
 */
export function textsPart(
  name: string,
  ...guards: CanActivateFn[]
): Pick<Route, 'providers' | 'canActivate'> {
  return {
    providers: [
      provideChildTranslateService({
        loader: provideOverriddenLoader(`/i18n/${name}/`, partTexts(name)),
        compiler: provideTranslateCompiler(PluralCompiler),
      }),
    ],
    canActivate: [...guards, textsLoaded(name)],
  };
}
