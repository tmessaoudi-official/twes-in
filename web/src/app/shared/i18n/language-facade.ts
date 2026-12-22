// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  DestroyRef,
  DOCUMENT,
  effect,
  inject,
  Injectable,
  InjectionToken,
  Injector,
  signal,
} from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { Feedback } from '../feedback/feedback';
import { LiveChanges } from '../realtime/live-changes';
import { SettingsFacade } from '../settings/settings-facade';
import { type Language, PRESENTATION, SUPPORTED_LANGUAGES } from '../settings/settings-registry';
import { DEFAULT_LANGUAGE, type Direction, directionOf, nameOf } from './languages';
import { TextsParts } from './texts-part';

export { type Language, SUPPORTED_LANGUAGES } from '../settings/settings-registry';

/**
 * Each language named in itself, as a person looks for their own: never a flag, which is a country, and never
 * translated into the current language (docs/SPEC.md § 7, 2026-09-16 review).
 */
export const LANGUAGE_NAMES: Readonly<Record<Language, string>> = Object.fromEntries(
  SUPPORTED_LANGUAGES.map((language) => [language, nameOf(language)]),
);

/** The way a language is written, the catalogue's unless a spec says otherwise. */
export const LANGUAGE_DIRECTION = new InjectionToken<(tag: string) => Direction>(
  'LANGUAGE_DIRECTION',
  {
    providedIn: 'root',
    factory: () => directionOf,
  },
);

export class UnsupportedLanguage extends Error {
  constructor(readonly value: string) {
    super(`The language "${value}" is not one twes-in ships (${SUPPORTED_LANGUAGES.join(', ')}).`);
    this.name = 'UnsupportedLanguage';
  }
}

export function isSupportedLanguage(value: string): value is Language {
  return SUPPORTED_LANGUAGES.includes(value);
}

/**
 * The interface language, remembered as a presentation setting: the browser keeps it before sign-in, the
 * presentation chain after. Switching loads the translations first, then moves the document's `lang` and `dir` with
 * them; both are set from the first language as the facade starts, so a page is never without them.
 */
@Injectable({ providedIn: 'root' })
export class LanguageFacade {
  private readonly translate = inject(TranslateService);
  private readonly document = inject(DOCUMENT);
  private readonly settings = inject(SettingsFacade);
  // Asked only to say a failure: the toasts translate, which would need this facade's service while it is built.
  private readonly injector = inject(Injector);
  private readonly parts = inject(TextsParts);
  private readonly directionOf = inject(LANGUAGE_DIRECTION);
  private readonly chosen = this.settings.value(PRESENTATION.language);
  private readonly currentSignal = signal<Language>(this.initial());
  /** The language being loaded, so a choice is not loaded a second time when its setting echoes back. */
  private target: Language = this.currentSignal();

  readonly current = this.currentSignal.asReadonly();

  constructor() {
    this.mark(this.currentSignal());
    // A language the settings answer later (the account's own, once signed in) is applied as it arrives.
    effect(() => {
      const language = this.chosen();
      if (this.target !== language) {
        // failure-kept: the texts that did not come leave the language on screen, its own words all there.
        this.apply(language).catch(() => undefined);
      }
    });
    // A language whose texts could not be fetched while the connection was away is asked for again once it is back.
    inject(LiveChanges).onReconnected(() => {
      const language = this.chosen();
      if (this.target !== language) this.apply(language).catch(() => undefined); // failure-kept: as above.
    }, inject(DestroyRef));
  }

  async use(language: string): Promise<void> {
    if (!isSupportedLanguage(language)) {
      throw new UnsupportedLanguage(language);
    }
    this.settings.set(PRESENTATION.language, language);
    try {
      await this.apply(language);
    } catch {
      this.injector
        .get(Feedback)
        .failure('feedback.language_failed', { language: nameOf(language) });
    }
  }

  /**
   * Two changes may be on their way at once, and their files come in any order: the one asked last wins, and an older
   * one stops where it is. A change that fails leaves the language on screen, to be asked for again.
   */
  private async apply(language: Language): Promise<void> {
    this.target = language;
    try {
      const parts = this.parts.load(language);
      if (parts !== undefined) await parts;
      if (this.target !== language) return;
      await firstValueFrom(this.translate.use(language));
    } catch (error) {
      if (this.target === language) this.target = this.currentSignal();
      throw error;
    }
    if (this.target !== language) return;
    this.parts.share(language);
    // answer-order: checked just above.
    this.currentSignal.set(language);
    this.mark(language);
  }

  private mark(language: Language): void {
    this.document.documentElement.lang = language;
    this.document.documentElement.dir = this.directionOf(language);
  }

  private initial(): Language {
    const configured = this.translate.getCurrentLang() ?? '';
    return isSupportedLanguage(configured) ? configured : DEFAULT_LANGUAGE;
  }
}
