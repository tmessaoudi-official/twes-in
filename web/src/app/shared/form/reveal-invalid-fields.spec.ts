// SPDX-License-Identifier: AGPL-3.0-or-later

import { INVALID_FIELDS } from './reveal-invalid';

/**
 * `revealInvalid` puts the cursor in the first wrong field, which it finds by how that field is drawn. A control the
 * app draws in a new way would be refused with no cursor and nothing red: every way the templates draw one is held here.
 */
declare const process: {
  getBuiltinModule(name: 'fs'): {
    readFileSync(path: string, encoding: 'utf8'): string;
    readdirSync(path: string, options: { recursive: true }): string[];
  };
};
const fs = process.getBuiltinModule('fs');

/** Pickers whose value no save checks through a control, or that a page names to `revealInvalid` itself (`missing`). */
const HELD_ELSEWHERE: Readonly<Record<string, string>> = {
  'delivery-notes/delivery-note-page.html': 'the customer, named as missing',
  'invoices/invoice-page.html': 'the customer, named as missing',
  'quotes/quote-page.html': 'the customer, named as missing',
  'price-lists/price-lists-page.html': 'the customer, named as missing',
  'inventory/stock-map-page.html': 'a search',
  'products/scan/product-scan-card.html': 'the product a code goes to, whose button waits for it',
  'shared/documents/add-to-dialog.ts': 'whom a document is for, whose button waits for it',
  'shared/list/list-filter-panel.ts': 'a filter',
};

interface Tag {
  readonly file: string;
  readonly name: string;
  readonly attributes: string;
}

const TAGS: readonly Tag[] = fs
  .readdirSync('src/app', { recursive: true })
  .map((file) => file.replaceAll('\\', '/'))
  .filter((file) => /\.(html|ts)$/.test(file) && !file.endsWith('.spec.ts'))
  .flatMap((file) =>
    [
      ...fs
        .readFileSync(`src/app/${file}`, 'utf8')
        .matchAll(/<([a-z][\w-]*)\b((?:[^>"]|"[^"]*")*)>/g),
    ].map(([, name, attributes]) => ({ file, name: name!, attributes: attributes! })),
  );

describe('the fields a refused save puts the cursor in', () => {
  it('holds every element a form control is drawn on', () => {
    const drawn = TAGS.filter(({ attributes }) =>
      /\bformControlName\b|\[formControl(?:Name)?\]|\[\(?ngModel\)?\]/.test(attributes),
    );
    const known = INVALID_FIELDS.map((selector) => /^[\w-]+/.exec(selector)?.[0]);

    expect(drawn.length).toBeGreaterThan(130);
    expect(
      [...new Set(drawn.map(({ name }) => name))].filter((name) => !known.includes(name)),
    ).toEqual([]);
  });

  it('holds every picker, which carries no control: marked wrong by its page, or named with why it is not', () => {
    const pickers = TAGS.filter(({ name }) => name === 'app-pick-field');
    const unmarked = pickers.filter(({ attributes }) => !attributes.includes('[attr.data-wrong]'));

    expect(pickers.length).toBeGreaterThan(12);
    expect(unmarked.map(({ file }) => file).sort()).toEqual(Object.keys(HELD_ELSEWHERE).sort());
  });

  it('outlines every picker a page says a sentence under: it reads no control to know it is refused', () => {
    const bare = TAGS.filter(
      ({ name, attributes }) => name === 'app-pick-field' && !attributes.includes('[refused]'),
    );

    expect(bare.map(({ file }) => file).sort()).toEqual([
      'inventory/stock-map-page.html',
      'products/scan/product-scan-card.html',
      'shared/documents/add-to-dialog.ts',
      'shared/list/list-filter-panel.ts',
    ]);
  });

  it('outlines a value refused for what its line holds beside it, which Material finds right by itself', () => {
    const beside = TAGS.filter(
      ({ name, attributes }) => name === 'input' && attributes.includes('[attr.data-wrong]'),
    );

    expect(beside.length).toBeGreaterThan(3);
    expect(beside.filter(({ attributes }) => !attributes.includes('[appRefused]'))).toEqual([]);
  });
});
