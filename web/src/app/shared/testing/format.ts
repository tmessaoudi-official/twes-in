// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  decimalShown,
  formatAmount,
  formatDay,
  formatMoment,
  formatPercent,
  formatSigned,
  type SignedUnit,
} from '../i18n/format';
import type { FormatFacade } from '../i18n/format-facade';

/**
 * How figures and days read in a locale, for a spec whose screen writes them: the real formatters, without the session,
 * the settings and the language `FormatFacade` reads them from. A spec states the figure a person would read.
 */
export function figuresIn(
  locale = 'fr-TN', // language-literal: the specs' own reader, French in Tunisia
): Pick<FormatFacade, 'amount' | 'quantity' | 'percent' | 'day' | 'moment' | 'signed' | 'decimal'> {
  return {
    amount: (value: string, scale: number | null) => formatAmount(value, scale, locale),
    quantity: (value: string) => formatAmount(value, 0, locale),
    percent: (value: string, scale = 0) => formatPercent(value, locale, 'auto', scale),
    day: (value: string) => formatDay(value, locale),
    moment: (value: string, timeZone?: string) => formatMoment(value, locale, timeZone),
    signed: (value: string, scale: number, unit?: SignedUnit) =>
      formatSigned(value, scale, locale, 'auto', unit),
    decimal: (value: string) => decimalShown(value, locale),
  };
}
