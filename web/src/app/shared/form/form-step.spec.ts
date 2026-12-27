// SPDX-License-Identifier: AGPL-3.0-or-later

import { ElementRef, Injector, runInInjectionContext } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import type { TranslateService } from '@ngx-translate/core';
import { describe, expect, it } from 'vitest';
import { FormStep } from './form-step';
import type { FieldRefusal } from './field-refusals';
import type { RefusalFigures } from './refusal-figures';

describe('FormStep', () => {
  const translate = {
    instant: (key: string) => (key.startsWith('import.rejections.') ? 'words' : key),
  } as unknown as TranslateService;
  const figures = {
    written: <P>(params: P) => ({ ...params, amount: '12,000' }) as P,
  } as unknown as RefusalFigures;
  const amount: FieldRefusal = {
    field: 'amount',
    reason: 'above_due',
    params: { amount: '12.000' },
  };
  const host = document.createElement('form');
  /** Made as in a field of the form's component, whose element holds the fields. */
  const stepOf = (): FormStep =>
    runInInjectionContext(
      Injector.create({
        parent: TestBed.inject(Injector),
        providers: [{ provide: ElementRef, useValue: new ElementRef(host) }],
      }),
      () => new FormStep(translate, figures),
    );
  const lines: FieldRefusal = { field: 'lines', reason: 'lines_required', params: {} };

  it('answers what was kept, for the dialog to close on', async () => {
    const step = stepOf();

    expect(
      await step.run(
        () => Promise.resolve({ kept: 'p1' }),
        () => [],
      ),
    ).toEqual({ kept: 'p1' });
    expect(step.unplaced()).toBeNull();
    expect(step.busy()).toBe(false);
  });

  it('answers a failure no field names, for the dialog to close on and the page to say', async () => {
    const step = stepOf();

    expect(
      await step.run(
        () => Promise.resolve(null),
        () => [],
      ),
    ).toBeNull();
  });

  it('holds the dialog on a refusal, says under their fields what they take and the first left on its own line', async () => {
    const step = stepOf();
    let placed: readonly FieldRefusal[] = [];

    const answer = await step.run(
      () => Promise.resolve({ refused: [amount, lines] }),
      (refusals) => {
        placed = refusals;
        return refusals.filter((refusal) => refusal.field !== 'amount');
      },
    );

    expect(answer).toBe('refused');
    expect(placed).toEqual([amount, lines]);
    expect(step.unplaced()).toEqual({
      key: 'import.rejections.lines_required',
      params: { amount: '12,000' },
    });
  });

  it('says nothing on its own line once every refusal is under its field, and forgets it on the next try', async () => {
    const step = stepOf();
    await step.run(
      () => Promise.resolve({ refused: [lines] }),
      (refusals) => refusals,
    );
    expect(step.unplaced()).not.toBeNull();

    let seen: unknown = 'not run';
    await step.run(
      () => {
        seen = step.unplaced();
        expect(step.busy()).toBe(true);
        return Promise.resolve({ refused: [amount] });
      },
      () => [],
    );

    expect(seen).toBeNull();
    expect(step.unplaced()).toBeNull();
    expect(step.busy()).toBe(false);
  });

  it('puts the cursor in the field a refusal was placed under, and leaves it where it is when none was', async () => {
    host.innerHTML = '<input id="in" class="ng-invalid" /><button id="save">Save</button>';
    document.body.append(host);
    const step = stepOf();
    const save = host.querySelector<HTMLElement>('#save')!;
    save.focus();
    const refuse = async (left: readonly FieldRefusal[]): Promise<void> => {
      await step.run(
        () => Promise.resolve({ refused: [amount] }),
        () => left,
      );
      TestBed.tick();
    };

    await refuse([amount]);
    expect(document.activeElement).toBe(save);

    await refuse([]);
    expect(document.activeElement).toBe(host.querySelector('#in'));
    host.remove();
  });
});
