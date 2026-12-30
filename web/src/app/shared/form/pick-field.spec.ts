// SPDX-License-Identifier: AGPL-3.0-or-later

import { Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter } from '@angular/router';
import { provideTranslateService } from '@ngx-translate/core';
import type { ExplainNone, NoneFound } from '../unoffered/unoffered-products';
import { PickField, type PickOption } from './pick-field';

const SCREW: PickOption = { id: 'p1', code: 'VIS-6X40', name: 'Vis 6x40' };
const BOLT: PickOption = { id: 'p2', code: 'BOU-001', name: 'Boulon inox' };

@Component({
  imports: [PickField],
  template: `
    <app-pick-field
      label="Produit"
      testId="pick"
      [search]="search"
      [value]="chosen()"
      [clearable]="true"
      noneLabel="Aucun produit"
      noneFoundLabel="Rien trouvé"
      [explainNone]="explain"
      [inputId]="outside() ? 'expense-form-vendorId' : ''"
      [labelInside]="!outside()"
      [readsScan]="pageReads() ? read : null"
      [clearsAfterPick]="clears()"
      (picked)="taken.set($event)"
      (scanned)="scans.push($event)"
    />
  `,
})
class Host {
  readonly outside = signal(false);
  readonly clears = signal(false);
  readonly chosen = signal<PickOption | null>(null);
  readonly taken = signal<PickOption | null | undefined>(undefined);
  readonly asked: string[] = [];
  readonly scans: string[] = [];
  /** Whether the page reads scans itself, and what it was handed. */
  readonly pageReads = signal(false);
  readonly handed: string[] = [];
  readonly read = (code: string): void => {
    this.handed.push(code);
  };
  /** What the API answers; null as a facade answers a search it could not read, 'throws' as a raw call fails. */
  answer: readonly PickOption[] | null | 'throws' = [SCREW, BOLT];
  /** The words the field asked why it found nothing for. */
  readonly explainedFor: string[] = [];
  /** What the screen says of an empty answer; null for a screen that cannot tell why. */
  why: NoneFound | null = null;
  explain: ExplainNone | null = (words) => {
    this.explainedFor.push(words);
    return Promise.resolve(this.why);
  };
  /** When set, the question asked on no words waits for this before answering, as a slow API does. */
  firstAnswer: Promise<void> | null = null;
  /** When set, a question asked on words waits for this before answering. */
  held: Promise<void> | null = null;

  readonly search = async (words: string): Promise<readonly PickOption[] | null> => {
    this.asked.push(words);
    if (words === '' && this.firstAnswer !== null) {
      await this.firstAnswer;
      return [BOLT, SCREW];
    }
    const answer = this.answer;
    if (words !== '') await this.held;
    if (answer === 'throws') throw new Error('no answer');

    return answer;
  };
}

describe('PickField', () => {
  let fixture: ComponentFixture<Host>;
  let host: Host;

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  /** The field waits for the typing to stop, so the clock has to be moved for anything to be asked. */
  async function type(words: string): Promise<void> {
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    input.value = words;
    input.dispatchEvent(new Event('input'));
    await settle();
    vi.advanceTimersByTime(400);
    await settle();
    await Promise.resolve();
    await settle();
  }

  const options = (): HTMLElement[] =>
    Array.from(document.querySelectorAll('mat-option')) as HTMLElement[];

  /**
   * What a keyboard wedge does: every character at once, then Enter, with nothing moving the clock between them.
   * The Enter is dispatched in the same synchronous block as the last character, which is what makes it a burst —
   * a pause there would be a person typing, and the field must then behave as it always has.
   */
  function scan(code: string): boolean {
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    input.dispatchEvent(new Event('focusin'));
    for (let at = 1; at <= code.length; at += 1) {
      input.value = code.slice(0, at);
      input.dispatchEvent(new Event('input'));
    }
    const enter = new KeyboardEvent('keydown', {
      key: 'Enter',
      keyCode: 13,
      bubbles: true,
      cancelable: true,
    });
    input.dispatchEvent(enter);

    return enter.defaultPrevented;
  }

  /** Material's autocomplete reads `keyCode`, as a real browser sets it and jsdom does not. */
  async function pressEnter(): Promise<void> {
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    input.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Enter', keyCode: 13, bubbles: true, cancelable: true }),
    );
    await settle();
  }

  beforeEach(async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    TestBed.configureTestingModule({
      imports: [Host],
      providers: [
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        provideRouter([]),
        provideTranslateService(),
      ],
    });
    fixture = TestBed.createComponent(Host);
    host = fixture.componentInstance;
    await settle();
    await Promise.resolve();
    await settle();
  });

  afterEach(() => vi.useRealTimers());

  it('asks the API once with nothing typed, so the box opens on the first few', () => {
    expect(host.asked).toEqual(['']);
  });

  it('waits for the typing to stop before asking, and asks once for a burst', async () => {
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    for (const words of ['b', 'bo', 'bou']) {
      input.value = words;
      input.dispatchEvent(new Event('input'));
      await settle();
      vi.advanceTimersByTime(100);
    }
    expect(host.asked).toEqual(['']);

    vi.advanceTimersByTime(400);
    await settle();
    await Promise.resolve();
    await settle();

    // One question for the burst, not one per keystroke.
    expect(host.asked).toEqual(['', 'bou']);
  });

  it('offers what the API answered, and emits the whole row when one is taken', async () => {
    await type('bou');
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    input.dispatchEvent(new Event('focusin'));
    await settle();

    const shown = options().map((option) => option.textContent?.trim());
    expect(shown).toContain('BOU-001 · Boulon inox');

    const bolt = options().find((option) => option.textContent?.includes('BOU-001'));
    bolt?.click();
    await settle();

    expect(host.taken()).toEqual(BOLT);
    expect(input.value).toBe('BOU-001 · Boulon inox');
  });

  it('says the name alone of a row that carries no code, in the list and in the box', async () => {
    host.answer = [{ id: 'c1', code: '', name: 'Boissons › Jus' }];
    await type('jus');
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    input.dispatchEvent(new Event('focusin'));
    await settle();

    const row = document.querySelector('[data-testid="pick-option-c1"]') as HTMLElement;
    expect(row.textContent?.trim()).toBe('Boissons › Jus');
    row.click();
    await settle();
    expect(input.value).toBe('Boissons › Jus');
  });

  it('draws the picture a row brings beside its words, a plain mark where it has none, and nothing where the page sends none', async () => {
    host.answer = [
      { ...SCREW, picture: '/photos/screw?size=small' },
      { ...BOLT, picture: null },
      { id: 'p3', code: 'SRV-01', name: 'Pose' },
    ];
    await type('o');
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    input.dispatchEvent(new Event('focusin'));
    await settle();

    const option = (id: string): HTMLElement =>
      document.querySelector(`[data-testid="pick-option-${id}"]`) as HTMLElement;
    const picture = option('p1').querySelector('img');
    expect(picture?.getAttribute('src')).toBe('/photos/screw?size=small');
    expect(picture?.getAttribute('alt')).toBe('');
    expect(option('p1').textContent?.trim()).toBe('VIS-6X40 · Vis 6x40');
    expect(option('p2').querySelector('img')).toBeNull();
    expect(option('p2').querySelector('[data-testid="pick-picture-none"]')).not.toBeNull();
    expect(option('p3').querySelector('img, [data-testid="pick-picture-none"]')).toBeNull();
  });

  it('offers "none of them" only where nothing is an answer, and emits null for it', async () => {
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    input.dispatchEvent(new Event('focusin'));
    await settle();

    const none = options().find((option) => option.textContent?.includes('Aucun produit'));
    expect(none).toBeDefined();
    none?.click();
    await settle();

    expect(host.taken()).toBeNull();
  });

  it('says nothing was found only once an answer has come back', async () => {
    host.answer = [];
    await type('zzz');
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    input.dispatchEvent(new Event('focusin'));
    await settle();

    expect(options().map((o) => o.textContent?.trim())).toContain('Rien trouvé');
  });

  describe('when the answer is empty', () => {
    const DEACTIVATED: NoneFound = {
      sentences: ['2 produits désactivés correspondent.', '1 service correspond.'],
      link: {
        label: 'Voir les produits désactivés',
        path: '/products',
        query: { q: 'caf', status: 'inactive' },
      },
    };
    const link = (): HTMLAnchorElement | null =>
      fixture.nativeElement.querySelector('[data-testid="pick-unoffered-link"]');

    async function opened(): Promise<string[]> {
      const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
      input.dispatchEvent(new Event('focusin'));
      await settle();
      return options().map((o) => o.textContent?.trim() ?? '');
    }

    it('says why it found nothing, and offers the way to what would answer under the field', async () => {
      host.answer = [];
      host.why = DEACTIVATED;
      await type('caf');

      const shown = await opened();
      expect(shown).toContain('2 produits désactivés correspondent. 1 service correspond.');
      expect(shown).not.toContain('Rien trouvé');
      // Under the field, where Tab reaches it: a row of the list cannot be focused while the box keeps the focus.
      expect(link()?.textContent?.trim()).toBe('Voir les produits désactivés');
      expect(link()?.getAttribute('href')).toBe('/products?q=caf&status=inactive');
    });

    it('asks why only for words typed that found nothing', async () => {
      host.why = DEACTIVATED;
      await type('vis');
      host.answer = [];
      await type('   ');
      expect(host.explainedFor).toEqual([]);

      await type('caf');
      expect(host.explainedFor).toEqual(['caf']);

      // Words finding something again take the reason and its way away.
      host.answer = [SCREW];
      await type('vis');
      expect(link()).toBeNull();
      expect(await opened()).not.toContain(
        '2 produits désactivés correspondent. 1 service correspond.',
      );
    });

    it('says only that none was found where the screen cannot tell why', async () => {
      host.answer = [];
      await type('zzz');

      expect(host.explainedFor).toEqual(['zzz']);
      expect(await opened()).toContain('Rien trouvé');
      expect(link()).toBeNull();
    });

    it('says why a scanned code found nothing', async () => {
      host.answer = [];
      host.why = DEACTIVATED;
      scan('3017620422003');
      await settle();
      await Promise.resolve();
      await settle();

      expect(host.explainedFor).toContain('3017620422003');
      expect(link()).not.toBeNull();
    });
  });

  describe('when the search does not get through', () => {
    const line = (): HTMLElement | null =>
      document.querySelector('[data-testid="pick-unanswered"]');
    const box = (): HTMLInputElement =>
      fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;

    async function focus(): Promise<void> {
      box().dispatchEvent(new Event('focus'));
      box().dispatchEvent(new Event('focusin'));
      await settle();
      await Promise.resolve();
      await settle();
    }

    it.each([['answered as unread', null] as const, ['left to fail', 'throws'] as const])(
      'says so, never that nothing exists: %s',
      async (_, answer) => {
        await focus();
        host.answer = answer;
        await type('vis');

        expect(document.querySelector('[data-testid="pick-none-found"]')).toBeNull();
        const row = document.querySelector('[data-testid="pick-option-unanswered"]');
        expect(row?.textContent?.trim()).toBe('form.search_unanswered');
        expect(line()?.textContent?.trim()).toBe('form.search_unanswered');
        expect(line()?.getAttribute('role')).toBe('alert');
        // Nothing says the record does not exist, so nothing explains why it would not be offered either.
        expect(host.explainedFor).toEqual([]);
      },
    );

    it('asks the same words again on « Réessayer », and offers what comes', async () => {
      await focus();
      host.answer = null;
      await type('vis');
      host.answer = [SCREW];
      host.asked.length = 0;

      (document.querySelector('[data-testid="pick-search-again"]') as HTMLElement).click();
      await settle();
      await Promise.resolve();
      await settle();

      expect(host.asked).toEqual(['vis']);
      expect(line()).toBeNull();
      expect(document.querySelector('[data-testid="pick-option-p1"]')).not.toBeNull();
    });

    it('says nothing of a question asked before anyone came to the field, and asks it again when they do', async () => {
      fixture.destroy();
      fixture = TestBed.createComponent(Host);
      host = fixture.componentInstance;
      host.answer = null;
      host.firstAnswer = null;
      await settle();
      await Promise.resolve();
      await settle();
      expect(line()).toBeNull();

      host.answer = [SCREW];
      await focus();
      expect(host.asked).toEqual(['', '']);
      expect(line()).toBeNull();
      expect(document.querySelector('[data-testid="pick-option-p1"]')).not.toBeNull();
    });

    it('says so of a code scanned, and takes nothing', async () => {
      host.answer = null;
      scan('3401234567890');
      await settle();
      await Promise.resolve();
      await settle();

      expect(host.taken()).toBeUndefined();
      expect(line()).not.toBeNull();
      expect(document.querySelector('[data-testid="pick-none-found"]')).toBeNull();
    });
  });

  /**
   * Inside a descriptor form every field's label sits ABOVE its box, with "· facultatif" beside it. A picker there
   * takes that label instead of drawing its own inside the box, and wears the id the label points at, so what names
   * it is the one label a person reads.
   */
  it('leaves its label to the form around it when that form names the control', async () => {
    host.outside.set(true);
    await settle();

    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    expect(input.id).toBe('expense-form-vendorId');
    expect(fixture.nativeElement.querySelector('mat-label')).toBeNull();
  });

  /** Standing alone it names itself, and keeps the id Material gives every input of its own accord. */
  it('draws its own label when nothing else names it', () => {
    expect(fixture.nativeElement.querySelector('mat-label')?.textContent).toContain('Produit');
    expect(
      (fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement).id,
    ).not.toBe('expense-form-vendorId');
  });

  /**
   * Enter takes the row under the cursor. The trap this pins: "none of them" is an option like any other, so a
   * list that offers it FIRST would hand Enter a null on every clearable field — a person typing a reference and
   * pressing Enter would clear the field instead of filling it.
   */
  it('takes the first row on Enter, never "none of them"', async () => {
    await type('bou');
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    input.dispatchEvent(new Event('focusin'));
    await settle();

    await pressEnter();

    expect(host.taken()).toEqual(SCREW);
  });

  /**
   * A scanner types faster than any hand and presses Enter itself. The 300 ms pause the field waits for never
   * elapses, so without this the search is never asked and the Enter submits the form around it.
   */
  it('hands a scan whole to a page that reads scans itself, and keeps its own words', async () => {
    host.pageReads.set(true);
    host.chosen.set(BOLT);
    await settle();
    host.answer = [SCREW];
    host.asked.length = 0;

    const stopped = scan(']C1010619123456789710L-42');
    await settle();
    await Promise.resolve();
    await settle();

    // The page reads a label's lot and use-by, a location's label, what a search of the words would drop.
    expect(host.handed).toEqual([']C1010619123456789710L-42']);
    expect(stopped).toBe(true);
    expect(host.asked).not.toContain(']C1010619123456789710L-42');
    expect(host.taken()).toBeUndefined();
    expect(host.scans).toEqual([]);
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    expect(input.value).toBe('BOU-001 · Boulon inox');
  });

  it('reads a scanner burst and takes the one match on its Enter', async () => {
    host.answer = [SCREW];

    const stopped = scan('6191234567897');
    await settle();
    await Promise.resolve();
    await settle();

    expect(host.asked).toContain('6191234567897');
    expect(host.taken()).toEqual(SCREW);
    // What was scanned travels with the pick, so the screen can ask what the code counts (a pack of twelve).
    expect(host.scans).toEqual(['6191234567897']);
    // The box reads the row taken, not the code the scanner typed, whether or not the screen hands it back.
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    expect(input.value).toBe('VIS-6X40 · Vis 6x40');
    // The form around the field must not receive that Enter as a submit.
    expect(stopped).toBe(true);
  });

  /**
   * A page busy for a moment (rendering a list) delivers a scanner's keys late and together. They are timed by when
   * they were typed, which each event carries, not by when the field got to them: read the second way, the moment the
   * page was busy splits one scan into two and the Enter lands as a person's.
   */
  it('reads a burst the page delivered late as one scan, by when its keys were typed', async () => {
    host.answer = [SCREW];
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    input.dispatchEvent(new Event('focusin'));
    const typedAt = performance.now();
    const code = '6191234567897';
    for (let at = 1; at <= code.length; at += 1) {
      // The page was busy for 100 ms before the last key: the gap the field decides on.
      if (at === code.length) vi.advanceTimersByTime(100);
      input.value = code.slice(0, at);
      const typed = new Event('input');
      Object.defineProperty(typed, 'timeStamp', { value: typedAt + at });
      input.dispatchEvent(typed);
    }
    const enter = new KeyboardEvent('keydown', { key: 'Enter', keyCode: 13, cancelable: true });
    input.dispatchEvent(enter);
    await settle();
    await Promise.resolve();
    await settle();

    expect(enter.defaultPrevented).toBe(true);
    expect(host.scans).toEqual([code]);
  });

  /**
   * A scan right after the field is focused: the question the focus asked (no words) answers in the middle of the
   * burst. Its rows belong to before the scan, and the Enter must not take the first of them.
   */
  it('takes the scan’s own match even when an older answer lands during the burst', async () => {
    let release!: () => void;
    fixture = TestBed.createComponent(Host);
    host = fixture.componentInstance;
    host.firstAnswer = new Promise<void>((resolve) => (release = resolve));
    host.answer = [SCREW];
    await settle();

    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    input.dispatchEvent(new Event('focusin'));
    const code = '6191234567897';
    for (let at = 1; at <= code.length; at += 1) {
      input.value = code.slice(0, at);
      input.dispatchEvent(new Event('input'));
      if (at === 6) {
        release();
        await Promise.resolve();
        await Promise.resolve();
        fixture.detectChanges();
      }
    }
    input.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Enter', keyCode: 13, bubbles: true, cancelable: true }),
    );
    await settle();
    await Promise.resolve();
    await settle();

    expect(host.taken()).toEqual(SCREW);
  });

  describe('a scan the API answers slowly', () => {
    const box = (): HTMLInputElement =>
      fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    let answers!: () => void;

    beforeEach(() => {
      host.answer = [SCREW];
      host.held = new Promise<void>((resolve) => (answers = resolve));
    });

    async function answered(): Promise<void> {
      answers();
      for (let turn = 0; turn < 4; turn += 1) {
        await Promise.resolve();
        await settle();
      }
    }

    it('is taken when it comes, though the pause asked the same words meanwhile', async () => {
      scan('6191234567897');
      await settle();
      vi.advanceTimersByTime(400);
      await settle();
      expect(host.taken()).toBeUndefined();

      await answered();

      expect(host.taken()).toEqual(SCREW);
      expect(host.scans).toEqual(['6191234567897']);
    });

    it('is dropped once the person has typed something else', async () => {
      scan('6191234567897');
      await settle();
      // A hand, long after the scanner's last key.
      vi.advanceTimersByTime(300);
      box().value = 'BOU';
      box().dispatchEvent(new Event('input'));
      await settle();

      await answered();

      expect(box().value).toBe('BOU');
      expect(host.taken()).toBeUndefined();
      expect(host.scans).toEqual([]);
    });

    it('leaves the words read selected, so the next scan takes their place', async () => {
      box().focus();
      scan('6191234567897');
      await settle();
      expect([box().selectionStart, box().selectionEnd]).toEqual([0, 13]);

      await answered();

      expect(box().value).toBe('VIS-6X40 · Vis 6x40');
      expect([box().selectionStart, box().selectionEnd]).toEqual([0, box().value.length]);
    });

    it('empties a box that gathers several records, as a row clicked does', async () => {
      host.clears.set(true);
      await settle();
      scan('6191234567897');
      await answered();

      expect(host.taken()).toEqual(SCREW);
      expect(box().value).toBe('');
    });
  });

  /** Several matches is a question, not a guess: the list is offered and nothing is emitted. */
  it('offers the choice instead of guessing when a burst matches several', async () => {
    host.answer = [SCREW, BOLT];

    scan('ATL-VIS');
    await settle();
    await Promise.resolve();
    await settle();

    // Asked for the scanned code, not merely showing what the empty first search had left on screen.
    expect(host.asked).toContain('ATL-VIS');
    expect(host.taken()).toBeUndefined();
    expect(host.scans).toEqual([]);
    const shown = options().map((option) => option.textContent?.trim());
    expect(shown).toContain('VIS-6X40 · Vis 6x40');
    expect(shown).toContain('BOU-001 · Boulon inox');
  });

  /** Typing at a human pace is not a burst: the field keeps waiting for the pause, as it always did. */
  it('leaves a person typing alone', async () => {
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    for (const words of ['b', 'bo', 'bou']) {
      input.value = words;
      input.dispatchEvent(new Event('input'));
      await settle();
      vi.advanceTimersByTime(100);
    }
    const enter = new KeyboardEvent('keydown', {
      key: 'Enter',
      keyCode: 13,
      bubbles: true,
      cancelable: true,
    });
    input.dispatchEvent(enter);
    await settle();

    // Nothing was asked ahead of the pause, and the Enter was left to the form around the field.
    expect(host.asked).toEqual(['']);
    expect(enter.defaultPrevented).toBe(false);
  });

  /** The field never looks a record up: what it shows is what the record itself says. */
  it('shows what was picked before without asking the API for it', async () => {
    host.chosen.set(SCREW);
    await settle();

    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    expect(input.value).toBe('VIS-6X40 · Vis 6x40');
    // Showing what is already picked asks nothing.
    expect(host.asked).toEqual(['']);
  });

  /**
   * A screen that builds the picked row afresh on every check — a document line reading it from its controls — hands
   * over a new but equal object each time. That is the same pick, and what the person types over it must stay.
   */
  it('keeps what is typed over a pick when the screen hands the same pick again', async () => {
    host.chosen.set(SCREW);
    await settle();
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;

    input.value = 'BOU';
    input.dispatchEvent(new Event('input'));
    host.chosen.set({ ...SCREW });
    await settle();

    expect(input.value).toBe('BOU');

    // Another pick is another pick: the box shows it.
    host.chosen.set(BOLT);
    await settle();
    expect(input.value).toBe('BOU-001 · Boulon inox');
  });

  /**
   * Words typed over a pick and then abandoned would leave the box saying one thing while the record holds another
   * (docs/SPEC.md § 7, 2026-09-24, overnight row 6): leaving the field puts the pick's own words back.
   */
  it('puts the pick’s words back when the person leaves without choosing', async () => {
    host.chosen.set(SCREW);
    await settle();
    await type('bou');
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    expect(input.value).toBe('bou');

    input.dispatchEvent(new Event('blur'));
    await settle();

    expect(input.value).toBe('VIS-6X40 · Vis 6x40');
    // Nothing was chosen, so nothing is emitted: the record keeps its pick.
    expect(host.taken()).toBeUndefined();

    // The list is asked afresh with no words, so it does not reopen on what was abandoned.
    vi.advanceTimersByTime(400);
    await settle();
    expect(host.asked).toEqual(['', 'bou', '']);
  });

  it('keeps what is typed on leaving when nothing was ever picked', async () => {
    await type('bou');
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;

    input.dispatchEvent(new Event('blur'));
    await settle();

    expect(input.value).toBe('bou');
  });

  /** A click on a row moves the focus out of the box before the row is taken: the list must still take it. */
  it('still takes a row clicked while the list is open', async () => {
    host.chosen.set(SCREW);
    await settle();
    await type('bou');
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    input.dispatchEvent(new Event('focusin'));
    await settle();

    input.dispatchEvent(new Event('blur'));
    await settle();
    expect(input.value).toBe('bou');

    options()
      .find((option) => option.textContent?.includes('BOU-001'))
      ?.click();
    await settle();

    expect(host.taken()).toEqual(BOLT);
    expect(input.value).toBe('BOU-001 · Boulon inox');
  });

  it('puts the pick’s words back when the list closes after the person has left', async () => {
    host.chosen.set(SCREW);
    await settle();
    await type('bou');
    const input = fixture.nativeElement.querySelector('[data-testid="pick"]') as HTMLInputElement;
    input.dispatchEvent(new Event('focusin'));
    await settle();
    input.dispatchEvent(new Event('blur'));
    await settle();

    // Material closes the list on a click outside it; Escape closes it the same way.
    input.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27, bubbles: true, cancelable: true }),
    );
    await settle();

    expect(input.value).toBe('VIS-6X40 · Vis 6x40');
    expect(host.taken()).toBeUndefined();
  });
});
