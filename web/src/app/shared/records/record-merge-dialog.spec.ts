// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import {
  provideTranslateCompiler,
  provideTranslateService,
  TranslateService,
} from '@ngx-translate/core';
import { FormatFacade } from '../i18n/format-facade';
import { PluralCompiler } from '../i18n/plural-compiler';
import { Session } from '../session/session';
import {
  RecordMergeDialog,
  type MergeCandidate,
  type RecordMergeDialogData,
} from './record-merge-dialog';
import { figuresIn } from '../testing/format';

/** The French texts the dialog says; the parity spec holds the shipped files to these keys. */
const FR = {
  records: {
    merge: {
      title: 'Fusionner {{what}}',
      keep: 'La fiche gardée',
      goes: '« {{name}} » disparaît ; ce qui nomme cette fiche passe dans la fiche gardée : {{moves}}.',
      goes_empty: '« {{name}} » disparaît ; rien ne nomme cette fiche.',
      settings: 'Les réglages par défaut passent aussi.',
      undo_hint: 'La fusion peut être annulée pendant 24 heures.',
      cancel: 'Ne rien fusionner',
      confirm: 'Fusionner',
    },
    tables: {
      product: '{{count}} {count, plural, one {produit} other {produits}}',
      product_category: '{{count}} {count, plural, one {sous-catégorie} other {sous-catégories}}',
    },
    recent: {
      subjects: {
        product_category:
          '{{count}} {count, plural, one {catégorie de produits} other {catégories de produits}}',
      },
    },
  },
};

const DATA: RecordMergeDialogData = {
  subject: 'product_category',
  candidates: [
    { id: 'c1', label: 'Visserie', moves: [{ table: 'product', count: 3 }] },
    {
      id: 'c2',
      label: 'Vis',
      moves: [
        { table: 'product', count: 2 },
        { table: 'product_category', count: 1 },
      ],
    },
    { id: 'c3', label: 'Clous', moves: [{ table: 'product', count: 0 }] },
  ],
  settings: true,
};

describe('RecordMergeDialog', () => {
  const close = vi.fn();
  let root: HTMLElement;
  let detect: () => void;

  beforeEach(() => {
    close.mockReset();
    TestBed.configureTestingModule({
      imports: [RecordMergeDialog],
      providers: [
        provideTranslateService({ fallbackLang: 'fr' }),
        provideTranslateCompiler(PluralCompiler),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: MatDialogRef, useValue: { close } },
        { provide: MAT_DIALOG_DATA, useValue: DATA },
        { provide: FormatFacade, useValue: { ...figuresIn(), amount: (value: string) => value } },
      ],
    });
    const translate = TestBed.inject(TranslateService);
    translate.setTranslation('fr', FR);
    translate.use('fr');
    const fixture = TestBed.createComponent(RecordMergeDialog);
    fixture.detectChanges();
    root = fixture.nativeElement as HTMLElement;
    detect = () => fixture.detectChanges();
  });

  const preview = (): string[] =>
    [...root.querySelectorAll('[data-testid="record-merge-preview"] li')].map(
      (line) => line.textContent?.trim() ?? '',
    );

  const click = (testId: string): void => {
    root.querySelector<HTMLElement>(`[data-testid="${testId}"]`)?.click();
    detect();
  };

  it('names the records in its title and keeps the first ticked unless told otherwise', () => {
    expect(root.querySelector('[data-testid="record-merge-title"]')?.textContent).toContain(
      'Fusionner 3 catégories de produits',
    );
    expect(root.querySelector('[data-testid="record-merge-keep-c1"] input')).toHaveProperty(
      'checked',
      true,
    );
    click('record-merge-confirm');
    expect(close).toHaveBeenCalledWith({ id: 'c1', label: 'Visserie' });
  });

  it('says what happens to each record but the one kept, before anything runs', () => {
    expect(preview()).toEqual([
      '« Vis » disparaît ; ce qui nomme cette fiche passe dans la fiche gardée : 2 produits et 1 sous-catégorie.',
      '« Clous » disparaît ; rien ne nomme cette fiche.',
    ]);
    expect(root.textContent).toContain('Les réglages par défaut passent aussi.');
    expect(root.textContent).toContain('La fusion peut être annulée pendant 24 heures.');
  });

  it('follows the record picked to keep, and answers it', () => {
    root.querySelector<HTMLInputElement>('[data-testid="record-merge-keep-c2"] input')?.click();
    detect();

    expect(preview()[0]).toBe(
      '« Visserie » disparaît ; ce qui nomme cette fiche passe dans la fiche gardée : 3 produits.',
    );
    click('record-merge-confirm');
    expect(close).toHaveBeenCalledWith({ id: 'c2', label: 'Vis' });
  });

  it('merges nothing when the person changes their mind', () => {
    click('record-merge-cancel');
    expect(close).toHaveBeenCalledWith(null);
  });
});

describe('RecordMergeDialog, records merged away as aliases', () => {
  const VENDORS: RecordMergeDialogData = {
    subject: 'vendor',
    candidates: [
      { id: 'v1', label: 'F-001 Sotumag', moves: [], stays: [] },
      {
        id: 'v2',
        label: 'F-002 Sotumag Sfax',
        moves: [{ table: 'purchase_order', count: 1 }],
        stays: [
          { table: 'expense', count: 3 },
          { table: 'stock_movement', count: 0 },
        ],
      },
      {
        id: 'v3',
        label: 'F-003 Sotumag Gabès',
        moves: [],
        stays: [],
      },
      {
        // A table the API counts before any screen words it, read as other records rather than as its key.
        id: 'v4',
        label: 'F-004 Sotumag Sousse',
        moves: [
          { table: 'purchase_order', count: 1 },
          { table: 'vendor_unworded', count: 2 },
        ],
        stays: [],
      },
    ],
    settings: false,
    aliased: true,
  };
  const ALIAS_FR = {
    records: {
      ...FR.records,
      merge: {
        ...FR.records.merge,
        alias:
          '« {{name}} » reste, désactivée, et renvoie vers la fiche gardée. Ce qui passe dans la fiche gardée : {{moves}}.',
        alias_empty:
          '« {{name}} » reste, désactivée, et renvoie vers la fiche gardée. Rien ne passe dans la fiche gardée.',
        alias_stays: 'Ce qui reste au nom de « {{name}} » : {{stays}}.',
        undo_hint_alias: 'Annulable 24 heures, tant que rien n’est reçu au nom de la fiche gardée.',
      },
      tables: {
        purchase_order: '{{count}} {count, plural, one {commande} other {commandes}}',
        expense: '{{count}} {count, plural, one {dépense} other {dépenses}}',
        stock_movement: '{{count}} {count, plural, one {mouvement} other {mouvements}}',
        other: '{{count}} {count, plural, one {autre fiche} other {autres fiches}}',
      },
      recent: {
        subjects: { vendor: '{{count}} {count, plural, one {fournisseur} other {fournisseurs}}' },
      },
    },
  };
  let root: HTMLElement;

  beforeEach(() => {
    TestBed.configureTestingModule({
      imports: [RecordMergeDialog],
      providers: [
        provideTranslateService({ fallbackLang: 'fr' }),
        provideTranslateCompiler(PluralCompiler),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: MatDialogRef, useValue: { close: vi.fn() } },
        { provide: MAT_DIALOG_DATA, useValue: VENDORS },
        { provide: FormatFacade, useValue: { ...figuresIn(), amount: (value: string) => value } },
      ],
    });
    const translate = TestBed.inject(TranslateService);
    translate.setTranslation('fr', ALIAS_FR);
    translate.use('fr');
    const fixture = TestBed.createComponent(RecordMergeDialog);
    fixture.detectChanges();
    root = fixture.nativeElement as HTMLElement;
  });

  it('says each record stays, switched off and pointing at the one kept, with what moves and what stays', () => {
    expect(
      [...root.querySelectorAll('[data-testid="record-merge-preview"] li')].map(
        (line) => line.textContent?.trim() ?? '',
      ),
    ).toEqual([
      '« F-002 Sotumag Sfax » reste, désactivée, et renvoie vers la fiche gardée. Ce qui passe dans la fiche gardée : 1 commande. Ce qui reste au nom de « F-002 Sotumag Sfax » : 3 dépenses.',
      '« F-003 Sotumag Gabès » reste, désactivée, et renvoie vers la fiche gardée. Rien ne passe dans la fiche gardée.',
      '« F-004 Sotumag Sousse » reste, désactivée, et renvoie vers la fiche gardée. Ce qui passe dans la fiche gardée : 1 commande et 2 autres fiches.',
    ]);
    expect(root.textContent).toContain(
      'Annulable 24 heures, tant que rien n’est reçu au nom de la fiche gardée.',
    );
    expect(root.textContent).not.toContain('disparaît');
  });
});

describe('RecordMergeDialog, products carrying their stock', () => {
  const PRODUCTS: RecordMergeDialogData = {
    subject: 'product',
    candidates: [
      {
        id: 'p1',
        label: 'VIS-6',
        moves: [],
        stays: [],
        carries: [{ kind: 'stock', params: { quantity: '1.000', places: 1 } }],
      },
      {
        id: 'p2',
        label: 'VIS-6B',
        moves: [],
        stays: [],
        carries: [{ kind: 'stock', params: { quantity: '5.000', places: 1, value: '10.0000' } }],
      },
      {
        id: 'p3',
        label: 'VIS-6C',
        moves: [],
        stays: [],
        carries: [{ kind: 'stock', params: { quantity: '2.500', places: 2 } }],
      },
      { id: 'p4', label: 'VIS-6D', moves: [], stays: [], carries: [{ kind: 'stock', params: {} }] },
      {
        id: 'p5',
        label: 'VIS-6E',
        moves: [],
        stays: [],
        carries: [{ kind: 'lots_renamed', params: {} }],
      },
    ],
    settings: false,
    aliased: true,
  };
  const CARRIES_FR = {
    records: {
      ...FR.records,
      merge: {
        ...FR.records.merge,
        alias_empty: '« {{name}} » reste.',
        carries: {
          stock:
            'Le stock de « {{name}} » passe : {{quantity}} sur {places, plural, one {{{places}} emplacement} other {{{places}} emplacements}}, d’une valeur de {{value}}.',
          stock_units:
            'Le stock de « {{name}} » passe : {{quantity}} sur {places, plural, one {{{places}} emplacement} other {{{places}} emplacements}}.',
          stock_held: 'Le stock de « {{name}} » passe.',
          other: 'La fusion fera aussi passer d’autres éléments de « {{name}} ».',
        },
      },
      recent: {
        subjects: { product: '{{count}} {count, plural, one {produit} other {produits}}' },
      },
    },
  };
  let root: HTMLElement;
  let detect: () => void;

  beforeEach(() => {
    TestBed.configureTestingModule({
      imports: [RecordMergeDialog],
      providers: [
        provideTranslateService({ fallbackLang: 'fr' }),
        provideTranslateCompiler(PluralCompiler),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: MatDialogRef, useValue: { close: vi.fn() } },
        { provide: MAT_DIALOG_DATA, useValue: PRODUCTS },
        {
          provide: FormatFacade,
          useValue: { ...figuresIn(), amount: (value: string) => `~${value}` },
        },
      ],
    });
    const translate = TestBed.inject(TranslateService);
    translate.setTranslation('fr', CARRIES_FR);
    translate.use('fr');
    const fixture = TestBed.createComponent(RecordMergeDialog);
    fixture.detectChanges();
    root = fixture.nativeElement as HTMLElement;
    detect = () => fixture.detectChanges();
  });

  const preview = (): string[] =>
    [...root.querySelectorAll('[data-testid="record-merge-preview"] li')].map(
      (line) => line.textContent?.trim() ?? '',
    );

  it('says before the merge runs the stock each product merged away carries, its worth only where the API gave it', () => {
    expect(preview()).toEqual([
      '« VIS-6B » reste. Le stock de « VIS-6B » passe : 5 sur 1 emplacement, d’une valeur de ~10.0000.',
      '« VIS-6C » reste. Le stock de « VIS-6C » passe : 2,5 sur 2 emplacements.',
      '« VIS-6D » reste. Le stock de « VIS-6D » passe.',
      '« VIS-6E » reste. La fusion fera aussi passer d’autres éléments de « VIS-6E ».',
    ]);
  });

  it('leaves out the stock of the product kept, which stays where it is', () => {
    root.querySelector<HTMLInputElement>('[data-testid="record-merge-keep-p2"] input')?.click();
    detect();

    expect(preview()[0]).toBe(
      '« VIS-6 » reste. Le stock de « VIS-6 » passe : 1 sur 1 emplacement.',
    );
    expect(preview().join(' ')).not.toContain('VIS-6B');
  });
});

describe('RecordMergeDialog over a refusal it already knows', () => {
  const candidate = (id: string, carries: MergeCandidate['carries']): MergeCandidate => ({
    id,
    label: id.toUpperCase(),
    moves: [],
    carries,
  });

  function open(
    candidates: readonly MergeCandidate[],
    settings = false,
  ): {
    root: HTMLElement;
    keep: (id: string) => void;
  } {
    TestBed.configureTestingModule({
      imports: [RecordMergeDialog],
      providers: [
        provideTranslateService({ fallbackLang: 'fr' }),
        provideTranslateCompiler(PluralCompiler),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: MatDialogRef, useValue: { close: vi.fn() } },
        {
          provide: MAT_DIALOG_DATA,
          useValue: {
            subject: 'customer',
            candidates,
            settings,
          } satisfies RecordMergeDialogData,
        },
        {
          provide: FormatFacade,
          useValue: { ...figuresIn(), amount: (value: string) => `~${value}` },
        },
      ],
    });
    const translate = TestBed.inject(TranslateService);
    translate.setTranslation('fr', {
      ...FR,
      records: {
        ...FR.records,
        merge: {
          ...FR.records.merge,
          carries: {
            stock_held: 'Le stock de « {{name}} » passe.',
            stock_unseen:
              '« {{name}} » détient {{quantity}} sur {places, plural, one {{{places}} emplacement} other {{{places}} emplacements}}.',
            stock_unseen_held: '« {{name}} » détient du stock.',
            cost_pending: 'Une réception de « {{name}} » attend son coût.',
            main_contacts: '« {{name}} » a un contact principal.',
          },
          refused: 'Rien ne peut être fusionné ainsi :',
          main_contacts_lift: 'Laissez un seul contact principal.',
        },
      },
    });
    translate.use('fr');
    const fixture = TestBed.createComponent(RecordMergeDialog);
    fixture.detectChanges();
    const root = fixture.nativeElement as HTMLElement;
    return {
      root,
      keep: (id) => {
        root
          .querySelector<HTMLInputElement>(`[data-testid="record-merge-keep-${id}"] input`)
          ?.click();
        fixture.detectChanges();
      },
    };
  }

  const confirm = (root: HTMLElement): HTMLElement | null =>
    root.querySelector('[data-testid="record-merge-confirm"]');

  it('offers the merge when nothing the records carry refuses it', () => {
    const { root } = open([candidate('c1', []), candidate('c2', [])]);

    expect(confirm(root)).not.toBeNull();
  });

  it('offers no merge the main contacts refuse, whichever record is kept, and says why of each', () => {
    const refused = [{ kind: 'main_contacts', params: {} }];
    const { root, keep } = open([candidate('c1', refused), candidate('c2', refused)]);

    expect(confirm(root)).toBeNull();
    expect(root.textContent).toContain('« C1 » a un contact principal.');
    keep('c2');
    expect(confirm(root)).toBeNull();
    expect(root.textContent).toContain('« C2 » a un contact principal.');
  });

  it('leads with the refusal and how to lift it, and says nothing a merge that will not run would do', () => {
    const contact = { kind: 'main_contacts', params: {} };
    const { root } = open(
      [candidate('c1', [contact]), candidate('c2', [{ kind: 'stock', params: {} }, contact])],
      true,
    );

    const refused = root.querySelector('[data-testid="record-merge-refused"]');
    expect([...refused!.querySelectorAll('p, li')].map((one) => one.textContent?.trim())).toEqual([
      'Rien ne peut être fusionné ainsi :',
      '« C1 » a un contact principal.',
      '« C2 » a un contact principal.',
      'Laissez un seul contact principal.',
    ]);
    const kept = root.querySelector('[data-testid="record-merge-kept"]')!;
    expect(refused!.compareDocumentPosition(kept) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(root.querySelector('[data-testid="record-merge-preview"]')).toBeNull();
    expect(root.textContent).not.toContain('disparaît');
    expect(root.textContent).not.toContain('Les réglages par défaut passent aussi.');
    expect(root.textContent).not.toContain('peut être annulée');
  });

  it('says of the record kept too what refuses the merge whichever is kept, and nothing of what they carry', () => {
    const { root } = open([
      candidate('p1', [{ kind: 'cost_pending', params: {} }]),
      candidate('p2', [{ kind: 'stock', params: {} }]),
      candidate('p3', [{ kind: 'stock_unseen', params: { quantity: '4.000', places: 1 } }]),
    ]);

    expect(
      [...root.querySelectorAll('[data-testid="record-merge-refused"] li')].map((line) =>
        line.textContent?.trim(),
      ),
    ).toEqual(['Une réception de « P1 » attend son coût.', '« P3 » détient 4 sur 1 emplacement.']);
    expect(root.textContent).not.toContain('Le stock de');
  });

  it('says only the refusal another pick lifts, and the whole preview once it is lifted', () => {
    const { root, keep } = open([
      candidate('c1', []),
      candidate('c2', [{ kind: 'stock_unseen', params: {} }]),
    ]);

    expect(root.querySelector('[data-testid="record-merge-refused"]')?.textContent).toContain(
      '« C2 » détient du stock.',
    );
    expect(root.textContent).not.toContain('Laissez un seul contact principal.');
    keep('c2');
    expect(root.querySelector('[data-testid="record-merge-refused"]')).toBeNull();
    expect(root.querySelector('[data-testid="record-merge-preview"]')?.textContent).toContain(
      'rien ne nomme cette fiche.',
    );
    expect(root.textContent).toContain('peut être annulée');
  });

  it('offers the merge again once the record whose stock only a cost reader may carry is the one kept', () => {
    const { root, keep } = open([
      candidate('c1', []),
      candidate('c2', [{ kind: 'stock_unseen', params: {} }]),
    ]);

    expect(confirm(root)).toBeNull();
    keep('c2');
    expect(confirm(root)).not.toBeNull();
  });
});

describe('RecordMergeDialog’s undo window', () => {
  it('says the working company’s own window, which its merges keep, never the operator’s', () => {
    TestBed.configureTestingModule({
      imports: [RecordMergeDialog],
      providers: [
        provideTranslateService({ fallbackLang: 'fr' }),
        provideTranslateCompiler(PluralCompiler),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: MatDialogRef, useValue: { close: vi.fn() } },
        { provide: MAT_DIALOG_DATA, useValue: DATA },
        { provide: FormatFacade, useValue: { ...figuresIn(), amount: (value: string) => value } },
        {
          provide: Session,
          useValue: {
            me: signal({
              user: { id: 'u1' },
              company: {
                id: 'c1',
                countryCode: 'TN',
                currency: 'TND',
                recordsUndoableSeconds: 3 * 3600,
              },
            }),
          },
        },
      ],
    });
    const translate = TestBed.inject(TranslateService);
    translate.setTranslation('fr', {
      ...FR,
      records: {
        ...FR.records,
        merge: { ...FR.records.merge, undo_hint: 'Annulable {{duration}}.' },
      },
      duration: { hours: '{{count}} h' },
    });
    translate.use('fr');
    const fixture = TestBed.createComponent(RecordMergeDialog);
    fixture.detectChanges();

    expect((fixture.nativeElement as HTMLElement).textContent).toContain('Annulable 3 h.');
  });
});
