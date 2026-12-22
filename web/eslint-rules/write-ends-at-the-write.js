// SPDX-License-Identifier: AGPL-3.0-or-later
// @ts-check

/**
 * A write ends at the write: the call handed to `RequestState.write`, `writeAnswer`, `writeOrRefuse` or `marked` awaits
 * one thing, what the API answers to it. A read awaited after it in the same call says a write the API kept as refused
 * whenever that read alone fails, and a person then sends a payment, a file or a contact a second time. The reads that
 * follow go to the `reread` option, whose failure is said as a read's.
 *
 * What is read: every class holding a `requestState(…)`, the functions handed to its writes, and those handed to a
 * method of the class that hands its own parameter on to them (`step(call)`, `write(call, reload)`), so a wrapper is no
 * way around. What a `catch` awaits is not counted: the write was refused by then. A call that truly takes several
 * writes, such as a draft saved then issued, says why inside it: `// write-steps: <why>`. A write handed something this
 * rule cannot open (a method's name, a value kept elsewhere) is refused too, so that nothing passes unread.
 */

const WRITES = new Set(['write', 'writeAnswer', 'writeOrRefuse', 'marked']);
const FUNCTIONS = new Set(['ArrowFunctionExpression', 'FunctionExpression', 'FunctionDeclaration']);
const SAID = /\bwrite-steps:\s*\S/;

/** The name of `this.<name>`, or null. */
function ownMember(node) {
  return node?.type === 'MemberExpression' &&
    node.object.type === 'ThisExpression' &&
    node.property.type === 'Identifier'
    ? node.property.name
    : null;
}

function isRequestState(node) {
  if (node?.type !== 'CallExpression' && node?.type !== 'NewExpression') return false;
  return (
    node.callee.type === 'Identifier' && /^(requestState|RequestState)$/.test(node.callee.name)
  );
}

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

/** What a function waits for, one after the other, outside any function it holds and any refusal it catches. */
function steps(fn, keys) {
  const into = (node) => node === fn || (!FUNCTIONS.has(node.type) && node.type !== 'CatchClause');
  const found = [];
  const handedBack = (node) => {
    if (node?.type === 'ConditionalExpression')
      return handedBack(node.consequent) || handedBack(node.alternate);
    return node?.type === 'CallExpression';
  };
  for (const node of under(fn, keys, into)) {
    if (node.type === 'AwaitExpression' || (node.type === 'ForOfStatement' && node.await))
      found.push(node);
    // A promise handed back unawaited is waited for by the write all the same.
    else if (node.type === 'ReturnStatement' && fn.async && handedBack(node.argument))
      found.push(node);
    else if (
      node.type === 'CallExpression' &&
      node.callee.type === 'MemberExpression' &&
      node.callee.property.type === 'Identifier' &&
      node.callee.property.name === 'then'
    )
      found.push(node, node);
  }
  return found;
}

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
  meta: {
    type: 'problem',
    docs: { description: 'the call a write is handed waits for the write alone' },
    schema: [],
    messages: {
      read: 'A write ends at the write: this call waits for {{count}} things, and the failure of the ones after it would say a kept write as refused. Read again in the `reread` option, or say inside the call why it takes several writes: « write-steps: <why> ».',
      unread:
        'This write is handed something the rule cannot open: hand it a function written here, or the parameter this method was handed.',
    },
  },
  create(context) {
    const source = context.sourceCode;
    const keys = source.visitorKeys;

    function body(classBody) {
      const states = new Set();
      const methods = new Map();
      for (const member of classBody.body) {
        if (member.type === 'PropertyDefinition' && isRequestState(member.value))
          states.add(member.key.name);
        const fn =
          member.type === 'MethodDefinition'
            ? member.value
            : member.type === 'PropertyDefinition' && FUNCTIONS.has(member.value?.type)
              ? member.value
              : null;
        if (fn !== null && member.key.type === 'Identifier') methods.set(member.key.name, fn);
      }
      if (states.size === 0) return;

      /** The parameters of each method that end as a write's call: `<method>` to the positions handed on. */
      const handedOn = new Map([...methods.keys()].map((name) => [name, new Set()]));
      /** The functions a write runs, each with the node to report on. */
      const calls = new Set();

      const nameOf = (parameter) =>
        parameter.type === 'Identifier'
          ? parameter.name
          : parameter.type === 'AssignmentPattern' && parameter.left.type === 'Identifier'
            ? parameter.left.name
            : null;

      /** What a value handed to a write is, in this method: a function, a parameter passed on, or nothing known. */
      function handed(value, name, method, report) {
        if (FUNCTIONS.has(value?.type)) {
          if (!calls.has(value)) calls.add(value);
          return;
        }
        if (value?.type === 'Identifier') {
          const at = method.params.findIndex((parameter) => nameOf(parameter) === value.name);
          if (at >= 0) {
            handedOn.get(name).add(at);
            return;
          }
          for (const node of under(method, keys)) {
            if (
              node.type === 'VariableDeclarator' &&
              node.id.type === 'Identifier' &&
              node.id.name === value.name &&
              FUNCTIONS.has(node.init?.type)
            ) {
              calls.add(node.init);
              return;
            }
          }
        }
        if (report) context.report({ node: value, messageId: 'unread' });
      }

      for (let before = -1, now = 0, first = true; before !== now; first = false) {
        before = now;
        for (const [name, method] of methods) {
          for (const node of under(method, keys)) {
            if (node.type !== 'CallExpression') continue;
            const callee = node.callee;
            if (
              callee.type === 'MemberExpression' &&
              states.has(ownMember(callee.object)) &&
              WRITES.has(callee.property.name)
            ) {
              handed(node.arguments[0], name, method, first);
            }
            for (const at of handedOn.get(ownMember(callee)) ?? []) {
              if (node.arguments[at] !== undefined) handed(node.arguments[at], name, method, false);
            }
          }
          // Run or passed on inside a write's call, a parameter is that write's call too.
          for (const call of calls) {
            for (const node of under(call, keys)) {
              if (node.type !== 'CallExpression') continue;
              for (const value of [node.callee, ...node.arguments]) {
                if (value.type !== 'Identifier') continue;
                const at = method.params.findIndex((each) => nameOf(each) === value.name);
                if (at >= 0 && call.range[0] > method.range[0] && call.range[1] <= method.range[1])
                  handedOn.get(name).add(at);
              }
            }
          }
        }
        now = calls.size + [...handedOn.values()].reduce((sum, each) => sum + each.size, 0);
      }

      for (const call of calls) {
        const found = steps(call, keys);
        if (found.length < 2) continue;
        if (source.getCommentsInside(call).some((comment) => SAID.test(comment.value))) continue;
        context.report({
          node: found[1],
          messageId: 'read',
          data: { count: String(found.length) },
        });
      }
    }

    return { ClassBody: body };
  },
};
