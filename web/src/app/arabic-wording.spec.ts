// SPDX-License-Identifier: AGPL-3.0-or-later

import { TranslateDefaultParser } from '@ngx-translate/core';
import licensing from '../../public/i18n/licensing/ar.json';
import platform from '../../public/i18n/platform/ar.json';
import records from '../../public/i18n/records/ar.json';
import reports from '../../public/i18n/reports/ar.json';
import schedule from '../../public/i18n/schedule/ar.json';
import stockPlan from '../../public/i18n/stock-plan/ar.json';
import { PluralCompiler } from './shared/i18n/plural-compiler';

// Arabic agrees a counted noun and its predicate with the number, so a sentence is read here as the screen says it,
// count by count: the parity spec only sees that a key exists.
describe('Arabic wording', () => {
  const compiler = new PluralCompiler();
  const parser = new TranslateDefaultParser();
  const say = (text: string, params: Record<string, unknown>): string | undefined =>
    parser.interpolate(compiler.compile(text, 'ar'), params);
  /** A text put into a sentence is isolated from it by two marks the eye does not see. */
  const read = (text: string, params: Record<string, unknown>): string =>
    (say(text, params) ?? '').replace(/[\u2068\u2069]/g, '');

  it('names stock coming in as goods, not as money earned', () => {
    expect(reports.reports.columns.received).toBe('الوارد');
  });

  it('says an overdue bracket without a counted noun that would agree with one number only', () => {
    expect(say(reports.reports.columns.late, { from: 30, to: 60 })).toBe(
      'أيام التأخير: من 30 إلى 60',
    );
    expect(say(reports.reports.columns.late_last, { after: 90 })).toBe('أيام التأخير: أكثر من 90');
  });

  it('says the demo pool bounds for any numbers', () => {
    expect(say(platform.platform.demo.bounds, { min: 1, max: 20 })).toBe('العدد: من 1 إلى 20');
  });

  it('agrees the missing lines and the products to find with their count', () => {
    const nowhere = stockPlan.inventory.plan.search.note_nowhere;
    expect(say(nowhere, { count: 1 })).toBe('سطر واحد غير موجود في المخطط');
    expect(say(nowhere, { count: 2 })).toBe('سطران غير موجودين في المخطط');
    expect(say(nowhere, { count: 5 })).toBe('5 أسطر غير موجودة في المخطط');
    expect(say(nowhere, { count: 11 })).toBe('11 سطرًا غير موجود في المخطط');
    const toFind = stockPlan.inventory.plan.search.lines_title;
    expect(say(toFind, { count: 1 })).toBe('منتج واحد للعثور عليه');
    expect(say(toFind, { count: 2 })).toBe('منتجان للعثور عليهما');
    expect(say(toFind, { count: 5 })).toBe('5 منتجات للعثور عليها');
  });

  it('makes a sentence of every count of the shapes someone else saved', () => {
    const dropped = stockPlan.inventory.plan.draft.dropped;
    for (const count of [0, 1, 2, 5, 11, 100]) {
      expect(say(dropped, { count })).toMatch(/حفظ(ه|هما|ها) شخص آخر في الأثناء\.$/);
    }
  });

  // Friday alone of the seven days is feminine, and the day's name is put in at run time: « يوم » before it carries the
  // gender the ordinal agrees with.
  it('puts the ordinal of a schedule’s weekday on « يوم », whatever the day', () => {
    const every = 'كل 3 أشهر';
    const weekday = 'الجمعة';
    const { on, ordinals } = schedule.schedule;
    expect(read(on.weekday, { every, weekday, ordinal: ordinals['1'] })).toBe(
      'كل 3 أشهر، يوم الجمعة الأول',
    );
    expect(read(on.last_weekday, { every, weekday })).toBe('كل 3 أشهر، يوم الجمعة الأخير');
  });

  it('counts the months of a subscription as its days and its years', () => {
    const { month } = licensing.licensing.periods;
    expect([1, 2, 3, 12, 100].map((count) => say(month, { count }))).toEqual([
      'شهر واحد',
      'شهران',
      '3 أشهر',
      '12 شهرًا',
      '100 شهر',
    ]);
  });

  it('counts the records deleted, put back or merged at once', () => {
    const { deleted_many, restored_many, merged_many } = records.records;
    expect(say(deleted_many, { count: 2 })).toBe('حُذفت بطاقتان.');
    expect(say(deleted_many, { count: 5 })).toBe('حُذفت 5 بطاقات.');
    expect(say(restored_many, { count: 2 })).toBe('أُعيدت بطاقتان.');
    expect(say(restored_many, { count: 11 })).toBe('أُعيدت 11 بطاقةً.');
    expect(read(merged_many, { count: 2, kept: 'س' })).toBe('دُمجت بطاقتان في « س ».');
  });

  // A dual ends in « ـان » where it stands alone and in « ـين » after « في » or « من »; before a noun it loses its last
  // letter, « ـا » or « ـي ». `records.tables` is said after a preposition, `records.recent.subjects` on its own.
  describe('the two forms of a pair', () => {
    const pairs = (texts: Record<string, string>): [string, string][] =>
      Object.entries(texts).map(([name, text]) => [
        name,
        (say(text, { count: 2 }) ?? '').replace(/\p{Mn}/gu, ''),
      ]);
    /** The first word, and the one after « أو », are what the count is of; the words after may agree with it. */
    const heads = (pair: string): string[] =>
      pair.split(' أو ').map((part) => part.split(' ')[0] ?? '');

    it('is the one a preposition asks for, where a sentence says what names a record', () => {
      const said = pairs(records.records.tables);
      expect(said.length).toBeGreaterThan(30);
      expect(
        said.filter(([, pair]) => heads(pair).some((head) => !/(?:ين|ي)$/.test(head))),
      ).toEqual([]);
      expect(said.filter(([, pair]) => /ان(?:\s|$)/.test(pair))).toEqual([]);
    });

    it('is the one that stands alone, in the recently deleted', () => {
      const said = pairs(records.records.recent.subjects);
      expect(said.length).toBeGreaterThan(15);
      expect(
        said.filter(([, pair]) => heads(pair).some((head) => !/(?:ان|ا)$/.test(head))),
      ).toEqual([]);
      expect(said.filter(([, pair]) => /[^\s]{2,}(?:ت|ي)ين(?:\s|$)/.test(pair))).toEqual([]);
    });

    it('is not put after the noun of a merge, whose title names what is merged after a colon', () => {
      const what = say(records.records.recent.subjects.vendor, { count: 2 });
      expect(read(records.records.merge.title, { what })).toBe('دمج: مزوّدان');
    });
  });
});
