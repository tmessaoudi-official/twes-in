// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  atScale,
  DATE_FORMATS,
  dayKey,
  decimalShown,
  decimalsOf,
  decimalTyped,
  formatAmount,
  formatDay,
  formatLongDay,
  formatMonth,
  formatYearMonth,
  formatLocale,
  formatMoment,
  formatPercent,
  formatSigned,
  formatTime,
  isIsoDay,
  parseDay,
  plainDecimal,
  todayIn,
} from './format';
import { INTERFACE_LANGUAGES } from './languages';

/** ICU groups French thousands with a narrow no-break space; the assertions read it as a space. */
const spaced = (text: string): string => text.replace(/\s/g, ' ');

describe('atScale', () => {
  it('writes an amount the way the API takes it: at the currency scale, and finer only when it is', () => {
    expect(atScale('2525', 3)).toBe('2525.000');
    expect(atScale('2.5000', 3)).toBe('2.500');
    expect(atScale('12.3456', 3)).toBe('12.3456');
    expect(atScale('0.0045', 3)).toBe('0.0045');
    expect(atScale('12.0000', 2)).toBe('12.00');
    expect(atScale('7.0000', 0)).toBe('7');
    expect(atScale('7.5000', 0)).toBe('7.5');
  });
});

describe('a decimal field', () => {
  // docs/SPEC.md § 7, 2026-09-19 21:55: the field shows the screen's decimal separator, never grouped, and takes either.
  it('shows the API value with the locale’s decimal separator and no grouping', () => {
    expect(decimalShown('890.000', 'fr-TN')).toBe('890,000');
    expect(decimalShown('1234567.5', 'fr')).toBe('1234567,5');
    expect(decimalShown('-12.5', 'fr')).toBe('-12,5');
    expect(decimalShown('890.000', 'en-TN')).toBe('890.000');
    expect(decimalShown('42', 'fr')).toBe('42');
  });

  it('shows what is not a decimal as it came', () => {
    expect(decimalShown('', 'fr')).toBe('');
    expect(decimalShown('12,5,3', 'fr')).toBe('12,5,3');
  });

  it('reads a comma or a point as the API’s point, whatever the locale', () => {
    expect(decimalTyped('890,5')).toBe('890.5');
    expect(decimalTyped('890.5')).toBe('890.5');
    expect(decimalTyped(' 12,25 ')).toBe('12.25');
    expect(decimalTyped('')).toBe('');
  });

  // A figure copied from a page or an Arabic keyboard brings a zero-width or direction mark at an end, which
  // String.trim() keeps: the API's TypedText::trimmed takes it, and so does the screen.
  it('reads a figure pasted with an invisible mark at an end as the figure', () => {
    expect(decimalTyped('12,500‎')).toBe('12.500');
    expect(decimalTyped('​12,5')).toBe('12.5');
    expect(decimalTyped('‏ 90.25﻿')).toBe('90.25');
  });

  it('leaves what cannot be a decimal for the pattern to refuse', () => {
    expect(decimalTyped('12,5,3')).toBe('12,5,3');
    expect(decimalTyped('1 234,5')).toBe('1 234,5');
    expect(decimalTyped('abc')).toBe('abc');
  });
});

describe('formatAmount', () => {
  it('groups the thousands and writes the decimals as the locale does, at the currency scale', () => {
    expect(spaced(formatAmount('2975.000', 3, 'fr-TN'))).toBe('2 975,000');
    expect(formatAmount('2975', 3, 'en')).toBe('2,975.000');
    expect(spaced(formatAmount('1234567.5', 2, 'fr'))).toBe('1 234 567,50');
  });

  it('keeps every digit, finer decimals included: nothing goes through a float', () => {
    expect(spaced(formatAmount('9999999999.9999', 4, 'fr-TN'))).toBe('9 999 999 999,9999');
    expect(spaced(formatAmount('90071992547409.93', 3, 'fr-TN'))).toBe('90 071 992 547 409,930');
    expect(spaced(formatAmount('0.0045', 3, 'fr-TN'))).toBe('0,0045');
  });

  it('keeps the decimals as they came when the scale is not known yet', () => {
    expect(formatAmount('1250.5000', null, 'en')).toBe('1,250.5000');
  });

  it('builds the locale’s number format once, however many amounts a list writes', () => {
    const Real = Intl.NumberFormat;
    const built = vi.spyOn(Intl, 'NumberFormat').mockImplementation(function (
      ...args: ConstructorParameters<typeof Intl.NumberFormat>
    ) {
      return new Real(...args);
    });
    try {
      for (let row = 0; row < 50; row++) formatAmount(`${row}.5`, 3, 'ar-TN');
      expect(built.mock.calls.length).toBeLessThanOrEqual(1);
    } finally {
      built.mockRestore();
    }
  });

  it('signs a negative amount', () => {
    expect(spaced(formatAmount('-1250.5', 3, 'fr-TN'))).toBe('-1 250,500');
  });

  // A sign before a figure is a neutral character, which a line read right to left sends to the figure's right: the
  // locale writes a left-to-right mark before it, and an amount keeps that mark whatever separators were chosen.
  it('keeps a negative amount’s sign on the left in a language read right to left', () => {
    expect(formatAmount('-1234.5', 1, 'ar-TN')).toBe('‎-1.234,5');
    expect(formatAmount('-1234.5', 1, 'ar-TN', 'comma-dot')).toBe('‎-1,234.5');
    expect(formatAmount('1234.5', 1, 'ar-TN')).toBe('1.234,5');
    expect(formatAmount('-1234.5', 1, 'fr-TN', 'comma-dot')).toBe('-1,234.5');
  });

  it('shows what is not a decimal as it came', () => {
    expect(formatAmount('abc', 3, 'fr')).toBe('abc');
    expect(formatAmount('', 3, 'fr')).toBe('');
    expect(formatAmount('1e3', 3, 'fr')).toBe('1e3');
  });
});

describe('formatLongDay and formatMonth', () => {
  it('write a day out in full and name its month, whatever the viewer’s time zone', () => {
    expect(formatLongDay('2026-09-16', 'fr-TN')).toMatch(/mercredi 16 septembre 2026/i);
    expect(formatMonth('2026-09-21', 'en')).toBe('September');
    expect(formatMonth('2026-09-01', 'fr-TN', 'short')).toMatch(/^sept/);
    expect(formatLongDay('soon', 'fr')).toBe('soon');
  });

  it('names a month of a year, for a monthly declaration', () => {
    expect(formatYearMonth('2026-09', 'fr-TN')).toBe('septembre 2026');
    expect(formatYearMonth('2026-01', 'en')).toBe('January 2026');
    expect(formatYearMonth('later', 'fr')).toBe('later');
  });
});

describe('formatDay', () => {
  it('writes a calendar day day-first in French and month-first in English, whatever the time zone', () => {
    expect(formatDay('2026-09-05', 'fr-TN')).toBe('05/09/2026');
    expect(formatDay('2026-09-05', 'en')).toBe('09/05/2026');
    expect(formatDay('2026-12-31', 'fr')).toBe('31/12/2026');
  });

  it('shows what is not a day as it came', () => {
    expect(formatDay('soon', 'fr')).toBe('soon');
    expect(formatDay('2026-13-40', 'fr')).toBe('2026-13-40');
  });

  // An invitation's end or a last receipt is a moment the API sends whole: its day is the one it falls on where it is
  // read, never the ISO text the pipe used to hand back.
  it('writes the day a moment falls on in a time zone, in the chosen order too', () => {
    expect(formatDay('2026-10-30T23:30:00+00:00', 'fr', 'auto', 'Africa/Tunis')).toBe('31/10/2026');
    expect(formatDay('2026-10-30T23:30:00+00:00', 'fr', 'auto', 'UTC')).toBe('30/10/2026');
    expect(formatDay('2026-10-30T10:00:00+00:00', 'en', 'ymd', 'UTC')).toBe(
      formatDay('2026-10-30', 'en', 'ymd'),
    );
    expect(formatDay('2026-10-30T10:00:00+00:00', 'fr')).toMatch(/^\d{2}\/\d{2}\/2026$/);
  });
});

describe('parseDay', () => {
  it('reads a typed day in the order the locale writes it, day-first in French and month-first in English', () => {
    expect(parseDay('05/09/2026', 'fr-TN')).toBe('2026-09-05');
    expect(parseDay('09/05/2026', 'en')).toBe('2026-09-05');
    expect(parseDay('2026/09/05', 'ja')).toBe('2026-09-05');
  });

  it('reads a day in the order a chosen format writes it, whatever the locale', () => {
    expect(parseDay('05/09/2026', 'en', 'dmy')).toBe('2026-09-05');
    expect(parseDay('09/05/2026', 'fr', 'mdy')).toBe('2026-09-05');
    expect(parseDay('05.09.2026', 'en', 'dmy-dots')).toBe('2026-09-05');
    expect(parseDay('2026-09-05', 'fr', 'ymd')).toBe('2026-09-05');
  });

  it('takes any separator and a day or month without its zero, and an ISO day in whatever style', () => {
    expect(parseDay('5-9-2026', 'fr')).toBe('2026-09-05');
    expect(parseDay(' 5 9 2026 ', 'fr')).toBe('2026-09-05');
    expect(parseDay('2026-09-05', 'fr', 'dmy')).toBe('2026-09-05');
  });

  it('refuses what is not a day: an impossible date, a two-digit year, words, nothing', () => {
    expect(parseDay('31/02/2026', 'fr')).toBeNull();
    expect(parseDay('05/09/26', 'fr')).toBeNull();
    expect(parseDay('05/09', 'fr')).toBeNull();
    expect(parseDay('demain', 'fr')).toBeNull();
    expect(parseDay('', 'fr')).toBeNull();
    expect(parseDay('0/0/2026', 'fr')).toBeNull();
    expect(parseDay('05/13/2026', 'fr')).toBeNull();
    expect(parseDay('13/12/2026', 'en')).toBeNull();
    expect(parseDay('30/02/2024', 'fr')).toBeNull();
    expect(parseDay('29/02/2024', 'fr')).toBe('2024-02-29');
  });

  it('round-trips with formatDay in every style', () => {
    for (const style of ['auto', 'dmy', 'mdy', 'ymd', 'dmy-dots'] as const) {
      expect(parseDay(formatDay('2026-12-31', 'fr', style), 'fr', style)).toBe('2026-12-31');
      expect(parseDay(formatDay('2026-03-04', 'en', style), 'en', style)).toBe('2026-03-04');
    }
  });

  // Arabic writes a right-to-left mark after the day and after the month, which a person correcting one digit leaves in.
  it('takes back the day it wrote itself in every language of the interface, whatever the company’s country', () => {
    expect(parseDay('05\u200f/09\u200f/2027', 'ar-TN')).toBe('2027-09-05');
    for (const language of INTERFACE_LANGUAGES) {
      for (const country of ['TN', 'FR', 'EG', null]) {
        const locale = formatLocale(language, country);
        for (const style of DATE_FORMATS) {
          expect(
            parseDay(formatDay('2026-09-05', locale, style), locale, style),
            `${locale} ${style}`,
          ).toBe('2026-09-05');
        }
      }
    }
  });
});

describe('formatTime', () => {
  it('writes a moment as its 24-hour time of day in the given time zone', () => {
    expect(formatTime('2026-09-13T22:41:00+00:00', 'fr', 'Africa/Tunis')).toBe('23:41');
    expect(formatTime('not a moment', 'fr')).toBe('not a moment');
  });
});

describe('formatMoment', () => {
  it('writes a moment as its day and a 24-hour time in the given time zone', () => {
    expect(formatMoment('2026-09-13T10:00:00+00:00', 'fr-TN', 'UTC')).toBe('13/09/2026 10:00');
    expect(formatMoment('2026-09-13T22:30:00+00:00', 'fr', 'Africa/Tunis')).toBe(
      '13/09/2026 23:30',
    );
    expect(formatMoment('2026-09-13T10:00:00+00:00', 'en', 'UTC')).toMatch(
      /^09\/13\/2026,? 10:00$/,
    );
  });

  it('shows what is not a moment as it came', () => {
    expect(formatMoment('later', 'fr', 'UTC')).toBe('later');
  });
});

describe('dayKey', () => {
  it('names the calendar day a moment falls on in a time zone', () => {
    // 23:30 in London's winter-free UTC is already half past midnight in Tunis.
    expect(dayKey('2026-09-13T23:30:00+00:00', 'Africa/Tunis')).toBe('2026-09-14');
    expect(dayKey('2026-09-13T23:30:00+00:00', 'UTC')).toBe('2026-09-13');
  });

  it('shows what is not a moment as it came', () => {
    expect(dayKey('someday', 'UTC')).toBe('someday');
  });
});

describe('todayIn', () => {
  // Only Date is faked: a faked setTimeout never fires, and anything awaiting a timer would hang on it.
  const at = (moment: string, body: () => void): void => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date(moment));
    try {
      body();
    } finally {
      vi.useRealTimers();
    }
  };

  it('answers the day in the given zone, which is not the day everywhere', () => {
    // 02:00 UTC is still the 15th in New York, and already the 16th in UTC itself and in Tunis.
    at('2026-09-16T02:00:00Z', () => {
      expect(todayIn('America/New_York')).toBe('2026-09-15');
      expect(todayIn('UTC')).toBe('2026-09-16');
      expect(todayIn('Africa/Tunis')).toBe('2026-09-16');
    });
  });

  it('falls back to the viewer’s own day for a company not read yet, and for a zone that is none', () => {
    at('2026-09-16T02:00:00Z', () => {
      const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
      const viewer = dayKey('2026-09-16T02:00:00Z', zone);
      expect(todayIn(null)).toBe(viewer);
      expect(todayIn(undefined)).toBe(viewer);
      expect(todayIn('')).toBe(viewer);
      expect(todayIn('Mars/Olympus')).toBe(viewer);
    });
  });
});

describe('formatLocale', () => {
  it('pairs the interface language with the company’s country, or keeps the language alone', () => {
    expect(formatLocale('fr', 'TN')).toBe('fr-TN-u-nu-latn');
    expect(formatLocale('en', 'tn')).toBe('en-TN-u-nu-latn');
    expect(formatLocale('fr', null)).toBe('fr-u-nu-latn');
    expect(formatLocale('fr', '')).toBe('fr-u-nu-latn');
    expect(formatLocale('fr', 'not a country')).toBe('fr-u-nu-latn');
  });

  // docs/i18n/ar-glossary.md: digits are the Latin ones. A country, or an older browser's data, may default to others.
  it('always asks for Latin digits, whatever digits the country or the browser defaults to', () => {
    for (const country of ['TN', 'FR', 'EG', null]) {
      const locale = formatLocale('ar', country);
      expect(locale).toMatch(/-u-nu-latn$/);
      const written = [
        formatAmount('2975.5', 2, locale),
        formatSigned('6.2', 1, locale),
        decimalShown('890.5', locale),
        formatDay('2026-09-05', locale),
        formatLongDay('2026-09-05', locale),
        formatMoment('2026-09-05T10:20:00+00:00', locale, 'UTC'),
        formatTime('2026-09-05T10:20:00+00:00', locale, 'UTC'),
      ];
      for (const text of written) expect(text, locale).not.toMatch(/[^\P{Nd}0-9]/u);
      expect(decimalTyped(decimalShown('890.5', locale))).toBe('890.5');
    }
  });
});

// docs/SPEC.md § 7, 2026-09-25 12:45, row 130: a date and a number format chosen, whatever the language.
describe('a chosen format', () => {
  it('groups and punctuates an amount as chosen, and follows the locale when the choice is auto', () => {
    expect(formatAmount('2975.5', 3, 'en', 'space-comma')).toBe('2 975,500');
    expect(formatAmount('-1234567', 2, 'fr', 'dot-comma')).toBe('-1.234.567,00');
    expect(formatAmount('2975', 3, 'fr-TN', 'comma-dot')).toBe('2,975.000');
    expect(formatAmount('12', 3, 'fr', 'comma-dot')).toBe('12.000');
    expect(formatAmount('2975', 3, 'en', 'auto')).toBe(formatAmount('2975', 3, 'en'));
  });

  it('shows a decimal field with the chosen separator, still never grouped', () => {
    expect(decimalShown('1234.5', 'fr', 'comma-dot')).toBe('1234.5');
    expect(decimalShown('1234.5', 'en', 'space-comma')).toBe('1234,5');
    expect(decimalShown('1234.5', 'en', 'dot-comma')).toBe('1234,5');
    expect(decimalShown('1234.5', 'fr', 'auto')).toBe('1234,5');
  });

  it('writes a day in the chosen order, and as the locale does when the choice is auto', () => {
    expect(formatDay('2026-09-05', 'en', 'dmy')).toBe('05/09/2026');
    expect(formatDay('2026-09-05', 'fr', 'mdy')).toBe('09/05/2026');
    expect(formatDay('2026-09-05', 'fr', 'ymd')).toBe('2026-09-05');
    expect(formatDay('2026-09-05', 'fr', 'dmy-dots')).toBe('05.09.2026');
    expect(formatDay('2026-09-05', 'en', 'auto')).toBe('09/05/2026');
    expect(formatDay('2026-02-30', 'fr', 'ymd')).toBe('2026-02-30');
  });

  it('writes a moment’s day in the chosen order, its time in the given time zone', () => {
    const moment = '2026-09-13T22:30:00+00:00';
    expect(formatMoment(moment, 'en', 'Africa/Tunis', 'ymd')).toBe('2026-09-13 23:30');
    expect(formatMoment(moment, 'fr', 'Asia/Tokyo', 'dmy-dots')).toBe('14.09.2026 07:30');
    expect(formatMoment(moment, 'fr', 'UTC', 'auto')).toBe(formatMoment(moment, 'fr', 'UTC'));
  });
});

describe('plainDecimal and decimalsOf', () => {
  it('leaves out the zeros the API pads a quantity with, and nothing else', () => {
    expect(plainDecimal('2.000')).toBe('2');
    expect(plainDecimal('2.5000')).toBe('2.5');
    expect(plainDecimal('0.050')).toBe('0.05');
    expect(plainDecimal('100')).toBe('100');
    expect(plainDecimal('-3.200')).toBe('-3.2');
    expect(plainDecimal('')).toBe('');
  });

  it('counts the decimals a quantity carries', () => {
    expect(decimalsOf('2.000')).toBe(0);
    expect(decimalsOf('0.250')).toBe(2);
    expect(decimalsOf('12')).toBe(0);
  });
});

describe('formatPercent', () => {
  it('writes the sign and the spacing of the language, the figure at its own decimals', () => {
    expect(spaced(formatPercent('19.000', 'fr-TN'))).toBe('19 %');
    expect(spaced(formatPercent('5.500', 'fr-TN'))).toBe('5,5 %');
    expect(formatPercent('5.500', 'en-TN')).toBe('5.5%');
    expect(formatPercent('5.500', 'fr-TN', 'comma-dot')).toMatch(/^5\.5\s%$/);
  });

  it('keeps the decimals of a scale when one is given', () => {
    expect(spaced(formatPercent('30', 'fr-TN', 'auto', 2))).toBe('30,00 %');
  });

  it('shows what is not a decimal as it came', () => {
    expect(formatPercent('—', 'fr-TN')).toBe('—');
  });
});

describe('formatSigned', () => {
  it('prints the sign of a change before it, a true minus or an explicit plus, in the language’s percent', () => {
    expect(spaced(formatSigned('6.2', 1, 'fr-TN', 'auto', 'percent'))).toBe('+6,2 %');
    expect(spaced(formatSigned('-3.1', 1, 'fr-TN', 'auto', 'percent'))).toBe('\u22123,1 %');
    expect(formatSigned('6.2', 1, 'en-TN', 'auto', 'percent')).toBe('+6.2%');
    expect(formatSigned('-3.1', 1, 'en-TN', 'auto', 'percent')).toBe('\u22123.1%');
  });

  // The language's marks are kept, as an amount keeps them: the sign stays on the figure's left even where no <bdi>
  // can hold it, a figure handed to a sentence.
  it('keeps the sign and the percent in place in a language read right to left', () => {
    expect(formatSigned('6.2', 1, 'ar-TN', 'auto', 'percent')).toBe('\u200e+6,2\u200e%\u200e');
    expect(formatSigned('-3.1', 1, 'ar-TN', 'auto', 'percent')).toBe(
      '\u200e\u22123,1\u200e%\u200e',
    );
  });

  it('writes a plain figure without a percent, grouped as an amount is', () => {
    expect(spaced(formatSigned('-1250.5', 3, 'fr-TN', 'auto', 'figure'))).toBe('\u22121 250,500');
    expect(formatSigned('1250.5', 3, 'fr-TN', 'comma-dot', 'figure')).toBe('+1,250.500');
  });

  it('rounds the decimal string half away from zero at the scale, the sign decided after', () => {
    expect(formatSigned('6.25', 1, 'en', 'auto', 'percent')).toBe('+6.3%');
    expect(formatSigned('-6.25', 1, 'en', 'auto', 'percent')).toBe('\u22126.3%');
    expect(formatSigned('9.96', 1, 'en', 'auto', 'percent')).toBe('+10.0%');
    expect(formatSigned('-0.04', 1, 'en', 'auto', 'percent')).toBe('0.0%');
  });

  it('gives no sign to no change', () => {
    expect(spaced(formatSigned('0', 1, 'fr-TN', 'auto', 'percent'))).toBe('0,0 %');
    expect(formatSigned('-0.000', 0, 'en', 'auto', 'figure')).toBe('0');
  });

  it('shows what is not a decimal as it came', () => {
    expect(formatSigned('abc', 1, 'fr', 'auto', 'percent')).toBe('abc');
    expect(formatSigned('', 1, 'fr', 'auto', 'percent')).toBe('');
  });
});

describe('isIsoDay', () => {
  it.each([
    ['2026-02-28', true],
    ['2028-02-29', true],
    ['2026-02-29', false],
    ['2026-02-31', false],
    ['2026-13-01', false],
    ['28/02/2026', false],
    ['', false],
  ])('reads « %s » as a day the calendar holds: %s', (text, held) => {
    expect(isIsoDay(text)).toBe(held);
  });
});
