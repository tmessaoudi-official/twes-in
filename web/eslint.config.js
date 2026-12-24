// @ts-check
const eslint = require('@eslint/js');
const { defineConfig } = require('eslint/config');
const tseslint = require('typescript-eslint');
const angular = require('angular-eslint');
const answersInOrder = require('./eslint-rules/answers-in-order.js');
const failuresSaidOnce = require('./eslint-rules/failures-said-once.js');
const writeEndsAtTheWrite = require('./eslint-rules/write-ends-at-the-write.js');

/** Where HttpClient and the generated OpenAPI types may appear: the API adapters and the application's own wiring. */
// shared/testing builds the API's answers specs hand a facade, and only specs import it.
const HTTP_ALLOWED = [
  '**/*-api.ts',
  '**/*-interceptor.ts',
  'src/app/app.config.ts',
  'src/app/shared/testing/**',
];
const HTTP_ONLY_IN_ADAPTERS = {
  group: ['@angular/common/http', '@angular/common/http/*'],
  message:
    'Only a feature API adapter (*-api.ts) talks HTTP; components and facades inject the facade.',
};
const GENERATED_TYPES_ONLY_IN_ADAPTERS = {
  regex: '(^|/)api/types\\.gen$',
  message:
    'Only a feature API adapter (*-api.ts) imports the generated OpenAPI types; map them to the feature types.',
};
/**
 * A file of shared/<area>/ reaches a feature by climbing two levels out of shared/; the generated api/ and the texts,
 * which climb out of src/ too, are not features.
 */
const SHARED_IMPORTS_NO_FEATURE = {
  regex: '^\\.\\./\\.\\./(?!api/|\\.\\./\\.\\./public/)',
  message:
    'shared/ depends on no feature: take what it needs through a port in shared/ (see shared/session).',
};
/** The same for a file one folder deeper, shared/<area>/<part>/, which climbs three levels to leave shared/. */
const SHARED_PARTS_IMPORT_NO_FEATURE = {
  ...SHARED_IMPORTS_NO_FEATURE,
  regex: '^\\.\\./\\.\\./\\.\\./(?!api/|\\.\\./\\.\\./public/)',
};
/** What HTTP_ALLOWED and the specs are let off in shared/ is HTTP alone, never the layering. */
const sharedFreeOfHttp = (/** @type {string} */ folder) => [
  `${folder}/**/*-api.ts`,
  `${folder}/**/*-interceptor.ts`,
  `${folder}/**/*.spec.ts`,
];

/** What no code here writes, each with the helper that does it. */
const RESTRICTED_SYNTAX = [
  {
    selector:
      "CallExpression[callee.property.name='open']:not([typeArguments])[arguments.1.type='ObjectExpression']:has(Property[key.name='data'])",
    message:
      'A dialog opened with data names its types, open<Dialog, Data, Result>, so a field the dialog adds is asked for.',
  },
  {
    selector:
      'CallExpression[arguments.length=0][callee.property.name=/^(trim|trimStart|trimEnd|trimLeft|trimRight)$/]',
    message:
      'typedText() (shared/form/typed-text) takes the ends of what was typed as the API does: String.trim() keeps the zero-width and direction marks a paste brings.',
  },
  // A press that only marks the fields leaves the person to look for the wrong one. A page whose form is not on screen
  // has none to put the cursor in: it marks them for when it is shown, as the `else` of the form's own showErrors().
  {
    selector:
      "CallExpression[callee.property.name='markAllAsTouched']:not(IfStatement > ExpressionStatement.alternate > CallExpression)",
    message:
      'revealInvalid() (shared/form/reveal-invalid) or DescriptorForm.showErrors() shows the errors and puts the cursor in the first wrong field.',
  },
  // A pause of its own makes one screen answer slower than the next, and its spec wait it out.
  {
    selector:
      "CallExpression[callee.name='debounceTime']:matches([arguments.0.type='Literal'], [arguments.0.name=/^[A-Z0-9_]+$/])",
    message:
      'inject(TYPING_PAUSE) (shared/form/typing-pause) is how long typing rests on every screen before it is acted on.',
  },
  // Built where signals are read, a form is built again by any of them moving, over what is being typed.
  {
    selector:
      "CallExpression[callee.name=/^(computed|linkedSignal|effect)$/] CallExpression[callee.name='buildFormGroup']",
    message:
      'keptForm() (shared/form/kept/kept-form) keeps the form being typed in while what it offers is read again; buildFormGroup() is for one opened by an act.',
  },
];

module.exports = defineConfig([
  // Generated from the OpenAPI document by `npm run api:types`; not ours to lint.
  { ignores: ['src/app/api/**'] },
  {
    files: ['**/*.ts'],
    extends: [
      eslint.configs.recommended,
      tseslint.configs.recommended,
      tseslint.configs.stylistic,
      angular.configs.tsRecommended,
    ],
    processor: angular.processInlineTemplates,
    rules: {
      '@angular-eslint/directive-selector': [
        'error',
        {
          type: 'attribute',
          prefix: 'app',
          style: 'camelCase',
        },
      ],
      '@angular-eslint/component-selector': [
        'error',
        {
          type: 'element',
          prefix: 'app',
          style: 'kebab-case',
        },
      ],
    },
  },
  // The web boundaries of docs/SPEC.md § 3 "Web" (audit P2-8, § 7 2026-09-16), enforced instead of kept by discipline.
  {
    files: ['src/**/*.ts'],
    ignores: ['**/*.spec.ts'],
    rules: {
      '@angular-eslint/prefer-on-push-component-change-detection': 'error',
    },
  },
  {
    files: ['src/**/*.ts'],
    ignores: ['**/*.spec.ts', 'src/app/shared/**', ...HTTP_ALLOWED],
    rules: {
      'no-restricted-imports': [
        'error',
        { patterns: [HTTP_ONLY_IN_ADAPTERS, GENERATED_TYPES_ONLY_IN_ADAPTERS] },
      ],
    },
  },
  {
    files: ['src/app/shared/**/*.ts'],
    ignores: ['**/*.spec.ts', ...HTTP_ALLOWED],
    rules: {
      'no-restricted-imports': [
        'error',
        {
          patterns: [
            HTTP_ONLY_IN_ADAPTERS,
            GENERATED_TYPES_ONLY_IN_ADAPTERS,
            SHARED_IMPORTS_NO_FEATURE,
          ],
        },
      ],
    },
  },
  {
    files: ['src/**/*.ts'],
    ignores: ['**/*.spec.ts'],
    plugins: {
      twes: {
        rules: {
          'answers-in-order': answersInOrder,
          'failures-said-once': failuresSaidOnce,
          'write-ends-at-the-write': writeEndsAtTheWrite,
        },
      },
    },
    rules: {
      'twes/answers-in-order': 'error',
      'twes/failures-said-once': 'error',
      'twes/write-ends-at-the-write': 'error',
    },
  },
  // A dialog's data is a contract: named at the open, a field added to the dialog is asked of every caller.
  // What a person typed or pasted loses its ends as the API's TypedText::trimmed takes them: String.trim() leaves the
  // zero-width spaces and direction marks a paste brings, and a code then reads as refused with nothing to see.
  {
    files: ['src/**/*.ts'],
    ignores: ['**/*.spec.ts', 'src/app/shared/form/typed-text.ts'],
    rules: {
      'no-restricted-syntax': ['error', ...RESTRICTED_SYNTAX],
    },
  },
  // Playwright closes the page of a case whose time ran out before its `finally` goes on: the cleanup written there fails
  // and leaves its record in the company every scenario shares.
  {
    files: ['e2e/**/*.ts'],
    rules: {
      'no-restricted-syntax': [
        'error',
        {
          selector: 'TryStatement > BlockStatement.finalizer',
          message:
            'tidiedAfterEach() (e2e/tidy) undoes what a case did after it, on a page still open once its time ran out: a finally finds it closed.',
        },
      ],
    },
  },
  // A form translates the labels of its choices, and a name somebody gave may be a branch of the texts (« import »).
  {
    files: ['src/app/**/*-forms.ts', 'src/app/shared/custom-fields/custom-fields.ts'],
    rules: {
      'no-restricted-syntax': [
        'error',
        ...RESTRICTED_SYNTAX,
        {
          selector:
            "ObjectExpression:has(> Property[key.name='value'][value.type!='ArrowFunctionExpression']):not(:has(> Property[value.value=''])):has(> Property[key.name='label'][value.type=/^(Identifier|MemberExpression)$/]):not(:has(> Property[key.name='ownWords']))",
          message:
            'A choice labelled by a name somebody gave says `ownWords: true`, or the form looks that name up in the texts (shared/i18n/words).',
        },
        {
          selector: "PropertyDefinition[key.name='refusalsSignal']",
          message:
            'RequestState holds what the failure it says was refused on (state.refusals): kept beside it, a call that forgets to set them says a later failure with an earlier one’s reason.',
        },
        {
          selector:
            "LogicalExpression[operator=/^(\\?\\?|\\|\\|)$/]:matches([right.value='network'], [left.type='CallExpression'][left.arguments.length=0][left.callee.property.name='error'])",
          message:
            'A facade with no error after a failure means an interceptor has said it already (saidAlready): say nothing more, never the network or another reason in its place.',
        },
      ],
    },
  },
  {
    files: [...sharedFreeOfHttp('src/app/shared'), 'src/app/shared/testing/**/*.ts'],
    rules: { 'no-restricted-imports': ['error', { patterns: [SHARED_IMPORTS_NO_FEATURE] }] },
  },
  {
    files: ['src/app/shared/*/*/**/*.ts'],
    ignores: [...sharedFreeOfHttp('src/app/shared'), 'src/app/shared/testing/**'],
    rules: {
      'no-restricted-imports': [
        'error',
        {
          patterns: [
            HTTP_ONLY_IN_ADAPTERS,
            GENERATED_TYPES_ONLY_IN_ADAPTERS,
            SHARED_PARTS_IMPORT_NO_FEATURE,
          ],
        },
      ],
    },
  },
  {
    files: [...sharedFreeOfHttp('src/app/shared/*/*'), 'src/app/shared/testing/*/**/*.ts'],
    rules: { 'no-restricted-imports': ['error', { patterns: [SHARED_PARTS_IMPORT_NO_FEATURE] }] },
  },
  {
    files: ['**/*.html'],
    extends: [angular.configs.templateRecommended, angular.configs.templateAccessibility],
    rules: {},
  },
]);
