// SPDX-License-Identifier: AGPL-3.0-or-later

import { FIRST_STEP_LINKS, FIRST_STEPS_KINDS } from './first-steps-types';

declare const process: {
  getBuiltinModule(name: 'fs'): {
    readdirSync(path: string, options: { recursive: true }): string[];
    readFileSync(path: string, encoding: 'utf8'): string;
  };
};
const fs = process.getBuiltinModule('fs');
const API = '../api/src/';

/** The steps that read through a port rather than a table of their own, by the kinds a change of theirs is said as. */
const THROUGH_A_PORT: Readonly<Record<string, readonly string[]>> = {
  'company.profile': ['company'],
  'fiscal.taxes': ['tax_component'],
};

/** Each step the API declares, with what it reads: the tables its query names, or what its port stands for. */
const STEPS = fs
  .readdirSync(API, { recursive: true })
  .filter((file) => /Infrastructure\/FirstSteps\/\w+Step\.php$/.test(file))
  .map((file) => {
    const source = fs.readFileSync(API + file, 'utf8');
    const key = /function key\(\): string\s*\{\s*return '([^']+)';/.exec(source)?.[1] ?? file;
    const tables = [...source.matchAll(/\bFROM ([a-z_]+)/g)].map(([, table]) => table!);
    return { key, reads: tables.length > 0 ? tables : (THROUGH_A_PORT[key] ?? []) };
  });

describe('the first steps the API declares', () => {
  it('each lead to a page, and no link is left for a step the API no longer has', () => {
    expect(STEPS.length).toBeGreaterThanOrEqual(7);
    expect(Object.keys(FIRST_STEP_LINKS).sort()).toEqual(STEPS.map((step) => step.key).sort());
  });

  // A step reading a kind nobody listens to would stay to do on the screen once done elsewhere, until a reload.
  it('are read again on every kind they look at, and on no other', () => {
    for (const { key, reads } of STEPS) expect(reads, `what ${key} reads`).not.toEqual([]);

    const read = [...new Set(STEPS.flatMap((step) => step.reads))].sort();
    expect([...FIRST_STEPS_KINDS].sort()).toEqual(read);
  });
});
