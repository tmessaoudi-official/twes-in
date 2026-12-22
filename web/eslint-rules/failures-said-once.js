// SPDX-License-Identifier: AGPL-3.0-or-later
// @ts-check

const { FUNCTIONS, under } = require('./under.js');

/**
 * A failure is said once: where a caught failure is said as a toast of the screen's own, `saidAlready(error)` is read
 * first, since an interceptor may have said it in words already (the demo's refusal, a write still being made or whose
 * answer was lost, a disk that is full) and the session may have moved. Said again in the screen's words it reads as
 * another failure, most often the wrong one: a write still being made told as « changed meanwhile ».
 *
 * What is read: every `catch` calling `feedback.failure(…)`, and every function handed the `error` that does. One that
 * can meet no such failure says why inside it: `// said-once: <why>`.
 */

const SAID = /\bsaid-once:\s*\S/;

function saysFailure(node) {
  if (node.type !== 'CallExpression' || node.callee.type !== 'MemberExpression') return false;
  const { object, property } = node.callee;
  if (property.type !== 'Identifier' || property.name !== 'failure') return false;
  const from = object.type === 'MemberExpression' ? object.property : object;
  return from.type === 'Identifier' && from.name === 'feedback';
}

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
  meta: {
    type: 'problem',
    docs: {
      description: 'a caught failure is said by the screen only when nobody said it already',
    },
    schema: [],
    messages: {
      twice:
        'An interceptor may have said this failure already: return first when `saidAlready(error)` (shared/errors/said-already), or say why none can reach here: « said-once: <why> ».',
    },
  },
  create(context) {
    const source = context.sourceCode;
    const keys = source.visitorKeys;

    function read(node, body) {
      const into = (one) =>
        one === body || (!FUNCTIONS.has(one.type) && one.type !== 'CatchClause');
      const all = [...under(body, keys, into)];
      const said = all.find(saysFailure);
      if (said === undefined) return;
      const asked = all.some(
        (one) =>
          one.type === 'CallExpression' &&
          one.callee.type === 'Identifier' &&
          one.callee.name === 'saidAlready',
      );
      if (asked || source.getCommentsInside(node).some((one) => SAID.test(one.value))) return;
      context.report({ node: said, messageId: 'twice' });
    }

    function handed(node) {
      if (node.body && node.params.some((one) => one.type === 'Identifier' && one.name === 'error'))
        read(node, node.body);
    }

    return {
      CatchClause: (node) => read(node, node.body),
      ArrowFunctionExpression: handed,
      FunctionExpression: handed,
      FunctionDeclaration: handed,
    };
  },
};
