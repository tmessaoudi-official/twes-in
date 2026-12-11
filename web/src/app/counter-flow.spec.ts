// SPDX-License-Identifier: AGPL-3.0-or-later

// One counter flow for every customer document, read from the sources so a document added later is held to it too:
// a page drawing a customer document's lines takes a scan onto them as a till does, starts a new document from the
// code a scan card sends (`?scan=`), and opens the customer display; the scan card offers that new document.
// A module, so its names stay its own beside every other spec reading the sources.
export {};

declare const process: {
  getBuiltinModule(name: 'fs'): {
    readFileSync(path: string, encoding: 'utf8'): string;
    readdirSync(path: string, options: { recursive: true }): string[];
  };
};

const fs = process.getBuiltinModule('fs');
// Read from the web project's root, where the suite runs: the spec's own URL is the bundler's, not the disk's.
const app = 'src/app/';
const read = (path: string) => fs.readFileSync(app + path, 'utf8');

/** The lines editors of the documents a customer is given; an order to a vendor is no sale. */
const CUSTOMER_LINES = /<app-(invoice|delivery-note)-lines\b/;

const pages = fs
  .readdirSync(app, { recursive: true })
  .filter((path) => path.endsWith('-page.html') && CUSTOMER_LINES.test(read(path)))
  .map((path) => path.replace(/\.html$/, '.ts'))
  .sort();

/** Where the scan card opens each document new, by its page. */
const NEW_AT: Readonly<Record<string, string>> = {
  'delivery-notes/delivery-note-page.ts': '/delivery-notes/new?scan=',
  'invoices/invoice-page.ts': '/invoices/new?scan=',
  'quotes/quote-page.ts': '/quotes/new?scan=',
};

describe('the counter flow of the customer documents', () => {
  it('is found on every page drawing their lines', () => {
    expect(pages).toEqual(Object.keys(NEW_AT).sort());
  });

  it.each(pages)('%s takes a scan, the scan card’s code and opens the customer display', (path) => {
    const page = read(path);
    expect(page).toMatch(/\bscans\.handle\(\(scan\) => this\.scanned\(scan\)\)/);
    expect(page).toMatch(/\breadonly scan = input<string \| undefined>/);
    expect(page).toMatch(/\bid: 'customer-display'/);
    expect(page).toMatch(/\bthis\.display\.show\(/);
    expect(page).toMatch(/\bthis\.display\.total\(/);
    expect(read('products/scan/product-scan-card.ts')).toContain(
      `url: \`${NEW_AT[path]}\${code}\``,
    );
  });
});
