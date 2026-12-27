// SPDX-License-Identifier: AGPL-3.0-or-later

import { typedText } from '../form/typed-text';

/** A decimal as the API writes one: an optional minus, digits, then optional decimals. */
const DECIMAL = /^-?\d+(?:\.\d+)?$/;
const DAY = /^(\d{4})-(\d{2})-(\d{2})$/;
const MOMENT = /^\d{4}-\d{2}-\d{2}T/;
/** A locale whose parts alone are read, so only its Latin digits and Gregorian calendar matter, never its language. */
const DIGIT_PARTS = 'en-CA'; // language-literal: its parts are numbers, not words in a language

/**
 * How a person chose to see days and figures (docs/SPEC.md § 7, 2026-09-25 12:45, row 130), whatever the language:
 * `auto` writes them as the locale does, which is what everything showed before the choice existed.
 */
export const DATE_FORMATS = ['auto', 'dmy', 'mdy', 'ymd', 'dmy-dots'] as const;
export type DateFormat = (typeof DATE_FORMATS)[number];
export const NUMBER_FORMATS = ['auto', 'space-comma', 'dot-comma', 'comma-dot'] as const;
export type NumberStyle = (typeof NUMBER_FORMATS)[number];

/** Each chosen number style's thousands and decimal separators; the space is ICU's narrow no-break one, as French. */
const NUMBER_STYLES: Readonly<Record<Exclude<NumberStyle, 'auto'>, readonly [string, string]>> = {
  'space-comma': ['\u202f', ','],
  'dot-comma': ['.', ','],
  'comma-dot': [',', '.'],
};

/**
 * An amount as the API takes it and a form control holds it: at the currency's scale, and finer only when the value
 * itself is ("0.0045" per unit). Nothing is rounded here; the API computes every figure, and trailing zeros past the
 * scale are dropped. The field shows it through `decimalShown`.
 */
export function atScale(value: string, scale: number): string {
  const [units = '', decimals = ''] = value.split('.');
  const significant = decimals.replace(/0+$/, '');
  const shown =
    significant.length > scale ? significant : decimals.slice(0, scale).padEnd(scale, '0');
  return shown === '' ? units : `${units}.${shown}`;
}

/**
 * A quantity or a rate without the zeros the API pads it with, « 2.000 » as « 2 », as a form control holds it: a unit
 * counting no decimals takes it back. A person reads one through `FormatFacade.quantity` or the `quantity` pipe.
 */
export function plainDecimal(value: string): string {
  return atScale(value, 0);
}

/**
 * The decimals of a currency, CLDR's as the API's `IntlCurrencyScales`: three for the dinar, two for the euro, whatever
 * the language, so none is named. Null for no currency.
 */
export function currencyScale(currency: string | undefined): number | null {
  if (currency === undefined) return null;
  const style = new Intl.NumberFormat(undefined, { style: 'currency', currency });
  return style.resolvedOptions().maximumFractionDigits ?? null;
}

/** How many decimals a quantity carries once the zeros the API pads it with are left out: none for « 2.000 ». */
export function decimalsOf(value: string): number {
  return (plainDecimal(value).split('.')[1] ?? '').length;
}

/**
 * A decimal field's text for the API's value: the locale's decimal separator and nothing else, never grouped, so
 * "890.000" shows "890,000" in French and a typed "1,234" can never mean a thousand (docs/SPEC.md § 7, 2026-09-19).
 * What is not a decimal shows as it came.
 */
export function decimalShown(value: string, locale: string, style: NumberStyle = 'auto'): string {
  return DECIMAL.test(value) ? value.replace('.', numberFormat(locale, style).decimal) : value;
}

/**
 * What a person typed in a decimal field, as the API reads it: a comma or a point; anything else is left to refuse. The
 * ends go as `typedText` takes them, the zero-width and direction marks a paste brings included.
 */
export function decimalTyped(text: string): string {
  const trimmed = typedText(text);
  return /^-?\d+,\d+$/.test(trimmed) ? trimmed.replace(',', '.') : trimmed;
}

/**
 * An amount as a person reads it: at the currency's scale as `atScale` has it, grouped and punctuated as the locale
 * does ("2 975,000" in fr-TN). The digits stay the API's own string and never pass through a float, so no figure
 * changes on the way. A scale not known yet keeps the decimals as they came; what is not a decimal shows as it came.
 */
export function formatAmount(
  value: string,
  scale: number | null,
  locale: string,
  style: NumberStyle = 'auto',
): string {
  if (!DECIMAL.test(value)) return value;
  const negative = value.startsWith('-');
  const unsigned = negative ? value.slice(1) : value;
  const [integer = '0', fraction] = (scale === null ? unsigned : atScale(unsigned, scale)).split(
    '.',
  );
  const { group, decimal, minus } = numberFormat(locale, style);
  const shown = `${group(integer)}${fraction === undefined ? '' : decimal + fraction}`;
  return negative ? `${minus}${shown}` : shown;
}

/** What a signed figure is: a percentage (« +6,2 % ») or a plain figure in the screen's number format (« −3,100 »). */
export type SignedUnit = 'percent' | 'figure';

/**
 * A change as a person reads it, its sign always written: an explicit « + », a true minus (U+2212), none for no change,
 * decided after rounding so « −0,04 » at one decimal reads « 0,0 », never « −0,0 ». The digits are the decimal string's
 * own, rounded half away from zero at the scale without a float; a percentage takes the language's percent sign and
 * spacing. The language's direction marks are kept, as an amount keeps them, so a figure handed to a sentence keeps
 * its sign on its left in Arabic; a template still draws it in `<bdi dir="ltr">`. What is not a decimal shows as it came.
 */
export function formatSigned(
  value: string,
  scale: number,
  locale: string,
  style: NumberStyle = 'auto',
  unit: SignedUnit = 'percent',
): string {
  if (!DECIMAL.test(value)) return value;
  const { negative, digits } = roundedAt(value, scale);
  const shown = formatAmount(digits, scale, locale, style);
  const { prefix, suffix } =
    unit === 'percent' ? percentAffixes(locale) : { prefix: '', suffix: '' };
  const figure = `${prefix}${shown}${suffix}`;
  if (/^0+(?:\.0+)?$/.test(digits)) return figure;
  const marks = numberFormat(locale).minus.replace(/[-\u2212]/g, '');
  return `${marks}${negative ? '\u2212' : '+'}${figure}`;
}

/**
 * A percentage as a person reads it, with the sign and the spacing of the language (« 19 % », « 19% »): its own
 * decimals, none added and none rounded, but those of a scale when one is given. What is not a decimal shows as it came.
 */
export function formatPercent(
  value: string,
  locale: string,
  style: NumberStyle = 'auto',
  scale = 0,
): string {
  if (!DECIMAL.test(value)) return value;
  const { prefix, suffix } = percentAffixes(locale);
  const shown = formatAmount(value, scale, locale, style);
  return `${prefix}${shown}${suffix}`;
}

/** A decimal string rounded half away from zero at the scale, its sign apart: digits and BigInt, never a float. */
function roundedAt(value: string, scale: number): { negative: boolean; digits: string } {
  const negative = value.startsWith('-');
  const [integer = '0', fraction = ''] = (negative ? value.slice(1) : value).split('.');
  let units = BigInt(integer + fraction.padEnd(scale, '0').slice(0, scale));
  if ((fraction[scale] ?? '0') >= '5') units += 1n;
  const written = units.toString().padStart(scale + 1, '0');
  const digits = scale === 0 ? written : `${written.slice(0, -scale)}.${written.slice(-scale)}`;
  return { negative, digits };
}

const percentForms = new Map<string, { prefix: string; suffix: string }>();

/** What a language writes around a percentage's digits (« 6,2 % », « 6.2% »), read once from its own format. */
function percentAffixes(locale: string): { prefix: string; suffix: string } {
  let known = percentForms.get(locale);
  if (known === undefined) {
    const parts = new Intl.NumberFormat(locale, { style: 'percent' }).formatToParts(0.5);
    const first = parts.findIndex((part) => part.type === 'integer');
    const last = parts.map((part) => part.type).lastIndexOf('integer');
    known = {
      prefix: parts
        .slice(0, first)
        .map((part) => part.value)
        .join(''),
      suffix: parts
        .slice(last + 1)
        .map((part) => part.value)
        .join(''),
    };
    percentForms.set(locale, known);
  }
  return known;
}

interface NumberFormat {
  /** The integer part's digits, grouped. */
  group: (digits: string) => string;
  decimal: string;
  minus: string;
}

const numberFormats = new Map<string, NumberFormat>();

/**
 * A locale's number format and its glyphs, or a chosen style's, built once: a list re-renders every amount on each
 * change detection.
 */
function numberFormat(locale: string, style: NumberStyle = 'auto'): NumberFormat {
  if (style !== 'auto') {
    const [thousands, decimal] = NUMBER_STYLES[style];
    // The separators are chosen, the sign is the language's: a language read right to left writes a mark before it.
    return {
      group: (digits) => digits.replace(/\B(?=(\d{3})+(?!\d))/g, thousands),
      decimal,
      minus: numberFormat(locale).minus,
    };
  }
  let known = numberFormats.get(locale);
  if (known === undefined) {
    const numbers = new Intl.NumberFormat(locale);
    const parts = numbers.formatToParts(-1.5);
    known = {
      group: (digits) => numbers.format(BigInt(digits)),
      decimal: parts.find((part) => part.type === 'decimal')?.value ?? '.',
      // Everything before the digits: the sign, and in a language read right to left the left-to-right mark that keeps
      // the sign on the figure's left.
      minus: parts
        .slice(
          0,
          parts.findIndex((part) => part.type === 'integer'),
        )
        .map((part) => part.value)
        .join(''),
    };
    numberFormats.set(locale, known);
  }
  return known;
}

/** A day's two-digit parts in a chosen order. */
function dayInOrder(
  year: string,
  month: string,
  day: string,
  style: Exclude<DateFormat, 'auto'>,
): string {
  switch (style) {
    case 'dmy':
      return `${day}/${month}/${year}`;
    case 'mdy':
      return `${month}/${day}/${year}`;
    case 'ymd':
      return `${year}-${month}-${day}`;
    case 'dmy-dots':
      return `${day}.${month}.${year}`;
  }
}

/**
 * A calendar day ("2026-09-05") as the locale writes it, "05/09/2026" in French; a moment as the day it falls on in a
 * time zone, the viewer's when none is given, as `formatMoment` reads it; what is neither shows as it came.
 */
export function formatDay(
  value: string,
  locale: string,
  style: DateFormat = 'auto',
  timeZone?: string,
): string {
  if (MOMENT.test(value) && !Number.isNaN(new Date(value).getTime())) {
    const zone = timeZone ?? new Intl.DateTimeFormat().resolvedOptions().timeZone;
    return formatDay(dayKey(value, zone), locale, style);
  }
  const match = DAY.exec(value);
  if (match === null) return value;
  const [year, month, day] = [Number(match[1]), Number(match[2]), Number(match[3])];
  const date = new Date(Date.UTC(year, month - 1, day));
  if (date.getUTCMonth() !== month - 1 || date.getUTCDate() !== day) return value;
  if (style !== 'auto') return dayInOrder(match[1]!, match[2]!, match[3]!, style);
  return new Intl.DateTimeFormat(locale, {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    timeZone: 'UTC',
  }).format(date);
}

type DayOrder = 'dmy' | 'mdy' | 'ymd';

/** The order a style writes a day in; « auto » is the locale's own, which the platform's formatter tells. */
function dayOrder(locale: string, style: DateFormat): DayOrder {
  if (style === 'dmy-dots') return 'dmy';
  if (style !== 'auto') return style;
  const letters = new Intl.DateTimeFormat(locale, { timeZone: 'UTC' })
    .formatToParts(new Date(Date.UTC(2026, 2, 4)))
    .flatMap((part) =>
      part.type === 'day'
        ? ['d']
        : part.type === 'month'
          ? ['m']
          : part.type === 'year'
            ? ['y']
            : [],
    )
    .join('');
  return letters === 'mdy' || letters === 'ymd' ? letters : 'dmy';
}

/**
 * A day a person typed, as the API writes it ("2026-09-05"), or null where it is not one. The order is the chosen
 * format's (the locale's for « auto »); any separator is taken, a day or month may lack its zero, the year has four
 * digits, and a day that starts with a four-digit year is read as year-first whatever the style, so a pasted ISO day
 * is never taken for another. An impossible date is refused, never rolled over into the next month. The invisible marks
 * a language read right to left writes inside a day go first, so the field takes back what it showed.
 */
export function parseDay(text: string, locale: string, style: DateFormat = 'auto'): string | null {
  const parts = typedText(text.replace(/\p{Cf}/gu, '')).split(/[\s/.-]+/);
  if (parts.length !== 3 || parts.some((part) => !/^\d{1,4}$/.test(part))) return null;
  const order = parts[0]!.length === 4 ? 'ymd' : dayOrder(locale, style);
  const byLetter: Record<string, string> = {};
  for (const [index, letter] of [...order].entries()) byLetter[letter] = parts[index]!;
  if (byLetter['y']!.length !== 4) return null;
  const [year, month, day] = [Number(byLetter['y']), Number(byLetter['m']), Number(byLetter['d'])];
  const date = new Date(Date.UTC(year, month - 1, day));
  // A month or day past its end rolls into the next year or month, so the year and day comparisons refuse both.
  if (date.getUTCFullYear() !== year || date.getUTCDate() !== day) return null;
  const two = (value: number): string => String(value).padStart(2, '0');
  return `${String(year).padStart(4, '0')}-${two(month)}-${two(day)}`;
}

/**
 * Whether a text is an ISO day the calendar holds, « 2026-02-28 » and not « 2026-02-31 »: its shape alone says nothing of
 * the second, which a date then rolls into the next month.
 */
export function isIsoDay(text: string): boolean {
  return DAY.test(text) && parseDay(text, DIGIT_PARTS) === text;
}

/** A calendar day written out in full, "mercredi 16 septembre 2026" in French; what is not a day shows as it came. */
export function formatLongDay(value: string, locale: string): string {
  return formatDayParts(value, locale, {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  });
}

/** The month of a calendar day, named in full ("September"), or short ("sept.") for a chart's axis. */
export function formatMonth(
  value: string,
  locale: string,
  width: 'long' | 'short' = 'long',
): string {
  return formatDayParts(value, locale, { month: width });
}

/** A month of a year, `YYYY-MM`, named in full ("septembre 2026"); what is not one shows as it came. */
export function formatYearMonth(value: string, locale: string): string {
  if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(value)) return value;
  return formatDayParts(`${value}-01`, locale, { month: 'long', year: 'numeric' });
}

function formatDayParts(value: string, locale: string, parts: Intl.DateTimeFormatOptions): string {
  const match = DAY.exec(value);
  if (match === null) return value;
  const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3])));
  return new Intl.DateTimeFormat(locale, { ...parts, timeZone: 'UTC' }).format(date);
}

/**
 * A moment (an ISO date-time) as its day and a 24-hour time in a time zone, the viewer's when none is given; what is
 * not a moment shows as it came.
 */
export function formatMoment(
  value: string,
  locale: string,
  timeZone?: string,
  style: DateFormat = 'auto',
): string {
  const date = new Date(value);
  if (!MOMENT.test(value) || Number.isNaN(date.getTime())) return value;
  if (style !== 'auto') {
    const parts = new Intl.DateTimeFormat(DIGIT_PARTS, {
      day: '2-digit',
      month: '2-digit',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
      hourCycle: 'h23',
      ...(timeZone === undefined ? {} : { timeZone }),
    }).formatToParts(date);
    const part = (type: Intl.DateTimeFormatPartTypes) =>
      parts.find((candidate) => candidate.type === type)?.value ?? '';
    return `${dayInOrder(part('year'), part('month'), part('day'), style)} ${part('hour')}:${part('minute')}`;
  }
  return new Intl.DateTimeFormat(locale, {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
    ...(timeZone === undefined ? {} : { timeZone }),
  }).format(date);
}

/** A moment's 24-hour time of day in a time zone, the viewer's when none is given; what is not a moment shows as it came. */
export function formatTime(value: string, locale: string, timeZone?: string): string {
  const date = new Date(value);
  if (!MOMENT.test(value) || Number.isNaN(date.getTime())) return value;
  return new Intl.DateTimeFormat(locale, {
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
    ...(timeZone === undefined ? {} : { timeZone }),
  }).format(date);
}

const dayFormats = new Map<string, Intl.DateTimeFormat>();

/** The calendar day ("2026-09-14") a moment falls on in a time zone; what is not a moment comes back as it came. */
export function dayKey(moment: string, timeZone: string): string {
  const date = new Date(moment);
  if (Number.isNaN(date.getTime())) return moment;
  let format = dayFormats.get(timeZone);
  if (format === undefined) {
    format = new Intl.DateTimeFormat(DIGIT_PARTS, {
      timeZone,
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
    });
    dayFormats.set(timeZone, format);
  }
  const parts = format.formatToParts(date);
  const part = (type: Intl.DateTimeFormatPartTypes) =>
    parts.find((candidate) => candidate.type === type)?.value ?? '';
  return `${part('year')}-${part('month')}-${part('day')}`;
}

/**
 * Today in a time zone, as a date field writes it. A date the API takes may be the company's today at the latest, so
 * a person whose own day has already turned (Paris after midnight, a company in Africa/Tunis) must be proposed the
 * company's day and not their browser's, which the API would refuse. The viewer's own day stands in while the company
 * is not known yet, and for a zone that is no zone at all.
 */
export function todayIn(timeZone: string | null | undefined): string {
  const moment = new Date().toISOString();
  const viewer = Intl.DateTimeFormat().resolvedOptions().timeZone;
  if (!timeZone) return dayKey(moment, viewer);
  try {
    return dayKey(moment, timeZone);
  } catch {
    // failure-kept: DateTimeFormat throws a RangeError for a string that is no time zone ("Mars/Olympus").
    return dayKey(moment, viewer);
  }
}

/** Asks for the digits 0 to 9 whatever a country, or an older browser's data, defaults to (`ar-EG` writes others). */
const LATIN_DIGITS = '-u-nu-latn';

/**
 * The locale figures are written in: the interface language for the company's country ("fr-TN"), else the language,
 * always with the Latin digits every document prints and every field takes (docs/i18n/ar-glossary.md).
 */
export function formatLocale(language: string, country: string | null | undefined): string {
  const alone = `${language}${LATIN_DIGITS}`;
  if (!country) return alone;
  try {
    return Intl.getCanonicalLocales(`${language}-${country}${LATIN_DIGITS}`)[0] ?? alone;
  } catch {
    // failure-kept: getCanonicalLocales throws a RangeError for a tag that is no locale at all ("fr-not a country").
    return alone;
  }
}
