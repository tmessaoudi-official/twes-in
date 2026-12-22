// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateCompiler,
  TranslateLoader,
  TranslateService,
  type TranslationObject,
} from '@ngx-translate/core';
import { firstValueFrom, type Observable, of } from 'rxjs';
import importAr from '../../../public/i18n/import/ar.json';
import importEn from '../../../public/i18n/import/en.json';
import importFr from '../../../public/i18n/import/fr.json';
import { PluralCompiler } from '../shared/i18n/plural-compiler';

// The notes a customers' file leaves on a regime it changes, in the shipped words of each language: the count said in its
// plural form. The import page's own spec reads a fixture, so only this one compiles what a person reads.
const SHIPPED: Record<string, TranslationObject> = { fr: importFr, en: importEn, ar: importAr };

class ShippedLoader implements TranslateLoader {
  getTranslation(lang: string): Observable<TranslationObject> {
    return of(SHIPPED[lang] ?? {});
  }
}

describe('the notes of a regime a customers’ file changes', () => {
  async function said(lang: string, code: string, count: number): Promise<string> {
    TestBed.configureTestingModule({
      providers: [
        provideTranslateService({
          loader: provideTranslateLoader(() => new ShippedLoader()),
          compiler: { provide: TranslateCompiler, useClass: PluralCompiler },
        }),
      ],
    });
    const translate = TestBed.inject(TranslateService);
    await firstValueFrom(translate.use(lang));

    return translate.instant(`import.notes.${code}`, { regime: 'exempt', count }) as string;
  }

  it.each([
    ['fr', 'regime_refuses_drafts', 1, '1 document en cours porte une taxe qu’il exclut'],
    ['fr', 'regime_refuses_drafts', 3, '3 documents en cours portent une taxe qu’il exclut'],
    ['fr', 'regime_leaves_drafts_bare', 1, '1 document en cours ne porte aucune des taxes'],
    ['fr', 'regime_leaves_drafts_bare', 3, '3 documents en cours ne portent aucune des taxes'],
    ['en', 'regime_refuses_drafts', 1, '1 document in progress carries a tax it excludes'],
    ['en', 'regime_leaves_drafts_bare', 3, '3 documents in progress carry none of the taxes'],
    ['ar', 'regime_refuses_drafts', 1, 'وثيقة جارية واحدة تحمل'],
    ['ar', 'regime_refuses_drafts', 2, 'وثيقتان جاريتان تحملان'],
    ['ar', 'regime_leaves_drafts_bare', 3, '3 وثائق جارية'],
  ])('%s, %s, %i: the count in its plural form', async (lang, code, count, words) => {
    const text = await said(lang, code, count);

    expect(text).toContain(words);
    expect(text).toContain('exempt');
    expect(text).not.toContain('{');
  });

  // What follows the count agrees with it too: one draft « sera refusé », and two in Arabic take the dual.
  it.each([
    ['fr', 'regime_refuses_drafts', 1, 'Il sera refusé à l’émission'],
    ['fr', 'regime_refuses_drafts', 1, 'le liste, selon vos droits.'],
    ['fr', 'regime_refuses_drafts', 3, 'Ils seront refusés à l’émission'],
    ['fr', 'regime_refuses_drafts', 3, 'les liste, selon vos droits.'],
    [
      'fr',
      'regime_leaves_drafts_bare',
      1,
      'Il sera émis tel quel, sans elles, tant que vous ne le',
    ],
    [
      'fr',
      'regime_leaves_drafts_bare',
      3,
      'Ils seront émis tels quels, sans elles, tant que vous ne les',
    ],
    ['en', 'regime_refuses_drafts', 1, 'It will be refused at issue while the tax stays on it'],
    ['en', 'regime_refuses_drafts', 3, 'They will be refused at issue while the tax stays on them'],
    ['en', 'regime_leaves_drafts_bare', 1, 'It will be issued as it stands'],
    ['en', 'regime_leaves_drafts_bare', 3, 'They will be issued as they stand'],
    ['ar', 'regime_refuses_drafts', 1, 'سيُرفض إصدارها ما دام عليها'],
    ['ar', 'regime_refuses_drafts', 2, 'سيُرفض إصدارهما ما دام عليهما'],
    ['ar', 'regime_leaves_drafts_bare', 1, 'وثيقة جارية واحدة لا تحمل أيًّا'],
    ['ar', 'regime_leaves_drafts_bare', 2, 'وثيقتان جاريتان لا تحملان أيًّا'],
    ['ar', 'regime_leaves_drafts_bare', 2, 'ستصدران كما هما، دونها، ما لم تعدّلهما'],
    ['ar', 'regime_leaves_drafts_bare', 3, 'ستصدر كما هي، دونها، ما لم تعدّلها'],
  ])('%s, %s, %i: the sentence after it agrees', async (lang, code, count, words) => {
    expect(await said(lang, code, count)).toContain(words);
  });

  // A recurring invoice is no draft: « À surveiller » never lists it, only the copies made of it.
  it.each([
    ['fr', 'regime_refuses_models', 1, '1 facture récurrente porte une taxe qu’il exclut'],
    ['fr', 'regime_refuses_models', 3, '3 factures récurrentes portent une taxe qu’il exclut'],
    ['fr', 'regime_refuses_models', 3, 'liste chaque copie une fois faite'],
    ['fr', 'regime_leaves_models_bare', 1, '1 facture récurrente ne porte aucune des taxes'],
    ['fr', 'regime_leaves_models_bare', 3, '3 factures récurrentes ne portent aucune des taxes'],
    ['en', 'regime_refuses_models', 1, '1 recurring invoice carries a tax it excludes'],
    ['en', 'regime_refuses_models', 3, 'lists each copy once it is made'],
    ['en', 'regime_leaves_models_bare', 3, '3 recurring invoices carry none of the taxes'],
    ['ar', 'regime_refuses_models', 2, 'فاتورتان دوريتان تحملان'],
    ['ar', 'regime_refuses_models', 3, 'تعرض كل نسخة بعد إعدادها'],
    ['ar', 'regime_leaves_models_bare', 1, 'فاتورة دورية واحدة لا تحمل أيًّا'],
    ['ar', 'regime_leaves_models_bare', 2, 'فاتورتان دوريتان لا تحملان أيًّا'],
  ])(
    '%s, %s, %i: the copies to come, told apart from the drafts',
    async (lang, code, count, words) => {
      const text = await said(lang, code, count);

      expect(text).toContain(words);
      expect(text).toContain('exempt');
      expect(text).not.toContain('{');
    },
  );
});
