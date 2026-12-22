// SPDX-License-Identifier: AGPL-3.0-or-later
// @ts-check

const { RuleTester } = require('eslint');
const { parser } = require('typescript-eslint');
const rule = require('./answers-in-order.js');

const facade = (/** @type {string} */ body) =>
  `class F { private readonly state = requestState(codeOf); ${body} }`;
const page = (/** @type {string} */ body) => `class P { ${body} }`;
const red = (/** @type {number} */ count) =>
  Array.from({ length: count }, () => ({ messageId: 'late' }));

new RuleTester({ languageOptions: { parser } }).run('answers-in-order', rule, {
  valid: [
    // What shows the answer is handed over, and runs only while it is the one asked for.
    facade(`async load(id) {
      await this.state.read(() => this.open.open(id, () => this.api.get(id), (row) => this.row.set(row)));
    }`),
    // Written before anything is waited for, and a plain mark after.
    facade(
      `async load(id) { this.row.set(id); await this.api.get(id); this.row.set(null); this.failed.set(true); }`,
    ),
    // Said why, on the write, on a statement around it, or on its method.
    facade(`async load() {
      const row = await this.api.get();
      // answer-order: read once for the whole visit
      this.row.set(row);
    }`),
    facade(`async load() {
      const row = await this.api.get();
      // answer-order: read once for the whole visit
      if (row) { this.row.set(row); }
    }`),
    facade(`
      // answer-order: read once for the whole visit
      async load() { this.row.set(await this.api.get()); }
    `),
    // A page's own steps after a save are its specs' to hold.
    page(`async save() { const saved = await this.api.save(); this.typed.set(saved.name); }`),
    page(
      `async load() { await this.reads.take(() => this.api.list(), (rows) => this.rows.set(rows)); }`,
    ),
  ],
  invalid: [
    { code: facade(`async load(id) { this.row.set(await this.api.get(id)); }`), errors: red(1) },
    {
      code: facade(
        `async load(id) { const row = await this.api.get(id); this.row.set(row); this.files.set(row.files); }`,
      ),
      errors: red(2),
    },
    {
      code: facade(`load(id) { this.api.get(id).then((row) => this.row.set(row)); }`),
      errors: red(1),
    },
    {
      code: facade(
        `load(id) { return this.state.read(async () => { this.rows.update(add(await this.api.get(id))); }); }`,
      ),
      errors: red(1),
    },
    // A facade is one by its file too, whatever it keeps its state in.
    {
      code: page(`async load() { const row = await this.api.get(); this.row.set(row); }`),
      filename: 'watch-facade.ts',
      errors: red(1),
    },
    // A reason left empty is none.
    {
      code: facade(`async load() {
        // answer-order:
        this.row.set(await this.api.get());
      }`),
      errors: red(1),
    },
    // Elsewhere, the answer put straight on the screen.
    { code: page(`async load() { this.rows.set(await this.api.list()); }`), errors: red(1) },
  ],
});
