// SPDX-License-Identifier: AGPL-3.0-or-later

import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideTranslateService, TranslateService } from '@ngx-translate/core';
import { PAGE_FAULT, type ReadFailure } from '../errors/unknown-refusal';
import { PanelFailed } from './panel-failed';

@Component({
  imports: [PanelFailed],
  template: `
    <app-panel-failed
      title="nav.stock"
      testId="x-error"
      retryTestId="x-retry"
      [failure]="failure()"
      (retry)="asked = asked + 1"
    />
  `,
})
class Host {
  readonly failure = signal<ReadFailure | null>(null);
  asked = 0;
}

describe('PanelFailed', () => {
  function render() {
    TestBed.configureTestingModule({
      imports: [Host],
      providers: [provideTranslateService({ lang: 'fr', fallbackLang: 'fr' })],
    });
    TestBed.inject(TranslateService).setTranslation('fr', {
      nav: { stock: 'Stock' },
      feedback: {
        retry: 'Réessayer',
        panel_failed: 'Le panneau {{panel}} n’a pas pu être lu.',
        retry_panel: 'Réessayer : {{panel}}',
        unknown_refusal: 'Code {{code}}.',
        page_fault: 'Une faute de la page.',
      },
    });
    const fixture = TestBed.createComponent(Host);
    fixture.detectChanges();
    const q = (testId: string): HTMLElement | null =>
      fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
    const said = (): string => q('x-error')!.querySelector('span')!.textContent!.trim();
    return { fixture, q, said };
  }

  it('names the panel in its words and in its button, which reads it again', () => {
    const { fixture, q, said } = render();

    expect(q('x-error')?.getAttribute('role')).toBe('alert');
    expect(said()).toBe('Le panneau Stock n’a pas pu être lu.');
    expect(q('x-retry')?.textContent?.trim()).toBe('Réessayer');
    expect(q('x-retry')?.getAttribute('aria-label')).toBe('Réessayer : Stock');
    q('x-retry')!.click();
    expect(fixture.componentInstance.asked).toBe(1);
  });

  it('names what the API answered, and a fault of the page itself, but nothing for a lost connection', () => {
    const { fixture, said } = render();
    fixture.componentInstance.failure.set({ unknown: 'quota_spent' });
    fixture.detectChanges();
    expect(said()).toMatch(/^Le panneau Stock n’a pas pu être lu\.\s+Code quota_spent\.$/);

    fixture.componentInstance.failure.set({ unknown: PAGE_FAULT });
    fixture.detectChanges();
    expect(said()).toContain('Une faute de la page.');

    fixture.componentInstance.failure.set('network');
    fixture.detectChanges();
    expect(said()).toBe('Le panneau Stock n’a pas pu être lu.');
  });
});
