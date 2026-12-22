// SPDX-License-Identifier: AGPL-3.0-or-later
// @ts-check

const { FUNCTIONS, under } = require('./under.js');

/**
 * What a facade was answered is shown only while it is still what was asked for last, and of the record still open:
 * `LatestRequest.take` and `OpenSubject` (`open`, `again`, `act`) hand the answer to a function that shows it, and
 * never run it for an answer overtaken. A signal written after an `await`, or in a `then`, takes whatever lands last: a
 * record opened twice in a row was left blank by the first one's answer, and one customer's terms were shown, and
 * saved, under another.
 *
 * What is read: every class that is a facade or holds a `requestState(…)`, and what it writes that is not a plain mark
 * (`true`, `null`, `[]`). Everywhere else, the plainest form alone, `this.rows.set(await …)`: a page or a service that
 * reads for itself. What a page does with an answer in several steps is its own specs' to hold. A signal written after
 * waiting, for something no later question can overtake, says why: `// answer-order: <why>`, just above it, a statement
 * around it or its method.
 */

const SAID = /\banswer-order:\s*\S/;

/** `this.<name>.set(…)` or `.update(…)`. */
function writesOwnSignal(node) {
  return (
    node.type === 'CallExpression' &&
    node.callee.type === 'MemberExpression' &&
    node.callee.property.type === 'Identifier' &&
    /^(set|update)$/.test(node.callee.property.name) &&
    node.callee.object.type === 'MemberExpression' &&
    node.callee.object.object.type === 'ThisExpression' &&
    !isPlainMark(node.arguments[0])
  );
}

/** `true`, `null`, `'reading'`, `[]`: a mark of the screen's own, never what an answer brought. */
function isPlainMark(node) {
  if (node === undefined) return true;
  if (node.type === 'Literal') return true;
  if (node.type === 'ArrayExpression') return node.elements.length === 0;
  return node.type === 'ObjectExpression' && node.properties.length === 0;
}

/** `this.rows.set(await this.api.list())`: the answer straight onto the screen. */
function setsAwaited(node) {
  return writesOwnSignal(node) && node.arguments[0]?.type === 'AwaitExpression';
}

function handedToThen(fn) {
  const call = fn.parent;
  return (
    call?.type === 'CallExpression' &&
    call.arguments.includes(fn) &&
    call.callee.type === 'MemberExpression' &&
    call.callee.property.type === 'Identifier' &&
    /^(then|catch|finally)$/.test(call.callee.property.name)
  );
}

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
  meta: {
    type: 'problem',
    docs: { description: 'a screen shows an answer only while it is still the one asked for' },
    schema: [],
    messages: {
      late: 'This signal is written once something was waited for, so an answer overtaken, or another record’s, is shown too: hand what shows it to `LatestRequest.take` or `OpenSubject`, or say why no later question can overtake it: « answer-order: <why> ».',
    },
  },
  create(context) {
    const source = context.sourceCode;
    const keys = source.visitorKeys;
    const facadeFile = /-facade\.ts$/.test(context.filename);

    function holdsRequestState(classBody) {
      return classBody.body.some(
        (member) =>
          member.type === 'PropertyDefinition' &&
          member.value?.type === 'CallExpression' &&
          member.value.callee.type === 'Identifier' &&
          member.value.callee.name === 'requestState',
      );
    }

    function said(node, fn) {
      const top = fn.parent.type === 'MethodDefinition' ? fn.parent.parent : fn.parent;
      for (let at = node; at !== null && at !== top; at = at.parent) {
        if (source.getCommentsBefore(at).some((comment) => SAID.test(comment.value))) return true;
      }
      return false;
    }

    return {
      ClassBody(classBody) {
        const every = facadeFile || holdsRequestState(classBody);
        for (const fn of under(classBody, keys)) {
          if (!FUNCTIONS.has(fn.type)) continue;
          const own = [...under(fn, keys, (node) => node === fn || !FUNCTIONS.has(node.type))];
          const waits = own.filter(
            (node) =>
              node.type === 'AwaitExpression' || (node.type === 'ForOfStatement' && node.await),
          );
          const from = handedToThen(fn)
            ? fn.range[0]
            : Math.min(...waits.map((node) => node.range[0]));
          for (const node of own) {
            if (!(every ? writesOwnSignal(node) : setsAwaited(node))) continue;
            if (node.range[1] < from) continue;
            if (!said(node, fn)) context.report({ node, messageId: 'late' });
          }
        }
      },
    };
  },
};
