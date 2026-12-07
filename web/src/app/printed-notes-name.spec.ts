// SPDX-License-Identifier: AGPL-3.0-or-later
import ar from '../../public/i18n/ar.json';
import en from '../../public/i18n/en.json';
import fr from '../../public/i18n/fr.json';
import arPurchases from '../../public/i18n/purchases/ar.json';
import enPurchases from '../../public/i18n/purchases/en.json';
import frPurchases from '../../public/i18n/purchases/fr.json';

/**
 * One name for the notes a document prints: the invoice, the quote, the delivery note and the order call the field and
 * its section alike, so a person filling one finds the same words on the next. The activity journal names the field so.
 */
describe('the printed notes’ name', () => {
  const languages = [
    { tag: 'fr', texts: fr, purchases: frPurchases.purchases },
    { tag: 'en', texts: en, purchases: enPurchases.purchases },
    { tag: 'ar', texts: ar, purchases: arPurchases.purchases },
  ];

  for (const { tag, texts, purchases } of languages) {
    it(`is the same on every document, in ${tag}`, () => {
      const field = texts.invoices.fields.notesPrinted;
      expect([
        texts.quotes.fields.notesPrinted,
        texts.delivery_notes.fields.remarksPrinted,
        purchases.fields.remarksPrinted,
        texts.activity.field_names.remarksPrinted,
      ]).toEqual([field, field, field, field]);

      const section = texts.invoices.sections.notes;
      expect([
        texts.quotes.sections.notes,
        texts.delivery_notes.sections.remarks,
        purchases.sections.notes,
      ]).toEqual([section, section, section]);
    });
  }
});
