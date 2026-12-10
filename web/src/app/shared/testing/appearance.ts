// SPDX-License-Identifier: AGPL-3.0-or-later

import { type Provider, signal } from '@angular/core';
import { LanguageFacade } from '../i18n/language-facade';
import { DEFAULT_LANGUAGE } from '../i18n/languages';
import { ThemeFacade } from '../theme/theme-facade';

/**
 * For a spec rendering a page that carries the language, scheme and text-size menus (every signed-out page) but tests
 * none of them: both facades stand still in the catalogue's default language, Automatique and the normal size, so
 * the page needs no settings port.
 */
export function provideStillAppearance(): Provider[] {
  return [
    {
      provide: ThemeFacade,
      useValue: {
        preference: signal('auto'),
        setScheme: () => undefined,
        textSize: signal('100'),
        setTextSize: () => undefined,
      },
    },
    {
      provide: LanguageFacade,
      useValue: { current: signal(DEFAULT_LANGUAGE), use: async () => undefined },
    },
  ];
}
