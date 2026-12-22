// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, inject, input } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
  TranslateService,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { type Words, WordsPipe, wordsOf } from './words';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({ u: { hello: 'Hello {{name}}', plain: 'Plain' }, import: { title: 'Import' } });
  }
}

@Component({
  imports: [WordsPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `{{ said() | words }}`,
})
class Host {
  readonly said = input.required<Words>();
  readonly translate = inject(TranslateService);
}

describe('what a field, a column or a choice is called', () => {
  it.each<[string, Words, string]>([
    ['a key by its text', { label: 'u.plain' }, 'Plain'],
    ['a key with what it names', { label: 'u.hello', labelParams: { name: 'Amel' } }, 'Hello Amel'],
    ['somebody’s own name as it is', { label: 'import', ownWords: true }, 'import'],
  ])('says %s, in a template and in code alike', async (_, words, read) => {
    TestBed.configureTestingModule({
      providers: [
        provideTranslateService({
          lang: 'en',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    });
    const fixture = TestBed.createComponent(Host);
    fixture.componentRef.setInput('said', words);
    await fixture.whenStable();

    expect((fixture.nativeElement as HTMLElement).textContent).toBe(read);
    expect(wordsOf(fixture.componentInstance.translate, words)).toBe(read);
  });
});
