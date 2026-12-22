// SPDX-License-Identifier: AGPL-3.0-or-later
// @ts-check

const { RuleTester } = require('eslint');
const { describe, it } = require('node:test');
const parser = require('typescript-eslint').parser;
const rule = require('./failures-said-once.js');

RuleTester.describe = describe;
RuleTester.it = it;

const page = (body) => `class Page { ${body} }`;
const errors = [{ messageId: 'twice' }];

new RuleTester({ languageOptions: { parser } }).run('failures-said-once', rule, {
  valid: [
    page(`async save() {
      try { await this.api.save(); } catch (error) {
        if (saidAlready(error)) return;
        this.feedback.failure('x.failed');
      }
    }`),
    page(
      `private refused(error: unknown) { if (!saidAlready(error)) this.feedback.failure('x.failed'); }`,
    ),
    // Nothing was caught, and a catch saying nothing is another rule's.
    page(`async save() { if (!(await this.facade.save())) this.feedback.failure('x.failed'); }`),
    page(`async save() { try { await this.api.save(); } catch { this.failed.set(true); } }`),
    page(`async save() {
      try { await this.copy(); } catch {
        // said-once: the clipboard is the browser's, no request is made
        this.feedback.failure('x.failed');
      }
    }`),
  ],
  invalid: [
    {
      code: page(`async save() {
        try { await this.api.save(); } catch (error) { this.feedback.failure('x.failed'); }
      }`),
      errors,
    },
    {
      code: page(
        `async save() { try { await this.api.save(); } catch { this.feedback.failure('x.failed'); } }`,
      ),
      errors,
    },
    {
      code: page(`private refused(error: unknown) { this.feedback.failure(textOf(error)); }`),
      errors,
    },
    {
      // Asked inside a function of its own, it guards nothing here.
      code: page(`async save() {
        try { await this.api.save(); } catch (error) {
          const later = () => saidAlready(error);
          this.feedback.failure('x.failed');
        }
      }`),
      errors,
    },
    {
      code: page(`async save() {
        try { await this.api.save(); } catch (error) {
          // said-once:
          this.feedback.failure('x.failed');
        }
      }`),
      errors,
    },
  ],
});
