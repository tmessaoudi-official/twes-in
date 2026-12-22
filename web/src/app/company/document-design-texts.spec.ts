// SPDX-License-Identifier: AGPL-3.0-or-later
import ar from '../../../public/i18n/ar.json';
import en from '../../../public/i18n/en.json';
import fr from '../../../public/i18n/fr.json';
import arSettings from '../../../public/i18n/settings/ar.json';
import enSettings from '../../../public/i18n/settings/en.json';
import frSettings from '../../../public/i18n/settings/fr.json';

describe('the watermark’s copies kept together', () => {
  // The word's own turn is a setting beside this one, level included: a choice naming an angle would contradict it.
  it.each([
    ['fr', frSettings, 'diagonale'],
    ['en', enSettings, 'diagonal'],
    ['ar', arSettings, 'القطر'],
  ] as const)('are named by where they sit, never by an angle, in %s', (_tag, texts, angle) => {
    const { grouped } = texts.settings.choices.document.watermark_spread;
    expect(grouped).not.toBe('');
    expect(grouped).not.toContain(angle);
  });
});

/**
 * The design page says which documents a change reaches, and names the setting that keeps a copy's look by its label
 * as the settings page writes it: a label reworded there would leave the page pointing at a switch nobody finds.
 */
describe('the document design page’s introduction', () => {
  const languages = [
    { tag: 'fr', intro: fr.documents.intro, label: frSettings.settings.document.look_as_issued },
    { tag: 'en', intro: en.documents.intro, label: enSettings.settings.document.look_as_issued },
    { tag: 'ar', intro: ar.documents.intro, label: arSettings.settings.document.look_as_issued },
  ];

  for (const { tag, intro, label } of languages) {
    it(`names the copies’ setting by its label, in ${tag}`, () => {
      // The label's own parenthesis says what « off » means; the introduction quotes the switch, not the explanation.
      const named = label.replace(/\s*\(.*\)$/u, '');
      expect(named).not.toBe('');
      expect(intro).toContain(named);
    });
  }
});
