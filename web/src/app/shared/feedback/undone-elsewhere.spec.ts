// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideQuietFeedback, type RecordedFeedback } from '../testing/feedback';
import { Feedback } from './feedback';
import { saidOfTheOneLeft, type KeepsError } from './undone-elsewhere';

describe('saidOfTheOneLeft', () => {
  const error = signal<ReturnType<KeepsError['error']>>(null);
  const facade: KeepsError = { error, clearError: () => error.set(null) };
  let feedback: RecordedFeedback;

  beforeEach(() => {
    TestBed.configureTestingModule({ providers: [provideQuietFeedback()] });
    feedback = TestBed.inject(Feedback) as RecordedFeedback;
  });

  it('says the refusal in the feature’s words and takes it off the screen’s facade', () => {
    error.set('files_full');
    saidOfTheOneLeft(feedback, 'products.photos.errors', facade);

    expect(feedback.said).toEqual([
      expect.objectContaining({ key: 'products.photos.errors.files_full' }),
    ]);
    expect(error()).toBeNull();
  });

  it('says an answer it has no words for by its code', () => {
    error.set({ unknown: '500' });
    saidOfTheOneLeft(feedback, 'products.photos.errors', facade);

    expect(feedback.said).toEqual([
      expect.objectContaining({ key: 'feedback.unknown_refusal', params: { code: '500' } }),
    ]);
  });

  it('says a record saved since in the sentence every record shares', () => {
    error.set('record_changed');
    saidOfTheOneLeft(feedback, 'products.photos.errors', facade);

    expect(feedback.said).toEqual([expect.objectContaining({ key: 'live.saved_since' })]);
    expect(error()).toBeNull();
  });

  it('adds nothing to a failure already said, which leaves no error', () => {
    error.set(null);
    saidOfTheOneLeft(feedback, 'products.photos.errors', facade);

    expect(feedback.said).toEqual([]);
  });
});
