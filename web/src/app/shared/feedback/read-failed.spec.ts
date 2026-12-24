// SPDX-License-Identifier: AGPL-3.0-or-later

import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideTranslateService, TranslateService } from '@ngx-translate/core';
import { PAGE_FAULT, type ReadFailure } from '../errors/unknown-refusal';
import { ReadFailed } from './read-failed';

@Component({
  imports: [ReadFailed],
  template: `
    <app-read-failed
      testId="x-error"
      retryTestId="x-retry"
      [retryable]="retryable()"
      [failure]="failure()"
      (retry)="asked = asked + 1"
      >Could not be read</app-read-failed
    >
  `,
})
class Host {
  readonly retryable = signal(true);
  readonly failure = signal<ReadFailure | null>(null);
  asked = 0;
}

describe('ReadFailed', () => {
  function render() {
    TestBed.configureTestingModule({
      imports: [Host],
      providers: [provideTranslateService({ lang: 'fr', fallbackLang: 'fr' })],
    });
    TestBed.inject(TranslateService).setTranslation('fr', {
      feedback: {
        retry: 'Réessayer',
        unknown_refusal: 'Code {{code}}.',
        page_fault: 'Une faute de la page.',
      },
    });
    const fixture = TestBed.createComponent(Host);
    fixture.detectChanges();
    const q = (testId: string): HTMLElement | null =>
      fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
    return { fixture, q };
  }

  it('says what failed as an alert and offers to read again, which the page does', () => {
    const { fixture, q } = render();

    expect(q('x-error')?.getAttribute('role')).toBe('alert');
    expect(q('x-error')?.textContent?.trim()).toBe('Could not be read');
    expect(q('x-retry')?.textContent?.trim()).toBe('Réessayer');
    q('x-retry')!.click();
    expect(fixture.componentInstance.asked).toBe(1);
  });

  it('names the answer the API gave after the words of the page, and a fault of the page itself', () => {
    const { fixture, q } = render();
    fixture.componentInstance.failure.set({ unknown: 'quota_spent' });
    fixture.detectChanges();
    expect(q('x-error')?.textContent).toMatch(/^\s*Could not be read\s+Code quota_spent\.\s*$/);

    fixture.componentInstance.failure.set({ unknown: PAGE_FAULT });
    fixture.detectChanges();
    expect(q('x-error')?.textContent).toContain('Une faute de la page.');
  });

  it('adds nothing to the words of the page for a lost connection', () => {
    const { fixture, q } = render();
    fixture.componentInstance.failure.set('network');
    fixture.detectChanges();
    expect(q('x-error')?.textContent?.trim()).toBe('Could not be read');
  });

  it('offers no « Réessayer » under a refused save, which reading again would not undo', () => {
    const { fixture, q } = render();
    fixture.componentInstance.retryable.set(false);
    fixture.detectChanges();

    expect(q('x-error')?.textContent?.trim()).toBe('Could not be read');
    expect(q('x-retry')).toBeNull();
  });
});
