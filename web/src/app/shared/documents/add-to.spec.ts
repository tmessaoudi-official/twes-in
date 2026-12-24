// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Router } from '@angular/router';
import { describe, expect, it, vi } from 'vitest';
import { Feedback } from '../feedback/feedback';
import { RecordedFeedback } from '../testing/feedback';
import { takeInAdded, type TakenIn } from './add-to';

/** Toasts as the screen shows them: a newer one takes the place of the one before, which is read until it closes. */
class OneAtATime extends RecordedFeedback {
  private close: (() => void)[] = [];

  override idle(): Promise<void> {
    return this.said.length === 0
      ? Promise.resolve()
      : new Promise((closed) => this.close.push(closed));
  }

  /** The toast on screen closes. */
  async closes(): Promise<void> {
    for (const closed of this.close.splice(0)) closed();
    await new Promise((resolve) => setTimeout(resolve));
  }
}

describe('takeInAdded', () => {
  async function taken(done: TakenIn): Promise<OneAtATime> {
    TestBed.configureTestingModule({
      providers: [
        { provide: Feedback, useClass: OneAtATime },
        { provide: Router, useValue: { navigate: vi.fn(async () => true) } },
      ],
    });
    const add = signal<readonly string[]>(['p1']);
    TestBed.runInInjectionContext(() =>
      takeInAdded({
        add,
        ready: () => ({ id: null, editable: true }),
        take: async () => done,
      }),
    );
    TestBed.tick();
    await new Promise((resolve) => setTimeout(resolve));
    return TestBed.inject(Feedback) as OneAtATime;
  }

  it('says how many went on, how many were not found and how many the document refuses, each once the one before was read', async () => {
    const feedback = await taken({
      added: 2,
      leftOut: 1,
      refused: { count: 2, key: 'documents.add_to.left_out_goods' },
    });
    const keys = () => feedback.said.map((each) => each.key);

    expect(keys()).toEqual(['documents.add_to.taken_in']);
    await feedback.closes();
    expect(keys()).toEqual(['documents.add_to.taken_in', 'documents.add_to.left_out']);
    await feedback.closes();
    expect(feedback.said.at(-1)).toMatchObject({
      key: 'documents.add_to.left_out_goods',
      params: { count: 2 },
    });
  });

  it('says only what happened', async () => {
    const feedback = await taken({ added: 0, leftOut: 3 });

    expect(feedback.said.map((each) => [each.key, each.params])).toEqual([
      ['documents.add_to.left_out', { count: 3 }],
    ]);
  });
});
