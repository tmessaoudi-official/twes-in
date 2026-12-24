// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { beforeEach, describe, expect, it } from 'vitest';
import { FileDrop } from './file-drop';
import type { FieldError } from './form-builder';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      form: {
        file: {
          drop: 'or drop it here',
          limits: '{{types}} · up to {{size}}',
          limits_files: '{{types}} · up to {{size}} and {{max}} files',
          refused: 'Not accepted: {{types}}.',
          too_large: 'Over {{size}}.',
          empty_said: 'Empty: choose another.',
          not_kept: 'Not attached: {{names}}.',
          one_only: 'One file at a time.',
          mb: '{{count}} MB',
          kb: '{{count}} KB',
        },
      },
    });
  }
}

@Component({
  imports: [FileDrop],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<app-file-drop
    label="Choose a logo"
    accept="image/png,image/jpeg,.webp"
    [maxBytes]="2097152"
    testId="logo"
    (picked)="got.push($event)"
  />`,
})
class Host {
  readonly got: File[] = [];
}

@Component({
  imports: [FileDrop],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<app-file-drop
    label="Choose a receipt"
    accept="application/pdf"
    [refused]="refused()"
  />`,
})
class RefusedHost {
  readonly refused = signal<FieldError | null>({ key: 'form.file.empty_said', params: {} });
}

@Component({
  imports: [FileDrop],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<app-file-drop
    label="Attach a file"
    accept="application/pdf,image/gif"
    [maxBytes]="10485760"
    [maxFiles]="3"
  />`,
})
class CountedHost {}

@Component({
  imports: [FileDrop],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<app-file-drop
    label="Attach files"
    accept="application/pdf"
    testId="several"
    [several]="keep()"
  />`,
})
class SeveralHost {
  readonly sent: string[] = [];
  /** The names the API refuses. */
  refuses: readonly string[] = [];
  readonly keep = signal((file: File): Promise<boolean> => {
    this.sent.push(file.name);
    return Promise.resolve(!this.refuses.includes(file.name));
  });
}

const bare = (text: string | null | undefined): string | undefined =>
  text?.replace(/[\u2068\u2069]/g, '');

describe('FileDrop', () => {
  let fixture: ComponentFixture<Host>;
  const q = (id: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${id}"]`);
  const settle = async (): Promise<void> => {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  };
  const drop = async (file: File): Promise<void> => {
    const event = new Event('drop', { bubbles: true, cancelable: true }) as Event & {
      dataTransfer: unknown;
    };
    event.dataTransfer = { files: { item: () => file, length: 1 } };
    q('file-drop-zone')!.dispatchEvent(event);
    await settle();
  };

  const dropAll = async (on: ComponentFixture<unknown>, files: File[]): Promise<void> => {
    const event = new Event('drop', { bubbles: true, cancelable: true }) as Event & {
      dataTransfer: unknown;
    };
    event.dataTransfer = {
      files: { item: (at: number) => files[at] ?? null, length: files.length },
    };
    (on.nativeElement as HTMLElement)
      .querySelector('[data-testid="file-drop-zone"]')!
      .dispatchEvent(event);
    for (let turn = 0; turn < files.length + 2; turn += 1) {
      await Promise.resolve();
      on.detectChanges();
      await on.whenStable();
    }
    on.detectChanges();
  };

  beforeEach(async () => {
    TestBed.configureTestingModule({
      providers: [
        provideTranslateService({
          lang: 'en',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    });
    fixture = TestBed.createComponent(Host);
    await settle();
  });

  it('says what it takes before anything is chosen: the types by name and the size limit', () => {
    expect(q('file-drop-limits')!.textContent).toBe('PNG, JPEG, WEBP · up to 2 MB');
    expect(q('file-drop-zone')!.textContent).toContain('Choose a logo');
    expect(q('file-drop-zone')!.textContent).toContain('or drop it here');
  });

  it('says how many files a record keeps when told, and a type it has no name for by its subtype', async () => {
    const counted = TestBed.createComponent(CountedHost);
    counted.detectChanges();
    await counted.whenStable();
    counted.detectChanges();

    expect(
      (counted.nativeElement as HTMLElement).querySelector('[data-testid="file-drop-limits"]')!
        .textContent,
    ).toBe('PDF, GIF · up to 10 MB and 3 files');
  });

  it('hands over a file dropped on it, and one chosen through the input', async () => {
    const dropped = new File(['x'], 'a.png', { type: 'image/png' });
    await drop(dropped);
    const input = q('logo') as HTMLInputElement;
    const chosen = new File(['y'], 'b.webp', { type: '' });
    Object.defineProperty(input, 'files', { value: { item: () => chosen, length: 1 } });
    input.dispatchEvent(new Event('change'));
    await settle();

    expect(fixture.componentInstance.got).toEqual([dropped, chosen]);
  });

  it('refuses another type and a file over the limit, and says why', async () => {
    await drop(new File(['x'], 'a.pdf', { type: 'application/pdf' }));
    expect(fixture.componentInstance.got).toEqual([]);
    expect(q('file-drop-refused')!.textContent).toContain('Not accepted: PNG, JPEG, WEBP.');
    expect(q('logo')!.getAttribute('aria-describedby')).toBe(q('file-drop-refused')!.id);

    const big = new File(['x'], 'big.png', { type: 'image/png' });
    Object.defineProperty(big, 'size', { value: 3 * 1024 * 1024 });
    await drop(big);
    expect(fixture.componentInstance.got).toEqual([]);
    expect(q('file-drop-refused')!.textContent).toContain('Over 2 MB.');
  });

  it('refuses several files where one is wanted, and says so, rather than keeping the first in silence', async () => {
    await dropAll(fixture, [
      new File(['x'], 'a.png', { type: 'image/png' }),
      new File(['y'], 'b.png', { type: 'image/png' }),
    ]);

    expect(fixture.componentInstance.got).toEqual([]);
    expect(q('file-drop-refused')!.textContent).toContain('One file at a time.');
  });

  describe('for several files', () => {
    let several: ComponentFixture<SeveralHost>;
    const pdf = (name: string): File => new File(['x'], name, { type: 'application/pdf' });
    const at = (id: string): HTMLElement | null =>
      several.nativeElement.querySelector(`[data-testid="${id}"]`);

    beforeEach(async () => {
      several = TestBed.createComponent(SeveralHost);
      several.detectChanges();
      await several.whenStable();
    });

    it('hands each one over in turn, and lets several be chosen', async () => {
      await dropAll(several, [pdf('a.pdf'), pdf('b.pdf'), pdf('c.pdf')]);

      expect(several.componentInstance.sent).toEqual(['a.pdf', 'b.pdf', 'c.pdf']);
      expect(at('file-drop-left-out')).toBeNull();
      expect((at('several') as HTMLInputElement).multiple).toBe(true);
    });

    it('takes the ones it can and names the one of another type', async () => {
      await dropAll(several, [pdf('a.pdf'), new File(['x'], 'b.exe'), pdf('c.pdf')]);

      expect(several.componentInstance.sent).toEqual(['a.pdf', 'c.pdf']);
      expect(at('file-drop-refused')!.textContent).toContain('Not accepted: PDF.');
      expect(bare(at('file-drop-left-out')!.textContent)).toBe('Not attached: b.exe.');
    });

    it('stops at the first the API refuses, and names it and those after it', async () => {
      several.componentInstance.refuses = ['b.pdf'];
      await dropAll(several, [pdf('a.pdf'), pdf('b.pdf'), pdf('c.pdf')]);

      expect(several.componentInstance.sent).toEqual(['a.pdf', 'b.pdf']);
      expect(bare(at('file-drop-left-out')!.textContent)).toBe('Not attached: b.pdf, c.pdf.');
    });

    it('sends them all to the record they were chosen on, whatever the page shows since', async () => {
      const elsewhere: string[] = [];
      const kept: string[] = [];
      several.componentInstance.keep.set((file) => {
        kept.push(file.name);
        several.componentInstance.keep.set((other) => {
          elsewhere.push(other.name);
          return Promise.resolve(true);
        });
        several.detectChanges();
        return Promise.resolve(true);
      });
      several.detectChanges();
      await dropAll(several, [pdf('a.pdf'), pdf('b.pdf')]);

      expect(kept).toEqual(['a.pdf', 'b.pdf']);
      expect(elsewhere).toEqual([]);
    });
  });

  it('says where it takes a file what the API refused of the one sent, until the page lets it go', async () => {
    const refused = TestBed.createComponent(RefusedHost);
    refused.detectChanges();
    await refused.whenStable();
    refused.detectChanges();
    const said = (): string | undefined =>
      (refused.nativeElement as HTMLElement).querySelector('[data-testid="file-drop-refused"]')
        ?.textContent;

    expect(said()).toBe('Empty: choose another.');

    refused.componentInstance.refused.set(null);
    refused.detectChanges();
    expect(said()).toBeUndefined();
  });
});
