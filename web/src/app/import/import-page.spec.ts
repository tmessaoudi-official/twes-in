// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MatDialog } from '@angular/material/dialog';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { Feedback } from '../shared/feedback/feedback';
import { FileSaver } from '../shared/files/save-file';
import { Session } from '../shared/session/session';
import { provideQuietFeedback, type RecordedFeedback } from '../shared/testing/feedback';
import { WEB_PARAMETERS_UNTIL_TOLD, WebParameters } from '../shared/build/web-parameters';
import { ImportFacade } from './import-facade';
import { LiveChanges } from '../shared/realtime/live-changes';
import { CHANGES_SHOWN, ImportPage } from './import-page';
import type {
  ImportGuide,
  ImportRefusal,
  ImportReport,
  ImportRunSummary,
  ImportUndone,
  ImportJobStatus,
} from './import-types';
import { WINDOW_CLASS, type WindowClass } from '../shared/ui/window-class';
import { FormatFacade } from '../shared/i18n/format-facade';
import { figuresIn } from '../shared/testing/format';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      duration: { minutes: '{{count}} minutes', hours: '{{count}} heures' },
      import: {
        titles: { opening_stock: 'Importer des stocks de départ' },
        subjects: { opening_stock: 'stocks de départ' },
        opening_stock: { reference: 'Référence' },
        identity: 'Une ligne est retrouvée par : {{columns}}. Au plus {{rows}} lignes par fichier.',
        preview: 'Prévisualiser',
        store: 'Importer',
        rejected: 'Lignes refusées : {{count}}',
        unchanged: 'Sans changement : {{count}}',
        line: 'Ligne',
        column: 'Colonne',
        changes_title: 'Ce qui change',
        changes_by_column: '{{column}} : {{count}}',
        changes_shown: 'Les {{shown}} premiers changements sur {{count}}.',
        before: 'Avant',
        after: 'Après',
        rejections: {
          duplicate_in_file: 'Déjà présent à la ligne {{line}} du fichier.',
          invalid_iban: 'L’IBAN s’écrit TN59 puis le RIB. Recopiez-le depuis le RIB.',
          identifier_part: 'Partie refusée : {{part}} (exemple : {{example}}).',
          gross_unreachable:
            'Aucun prix HT n’arrive à {{gross}} TTC ; les plus proches sont {{below}} et {{above}}.',
        },
        notes: {
          reference_given: 'Référence donnée : {{reference}}.',
          set_aside: '« {{value}} » mis de côté : {{why}}',
          phone_kept_to_check: '« {{value}} » à vérifier.',
          stock_change: 'Stock à {{location}} : {{before}} → {{after}}.',
        },
        stock: { recount: 'Recompter', recount_note: 'Compte à nouveau.' },
        already_imported: 'Ce fichier a déjà été importé le {{date}}.',
        undo: {
          action: 'Annuler cet import',
          title: 'Ce que l’annulation a fait',
          removed: '{{count}} retirées',
          updated: '{{count}} restent modifiées',
          kept_title: 'Gardé, car déjà utilisé',
          kept: '« {{name}} » figure dans {{uses}}.',
          rows_kept: { vendor_has_code: '{{label}} : le fournisseur tient encore un code.' },
          stock_title: 'Stock',
          stock_back: '{{reference}} à {{location}} : {{quantity}} repris.',
          stock_kept: { below_zero: '{{reference}} à {{location}} : sorti depuis.' },
          cost_kept: '{{reference}} : le coût reste.',
          put_back: '{{count}} remises comme avant',
          changes_noted_title: 'À regarder',
          changes_noted: '{{label}} : {{note}}',
          changes_kept_title: 'Modifications gardées',
          changes_kept: {
            changed_since: '{{label}} — {{column}} : changé depuis.',
            gone: '{{label}} : n’existe plus.',
          },
        },
        recent: {
          title: 'Imports récents',
          by: 'Le {{moment}}, par {{name}}',
          at: 'Le {{moment}}',
          counts: '{{created}} créées, {{updated}} modifiées',
          until: 'Annulable jusqu’au {{moment}}',
          undone: 'Annulé le {{moment}}',
        },
        refusals: {
          unknown_columns: 'Colonnes inconnues : {{columns}}.',
          invalid_pairing: 'À associer de nouveau : {{columns}}.',
        },
        pairing: {
          title: 'Vos en-têtes',
          heading: 'En-tête du fichier',
          column: 'Colonne',
          ignored: 'Ne pas importer',
          from_last: 'Repris de votre dernier import.',
          forget: 'Oublier l’association de {{heading}}',
        },
        encoding: {
          label: 'Encodage du fichier',
          auto: 'Automatique',
          'utf-8': 'UTF-8',
          'windows-1252': 'Windows-1252 (français)',
          'windows-1256': 'Windows-1256 (arabe)',
          'utf-16': 'UTF-16 (Texte Unicode d’Excel)',
          read_as:
            'Fichier lu en {{encoding}}. Des lettres illisibles ? Choisissez l’encodage du fichier.',
        },
        notation: { note: 'Ce choix vaut pour ce fichier seulement.' },
      },
      records: { tables: { quote_line: '{{count}} lignes de devis' } },
    });
  }
}

const GUIDE: ImportGuide = {
  subject: 'opening-stock',
  identity: ['reference', 'location_code'],
  updates: true,
  maxRows: 2000,
  columns: [
    {
      key: 'reference',
      required: true,
      headingKey: 'import.opening_stock.reference',
      label: null,
      example: 'VIS-6X40',
      noteKey: null,
    },
    {
      key: 'quantity',
      required: true,
      headingKey: null,
      label: 'Quantité comptée',
      example: '120.000',
      noteKey: null,
    },
  ],
  switches: [
    {
      key: 'recount',
      labelKey: 'import.stock.recount',
      noteKey: 'import.stock.recount_note',
      choices: [],
      ticked: false,
      answer: null,
    },
    {
      key: 'unreachable_gross',
      labelKey: 'import.products.unreachable_gross',
      noteKey: null,
      choices: [
        { key: 'below', labelKey: 'import.products.unreachable_gross_below' },
        { key: 'above', labelKey: 'import.products.unreachable_gross_above' },
        { key: 'refuse', labelKey: 'import.products.unreachable_gross_refuse' },
      ],
      ticked: false,
      answer: 'below',
    },
  ],
  lastPairing: [],
  reusesLastPairing: true,
  csvEncoding: null,
  notation: { decimalMark: 'auto', dayOrder: 'day_first' },
};

/** The notation the screen sends for a CSV no one changed: the company's, as the guide gives it. */
const NOTATION = GUIDE.notation;

const CLEAN: ImportReport = {
  committed: false,
  run: null,
  created: [2, 3],
  updated: [],
  rejected: [],
  notes: [],
  alreadyImportedAt: null,
  encoding: null,
  changes: [],
  unchanged: [],
};
/** An upsert's preview: line 2 changes two columns, line 3 one, line 4 nothing. */
const CHANGED: ImportReport = {
  committed: false,
  run: null,
  created: [],
  updated: [2, 3],
  rejected: [],
  notes: [],
  alreadyImportedAt: null,
  encoding: null,
  changes: [
    { line: 2, column: 'name', before: 'Carthage', after: 'Carthage Conseil' },
    { line: 2, column: 'email', before: '', after: 'contact@carthage.tn' },
    { line: 3, column: 'name', before: 'Sousse Bois', after: 'Sousse Bois et Fils' },
  ],
  unchanged: [4],
};
const REJECTED: ImportReport = {
  committed: false,
  run: null,
  created: [2],
  updated: [],
  rejected: [
    { line: 3, column: 'reference', code: 'duplicate_in_file', params: { line: 2 }, message: 'x' },
  ],
  notes: [],
  alreadyImportedAt: null,
  encoding: null,
  changes: [],
  unchanged: [],
};

describe('ImportPage', () => {
  const live = { reloadOn: vi.fn(), onReconnected: vi.fn(), on: vi.fn() };
  const guide = signal<ImportGuide | null>(GUIDE);
  const report = signal<ImportReport | null>(null);
  const refusal = signal<ImportRefusal | null>(null);
  const error = signal<string | null>(null);
  const recent = signal<readonly ImportRunSummary[]>([]);
  const undone = signal<ImportUndone | null>(null);
  const readFailed = signal(false);
  const busy = signal(false);
  const jobId = signal<string | null>(null);
  const waiting = signal<ImportJobStatus | null>(null);
  const facade = {
    guide: guide.asReadonly(),
    report: report.asReadonly(),
    refusal: refusal.asReadonly(),
    busy: busy.asReadonly(),
    jobId: jobId.asReadonly(),
    waiting: waiting.asReadonly(),
    follow: vi.fn(async () => undefined),
    error: error.asReadonly(),
    readFailed: readFailed.asReadonly(),
    recent: recent.asReadonly(),
    undone: undone.asReadonly(),
    loadRecent: vi.fn(async () => undefined),
    undo: vi.fn(async () => true),
    load: vi.fn(),
    reloadGuide: vi.fn(async () => undefined),
    refresh: vi.fn(async () => undefined),
    run: vi.fn(),
    forget: vi.fn(),
  };
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasPermission: vi.fn(),
  };
  const dialog = { open: vi.fn() };
  let fixture: ComponentFixture<ImportPage>;
  const width = signal<WindowClass>('expanded');
  let savedFiles: string[];

  const failureToasts = (): string[] =>
    (TestBed.inject(Feedback) as RecordedFeedback).said
      .filter((toast) => toast.kind === 'failure')
      .map((toast) => toast.key);

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  /**
   * Clicks and waits for the handler's OWN promise: `whenStable()` covers pending HTTP, not the microtasks a
   * click handler awaits, so without this the assertions read the page as it was before the answer came back.
   */
  async function click(testId: string): Promise<void> {
    (q(testId) as HTMLButtonElement).click();
    await new Promise((resume) => setTimeout(resume, 0));
    await settle();
  }

  /** A file the input hands over: the page reads `files.item(0)`, which jsdom will not let us set on a real input. */
  function chooseFile(name = 'stocks.csv'): void {
    const file = new File(['reference,quantity\n'], name, { type: 'text/csv' });
    const input = q('import-file') as HTMLInputElement;
    Object.defineProperty(input, 'files', {
      value: { item: () => file, length: 1 },
      configurable: true,
    });
    input.dispatchEvent(new Event('change'));
  }

  beforeEach(async () => {
    savedFiles = [];
    readFailed.set(false);
    busy.set(false);
    jobId.set(null);
    waiting.set(null);
    facade.follow.mockClear();
    live.on.mockReset();
    guide.set(GUIDE);
    report.set(null);
    refusal.set(null);
    error.set(null);
    recent.set([]);
    undone.set(null);
    facade.loadRecent.mockClear();
    facade.undo.mockReset().mockResolvedValue(true);
    facade.load.mockReset().mockResolvedValue(undefined);
    facade.reloadGuide.mockReset().mockResolvedValue(undefined);
    facade.run.mockReset().mockResolvedValue(undefined);
    facade.forget.mockReset();
    auth.hasPermission.mockReset().mockReturnValue(true);
    width.set('expanded');
    dialog.open.mockReset().mockReturnValue({ afterClosed: () => of(true) });
    live.reloadOn.mockReset();
    TestBed.configureTestingModule({
      imports: [ImportPage],
      providers: [
        ...provideQuietFeedback(),
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: ImportFacade, useValue: facade },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: WINDOW_CLASS, useValue: width },
        { provide: MatDialog, useValue: dialog },
        { provide: LiveChanges, useValue: live },
        {
          provide: FileSaver,
          useValue: { save: (_file: Blob, name: string) => savedFiles.push(name) },
        },
        // The screen's decimal separator and a moment as words, as the working locale would write them.
        {
          provide: FormatFacade,
          useValue: {
            ...figuresIn(),
            decimal: (value: string) => value.replace('.', ','),
            moment: (value: string) => `9 oct. 2026 (${value})`,
          },
        },
      ],
    });
    fixture = TestBed.createComponent(ImportPage);
    fixture.componentRef.setInput('subject', 'opening-stock');
    await settle();
  });

  it('asks the API what this company’s file holds, and says what a row is found again by', async () => {
    expect(facade.load).toHaveBeenCalledWith('c1', 'opening-stock');
    expect(q('import-title')?.textContent).toContain('stocks de départ');
    // A column is named as its heading reads, its key beside it as the file writes it.
    expect(q('import-identity')?.textContent).toContain('Référence (reference), location_code');
    expect(q('import-identity')?.textContent).toContain('2000');
  });

  it('asks for the file before it describes the columns, which are there to consult', () => {
    const file = q('import-file');
    const columns = q('import-columns');
    expect(file).not.toBeNull();
    expect(columns).not.toBeNull();
    expect(file!.compareDocumentPosition(columns!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it('describes each column as an entry of a list on a phone, never a table cut at the edge', async () => {
    width.set('compact');
    await settle();

    expect(q('import-columns')?.tagName).toBe('UL');
    const entries = fixture.nativeElement.querySelectorAll('[data-testid="import-columns"] > li');
    expect(entries.length).toBe(2);
    expect(entries[0].textContent).toContain('reference');
    expect(entries[0].textContent).toContain('Référence');
    expect(entries[0].textContent).toContain('VIS-6X40');
    expect(entries[1].textContent).toContain('Quantité comptée');
  });

  it('describes every column the guide names, whichever way its heading comes', () => {
    const rows = fixture.nativeElement.querySelectorAll('[data-testid="import-columns"] tbody tr');
    expect(rows.length).toBe(2);
    expect(rows[0].textContent).toContain('reference');
    expect(rows[0].textContent).toContain('VIS-6X40');
    expect(rows[1].textContent).toContain('Quantité comptée');
  });

  it('fetches the empty file in either format from the API and saves it under the subject’s name', async () => {
    (q('import-template-xlsx') as HTMLButtonElement).click();
    TestBed.inject(HttpTestingController)
      .expectOne('/api/companies/c1/import-templates/opening-stock.xlsx')
      .flush(new Blob(['x']));
    await vi.waitFor(() => expect(savedFiles).toEqual(['opening-stock.xlsx']));
  });

  it('fetches a template once however often it is pressed while on its way, saying it is busy meanwhile', async () => {
    const button = q('import-template-csv') as HTMLButtonElement;
    button.click();
    button.click();
    await settle();

    expect(button.getAttribute('aria-busy')).toBe('true');
    expect(button.disabled).toBe(false);
    const http = TestBed.inject(HttpTestingController);
    http.expectOne('/api/companies/c1/import-templates/opening-stock.csv').flush(new Blob(['x']));
    await vi.waitFor(() => expect(savedFiles).toEqual(['opening-stock.csv']));
    await settle();
    expect(button.getAttribute('aria-busy')).toBeNull();
    http.verify();
  });

  it('says a template the API could not prepare in the page, never as the API’s own error page', async () => {
    (q('import-template-csv') as HTMLButtonElement).click();
    TestBed.inject(HttpTestingController)
      .expectOne('/api/companies/c1/import-templates/opening-stock.csv')
      .flush(new Blob(['{}']), { status: 500, statusText: 'Server Error' });
    await vi.waitFor(() => expect(failureToasts()).toEqual(['export.failed']));

    expect(savedFiles).toEqual([]);
  });

  it('will not import until a preview has come back with nothing rejected', async () => {
    expect((q('import-preview') as HTMLButtonElement).disabled).toBe(true);

    chooseFile();
    await settle();
    expect((q('import-preview') as HTMLButtonElement).disabled).toBe(false);
    expect((q('import-store') as HTMLButtonElement).disabled).toBe(true);

    facade.run.mockImplementation(async () => report.set(CLEAN));
    await click('import-preview');

    expect(facade.run).toHaveBeenCalledWith(
      'c1',
      'opening-stock',
      expect.anything(),
      'create',
      true,
      [],
      null,
      [],
      { unreachable_gross: 'below' },
      NOTATION,
    );
    expect((q('import-store') as HTMLButtonElement).disabled).toBe(false);
  });

  // docs/SPEC.md § 7, 2026-10-09 10:40 (6): « Recompter » is the file's own choice, sent with the run it was ticked for.
  it('sends the switches ticked, and a tick asks for a new preview', async () => {
    chooseFile();
    await settle();
    facade.run.mockImplementation(async () => report.set(CLEAN));
    await click('import-preview');
    expect((q('import-store') as HTMLButtonElement).disabled).toBe(false);
    expect(q('import-switches')?.textContent).toContain('Compte à nouveau.');

    (q('import-switch-recount')!.querySelector('input') as HTMLInputElement).click();
    await settle();

    expect((q('import-store') as HTMLButtonElement).disabled).toBe(true);
    await click('import-preview');
    expect(facade.run).toHaveBeenLastCalledWith(
      'c1',
      'opening-stock',
      expect.anything(),
      'create',
      true,
      ['recount'],
      null,
      [],
      { unreachable_gross: 'below' },
      NOTATION,
    );
  });

  // docs/SPEC.md § 7, 2026-10-21: « Prix TTC impossible à atteindre » is one answer of three, the first until another is chosen.
  it('offers a switch that is a choice as its answers, the first chosen, and sends the one chosen', async () => {
    chooseFile();
    await settle();
    const group = q('import-switch-unreachable_gross')!;
    expect(group.getAttribute('role')).toBe('radiogroup');
    const below = q('import-switch-unreachable_gross-below')!.querySelector(
      'input',
    ) as HTMLInputElement;
    expect(below.checked).toBe(true);
    facade.run.mockImplementation(async () => report.set(CLEAN));
    await click('import-preview');
    expect(facade.run).toHaveBeenLastCalledWith(
      'c1',
      'opening-stock',
      expect.anything(),
      'create',
      true,
      [],
      null,
      [],
      { unreachable_gross: 'below' },
      NOTATION,
    );
    expect((q('import-store') as HTMLButtonElement).disabled).toBe(false);

    (
      q('import-switch-unreachable_gross-above')!.querySelector('input') as HTMLInputElement
    ).click();
    await settle();

    expect((q('import-store') as HTMLButtonElement).disabled).toBe(true);
    await click('import-preview');
    expect(facade.run).toHaveBeenLastCalledWith(
      'c1',
      'opening-stock',
      expect.anything(),
      'create',
      true,
      [],
      null,
      [],
      { unreachable_gross: 'above' },
      NOTATION,
    );
  });

  // Each switch starts where the company set it (import.products_*), and a guide read again leaves what the person set.
  it('starts each switch as the guide says the company set it, until the person sets one', async () => {
    const started: ImportGuide = {
      ...GUIDE,
      switches: [
        { ...GUIDE.switches[0], ticked: true },
        { ...GUIDE.switches[1], answer: 'above' },
      ],
    };
    guide.set(started);
    chooseFile();
    await settle();
    expect((q('import-switch-recount')!.querySelector('input') as HTMLInputElement).checked).toBe(
      true,
    );
    expect(
      (q('import-switch-unreachable_gross-above')!.querySelector('input') as HTMLInputElement)
        .checked,
    ).toBe(true);
    facade.run.mockImplementation(async () => report.set(CLEAN));
    await click('import-preview');
    expect(facade.run).toHaveBeenLastCalledWith(
      'c1',
      'opening-stock',
      expect.anything(),
      'create',
      true,
      ['recount'],
      null,
      [],
      { unreachable_gross: 'above' },
      NOTATION,
    );

    (q('import-switch-recount')!.querySelector('input') as HTMLInputElement).click();
    await settle();
    guide.set({ ...started });
    await settle();

    expect((q('import-switch-recount')!.querySelector('input') as HTMLInputElement).checked).toBe(
      false,
    );
  });

  it('offers the encoding for a CSV only, found on the file until one is chosen', async () => {
    expect(q('import-encoding')).toBeNull();
    chooseFile('stocks.xlsx');
    await settle();
    expect(q('import-encoding')).toBeNull();

    chooseFile('stocks.csv');
    await settle();
    expect(q('import-encoding')?.textContent).toContain('Windows-1256 (arabe)');
    await click('import-preview');
    expect(facade.run).toHaveBeenLastCalledWith(
      'c1',
      'opening-stock',
      expect.anything(),
      'create',
      true,
      [],
      null,
      [],
      { unreachable_gross: 'below' },
      NOTATION,
    );
  });

  it('sends the encoding chosen, which asks for a new preview, and a new file starts from none', async () => {
    chooseFile();
    await settle();
    facade.run.mockImplementation(async () => report.set(CLEAN));
    await click('import-preview');
    expect((q('import-store') as HTMLButtonElement).disabled).toBe(false);

    (q('import-encoding-windows-1256')!.querySelector('input') as HTMLInputElement).click();
    await settle();

    expect((q('import-store') as HTMLButtonElement).disabled).toBe(true);
    await click('import-preview');
    expect(facade.run).toHaveBeenLastCalledWith(
      'c1',
      'opening-stock',
      expect.anything(),
      'create',
      true,
      [],
      'windows-1256',
      [],
      { unreachable_gross: 'below' },
      NOTATION,
    );

    chooseFile('other.csv');
    await settle();
    await click('import-preview');
    expect(facade.run).toHaveBeenLastCalledWith(
      'c1',
      'opening-stock',
      expect.anything(),
      'create',
      true,
      [],
      null,
      [],
      { unreachable_gross: 'below' },
      NOTATION,
    );
  });

  it('offers a CSV its notation from the company’s, sends the one chosen, none for a workbook, and a new file starts again', async () => {
    guide.set({ ...GUIDE, notation: { decimalMark: 'comma', dayOrder: 'year_first' } });
    chooseFile('stocks.xlsx');
    await settle();
    expect(q('import-decimal-mark')).toBeNull();
    await click('import-preview');
    expect(facade.run.mock.lastCall?.[9]).toBeNull();

    chooseFile('stocks.csv');
    await settle();
    const checked = (id: string) => (q(id)!.querySelector('input') as HTMLInputElement).checked;
    expect([checked('import-decimal-mark-comma'), checked('import-day-order-year_first')]).toEqual([
      true,
      true,
    ]);
    expect(q('import-notation-note')?.textContent).toContain('ce fichier seulement');
    facade.run.mockImplementation(async () => report.set(CLEAN));
    await click('import-preview');
    expect(facade.run.mock.lastCall?.[9]).toEqual({ decimalMark: 'comma', dayOrder: 'year_first' });
    expect((q('import-store') as HTMLButtonElement).disabled).toBe(false);

    (q('import-decimal-mark-point')!.querySelector('input') as HTMLInputElement).click();
    (q('import-day-order-month_first')!.querySelector('input') as HTMLInputElement).click();
    await settle();
    expect((q('import-store') as HTMLButtonElement).disabled).toBe(true);
    await click('import-preview');
    expect(facade.run.mock.lastCall?.[9]).toEqual({
      decimalMark: 'point',
      dayOrder: 'month_first',
    });

    chooseFile('other.csv');
    await settle();
    await click('import-preview');
    expect(facade.run.mock.lastCall?.[9]).toEqual({ decimalMark: 'comma', dayOrder: 'year_first' });
  });

  // The guide offers the pairing the company's last import kept (lastPairing, company-wide): a teammate's import, in
  // another tab or on another computer, moves it, and its undo moves « Imports récents ».
  it('reads « Imports récents » and the guide again when an import is kept, undone or put back', async () => {
    const call = live.reloadOn.mock.calls.find(([kinds]) =>
      (kinds as string[]).includes('import_run'),
    );
    expect(call).toBeDefined();
    facade.loadRecent.mockClear();

    await (call![1] as () => Promise<void>)();

    expect(facade.loadRecent).toHaveBeenCalledWith('c1');
    expect(facade.reloadGuide).toHaveBeenCalledWith('c1', 'opening-stock');
  });

  describe('the encoding the company reads its CSV files in', () => {
    it('says the one offered first is the company’s setting, with the way to it for whoever may change it', async () => {
      guide.set({ ...GUIDE, csvEncoding: 'windows-1256' });
      chooseFile('stocks.csv');
      await settle();

      const said = q('import-encoding-from-company');
      expect(said).not.toBeNull();
      expect(
        said?.querySelector('a[data-testid="import-settings-link"]')?.getAttribute('href'),
      ).toBe('/settings');
    });

    it('names the setting without a link for whoever may not change it', async () => {
      auth.hasPermission.mockImplementation(
        (permission: string) => permission !== 'company.settings',
      );
      guide.set({ ...GUIDE, csvEncoding: 'windows-1256' });
      chooseFile('stocks.csv');
      await settle();

      expect(q('import-encoding-from-company')).not.toBeNull();
      expect(q('import-settings-link')).toBeNull();
    });

    it('says nothing while the encoding is found on each file', async () => {
      chooseFile('stocks.csv');
      await settle();

      expect(q('import-encoding-from-company')).toBeNull();
    });
  });

  describe('when the company’s import settings or the platform’s row limit move', () => {
    /** The reload the page asked to run on those kinds, as the realtime connection would run it. */
    function guideReload(): () => Promise<void> {
      const call = live.reloadOn.mock.calls.find(([kinds]) =>
        (kinds as string[]).includes('setting'),
      );
      expect(call?.[0]).toEqual(['setting', 'platform_setting']);
      return call![1] as () => Promise<void>;
    }

    it('reads the guide again for the subject it is on, quietly', async () => {
      await guideReload()();

      expect(facade.reloadGuide).toHaveBeenCalledWith('c1', 'opening-stock');
      expect(facade.load).toHaveBeenCalledTimes(1);
    });

    it('says the new row limit and starts the next file at the company’s new encoding, before a file is chosen', async () => {
      guide.set({ ...GUIDE, maxRows: 3000, csvEncoding: 'windows-1256' });
      await settle();

      expect(q('import-identity')?.textContent).toContain('3000');
      chooseFile('stocks.csv');
      await settle();
      facade.run.mockImplementation(async () => report.set(CLEAN));
      await click('import-preview');
      expect(facade.run.mock.lastCall?.[6]).toBe('windows-1256');
    });

    it('leaves the file, its encoding and its pairing as the person set them', async () => {
      chooseFile('stocks.csv');
      await settle();
      (q('import-encoding-windows-1252')!.querySelector('input') as HTMLInputElement).click();
      await settle();

      guide.set({
        ...GUIDE,
        maxRows: 3000,
        csvEncoding: 'utf-16',
        lastPairing: [{ heading: 'Réf', column: 'reference' }],
      });
      await settle();

      expect(q('import-pairing')).toBeNull();
      facade.run.mockImplementation(async () => report.set(CLEAN));
      await click('import-preview');
      expect(facade.run.mock.lastCall?.[2]).toEqual(
        expect.objectContaining({ name: 'stocks.csv' }),
      );
      expect(facade.run.mock.lastCall?.[6]).toBe('windows-1252');
      expect(facade.run.mock.lastCall?.[7]).toEqual([]);
    });

    it('leaves a pairing the person changed before choosing a file', async () => {
      const kept = [
        { heading: 'Réf', column: 'reference' },
        { heading: 'Remarque', column: '' },
      ];
      guide.set({ ...GUIDE, lastPairing: kept });
      await settle();
      await click('import-pairing-forget-1');

      guide.set({ ...GUIDE, maxRows: 3000, lastPairing: kept });
      await settle();

      chooseFile();
      await settle();
      facade.run.mockImplementation(async () => report.set(CLEAN));
      await click('import-preview');
      expect(facade.run.mock.lastCall?.[7]).toEqual([{ heading: 'Réf', column: 'reference' }]);
    });
  });

  it('starts a CSV at the encoding the company reads its files in, which the person may still change', async () => {
    guide.set({ ...GUIDE, csvEncoding: 'windows-1256' });
    chooseFile('stocks.csv');
    await settle();
    facade.run.mockImplementation(async () => report.set(CLEAN));

    await click('import-preview');
    expect(facade.run.mock.lastCall?.[6]).toBe('windows-1256');

    (q('import-encoding-auto')!.querySelector('input') as HTMLInputElement).click();
    await settle();
    await click('import-preview');
    expect(facade.run.mock.lastCall?.[6]).toBeNull();

    // Another file starts again from the company's own.
    chooseFile('other.csv');
    await settle();
    await click('import-preview');
    expect(facade.run.mock.lastCall?.[6]).toBe('windows-1256');
  });

  it('says first what a CSV was read as, and what to do when its letters do not read', async () => {
    chooseFile();
    await settle();
    facade.run.mockImplementation(async () => report.set({ ...CLEAN, encoding: 'windows-1252' }));
    await click('import-preview');

    const said = q('import-read-as');
    expect(said?.textContent).toContain(
      'Fichier lu en Windows-1252 (français). Des lettres illisibles',
    );
    expect(said?.compareDocumentPosition(q('import-created')!)).toBe(
      Node.DOCUMENT_POSITION_FOLLOWING,
    );
  });

  it('says before confirming that this very file was already imported', async () => {
    chooseFile();
    await settle();
    facade.run.mockImplementation(async () =>
      report.set({ ...CLEAN, alreadyImportedAt: '2026-10-08T15:00:00+00:00' }),
    );
    await click('import-preview');

    expect(q('import-already-imported')?.textContent).toContain(
      'Ce fichier a déjà été importé le 9 oct. 2026 (2026-10-08T15:00:00+00:00).',
    );
  });

  it('writes the stock before and after a row with the screen’s decimal separator', async () => {
    chooseFile();
    await settle();
    facade.run.mockImplementation(async () =>
      report.set({
        ...CLEAN,
        notes: [
          {
            line: 2,
            column: 'stock_count',
            code: 'stock_change',
            params: { location: 'Z1', before: '0.000', after: '7.500' },
          },
        ],
      }),
    );
    await click('import-preview');

    expect(q('import-notes')?.textContent).toContain('Stock à Z1 : 0 → 7,5.');
    expect(q('import-already-imported')).toBeNull();
  });

  // docs/SPEC.md § 7, 2026-09-17 (3): what a row was noted for, in the person's words, without stopping the file.
  it('lists what the rows imported were noted for, in the person’s words', async () => {
    chooseFile();
    await settle();
    facade.run.mockImplementation(async () =>
      report.set({
        ...CLEAN,
        notes: [
          {
            line: 2,
            column: 'reference',
            code: 'reference_given',
            params: { reference: 'ART-00042' },
          },
          { line: 3, column: 'name', code: 'from_tomorrow', params: {} },
        ],
      }),
    );
    await click('import-preview');

    const rows = Array.from(q('import-notes')!.querySelectorAll('tbody tr')).map((row) =>
      Array.from(row.children)
        .map((cell) => cell.textContent?.trim())
        .join(' '),
    );
    expect(rows).toEqual(['2 reference Référence donnée : ART-00042.', '3 name from_tomorrow']);
    expect((q('import-store') as HTMLButtonElement).disabled).toBe(false);
  });

  // docs/SPEC.md § 7, 2026-10-22 18:09: a doubtful cell set aside says what the file held and why, in the refusal's words.
  it('says a cell set aside with the value as typed and the refusal’s own sentence', async () => {
    chooseFile();
    await settle();
    facade.run.mockImplementation(async () =>
      report.set({
        ...CLEAN,
        notes: [
          {
            line: 2,
            column: 'iban',
            code: 'set_aside',
            params: { value: 'TN00 1234', reason: 'invalid_iban' },
          },
          {
            line: 3,
            column: 'matricule_fiscal',
            code: 'set_aside',
            params: {
              value: 'pas-un',
              reason: 'identifier_part',
              identifier: 'matricule_fiscal',
              example: '1234567A/B/M/000',
              part: 'number',
            },
          },
          {
            line: 4,
            column: 'bic',
            code: 'set_aside',
            params: { value: 'X', reason: 'not_known_here' },
          },
        ],
      }),
    );
    await click('import-preview');

    const text = q('import-notes')?.textContent ?? '';
    expect(text).toContain(
      '« TN00 1234 » mis de côté : L’IBAN s’écrit TN59 puis le RIB. Recopiez-le depuis le RIB.',
    );
    expect(text).toContain('« pas-un » mis de côté : Partie refusée : ');
    expect(text).toContain('(exemple : 1234567A/B/M/000).');
    expect(text).toContain('« X » mis de côté : not_known_here');
    expect((q('import-store') as HTMLButtonElement).disabled).toBe(false);
  });

  // A note set aside says the record is marked « À vérifier »: once stored, it leads there, the list of what this
  // import's subject marks, filtered on that mark.
  it.each([
    ['customers', '/customers'],
    ['products', '/products'],
    ['vendors', '/vendors'],
  ])(
    'leads a stored %s import that set a cell aside to its list of records to check',
    async (subject, list) => {
      fixture.componentRef.setInput('subject', subject);
      await settle();
      chooseFile();
      await settle();
      const aside = {
        line: 2,
        column: 'iban',
        code: 'set_aside',
        params: { value: 'TN00 1234', reason: 'invalid_iban' },
      };
      facade.run.mockImplementation(async () => report.set({ ...CLEAN, notes: [aside] }));
      await click('import-preview');
      expect(q('import-to-check')).toBeNull();

      report.set({ ...CLEAN, committed: true, notes: [aside] });
      await settle();
      const link = q('import-to-check') as HTMLAnchorElement | null;
      expect(link?.getAttribute('href')).toBe(`${list}?toCheck=yes`);
      expect(link?.textContent).toContain('import.notes_to_check');
    },
  );

  it('offers no list of records to check when no cell was set aside, nor for a subject with no such list', async () => {
    chooseFile();
    await settle();
    const aside = {
      line: 2,
      column: 'reference',
      code: 'set_aside',
      params: { value: 'x', reason: 'invalid_barcode' },
    };
    report.set({ ...CLEAN, committed: true, notes: [aside] });
    await settle();
    expect(q('import-to-check')).toBeNull();

    fixture.componentRef.setInput('subject', 'customers');
    report.set({
      ...CLEAN,
      committed: true,
      notes: [{ line: 2, column: 'name', code: 'from_tomorrow', params: {} }],
    });
    await settle();
    expect(q('import-to-check')).toBeNull();
  });

  it('keeps the import shut when the preview rejected a row, and says why in the person’s words', async () => {
    chooseFile();
    await settle();
    facade.run.mockImplementation(async () => report.set(REJECTED));
    await click('import-preview');

    expect((q('import-store') as HTMLButtonElement).disabled).toBe(true);
    expect(q('import-nothing-stored')).not.toBeNull();
    expect(q('import-rejections')?.textContent).toContain('Déjà présent à la ligne 2 du fichier.');
  });

  it('writes the prices a refusal names with the screen’s decimal separator', async () => {
    chooseFile();
    await settle();
    facade.run.mockImplementation(async () =>
      report.set({
        ...REJECTED,
        rejected: [
          {
            line: 2,
            column: 'unit_price_gross',
            code: 'gross_unreachable',
            params: { gross: '9.999', below: '9.998', above: '10.000' },
            message: 'x',
          },
        ],
      }),
    );
    await click('import-preview');

    expect(q('import-rejections')?.textContent).toContain(
      'Aucun prix HT n’arrive à 9,999 TTC ; les plus proches sont 9,998 et 10,000.',
    );
  });

  /** A row says every fault it holds, so the count beside « Créations » counts rows, as it does, not faults. */
  it('lists each fault of a row and counts the rows refused', async () => {
    chooseFile();
    await settle();
    facade.run.mockImplementation(async () =>
      report.set({
        ...REJECTED,
        rejected: [
          { line: 3, column: 'email', code: 'invalid_value', params: {}, message: 'x' },
          { line: 3, column: 'website', code: 'invalid_value', params: {}, message: 'x' },
          { line: 3, column: null, code: 'invalid_value', params: {}, message: 'x' },
          { line: 4, column: 'email', code: 'invalid_value', params: {}, message: 'x' },
        ],
      }),
    );
    await click('import-preview');

    expect(q('import-rejected-count')?.textContent?.trim()).toBe('Lignes refusées : 2');
    expect(q('import-rejections')?.querySelectorAll('tbody tr').length).toBe(4);
  });

  /** A code this screen does not translate yet must still read as a sentence, not as the code itself. */
  it('falls back to the API’s own words for a reason it does not know', async () => {
    chooseFile();
    await settle();
    facade.run.mockImplementation(async () =>
      report.set({
        committed: false,
        run: null,
        created: [],
        updated: [],
        rejected: [
          {
            line: 2,
            column: 'quantity',
            code: 'a_reason_from_tomorrow',
            params: {},
            message: 'A quantity is a decimal number.',
          },
        ],
        notes: [],
        alreadyImportedAt: null,
        encoding: null,
        changes: [],
        unchanged: [],
      }),
    );
    await click('import-preview');

    expect(q('import-rejections')?.textContent).toContain('A quantity is a decimal number.');
    expect(q('import-rejections')?.textContent).not.toContain('a_reason_from_tomorrow');
  });

  it('imports once previewed, and says what was stored', async () => {
    chooseFile();
    await settle();
    facade.run.mockImplementation(async () => report.set(CLEAN));
    await click('import-preview');

    facade.run.mockImplementation(async () => {
      report.set({
        committed: true,
        run: 'r1',
        created: [2, 3],
        updated: [],
        rejected: [],
        notes: [],
        alreadyImportedAt: null,
        encoding: null,
        changes: [],
        unchanged: [],
      });
      TestBed.inject(Feedback).success('import.stored', { created: 2, updated: 0 });
    });
    await click('import-store');

    expect(facade.run).toHaveBeenLastCalledWith(
      'c1',
      'opening-stock',
      expect.anything(),
      'create',
      false,
      [],
      null,
      [],
      { unreachable_gross: 'below' },
      NOTATION,
    );
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual(
      expect.objectContaining({ key: 'import.stored' }),
    );
  });

  // A file that only adds (a purchase history) never finds a row again: the choice to update would change nothing,
  // so it is not offered, the screen says why, and the run asks to create.
  it('offers no update for a file that only adds, says why, and sends a create', async () => {
    guide.set({ ...GUIDE, updates: false });
    chooseFile();
    await settle();

    expect(q('import-mode')).toBeNull();
    expect(q('import-mode-adds-only')!.textContent).toContain('import.mode_adds_only');

    facade.run.mockImplementation(async () => report.set(CLEAN));
    await click('import-preview');
    expect(facade.run).toHaveBeenLastCalledWith(
      'c1',
      'opening-stock',
      expect.anything(),
      'create',
      true,
      [],
      null,
      [],
      { unreachable_gross: 'below' },
      NOTATION,
    );
  });

  it('offers both ways to read a file that can update', async () => {
    chooseFile();
    await settle();
    expect(q('import-mode')).not.toBeNull();
    expect(q('import-mode-adds-only')).toBeNull();
  });

  /** Upsert, then a preview that answers `answer`: a change of mode forgets any preview before it. */
  async function previewUpsert(answer: ImportReport): Promise<void> {
    chooseFile();
    await settle();
    (
      fixture.nativeElement.querySelector(
        '[data-testid="import-mode"] mat-radio-button[value="upsert"] input',
      ) as HTMLInputElement
    ).click();
    await settle();
    facade.run.mockImplementation(async () => report.set(answer));
    await click('import-preview');
  }

  it('says what an upsert changes in each record, column by column, and counts what it leaves alone', async () => {
    await previewUpsert(CHANGED);

    expect(q('import-unchanged')?.textContent).toContain('Sans changement : 1');
    // Each column with the lines it changes, in the order the changes come.
    const columns = [
      ...fixture.nativeElement.querySelectorAll('[data-testid="import-changed-columns"] > li'),
    ].map((item: Element) => item.textContent!.trim());
    expect(columns).toEqual(['name : 2', 'email : 1']);
    const rows = [
      ...fixture.nativeElement.querySelectorAll('[data-testid="import-changes"] tbody tr'),
    ].map((row: Element) =>
      [...row.querySelectorAll('th, td')].map((cell) => cell.textContent!.trim()),
    );
    expect(rows).toEqual([
      ['2', 'name', 'Carthage', 'Carthage Conseil'],
      ['2', 'email', '', 'contact@carthage.tn'],
      ['3', 'name', 'Sousse Bois', 'Sousse Bois et Fils'],
    ]);
    expect(q('import-changes-shown')).toBeNull();
  });

  it('lists the first changes only, and says how many there are in all', async () => {
    const many = Array.from({ length: CHANGES_SHOWN + 5 }, (_, at) => ({
      line: at + 2,
      column: 'name',
      before: `old ${at}`,
      after: `new ${at}`,
    }));
    await previewUpsert({ ...CHANGED, updated: many.map((change) => change.line), changes: many });

    expect(
      fixture.nativeElement.querySelectorAll('[data-testid="import-changes"] tbody tr').length,
    ).toBe(CHANGES_SHOWN);
    expect(q('import-changes-shown')?.textContent).toContain(
      `Les ${CHANGES_SHOWN} premiers changements sur ${CHANGES_SHOWN + 5}.`,
    );
    expect(q('import-changed-columns')?.textContent).toContain(`name : ${CHANGES_SHOWN + 5}`);
  });

  it('asks before an upsert changes records, naming how many and which columns, and imports nothing on « non »', async () => {
    await previewUpsert(CHANGED);
    dialog.open.mockReturnValue({ afterClosed: () => of(false) });
    facade.run.mockClear();

    await click('import-store');

    expect(dialog.open.mock.calls.map(([, config]) => config.data)).toEqual([
      {
        kind: 'corrigeable',
        title: 'import.confirm_changes.title',
        message: 'import.confirm_changes.message',
        // How long what it replaces can be put back is the operator's (app.records.undoable_for).
        messageParams: { records: '2', fields: 'name (2), email (1)', duration: '24 heures' },
        confirmLabel: 'import.confirm_changes.store',
        keepLabel: 'import.confirm_changes.keep',
      },
    ]);
    expect(facade.run).not.toHaveBeenCalled();

    dialog.open.mockReturnValue({ afterClosed: () => of(true) });
    await click('import-store');

    expect(facade.run).toHaveBeenLastCalledWith(
      'c1',
      'opening-stock',
      expect.anything(),
      'upsert',
      false,
      [],
      null,
      [],
      { unreachable_gross: 'below' },
      NOTATION,
    );
  });

  it('imports without asking when the upsert changes nothing already there', async () => {
    await previewUpsert({ ...CLEAN, unchanged: [4] });
    facade.run.mockClear();

    await click('import-store');

    expect(dialog.open).not.toHaveBeenCalled();
    expect(facade.run).toHaveBeenCalledTimes(1);
    expect(q('import-changes')).toBeNull();
  });

  it('shows a file refused whole beside the form, naming what the reason names', async () => {
    refusal.set({
      reason: 'unknown_columns',
      columns: ['nom', 'prenom'],
      limit: null,
      encoding: null,
    });
    await settle();

    expect(q('import-refusal')?.textContent).toContain('nom, prenom');
  });

  describe('the file’s own headings', () => {
    /** The pairing offered by the last import: a heading read as a column, and one set aside. */
    const KEPT = [
      { heading: 'Réf', column: 'reference' },
      { heading: 'Remarque', column: '' },
    ];

    /** A Select as a person uses it: opened, then the option taken. Its panel hangs off the body, not the page. */
    async function choose(testId: string, value: string): Promise<void> {
      q(testId)!.click();
      await settle();
      const option = Array.from(
        document.body.querySelectorAll<HTMLElement>('[role="option"]'),
      ).find((each) => each.getAttribute('data-testid') === `${testId}-option-${value}`);
      expect(option, `${testId} offers ${value}`).toBeDefined();
      option!.click();
      await settle();
    }

    const rows = (): HTMLElement[] =>
      Array.from(fixture.nativeElement.querySelectorAll('[data-testid="import-pairing"] li'));
    /** What a row's Select shows as chosen. */
    const shown = (index: number): string =>
      (q(`import-pairing-${index}`)?.textContent ?? '').replace(/expand_more/, '').trim();
    const lastPairing = (): unknown => facade.run.mock.lastCall?.[7];

    beforeEach(() => {
      // As the real facade does: a new answer is asked for, the last one is gone.
      facade.forget.mockImplementation(() => {
        refusal.set(null);
        report.set(null);
      });
    });

    it('lists the pairing the last import kept before any preview, a heading set aside saying so', async () => {
      guide.set({ ...GUIDE, lastPairing: KEPT });
      await settle();

      expect(q('import-pairing-from-last')?.textContent).toContain(
        'Repris de votre dernier import.',
      );
      expect(rows().map((row) => row.querySelector('[data-heading]')?.textContent?.trim())).toEqual(
        ['Réf', 'Remarque'],
      );
      expect(shown(0)).toBe('Référence (reference)');
      expect(shown(1)).toBe('Ne pas importer');

      chooseFile();
      await settle();
      await click('import-preview');
      expect(lastPairing()).toEqual(KEPT);
    });

    // Where the offered pairing comes from is a field not seen otherwise: a company that reuses none (« Paramètres »)
    // meets every file's headings afresh, and is told why, with the way to the setting for whoever may change it.
    it('says the company reuses no pairing, where the last one would be offered, with the way to the setting', async () => {
      guide.set({ ...GUIDE, reusesLastPairing: false });
      chooseFile();
      await settle();
      facade.run.mockImplementation(async () =>
        refusal.set({ reason: 'unknown_columns', columns: ['Qté'], limit: null, encoding: null }),
      );
      await click('import-preview');

      expect(q('import-pairing-from-last')).toBeNull();
      expect(q('import-pairing-not-reused')).not.toBeNull();
      expect(
        q('import-pairing-not-reused')
          ?.querySelector('a[data-testid="import-settings-link"]')
          ?.getAttribute('href'),
      ).toBe('/settings');
    });

    it('says nothing of the setting while the company reuses its pairing', async () => {
      guide.set({ ...GUIDE, lastPairing: KEPT });
      await settle();

      expect(q('import-pairing-not-reused')).toBeNull();
    });

    it('shows no pairing at all while there is none to show', () => {
      expect(q('import-pairing')).toBeNull();
    });

    it('asks where each unknown heading goes, keeps asking while one is chosen, and sends the choice', async () => {
      chooseFile();
      await settle();
      facade.run.mockImplementation(async () =>
        refusal.set({
          reason: 'unknown_columns',
          columns: ['Qté', 'Note'],
          limit: null,
          encoding: null,
        }),
      );
      await click('import-preview');
      expect(rows().length).toBe(2);
      expect(shown(0)).not.toContain('Quantité');

      await choose('import-pairing-0', 'quantity');

      // The refusal is gone with the choice, the headings it named are not: the other one is still to pair.
      expect(refusal()).toBeNull();
      expect(rows().length).toBe(2);
      expect(shown(0)).toBe('Quantité comptée (quantity)');
      expect((q('import-store') as HTMLButtonElement).disabled).toBe(true);

      await choose('import-pairing-1', 'ignored');
      facade.run.mockImplementation(async () => report.set(CLEAN));
      await click('import-preview');
      expect(lastPairing()).toEqual([
        { heading: 'Qté', column: 'quantity' },
        { heading: 'Note', column: '' },
      ]);
      expect((q('import-store') as HTMLButtonElement).disabled).toBe(false);
    });

    it('forgets a pairing, so the heading is read as the file writes it again', async () => {
      guide.set({ ...GUIDE, lastPairing: KEPT });
      await settle();

      await click('import-pairing-forget-1');

      expect(rows().length).toBe(1);
      chooseFile();
      await settle();
      await click('import-preview');
      expect(lastPairing()).toEqual([{ heading: 'Réf', column: 'reference' }]);
    });

    it('asks again about a heading whose kept pairing names a column no longer there', async () => {
      guide.set({ ...GUIDE, lastPairing: [{ heading: 'Réf', column: 'reference_old' }] });
      await settle();
      chooseFile();
      await settle();
      facade.run.mockImplementation(async () =>
        refusal.set({ reason: 'invalid_pairing', columns: ['Réf'], limit: null, encoding: null }),
      );
      await click('import-preview');

      expect(q('import-refusal')?.textContent).toContain('À associer de nouveau : Réf.');
      expect(rows().length).toBe(1);
      expect(shown(0)).not.toContain('reference_old');

      facade.run.mockImplementation(async () => report.set(CLEAN));
      await click('import-preview');
      expect(lastPairing()).toEqual([]);
    });

    it('keeps the pairing for a new file, and forgets the headings the file before asked about', async () => {
      guide.set({ ...GUIDE, lastPairing: [KEPT[0]] });
      await settle();
      chooseFile();
      await settle();
      facade.run.mockImplementation(async () =>
        refusal.set({ reason: 'unknown_columns', columns: ['Qté'], limit: null, encoding: null }),
      );
      await click('import-preview');
      expect(rows().length).toBe(2);

      chooseFile('autre.csv');
      await settle();

      expect(rows().length).toBe(1);
      expect(shown(0)).toBe('Référence (reference)');
    });

    it('names each forget button after its heading', async () => {
      guide.set({ ...GUIDE, lastPairing: KEPT });
      await settle();

      expect(q('import-pairing-forget-0')?.getAttribute('aria-label')).toBe(
        'Oublier l’association de Réf',
      );
    });
  });

  it('says so plainly when the subject cannot be imported here', async () => {
    guide.set(null);
    error.set('not_found');
    await settle();

    expect(q('import-error')).not.toBeNull();
    expect(q('import-columns')).toBeNull();
  });

  describe('« Annuler cet import »', () => {
    const RUN: ImportRunSummary = {
      id: 'r1',
      subject: 'opening-stock',
      at: '2026-10-20T10:00',
      by: 'Sonia',
      created: 3,
      updated: 1,
      // Still open when the spec runs: a run whose window has closed leaves the list.
      undoableUntil: '2099-10-21T10:00',
      undoneAt: null,
    };

    it('reads « Imports récents » with the guide', () => {
      expect(facade.loadRecent).toHaveBeenCalledWith('c1');
    });

    it('reads it again when a teammate keeps, takes back or puts back an import', async () => {
      const [kinds, reload] = live.reloadOn.mock.calls[0] as [string[], () => Promise<void>];
      expect(kinds).toEqual(['import_run']);
      facade.loadRecent.mockClear();

      await reload();

      expect(facade.loadRecent).toHaveBeenCalledWith('c1');
    });

    it('offers it on a stored import, says what it does first, and undoes only on « oui »', async () => {
      report.set({ ...CLEAN, committed: true, run: 'r1' });
      // How long « Récemment supprimés » keeps what goes is the operator's (app.records.undoable_for).
      TestBed.inject(WebParameters).tell({
        ...WEB_PARAMETERS_UNTIL_TOLD,
        recordsUndoableSeconds: 7200,
      });
      await settle();
      dialog.open.mockReturnValue({ afterClosed: () => of(false) });

      await click('import-undo');

      expect(dialog.open.mock.calls.map(([, config]) => config.data)).toEqual([
        {
          kind: 'corrigeable',
          title: 'import.undo.confirm_title',
          message: 'import.undo.confirm_message',
          messageParams: { duration: '2 heures' },
          confirmLabel: 'import.undo.confirm',
          keepLabel: 'import.undo.keep',
        },
      ]);
      expect(facade.undo).not.toHaveBeenCalled();

      dialog.open.mockReturnValue({ afterClosed: () => of(true) });
      await click('import-undo');

      expect(facade.undo).toHaveBeenCalledWith('c1', 'r1');
    });

    it('is no longer offered on the report of an import taken back since, which says when it was', async () => {
      report.set({ ...CLEAN, committed: true, run: 'r1' });
      recent.set([{ ...RUN, undoneAt: '2026-10-20T11:00' }]);
      await settle();

      expect(q('import-undo')).toBeNull();
      expect(q('import-report-undone')?.textContent?.trim()).toBe(
        'Annulé le 9 oct. 2026 (2026-10-20T11:00)',
      );
    });

    it('is no longer offered on the report once the time to undo it is over', async () => {
      report.set({ ...CLEAN, committed: true, run: 'r1' });
      recent.set([RUN]);
      await settle();
      expect(q('import-undo')).not.toBeNull();

      recent.set([{ ...RUN, undoableUntil: '2026-10-21T10:00' }]);
      await settle();
      expect(q('import-undo')).toBeNull();
      expect(q('import-report-undone')).toBeNull();
    });

    it('is not offered on a preview', async () => {
      report.set(CLEAN);
      await settle();

      expect(q('import-undo')).toBeNull();
    });

    it('lists the recent imports, who ran each and until when it is undone, and undoes one from the list', async () => {
      recent.set([RUN, { ...RUN, id: 'r2', by: null, undoneAt: '2026-10-20T11:00' }]);
      await settle();

      const first = q('import-run-r1')!.textContent!.replace(/\s+/g, ' ');
      expect(first).toContain('stocks de départ');
      expect(first).toContain('Le 9 oct. 2026 (2026-10-20T10:00), par Sonia');
      expect(first).toContain('3 créées, 1 modifiées');
      expect(first).toContain('Annulable jusqu’au 9 oct. 2026 (2099-10-21T10:00)');
      const second = q('import-run-r2')!.textContent!.replace(/\s+/g, ' ');
      expect(second).toContain('Le 9 oct. 2026 (2026-10-20T10:00)');
      expect(second).not.toContain(', par');
      expect(second).toContain('Annulé le 9 oct. 2026 (2026-10-20T11:00)');
      expect(q('import-run-undo-r2')).toBeNull();

      await click('import-run-undo-r1');

      expect(facade.undo).toHaveBeenCalledWith('c1', 'r1');
    });

    it('drops a run whose window closes while the page stays open, with its undo, as a reload would', async () => {
      vi.useFakeTimers({ shouldAdvanceTime: true });
      try {
        recent.set([{ ...RUN, undoableUntil: new Date(Date.now() + 60_000).toISOString() }]);
        await settle();
        expect(q('import-run-undo-r1')).not.toBeNull();

        await vi.advanceTimersByTimeAsync(60_005);
        await settle();

        expect(q('import-run-r1')).toBeNull();
        expect(q('import-run-undo-r1')).toBeNull();
        expect(facade.undo).not.toHaveBeenCalled();
      } finally {
        vi.useRealTimers();
      }
    });

    it('says what the undo kept and why, and the stock it took back in the screen’s decimals', async () => {
      undone.set({
        removal: 'rm1',
        removed: [{ id: 'x1', label: 'CLI-0001' }],
        kept: [
          {
            id: 'x2',
            label: 'CLI-0002',
            uses: [{ table: 'quote_line', column: 'customer_id', count: 2 }],
          },
        ],
        rowsKept: [{ label: 'VIS-6X40', reason: 'vendor_has_code' }],
        stockTakenBack: [{ reference: 'VIS-6X40', location: 'A1', quantity: '2.5' }],
        stockKept: [{ reference: 'P-OLD', location: 'A1', reason: 'below_zero' }],
        costsKept: ['VIS-6X40'],
        updated: 2,
        changesPutBack: [],
        changesKept: [],
        changesNoted: [],
      });
      await settle();

      expect(q('import-undone-removed')?.textContent).toContain('1 retirées');
      // A file undone before its changes were kept says, as it did, that they stay.
      expect(q('import-undone-updated')?.textContent).toContain('2 restent modifiées');
      expect(q('import-undone-put-back')).toBeNull();
      expect(q('import-undone-changes-kept')).toBeNull();
      const kept = [
        ...fixture.nativeElement.querySelectorAll('[data-testid="import-undone-kept"] li'),
      ].map((item: Element) => item.textContent!.trim());
      expect(kept).toEqual([
        '« CLI-0002 » figure dans 2 lignes de devis.',
        'VIS-6X40 : le fournisseur tient encore un code.',
      ]);
      const stock = [
        ...fixture.nativeElement.querySelectorAll('[data-testid="import-undone-stock"] li'),
      ].map((item: Element) => item.textContent!.trim());
      expect(stock).toEqual([
        'VIS-6X40 à A1 : 2,5 repris.',
        'P-OLD à A1 : sorti depuis.',
        'VIS-6X40 : le coût reste.',
      ]);
    });

    it('says what the undo put back as it was, and each change it kept with why', async () => {
      undone.set({
        removal: null,
        removed: [],
        kept: [],
        rowsKept: [],
        stockTakenBack: [],
        stockKept: [],
        costsKept: [],
        updated: 3,
        changesPutBack: ['CLI-0001 Carthage', 'CLI-0002 Atlas'],
        changesKept: [
          { label: 'CLI-0003 Byrsa', column: 'name', reason: 'changed_since' },
          { label: 'CLI-0004', column: null, reason: 'gone' },
        ],
        changesNoted: [
          {
            label: 'CLI-0002 Atlas',
            column: 'phone',
            code: 'phone_kept_to_check',
            params: { value: '+216 99' },
          },
        ],
      });
      await settle();

      expect(q('import-undone-put-back')?.textContent).toContain('2 remises comme avant');
      expect(q('import-undone-updated')).toBeNull();
      const kept = [
        ...fixture.nativeElement.querySelectorAll('[data-testid="import-undone-changes-kept"] li'),
      ].map((item: Element) => item.textContent!.trim());
      expect(kept).toEqual(['CLI-0003 Byrsa — name : changé depuis.', 'CLI-0004 : n’existe plus.']);
      expect(q('import-undone-noted')?.textContent?.trim()).toBe(
        'CLI-0002 Atlas : « +216 99 » à vérifier.',
      );
    });
  });

  it('offers « Réessayer » only after a read failed, never under a refused save, and reads again as on opening', async () => {
    error.set('network');
    await settle();
    expect(q('import-error')).not.toBeNull();
    expect(q('import-retry')).toBeNull();

    readFailed.set(true);
    await settle();
    const before = facade.load.mock.calls.length;
    q('import-retry')!.click();

    expect(facade.load).toHaveBeenCalledTimes(before + 1);
  });

  it('keeps what was chosen for the file through « Réessayer », the guide on screen held while it is read again', async () => {
    chooseFile();
    await settle();
    error.set('network');
    readFailed.set(true);
    await settle();

    q('import-retry')!.click();
    await settle();

    expect(facade.load).toHaveBeenLastCalledWith('c1', 'opening-stock', true);
  });

  describe('a file sent to the worker', () => {
    // An option touched while the file is on its way dropped the wait with its outcome, though the file was stored.
    it('holds every choice made for the file while it is on its way, as the file itself', async () => {
      guide.set({ ...GUIDE, lastPairing: [{ heading: 'Réf', column: 'reference' }] });
      await settle();
      chooseFile();
      await settle();
      const held = (): Record<string, boolean> =>
        Object.fromEntries(
          Array.from(
            (fixture.nativeElement as HTMLElement).querySelectorAll<HTMLElement>(
              '[data-testid="import-mode"], [data-testid="import-encoding"], [data-testid="import-decimal-mark"],' +
                ' [data-testid="import-day-order"], [data-testid^="import-switch-"][data-testid$="recount"],' +
                ' [data-testid="import-switch-unreachable_gross"], [data-testid="import-pairing-0"]',
            ),
            (group) => {
              const controls = Array.from(
                group.querySelectorAll<HTMLInputElement | HTMLButtonElement>('input, button'),
              );
              const all = group instanceof HTMLButtonElement ? [group, ...controls] : controls;
              return [
                group.dataset['testid'],
                all.length > 0 && all.every((each) => each.disabled),
              ];
            },
          ),
        );
      const groups = [
        'import-mode',
        'import-encoding',
        'import-decimal-mark',
        'import-day-order',
        'import-switch-recount',
        'import-switch-unreachable_gross',
        'import-pairing-0',
      ];
      expect(held()).toEqual(Object.fromEntries(groups.map((group) => [group, false])));

      busy.set(true);
      await settle();
      expect(held()).toEqual(Object.fromEntries(groups.map((group) => [group, true])));
    });

    it('follows the job the address names once it opens', async () => {
      // two-pages: the address is read as the page opens, so the page is opened again with it.
      fixture.destroy();
      fixture = TestBed.createComponent(ImportPage);
      fixture.componentRef.setInput('subject', 'customers');
      fixture.componentRef.setInput('job', 'j9');
      await settle();

      expect(facade.follow).toHaveBeenCalledWith('c1', 'customers', 'j9');
    });

    it('follows the same job again on « Réessayer », whose reading of the guide forgets it', async () => {
      facade.load.mockImplementationOnce(async () => jobId.set(null));
      jobId.set('j9');
      fixture.componentRef.setInput('job', 'j9');
      error.set('network');
      readFailed.set(true);
      await settle();
      expect(facade.follow).not.toHaveBeenCalled();

      q('import-retry')!.click();
      await settle();

      expect(facade.follow).toHaveBeenCalledExactlyOnceWith('c1', 'opening-stock', 'j9');
      expect(facade.load.mock.invocationCallOrder.at(-1)).toBeLessThan(
        facade.follow.mock.invocationCallOrder[0]!,
      );
    });

    it('follows nothing when the address names no job', () => {
      expect(facade.follow).not.toHaveBeenCalled();
    });

    it('names the job sent in the address, and takes it out once forgotten', async () => {
      const router = TestBed.inject(Router);

      jobId.set('j1');
      await settle();
      expect(router.url).toBe('/?job=j1');

      fixture.componentRef.setInput('job', 'j1');
      jobId.set(null);
      await settle();
      expect(router.url).toBe('/');
    });

    it.each(['queued', 'running'] as const)(
      'says where a file %s stands while it is waited on',
      async (status) => {
        busy.set(true);
        waiting.set(status);
        await settle();

        expect(q('import-waiting')?.getAttribute('role')).toBe('status');
        expect(q('import-waiting')?.textContent).toContain(`import.waiting.${status}`);
      },
    );

    it('says nothing of a job that has ended', async () => {
      busy.set(true);
      waiting.set('done');
      await settle();

      expect(q('import-waiting')).toBeNull();
    });
  });

  it('leaves the switches of a file already previewed when a company default moves', async () => {
    chooseFile('stocks.csv');
    await settle();
    facade.run.mockImplementation(async () => report.set(CLEAN));
    await click('import-preview');
    const recount = () =>
      (q('import-switch-recount')!.querySelector('input') as HTMLInputElement).checked;
    expect(recount()).toBe(false);

    guide.set({
      ...GUIDE,
      switches: [
        { ...GUIDE.switches[0], ticked: true },
        { ...GUIDE.switches[1], answer: 'above' },
      ],
    } as never);
    await settle();

    expect(recount()).toBe(false);
    expect((q('import-store') as HTMLButtonElement).disabled).toBe(false);

    // Another file starts from what the company now says.
    report.set(null);
    chooseFile('autre.csv');
    await settle();
    expect(recount()).toBe(true);
  });
});
