// SPDX-License-Identifier: AGPL-3.0-or-later
// @ts-check

const { RuleTester } = require('eslint');
const { describe, it } = require('node:test');
const parser = require('typescript-eslint').parser;
const rule = require('./write-ends-at-the-write.js');

RuleTester.describe = describe;
RuleTester.it = it;

/** A facade holding one request state, with these members. */
const facade = (members) => `
class Facade {
  private readonly state = requestState<string>(codeOf);
  ${members}
}`;

const red = (count) => [{ messageId: 'read', data: { count: String(count) } }];

new RuleTester({ languageOptions: { parser } }).run('write-ends-at-the-write', rule, {
  valid: [
    // The reads that follow, where they belong.
    facade(`async save(id) {
      return this.state.write(() => this.api.save(id), {
        reread: async () => { await this.auth.refresh(); this.rows.set(await this.api.list()); },
      });
    }`),
    // One thing waited for, and what it answered kept.
    facade(`async save(call) {
      return this.state.writeAnswer(async () => { const row = await call(); this.row.set(row); return row; });
    }`),
    // What a refusal is read for comes after the write was refused.
    facade(`async save() {
      return this.state.write(async () => {
        try { await this.api.save(); } catch (error) { await this.words(); throw error; }
      });
    }`),
    // A read of several things is no write.
    facade(`async load() {
      await this.state.read(async () => { this.a.set(await this.api.a()); this.b.set(await this.api.b()); });
    }`),
    // Several writes, said.
    facade(`async issue(input) {
      return this.step(async () => {
        // write-steps: saved, then issued: a document never leaves with content other than the one shown
        await this.api.revise(input);
        return this.api.issue();
      });
    }
    private step(call) { return this.state.writeAnswer(call); }`),
    // Another class's write is not this rule's.
    `class Other { save() { return this.files.write(async () => { await this.a(); await this.b(); }); } }`,
  ],
  invalid: [
    {
      code: facade(`async save(id) {
        return this.state.write(async () => { await this.api.save(id); this.rows.set(await this.api.list()); });
      }`),
      errors: red(2),
    },
    {
      // A wrapper handed the write and the read apart.
      code: facade(`private write(call, reload) {
        return this.state.write(async () => { await call(); await reload(); });
      }`),
      errors: red(2),
    },
    {
      // Handed on through a method, or two.
      code: facade(`async pay(id) { return this.dialog(async () => { await this.api.pay(id); return this.api.invoice(id); }); }
      private dialog(call) { return this.step(call); }
      private async step(call) {
        return this.state.writeAnswer(async () => { const row = await call(); this.row.set(row); return row; });
      }`),
      errors: red(2),
    },
    {
      // A read in \`finally\` replaces the refusal too.
      code: facade(`async change(call) {
        return this.state.write(async () => { try { await call(); } finally { this.rows.set(await this.api.list()); } });
      }`),
      errors: red(2),
    },
    {
      code: facade(
        `async save() { return this.state.write(() => this.api.save().then(() => this.api.list())); }`,
      ),
      errors: red(2),
    },
    {
      // A function kept under a name is opened.
      code: facade(`async save() {
        const work = async () => { await this.api.save(); await this.api.list(); };
        return this.state.writeOrRefuse(work, refusalsOf);
      }`),
      errors: red(2),
    },
    {
      // One wrapper for reads and writes hides which it is.
      code: facade(`async set() { return this.run(async () => { await this.api.set(); await this.api.list(); }); }
      private run(work, reading = false) { return reading ? this.state.read(work) : this.state.write(work); }`),
      errors: red(2),
    },
    {
      // A reason left out is no reason.
      code: facade(`async save() {
        return this.state.write(async () => {
          // write-steps:
          await this.api.save(); await this.api.list();
        });
      }`),
      errors: red(2),
    },
    {
      code: facade(`async save() { return this.state.write(this.saving); }`),
      errors: [{ messageId: 'unread' }],
    },
  ],
});
