// SPDX-License-Identifier: AGPL-3.0-or-later

import { DestroyRef, effect, inject, Injectable, untracked } from '@angular/core';
import { TranslateLoader, TranslateService, type TranslationObject } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { LiveChanges } from '../realtime/live-changes';
import { Session } from '../session/session';
import { OverriddenLoader } from './overridden-loader';
import { TextOverrides } from './text-overrides';
import { TextsParts } from './texts-part';

/** The kind of live change a text worded otherwise is told by (the API's `OverrideText::ENTITY_TYPE`). */
export const TEXT_CHANGES = 'text';

/**
 * Keeps the screens in the wording in force: a company entered or left, or a text worded otherwise in another tab or by
 * another person, lays the wording again over the language's own file and over every page's part, in every language
 * held and not only the one on screen, since a switch back never fetches what is held. What is shown stays until the
 * new words are all there, and stays if they cannot be fetched. Started with the application.
 */
@Injectable({ providedIn: 'root' })
export class TextsOverlay {
  private readonly root = inject(TranslateService);
  private readonly loader = inject(TranslateLoader);
  private readonly overrides = inject(TextOverrides);
  private readonly parts = inject(TextsParts);
  /** The refresh asked last: an older one, whose answer may be another company's, lays nothing any more. */
  private latest = 0;

  constructor() {
    const session = inject(Session);
    let shown: string | null | undefined;
    effect(() => {
      const company = session.me()?.company?.id ?? null;
      if (shown !== undefined && company !== shown) untracked(() => void this.refresh());
      shown = company;
    });
    const live = inject(LiveChanges);
    const destroyRef = inject(DestroyRef);
    live.on([TEXT_CHANGES], () => void this.refresh(), destroyRef);
    // A wording changed while the connection was away is never said again.
    live.onReconnected(() => void this.refresh(), destroyRef);
  }

  async refresh(): Promise<void> {
    const asked = ++this.latest;
    this.overrides.forget();
    // The language's own file still loading may be loading the wording just left, and would land over the new one.
    await this.parts.loaded(this.root);
    const held = new Set([...this.root.getLangs(), ...this.parts.languages()]);
    await Promise.all([...held].map((language) => this.lay(language, asked)));
  }

  private async lay(language: string, asked: number): Promise<void> {
    try {
      const inRoot = this.root.getTranslations(language) !== undefined;
      const [texts, layParts] = await Promise.all([
        inRoot ? this.shipped(language) : null,
        this.parts.again(language),
      ]);
      if (asked !== this.latest) return;
      // In one go, with nothing awaited between: the root's own file alone would drop the parts lent to it.
      if (texts !== null) this.root.setTranslation(language, texts, false);
      layParts();
      this.parts.share(language);
    } catch {
      // failure-kept: the words on screen stay as they are, and the next change or reconnection asks again.
    }
  }

  private shipped(language: string): Promise<TranslationObject> {
    return this.loader instanceof OverriddenLoader
      ? this.loader.laid(language)
      : firstValueFrom(this.loader.getTranslation(language));
  }
}
