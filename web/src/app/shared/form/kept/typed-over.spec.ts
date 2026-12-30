// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Feedback } from '../../feedback/feedback';
import { provideQuietFeedback, type RecordedFeedback } from '../../testing/feedback';
import { typedOver } from './typed-over';

describe('typedOver', () => {
  function setUp() {
    TestBed.configureTestingModule({ providers: [...provideQuietFeedback()] });
    const held = signal<Readonly<Record<string, string>> | null>({ name: 'twes', city: 'Tunis' });
    const over = TestBed.runInInjectionContext(() => typedOver(held, 'x.replaced'));
    TestBed.tick();
    const feedback = TestBed.inject(Feedback) as RecordedFeedback;
    const said = () => {
      TestBed.tick();
      return feedback.said.map((each) => each.key);
    };
    return { held, over, said };
  }

  it('keeps what is typed when the same values are read again, or another key moved', () => {
    const { held, over, said } = setUp();
    over.type('name', 'twes SARL');
    held.set({ name: 'twes', city: 'Sfax' });

    expect(over.typed()).toEqual({ name: 'twes SARL' });
    expect(said()).toEqual([]);
  });

  it('shows a value another person saved over the one typed, and says so once', () => {
    const { held, over, said } = setUp();
    over.type('name', 'twes SARL');
    held.set({ name: 'twes SA', city: 'Tunis' });

    expect(over.typed()).toEqual({});
    expect(said()).toEqual(['x.replaced']);
    held.set({ name: 'twes SA', city: 'Sfax' });
    expect(said()).toEqual(['x.replaced']);
  });

  it.each([
    ['put back as it was held', 'twes'],
    ['the very one the other person saved', 'twes SA'],
  ])('says nothing when what was typed is %s: nothing typed is lost', (_, typed) => {
    const { held, over, said } = setUp();
    over.type('name', typed);
    held.set({ name: 'twes SA', city: 'Tunis' });

    expect(over.typed()).toEqual({});
    expect(said()).toEqual([]);
  });

  it('forgets what a save kept, and keeps what was typed while it was on its way', async () => {
    const { held, over, said } = setUp();
    over.type('name', 'twes SARL');
    over.type('city', 'Sfax');
    await over.saving({ name: 'twes SARL', city: 'Sfax' }, async () => {
      over.type('city', 'Sousse');
      held.set({ name: 'twes SARL', city: 'Sfax' });
    });

    expect(over.typed()).toEqual({ city: 'Sousse' });
    expect(said()).toEqual([]);
  });

  it('keeps what is typed when the save is refused', async () => {
    const { over } = setUp();
    over.type('name', 'twes SARL');
    expect(await over.saving({ name: 'twes SARL' }, async () => false)).toBe(false);
    expect(over.typed()).toEqual({ name: 'twes SARL' });
  });
});
