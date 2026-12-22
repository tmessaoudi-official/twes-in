// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { provideTranslateService, TranslateService } from '@ngx-translate/core';
import { FormatFacade } from '../i18n/format-facade';
import { figuresIn } from '../testing/format';
import { FileSizePipe } from './file-size-pipe';

describe('FileSizePipe', () => {
  function pipe(): FileSizePipe {
    TestBed.configureTestingModule({
      providers: [
        FileSizePipe,
        provideTranslateService({ lang: 'fr' }),
        { provide: FormatFacade, useValue: figuresIn() },
      ],
    });
    TestBed.inject(TranslateService).setTranslation('fr', {
      form: { file: { kb: '{{count}} Ko', mb: '{{count}} Mo' } },
    });
    return TestBed.inject(FileSizePipe);
  }

  it('says a size in the language’s unit, never « 0 » for a file that holds something', () => {
    const size = pipe();

    expect(size.transform(1)).toMatch(/^1\sKo$/);
    expect(size.transform(2048)).toMatch(/^2\sKo$/);
    expect(size.transform(1024 * 1024 - 1)).toMatch(/^1024\sKo$/);
  });

  it('writes the tenth of a large one with the reader’s decimal mark, and a whole one without it', () => {
    const size = pipe();

    expect(size.transform(1024 * 1024)).toMatch(/^1\sMo$/);
    expect(size.transform(1.5 * 1024 * 1024)).toMatch(/^1,5\sMo$/);
  });
});
