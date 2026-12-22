// SPDX-License-Identifier: AGPL-3.0-or-later

import { Pipe, type PipeTransform } from '@angular/core';
import { TranslatePipe, type TranslateService } from '@ngx-translate/core';

/** What a field, a column or a choice is called: a translation key, or words that are said as they are. */
export interface Words {
  readonly label: string;
  readonly labelParams?: Record<string, unknown> | undefined;
  /**
   * The label is a name somebody gave (a company's own field, its choice, a tax, a group), never a key. Looked up, a
   * name equal to a key of the texts (« import », « documents ») would come back as that whole branch of them.
   */
  readonly ownWords?: boolean | undefined;
}

/** Those words as a person reads them now. */
export function wordsOf(translate: TranslateService, words: Words): string {
  return words.ownWords === true
    ? words.label
    : (translate.instant(words.label, words.labelParams) as string);
}

/** The same in a template: `{{ field | words }}`. Impure, as the translate pipe it extends. */
@Pipe({ name: 'words', pure: false })
export class WordsPipe extends TranslatePipe implements PipeTransform {
  override transform(words: Words): string;
  override transform(words: string): string;
  override transform(words: Words | string): string {
    if (typeof words === 'string') return super.transform(words) as string;
    return words.ownWords === true
      ? words.label
      : (super.transform(words.label, words.labelParams) as string);
  }
}
