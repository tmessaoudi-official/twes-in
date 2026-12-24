// SPDX-License-Identifier: AGPL-3.0-or-later
// @ts-check

// What eslint.config.js holds shared/ to, asked of the configuration itself: a glob left out of one of its blocks
// switches the layering rule off for the files it names, and no file breaking it says so.
const assert = require('node:assert/strict');
const path = require('node:path');
const { describe, it } = require('node:test');
const { ESLint } = require('eslint');

const eslint = new ESLint({ cwd: path.join(__dirname, '..') });

/** What the layering rule says of one import written in that file. */
async function said(file, from) {
  const [result] = await eslint.lintText(`import { x } from '${from}';\nexport const y = x;\n`, {
    filePath: path.join(__dirname, '..', 'src/app', file),
  });
  return result.messages
    .filter((message) => message.ruleId === 'no-restricted-imports')
    .map((message) => message.message);
}

const FEATURE = /shared\/ depends on no feature/;
const HTTP = /Only a feature API adapter/;

describe('shared/ imports no feature', () => {
  for (const [file, feature] of [
    ['shared/errors/thing.ts', '../../invoices/invoices-api'],
    ['shared/errors/thing-api.ts', '../../invoices/invoices-api'],
    ['shared/errors/thing-interceptor.ts', '../../invoices/invoices-api'],
    ['shared/errors/thing.spec.ts', '../../invoices/invoices-api'],
    ['shared/testing/thing.ts', '../../invoices/invoices-api'],
    ['shared/form/kept/thing.ts', '../../../invoices/invoices-api'],
    ['shared/form/kept/thing-api.ts', '../../../invoices/invoices-api'],
    ['shared/form/kept/thing-interceptor.ts', '../../../invoices/invoices-api'],
    ['shared/form/kept/thing.spec.ts', '../../../invoices/invoices-api'],
    ['shared/testing/answers/thing.ts', '../../../invoices/invoices-api'],
  ]) {
    it(`${file} is refused ${feature}`, async () => {
      const messages = await said(file, feature);
      assert.equal(messages.length, 1, messages.join('\n'));
      assert.match(messages[0], FEATURE);
    });
  }

  for (const [file, allowed] of [
    ['shared/errors/thing.ts', '../session/session'],
    ['shared/errors/thing-interceptor.ts', '../../api/types.gen'],
    ['shared/testing/thing.ts', '../../../../public/i18n/fr.json'],
    ['shared/form/kept/thing.ts', '../../errors/said-already'],
    ['shared/testing/answers/thing.ts', '../../../../../public/i18n/fr.json'],
  ]) {
    it(`${file} may import ${allowed}`, async () => {
      assert.deepEqual(await said(file, allowed), []);
    });
  }
});

describe('HttpClient stays in the adapters', () => {
  for (const file of ['shared/errors/thing.ts', 'shared/form/kept/thing.ts']) {
    it(`${file} is refused it`, async () => {
      const messages = await said(file, '@angular/common/http');
      assert.equal(messages.length, 1, messages.join('\n'));
      assert.match(messages[0], HTTP);
    });
  }

  for (const file of [
    'shared/errors/thing-interceptor.ts',
    'shared/form/kept/thing-api.ts',
    'shared/form/kept/thing-interceptor.ts',
    'shared/testing/answers/thing.ts',
  ]) {
    it(`${file} may import it`, async () => {
      assert.deepEqual(await said(file, '@angular/common/http'), []);
    });
  }
});
