// SPDX-License-Identifier: AGPL-3.0-or-later

import ar from '../../../../public/i18n/company-closing/ar.json';
import en from '../../../../public/i18n/company-closing/en.json';
import fr from '../../../../public/i18n/company-closing/fr.json';

declare const process: {
  getBuiltinModule(name: 'fs'): { readFileSync(path: string, encoding: 'utf8'): string };
};
const fs = process.getBuiltinModule('fs');
const FOLDER = 'src/app/company/closing/';

const LANGUAGES = [
  ['fr', fr],
  ['en', en],
  ['ar', ar],
] as const;
const ACTS = ['closing-page.html', 'company-closing.ts'].map(
  (file) =>
    new Set(
      [...fs.readFileSync(FOLDER + file, 'utf8').matchAll(/company\.closing\.[a-z_.]+/g)].map(
        ([key]) => key,
      ),
    ),
);

function textAt(texts: object, key: string): unknown {
  return key
    .split('.')
    .reduce<unknown>(
      (part, name) =>
        typeof part === 'object' && part !== null
          ? (part as Record<string, unknown>)[name]
          : undefined,
      texts,
    );
}

/**
 * Closing the books through a day never opens again, closing the company does for a few days: the two pages share a
 * file of texts, and one heading once written over the other told an accountant their closed period could be reopened.
 */
describe('closing the books and closing the company are two acts', () => {
  it('names no text of one on the page of the other', () => {
    const [books, company] = ACTS as [Set<string>, Set<string>];
    expect(books.size).toBeGreaterThan(5);
    expect(company.size).toBeGreaterThan(2);
    expect([...books].filter((key) => company.has(key))).toEqual([]);
  });

  it.each(LANGUAGES)('says in %s what each of them does', (_language, texts) => {
    for (const said of ['title', 'intro', 'close']) {
      const books = textAt(texts, `company.closing.books.${said}`);
      expect(books, said).toBeDefined();
      expect(books, said).not.toBe(textAt(texts, `company.closing.${said}`));
    }
    for (const key of ACTS.flatMap((keys) => [...keys]))
      expect(textAt(texts, key), key).toBeDefined();
  });

  it('tells an accountant that a closed period stays closed', () => {
    expect(textAt(fr, 'company.closing.books.title')).toBe('Clôture des comptes');
    expect(textAt(fr, 'company.closing.books.intro')).toContain('ne se rouvre jamais');
  });
});
