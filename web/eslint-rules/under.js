// SPDX-License-Identifier: AGPL-3.0-or-later
// @ts-check

const FUNCTIONS = new Set([
  'ArrowFunctionExpression',
  'FunctionExpression',
  'FunctionDeclaration',
]);

/** Every node under one, itself first; `into` says whether to go below a node. */
function* under(node, keys, into = () => true) {
  yield node;
  if (!into(node)) return;
  for (const key of keys[node.type] ?? []) {
    const child = node[key];
    for (const one of Array.isArray(child) ? child : [child]) {
      if (one && typeof one.type === 'string') yield* under(one, keys, into);
    }
  }
}

module.exports = { FUNCTIONS, under };
