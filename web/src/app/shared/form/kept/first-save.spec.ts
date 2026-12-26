// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  createEnvironmentInjector,
  EnvironmentInjector,
  runInInjectionContext,
} from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { buildFormGroup, type DescriptorFormGroup } from '../form-builder';
import type { Shown } from '../live-record';
import { FirstSave } from './first-save';

const sent: Shown = { values: {}, asTyped: {}, parts: new Map() };
const another = (): DescriptorFormGroup => buildFormGroup({ id: 'record', sections: [] }, {});

describe('FirstSave', () => {
  let form: DescriptorFormGroup;
  let typed: boolean;
  const create = vi.fn();
  const revise = vi.fn();
  let leave: () => void;

  function firstSave(): FirstSave<{ id: string; version: number }> {
    const page = createEnvironmentInjector([], TestBed.inject(EnvironmentInjector));
    leave = () => page.destroy();
    return runInInjectionContext(
      page,
      () => new FirstSave(() => form, { typedSince: () => typed }),
    );
  }

  beforeEach(() => {
    form = another();
    typed = true;
    create.mockReset().mockResolvedValue({ id: 'r1', version: 1 });
    revise.mockReset().mockResolvedValue({ id: 'r1', version: 2 });
  });

  it('makes the record once, then revises the one made at the version last answered', async () => {
    const first = firstSave();
    await first.keep(create, revise);
    await first.keep(create, revise);
    await first.keep(create, revise);

    expect(create).toHaveBeenCalledOnce();
    expect(revise.mock.calls).toEqual([[{ id: 'r1', version: 1 }], [{ id: 'r1', version: 2 }]]);
  });

  it('makes it again after a refusal, nothing having been made', async () => {
    create.mockResolvedValueOnce(null);
    const first = firstSave();
    expect(await first.keep(create, revise)).toBeNull();
    await first.keep(create, revise);

    expect(create).toHaveBeenCalledTimes(2);
    expect(revise).not.toHaveBeenCalled();
  });

  it('makes another record for another form, and never saves that form by itself', async () => {
    const first = firstSave();
    await first.keep(create, revise);
    expect(first.typedMeanwhile(sent)).toBe(true);

    form = another();
    expect(first.typedMeanwhile(sent)).toBe(false);
    await first.keep(create, revise);
    expect(create).toHaveBeenCalledTimes(2);
  });

  it('saves nothing more once the page was left, nor when nothing was typed', async () => {
    const first = firstSave();
    await first.keep(create, revise);
    typed = false;
    expect(first.typedMeanwhile(sent)).toBe(false);

    typed = true;
    leave();
    expect(first.typedMeanwhile(sent)).toBe(false);
  });
});
