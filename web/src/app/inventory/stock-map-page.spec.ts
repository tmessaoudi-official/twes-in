// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { announceSaved } from '../shared/testing/live';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import type { FormGroup } from '@angular/forms';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { ThemeFacade } from '../shared/theme/theme-facade';
import { AuthFacade } from '../auth/auth-facade';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { PRESENTATION } from '../shared/settings/settings-registry';
import { shiftedGroup, turnedGroup, type PlanRectangle } from './stock-map-geometry';
import { provideQuietFeedback, RecordedFeedback, successToasts } from '../shared/testing/feedback';
import { Feedback } from '../shared/feedback/feedback';
import { InventoryFacade } from './inventory-facade';
import type {
  InventoryError,
  LocationContents,
  StockDrawingRow,
  StockFloorRow,
  StockLocationRow,
  StockOptions,
  StockStructureRow,
  MapSearch,
  Whereabouts,
} from './inventory-types';
import { StockMapPage } from './stock-map-page';
import { PLAN_DRAFT_STORAGE, planDraftKey } from './stock-plan-storage';
import {
  changeCount,
  emptyDraft,
  parseDraft,
  placeDrawing,
  type PlanStep,
  type PlanStepCreated,
} from './stock-plan-draft';
import { StockMapVolume } from './stock-map-volume';
import { PlaceContents } from './place-contents';
import { PlaceMovement } from './place-movement';
import { By } from '@angular/platform-browser';
import { COARSE_POINTER } from '../shared/ui/pointer';
import { WINDOW_CLASS, type WindowClass } from '../shared/ui/window-class';
import { ScanBus } from '../shared/scan/scan-bus';
import { RecordDeletes } from '../shared/records/record-deletes';
import { ScreenActions } from '../shared/actions/screen-actions';
import { Immersive } from '../shared/ui/immersive';
import type { ReadFailure } from '../shared/errors/unknown-refusal';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      import: {
        rejections: {
          above_zero: 'Attendu : un nombre au-dessus de zéro.',
          invalid_text: 'Texte refusé : {{max}} caractères au plus.',
        },
      },
      inventory: {
        plan: {
          plan_of: 'Plan de {{floor}} : {{count}} rectangle(s)',
          repeat_create: 'Créer {{count}}',
          press_hint: 'Appuyez sur un emplacement pour voir ce qu’il contient.',
          pose_rule:
            'Choisissez une forme : elle se pose au centre du plan, sélectionnée. Glissez-la ou tapez ses mesures, puis Enregistrer.',
          legend_items: { door: 'Porte', dock: 'Quai' },
          nothing_drawn: 'Rien n’est encore dessiné sur cet étage.',
          no_floor: 'Aucun étage n’est encore dessiné.',
          first: {
            title: 'Dessinez votre dépôt',
            create: 'Créer le premier étage',
            wider: 'Le plan se dessine sur un écran plus large.',
            ask: 'Le premier étage est dessiné par une personne qui peut aménager le stock.',
            arrange: 'Aménager cet étage',
            done: 'fait',
            steps: {
              measure: 'Mesurez l’étage',
              build: 'Posez les murs',
              place: 'Posez vos rayonnages',
            },
          },
          here: { empty_home: '{{product}} a sa place ici ({{place}}) et il n’y en a plus.' },
          search: {
            undrawn: '{{quantity}} {{unit}} dans des emplacements non dessinés : {{codes}}',
            floor_total: 'Total sur cet étage : {{quantity}} {{unit}}',
            line: '{{code}} : {{quantity}}',
            nowhere_drawn: 'Ce produit n’est sur aucun emplacement dessiné.',
            note_title: 'Bon de livraison {{note}}',
            lines_badge: '{{count}} lignes',
          },
        },
        errors: { level_taken: 'Ce niveau est déjà occupé.' },
      },
    });
  }
}

const ground: StockFloorRow = {
  id: 'f1',
  establishmentId: 'e1',
  name: 'Rez-de-chaussée',
  level: 0,
  widthMetres: null,
  depthMetres: null,
  imageFileId: null,
  imageMetresWide: null,
  imageOpacity: 35,
  drawingCount: 1,
  version: 1,
};
const upstairs: StockFloorRow = { ...ground, id: 'f2', name: 'Étage 1', level: 1, drawingCount: 0 };

const rack: StockLocationRow = {
  id: 'l1',
  establishmentId: 'e1',
  parentId: null,
  kind: 'rack',
  code: 'R1',
  name: 'Rayonnage 1',
  isDefault: false,
  childCount: 0,
  movementCount: 0,
  drawnOnFloorId: null,
  version: 1,
};
const zone: StockLocationRow = { ...rack, id: 'l2', kind: 'zone', code: 'Z1', name: 'Visserie' };
const bin: StockLocationRow = { ...rack, id: 'l3', kind: 'bin', code: 'R1-A1', name: 'Bac A1' };

const drawn: StockDrawingRow = {
  id: 'd1',
  floorId: 'f1',
  locationId: 'l1',
  locationCode: 'R1',
  locationName: 'Rayonnage 1',
  locationKind: 'rack',
  x: '2.500',
  y: '4.000',
  width: '3.900',
  depth: '0.600',
  rotation: 0,
  height: '2.100',
  version: 1,
};

/** The canvas's own partition: 6,90 × 0,20 m, a thickness the stock palette would refuse outright. */
const wall: StockStructureRow = {
  id: 's1',
  floorId: 'f1',
  kind: 'wall',
  name: 'Mur nord',
  x: '0.000',
  y: '0.000',
  width: '6.900',
  depth: '0.200',
  rotation: 0,
  height: '3.000',
  version: 1,
};

const options: StockOptions = {
  establishments: [{ id: 'e1', code: '000', name: 'Bab Saadoun', isActive: true }],
  // This company's own sizes, not the declared defaults: a palette that posed 3,90 would pass either way.
  planShapes: [
    { shape: 'rack', width: 2.4, depth: 0.6 },
    { shape: 'zone', width: 6, depth: 4 },
    { shape: 'aisle', width: 10, depth: 1.2 },
  ],
  // Likewise the building's own measurements, so a tool posing the declared default would not pass by luck.
  structureShapes: [
    { kind: 'wall', width: 5, depth: 0.15, height: 2.8 },
    { kind: 'door', width: 0.8, depth: 0.15, height: 2 },
    { kind: 'post', width: 0.3, depth: 0.3, height: 2.8 },
    { kind: 'dock', width: 2.6, depth: 0.15, height: 3.5 },
  ],
  sharedLocationCode: 'in_hand',
};

describe('StockMapPage', () => {
  const error = signal<InventoryError | null>(null);
  const busy = signal(false);
  const floors = signal<readonly StockFloorRow[]>([upstairs, ground]);
  const drawings = signal<readonly StockDrawingRow[]>([drawn]);
  const locations = signal<readonly StockLocationRow[]>([rack, zone, bin]);
  const structures = signal<readonly StockStructureRow[]>([wall]);
  const contents = signal<LocationContents | null>(null);
  const whereabouts = signal<MapSearch | null>(null);
  const holdings = signal<ReadonlyMap<string, number>>(new Map());
  const refusedEntry = signal<string | null>(null);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const readFailed = signal(false);
  const floorsRead = signal(true);
  const planRead = signal<string | null>(null);
  const facade = {
    countContexts: vi.fn(async () => []),
    contents: contents.asReadonly(),
    contentsFailed: signal<{ locationId: string; failure: ReadFailure } | null>(null).asReadonly(),
    receiptCost: vi.fn(async () => ({ mode: 'average' })),
    holdings: holdings.asReadonly(),
    reloadHoldings: vi.fn(),
    whereabouts: whereabouts.asReadonly(),
    loadWhereabouts: vi.fn(),
    reloadWhereabouts: vi.fn(),
    pickProducts: vi.fn(),
    productNamed: vi.fn(async (companyId: string, productId: string) => {
      const [named] = (await facade.pickProducts(companyId, { ids: [productId] })) as unknown[];
      return { product: named ?? null };
    }),
    loadContents: vi.fn(),
    reloadContents: vi.fn(),
    options: signal<StockOptions | null>(options).asReadonly(),
    locations: locations.asReadonly(),
    floors: floors.asReadonly(),
    floorsRead: floorsRead.asReadonly(),
    planRead: planRead.asReadonly(),
    drawings: drawings.asReadonly(),
    structures: structures.asReadonly(),
    busy: busy.asReadonly(),
    error: error.asReadonly(),
    readFailed: readFailed.asReadonly(),
    refusedEntry: refusedEntry.asReadonly(),
    refusals: refusals.asReadonly(),
    loadPlanContext: vi.fn(),
    loadDrawings: vi.fn(),
    reloadDrawings: vi.fn(),
    loadStructures: vi.fn(),
    reloadStructures: vi.fn(),
    planOf: vi.fn(),
    floorInHand: vi.fn((): string | null => null),
    forgetFloor: vi.fn(),
    createFloor: vi.fn(),
    reviseFloor: vi.fn(),
    deleteLocation: vi.fn(),
    repeatDrawing: vi.fn(),
    changePlan: vi.fn(),
    clearError: vi.fn(),
    record: vi.fn(),
  };
  const deletes = { remove: vi.fn() };
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasPermission: vi.fn(),
  };
  const windowClass = signal<WindowClass>('expanded');
  const coarse = signal(false);
  const showComing = signal(true);
  /** This browser's kept drafts, fresh for each case so one case's work is never offered to the next. */
  let planStorage = new PageMemoryStorage();
  let fixture: ComponentFixture<StockMapPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  function type(testId: string, value: string): void {
    const input = q(testId) as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }

  /** A select opens in the CDK overlay; the control is what the form actually carries. */
  const drawingGroup = (): FormGroup =>
    (
      fixture.componentInstance as unknown as { drawingFormGroup: () => FormGroup }
    ).drawingFormGroup();

  async function arrange(): Promise<void> {
    readFailed.set(false);
    floorsRead.set(true);
    planRead.set(null);
    planStorage = new PageMemoryStorage();
    error.set(null);
    refusedEntry.set(null);
    refusals.set([]);
    busy.set(false);
    floors.set([upstairs, ground]);
    drawings.set([drawn]);
    locations.set([rack, zone, bin]);
    structures.set([wall]);
    contents.set(null);
    holdings.set(new Map());
    facade.reloadHoldings.mockReset().mockResolvedValue(undefined);
    facade.loadContents.mockReset().mockResolvedValue(undefined);
    whereabouts.set(null);
    facade.loadWhereabouts.mockReset().mockResolvedValue(undefined);
    facade.reloadWhereabouts.mockReset().mockResolvedValue(undefined);
    facade.pickProducts.mockReset().mockResolvedValue([]);
    facade.reloadContents.mockReset().mockResolvedValue(undefined);
    facade.loadPlanContext.mockReset().mockResolvedValue(true);
    facade.loadDrawings.mockReset().mockResolvedValue(true);
    facade.reloadDrawings.mockReset().mockResolvedValue(undefined);
    facade.loadStructures.mockReset().mockImplementation(async (_c: string, floorId: string) => {
      planRead.set(floorId);
      return true;
    });
    facade.reloadStructures.mockReset().mockResolvedValue(undefined);
    facade.planOf
      .mockReset()
      .mockImplementation(async () => ({ drawings: drawings(), structures: structures() }));
    facade.createFloor.mockReset().mockResolvedValue(true);
    facade.reviseFloor.mockReset().mockResolvedValue(true);
    facade.clearError.mockReset().mockImplementation(() => error.set(null));
    deletes.remove.mockReset().mockResolvedValue(true);
    facade.deleteLocation.mockReset().mockResolvedValue(true);
    facade.repeatDrawing.mockReset().mockResolvedValue([]);
    // The floor as the step left it: each rectangle and piece moved one version further, nothing created.
    facade.changePlan.mockReset().mockImplementation(
      async (
        _c: string,
        _f: string,
        step: {
          moves: { drawingId: string; version: number }[];
          structureMoves: { structureId: string; version: number }[];
        },
      ) => ({
        drawings: drawings().map((row) => ({
          ...row,
          version: row.version + (step.moves.some((move) => move.drawingId === row.id) ? 1 : 0),
        })),
        structures: structures().map((row) => ({
          ...row,
          version:
            row.version + (step.structureMoves.some((move) => move.structureId === row.id) ? 1 : 0),
        })),
        created: { draws: [], newPlaces: [], structureBuilds: [] },
      }),
    );
    auth.hasPermission.mockReset().mockReturnValue(true);
    windowClass.set('expanded');
    coarse.set(false);
    showComing.set(true);
    TestBed.configureTestingModule({
      imports: [StockMapPage],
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
        { provide: InventoryFacade, useValue: facade },
        { provide: RecordDeletes, useValue: deletes },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        { provide: PLAN_DRAFT_STORAGE, useValue: planStorage },
        { provide: WINDOW_CLASS, useValue: windowClass.asReadonly() },
        { provide: COARSE_POINTER, useValue: coarse.asReadonly() },
        {
          provide: ThemeFacade,
          useValue: {
            showComing,
            scheme: signal('light'),
            accent: signal('#1f6feb'),
            themePreset: signal('vif'),
          },
        },
      ],
    });
    // Most of what is tested here is drawing, which only Aménager offers; Consulter's own cases go back to the plain URL.
    await TestBed.inject(Router).navigateByUrl('/?mode=arrange');
    fixture = TestBed.createComponent(StockMapPage);
    await settle();
  }

  // The page's first render on a fresh worker costs several cases' time, and under a loaded machine it outran the first
  // case's five seconds: it is paid here, once, under the hook's own limit.
  beforeAll(async () => {
    await arrange();
    fixture.destroy();
    TestBed.resetTestingModule();
  });

  beforeEach(arrange);

  afterEach(() => {
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  /** The ground floor is level 0 and the list arrives out of order, so the sort is what picks it. */
  it('opens on the lowest floor and reads what is drawn on it', () => {
    expect(facade.loadPlanContext).toHaveBeenCalledWith('c1');
    expect(facade.loadDrawings).toHaveBeenCalledWith('c1', 'f1');
    // Its labels start where their rectangle does; read right to left, an SVG text runs out of its box the other way.
    expect(q('stock-map-svg')?.getAttribute('direction')).toBe('ltr');
    expect(q('stock-map-svg')?.getAttribute('aria-label')).toBe(
      'Plan de Rez-de-chaussée : 1 rectangle(s)',
    );
  });

  it('draws each rectangle in metres, turned about its own centre', () => {
    const rectangle = fixture.nativeElement.querySelector(
      '[data-testid^="stock-drawing-rect-"]',
    ) as SVGRectElement;
    expect(rectangle.getAttribute('x')).toBe('2.5');
    expect(rectangle.getAttribute('y')).toBe('4');
    expect(rectangle.getAttribute('width')).toBe('3.9');
    // The footprint's second side is the SVG's height: a plan is seen from above.
    expect(rectangle.getAttribute('height')).toBe('0.6');

    const group = fixture.nativeElement.querySelector(
      '[data-testid^="stock-drawing-group-"]',
    ) as SVGGElement;
    expect(group.getAttribute('transform')).toBe('rotate(0 4.45 4.3)');
  });

  /** The plan is not the only way in: decision 8 says a phone reads the map, and a list is reachable there. */
  it('lists what is drawn beside the plan, so nothing needs pointing at the drawing', () => {
    expect(q('stock-drawing-R1')?.textContent).toContain('Rayonnage 1');
  });

  it('shows the other floor when it is asked for, and reads that floor’s rectangles', async () => {
    q('stock-floor-f2')!.click();
    await settle();

    expect(facade.loadDrawings).toHaveBeenLastCalledWith('c1', 'f2');
  });

  /**
   * The floor being looked at is MARKED, not disabled. A disabled control cannot be focused, so it would be the one
   * tab a keyboard cannot reach and a screen reader skips — and, measurably, a click on it waits for ever.
   */
  it('marks the floor being looked at without taking it out of reach', () => {
    const current = q('stock-floor-f1')!;
    expect(current.getAttribute('aria-current')).toBe('true');
    expect((current as HTMLButtonElement).disabled).toBe(false);
    expect(q('stock-floor-f2')!.getAttribute('aria-current')).toBeNull();
  });

  it('says so when a floor carries nothing yet, rather than showing an empty frame alone', async () => {
    drawings.set([]);
    await settle();

    expect(q('stock-map-empty')?.textContent).toContain('Rien n’est encore dessiné');
  });

  it('says so when the company has drawn no floor at all', async () => {
    floors.set([]);
    await settle();

    expect(q('stock-map-no-floor')?.textContent).toContain('Aucun étage');
    expect(q('stock-map-svg')).toBeNull();
  });

  /** The first thing a depot without a plan sees: what a plan is made of, and the one press that starts it. */
  it('shows how a plan is drawn when there is no floor, and starts the first one on a press', async () => {
    await TestBed.inject(Router).navigateByUrl('/');
    floors.set([]);
    await settle();

    expect(q('stock-map-first-use')?.textContent).toContain('Dessinez votre dépôt');
    expect(q('stock-map-step-measure')?.textContent).toContain('Mesurez l’étage');
    expect(q('stock-map-step-place')).not.toBeNull();
    expect(q('stock-map-step-done-measure')).toBeNull();
    expect(q('stock-floor-add')?.textContent).toContain('Créer le premier étage');

    q('stock-floor-add')!.click();
    await settle();
    expect(TestBed.inject(Router).url).toBe('/?mode=arrange');
    expect(q('field-name')).not.toBeNull();
    // The card has done its work: no second button stands beside the form it opened.
    expect(q('stock-floor-add')).toBeNull();
  });

  it('tells a phone that the plan is drawn on a wider screen, rather than offering to draw it there', async () => {
    windowClass.set('compact');
    floors.set([]);
    await settle();

    expect(q('stock-map-first-wider')).not.toBeNull();
    expect(q('stock-floor-add')).toBeNull();
    expect(q('stock-map-first-ask')).toBeNull();
  });

  it('tells somebody who may not arrange the stock who draws the plan', async () => {
    auth.hasPermission.mockReturnValue(false);
    floors.set([]);
    fixture = TestBed.createComponent(StockMapPage);
    await settle();

    expect(q('stock-map-first-ask')?.textContent).toContain('aménager le stock');
    expect(q('stock-floor-add')).toBeNull();
  });

  /** Each step is ticked from what the floor holds, never by hand: a measured floor and a wall tick two of three. */
  it('ticks the steps an empty floor has already been through', async () => {
    floors.set([upstairs, { ...ground, widthMetres: '20.00', depthMetres: '12.00' }]);
    drawings.set([]);
    await settle();

    expect(q('stock-map-first-floor')).not.toBeNull();
    expect(q('stock-map-step-done-measure')).not.toBeNull();
    expect(q('stock-map-step-done-build')).not.toBeNull();
    expect(q('stock-map-step-done-place')).toBeNull();
    // Already arranging, so nothing to send there.
    expect(q('stock-map-first-arrange')).toBeNull();

    structures.set([]);
    await settle();
    expect(q('stock-map-step-done-build')).toBeNull();
  });

  it('sends an empty floor seen in Consulter to Aménager, and steps aside once something is drawn', async () => {
    await TestBed.inject(Router).navigateByUrl('/');
    drawings.set([]);
    await settle();

    q('stock-map-first-arrange')!.click();
    await settle();
    expect(TestBed.inject(Router).url).toBe('/?mode=arrange');

    drawings.set([drawn]);
    await settle();
    expect(q('stock-map-first-floor')).toBeNull();
  });

  /**
   * One way in (the stock map brief, § 5.3): the company's shapes, a free rectangle, then the building's tools, with
   * the rule said once above them. The form opens whichever is picked, so typing the measures stays one press away.
   */
  it('offers one palette to pose from, the free rectangle among the shapes, and no separate draw button', async () => {
    expect(q('stock-drawing-add')).toBeNull();
    expect(q('stock-map-pose-rule')?.textContent).toContain('Choisissez une forme');
    const palette = q('stock-map-palette')!;
    expect(palette.querySelector('[data-testid="stock-shape-rack"]')).not.toBeNull();
    expect(palette.querySelector('[data-testid="stock-map-trace"]')).not.toBeNull();

    q('stock-map-trace')!.click();
    await settle();
    expect(q('stock-map-trace')?.getAttribute('aria-pressed')).toBe('true');
    q('stock-map-trace-type')!.click();
    await settle();
    expect(q('stock-drawing-form')).not.toBeNull();
    expect(facade.changePlan).not.toHaveBeenCalled();
  });

  /** « Enregistrer »: the floor's draft sent as one step; answers the step it sent. */
  async function savePlanned(): Promise<PlanStep> {
    (q('stock-plan-save') as HTMLButtonElement).click();
    await settle();
    expect(facade.changePlan).toHaveBeenCalled();

    return facade.changePlan.mock.calls.at(-1)![2] as PlanStep;
  }

  /** What « Enregistrer » would answer for a step that drew or built something new. */
  function savedWith(
    created: Partial<PlanStepCreated>,
    drawn: readonly StockDrawingRow[] = drawings(),
    built: readonly StockStructureRow[] = structures(),
  ): void {
    facade.changePlan.mockImplementationOnce(async () => ({
      drawings: drawn,
      structures: built,
      created: { draws: [], newPlaces: [], structureBuilds: [], ...created },
      floorVersion: null,
    }));
  }

  const unsaved = (): string | null => q('stock-plan-unsaved')?.getAttribute('data-count') ?? null;

  it('draws a location on the floor being looked at, snapped to the grid when it is saved', async () => {
    q('stock-map-trace')!.click();
    await settle();
    q('stock-map-trace-type')!.click();
    await settle();
    drawingGroup().get('origin')!.setValue('existing');
    drawingGroup().get('locationId')!.setValue('l2');
    type('field-x', '2.6');
    type('field-y', '4.1');
    await settle();
    expect(facade.changePlan).not.toHaveBeenCalled();

    const step = await savePlanned();
    // The place goes to the grid (2,6 → 2,5); a measurement does not.
    expect(step.draws).toEqual([
      expect.objectContaining({ locationId: 'l2', x: '2.500', y: '4.000' }),
    ]);
    expect(step.moves).toEqual([]);
    expect(successToasts()).toContain('inventory.plan.plan_saved');
  });

  it('moves the rectangle being edited rather than drawing a second one for the same rack', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    q('stock-drawing-edit')!.click();
    await settle();
    type('field-x', '7');
    await settle();

    const step = await savePlanned();
    expect(step.moves).toEqual([
      expect.objectContaining({ drawingId: 'd1', x: '7.000', version: 1 }),
    ]);
    expect(step.draws).toEqual([]);
    expect(step.newPlaces).toEqual([]);
  });

  it('erases a rectangle without touching what it was drawn for', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    q('stock-drawing-erase')!.click();
    await settle();
    expect(firstRect()).toBeNull();
    expect(facade.changePlan).not.toHaveBeenCalled();

    const step = await savePlanned();
    expect(step.erasures).toEqual([{ drawingId: 'd1', version: 1 }]);
    expect(facade.deleteLocation).not.toHaveBeenCalled();
  });

  /** The toast's « Annuler » after a save: what it runs, read back from what was recorded. */
  function undoOf(key: string): () => void {
    const said = [...(TestBed.inject(Feedback) as RecordedFeedback).said]
      .reverse()
      .find((one) => one.key === key);
    expect(said?.action?.key).toBe('inventory.plan.undo');
    return said!.action!.run;
  }

  // ——— undo, not « are you sure » (the stock map brief, § 5.3): undrawing never touches the location ———

  it('draws an undrawn rectangle back where it was when « Annuler » is pressed', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    q('stock-drawing-erase')!.click();
    await settle();
    await savePlanned();

    undoOf('inventory.plan.plan_saved')();
    await settle();
    expect((facade.changePlan.mock.calls.at(-1)![2] as PlanStep).draws).toEqual([
      expect.objectContaining({
        locationId: 'l1',
        x: '2.500',
        y: '4.000',
        width: '3.900',
        depth: '0.600',
        height: '2.100',
      }),
    ]);
    expect(successToasts()).toContain('inventory.plan.undone');
  });

  it('puts a moved rectangle back where it stood when « Annuler » is pressed', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    q('stock-drawing-edit')!.click();
    await settle();
    type('field-x', '7');
    await settle();
    expect((await savePlanned()).moves).toEqual([
      expect.objectContaining({ drawingId: 'd1', x: '7.000', version: 1 }),
    ]);

    // Taken back on the version its save produced, never over someone else's change.
    const takeBack = undoOf('inventory.plan.plan_saved');
    takeBack();
    await settle();
    expect((facade.changePlan.mock.calls.at(-1)![2] as PlanStep).moves).toEqual([
      expect.objectContaining({ drawingId: 'd1', x: '2.500', y: '4.000', version: 2 }),
    ]);

    (TestBed.inject(Feedback) as RecordedFeedback).said.length = 0;
    facade.changePlan.mockImplementationOnce(async () => {
      error.set('record_changed');
      return null;
    });
    takeBack();
    // The refusal is cleared after the request answers, a turn later than the settle that follows the press.
    await vi.waitFor(() =>
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual({
        kind: 'failure',
        key: 'live.undo_refused',
        params: undefined,
      }),
    );
    await settle();
    expect(q('stock-map-error')).toBeNull();
  });

  /**
   * Saved by someone else since: their rectangle is theirs now, and only it is let go. What else was arranged stays on
   * the board, said, and goes with the next « Enregistrer ».
   */
  it('lets go only a rectangle saved since, keeps the rest of the plan, and says how many were let go', async () => {
    drawings.set([drawn, { ...drawn, id: 'd2', locationId: 'l2', locationCode: 'Z1', x: '8.000' }]);
    await settle();
    q('stock-drawing-R1')!.click();
    await settle();
    boardKey('ArrowRight');
    q('stock-drawing-Z1')!.click();
    await settle();
    boardKey('ArrowRight');
    await settle();
    expect(unsaved()).toBe('2');

    facade.changePlan.mockImplementationOnce(async () => {
      error.set('record_changed');
      return null;
    });
    facade.reloadDrawings.mockImplementationOnce(async () =>
      drawings.set(
        drawings().map((one) => (one.id === 'd1' ? { ...one, height: '3.000', version: 2 } : one)),
      ),
    );
    await savePlanned();
    await vi.waitFor(() => expect(facade.reloadDrawings).toHaveBeenCalledWith('c1'));
    await settle();

    expect(q('stock-map-error')).toBeNull();
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual(
      expect.objectContaining({
        kind: 'failure',
        key: 'inventory.plan.plan_changed',
        params: { floor: 'Rez-de-chaussée', count: 1 },
      }),
    );
    expect(unsaved()).toBe('1');
    const step = await savePlanned();
    expect(step.moves).toEqual([
      expect.objectContaining({ drawingId: 'd2', x: '8.250', version: 1 }),
    ]);
  });

  /**
   * Erased by someone else since: nothing on the board can let that one change go, so it goes with the plan read again,
   * as one saved since does, or every later save would be refused for it.
   */
  it.each([
    ['rectangle', 'rectangle_gone', 'moves[0].drawingId'],
    ['wall', 'piece_gone', 'structureMoves[0].structureId'],
  ] as const)(
    'lets go only the %s erased since, keeps the rest of the plan and says it',
    async (shape, reason, field) => {
      drawings.set([
        drawn,
        { ...drawn, id: 'd2', locationId: 'l2', locationCode: 'Z1', x: '8.000' },
      ]);
      await settle();
      if (shape === 'rectangle') q('stock-drawing-R1')!.click();
      else q('stock-structure-wall')!.dispatchEvent(new MouseEvent('click', { bubbles: true }));
      await settle();
      boardKey('ArrowRight');
      q('stock-drawing-Z1')!.click();
      await settle();
      boardKey('ArrowRight');
      await settle();
      expect(unsaved()).toBe('2');

      facade.changePlan.mockImplementationOnce(async () => {
        error.set('invalid');
        refusedEntry.set(field);
        refusals.set([{ field, reason, params: {} }]);
        return null;
      });
      const gone = () => {
        if (shape === 'rectangle') drawings.set(drawings().filter((one) => one.id !== 'd1'));
        else structures.set([]);
      };
      facade.reloadDrawings.mockImplementationOnce(async () => gone());
      await savePlanned();
      await vi.waitFor(() =>
        expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual(
          expect.objectContaining({
            kind: 'failure',
            key: 'inventory.plan.plan_changed',
            params: { floor: 'Rez-de-chaussée', count: 1 },
          }),
        ),
      );
      await settle();

      expect(unsaved()).toBe('1');
      const step = await savePlanned();
      expect(step.structureMoves).toEqual([]);
      expect(step.moves).toEqual([
        expect.objectContaining({ drawingId: 'd2', x: '8.250', version: 1 }),
      ]);
    },
  );

  describe('the shape whose form is open, saved by somebody else meanwhile', () => {
    const openForm = async (): Promise<void> => {
      (fixture.componentInstance as never as { draw: (t: StockDrawingRow) => void }).draw(drawn);
      await settle();
    };
    // The floor shown is the one read, so another's save reads its shapes again rather than opening it anew.
    beforeEach(() => facade.floorInHand.mockReturnValue('f1'));
    afterEach(() => facade.floorInHand.mockReturnValue(null));

    /** Their save, read by the page's own reading of the plan and by the form's. */
    const theySave = (kind: 'venue_spot' | 'venue_structure', read: () => void): Promise<void> => {
      facade.reloadDrawings.mockImplementation(async () => read());
      facade.reloadStructures.mockImplementation(async () => read());
      return announceSaved(kind, kind === 'venue_spot' ? 'd1' : 's1');
    };

    it('shows what they saved in every field nobody typed in here, and says who', async () => {
      await openForm();
      await theySave('venue_spot', () => drawings.set([{ ...drawn, x: '6.000', version: 2 }]));
      await settle();

      expect(drawingGroup().get('x')!.value).toBe('6.000');
      expect(planUnsaved() ?? '0').toBe('0');
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual(
        expect.objectContaining({ key: 'live.notice', params: { name: 'Nadia' } }),
      );

      // What is typed next goes over their version, their move kept.
      drawingGroup().get('height')!.setValue('3.000');
      await settle();
      expect((await savePlanned()).moves).toEqual([
        expect.objectContaining({ drawingId: 'd1', x: '6.000', height: '3.000', version: 2 }),
      ]);
    });

    it('keeps what is typed over it, says it above the form, and saves both changes on their version', async () => {
      await openForm();
      drawingGroup().get('height')!.setValue('3.000');
      await settle();
      await theySave('venue_spot', () =>
        drawings.set([{ ...drawn, x: '6.000', height: '2.500', version: 2 }]),
      );
      await settle();

      expect(q('record-changed')?.textContent).toContain('live.changed_by');
      expect(q('stock-drawing-form')?.textContent).toContain('live.theirs');
      expect((await savePlanned()).moves).toEqual([
        expect.objectContaining({ drawingId: 'd1', x: '6.000', height: '3.000', version: 2 }),
      ]);
    });

    it('merges a save its announcement never told, once this one is refused for it', async () => {
      await openForm();
      drawingGroup().get('height')!.setValue('3.000');
      await settle();
      facade.changePlan.mockImplementationOnce(async () => {
        error.set('record_changed');
        return null;
      });
      facade.reloadDrawings.mockImplementationOnce(async () =>
        drawings.set([{ ...drawn, x: '6.000', version: 2 }]),
      );
      await savePlanned();
      await vi.waitFor(() => expect(drawingGroup().get('x')!.value).toBe('6.000'));
      await settle();

      expect(drawingGroup().get('height')!.value).toBe('3.000');
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual(
        expect.objectContaining({ kind: 'failure', key: 'live.saved_since' }),
      );
      expect((await savePlanned()).moves).toEqual([
        expect.objectContaining({ drawingId: 'd1', x: '6.000', height: '3.000', version: 2 }),
      ]);
    });

    /** What the draft held before the form opened was written over an older version: it stays the server's to refuse. */
    it('never takes a move made over an older version as made over theirs', async () => {
      q('stock-drawing-R1')!.click();
      await settle();
      boardKey('ArrowRight');
      await settle();
      drawings.set([{ ...drawn, height: '3.000', version: 2 }]);
      await settle();
      await openForm();
      await theySave('venue_spot', () =>
        drawings.set([{ ...drawn, height: '3.000', y: '5.000', version: 3 }]),
      );
      await settle();

      facade.changePlan.mockImplementationOnce(async () => {
        error.set('record_changed');
        return null;
      });
      expect((await savePlanned()).moves).toEqual([
        expect.objectContaining({ drawingId: 'd1', version: 1 }),
      ]);
      // Let go then, on the board and in the form alike.
      await vi.waitFor(() => expect(planUnsaved() ?? '0').toBe('0'));
      expect(drawingGroup().get('x')!.value).toBe('2.500');
    });

    it('does the same for a piece of the building', async () => {
      (
        fixture.componentInstance as never as { openStructure: (t: StockStructureRow) => void }
      ).openStructure(wall);
      await settle();
      const group = (
        fixture.componentInstance as unknown as { structureFormGroup: () => FormGroup }
      ).structureFormGroup();
      group.get('height')!.setValue('2.800');
      await settle();
      await theySave('venue_structure', () =>
        structures.set([{ ...wall, name: 'Mur du quai', version: 2 }]),
      );
      await settle();

      expect(group.get('name')!.value).toBe('Mur du quai');
      expect(q('record-changed')).not.toBeNull();
      expect((await savePlanned()).structureMoves).toEqual([
        expect.objectContaining({
          structureId: 's1',
          name: 'Mur du quai',
          height: '2.800',
          version: 2,
        }),
      ]);
    });
  });

  /** Refused for one shape: that shape is chosen, its form open where the error is said. */
  it('opens the shape a refusal names, so the error is read beside what it is about', async () => {
    q('stock-shape-rack')!.click();
    await settle();
    q('stock-drawing-close')!.click();
    await settle();
    expect(q('stock-drawing-form')).toBeNull();

    facade.changePlan.mockImplementationOnce(async () => {
      error.set('code_taken');
      refusedEntry.set('newPlaces[0].code');
      return null;
    });
    await savePlanned();
    await settle();

    expect(q('stock-drawing-form')).not.toBeNull();
    expect(drawingGroup().get('newLocationCode')!.value).toBe('R2');
    expect(unsaved()).toBe('1');
  });

  it('says why a step was refused under the field of the shape it opens', async () => {
    q('stock-shape-rack')!.click();
    await settle();
    q('stock-drawing-close')!.click();
    await settle();

    facade.changePlan.mockImplementationOnce(async () => {
      error.set('invalid');
      refusedEntry.set('newPlaces[0].code');
      refusals.set([{ field: 'newPlaces[0].code', reason: 'invalid_text', params: { max: 20 } }]);
      return null;
    });
    await savePlanned();
    await settle();

    expect(q('field-error-newLocationCode')?.textContent).toContain(
      'Texte refusé : 20 caractères au plus.',
    );
  });

  /** Slice 7b: a rack posed from the palette is a new rack, with the code after the establishment's last one. */
  it('poses a new place from the palette, proposing its kind and the next code', async () => {
    q('stock-shape-rack')!.click();
    await settle();
    expect(drawingGroup().getRawValue()).toEqual(
      expect.objectContaining({ origin: 'new', newLocationKind: 'rack', newLocationCode: 'R2' }),
    );
    q('stock-shape-zone')!.click();
    await settle();
    expect(drawingGroup().getRawValue()).toEqual(
      expect.objectContaining({ newLocationKind: 'zone', newLocationCode: 'Z2' }),
    );
  });

  it('saves a new place with its rectangle, by its kind, code and name and no location id', async () => {
    q('stock-shape-rack')!.click();
    await settle();
    type('field-newLocationName', 'Rayonnage 2');
    await settle();

    const step = await savePlanned();
    expect(step.newPlaces).toEqual([
      expect.objectContaining({ kind: 'rack', code: 'R2', name: 'Rayonnage 2' }),
    ]);
    expect(step.draws).toEqual([]);
  });

  /** « Annuler » leaves nothing behind: the rectangle is undrawn and the place made a moment ago deleted. */
  it('takes back a new place and its rectangle together when « Annuler » is pressed', async () => {
    q('stock-shape-rack')!.click();
    await settle();
    type('field-newLocationName', 'Rayonnage 2');
    await settle();
    savedWith({ newPlaces: [{ drawingId: 'd9', locationId: 'l9' }] }, [
      drawn,
      { ...drawn, id: 'd9', locationId: 'l9', locationCode: 'R2' },
    ]);
    await savePlanned();

    undoOf('inventory.plan.plan_saved')();
    await settle();
    expect((facade.changePlan.mock.calls.at(-1)![2] as PlanStep).erasures).toEqual([
      { drawingId: 'd9', version: 1 },
    ]);
    expect(facade.deleteLocation).toHaveBeenLastCalledWith('c1', 'l9');
  });

  it('offers no « Annuler » over a place just made to whoever may not remove places, since it would stay', async () => {
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'stock.remove');
    fixture = TestBed.createComponent(StockMapPage);
    await settle();
    q('stock-shape-rack')!.click();
    await settle();
    type('field-newLocationName', 'Rayonnage 2');
    await settle();
    savedWith({ newPlaces: [{ drawingId: 'd9', locationId: 'l9' }] }, [
      drawn,
      { ...drawn, id: 'd9', locationId: 'l9', locationCode: 'R2' },
    ]);
    await savePlanned();

    const said = (TestBed.inject(Feedback) as RecordedFeedback).said.find(
      (one) => one.key === 'inventory.plan.plan_saved',
    );
    expect(said).toBeDefined();
    expect(said!.action).toBeUndefined();
  });

  it('undraws a rectangle just drawn when « Annuler » is pressed, leaving its location as it was', async () => {
    locations.set([rack, zone, bin, { ...zone, id: 'l4', code: 'Z2', name: 'Quai' }]);
    q('stock-map-trace')!.click();
    await settle();
    q('stock-map-trace-type')!.click();
    await settle();
    drawingGroup().get('origin')!.setValue('existing');
    drawingGroup().get('locationId')!.setValue('l2');
    await settle();
    savedWith({ draws: ['d9'] }, [
      drawn,
      { ...drawn, id: 'd9', locationId: 'l2', locationCode: 'Z1' },
    ]);
    await savePlanned();

    undoOf('inventory.plan.plan_saved')();
    await settle();
    expect((facade.changePlan.mock.calls.at(-1)![2] as PlanStep).erasures).toEqual([
      { drawingId: 'd9', version: 1 },
    ]);
    expect(facade.deleteLocation).not.toHaveBeenCalled();
  });

  // ——— the keyboard in Aménager (the stock map brief, § 5.3): what a gesture does, without a pointer ———

  function boardKey(key: string, shiftKey = false): void {
    (q('stock-map-board') as HTMLElement).dispatchEvent(
      new KeyboardEvent('keydown', { key, shiftKey, bubbles: true, cancelable: true }),
    );
  }

  it('moves the chosen rectangle by a quarter metre with the arrows, a metre with Shift, into the plan alone', async () => {
    q('stock-drawing-R1')!.click();
    await settle();

    boardKey('ArrowRight');
    await settle();
    expect(firstRect().getAttribute('x')).toBe('2.75');
    boardKey('ArrowRight', true);
    boardKey('ArrowDown');
    await settle();
    expect(firstRect().getAttribute('x')).toBe('3.75');
    expect(firstRect().getAttribute('y')).toBe('4.25');
    expect(unsaved()).toBe('1');
    expect(facade.changePlan).not.toHaveBeenCalled();
  });

  it('turns the chosen rectangle by fifteen degrees with R, back with Shift R, and undraws it with Suppr', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    const turn = (): string | null =>
      fixture.nativeElement
        .querySelector('[data-testid="stock-drawing-group-R1"]')
        ?.getAttribute('transform') ?? null;

    boardKey('r');
    await settle();
    expect(turn()).toBe('rotate(15 4.45 4.3)');
    boardKey('R', true);
    boardKey('R', true);
    await settle();
    expect(turn()).toBe('rotate(345 4.45 4.3)');

    boardKey('Delete');
    await settle();
    expect(turn()).toBeNull();
    expect((await savePlanned()).erasures).toEqual([{ drawingId: 'd1', version: 1 }]);
  });

  it('goes to the next rectangle with Tab, and lets the focus leave the board after the last', async () => {
    drawings.set([drawn, { ...drawn, id: 'd2', locationId: 'l2', locationCode: 'Z1', x: '8.000' }]);
    await settle();
    q('stock-drawing-R1')!.click();
    await settle();

    const tab = new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true });
    (q('stock-map-board') as HTMLElement).dispatchEvent(tab);
    await settle();
    expect(tab.defaultPrevented).toBe(true);
    expect(q('stock-drawing-Z1')?.getAttribute('aria-pressed')).toBe('true');

    const out = new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true });
    (q('stock-map-board') as HTMLElement).dispatchEvent(out);
    expect(out.defaultPrevented).toBe(false);
  });

  it('never moves a rack from the keyboard in Consulter: the arrows move the view', async () => {
    await consult();
    q('stock-drawing-R1')!.click();
    await settle();
    boardKey('ArrowRight');
    boardKey('Delete');
    await settle();
    expect(drawingGroup()).toBeNull();
    // Neither moved nor erased: the rack is drawn where it was, and the plan holds nothing to save.
    expect(q('stock-drawing-rect-R1')?.getAttribute('x')).toBe('2.5');
    expect(planUnsaved() ?? '0').toBe('0');
  });

  it('offers to remove only a floor that carries nothing', async () => {
    q('stock-floor-f2')!.click();
    await settle();
    q('stock-floor-edit')!.click();
    await settle();
    expect(q('stock-floor-remove')).not.toBeNull();

    q('stock-floor-cancel')!.click();
    await settle();
    q('stock-floor-f1')!.click();
    await settle();
    q('stock-floor-edit')!.click();
    await settle();
    // The ground floor carries a rectangle, so removing it is not offered at all rather than refused.
    expect(q('stock-floor-remove')).toBeNull();
  });

  it('offers no floor’s removal to whoever may arrange the stock but not remove its places', async () => {
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'stock.remove');
    fixture = TestBed.createComponent(StockMapPage);
    await settle();
    q('stock-floor-f2')!.click();
    await settle();
    q('stock-floor-edit')!.click();
    await settle();

    expect(q('stock-floor-cancel')).not.toBeNull();
    expect(q('stock-floor-remove')).toBeNull();
  });

  it('removes a floor at once into « Récemment supprimés », naming it, with no question: its toast offers « Annuler »', async () => {
    q('stock-floor-f2')!.click();
    await settle();
    q('stock-floor-edit')!.click();
    await settle();

    q('stock-floor-remove')!.click();
    await settle();

    expect(document.querySelector('[data-testid="confirm-message"]')).toBeNull();
    await vi.waitFor(() =>
      expect(deletes.remove).toHaveBeenCalledWith('c1', 'venue_area', [
        { id: 'f2', label: 'Étage 1' },
      ]),
    );
    expect(q('stock-floor-remove')).toBeNull();
  });

  it('adds a floor of the company’s only establishment', async () => {
    q('stock-floor-add')!.click();
    await settle();
    type('field-name', 'Mezzanine');
    type('field-level', '2');
    type('field-widthMetres', '30');
    type('field-depthMetres', '20');
    q('stock-floor-save')!.click();
    await settle();

    expect(facade.createFloor).toHaveBeenCalledWith('c1', {
      establishmentId: 'e1',
      name: 'Mezzanine',
      level: 2,
      widthMetres: '30',
      depthMetres: '20',
      imageFileId: null,
      imageMetresWide: null,
      imageOpacity: 35,
    });
  });

  it('revises a floor on the version read, and merges one saved since into the open form', async () => {
    q('stock-floor-f1')!.click();
    await settle();
    q('stock-floor-edit')!.click();
    await settle();
    facade.reviseFloor.mockImplementationOnce(async () => {
      error.set('record_changed');
      return false;
    });
    facade.loadPlanContext.mockImplementationOnce(async () =>
      floors.set([
        { ...ground, level: 3, imageFileId: 'img2', imageMetresWide: '24', version: 2 },
        upstairs,
      ]),
    );

    type('field-name', 'Quai');
    type('field-widthMetres', '24');
    type('field-depthMetres', '15');
    q('stock-floor-save')!.click();
    await settle();
    await vi.waitFor(() => expect((q('field-level') as HTMLInputElement).value).toBe('3'));

    expect((q('field-name') as HTMLInputElement).value).toBe('Quai');
    expect(q('stock-map-error')).toBeNull();
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual({
      kind: 'failure',
      key: 'live.saved_since',
      params: undefined,
    });

    q('stock-floor-save')!.click();
    await settle();
    expect(facade.reviseFloor).toHaveBeenLastCalledWith(
      'c1',
      'f1',
      // The plan image is on no form here: what the floor holds now is carried, never what it held when opened.
      expect.objectContaining({
        name: 'Quai',
        level: 3,
        imageFileId: 'img2',
        imageMetresWide: '24',
      }),
      2,
    );
  });

  it('says why a floor was refused under the field the API named', async () => {
    q('stock-floor-add')!.click();
    await settle();
    type('field-name', 'Mezzanine');
    type('field-level', '2');
    type('field-widthMetres', '30');
    type('field-depthMetres', '20');
    facade.createFloor.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([
        { field: 'widthMetres', reason: 'above_zero', params: {} },
        { field: 'imageMetresWide', reason: 'above_zero', params: {} },
      ]);
      return false;
    });
    q('stock-floor-save')!.click();
    await settle();

    expect(q('field-error-widthMetres')?.textContent).toContain(
      'Attendu : un nombre au-dessus de zéro.',
    );
    // The plan's width has no field on this form: the line above it says it rather than « invalid ».
    expect(q('stock-map-error')?.textContent).toContain('Attendu : un nombre au-dessus de zéro.');
  });

  it('says why a level was refused', async () => {
    error.set('level_taken');
    await settle();

    expect(q('stock-map-error')?.textContent).toContain('Ce niveau est déjà occupé.');
  });

  it('offers nothing to change to somebody who may only read the stock', async () => {
    auth.hasPermission.mockReturnValue(false);
    // Built again: what may be written is read once, when the screen is made.
    fixture = TestBed.createComponent(StockMapPage);
    await settle();

    expect(q('stock-map-trace')).toBeNull();
    expect(q('stock-floor-add')).toBeNull();
    expect(q('stock-map-svg')).not.toBeNull();
  });
  // ——— the plan as a drawing surface (docs/SPEC.md § 7, 2026-09-21 21:30) ———

  /** jsdom lays nothing out, so every rect is 0×0 and a pointer would read the same metre everywhere. */
  function surface(): Element {
    const svg = q('stock-map-svg') as unknown as Element;
    svg.getBoundingClientRect = () =>
      ({
        left: 0,
        top: 0,
        width: 400,
        height: 400,
        right: 400,
        bottom: 400,
        x: 0,
        y: 0,
      }) as DOMRect;

    return svg;
  }

  const at = (x: number, y: number, target: Element): PointerEvent =>
    ({
      pointerId: 1,
      button: 0,
      clientX: x,
      clientY: y,
      target,
      preventDefault: () => undefined,
    }) as unknown as PointerEvent;

  const plan = (): {
    grab: (event: PointerEvent, drawing: StockDrawingRow, handle: unknown) => void;
    drags: (event: PointerEvent) => void;
    drops: (event: PointerEvent) => void;
    handles: () => readonly { handle: { hx: number; hy: number } }[];
    mayDraw: () => boolean;
  } => fixture.componentInstance as never;

  /**
   * Dispatched at the DOM, never at the methods: the bindings are half of what a drag IS, and a test that calls
   * `grab` by hand proves the arithmetic while leaving `(pointerdown)` and `(document:pointermove)` unexercised.
   * jsdom has no PointerEvent, so a MouseEvent carries the one field the handlers read.
   */
  function fire(
    target: EventTarget,
    type: string,
    x: number,
    y: number,
    init: MouseEventInit = {},
  ): void {
    const event = new MouseEvent(type, {
      clientX: x,
      clientY: y,
      button: 0,
      bubbles: true,
      cancelable: true,
      ...init,
    });
    Object.defineProperty(event, 'pointerId', { value: 1 });
    target.dispatchEvent(event);
  }

  /**
   * A rectangle of STOCK, named rather than taken by position: the structure layer is drawn first so that a wall
   * sits under a rack, which makes `svg rect` the building rather than the stock.
   */
  const firstRect = (): Element =>
    fixture.nativeElement.querySelector('[data-testid^="stock-drawing-rect-"]') as Element;

  /** The rectangle drawn LAST, which is the one being traced: `shapes()` pushes the pending box after the saved. */
  const lastRect = (): Element =>
    [...fixture.nativeElement.querySelectorAll('[data-testid^="stock-drawing-rect-"]')].at(
      -1,
    ) as Element;

  // ——— coming nearer, and moving what is shown (docs/SPEC.md § 7, 2026-09-22) ———

  const viewBox = (): string => q('stock-map-svg')!.getAttribute('viewBox')!;
  const partOf = (box: string, at: number): number => Number(box.split(' ')[at]);
  const press = (testId: string): void => (q(testId) as HTMLButtonElement).click();

  /**
   * The plan showed the whole floor in a fixed window and offered nothing else: a 24-metre depot could be neither
   * approached to aim at a rack nor stepped back from to find one's bearings.
   */
  it('shows the whole floor until someone comes nearer, with nowhere to go back to', async () => {
    expect(q('stock-map-zoom')?.textContent?.trim()).toMatch(/^100\s%$/);
    expect((q('stock-map-zoom-out') as HTMLButtonElement).disabled).toBe(true);
    expect((q('stock-map-fit') as HTMLButtonElement).disabled).toBe(true);
  });

  it('comes nearer on the button, and the plan follows', async () => {
    const before = viewBox();
    press('stock-map-zoom-in');
    await settle();

    expect(partOf(viewBox(), 2)).toBeLessThan(partOf(before, 2));
    expect(q('stock-map-zoom')?.textContent?.trim()).toMatch(/^140\s%$/);
    expect((q('stock-map-fit') as HTMLButtonElement).disabled).toBe(false);
  });

  it('gives the whole floor back on fit, exactly as it was', async () => {
    const before = viewBox();
    press('stock-map-zoom-in');
    await settle();
    press('stock-map-fit');
    await settle();

    expect(viewBox()).toBe(before);
    expect(q('stock-map-zoom')?.textContent?.trim()).toMatch(/^100\s%$/);
  });

  /**
   * The floor follows the hand while Space is held, as in a drawing tool: a plain drag on bare floor draws the
   * selection box instead (slice 7c, § 7 2026-10-09 17:47).
   */
  it('moves the floor under the hand with Space held, once one is near enough', async () => {
    const svg = surface();
    press('stock-map-zoom-in');
    press('stock-map-zoom-in');
    await settle();
    const before = viewBox();

    document.dispatchEvent(new KeyboardEvent('keydown', { key: ' ', bubbles: true }));
    fire(svg, 'pointerdown', 200, 200);
    fire(document, 'pointermove', 260, 200);
    fire(document, 'pointerup', 260, 200);
    document.dispatchEvent(new KeyboardEvent('keyup', { key: ' ', bubbles: true }));
    await settle();

    expect(partOf(viewBox(), 0)).toBeLessThan(partOf(before, 0));
    // Coming nearer is not resizing: the window keeps its size while it travels.
    expect(partOf(viewBox(), 2)).toBe(partOf(before, 2));
  });

  it('moves the floor with the middle button too, and never on a plain drag', async () => {
    const svg = surface();
    press('stock-map-zoom-in');
    press('stock-map-zoom-in');
    await settle();
    const before = viewBox();

    fire(svg, 'pointerdown', 200, 200);
    fire(document, 'pointermove', 260, 200);
    fire(document, 'pointerup', 260, 200);
    await settle();
    expect(viewBox()).toBe(before);

    fire(svg, 'pointerdown', 200, 200, { button: 1 });
    fire(document, 'pointermove', 260, 200, { button: 1 });
    fire(document, 'pointerup', 260, 200, { button: 1 });
    await settle();
    expect(partOf(viewBox(), 0)).toBeLessThan(partOf(before, 0));
  });

  // ——— choosing several (slice 7c, § 7 2026-10-09 17:45) ———

  const second: StockDrawingRow = {
    ...drawn,
    id: 'd2',
    locationId: 'l2',
    locationCode: 'Z1',
    locationKind: 'zone',
    x: '8.000',
    // Saved more often than the rack, so each rectangle is seen to carry its own version.
    version: 4,
  };
  const chosenCodes = (): string[] =>
    [...fixture.nativeElement.querySelectorAll('.twes-map-chosen')].map((rect: Element) =>
      (rect.getAttribute('data-testid') ?? '').replace('stock-drawing-rect-', ''),
    );
  const click = (target: Element, init: MouseEventInit = {}): void => {
    target.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, ...init }));
  };

  it('adds a rectangle with Shift-click and takes it away again, with no handles on a group', async () => {
    structures.set([]);
    drawings.set([drawn, second]);
    await settle();
    click(q('stock-drawing-rect-R1') as unknown as Element);
    await settle();
    click(q('stock-drawing-rect-Z1') as unknown as Element, { shiftKey: true });
    await settle();

    expect(chosenCodes().sort()).toEqual(['R1', 'Z1']);
    // The specs load no screen texts: the panel names the group's codes, its count is the plural key's.
    expect(q('stock-map-chosen')?.textContent).toContain('R1, Z1');
    // A group has no one rectangle to resize, and no one form to write into.
    expect(
      fixture.nativeElement.querySelectorAll('[data-testid^="stock-drawing-grip-"]'),
    ).toHaveLength(0);
    expect(q('stock-drawing-form')).toBeNull();

    click(q('stock-drawing-rect-Z1') as unknown as Element, { shiftKey: true });
    await settle();
    expect(chosenCodes()).toEqual(['R1']);
    expect(q('stock-map-chosen')).toBeNull();
  });

  /** A Shift press is a choice, never the start of a move: the rectangle stays where it was. */
  it('moves nothing on a Shift press', async () => {
    structures.set([]);
    drawings.set([drawn, second]);
    await settle();
    surface();
    fire(q('stock-drawing-rect-Z1') as unknown as Element, 'pointerdown', 100, 100, {
      shiftKey: true,
    });
    fire(document, 'pointermove', 200, 100, { shiftKey: true });
    fire(document, 'pointerup', 200, 100, { shiftKey: true });
    await settle();

    expect(q('stock-drawing-form')).toBeNull();
  });

  it('chooses every rectangle a box dragged on bare floor touches', async () => {
    structures.set([]);
    drawings.set([drawn, second]);
    await settle();
    const svg = surface();
    fire(svg, 'pointerdown', 1, 1);
    fire(document, 'pointermove', 200, 200);
    await settle();
    expect(q('stock-map-selection-box')).not.toBeNull();
    fire(document, 'pointermove', 399, 399);
    fire(document, 'pointerup', 399, 399);
    await settle();

    expect(chosenCodes().sort()).toEqual(['R1', 'Z1']);
    expect(q('stock-map-selection-box')).toBeNull();
  });

  it('lets the whole choice go on a press of bare floor that does not travel, and on Échap', async () => {
    structures.set([]);
    drawings.set([drawn, second]);
    await settle();
    click(q('stock-drawing-rect-R1') as unknown as Element);
    click(q('stock-drawing-rect-Z1') as unknown as Element, { shiftKey: true });
    await settle();
    const svg = surface();
    fire(svg, 'pointerdown', 1, 1);
    fire(document, 'pointerup', 1, 1);
    await settle();
    expect(chosenCodes()).toEqual([]);

    click(q('stock-drawing-rect-R1') as unknown as Element);
    click(q('stock-drawing-rect-Z1') as unknown as Element, { shiftKey: true });
    await settle();
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    await settle();
    expect(chosenCodes()).toEqual([]);
  });

  // ——— the board is the draft: each gesture lands on the shape it was made on ———

  /** The board's own count of shapes changed and not saved, or null when it shows none. */
  const planUnsaved = (): string | null =>
    q('stock-plan-unsaved')?.getAttribute('data-count') ?? null;
  const drag = async (target: Element, dx: number, dy = 0): Promise<void> => {
    fire(target, 'pointerdown', 100, 100);
    fire(document, 'pointermove', 100 + dx, 100 + dy);
    fire(document, 'pointerup', 100 + dx, 100 + dy);
    await settle();
  };
  const wallX = (): number => Number(q('stock-structure-wall')?.getAttribute('x') ?? Number.NaN);

  it('moves the rack dragged, not the one whose form is open', async () => {
    drawings.set([drawn, second]);
    await settle();
    surface();
    q('stock-drawing-R1')!.click();
    await settle();
    press('stock-drawing-edit');
    await settle();

    await drag(q('stock-drawing-rect-Z1') as unknown as Element, 0, 60);

    expect(placedX('R1')).toBe(2.5);
    expect(Number(q('stock-drawing-rect-Z1')?.getAttribute('y'))).toBeGreaterThan(4);
    expect(planUnsaved()).toBe('1');
  });

  it('keeps a wall moved and not saved when a rack is dragged next, and counts both', async () => {
    surface();
    await drag(q('stock-structure-wall') as unknown as Element, 60);
    const movedWall = wallX();
    expect(movedWall).toBeGreaterThan(0);

    await drag(firstRect(), -40);

    expect(wallX()).toBe(movedWall);
    expect(placedX('R1')).toBeLessThan(2.5);
    expect(planUnsaved()).toBe('2');
    expect(facade.changePlan).not.toHaveBeenCalled();
  });

  /** Kept in this browser while it is arranged, so a closed tab costs nothing; gone from it once it is written. */
  it('keeps the unsaved floor in this browser, and lets it go from there once it is saved', async () => {
    surface();
    await drag(firstRect(), 40);
    const kept = parseDraft(planStorage.getItem(planDraftKey('c1', 'f1')), 'f1');
    expect(kept === null ? 0 : changeCount(kept)).toBe(1);

    savedWith({});
    await savePlanned();
    await settle();
    expect(planStorage.getItem(planDraftKey('c1', 'f1'))).toBeNull();
  });

  /** A floor arranged on an earlier visit is offered again, and laid on the board only when it is taken up. */
  it('offers a kept floor again: Reprendre lays it on the board, Abandonner lets it go', async () => {
    const rect = { x: 6, y: 4, width: 3.9, depth: 0.6, rotation: 0, height: 2.1 };
    const keep = (): void =>
      planStorage.setItem(
        planDraftKey('c1', 'f1'),
        JSON.stringify(placeDrawing(emptyDraft('f1'), 'd1', rect, drawn)),
      );
    const reopen = async (): Promise<void> => {
      fixture.destroy();
      fixture = TestBed.createComponent(StockMapPage);
      await settle();
    };
    const said = (): string[] =>
      (TestBed.inject(Feedback) as RecordedFeedback).said.map((one) => one.key);

    keep();
    await reopen();
    // Offered once the floor is read, at the end of the page's own start.
    await vi.waitFor(async () => {
      await settle();
      expect(q('stock-plan-kept')).not.toBeNull();
    });
    expect(placedX('R1')).toBe(2.5);
    expect(unsaved()).toBeNull();
    press('stock-plan-resume');
    await settle();
    expect(q('stock-plan-kept')).toBeNull();
    expect(placedX('R1')).toBe(6);
    expect(unsaved()).toBe('1');
    expect(said()).toContain('inventory.plan.draft.resumed');

    keep();
    await reopen();
    await vi.waitFor(async () => {
      await settle();
      expect(q('stock-plan-abandon')).not.toBeNull();
    });
    press('stock-plan-abandon');
    await settle();
    expect(q('stock-plan-kept')).toBeNull();
    expect(placedX('R1')).toBe(2.5);
    expect(planStorage.getItem(planDraftKey('c1', 'f1'))).toBeNull();
    expect(said()).toContain('inventory.plan.draft.abandoned');
  });

  /** A floor pulled wider by its edge joins the same draft, and travels with the floor's version read. */
  it('widens the floor by its edge into the draft, sent with the version read', async () => {
    floors.set([upstairs, { ...ground, widthMetres: '20.000', depthMetres: '10.000', version: 3 }]);
    await settle();
    surface();
    // Pressed where the grip is drawn: a grip follows the pointer's place, as a rack's handles do. The floor is wider
    // than the 400 px square is tall, so the square's width is the frame's.
    const [left, , wide] = viewBox().split(' ').map(Number) as [number, number, number];
    const gripX = ((20 - left) / wide) * 400;
    const grip = q('stock-floor-grip-1:0.5') as unknown as Element;
    fire(grip, 'pointerdown', gripX, 200);
    fire(document, 'pointermove', gripX + 80, 200);
    fire(document, 'pointerup', gripX + 80, 200);
    await settle();
    expect(unsaved()).toBe('1');

    savedWith({});
    const step = await savePlanned();
    expect(Number(step.floor?.widthMetres)).toBeGreaterThan(20);
    expect(step.floor).toEqual(expect.objectContaining({ depthMetres: '10.000', version: 3 }));
  });

  it('erases a rack and a wall into the draft with Suppr, sending nothing until Enregistrer', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    (q('stock-map-board') as HTMLElement).dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Delete', bubbles: true }),
    );
    await settle();
    (q('stock-structure-wall') as unknown as Element).dispatchEvent(
      new MouseEvent('click', { bubbles: true }),
    );
    await settle();
    (q('stock-map-board') as HTMLElement).dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Delete', bubbles: true }),
    );
    await settle();

    expect(q('stock-drawing-rect-R1')).toBeNull();
    expect(q('stock-structure-wall')).toBeNull();
    expect(planUnsaved()).toBe('2');
    expect(facade.changePlan).not.toHaveBeenCalled();
  });

  it('holds Enregistrer on a measure left empty or unreadable, the cursor in it, and saves nothing as zero', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    q('stock-drawing-edit')!.click();
    await settle();
    type('field-height', '3');
    await settle();
    type('field-height', '');
    await settle();
    press('stock-plan-save');
    await settle();

    expect(facade.changePlan).not.toHaveBeenCalled();
    expect(document.activeElement?.getAttribute('data-testid')).toBe('field-height');

    type('field-height', '2,4');
    await settle();
    press('stock-plan-save');
    await settle();
    expect((facade.changePlan.mock.calls.at(-1)![2] as PlanStep).moves).toEqual([
      expect.objectContaining({ height: '2.400' }),
    ]);
  });

  it('holds Enregistrer on a wall whose place was emptied, as on a rack', async () => {
    q('stock-structure-wall')!.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await settle();
    type('field-height', '3.5');
    type('field-x', '');
    await settle();
    press('stock-plan-save');
    await settle();

    expect(facade.changePlan).not.toHaveBeenCalled();
    expect(document.activeElement?.getAttribute('data-testid')).toBe('field-x');
  });

  it('saves every change of the floor in one step from the board’s Enregistrer', async () => {
    surface();
    await drag(q('stock-structure-wall') as unknown as Element, 60);
    await drag(firstRect(), -40);

    press('stock-plan-save');
    await settle();

    expect(facade.changePlan).toHaveBeenCalledTimes(1);
    const [, floorId, step] = facade.changePlan.mock.calls[0] as [
      string,
      string,
      {
        moves: { drawingId: string; version: number }[];
        structureMoves: { structureId: string; version: number }[];
      },
    ];
    expect(floorId).toBe('f1');
    expect(step.moves).toEqual([expect.objectContaining({ drawingId: 'd1', version: 1 })]);
    expect(step.structureMoves).toEqual([
      expect.objectContaining({ structureId: 's1', version: 1 }),
    ]);
    expect(planUnsaved()).toBeNull();
  });

  // ——— acting on a group in Aménager (slice 7c, § 7 2026-10-09 17:45) ———

  async function chooseBoth(): Promise<void> {
    structures.set([]);
    drawings.set([drawn, second]);
    await settle();
    q('stock-drawing-R1')!.click();
    click(q('stock-drawing-Z1') as unknown as Element, { shiftKey: true });
    await settle();
  }
  const placedX = (code: string): number =>
    Number(q(`stock-drawing-rect-${code}`)?.getAttribute('x') ?? Number.NaN);
  /** A rectangle as « Enregistrer » sends it: as the plan holds it, a turned group off the grid included. */
  const asSent = (rect: PlanRectangle): Record<string, unknown> => ({
    x: rect.x.toFixed(3),
    y: rect.y.toFixed(3),
    rotation: rect.rotation,
  });

  it('moves the whole group by dragging one of its rectangles, one snapped step for all, saved in one request', async () => {
    await chooseBoth();
    surface();
    const rack = q('stock-drawing-rect-R1') as unknown as Element;
    fire(rack, 'pointerdown', 100, 100);
    fire(document, 'pointermove', 160, 100);
    fire(document, 'pointerup', 160, 100);
    // The click a browser sends after the drag is not a choice: the group stays chosen.
    click(rack);
    await settle();

    const step = placedX('R1') - 2.5;
    expect(step).toBeGreaterThan(0);
    expect(Math.abs(step / 0.25 - Math.round(step / 0.25))).toBeLessThan(1e-9);
    expect(placedX('Z1') - 8).toBeCloseTo(step, 9);
    expect(chosenCodes().sort()).toEqual(['R1', 'Z1']);
    expect(q('stock-drawing-form')).toBeNull();
    expect(facade.changePlan).not.toHaveBeenCalled();

    const sent = await savePlanned();
    expect(facade.changePlan).toHaveBeenCalledTimes(1);
    expect(sent.moves).toEqual([
      expect.objectContaining({
        drawingId: 'd1',
        x: (2.5 + step).toFixed(3),
        y: '4.000',
        version: 1,
      }),
      expect.objectContaining({
        drawingId: 'd2',
        x: (8 + step).toFixed(3),
        y: '4.000',
        version: 4,
      }),
    ]);
    expect(sent.draws).toEqual([]);
    expect(sent.erasures).toEqual([]);
    expect(q('stock-plan-save')).toBeNull();

    undoOf('inventory.plan.plan_saved')();
    await settle();
    expect((facade.changePlan.mock.calls.at(-1)![2] as PlanStep).moves).toEqual([
      // Each on the version the step left it at.
      expect.objectContaining({ drawingId: 'd1', x: '2.500', width: '3.900', version: 2 }),
      expect.objectContaining({ drawingId: 'd2', x: '8.000', width: '3.900', version: 5 }),
    ]);
    expect(successToasts()).toContain('inventory.plan.undone');
  });

  it('turns the group about its centre with R and moves it with the arrows', async () => {
    await chooseBoth();
    boardKey('r');
    boardKey('ArrowRight');
    await settle();

    const saved = new Map([
      ['d1', { x: 2.5, y: 4, width: 3.9, depth: 0.6, rotation: 0, height: 2.1 }],
      ['d2', { x: 8, y: 4, width: 3.9, depth: 0.6, rotation: 0, height: 2.1 }],
    ]);
    const expected = shiftedGroup(turnedGroup(saved, 15), 0.25, 0);
    expect((await savePlanned()).moves).toEqual([
      expect.objectContaining({ drawingId: 'd1', ...asSent(expected.get('d1')!) }),
      expect.objectContaining({ drawingId: 'd2', ...asSent(expected.get('d2')!) }),
    ]);
  });

  it('turns the group from its panel too, never only from the keyboard', async () => {
    await chooseBoth();
    q('stock-map-group-turn-left')!.click();
    await settle();

    expect((await savePlanned()).moves).toEqual([
      expect.objectContaining({ drawingId: 'd1', rotation: 345 }),
      expect.objectContaining({ drawingId: 'd2', rotation: 345 }),
    ]);
  });

  it('puts a group being dragged back with Échap, then lets it go with a second', async () => {
    await chooseBoth();
    surface();
    const rack = q('stock-drawing-rect-R1') as unknown as Element;
    fire(rack, 'pointerdown', 100, 100);
    fire(document, 'pointermove', 100, 160);
    await settle();
    expect(q('stock-drawing-rect-R1')?.getAttribute('y')).not.toBe('4');

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    fire(document, 'pointerup', 100, 160);
    await settle();
    expect(q('stock-drawing-rect-R1')?.getAttribute('y')).toBe('4');
    expect(unsaved()).toBeNull();
    expect(chosenCodes().sort()).toEqual(['R1', 'Z1']);

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    await settle();
    expect(chosenCodes()).toEqual([]);
    expect(facade.changePlan).not.toHaveBeenCalled();
  });

  it('undraws the whole group with Suppr, and draws all of it back with one « Annuler »', async () => {
    await chooseBoth();
    boardKey('Delete');
    await settle();
    expect(chosenCodes()).toEqual([]);
    expect(q('stock-drawing-rect-R1')).toBeNull();
    expect(facade.changePlan).not.toHaveBeenCalled();

    expect((await savePlanned()).erasures).toEqual([
      { drawingId: 'd1', version: 1 },
      { drawingId: 'd2', version: 4 },
    ]);

    undoOf('inventory.plan.plan_saved')();
    await settle();
    expect((facade.changePlan.mock.calls.at(-1)![2] as PlanStep).draws).toEqual([
      {
        locationId: 'l1',
        x: '2.500',
        y: '4.000',
        width: '3.900',
        depth: '0.600',
        rotation: 0,
        height: '2.100',
      },
      expect.objectContaining({ locationId: 'l2', x: '8.000' }),
    ]);
    expect(successToasts()).toContain('inventory.plan.undone');
  });

  it('undraws the group from its panel too, never only from the keyboard', async () => {
    await chooseBoth();
    // Named for what it takes, the whole group, not a rectangle.
    expect(q('stock-map-group-erase')!.textContent).toContain('inventory.plan.erase_group');
    q('stock-map-group-erase')!.click();
    await settle();

    expect((await savePlanned()).erasures).toEqual([
      { drawingId: 'd1', version: 1 },
      { drawingId: 'd2', version: 4 },
    ]);
  });

  it('lets go only the rectangle of a group saved since, and keeps the group chosen and the rest moved', async () => {
    await chooseBoth();
    boardKey('ArrowDown');
    await settle();
    facade.changePlan.mockImplementationOnce(async () => {
      error.set('record_changed');
      return null;
    });
    facade.reloadDrawings.mockImplementationOnce(async () =>
      drawings.set(drawings().map((one) => (one.id === 'd2' ? { ...one, version: 5 } : one))),
    );
    await savePlanned();
    await vi.waitFor(() => expect(facade.reloadDrawings).toHaveBeenCalledWith('c1'));
    await settle();

    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual(
      expect.objectContaining({
        kind: 'failure',
        key: 'inventory.plan.plan_changed',
        params: { floor: 'Rez-de-chaussée', count: 1 },
      }),
    );
    expect(chosenCodes().sort()).toEqual(['R1', 'Z1']);
    expect(q('stock-map-error')).toBeNull();
    expect(q('stock-drawing-rect-Z1')?.getAttribute('y')).toBe('4');
    expect(q('stock-drawing-rect-R1')?.getAttribute('y')).toBe('4.25');
    expect((await savePlanned()).moves).toEqual([
      expect.objectContaining({ drawingId: 'd1', y: '4.250' }),
    ]);
  });

  it('acts on a group only in Aménager: Consulter chooses, and nothing moves', async () => {
    await consult();
    await chooseBoth();
    boardKey('Delete');
    await settle();

    expect(q('stock-map-group-erase')).toBeNull();
    expect(q('stock-map-group-turn-right')).toBeNull();
    expect(planUnsaved() ?? '0').toBe('0');
    expect(facade.changePlan).not.toHaveBeenCalled();
  });

  /** The choice is the same in Consulter, where row 248's action bar will act on it. */
  it('chooses several in Consulter too, and a press on a rectangle never moves the view there', async () => {
    await TestBed.inject(Router).navigateByUrl('/');
    structures.set([]);
    drawings.set([drawn, second]);
    await settle();
    press('stock-map-zoom-in');
    await settle();
    const before = viewBox();
    surface();
    const rack = q('stock-drawing-rect-R1') as unknown as Element;
    fire(rack, 'pointerdown', 100, 100);
    fire(document, 'pointermove', 200, 100);
    fire(document, 'pointerup', 200, 100);
    click(rack);
    click(q('stock-drawing-rect-Z1') as unknown as Element, { shiftKey: true });
    await settle();

    expect(viewBox()).toBe(before);
    expect(chosenCodes().sort()).toEqual(['R1', 'Z1']);
  });

  /** Showing the whole floor leaves nowhere to move it to, so the same press must do nothing at all. */
  it('leaves the floor alone while the whole of it is shown', async () => {
    const svg = surface();
    const before = viewBox();

    fire(svg, 'pointerdown', 200, 200);
    fire(document, 'pointermove', 300, 200);
    fire(document, 'pointerup', 300, 200);
    await settle();

    expect(viewBox()).toBe(before);
  });

  it('moves a rectangle through the DOM bindings, not only through its methods', async () => {
    // Pointer arithmetic over the racks' own frame: the wall would widen it (walls count since findings E/H).
    structures.set([]);
    await settle();
    surface();
    fire(firstRect(), 'pointerdown', 100, 100);
    fire(document, 'pointermove', 200, 100);
    fire(document, 'pointerup', 200, 100);
    await settle();

    expect(firstRect().getAttribute('x')).toBe('6');
    expect(unsaved()).toBe('1');
  });

  it('moves a rectangle onto the grid and into the plan, sending nothing', async () => {
    // Pointer arithmetic over the racks' own frame: the wall would widen it (walls count since findings E/H).
    structures.set([]);
    await settle();
    const svg = surface();
    plan().grab(at(100, 100, svg), drawn, null);
    plan().drags(at(200, 100, svg));
    await settle();

    // 100 px right, on a frame of 13,9 m drawn across 400 px, is 3,47 m: 2,50 + 3,47 lands on 6,00.
    expect(firstRect().getAttribute('x')).toBe('6');
    expect(firstRect().getAttribute('y')).toBe('4');
    // A move carries the size through untouched, and nothing has been sent.
    expect(firstRect().getAttribute('width')).toBe('3.9');
    expect(facade.changePlan).not.toHaveBeenCalled();
  });

  /** The plan must follow the form, or a dragged rectangle stays where the API last put it. */
  it('draws the rectangle where it is being dragged, not where it was saved', async () => {
    // Pointer arithmetic over the racks' own frame: the wall would widen it (walls count since findings E/H).
    structures.set([]);
    await settle();
    const svg = surface();
    plan().grab(at(100, 100, svg), drawn, null);
    plan().drags(at(200, 100, svg));
    await settle();

    expect(
      fixture.nativeElement
        .querySelector('[data-testid^="stock-drawing-rect-"]')
        ?.getAttribute('x'),
    ).toBe('6');
  });

  it('is a look, not a drag, until the pointer has really travelled', async () => {
    const svg = surface();
    plan().grab(at(100, 100, svg), drawn, null);
    plan().drags(at(102, 100, svg));
    await settle();

    // No editor opened and nothing changed: pressing a rack to read it must not cost an unsaved change.
    expect(drawingGroup()).toBeNull();
    expect(unsaved()).toBeNull();
  });

  it('pulls one handle and holds the opposite corner, changing the size and not the place', async () => {
    // Pointer arithmetic over the racks' own frame: the wall would widen it (walls count since findings E/H).
    structures.set([]);
    await settle();
    const svg = surface();
    plan().grab(at(100, 100, svg), drawn, { hx: 1, hy: 1 });
    plan().drags(at(200, 100, svg));
    await settle();

    expect(firstRect().getAttribute('x')).toBe('2.5');
    expect(firstRect().getAttribute('width')).toBe('2');
  });

  it('counts what a drag left unsaved, because nothing else on the plan says so', async () => {
    const svg = surface();
    plan().grab(at(100, 100, svg), drawn, null);
    plan().drags(at(200, 100, svg));
    await settle();

    expect(unsaved()).toBe('1');
  });

  it('gives the rectangle back exactly what it had when Échap is pressed', async () => {
    const svg = surface();
    plan().grab(at(100, 100, svg), drawn, null);
    plan().drags(at(200, 100, svg));
    await settle();
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    await settle();

    expect(firstRect().getAttribute('x')).toBe('2.5');
    expect(unsaved()).toBeNull();
  });

  /**
   * A handle is a target to take hold of, not only a dot to see: 24 px across under a mouse, 44 px under a finger
   * (WCAG 2.5.8 and 2.5.5), measured on the screen whatever the floor's size or the zoom.
   */
  it('gives each handle a grip 24 px across under a mouse and 44 px under a finger', async () => {
    // The board measured at 1000 × 600 px, as a window would lay it out: jsdom lays nothing out.
    const watching = new Set<ResizeObserverCallback>();
    vi.stubGlobal(
      'ResizeObserver',
      class {
        constructor(private readonly told: ResizeObserverCallback) {}
        observe(): void {
          watching.add(this.told);
          this.told(
            [{ contentRect: { width: 1000, height: 600 } } as ResizeObserverEntry],
            this as unknown as ResizeObserver,
          );
        }
        disconnect(): void {
          watching.delete(this.told);
        }
      },
    );
    try {
      const across = async (finger: boolean): Promise<number[]> => {
        coarse.set(finger);
        fixture = TestBed.createComponent(StockMapPage);
        await settle();
        (fixture.componentInstance as unknown as { select: (one: StockDrawingRow) => void }).select(
          drawn,
        );
        await settle();
        const [, , width, height] = (surface().getAttribute('viewBox') ?? '')
          .split(' ')
          .map(Number);
        const perMetre = Math.min(1000 / width!, 600 / height!);
        const grips = [
          ...fixture.nativeElement.querySelectorAll('[data-testid^="stock-drawing-grip-"]'),
        ] as Element[];
        expect(grips.length).toBeGreaterThan(0);

        return grips.map((grip) => Math.round(2 * Number(grip.getAttribute('r')) * perMetre));
      };

      expect(new Set(await across(false))).toEqual(new Set([24]));
      expect(new Set(await across(true))).toEqual(new Set([44]));
    } finally {
      vi.unstubAllGlobals();
    }
  });

  /** Decision 8: the phone READS the map. A handle smaller than a fingertip is worse than no handle. */
  it('offers no handle and no drag on a phone', async () => {
    windowClass.set('compact');
    fixture = TestBed.createComponent(StockMapPage);
    await settle();
    const svg = surface();
    plan().grab(at(100, 100, svg), drawn, null);
    plan().drags(at(200, 100, svg));
    await settle();

    expect(plan().mayDraw()).toBe(false);
    expect(plan().handles()).toEqual([]);
    expect(drawingGroup()).toBeNull();
  });

  /**
   * The e2e's own sequence, which CI red on: a rectangle saved through the FORM, then dragged. Saving used to thaw
   * the frame while leaving the rectangle chosen, so the plan changed size under a pointer that was already on it.
   */
  it('drags a rectangle that was just saved through the form', async () => {
    const svg = surface();
    (fixture.componentInstance as never as { draw: (t: StockDrawingRow) => void }).draw(drawn);
    await settle();
    drawingGroup().get('x')!.setValue('5.000');
    await settle();
    drawings.set([{ ...drawn, x: '5.000' }]);
    const saved = { ...drawn, x: '5.000' };

    plan().grab(at(100, 100, svg), saved, null);
    plan().drags(at(200, 100, svg));
    await settle();

    expect(drawingGroup().get('x')!.value).not.toBe('5.000');
  });
  /**
   * A click that is swallowed because something else is in flight is the worst kind of dead control: the button is
   * there, it depresses, and nothing happens — no toast, no error, no change. `erase` and `removeFloor` both guard
   * on `busy()` and said nothing about it, which a reload in the e2e turned into a real swallowed click. Erasing is a
   * change to the plan, so a load under way never swallows it; only « Enregistrer » waits for it.
   */
  it('erases into the plan while the plan is loading, and saves once it has loaded', async () => {
    q('stock-drawing-R1')?.click();
    await settle();
    busy.set(true);
    await settle();

    q('stock-drawing-erase')!.click();
    await settle();
    expect(firstRect()).toBeNull();
    expect((q('stock-plan-save') as HTMLButtonElement).disabled).toBe(true);

    busy.set(false);
    await settle();
    expect((q('stock-plan-save') as HTMLButtonElement).disabled).toBe(false);
  });

  // ——— tracing a box on bare floor (decision 1 of the approved canvas) ———

  /**
   * The tool has to be armed first. A sheet that traced a rectangle on any press would turn a finger scrolling past
   * the plan into a new rack, and would have to hold `touch-action: none` over a full-width block to do it.
   */
  it('traces a box on bare floor once the tool is armed, and opens it as a new rectangle', async () => {
    // Pointer arithmetic over the racks' own frame: the wall would widen it (walls count since findings E/H).
    structures.set([]);
    await settle();
    surface();
    q('stock-map-trace')?.click();
    await settle();

    fire(surface(), 'pointerdown', 100, 100);
    fire(document, 'pointermove', 200, 150);
    fire(document, 'pointerup', 200, 150);
    await settle();

    // The two corners read 0,97 × 0,82 m and 4,45 × 2,56 m on this frame, each taken to the quarter.
    expect(drawingGroup().get('x')!.value).toBe('1.000');
    expect(drawingGroup().get('y')!.value).toBe('0.750');
    expect(drawingGroup().get('width')!.value).toBe('3.500');
    expect(drawingGroup().get('depth')!.value).toBe('1.750');
    // It is a rectangle waiting for its location, and nothing has been sent.
    expect(q('stock-drawing-form')).not.toBeNull();
    expect(facade.changePlan).not.toHaveBeenCalled();
  });

  /** A trace decides an emprise, never an angle or a height: those are measurements, and decision 3 types them. */
  it('leaves the new rectangle’s height and angle at what the form offers', async () => {
    surface();
    q('stock-map-trace')?.click();
    await settle();
    fire(surface(), 'pointerdown', 100, 100);
    fire(document, 'pointermove', 200, 150);
    await settle();

    expect(drawingGroup().get('height')!.value).toBe('2.000');
    expect(drawingGroup().get('rotation')!.value).toBe(0);
  });

  it('draws nothing on a press that never armed the tool', async () => {
    fire(surface(), 'pointerdown', 100, 100);
    fire(document, 'pointermove', 200, 150);
    fire(document, 'pointerup', 200, 150);
    await settle();

    expect(drawingGroup()).toBeNull();
  });

  /** One box per arming: the sheet goes back to being something a finger can scroll past. */
  it('disarms itself once a box has been traced', async () => {
    surface();
    q('stock-map-trace')?.click();
    await settle();
    fire(surface(), 'pointerdown', 100, 100);
    fire(document, 'pointermove', 200, 150);
    fire(document, 'pointerup', 200, 150);
    await settle();

    // The traced box's form now stands where the tools were (finding B), so the sheet says it first, then the tool
    // once it comes back.
    expect(surface().classList.contains('cursor-crosshair')).toBe(false);
    q('stock-drawing-cancel')?.click();
    await settle();
    expect(q('stock-map-trace')?.getAttribute('aria-pressed')).toBe('false');
  });

  /** A press that landed on a rectangle belongs to that rectangle, and it bubbles to the sheet on its way up. */
  it('moves a rectangle rather than tracing over it when the tool is armed', async () => {
    // Pointer arithmetic over the racks' own frame: the wall would widen it (walls count since findings E/H).
    structures.set([]);
    await settle();
    surface();
    q('stock-map-trace')?.click();
    await settle();
    fire(firstRect(), 'pointerdown', 100, 100);
    fire(document, 'pointermove', 200, 100);
    await settle();

    expect(firstRect().getAttribute('x')).toBe('6');
    expect(firstRect().getAttribute('width')).toBe('3.9');
    expect(
      fixture.nativeElement.querySelectorAll('[data-testid^="stock-drawing-rect-"]').length,
    ).toBe(1);
  });

  /**
   * A box just traced has no id yet, so it is not among what the API answered. The gesture that moves it must still
   * keep what the form held, or Échap gives it nothing back — and after a trace that is the common path, not a
   * corner: the rectangle a person adjusts first is the one they have only just drawn.
   */
  it('gives a just-traced rectangle back what it had when Échap is pressed', async () => {
    surface();
    q('stock-map-trace')?.click();
    await settle();
    fire(surface(), 'pointerdown', 100, 100);
    fire(document, 'pointermove', 200, 150);
    fire(document, 'pointerup', 200, 150);
    await settle();
    const traced = drawingGroup().get('x')!.value;

    // Now move the box that was traced, and take it back.
    fire(lastRect(), 'pointerdown', 150, 120);
    fire(document, 'pointermove', 250, 120);
    await settle();
    expect(drawingGroup().get('x')!.value).not.toBe(traced);

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    await settle();
    expect(drawingGroup().get('x')!.value).toBe(traced);
  });

  // ——— the palette of ready-made shapes ———

  /**
   * Nobody types 3,90 × 0,60 forty times. Each shape is a BUTTON, which is what makes the palette reachable without
   * a pointer: activating it poses the rectangle at the centre of the plan, selected, with its form open.
   */
  it('poses a shape of the palette at the centre of the floor, at this company’s size', async () => {
    // Pointer arithmetic over the racks' own frame: the wall would widen it (walls count since findings E/H).
    structures.set([]);
    await settle();
    q('stock-shape-rack')?.click();
    await settle();

    expect(drawingGroup().get('width')!.value).toBe('2.400');
    expect(drawingGroup().get('depth')!.value).toBe('0.600');
    // The frame is 13,9 × 10,6 m from -2,5, -1, so its middle is 4,45 by 4,30 and a 2,40 × 0,60 box is placed on
    // the quarter-metre around it.
    expect(drawingGroup().get('x')!.value).toBe('3.250');
    expect(drawingGroup().get('y')!.value).toBe('4.000');
    expect(facade.changePlan).not.toHaveBeenCalled();
  });

  /** A size is the COMPANY's, never the code's: the palette shows what it will pose, in metres. */
  it('shows each shape at the size it will be posed at', async () => {
    // As a French screen writes a decimal: « 2,4 × 0,6 m ».
    expect(q('stock-shape-rack')?.textContent).toContain('2,4 × 0,6 m');
    expect(q('stock-shape-zone')?.textContent).toContain('6');
    // The four of the canvas, minus what this company has no size for: nothing is invented here. The dock is the
    // one this fixture leaves out — the aisle joined it when the repeat panel began reading its width.
    expect(q('stock-shape-dock')).toBeNull();
  });

  /** A shape posed is a rectangle being drawn, so the plan shows it before anything is saved. */
  it('draws the posed shape on the plan straight away', async () => {
    q('stock-shape-zone')?.click();
    await settle();

    const drawn = [
      ...fixture.nativeElement.querySelectorAll('[data-testid^="stock-drawing-rect-"]'),
    ].at(-1) as Element;
    expect(drawn.getAttribute('width')).toBe('6');
    expect(drawn.getAttribute('height')).toBe('4');
  });

  /** Decision 8: the phone reads the map. A palette that poses rectangles is not a reading tool. */
  it('offers no palette on a phone', async () => {
    windowClass.set('compact');
    fixture = TestBed.createComponent(StockMapPage);
    await settle();

    expect(q('stock-shape-rack')).toBeNull();
  });

  /** Decision 8 again: the phone reads the map, so there is nothing to arm. */
  it('offers no tracing tool on a phone', async () => {
    windowClass.set('compact');
    fixture = TestBed.createComponent(StockMapPage);
    await settle();

    expect(q('stock-map-trace')).toBeNull();
  });

  /**
   * Repeating a rack down an aisle. The panel opens with what a person would have typed anyway — the next code and
   * this company's own aisle width — so the common repeat needs no typing at all.
   */
  async function openRepeat(): Promise<void> {
    fixture = TestBed.createComponent(StockMapPage);
    await settle();
    (q('stock-drawing-R1') as HTMLElement).click();
    await settle();
    (q('stock-drawing-repeat') as HTMLElement).click();
    await settle();
  }

  it('opens the repeat panel on the next code and the company’s own aisle width', async () => {
    await openRepeat();

    expect((q('stock-repeat-code') as HTMLInputElement).value).toBe('R2');
    // As a decimal is read and typed on every other field.
    expect((q('stock-repeat-spacing') as HTMLInputElement).value).toBe('1,2');
    expect((q('stock-repeat-count') as HTMLInputElement).value).toBe('1');
  });

  it('leaves in the count exactly what is typed, emptied or no number', async () => {
    await openRepeat();
    const shown = (): string => (q('stock-repeat-count') as HTMLInputElement).value;

    type('stock-repeat-count', '');
    await settle();
    expect(shown()).toBe('');

    type('stock-repeat-count', '1,');
    await settle();
    expect(shown()).toBe('1,');
  });

  /** What will be created is said BEFORE it is created, codes and all: these are stock locations, not only shapes. */
  it('lists the codes it will create before creating them', async () => {
    await openRepeat();
    type('stock-repeat-count', '3');
    await settle();

    expect(q('stock-repeat-codes')?.textContent?.trim()).toBe('R2, R3, R4');
    expect(facade.repeatDrawing).not.toHaveBeenCalled();
  });

  /** The preview is drawn dotted, one rectangle per copy, from the same arithmetic the API will run. */
  it('draws one dotted rectangle per copy, where each will land', async () => {
    await openRepeat();
    type('stock-repeat-count', '2');
    await settle();

    expect(q('stock-repeat-preview-0')?.getAttribute('y')).toBe('5.8');
    expect(q('stock-repeat-preview-1')?.getAttribute('y')).toBe('7.6');
    expect(q('stock-repeat-preview-2')).toBeNull();
  });

  /**
   * "Une copie qui sortirait du sol est refusée AVANT, pas après" (the approved canvas): the button is disabled and
   * the reason is on the screen, rather than a refusal arriving from the API once the person has pressed it.
   */
  it('refuses a copy that would leave the floor before anything is sent', async () => {
    await openRepeat();
    (q('stock-repeat-way-up') as HTMLElement).click();
    type('stock-repeat-count', '4');
    await settle();

    expect((q('stock-repeat-save') as HTMLButtonElement).disabled).toBe(true);
    expect(q('stock-repeat-summary')?.textContent).toContain('repeat_off_floor');

    (q('stock-repeat-save') as HTMLElement).click();
    await settle();
    expect(facade.repeatDrawing).not.toHaveBeenCalled();
  });

  /**
   * A spacing that is not a measurement must DISABLE the repeat, never quietly become zero. A lenient `Number()`
   * would have read `1,2,3` as nothing, shown a preview of racks back to back, and sent `"0"` — a plan the person
   * never asked for, accepted by an API that has no way to know it was a typo.
   */
  it('refuses a spacing that is not a measurement rather than reading it as zero', async () => {
    await openRepeat();
    type('stock-repeat-spacing', '1,2,3');
    await settle();

    expect((q('stock-repeat-save') as HTMLButtonElement).disabled).toBe(true);
    expect(q('stock-repeat-preview-0')).toBeNull();

    // And a real measurement, comma or point, is taken.
    type('stock-repeat-spacing', '0,6');
    await settle();
    expect((q('stock-repeat-save') as HTMLButtonElement).disabled).toBe(false);
  });

  /** The API caps a repeat at fifty; the panel says so here rather than letting the person press and get a 422. */
  it('refuses a count past the cap before it is sent', async () => {
    await openRepeat();
    type('stock-repeat-count', '51');
    await settle();

    expect((q('stock-repeat-save') as HTMLButtonElement).disabled).toBe(true);

    type('stock-repeat-count', '50');
    await settle();
    expect((q('stock-repeat-save') as HTMLButtonElement).disabled).toBe(false);
  });

  /** The button's words follow its count, so it is handed the copies that can be made: none while the box is empty. */
  it('says on its button how many copies it will make, and none while the count is not one', async () => {
    await openRepeat();
    const said = (): string => q('stock-repeat-save')?.textContent?.trim() ?? '';
    expect(said()).toBe('Créer 1');

    type('stock-repeat-count', '3');
    await settle();
    expect(said()).toBe('Créer 3');

    type('stock-repeat-count', '');
    await settle();
    expect(said()).toBe('Créer 0');
  });

  /** A code with no number to count on from is the other way a repeat cannot be made, and is refused the same way. */
  it('refuses a first code with no number in it', async () => {
    await openRepeat();
    type('stock-repeat-code', 'RAYONNAGE');
    await settle();

    expect((q('stock-repeat-save') as HTMLButtonElement).disabled).toBe(true);
  });

  it('sends the repeat as it was set, and says so once it is made', async () => {
    await openRepeat();
    type('stock-repeat-count', '3');
    type('stock-repeat-spacing', '0,6');
    (q('stock-repeat-way-right') as HTMLElement).click();
    await settle();
    (q('stock-repeat-save') as HTMLElement).click();
    await settle();

    // The comma a French keyboard types reaches the API as the point it expects.
    expect(facade.repeatDrawing).toHaveBeenCalledWith('c1', 'f1', 'd1', {
      count: 3,
      spacing: '0.6',
      way: 'right',
      firstCode: 'R2',
    });
    // The toast counts the copies: one shape repeated once is not several.
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual(
      expect.objectContaining({
        kind: 'success',
        key: 'inventory.plan.repeated',
        params: { count: 3 },
      }),
    );
    expect(q('stock-repeat-panel')).toBeNull();
  });

  /** Decision 8 once more: a phone reads the map, so there is nothing on it to repeat. */
  it('offers no repeat on a phone', async () => {
    windowClass.set('compact');
    fixture = TestBed.createComponent(StockMapPage);
    await settle();
    (q('stock-drawing-R1') as HTMLElement).click();
    await settle();

    expect(q('stock-drawing-repeat')).toBeNull();
  });
  /**
   * The building is drawn and is none of the stock: it carries no location code, so it appears in no list, and it
   * sits UNDER the rectangles, which is what makes a rack against a wall readable.
   */
  it('draws the building beneath the stock and lists none of it', () => {
    const piece = fixture.nativeElement.querySelector(
      '[data-testid="stock-structure-wall"]',
    ) as SVGRectElement;
    expect(piece.getAttribute('x')).toBe('0');
    expect(piece.getAttribute('y')).toBe('0');
    expect(piece.getAttribute('width')).toBe('6.9');
    expect(piece.getAttribute('height')).toBe('0.2');

    // Document order, which is what the eye and the pointer both follow: structure first, stock after.
    const drawn = fixture.nativeElement.querySelector(
      '[data-testid^="stock-drawing-rect-"]',
    ) as SVGRectElement;
    expect(piece.compareDocumentPosition(drawn) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();

    // And it is on no list of what is drawn: a wall is not a place, so it has no code to show.
    expect(q('stock-drawing-s1')).toBeNull();
    expect(q('stock-map-layers')).not.toBeNull();
    expect(q('stock-layer-count-structure')?.textContent?.trim()).toBe('1');
  });

  /**
   * A store arrives having numbered its own building, so the name it already uses is written on the plan — and
   * only where there is one: an empty label would put a blank box on every partition, which is most of them.
   */
  it('writes on a piece the name the store already uses, and writes nothing on the unnamed', async () => {
    expect(q('stock-structure-name-s1')?.textContent?.trim()).toBe('Mur nord');

    structures.set([{ ...wall, name: '' }]);
    await settle();

    expect(q('stock-structure-name-s1')).toBeNull();
    // The piece itself is still drawn: it is the label that is absent, not the wall.
    expect(q('stock-structure-wall')).not.toBeNull();
  });

  /**
   * A store arrives with its building already numbered, or already named, or changing from one to the other. The
   * plan writes what its reader asked for, and remembers the answer (docs/SPEC.md § 7, 2026-09-22).
   */
  it('writes on the plan what the reader chose, and keeps that choice', async () => {
    const drawn = (): string | undefined =>
      (
        fixture.nativeElement.querySelector(
          '[data-testid="stock-drawing-label-d1"]',
        ) as SVGTextElement | null
      )?.textContent?.trim();

    // Codes to begin with: a plan nobody has an opinion about reads the way it always did.
    expect(drawn()).toBe('R1');
    expect(q('stock-map-label-code')?.getAttribute('aria-pressed')).toBe('true');

    (q('stock-map-label-both') as HTMLElement).click();
    await settle();
    expect(drawn()).toBe('R1 · Rayonnage 1');
    expect(q('stock-map-label-both')?.getAttribute('aria-pressed')).toBe('true');

    (q('stock-map-label-name') as HTMLElement).click();
    await settle();
    expect(drawn()).toBe('Rayonnage 1');

    // The choice is a preference, not a moment: it is written down and read back.
    expect(TestBed.inject(SettingsFacade).value(PRESENTATION.planLabels)()).toBe('name');
  });

  /**
   * A piece of the building has no code and never will, so it keeps its name whatever the reader asked for —
   * choosing "codes" must not empty the building off the plan.
   */
  it('keeps a piece of the building named under every choice', async () => {
    expect(q('stock-structure-name-s1')?.textContent?.trim()).toBe('Mur nord');

    (q('stock-map-label-code') as HTMLElement).click();
    await settle();

    expect(q('stock-structure-name-s1')?.textContent?.trim()).toBe('Mur nord');
  });

  /** The tool poses at THIS company's measurements — 0,80 × 0,15 × 2,00 for a door — not at a constant. */
  it('poses a piece at the size this company builds at, and saves it as a piece of structure', async () => {
    (q('stock-structure-tool-door') as HTMLElement).click();
    await settle();

    expect((q('field-width') as HTMLInputElement).value).toBe('0,800');
    expect((q('field-depth') as HTMLInputElement).value).toBe('0,150');
    expect((q('field-height') as HTMLInputElement).value).toBe('2,000');

    const step = await savePlanned();
    expect(step.structureBuilds).toEqual([
      expect.objectContaining({ kind: 'door', width: '0.800', depth: '0.150', height: '2.000' }),
    ]);
    expect(successToasts()).toContain('inventory.plan.plan_saved');
    expect(q('field-width')).toBeNull();
  });

  it('takes back a piece of the building just posed, moved or undrawn when « Annuler » is pressed', async () => {
    (q('stock-structure-tool-door') as HTMLElement).click();
    await settle();
    savedWith({ structureBuilds: ['s9'] }, drawings(), [
      wall,
      { ...wall, id: 's9', kind: 'door', name: 'Porte' },
    ]);
    await savePlanned();
    undoOf('inventory.plan.plan_saved')();
    await settle();
    expect((facade.changePlan.mock.calls.at(-1)![2] as PlanStep).structureErasures).toEqual([
      { structureId: 's9', version: 1 },
    ]);

    q('stock-structure-wall')!.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await settle();
    // A wall is a piece of the building, never called a rectangle.
    expect(q('stock-structure-erase')!.textContent).toContain('inventory.plan.erase_piece');
    (q('stock-structure-erase') as HTMLElement).click();
    await settle();
    expect((await savePlanned()).structureErasures).toEqual([{ structureId: 's1', version: 1 }]);
    undoOf('inventory.plan.plan_saved')();
    await settle();
    expect((facade.changePlan.mock.calls.at(-1)![2] as PlanStep).structureBuilds).toEqual([
      expect.objectContaining({
        kind: 'wall',
        name: 'Mur nord',
        x: '0.000',
        width: '6.900',
        depth: '0.200',
      }),
    ]);
    expect(successToasts()).toContain('inventory.plan.undone');
  });

  /**
   * The walkthrough's finding A (docs/SPEC.md § 7, 2026-09-22): a posed piece is drawn by the saved pieces' template,
   * and pressing it used to open the zeroed placeholder as if it were a saved row — the form fell to 0, the piece
   * vanished and an erase button appeared for something that did not exist.
   */
  it('keeps a posed piece when it is pressed, instead of opening its placeholder as a saved one', async () => {
    (q('stock-structure-tool-door') as HTMLElement).click();
    await settle();
    const posed = q('stock-structure-door') as unknown as SVGRectElement;
    expect(posed).not.toBeNull();

    posed.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, button: 0 }));
    posed.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await settle();

    expect((q('field-width') as HTMLInputElement).value).toBe('0,800');
    expect(q('stock-structure-door')).not.toBeNull();

    // Taken off again from its own form, before anything was sent.
    (q('stock-structure-erase') as HTMLElement).click();
    await settle();
    expect(q('stock-structure-door')).toBeNull();
    expect(unsaved()).toBeNull();
    expect(facade.changePlan).not.toHaveBeenCalled();
  });

  /**
   * Finding B: the form holding Enregistrer opened UNDER the board, off-screen at 900 px, and nothing on the board
   * said a save was owed. It opens in the panel level with the board, which the board's own line points to, and the
   * tools stay where they are so the next shape is one press away.
   */
  it('opens the form in the panel beside the board, which says a save is owed', async () => {
    (q('stock-structure-tool-door') as HTMLElement).click();
    await settle();

    const inspector = q('stock-map-inspector') as HTMLElement;
    expect(inspector).not.toBeNull();
    expect(inspector.querySelector('[data-testid="stock-structure-form"]')).not.toBeNull();
    expect(q('stock-structure-tool-door')).not.toBeNull();
    expect(unsaved()).toBe('1');

    (q('stock-structure-close') as HTMLElement).click();
    await settle();

    // Closing the form puts nothing away: the door stays on the board, owed to « Enregistrer ».
    expect(q('stock-map-inspector')).toBeNull();
    expect(q('stock-structure-door')).not.toBeNull();
    expect(unsaved()).toBe('1');
  });

  /**
   * Findings E and H (§ 7, 2026-09-22): the board framed whatever was saved, so every save moved everything on it,
   * and an empty floor was a sheet with no edge. A measured floor is framed by its own size and outlined.
   */
  it('frames a measured floor by its own size, draws its edge, and does not move when a rack is saved', async () => {
    floors.set([upstairs, { ...ground, widthMetres: '30.000', depthMetres: '20.000' }]);
    drawings.set([]);
    structures.set([]);
    await settle();

    const outline = q('stock-floor-outline') as unknown as SVGRectElement;
    expect([outline.getAttribute('width'), outline.getAttribute('height')]).toEqual(['30', '20']);
    expect(q('stock-floor-size')?.textContent).toContain('30 × 20 m');
    const before = q('stock-map-svg')!.getAttribute('viewBox');
    expect(before).toBe('-1 -1 32 22');

    drawings.set([drawn]);
    await settle();

    expect(q('stock-map-svg')!.getAttribute('viewBox')).toBe(before);
  });

  it('still shows what was drawn beyond a floor’s edge', async () => {
    floors.set([upstairs, { ...ground, widthMetres: '10.000', depthMetres: '10.000' }]);
    structures.set([{ ...wall, x: '40.000' }]);
    await settle();

    const [x, , width] = q('stock-map-svg')!.getAttribute('viewBox')!.split(' ').map(Number);
    expect(x! + width!).toBeGreaterThan(46.9);
  });

  it('frames a floor never measured by everything on it, the building included', async () => {
    drawings.set([]);
    structures.set([{ ...wall, x: '40.000' }]);
    await settle();

    expect(q('stock-floor-outline')).toBeNull();
    const [x, , width] = q('stock-map-svg')!.getAttribute('viewBox')!.split(' ').map(Number);
    expect(x!).toBeLessThanOrEqual(40);
    expect(x! + width!).toBeGreaterThan(46.9);
  });

  /** Finding G (§ 7, 2026-09-22): a wall kept its handles while a rack was worked on, two selections at once. */
  it('holds one selection across both layers', async () => {
    const stockHandles = () =>
      fixture.nativeElement.querySelectorAll('[data-testid^="stock-drawing-grip-"]').length;
    const structureHandles = () =>
      fixture.nativeElement.querySelectorAll('[data-testid^="stock-structure-handle-"]').length;

    (q('stock-structure-wall') as unknown as SVGRectElement).dispatchEvent(
      new MouseEvent('click', { bubbles: true }),
    );
    await settle();
    // A 0,20 m wall keeps its two ends: its corners would sit over them.
    expect(structureHandles()).toBe(2);

    firstRect().dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await settle();
    expect(structureHandles()).toBe(0);
    expect(q('stock-structure-form')).toBeNull();
    // How many depends on the rack's size on screen (handlesThatFit); that it has its own is the point here.
    expect(stockHandles()).toBeGreaterThan(0);

    (q('stock-structure-wall') as unknown as SVGRectElement).dispatchEvent(
      new MouseEvent('click', { bubbles: true }),
    );
    await settle();
    expect(stockHandles()).toBe(0);
  });

  it('closes the building’s form when a rectangle of stock is started', async () => {
    (q('stock-structure-tool-door') as HTMLElement).click();
    await settle();
    (q('stock-structure-close') as HTMLElement).click();
    await settle();
    (q('stock-structure-wall') as unknown as SVGRectElement).dispatchEvent(
      new MouseEvent('click', { bubbles: true }),
    );
    await settle();
    expect(q('stock-structure-form')).not.toBeNull();

    // The tools are hidden while a form is open, so the rectangle is opened from the list's own path.
    q('stock-drawing-R1')!.click();
    await settle();
    expect(q('stock-structure-form')).toBeNull();
    q('stock-drawing-edit')!.click();
    await settle();

    expect(q('stock-structure-form')).toBeNull();
    expect(q('stock-drawing-form')).not.toBeNull();
  });

  /** Finding F: tracing dragged across the page and selected its text. */
  it('keeps a gesture on the board from selecting the page’s text', () => {
    expect(q('stock-map-svg')?.classList.contains('select-none')).toBe(true);
  });

  it('opens a rectangle of stock in the same place, and says so on the board', async () => {
    (q('stock-map-trace') as HTMLElement).click();
    await settle();
    (q('stock-map-trace-type') as HTMLElement).click();
    await settle();

    expect(
      (q('stock-map-inspector') as HTMLElement).querySelector('[data-testid="stock-drawing-form"]'),
    ).not.toBeNull();
    expect(unsaved()).toBe('1');
  });

  it('moves a posed piece by dragging it, and saves it as a NEW piece', async () => {
    surface();
    (q('stock-structure-tool-door') as HTMLElement).click();
    await settle();
    const before = (q('field-x') as HTMLInputElement).value;

    fire(q('stock-structure-door') as unknown as Element, 'pointerdown', 100, 100);
    fire(document, 'pointermove', 200, 100);
    fire(document, 'pointerup', 200, 100);
    await settle();

    expect((q('field-x') as HTMLInputElement).value).not.toBe(before);
    expect((q('field-width') as HTMLInputElement).value).toBe('0,800');

    const step = await savePlanned();
    expect(step.structureBuilds).toEqual([
      expect.objectContaining({ kind: 'door', width: '0.800' }),
    ]);
    expect(step.structureMoves).toEqual([]);
  });

  /** Correcting the kind is the common repair: a doorway traced with the wall tool is wrong in exactly one field. */
  it('opens a piece from the plan and revises the one it already is', async () => {
    (q('stock-structure-wall') as unknown as SVGRectElement).dispatchEvent(
      new MouseEvent('click', { bubbles: true }),
    );
    await settle();

    expect((q('field-width') as HTMLInputElement).value).toBe('6,900');
    type('field-name', 'Mur sud');
    await settle();

    const step = await savePlanned();
    expect(step.structureMoves).toEqual([
      expect.objectContaining({
        structureId: 's1',
        kind: 'wall',
        name: 'Mur sud',
        width: '6.900',
        version: 1,
      }),
    ]);
    expect(step.structureBuilds).toEqual([]);
  });

  /** « Annuler » puts back the piece on the version its save produced, and never over someone else's change. */
  it('takes back a revised piece on the version its save produced, and says so when it changed since', async () => {
    q('stock-structure-wall')!.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await settle();
    type('field-name', 'Mur sud');
    await settle();
    await savePlanned();

    const takeBack = undoOf('inventory.plan.plan_saved');
    takeBack();
    await settle();
    expect((facade.changePlan.mock.calls.at(-1)![2] as PlanStep).structureMoves).toEqual([
      expect.objectContaining({ structureId: 's1', name: 'Mur nord', version: 2 }),
    ]);
    expect(successToasts()).toContain('inventory.plan.undone');

    (TestBed.inject(Feedback) as RecordedFeedback).said.length = 0;
    facade.changePlan.mockImplementationOnce(async () => {
      error.set('record_changed');
      return null;
    });
    takeBack();
    await vi.waitFor(() =>
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual({
        kind: 'failure',
        key: 'live.undo_refused',
        params: undefined,
      }),
    );
    await settle();
    expect(successToasts()).not.toContain('inventory.plan.undone');
    expect(q('stock-map-error')).toBeNull();
  });

  it('lets go a piece saved since by someone else, and keeps the rack arranged with it', async () => {
    q('stock-structure-wall')!.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await settle();
    type('field-name', 'Mur sud');
    await settle();
    q('stock-drawing-R1')!.click();
    await settle();
    boardKey('ArrowRight');
    await settle();
    expect(unsaved()).toBe('2');
    facade.changePlan.mockImplementationOnce(async () => {
      error.set('record_changed');
      return null;
    });
    facade.reloadStructures.mockImplementationOnce(async () =>
      structures.set([{ ...wall, kind: 'door', version: 2 }]),
    );

    await savePlanned();
    await vi.waitFor(() => expect(facade.reloadStructures).toHaveBeenCalledWith('c1'));
    await settle();

    expect(q('stock-map-error')).toBeNull();
    expect(unsaved()).toBe('1');
    const step = await savePlanned();
    expect(step.structureMoves).toEqual([]);
    expect(step.moves).toEqual([expect.objectContaining({ drawingId: 'd1', x: '2.750' })]);
  });

  /**
   * A wall moves exactly as a rack does. Until 2026-09-22 it accepted only a click that opened a form, while
   * wearing a pointer cursor that promised a gesture it did not have (docs/SPEC.md § 7).
   */
  it('moves a wall by dragging it, exactly as it moves a rack', async () => {
    // Called for its stubbing of the box: jsdom lays nothing out, so every rect would read 0x0.
    surface();
    const piece = q('stock-structure-wall') as unknown as Element;

    fire(piece, 'pointerdown', 100, 100);
    fire(document, 'pointermove', 200, 100);
    fire(document, 'pointerup', 200, 100);
    await settle();

    // The building's own form is what moved, and nothing was sent.
    expect((q('field-x') as HTMLInputElement).value).not.toBe('1.000');
    expect(facade.changePlan).not.toHaveBeenCalled();
    // The stock's form stayed shut: two layers, two forms, never both at once.
    expect(q('stock-drawing-form')).toBeNull();
  });

  /**
   * The same handles as a rack's, minus the middle ones of a side too short to keep its middle free: a 0,20 m wall
   * was all handle once selected, so it could be resized but no longer taken hold of (handlesThatFit).
   */
  it('draws the rack’s handles around the piece of building being worked on, its ends on a thin wall', async () => {
    expect(
      fixture.nativeElement.querySelectorAll('[data-testid^="stock-structure-handle-"]'),
    ).toHaveLength(0);

    (q('stock-structure-wall') as unknown as SVGRectElement).dispatchEvent(
      new MouseEvent('click', { bubbles: true }),
    );
    await settle();

    const handles = [
      ...fixture.nativeElement.querySelectorAll('[data-testid^="stock-structure-handle-"]'),
    ].map((one) => (one as Element).getAttribute('data-testid'));
    // Only the ends of the wall: that is how a wall is lengthened, and its corners would sit over them.
    expect(handles).toHaveLength(2);
    expect(handles).toContain('stock-structure-handle-0:0.5');
    expect(handles).toContain('stock-structure-handle-1:0.5');
  });

  /** The one place on this page where no permission was asked for: anyone reading could open a form moving a wall. */
  it('refuses to open the building’s form to someone who may not draw', async () => {
    auth.hasPermission.mockReturnValue(false);
    // Built again: what may be written is read once, when the screen is made.
    fixture = TestBed.createComponent(StockMapPage);
    await settle();

    (q('stock-structure-wall') as unknown as SVGRectElement).dispatchEvent(
      new MouseEvent('click', { bubbles: true }),
    );
    await settle();

    expect(q('stock-structure-form')).toBeNull();
  });

  it('erases a piece of structure from its own form', async () => {
    (q('stock-structure-wall') as unknown as SVGRectElement).dispatchEvent(
      new MouseEvent('click', { bubbles: true }),
    );
    await settle();
    (q('stock-structure-erase') as HTMLElement).click();
    await settle();

    expect(q('stock-structure-wall')).toBeNull();
    expect(q('stock-structure-form')).toBeNull();
    expect((await savePlanned()).structureErasures).toEqual([{ structureId: 's1', version: 1 }]);
  });

  /**
   * The layers panel's two promises, in its own words: locked stops answering the pointer while staying drawn and
   * keyboard-reachable, hidden takes the layer off the plan altogether.
   */
  it('locks a layer against the pointer and hides it altogether', async () => {
    (q('stock-layer-locked-structure') as HTMLElement).click();
    await settle();

    const layer = q('stock-structure-layer') as unknown as SVGGElement;
    expect(layer.classList.contains('pointer-events-none')).toBe(true);
    expect(q('stock-structure-wall')).not.toBeNull();

    expect(q('stock-layer-shown-structure')?.getAttribute('role')).toBe('switch');
    expect(q('stock-layer-shown-structure')?.getAttribute('aria-checked')).toBe('true');
    expect(q('stock-layer-locked-structure')?.getAttribute('aria-checked')).toBe('true');
    (q('stock-layer-shown-structure') as HTMLElement).click();
    await settle();

    expect(q('stock-layer-shown-structure')?.getAttribute('aria-checked')).toBe('false');
    expect(q('stock-structure-layer')).toBeNull();
    // Hiding the building leaves the stock exactly where it was.
    expect(
      fixture.nativeElement.querySelector('[data-testid^="stock-drawing-rect-"]'),
    ).not.toBeNull();
  });

  // ——— Consulter and Aménager: reading never moves anything (the brief's § 5.1) ———

  async function consult(): Promise<void> {
    await TestBed.inject(Router).navigateByUrl('/');
    await settle();
  }

  it('opens in Consulter, where a press on a rack only chooses it', async () => {
    await consult();

    expect(q('stock-map-mode-read')?.getAttribute('aria-pressed')).toBe('true');
    expect(q('stock-map-trace')).toBeNull();
    expect(q('stock-shape-rack')).toBeNull();
    expect(q('stock-structure-tool-wall')).toBeNull();
    expect(q('stock-drawing-add')).toBeNull();

    const rect = firstRect();
    expect(rect.getAttribute('class')).not.toContain('cursor-move');
    fire(rect, 'pointerdown', 100, 100);
    fire(document, 'pointermove', 200, 100);
    fire(document, 'pointerup', 200, 100);
    rect.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await settle();

    expect(q('stock-drawing-form')).toBeNull();
    expect(q('stock-map-selection')?.textContent).toContain('R1');
    expect(q('stock-drawing-edit')).toBeNull();
    expect(fixture.nativeElement.querySelectorAll('circle').length).toBe(0);
  });

  /** The mode is view state kept in the URL, so a link or a reload lands where the person was. */
  it('goes into Aménager through the URL', async () => {
    await consult();
    press('stock-map-mode-arrange');
    await settle();

    expect(TestBed.inject(Router).url).toBe('/?mode=arrange');
    expect(q('stock-map-mode-arrange')?.getAttribute('aria-pressed')).toBe('true');
    expect(q('stock-map-trace')).not.toBeNull();
  });

  it('shows whoever cannot arrange a « Lecture » chip, and no switch', async () => {
    auth.hasPermission.mockReturnValue(false);
    fixture = TestBed.createComponent(StockMapPage);
    await settle();

    expect(q('stock-map-reading')).not.toBeNull();
    expect(q('stock-map-mode-arrange')).toBeNull();
    expect(q('stock-map-trace')).toBeNull();
  });

  /** Greyed out at 100 %, the four arrows took a row of a phone's screen and pushed the rest under its bottom bar. */
  it('offers the arrows on a phone only once there is somewhere to move', async () => {
    windowClass.set('compact');
    fixture = TestBed.createComponent(StockMapPage);
    await settle();

    expect(q('stock-map-pan-left')).toBeNull();
    expect(q('stock-map-zoom-in')).not.toBeNull();

    press('stock-map-zoom-in');
    await settle();

    expect(q('stock-map-pan-left')).not.toBeNull();
  });

  /** A wide floor in a tall phone board filled its top and left the rest of the board blank. */
  it('shapes the board on a phone as the floor is shaped', async () => {
    floors.set([{ ...ground, widthMetres: '24.000', depthMetres: '14.000' }]);
    windowClass.set('compact');
    fixture = TestBed.createComponent(StockMapPage);
    await settle();
    const [, , width, height] = viewBox().split(' ').map(Number);
    const surface = q('stock-map-svg')!.parentElement!;

    expect(Number(surface.style.getPropertyValue('--plan-aspect'))).toBeCloseTo(width / height, 3);
  });

  it('reads on a phone even from an Aménager link', async () => {
    windowClass.set('compact');
    fixture = TestBed.createComponent(StockMapPage);
    await settle();

    expect(q('stock-map-reading')).not.toBeNull();
    expect(q('stock-shape-rack')).toBeNull();
  });

  /**
   * Choosing Consulter puts nothing away: the shape posed waits in the plan's draft, and it is leaving the PAGE that
   * asks (UnsavedChanges), not changing what is done on it.
   */
  it('keeps a shape posed and not saved when Consulter is chosen, and owes it again back in Aménager', async () => {
    const leaving = TestBed.inject(UnsavedChanges);
    const ask = vi.spyOn(leaving, 'confirmLeave').mockReturnValue(of(false));
    press('stock-shape-rack');
    await settle();
    expect(leaving.count()).toBeGreaterThan(0);

    press('stock-map-mode-read');
    await settle();
    await settle();
    expect(ask).not.toHaveBeenCalled();
    expect(TestBed.inject(Router).url).toBe('/');
    expect(leaving.count()).toBeGreaterThan(0);

    press('stock-map-mode-arrange');
    await settle();
    await settle();
    expect(unsaved()).toBe('1');
    expect(q('stock-drawing-rect-R2')).not.toBeNull();
  });

  /** The list is the plan's keyboard path, so the building is in it too: a wall was reachable only by pointing. */
  it('lists the building, choosing a piece in Consulter and opening it in Aménager', async () => {
    await consult();
    press('stock-structure-row-s1');
    await settle();

    expect(q('stock-structure-row-s1')?.getAttribute('aria-pressed')).toBe('true');
    expect(q('stock-map-selection')?.textContent).toContain('Mur nord');
    expect(q('stock-structure-form')).toBeNull();

    press('stock-map-mode-arrange');
    await settle();
    press('stock-structure-row-s1');
    await settle();

    expect(q('stock-structure-form')).not.toBeNull();
  });

  /** The canvas's own bar: a 24 m floor shown whole reads « 5 m ». */
  it('draws a scale bar in round metres', async () => {
    floors.set([{ ...ground, widthMetres: '24.000', depthMetres: '14.000' }]);
    await settle();

    expect(q('stock-map-scale')?.textContent?.trim()).toBe('5 m');
  });

  /** What a shelf holds was found only by pressing it: each place now says how many products it holds. */
  it('writes on each drawn place how many products it holds, and nothing on an empty one', async () => {
    drawings.set([drawn, { ...drawn, id: 'd2', locationId: 'l2', locationCode: 'Z1', x: '8.000' }]);
    holdings.set(new Map([['l1', 3]]));
    await consult();

    expect(q('stock-map-count-R1')?.textContent?.trim()).toBe('3');
    expect(q('stock-map-count-Z1')).toBeNull();
    expect(q('stock-map-press-hint')?.textContent).toContain('Appuyez sur un emplacement');

    // Arranging is moving shapes: there the figures would only sit under a hand.
    press('stock-map-mode-arrange');
    await settle();
    expect(q('stock-map-count-R1')).toBeNull();
  });

  /** Chosen, a rack turned the palest thing on the board, and read as the one place that was not there. */
  it('marks the chosen place by a heavy outline, keeping its own colour', async () => {
    await consult();
    const rect = q('stock-drawing-rect-R1')!;
    rect.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await settle();

    expect(rect.classList.contains('twes-map-chosen')).toBe(true);
    expect(rect.classList.contains('fill-primary-container')).toBe(true);
    expect(rect.classList.contains('fill-secondary-container')).toBe(false);
  });

  /** « 24.5 × 14 m » on a French screen: a size is written as the screen writes its numbers, never as code does. */
  it('writes sizes as the screen writes a decimal', async () => {
    floors.set([{ ...ground, widthMetres: '24.500', depthMetres: '14.000' }]);
    await settle();

    expect(q('stock-floor-size')?.textContent?.trim()).toBe('24,5 × 14 m');
  });

  /** A zone, a door and a dock were three greys a shade apart, and the legend named the last two as one. */
  it('draws a dock apart from a door, and the legend names each', async () => {
    structures.set([
      wall,
      { ...wall, id: 's2', kind: 'door', name: 'Porte', width: '0.900', depth: '0.150' },
      { ...wall, id: 's3', kind: 'dock', name: 'Quai', width: '2.600', depth: '0.150' },
    ]);
    await settle();
    await consult();
    const door = q('stock-structure-door')!;
    const dock = q('stock-structure-dock')!;

    expect(door.getAttribute('stroke-dasharray')).toBeNull();
    expect(dock.getAttribute('stroke-dasharray')).not.toBeNull();
    expect(q('stock-map-legend-door')?.textContent?.trim()).toBe('Porte');
    expect(q('stock-map-legend-dock')?.textContent?.trim()).toBe('Quai');
  });

  /** Laid over the drawing, the buttons covered a dock and a zone and the scale bar a wall's name. */
  it('keeps the view controls and the scale bar under the drawing, never on it', async () => {
    floors.set([{ ...ground, widthMetres: '24.000', depthMetres: '14.000' }]);
    await settle();
    const svg = q('stock-map-svg')!;
    const bar = q('stock-map-view-bar')!;

    for (const id of [
      'stock-map-zoom-in',
      'stock-map-zoom-out',
      'stock-map-zoom',
      'stock-map-fit',
      'stock-map-pan-up',
      'stock-map-pan-left',
      'stock-map-scale-bar',
    ]) {
      expect(q(id), id).not.toBeNull();
      expect(svg.contains(q(id)), id).toBe(false);
      expect(bar.contains(q(id)), id).toBe(true);
    }
  });

  describe('once the board is measured', () => {
    const before = globalThis.ResizeObserver;
    // A phone's board: 24 m shown in 360 pixels, where labels drawn at a fixed size in metres came out 5 pixels tall.
    const measured = { width: 360, height: 300 };

    beforeEach(async () => {
      globalThis.ResizeObserver = class {
        private readonly told: ResizeObserverCallback;
        constructor(told: ResizeObserverCallback) {
          this.told = told;
        }
        observe(): void {
          this.told(
            [{ contentRect: measured } as unknown as ResizeObserverEntry],
            this as unknown as ResizeObserver,
          );
        }
        unobserve(): void {
          // The board is measured once, as observed; nothing is held to let go of.
        }
        disconnect(): void {
          // Likewise: the size was told at once, so there is no watch to end.
        }
      } as unknown as typeof ResizeObserver;
      floors.set([{ ...ground, widthMetres: '24.000', depthMetres: '14.000' }]);
      fixture.destroy();
      fixture = TestBed.createComponent(StockMapPage);
      await settle();
    });

    afterEach(() => {
      globalThis.ResizeObserver = before;
    });

    /** How many pixels a metre takes on the measured board, the plan fitted by its tighter side. */
    function pixelsPerMetre(): number {
      const [, , width, height] = viewBox().split(' ').map(Number);
      return Math.min(measured.width / width, measured.height / height);
    }

    it('draws the scale bar as long on screen as the metres it names', () => {
      const line = q('stock-map-scale-line') as HTMLElement;

      expect(q('stock-map-scale')?.textContent?.trim()).toBe('5 m');
      expect(parseFloat(line.style.width)).toBeCloseTo(5 * pixelsPerMetre(), 1);
    });

    const written = (said: string): SVGTextElement =>
      Array.from(q('stock-map-svg')!.querySelectorAll('text')).find(
        (text) => text.textContent?.trim() === said,
      )!;

    it('writes the labels at a size a person reads, however small the board draws a metre', async () => {
      // A rack as the demo depot draws them, 1,20 m across: room for a label a person reads.
      drawings.set([{ ...drawn, width: '6.000', depth: '1.200' }]);
      await settle();

      expect(
        Number(written('R1').getAttribute('font-size')) * pixelsPerMetre(),
      ).toBeGreaterThanOrEqual(12);
      expect(
        Number(written('Mur nord').getAttribute('font-size')) * pixelsPerMetre(),
      ).toBeGreaterThanOrEqual(11);
    });

    /** Spilled onto the floor, a label reads as naming whatever it lands on. */
    it('never writes a label taller than the rectangle it names', () => {
      expect(Number(written('R1').getAttribute('font-size'))).toBeLessThanOrEqual(0.6);
    });
  });

  /** WCAG 2.5.7: what a drag does on the board, a single press does too. */
  it('moves a nearer view with the arrows, which wait until there is somewhere to go', async () => {
    expect((q('stock-map-pan-right') as HTMLButtonElement).disabled).toBe(true);

    press('stock-map-zoom-in');
    await settle();
    const before = partOf(viewBox(), 0);
    press('stock-map-pan-right');
    await settle();

    expect(partOf(viewBox(), 0)).toBeGreaterThan(before);
  });

  it('answers + − and the arrows when the board has the focus', async () => {
    await consult();
    const board = q('stock-map-board') as HTMLElement;
    const key = (name: string): void => {
      board.dispatchEvent(new KeyboardEvent('keydown', { key: name, bubbles: true }));
    };

    key('+');
    await settle();
    expect(q('stock-map-zoom')?.textContent).toContain('140');

    const before = partOf(viewBox(), 1);
    key('ArrowDown');
    await settle();
    expect(partOf(viewBox(), 1)).toBeGreaterThan(before);

    key('-');
    await settle();
    expect(q('stock-map-zoom')?.textContent).toContain('100');
  });

  /** A view not built yet says so where it will be, as long as the person asked to see what is coming. */
  it('names the façade « Bientôt », and hides it when what is coming is hidden', async () => {
    expect(q('stock-map-view-plan')?.getAttribute('aria-pressed')).toBe('true');
    expect(q('stock-map-view-facade')?.getAttribute('aria-disabled')).toBe('true');
    // Named by the words it shows, the sentence only described (WCAG 2.5.3, Label in Name).
    expect(q('stock-map-view-facade')?.getAttribute('aria-label')).toBeNull();
    expect(q('stock-map-view-facade')?.querySelector('[data-testid="soon"]')).not.toBeNull();

    showComing.set(false);
    await settle();

    expect(q('stock-map-view-facade')).toBeNull();
    expect(q('stock-map-view-volume')).not.toBeNull();
  });

  /** The volume is for looking: chosen in Consulter it takes the board's place, and the choice is kept. */
  it('opens the volume in place of the plan in Consulter, and remembers it', async () => {
    await consult();
    q('stock-map-view-volume')?.click();
    await settle();

    expect(TestBed.inject(SettingsFacade).value(PRESENTATION.stockMapView)()).toBe('volume');
    expect(q('stock-map-view-volume')?.getAttribute('aria-pressed')).toBe('true');
    expect(q('stock-map-view-plan')?.getAttribute('aria-pressed')).toBe('false');
    expect(q('stock-map-board')).toBeNull();
    expect(q('stock-volume')).not.toBeNull();
    // The plan's own switches step aside: the volume has its own.
    expect(q('stock-map-layers')).toBeNull();
    expect(q('stock-map-label-code')).toBeNull();

    q('stock-map-view-plan')?.click();
    await settle();

    expect(TestBed.inject(SettingsFacade).value(PRESENTATION.stockMapView)()).toBe('plan');
    expect(q('stock-map-board')).not.toBeNull();
  });

  it('chooses a place clicked in the volume everywhere: the list, the panel and the plan’s ring', async () => {
    await consult();
    q('stock-map-view-volume')?.click();
    await settle();
    const volume = fixture.debugElement.query(By.directive(StockMapVolume))
      .componentInstance as StockMapVolume;
    expect(volume.chosen().size).toBe(0);

    volume.pick.emit('d1');
    await settle();

    expect(volume.chosen()).toEqual(new Set(['d1']));
    expect(q('stock-drawing-R1')?.getAttribute('aria-pressed')).toBe('true');
    q('stock-map-view-plan')?.click();
    await settle();
    expect(q('stock-drawing-halo-R1')).not.toBeNull();
    expect(q('stock-drawing-halo-R2')).toBeNull();
  });

  it('brings the line of a place chosen on the plan into view in « Dessiné sur cet étage »', async () => {
    await consult();
    const scrolled: Element[] = [];
    const original = Element.prototype.scrollIntoView;
    Element.prototype.scrollIntoView = function (this: Element) {
      scrolled.push(this);
    };
    try {
      q('stock-drawing-rect-R1')?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
      await settle();
    } finally {
      // jsdom has none: deleted rather than set to undefined, which would outlive this spec in its worker.
      if (original) Element.prototype.scrollIntoView = original;
      else delete (Element.prototype as { scrollIntoView?: unknown }).scrollIntoView;
    }

    expect(scrolled).toContain(q('stock-drawing-R1'));
  });

  /**
   * Only a choice scrolls: the same place read again, moved or reloaded, leaves the page where the person has it. A
   * scroll on every reading moved the page under an open dropdown, which followed its field off the screen.
   */
  it('scrolls to the chosen line once, not again when the same place changes', async () => {
    const scrolled: Element[] = [];
    const original = Element.prototype.scrollIntoView;
    Element.prototype.scrollIntoView = function (this: Element) {
      scrolled.push(this);
    };
    try {
      q('stock-drawing-R1')!.click();
      await settle();
      expect(scrolled).toContain(q('stock-drawing-R1'));
      scrolled.length = 0;

      boardKey('ArrowRight');
      await settle();
      expect(unsaved()).toBe('1');
    } finally {
      if (original) Element.prototype.scrollIntoView = original;
      else delete (Element.prototype as { scrollIntoView?: unknown }).scrollIntoView;
    }

    expect(scrolled).toEqual([]);
  });

  /** The 3D is for looking in either mode; in Aménager it stands up the plan being arranged, not the one saved. */
  it('shows the volume in Aménager too, standing up the plan as it is being arranged', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    boardKey('ArrowRight');
    await settle();
    q('stock-map-view-volume')!.click();
    await settle();

    expect(TestBed.inject(SettingsFacade).value(PRESENTATION.stockMapView)()).toBe('volume');
    expect(q('stock-map-board')).toBeNull();
    const volume = fixture.debugElement.query(By.directive(StockMapVolume))
      .componentInstance as StockMapVolume;
    expect(volume.drawings().find((one) => one.id === 'd1')?.x).toBe('2.750');
    // The unsaved work stands over the volume as over the plan, and is saved from there as well.
    expect(unsaved()).toBe('1');
    savedWith({});
    const step = await savePlanned();
    expect(step.moves).toEqual([expect.objectContaining({ drawingId: 'd1', x: '2.750' })]);
    expect(unsaved()).toBeNull();

    q('stock-map-view-plan')!.click();
    await settle();
    expect(q('stock-map-board')).not.toBeNull();
    expect(unsaved()).toBeNull();
  });

  /**
   * A rack seen from above is long and narrow: across its 1,20 m only « R1 » fits, so its name read « VIS-… ». A shape
   * much deeper than wide writes its label along its length, as a label on a real rack's end would read.
   */
  it('writes a long narrow rack’s label along its length rather than cutting it', async () => {
    drawings.set([{ ...drawn, width: '1.200', depth: '8.000' }]);
    press('stock-map-label-both');
    await settle();

    const label = q('stock-drawing-label-d1') as unknown as SVGTextElement;
    expect(label.textContent?.trim()).toBe('R1 · Rayonnage 1');
    expect(label.getAttribute('transform')).toMatch(/^rotate\(90 /);

    drawings.set([drawn]);
    await settle();
    expect(q('stock-drawing-label-d1')?.getAttribute('transform')).toBeNull();
  });

  // ——— « Ce qu'il y a ici »: what a chosen place holds (the brief's § 5.1, right panel) ———

  const level = {
    id: 'p1:b1',
    productId: 'p1',
    productReference: 'VIS-6X40',
    productName: 'Vis 6x40 zinguée',
    unitCode: 'C62',
    unitName: 'Pièce',
    unitDecimals: 0,
    locationId: 'b1',
    locationCode: 'R1-B2',
    locationName: 'Bac B2',
    establishmentId: 'e1',
    quantity: '340.000',
    lotId: null,
    lotCode: null,
    lotExpiresOn: null,
    lotReleased: false,
    mainPhotoId: null,
  };

  // ——— What is done with a line from the panel (docs/SPEC.md § 7, 2026-10-09 10:31 and 23:19) ———

  /** R1 chosen, holding one line in its bin; Z1 drawn beside it. */
  async function holdingOnR1(): Promise<PlaceContents> {
    drawings.set([drawn, { ...drawn, id: 'd2', locationId: 'l2', locationCode: 'Z1', x: '8.000' }]);
    facade.loadContents.mockImplementation(async (_company: string, locationId: string | null) => {
      contents.set(
        locationId === null ? null : { locationId, q: '', levels: [level], total: 1, homes: [] },
      );
    });
    await consult();
    press('stock-drawing-R1');
    await settle();
    return fixture.debugElement.query(By.directive(PlaceContents))
      .componentInstance as PlaceContents;
  }

  const movementPanel = (): PlaceMovement | undefined =>
    fixture.debugElement.query(By.directive(PlaceMovement))?.componentInstance as
      PlaceMovement | undefined;

  it('opens a line’s move in the panel, and a place touched then is where the goods go', async () => {
    const here = await holdingOnR1();
    here.act.emit({ operation: 'move', line: level });
    await settle();

    expect(q('place-movement')).not.toBeNull();
    expect(q('stock-contents')).toBeNull();
    expect(q('stock-map-read-note')?.textContent?.trim()).toBe('inventory.plan.move.pick_hint');
    expect(q('stock-drawing-rect-Z1')?.getAttribute('class')).toContain('twes-map-target');

    // Touched on the plan or in the list: the destination, and the place chosen stays chosen.
    q('stock-drawing-rect-Z1')?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await settle();
    expect(movementPanel()?.destination()).toBe('l2');
    expect(q('stock-drawing-R1')?.getAttribute('aria-pressed')).toBe('true');
    expect(q('stock-drawing-Z1')?.getAttribute('aria-pressed')).toBe('false');
    expect(q('stock-drawing-rect-Z1')?.getAttribute('class')).toContain('twes-map-destination');
    expect(q('stock-drawing-rect-Z1')?.getAttribute('class')).not.toContain('twes-map-target');

    // Done or let go: what the place holds again, and a touch chooses again.
    movementPanel()?.closed.emit();
    await settle();
    expect(q('stock-contents')).not.toBeNull();
    expect(q('stock-drawing-rect-Z1')?.getAttribute('class')).not.toContain('twes-map-target');
    press('stock-drawing-Z1');
    await settle();
    expect(q('stock-drawing-Z1')?.getAttribute('aria-pressed')).toBe('true');
  });

  /** A count or a receipt names no destination: a touch on the plan chooses, and lets the form go. */
  it('chooses as ever while a count is open, letting the count go', async () => {
    const here = await holdingOnR1();
    here.act.emit({ operation: 'count', line: level });
    await settle();
    expect(q('stock-map-read-note')?.textContent?.trim()).toBe('inventory.plan.read_note');

    press('stock-drawing-Z1');
    await settle();

    expect(q('stock-drawing-Z1')?.getAttribute('aria-pressed')).toBe('true');
    expect(q('place-movement')).toBeNull();
  });

  it('lets a count go when the person turns to arranging, and does not bring it back', async () => {
    const here = await holdingOnR1();
    here.act.emit({ operation: 'count', line: level });
    await settle();
    expect(q('place-movement')).not.toBeNull();

    await TestBed.inject(Router).navigateByUrl('/?mode=arrange');
    await settle();
    await TestBed.inject(Router).navigateByUrl('/');
    await settle();

    expect(q('place-movement')).toBeNull();
  });

  it('opens « Déplacer » to the place a line is dropped on, and to none where it already is', async () => {
    const here = await holdingOnR1();
    here.dragged.emit({ ...level, locationId: 'l1' });
    q('stock-drawing-rect-R1')?.dispatchEvent(
      new Event('drop', { bubbles: true, cancelable: true }),
    );
    await settle();
    expect(q('place-movement')).toBeNull();

    here.dragged.emit(level);
    const drop = new Event('drop', { bubbles: true, cancelable: true });
    q('stock-drawing-rect-Z1')?.dispatchEvent(drop);
    await settle();

    expect(drop.defaultPrevented).toBe(true);
    expect(movementPanel()?.asked()).toEqual({ operation: 'move', line: level });
    expect(movementPanel()?.destination()).toBe('l2');
  });

  it('reads what a chosen rack holds, bins included, and says which home is empty', async () => {
    await consult();
    facade.loadContents.mockImplementation(async (_company: string, locationId: string | null) => {
      contents.set(
        locationId === null
          ? null
          : {
              locationId,
              q: '',
              levels: [level],
              total: 1,
              homes: [
                {
                  productId: 'p1',
                  productReference: 'VIS-6X40',
                  productName: 'Vis 6x40 zinguée',
                  locationId: 'b1',
                  locationCode: 'R1-B2',
                  main: true,
                },
                {
                  productId: 'p2',
                  productReference: 'RON-M6',
                  productName: 'Rondelle M6',
                  locationId: 'l1',
                  locationCode: 'R1',
                  main: true,
                },
              ],
            },
      );
    });

    press('stock-drawing-R1');
    await settle();

    expect(facade.loadContents).toHaveBeenLastCalledWith('c1', 'l1', '');
    const line = q('stock-contents-line-p1:b1') as HTMLElement;
    expect(line.textContent).toContain('Vis 6x40 zinguée');
    // The bin it is in, because « R1 » alone sends a person along a six-metre rack.
    expect(line.textContent).toContain('R1-B2');
    expect(line.textContent).toContain('340');
    expect(line.textContent).toContain('Pièce');
    // A home with nothing in it is the shelf to refill; one holding stock is not named again.
    expect(q('stock-contents-empty-home-p2')?.textContent).toContain('Rondelle M6');
    expect(q('stock-contents-empty-home-p1')).toBeNull();
    expect(q('stock-contents-more')).toBeNull();

    // One page read of three rows: the panel says there is more and where to read it all, and calls no home empty —
    // the good may well be on the page it did not read.
    contents.set({ ...contents()!, total: 3 });
    await settle();
    expect(q('stock-contents-more')?.getAttribute('href')).toBe('/stock?location=l1');
    expect(q('stock-contents-empty-home-p2')).toBeNull();
  });

  /** « R1 » on every line of R1's own panel says nothing; a bin under it is where a person must go. */
  it('names the place on a line only where it is not the chosen place itself', async () => {
    await consult();
    facade.loadContents.mockImplementation(async (_company: string, locationId: string | null) => {
      contents.set(
        locationId === null
          ? null
          : {
              locationId,
              q: '',
              levels: [
                level,
                {
                  ...level,
                  id: 'p2:l1',
                  productId: 'p2',
                  productReference: 'RON-M6',
                  locationId: 'l1',
                  locationCode: 'R1',
                },
              ],
              total: 2,
              homes: [],
            },
      );
    });

    press('stock-drawing-R1');
    await settle();

    expect(q('stock-contents-line-p1:b1')?.textContent).toContain('R1-B2');
    expect(q('stock-contents-line-p2:l1')?.textContent).toContain('RON-M6');
    expect(q('stock-contents-line-p2:l1')?.textContent).not.toMatch(/·\s*R1\b/);
  });

  it('says plainly when a place holds nothing, and reads nothing for the building', async () => {
    await consult();
    facade.loadContents.mockImplementation(async (_company: string, locationId: string | null) => {
      contents.set(
        locationId === null ? null : { locationId, q: '', levels: [], total: 0, homes: [] },
      );
    });

    press('stock-drawing-R1');
    await settle();
    expect(q('stock-contents-nothing')).not.toBeNull();

    // The building holds no goods: there is no place to read, so the panel says nothing of contents at all.
    press('stock-structure-row-s1');
    await settle();
    expect(q('stock-contents')).toBeNull();
  });

  /** Aménager's panel is the shape's form and its actions; reading the shelf there would only slow a gesture down. */
  it('reads no contents while arranging', async () => {
    press('stock-drawing-R1');
    await settle();

    expect(facade.loadContents).not.toHaveBeenCalledWith('c1', 'l1');
    expect(q('stock-contents')).toBeNull();
  });

  // ——— the search: where a product is, lit on the plan ———

  /** R1 holds eight, three itself and five in its bin; the rest lies at the reception, which is drawn nowhere. */
  const vis: Whereabouts = {
    productId: 'p1',
    productReference: 'VIS-6X40',
    productName: 'Vis 6x40 zinguée',
    unitName: 'Pièce',
    unitDecimals: 0,
    rows: [
      {
        floorId: 'f1',
        locationId: 'l1',
        locationCode: 'R1',
        locationName: 'Rayonnage 1',
        quantity: '8.000',
        lines: [
          { locationId: 'l1', locationCode: 'R1', locationName: 'Rayonnage 1', quantity: '3.000' },
          { locationId: 'l3', locationCode: 'R1-A1', locationName: 'Bac A1', quantity: '5.000' },
        ],
      },
      {
        floorId: null,
        locationId: null,
        locationCode: null,
        locationName: null,
        quantity: '2.000',
        lines: [
          { locationId: 'l9', locationCode: 'RECEP', locationName: 'Réception', quantity: '2.000' },
        ],
      },
    ],
  };

  /** The URL asked for, and what the facade answers for each product it names. */
  async function search(url: string, ...found: Whereabouts[]): Promise<void> {
    facade.loadWhereabouts.mockImplementation(
      async (_company: string, productIds: readonly string[]) => {
        whereabouts.set(
          productIds.length === 0
            ? null
            : {
                productIds,
                products: productIds.map(
                  (id) =>
                    found.find((one) => one.productId === id) ?? {
                      ...vis,
                      productId: id,
                      rows: [],
                    },
                ),
              },
        );
      },
    );
    await TestBed.inject(Router).navigateByUrl(url);
    await settle();
    await settle();
  }

  it('lights where the product is, with its quantity, and dims the rest of the floor', async () => {
    drawings.set([
      drawn,
      { ...drawn, id: 'd2', locationId: 'l2', locationCode: 'Z1', locationKind: 'zone' },
    ]);
    await search('/?product=p1', vis);

    expect(facade.loadWhereabouts).toHaveBeenLastCalledWith('c1', ['p1']);
    expect(q('stock-drawing-rect-R1')?.getAttribute('data-hit')).toBe('true');
    expect(q('stock-map-hit-R1')?.textContent).toContain('8');
    expect(q('stock-drawing-rect-Z1')?.getAttribute('data-hit')).toBe('false');
    expect(q('stock-map-hit-Z1')).toBeNull();
    expect(q('stock-map-found')?.textContent).toContain('Vis 6x40 zinguée');
    // Never dropped: what lies where nothing is drawn is said, place by place.
    expect(q('stock-map-undrawn')?.textContent).toContain(
      '2 Pièce dans des emplacements non dessinés : RECEP',
    );
    // The floor holding it says so in the list of floors, the other does not.
    expect(q('stock-floor-hits-f1')).not.toBeNull();
    expect(q('stock-floor-hits-f2')).toBeNull();
  });

  it('lists where it is beside the plan and goes to a place from its card', async () => {
    await search('/?product=p1', vis);

    const card = q('stock-map-where-l1') as HTMLElement;
    expect(card.textContent).toContain('R1');
    expect(card.textContent).toContain('R1-A1');
    expect(q('stock-map-floor-total')?.textContent).toContain('Total sur cet étage : 8 Pièce');

    card.click();
    await settle();
    expect(q('stock-map-selection')?.textContent).toContain('R1');
  });

  it('opens the floor holding the product when the one shown holds none', async () => {
    await search('/?product=p1', {
      ...vis,
      rows: [{ ...vis.rows[0], floorId: 'f2' }],
    });

    expect(facade.loadDrawings).toHaveBeenLastCalledWith('c1', 'f2');
    expect(q('stock-floor-f2')?.getAttribute('aria-current')).toBe('true');
  });

  it('says when the product is nowhere, and clears the search from the URL', async () => {
    await search('/?product=p1', { ...vis, rows: [] });

    expect(q('stock-map-nowhere')).not.toBeNull();
    expect(q('stock-drawing-rect-R1')?.getAttribute('data-hit')).toBe('false');

    press('stock-map-search-clear');
    await settle();
    expect(TestBed.inject(Router).url).toBe('/');
    expect(facade.loadWhereabouts).toHaveBeenLastCalledWith('c1', []);
  });

  it('says a product held only where nothing is drawn is not on the plan, and where it is instead', async () => {
    await search('/?product=p1', { ...vis, rows: [vis.rows[1]] });

    expect(q('stock-map-nowhere')).toBeNull();
    expect(q('stock-map-nowhere-drawn')?.textContent).toContain('aucun emplacement dessiné');
    expect(q('stock-map-undrawn')?.textContent).toContain('RECEP');
    expect(q('stock-map-search-stock')?.getAttribute('href')).toBe('/stock?product=p1');
  });

  /** A delivery note opens the map on its lines: each line said where it is, and the places lit with how many lines. */
  it('lights where a delivery note’s lines are, line by line, and says the lines found nowhere', async () => {
    const washers: Whereabouts = {
      ...vis,
      productId: 'p2',
      productReference: 'RON-M6',
      productName: 'Rondelle M6',
      rows: [{ ...vis.rows[0], quantity: '40.000', lines: [] }],
    };
    await search('/?products=p1,p2,p3&note=BL-0012', vis, washers);

    expect(facade.loadWhereabouts).toHaveBeenLastCalledWith('c1', ['p1', 'p2', 'p3']);
    expect(q('stock-map-note')?.textContent).toContain('Bon de livraison BL-0012');
    expect(q('stock-map-found')).toBeNull();
    // Two of the note's lines are on R1, and the pill says so rather than a quantity of either.
    expect(q('stock-drawing-rect-R1')?.getAttribute('data-hit')).toBe('true');
    expect(q('stock-map-hit-R1')?.textContent).toContain('2 lignes');
    expect(q('stock-map-note-line-p3')).not.toBeNull();
    expect(q('stock-map-note-nowhere')).not.toBeNull();

    (q('stock-map-note-place-p2-l1') as HTMLElement).click();
    await settle();
    expect(q('stock-map-selection')?.textContent).toContain('R1');

    press('stock-map-search-clear');
    await settle();
    expect(TestBed.inject(Router).url).toBe('/');
  });

  it('searches nothing while arranging', async () => {
    await search('/?mode=arrange&product=p1', vis);

    expect(facade.loadWhereabouts).toHaveBeenLastCalledWith('c1', []);
    expect(q('stock-map-search')).toBeNull();
  });

  it('takes a scan in Consulter as a search, and leaves it to the card while arranging', async () => {
    await consult();
    facade.pickProducts.mockResolvedValue([
      {
        id: 'p1',
        reference: 'VIS-6X40',
        name: 'Vis 6x40 zinguée',
        unitCode: 'C62',
        unitDecimals: 0,
        homeLocationId: null,
        tracking: 'none',
      },
    ]);

    const outcome = await TestBed.inject(ScanBus).receive('6191234567890', 'wedge');
    await settle();

    expect(facade.pickProducts).toHaveBeenLastCalledWith('c1', { words: '6191234567890' });
    expect(outcome.kind).toBe('done');
    expect(TestBed.inject(Router).url).toBe('/?product=p1');

    await TestBed.inject(Router).navigateByUrl('/?mode=arrange');
    await settle();
    expect((await TestBed.inject(ScanBus).receive('6191234567890', 'wedge')).kind).toBe(
      'unclaimed',
    );
  });

  it('says a scan failed when its product could not be read, and searches nothing', async () => {
    await consult();
    facade.pickProducts.mockResolvedValueOnce(null);

    expect(await TestBed.inject(ScanBus).receive('6191234567890', 'wedge')).toEqual({
      kind: 'refused',
      key: 'scan.failed',
    });
    expect(TestBed.inject(Router).url).toBe('/');
  });

  // ——— the map over the whole window (docs/SPEC.md § 7, 2026-10-09 23:19 and 2026-10-10 00:27) ———

  describe('in full screen', () => {
    const page = document as unknown as {
      fullscreenEnabled?: boolean;
      fullscreenElement?: Element | null;
      exitFullscreen?: () => Promise<void>;
    };
    const root = document.documentElement as unknown as {
      requestFullscreen?: () => Promise<void>;
    };
    let requestFullscreen: ReturnType<typeof vi.fn<() => Promise<void>>>;
    let exitFullscreen: ReturnType<typeof vi.fn<() => Promise<void>>>;

    /** The browser's own full screen, which jsdom has none of: granted, and the document then held by it. */
    function browserOffers(granted = true): void {
      Object.defineProperty(document, 'fullscreenEnabled', { value: true, configurable: true });
      Object.defineProperty(document, 'fullscreenElement', {
        value: null,
        configurable: true,
        writable: true,
      });
      requestFullscreen = vi.fn<() => Promise<void>>(() => {
        if (!granted) return Promise.reject(new TypeError('refused'));
        page.fullscreenElement = document.documentElement;
        return Promise.resolve();
      });
      exitFullscreen = vi.fn<() => Promise<void>>(() => {
        page.fullscreenElement = null;
        return Promise.resolve();
      });
      root.requestFullscreen = requestFullscreen;
      page.exitFullscreen = exitFullscreen;
    }

    afterEach(() => {
      delete (document as unknown as Record<string, unknown>)['fullscreenEnabled'];
      delete (document as unknown as Record<string, unknown>)['fullscreenElement'];
      delete root.requestFullscreen;
      delete page.exitFullscreen;
    });

    const layer = (): HTMLElement => q('stock-map-layer') as HTMLElement;
    const full = (): boolean => layer().classList.contains('twes-map-full');

    async function enter(): Promise<void> {
      press('stock-map-full');
      await settle();
    }

    async function choose(): Promise<void> {
      firstRect().dispatchEvent(new MouseEvent('click', { bubbles: true }));
      await settle();
    }

    function key(name: string, target: EventTarget = document.body): void {
      target.dispatchEvent(new KeyboardEvent('keydown', { key: name, bubbles: true }));
    }

    it('lays the map over the whole window from « Plein écran », and puts the shell behind it', async () => {
      await consult();
      expect(full()).toBe(false);
      expect(q('stock-map-full-leave')).toBeNull();

      await enter();

      expect(full()).toBe(true);
      expect(TestBed.inject(Immersive).on()).toBe(true);
      expect(q('stock-map-full')).toBeNull();
      expect(q('stock-map-full-leave')?.textContent).toContain('inventory.plan.full.leave');
    });

    it('asks the browser for its own full screen where it has one, and gives it back on leaving', async () => {
      browserOffers();
      await consult();
      await enter();
      expect(requestFullscreen).toHaveBeenCalledTimes(1);

      press('stock-map-full-leave');
      await settle();

      expect(exitFullscreen).toHaveBeenCalledTimes(1);
      expect(full()).toBe(false);
      expect(TestBed.inject(Immersive).on()).toBe(false);
    });

    /** The browser takes the first Échap itself and never hands it to the page: its leaving is the map's. */
    it('leaves with the browser when the browser leaves its full screen', async () => {
      browserOffers();
      await consult();
      await enter();

      page.fullscreenElement = null;
      document.dispatchEvent(new Event('fullscreenchange'));
      await settle();

      expect(full()).toBe(false);
      expect(TestBed.inject(Immersive).on()).toBe(false);
      expect(exitFullscreen).not.toHaveBeenCalled();
    });

    /** The browser grants its full screen a while after it is asked: F then Échap at once must not keep it. */
    function browserGrantsLater(): () => void {
      browserOffers();
      let grant = (): void => undefined;
      requestFullscreen.mockImplementation(
        () =>
          new Promise<void>((resolve) => {
            grant = () => {
              page.fullscreenElement = document.documentElement;
              resolve();
            };
          }),
      );
      return () => grant();
    }

    it('gives the browser its full screen back when it is granted after the map was left', async () => {
      const grant = browserGrantsLater();
      await consult();
      await enter();
      press('stock-map-full-leave');
      await settle();
      expect(full()).toBe(false);

      grant();
      await settle();

      expect(exitFullscreen).toHaveBeenCalledTimes(1);
      expect(page.fullscreenElement).toBeNull();
    });

    it('gives the browser its full screen back when it is granted after the page was left', async () => {
      const grant = browserGrantsLater();
      await consult();
      await enter();
      fixture.destroy();

      grant();
      await Promise.resolve();
      await Promise.resolve();

      expect(exitFullscreen).toHaveBeenCalledTimes(1);
      expect(page.fullscreenElement).toBeNull();
    });

    it('keeps its own full screen where the browser refuses, or has none (an iPhone)', async () => {
      browserOffers(false);
      await consult();
      await enter();
      expect(requestFullscreen).toHaveBeenCalledTimes(1);
      expect(full()).toBe(true);

      press('stock-map-full-leave');
      await settle();
      // Never held, never given back: exiting a full screen the page does not hold throws in a browser.
      expect(exitFullscreen).not.toHaveBeenCalled();

      delete (document as unknown as Record<string, unknown>)['fullscreenEnabled'];
      await enter();
      expect(requestFullscreen).toHaveBeenCalledTimes(1);
      expect(full()).toBe(true);
    });

    it('leaves on Échap, and keeps what was chosen', async () => {
      await consult();
      await choose();
      await enter();

      key('Escape');
      await settle();

      expect(full()).toBe(false);
      expect(q('stock-map-selection')?.textContent).toContain('R1');
      expect(document.activeElement).toBe(q('stock-map-full'));
    });

    it('lets Échap go on letting the choice go outside full screen', async () => {
      await consult();
      await choose();

      key('Escape');
      await settle();

      expect(q('stock-map-selection')).toBeNull();
    });

    /** F is a screen key, held one scan gap by the shell like the others, so a code beginning with it opens nothing. */
    it('goes in and out with F, declared as the screen’s key', async () => {
      await consult();
      const screen = TestBed.inject(ScreenActions);

      screen.forKey('f')?.run?.();
      await settle();
      expect(full()).toBe(true);
      expect(screen.forKey('f')?.label).toBe('inventory.plan.full.leave_short');

      screen.forKey('F')?.run?.();
      await settle();
      expect(full()).toBe(false);
      expect(screen.forKey('f')?.label).toBe('inventory.plan.full.enter');
    });

    it('offers no F where there is no plan to fill the window with', async () => {
      floors.set([]);
      await consult();

      expect(TestBed.inject(ScreenActions).forKey('f')).toBeUndefined();
      expect(q('stock-map-full')).toBeNull();
    });

    it('holds the floor, the lists, the views, the search and the way out in one bar', async () => {
      await consult();
      await enter();

      const bar = q('stock-map-bar') as HTMLElement;
      for (const part of [
        'stock-map-full-lists',
        'stock-map-full-floor',
        'stock-map-view-plan',
        'stock-map-mode-read',
        'stock-map-search',
        'stock-map-full-leave',
      ]) {
        expect(bar.querySelector(`[data-testid="${part}"]`), part).not.toBeNull();
      }
      // One search, moved into the bar rather than drawn twice.
      expect(
        fixture.nativeElement.querySelectorAll('[data-testid="stock-map-search"]').length,
      ).toBe(1);
    });

    it('opens the lists beside the board behind « Listes »', async () => {
      await consult();
      await enter();
      expect(layer().classList.contains('twes-map-lists')).toBe(false);

      press('stock-map-full-lists');
      await settle();

      expect(q('stock-map-full-lists')?.getAttribute('aria-pressed')).toBe('true');
      expect(layer().classList.contains('twes-map-lists')).toBe(true);
    });

    it('changes floor from the bar', async () => {
      await consult();
      await enter();
      expect(q('stock-map-full-floor')?.textContent).toContain('Rez-de-chaussée');

      press('stock-map-full-floor');
      await settle();
      (document.querySelector('[data-testid="stock-map-full-floor-f2"]') as HTMLElement).click();
      await settle();

      expect(facade.loadDrawings).toHaveBeenLastCalledWith('c1', 'f2');
    });

    it('closes the chosen place’s panel, which lets the place go', async () => {
      await consult();
      await choose();
      await enter();

      press('stock-map-panel-close');
      await settle();

      expect(q('stock-map-selection')).toBeNull();
      expect(full()).toBe(true);
    });

    it('offers no close outside full screen, where the panel has its own place', async () => {
      await consult();
      await choose();

      expect(q('stock-map-panel-close')).toBeNull();
    });

    it('arranges in full screen too', async () => {
      await consult();
      await enter();

      press('stock-map-mode-arrange');
      await settle();

      expect(full()).toBe(true);
      expect(q('stock-map-palette')).not.toBeNull();
    });

    it('lets a phone’s panel go from the plan, not from a close of its own', async () => {
      windowClass.set('compact');
      await consult();
      await choose();
      await enter();

      expect(q('stock-map-selection')).not.toBeNull();
      expect(q('stock-map-panel-close')).toBeNull();
    });

    /** On a phone: Consulter only, as today; the lists, the floors and « Façade » wait in « ☰ » (00:27). */
    it('keeps a phone’s bar to « ☰ », the views and the way out', async () => {
      windowClass.set('compact');
      await consult();
      await enter();

      expect(q('stock-map-full-lists')).toBeNull();
      expect(q('stock-map-full-floor')).toBeNull();
      expect(q('stock-map-search')).toBeNull();
      expect(q('stock-map-view-facade')).toBeNull();
      expect(q('stock-map-reading')).toBeNull();
      expect(q('stock-map-full-leave')?.getAttribute('aria-label')).toBe(
        'inventory.plan.full.leave_short',
      );

      press('stock-map-full-menu');
      await settle();
      const menu = document.querySelector('.cdk-overlay-container') as HTMLElement;
      expect(menu.querySelector('[data-testid="stock-map-full-menu-lists"]')).not.toBeNull();
      expect(menu.querySelector('[data-testid="stock-map-full-floor-f2"]')).not.toBeNull();
      expect(menu.querySelector('[data-testid="stock-map-full-menu-facade"]')).not.toBeNull();
    });

    it('gives the browser its screen back, and the shell its place, when the page is left', async () => {
      browserOffers();
      await consult();
      await enter();

      fixture.destroy();

      expect(exitFullscreen).toHaveBeenCalledTimes(1);
      expect(TestBed.inject(Immersive).on()).toBe(false);
    });
  });

  it('offers « Réessayer » only after a read failed, never under a refused save, and reads again as on opening', async () => {
    error.set('network');
    await settle();
    expect(q('stock-map-error')).not.toBeNull();
    expect(q('stock-map-retry')).toBeNull();

    readFailed.set(true);
    await settle();
    const before = facade.loadPlanContext.mock.calls.length;
    q('stock-map-retry')!.click();

    expect(facade.loadPlanContext).toHaveBeenCalledTimes(before + 1);
  });

  it('reads the palette again when a setting moves, so a wall or a door is drawn at the sizes now set', async () => {
    const before = facade.loadPlanContext.mock.calls.length;

    await announceSaved('setting', 's1', { id: 'u2', name: 'Nadia' }, 'setting.changed');
    await settle();

    expect(facade.loadPlanContext.mock.calls.slice(before)).toEqual([['c1']]);
  });

  it('offers an establishment opened or renamed elsewhere to a floor without a reload', async () => {
    const before = facade.loadPlanContext.mock.calls.length;

    await announceSaved('establishment', 'e2');
    await settle();

    expect(facade.loadPlanContext.mock.calls.slice(before)).toEqual([['c1']]);
  });

  it('reads what each place holds and where the goods searched are again after any movement', async () => {
    const holdings = facade.reloadHoldings.mock.calls.length;
    const whereabouts = facade.reloadWhereabouts.mock.calls.length;

    await announceSaved('stock', 'p1');

    expect(facade.reloadHoldings.mock.calls.slice(holdings)).toEqual([['c1']]);
    expect(facade.reloadWhereabouts.mock.calls.slice(whereabouts)).toEqual([['c1']]);
  });

  it('reads where a product is again when the unit it is counted in changes elsewhere', async () => {
    const before = facade.reloadWhereabouts.mock.calls.length;

    await announceSaved('unit', 'u1');

    expect(facade.reloadWhereabouts.mock.calls.slice(before)).toEqual([['c1']]);
  });

  // ——— the draft while a request is on its way, and this page's own writes over it ———

  /** What a request still on its way answers, once the case says so. */
  function held<T>(): { promise: Promise<T>; answer: (value: T) => void } {
    let answer!: (value: T) => void;
    const promise = new Promise<T>((resolve) => (answer = resolve));
    return { promise, answer };
  }

  const failures = (): string[] =>
    (TestBed.inject(Feedback) as RecordedFeedback).said
      .filter((one) => one.kind === 'failure')
      .map((one) => one.key);

  /** The step « Enregistrer » sent, answered as the floor it left, only when the case says so. */
  function heldSave(): (
    created?: Partial<PlanStepCreated>,
    rows?: readonly StockDrawingRow[],
  ) => Promise<void> {
    const save = held<void>();
    let answered = {};
    facade.changePlan.mockImplementationOnce(async () => {
      await save.promise;
      return answered;
    });
    return async (created = {}, rows = drawings()) => {
      drawings.set(rows);
      answered = {
        drawings: rows,
        structures: structures(),
        created: { draws: [], newPlaces: [], structureBuilds: [], ...created },
        floorVersion: null,
      };
      save.answer();
      await vi.waitFor(() => expect(successToasts()).toContain('inventory.plan.plan_saved'));
      await settle();
    };
  }

  it('leaves the browser its own combinations while the board has the focus', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    const pressed = (init: KeyboardEventInit): boolean => {
      const event = new KeyboardEvent('keydown', { bubbles: true, cancelable: true, ...init });
      (q('stock-map-board') as HTMLElement).dispatchEvent(event);
      return event.defaultPrevented;
    };

    expect(pressed({ key: 'r', ctrlKey: true })).toBe(false);
    expect(pressed({ key: '+', ctrlKey: true })).toBe(false);
    expect(pressed({ key: '-', metaKey: true })).toBe(false);
    expect(pressed({ key: 'ArrowLeft', altKey: true })).toBe(false);
    await settle();
    expect(unsaved()).toBeNull();
    expect(q('stock-map-zoom')?.textContent).toContain('100');

    // A character AltGr types arrives with Ctrl and Alt both held: it is the person's, not the browser's.
    expect(pressed({ key: '+', ctrlKey: true, altKey: true })).toBe(true);
    await settle();
    expect(q('stock-map-zoom')?.textContent).toContain('140');
  });

  it('names a place « Annuler » could not delete, rather than saying the plan was taken back whole', async () => {
    q('stock-shape-rack')!.click();
    await settle();
    type('field-newLocationName', 'Rayonnage 2');
    await settle();
    savedWith({ newPlaces: [{ drawingId: 'd9', locationId: 'l9' }] }, [
      drawn,
      { ...drawn, id: 'd9', locationId: 'l9', locationCode: 'R2' },
    ]);
    await savePlanned();
    facade.deleteLocation.mockResolvedValueOnce(false);

    undoOf('inventory.plan.plan_saved')();
    await vi.waitFor(() => expect(failures()).toContain('inventory.plan.undone_but_places'));
    expect((TestBed.inject(Feedback) as RecordedFeedback).said.at(-1)?.params).toEqual({
      floor: 'Rez-de-chaussée',
      codes: 'R2',
    });
    expect(successToasts()).not.toContain('inventory.plan.undone');
  });

  it('closes « Répéter » when another shape is chosen, so its code is never given to that one', async () => {
    drawings.set([drawn, second]);
    await settle();
    q('stock-drawing-R1')!.click();
    await settle();
    q('stock-drawing-repeat')!.click();
    await settle();
    expect(q('stock-repeat-panel')).not.toBeNull();

    q('stock-drawing-Z1')!.click();
    await settle();
    expect(q('stock-repeat-panel')).toBeNull();
    q('stock-drawing-R1')!.click();
    await settle();
    expect(q('stock-repeat-panel')).toBeNull();
  });

  it('closes a floor’s form when another floor is opened, once what is typed in it may be lost', async () => {
    const leaving = vi.spyOn(TestBed.inject(UnsavedChanges), 'leaving');
    q('stock-floor-edit')!.click();
    await settle();
    type('field-name', 'Quai');
    await settle();
    leaving.mockResolvedValueOnce(false);
    q('stock-floor-f2')!.click();
    await settle();
    expect(leaving.mock.calls.at(-1)?.[0]).toBe(1);
    expect(q('stock-floor-form')).not.toBeNull();
    expect(q('stock-floor-f1')?.getAttribute('aria-current')).toBe('true');

    leaving.mockImplementationOnce(async (_count: number, go: () => void) => {
      go();
      return true;
    });
    q('stock-floor-f2')!.click();
    await settle();
    expect(q('stock-floor-form')).toBeNull();
    expect(q('stock-floor-f2')?.getAttribute('aria-current')).toBe('true');
  });

  it.each([
    ['rectangles', facade.loadDrawings, [['c1', 'f2']]],
    [
      'building',
      facade.loadStructures,
      [
        ['c1', 'f1'],
        ['c1', 'f2'],
      ],
    ],
  ])(
    'puts nothing of a floor left while its %s were read over the one opened',
    async (_, read, built) => {
      const rect = { x: 6, y: 4, width: 3.9, depth: 0.6, rotation: 0, height: 2.1 };
      planStorage.setItem(
        planDraftKey('c1', 'f1'),
        JSON.stringify(placeDrawing(emptyDraft('f1'), 'd1', rect, drawn)),
      );
      const slow = held<boolean>();
      facade.loadStructures.mockClear();
      read.mockImplementationOnce(() => slow.promise);
      press('stock-floor-f1');
      await settle();
      press('stock-floor-f2');
      await settle();
      slow.answer(true);
      await settle();
      await settle();

      expect(q('stock-floor-f2')?.getAttribute('aria-current')).toBe('true');
      expect(q('stock-plan-kept')).toBeNull();
      expect(facade.loadStructures.mock.calls).toEqual(built);
      expect(planStorage.getItem(planDraftKey('c1', 'f1'))).not.toBeNull();
    },
  );

  it('moves nothing when a rack off the grid has only its height corrected', async () => {
    drawings.set([{ ...drawn, y: '5.800' }]);
    await settle();
    q('stock-drawing-R1')!.click();
    await settle();
    q('stock-drawing-edit')!.click();
    await settle();
    type('field-height', '3');
    await settle();

    const step = await savePlanned();
    expect(step.moves).toEqual([
      expect.objectContaining({ x: '2.500', y: '5.800', height: '3.000' }),
    ]);
  });

  it('moves no wall off the grid when only its name is typed', async () => {
    structures.set([{ ...wall, x: '0.100' }]);
    await settle();
    q('stock-structure-wall')!.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await settle();
    type('field-name', 'Mur sud');
    await settle();

    const step = await savePlanned();
    expect(step.structureMoves).toEqual([expect.objectContaining({ x: '0.100', name: 'Mur sud' })]);
  });

  it('keeps what is moved while « Enregistrer » is on its way, on the versions it left', async () => {
    drawings.set([drawn, second]);
    await settle();
    q('stock-drawing-R1')!.click();
    await settle();
    boardKey('ArrowRight');
    await settle();
    const answer = heldSave();
    press('stock-plan-save');
    await settle();

    boardKey('ArrowRight');
    q('stock-drawing-Z1')!.click();
    await settle();
    boardKey('ArrowRight');
    await settle();
    await answer({}, [{ ...drawn, x: '2.750', version: 2 }, second]);

    expect(unsaved()).toBe('2');
    expect(placedX('R1')).toBe(3);
    const kept = parseDraft(planStorage.getItem(planDraftKey('c1', 'f1')), 'f1');
    expect(kept === null ? 0 : changeCount(kept)).toBe(2);
    expect((await savePlanned()).moves).toEqual([
      expect.objectContaining({ drawingId: 'd2', x: '8.250', version: 4 }),
      expect.objectContaining({ drawingId: 'd1', x: '3.000', version: 2 }),
    ]);
  });

  it('says a place was saved under the code sent when another was typed since', async () => {
    q('stock-shape-rack')!.click();
    await settle();
    type('field-newLocationName', 'Rayonnage 2');
    await settle();
    const save = held<void>();
    facade.changePlan.mockImplementationOnce(async (_c: string, _f: string, step: PlanStep) => {
      await save.promise;
      const row = { ...drawn, ...step.newPlaces[0], id: 'd9', locationId: 'l9', version: 1 };
      return {
        drawings: [drawn, row],
        structures: structures(),
        created: {
          draws: [],
          newPlaces: [{ drawingId: 'd9', locationId: 'l9' }],
          structureBuilds: [],
        },
        floorVersion: null,
      };
    });
    press('stock-plan-save');
    await settle();
    type('field-newLocationCode', 'R20');
    await settle();
    save.answer();
    await vi.waitFor(() => expect(failures()).toEqual(['inventory.plan.saved_as_sent']));
    await settle();

    expect((TestBed.inject(Feedback) as RecordedFeedback).said.at(-1)?.params).toEqual({
      floor: 'Rez-de-chaussée',
      codes: 'R2',
    });
    expect(unsaved()).toBeNull();
  });

  it('puts a gesture begun during the save back with Échap onto what that save left', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    boardKey('ArrowRight');
    await settle();
    const answer = heldSave();
    press('stock-plan-save');
    await settle();
    surface();
    fire(firstRect(), 'pointerdown', 100, 100);
    fire(document, 'pointermove', 160, 100);
    await answer({}, [{ ...drawn, x: '2.750', version: 2 }]);
    expect(unsaved()).toBe('1');

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    await settle();
    expect(unsaved()).toBeNull();
    expect(placedX('R1')).toBe(2.75);
  });

  it('goes on with a rack posed and moved while it was being saved, under the id it was given', async () => {
    q('stock-shape-rack')!.click();
    await settle();
    type('field-newLocationName', 'Rayonnage 2');
    await settle();
    const answer = heldSave();
    press('stock-plan-save');
    await settle();
    const posed = facade.changePlan.mock.calls.at(-1)![2].newPlaces[0];

    type('field-x', '1');
    await settle();
    await answer({ newPlaces: [{ drawingId: 'd9', locationId: 'l9' }] }, [
      drawn,
      { ...drawn, ...posed, id: 'd9', locationId: 'l9', locationCode: 'R2', version: 1 },
    ]);

    expect(unsaved()).toBe('1');
    const step = await savePlanned();
    expect(step.newPlaces).toEqual([]);
    expect(step.moves).toEqual([
      expect.objectContaining({ drawingId: 'd9', x: '1.000', version: 1 }),
    ]);
  });

  /** The ground floor measured, and pulled wider by its edge into the draft. */
  async function pulledFloor(): Promise<number> {
    floors.set([upstairs, { ...ground, widthMetres: '20.000', depthMetres: '10.000', version: 3 }]);
    await settle();
    surface();
    const [left, , wide] = viewBox().split(' ').map(Number) as [number, number, number];
    const gripX = ((20 - left) / wide) * 400;
    await dragFrom(q('stock-floor-grip-1:0.5') as unknown as Element, gripX, gripX + 80);
    expect(unsaved()).toBe('1');
    return Number(
      parseDraft(planStorage.getItem(planDraftKey('c1', 'f1')), 'f1')?.floor?.width ?? Number.NaN,
    );
  }

  async function dragFrom(target: Element, from: number, to: number): Promise<void> {
    fire(target, 'pointerdown', from, 200);
    fire(document, 'pointermove', to, 200);
    fire(document, 'pointerup', to, 200);
    await settle();
  }

  it('saves the size a floor was pulled to with that floor’s form, which opens on it', async () => {
    const width = await pulledFloor();
    q('stock-floor-edit')!.click();
    await settle();
    expect((q('field-widthMetres') as HTMLInputElement).value).toBe(
      width.toFixed(3).replace('.', ','),
    );

    facade.reviseFloor.mockImplementationOnce(async () => {
      floors.set([
        upstairs,
        {
          ...ground,
          name: 'Quai',
          widthMetres: width.toFixed(3),
          depthMetres: '10.000',
          version: 4,
        },
      ]);
      return true;
    });
    type('field-name', 'Quai');
    q('stock-floor-save')!.click();
    await settle();

    expect(facade.reviseFloor).toHaveBeenCalledWith(
      'c1',
      'f1',
      expect.objectContaining({ name: 'Quai', widthMetres: width.toFixed(3) }),
      3,
    );
    expect(q('stock-floor-form')).toBeNull();
    // Saved with the form: nothing of the floor waits, so nothing is refused later as somebody else's.
    expect(unsaved()).toBeNull();
  });

  it('puts an edge back into the open form with Échap, and leaves a width typed there to a rack’s', async () => {
    const width = await pulledFloor();
    q('stock-floor-edit')!.click();
    await settle();
    const typed = (): string => (q('field-widthMetres') as HTMLInputElement).value;
    const escape = (): boolean =>
      document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));

    const [left, , wide] = viewBox().split(' ').map(Number) as [number, number, number];
    const gripX = ((width - left) / wide) * 400;
    fire(q('stock-floor-grip-1:0.5') as unknown as Element, 'pointerdown', gripX, 200);
    fire(document, 'pointermove', gripX + 80, 200);
    await settle();
    expect(Number(typed().replace(',', '.'))).toBeGreaterThan(width);
    escape();
    await settle();
    expect(typed()).toBe(width.toFixed(3).replace('.', ','));

    type('field-widthMetres', '30');
    fire(firstRect(), 'pointerdown', 100, 100);
    fire(document, 'pointermove', 160, 100);
    escape();
    await settle();
    expect(typed()).toBe('30');
  });

  it('keeps a floor pulled while its own form is being saved, on the version that save left', async () => {
    const width = await pulledFloor();
    q('stock-floor-edit')!.click();
    await settle();
    const save = held<boolean>();
    facade.reviseFloor.mockImplementationOnce(() => save.promise);
    type('field-name', 'Quai');
    q('stock-floor-save')!.click();
    await settle();

    const [left, , wide] = viewBox().split(' ').map(Number) as [number, number, number];
    const gripX = ((width - left) / wide) * 400;
    await dragFrom(q('stock-floor-grip-1:0.5') as unknown as Element, gripX, gripX + 80);
    floors.set([
      upstairs,
      { ...ground, name: 'Quai', widthMetres: width.toFixed(3), depthMetres: '10.000', version: 4 },
    ]);
    save.answer(true);
    await settle();

    expect(unsaved()).toBe('1');
    savedWith({});
    const step = await savePlanned();
    expect(step.floor?.version).toBe(4);
    expect(Number(step.floor?.widthMetres)).toBeGreaterThan(width);
  });

  it('takes back no save over a shape moved again since, and says why', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    boardKey('ArrowRight');
    await settle();
    const answer = heldSave();
    press('stock-plan-save');
    await answer({}, [{ ...drawn, x: '2.750', version: 2 }]);
    const takeBack = undoOf('inventory.plan.plan_saved');
    boardKey('ArrowRight');
    await settle();
    const sent = facade.changePlan.mock.calls.length;

    takeBack();
    await settle();

    expect(facade.changePlan.mock.calls.length).toBe(sent);
    expect(failures()).toEqual(['inventory.plan.undo_held']);
    expect(placedX('R1')).toBe(3);
    expect((await savePlanned()).moves).toEqual([
      expect.objectContaining({ drawingId: 'd1', x: '3.000', version: 2 }),
    ]);
  });

  it('keeps a shape moved while « Annuler » is on its way, on the version that left', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    boardKey('ArrowRight');
    await settle();
    const answer = heldSave();
    press('stock-plan-save');
    await answer({}, [{ ...drawn, x: '2.750', version: 2 }]);

    const back = held<unknown>();
    facade.changePlan.mockImplementationOnce(() => back.promise);
    undoOf('inventory.plan.plan_saved')();
    await settle();
    boardKey('ArrowDown');
    await settle();
    const rows = [{ ...drawn, version: 3 }];
    drawings.set(rows);
    back.answer({
      drawings: rows,
      structures: structures(),
      created: { draws: [], newPlaces: [], structureBuilds: [] },
      floorVersion: null,
    });
    await vi.waitFor(() => expect(successToasts()).toContain('inventory.plan.undone'));
    await settle();

    expect((await savePlanned()).moves).toEqual([
      expect.objectContaining({ drawingId: 'd1', y: '4.250', version: 3 }),
    ]);
  });

  it('puts no discarded draft back over what was saved after it was let go', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    boardKey('ArrowRight');
    await settle();
    press('stock-plan-discard');
    await settle();
    const takeBack = undoOf('inventory.plan.plan_discarded');
    drawings.set([{ ...drawn, x: '5.000', version: 2 }]);
    await settle();

    takeBack();
    await settle();
    expect(failures()).toEqual(['live.undo_refused']);
    expect(unsaved()).toBeNull();
  });

  it('asks about no draft of a floor that is gone, and has it back with that floor', async () => {
    press('stock-floor-f2');
    await settle();
    q('stock-shape-rack')!.click();
    await settle();
    const pending = (): number => TestBed.inject(UnsavedChanges).count();
    expect(pending()).toBe(1);

    floors.set([ground]);
    await settle();
    expect(pending()).toBe(0);

    floors.set([upstairs, ground]);
    await settle();
    expect(pending()).toBe(1);
  });

  it('rebases a refused save on its own floor, though another one is shown by then', async () => {
    drawings.set([drawn, second]);
    await settle();
    q('stock-drawing-R1')!.click();
    await settle();
    boardKey('ArrowRight');
    q('stock-drawing-Z1')!.click();
    await settle();
    boardKey('ArrowRight');
    await settle();
    const save = held<null>();
    facade.changePlan.mockImplementationOnce(async () => {
      await save.promise;
      error.set('record_changed');
      return null;
    });
    press('stock-plan-save');
    await settle();
    press('stock-floor-f2');
    drawings.set([]);
    await settle();
    facade.planOf.mockResolvedValueOnce({
      drawings: [{ ...drawn, version: 2 }, second],
      structures: [wall],
    });
    save.answer(null);
    await vi.waitFor(() => expect(failures()).toContain('inventory.plan.plan_changed'));

    expect(facade.planOf).toHaveBeenCalledWith('c1', 'f1');
    expect((TestBed.inject(Feedback) as RecordedFeedback).said.at(-1)?.params).toEqual({
      floor: 'Rez-de-chaussée',
      count: 1,
    });
    const kept = parseDraft(planStorage.getItem(planDraftKey('c1', 'f1')), 'f1');
    expect(Object.keys(kept?.drawings ?? {})).toEqual(['d2']);
  });

  it('opens no shape of the floor now shown for a refusal of another floor’s', async () => {
    q('stock-shape-rack')!.click();
    await settle();
    const save = held<null>();
    facade.changePlan.mockImplementationOnce(async () => {
      await save.promise;
      error.set('code_taken');
      refusedEntry.set('newPlaces[0].code');
      return null;
    });
    press('stock-plan-save');
    await settle();
    press('stock-floor-f2');
    await settle();
    // Each floor numbers its new shapes from one, so this one goes by the refused one's key.
    q('stock-shape-rack')!.click();
    await settle();
    q('stock-drawing-close')!.click();
    await settle();
    save.answer(null);
    await settle();
    await settle();

    expect(q('stock-drawing-form')).toBeNull();
    // The reason stands above a board that is not the refused one: the floor it is of is named.
    expect((TestBed.inject(Feedback) as RecordedFeedback).said.at(-1)).toMatchObject({
      kind: 'failure',
      key: 'inventory.plan.floor_not_saved',
      params: { floor: 'Rez-de-chaussée' },
    });
  });

  it('names no floor beside a refusal of the floor shown, whose shape it opens', async () => {
    q('stock-shape-rack')!.click();
    await settle();
    facade.changePlan.mockImplementationOnce(async () => {
      error.set('code_taken');
      refusedEntry.set('newPlaces[0].code');
      return null;
    });
    press('stock-plan-save');
    await settle();
    await settle();

    expect(q('stock-drawing-form')).not.toBeNull();
    expect(failures()).toEqual([]);
  });

  it('says as a toast that a plan could not be taken back once the page is left, which says it no more', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    boardKey('ArrowRight');
    await settle();
    await savePlanned();
    await settle();
    const takeBack = undoOf('inventory.plan.plan_saved');
    fixture.destroy();
    facade.changePlan.mockImplementationOnce(async () => {
      error.set('network');
      return null;
    });

    takeBack();
    await vi.waitFor(() => expect(failures()).toEqual(['inventory.errors.network']));
    expect(error()).toBeNull();
  });

  it('names the floor whose « Annuler » is held back by newer work, though another one is shown', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    boardKey('ArrowRight');
    await settle();
    await savePlanned();
    await settle();
    const takeBack = undoOf('inventory.plan.plan_saved');
    boardKey('ArrowRight');
    await settle();
    press('stock-floor-f2');
    await settle();

    takeBack();
    await settle();
    expect((TestBed.inject(Feedback) as RecordedFeedback).said.at(-1)).toMatchObject({
      key: 'inventory.plan.undo_held',
      params: { floor: 'Rez-de-chaussée' },
    });
  });

  // ——— what is said of a floor, only once it was read ———

  /** A rack moved to 6 m on an earlier visit, kept in this browser. */
  const keepMoved = (): string => {
    const rect = { x: 6, y: 4, width: 3.9, depth: 0.6, rotation: 0, height: 2.1 };
    const text = JSON.stringify(placeDrawing(emptyDraft('f1'), 'd1', rect, drawn));
    planStorage.setItem(planDraftKey('c1', 'f1'), text);
    return text;
  };
  const reopen = async (): Promise<void> => {
    fixture.destroy();
    planRead.set(null);
    fixture = TestBed.createComponent(StockMapPage);
    await settle();
  };

  it('offers a kept floor before its reads end, so nothing posed meanwhile is written over it', async () => {
    const kept = keepMoved();
    const context = held<boolean>();
    const rows = held<boolean>();
    facade.loadPlanContext.mockImplementationOnce(() => context.promise);
    facade.loadDrawings.mockImplementationOnce(() => rows.promise);
    await reopen();
    for (const read of [context, rows]) {
      expect(q('stock-plan-kept')).not.toBeNull();
      q('stock-shape-rack')!.click();
      await settle();
      expect(planStorage.getItem(planDraftKey('c1', 'f1'))).toBe(kept);
      expect(unsaved()).toBeNull();
      read.answer(true);
      await settle();
    }
    await settle();
    expect(q('stock-plan-kept')).not.toBeNull();
  });

  it('takes a kept floor up once it is read, whole, when « Reprendre » is pressed before', async () => {
    keepMoved();
    const rows = held<boolean>();
    facade.loadDrawings.mockImplementation(async () => {
      const read = await rows.promise;
      drawings.set([drawn]);
      return read;
    });
    drawings.set([]);
    await reopen();
    press('stock-plan-resume');
    await settle();
    expect(failures()).toEqual([]);
    expect(q('stock-plan-kept')).not.toBeNull();

    rows.answer(true);
    await vi.waitFor(async () => {
      await settle();
      expect(q('stock-plan-kept')).toBeNull();
    });
    expect(placedX('R1')).toBe(6);
    expect(unsaved()).toBe('1');
    expect(failures()).toEqual([]);
  });

  it('keeps a kept floor offered, and whole, when the floor could not be read, and reads it again on « Reprendre »', async () => {
    const kept = keepMoved();
    drawings.set([]);
    facade.loadDrawings.mockResolvedValue(false);
    await reopen();
    const asked = facade.loadDrawings.mock.calls.length;
    press('stock-plan-resume');
    await settle();
    await settle();
    expect(facade.loadDrawings.mock.calls.length).toBe(asked + 1);
    expect(q('stock-plan-kept')).not.toBeNull();
    expect(planStorage.getItem(planDraftKey('c1', 'f1'))).toBe(kept);
    expect(failures()).toEqual([]);
  });

  /** Its rows left empty by a read that failed, a change would go as if the rectangle had never held another place. */
  it('reads a floor that could not be read before it saves it, and saves nothing while it cannot', async () => {
    const rect = { x: 2.5, y: 4, width: 3.9, depth: 0.6, rotation: 0, height: 2.1 };
    const relabelled = placeDrawing(emptyDraft('f1'), 'd1', rect, drawn, 'l2');
    planStorage.setItem(planDraftKey('c1', 'f1'), JSON.stringify(relabelled));
    await reopen();
    press('stock-plan-resume');
    await settle();
    expect(unsaved()).toBe('1');

    drawings.set([]);
    planRead.set(null);
    facade.loadDrawings.mockResolvedValueOnce(false);
    await settle();
    press('stock-plan-save');
    await settle();
    await settle();
    expect(facade.changePlan).not.toHaveBeenCalled();
    expect(unsaved()).toBe('1');

    facade.loadDrawings.mockImplementationOnce(async () => {
      drawings.set([drawn]);
      return true;
    });
    press('stock-plan-save');
    await vi.waitFor(() => expect(facade.changePlan).toHaveBeenCalledTimes(1));
    expect((facade.changePlan.mock.calls[0]![2] as PlanStep).moves).toEqual([
      expect.objectContaining({ drawingId: 'd1', locationId: 'l2' }),
    ]);
  });

  it('reads nothing of a floor after a read that failed, which would take its line away', async () => {
    facade.loadStructures.mockClear();
    facade.loadDrawings.mockResolvedValueOnce(false);
    press('stock-floor-f2');
    await settle();
    expect(facade.loadStructures).not.toHaveBeenCalled();

    facade.loadDrawings.mockClear();
    readFailed.set(true);
    error.set('network');
    facade.loadPlanContext.mockResolvedValueOnce(false);
    await settle();
    press('stock-map-retry');
    await settle();
    expect(facade.loadDrawings).not.toHaveBeenCalled();
  });

  it('invites to draw a first floor only once the floors were read and there are none', async () => {
    floors.set([]);
    floorsRead.set(false);
    await settle();
    expect(q('stock-map-first-use')).toBeNull();
    // Nor a board of no floor in its place.
    expect(q('stock-map-board')).toBeNull();

    floorsRead.set(true);
    await settle();
    expect(q('stock-map-first-use')).not.toBeNull();
  });

  it('says a floor is bare only once what is drawn on it was read', async () => {
    drawings.set([]);
    planRead.set(null);
    await settle();
    expect(q('stock-map-empty')).toBeNull();
    expect(q('stock-map-first-floor')).toBeNull();

    planRead.set('f1');
    await settle();
    expect(q('stock-map-empty')).not.toBeNull();
    expect(q('stock-map-first-floor')).not.toBeNull();
  });

  it('says beside a floor’s delete what is not saved on it, and nothing where all is', async () => {
    press('stock-floor-f2');
    await settle();
    press('stock-floor-edit');
    await settle();
    expect(q('stock-floor-remove')).not.toBeNull();
    expect(q('stock-floor-unsaved')).toBeNull();
    press('stock-floor-cancel');
    await settle();

    q('stock-shape-rack')!.click();
    await settle();
    press('stock-floor-edit');
    await settle();
    expect(q('stock-floor-unsaved')?.getAttribute('data-count')).toBe('1');
  });

  // ——— what is chosen is what is seen and may be taken ———

  const rackTwo: StockDrawingRow = {
    ...drawn,
    id: 'd3',
    locationId: 'l5',
    locationCode: 'R2',
    y: '6.000',
  };
  const boxEverything = async (): Promise<void> => {
    const svg = surface();
    fire(svg, 'pointerdown', 1, 1);
    fire(document, 'pointermove', 399, 399);
    fire(document, 'pointerup', 399, 399);
    await settle();
  };

  it.each(['shown', 'locked'])(
    'leaves out of a box dragged on the plan what a layer switched off by « %s » holds',
    async (control) => {
      drawings.set([drawn, second, rackTwo]);
      await settle();
      press(`stock-layer-${control}-zones`);
      await settle();
      await boxEverything();

      expect(chosenCodes().sort()).toEqual(['R1', 'R2']);
      boardKey('Delete');
      await settle();
      expect((await savePlanned()).erasures.map((one) => one.drawingId)).toEqual(['d1', 'd3']);
    },
  );

  it.each(['shown', 'locked'])(
    'lets go of a layer’s shapes already chosen when it is switched off by « %s »',
    async (control) => {
      drawings.set([drawn, second, rackTwo]);
      await settle();
      await boxEverything();
      expect(chosenCodes().sort()).toEqual(['R1', 'R2', 'Z1']);

      press(`stock-layer-${control}-zones`);
      await settle();
      expect(chosenCodes().sort()).toEqual(['R1', 'R2']);

      click(q('stock-structure-wall') as unknown as Element);
      await settle();
      press('stock-structure-close');
      await settle();
      expect(q('stock-map-selection')).not.toBeNull();
      press(`stock-layer-${control}-structure`);
      await settle();
      expect(q('stock-map-selection')).toBeNull();
      boardKey('Delete');
      await settle();
      expect(unsaved()).toBeNull();
    },
  );

  it('closes the form of a shape its layer hides, and keeps it open when the layer is only locked', async () => {
    q('stock-drawing-R1')!.click();
    await settle();
    q('stock-drawing-edit')!.click();
    await settle();
    press('stock-layer-locked-racks');
    await settle();
    expect(q('stock-drawing-form')).not.toBeNull();
    expect(chosenCodes()).toEqual(['R1']);

    press('stock-layer-shown-racks');
    await settle();
    expect(q('stock-drawing-form')).toBeNull();
    expect(chosenCodes()).toEqual([]);

    click(q('stock-structure-wall') as unknown as Element);
    await settle();
    press('stock-layer-locked-structure');
    await settle();
    expect(q('stock-structure-form')).not.toBeNull();
    press('stock-layer-shown-structure');
    await settle();
    expect(q('stock-structure-form')).toBeNull();
  });

  it('steps with Tab over a rectangle whose layer is hidden, and still onto a locked one', async () => {
    drawings.set([drawn, second, rackTwo]);
    await settle();
    press('stock-layer-locked-zones');
    await settle();
    q('stock-drawing-R1')!.click();
    await settle();
    boardKey('Tab');
    await settle();
    expect(chosenCodes()).toEqual(['Z1']);

    press('stock-layer-shown-zones');
    await settle();
    q('stock-drawing-R1')!.click();
    await settle();
    boardKey('Tab');
    await settle();
    expect(chosenCodes()).toEqual(['R2']);
    boardKey('Tab', true);
    await settle();
    expect(chosenCodes()).toEqual(['R1']);
  });

  it('gives the pointer no hold on a locked shape chosen from the list, alone or in a group', async () => {
    drawings.set([drawn, second]);
    await settle();
    press('stock-layer-locked-zones');
    press('stock-layer-locked-structure');
    await settle();
    const grips = (): number =>
      fixture.nativeElement.querySelectorAll(
        '[data-testid^="stock-drawing-grip-"], [data-testid^="stock-structure-handle-"]',
      ).length;
    q('stock-structure-row-s1')!.click();
    await settle();
    expect(q('stock-structure-form')).not.toBeNull();
    expect(grips()).toBe(0);
    q('stock-drawing-Z1')!.click();
    await settle();
    expect(chosenCodes()).toEqual(['Z1']);
    expect(grips()).toBe(0);

    q('stock-drawing-R1')!.click();
    await settle();
    expect(grips()).toBeGreaterThan(0);
    click(q('stock-drawing-Z1') as HTMLElement, { shiftKey: true });
    await settle();
    expect(chosenCodes().sort()).toEqual(['R1', 'Z1']);
    surface();
    await drag(q('stock-drawing-rect-R1') as unknown as Element, 60);
    expect((await savePlanned()).moves.map((one) => one.drawingId)).toEqual(['d1']);
  });

  it('lets a chosen piece of the building go on a press of bare floor and on Échap, never one whose form is open', async () => {
    const bareFloor = async (): Promise<void> => {
      const svg = surface();
      fire(svg, 'pointerdown', 1, 399);
      fire(document, 'pointerup', 1, 399);
      await settle();
    };
    const escape = async (): Promise<void> => {
      document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
      await settle();
    };
    const wallChosen = (): boolean =>
      q('stock-structure-row-s1')!.getAttribute('aria-pressed') === 'true';

    for (const letGo of [bareFloor, escape]) {
      click(q('stock-structure-wall') as unknown as Element);
      await settle();
      await letGo();
      expect(q('stock-structure-form')).not.toBeNull();
      expect(wallChosen()).toBe(true);

      press('stock-structure-close');
      await settle();
      expect(wallChosen()).toBe(true);
      await letGo();
      expect(wallChosen()).toBe(false);
      boardKey('Delete');
      await settle();
      expect(unsaved()).toBeNull();
    }
  });

  it('closes the panel of a wall chosen in full screen', async () => {
    await consult();
    press('stock-map-full');
    await settle();
    click(q('stock-structure-wall') as unknown as Element);
    await settle();
    expect(q('stock-map-selection')).not.toBeNull();

    press('stock-map-panel-close');
    await settle();
    expect(q('stock-map-selection')).toBeNull();
    expect(q('stock-map-panel-close')).toBeNull();
  });

  it('keeps the place a movement is being recorded from when its layer is hidden', async () => {
    const here = await holdingOnR1();
    here.act.emit({ operation: 'count', line: level });
    await settle();
    press('stock-layer-shown-racks');
    await settle();

    expect(q('place-movement')).not.toBeNull();
    expect(chosenCodes()).toEqual(['R1']);

    // Recorded or given up, it holds the place no more: nothing drawn is chosen, so nothing is.
    fixture.debugElement.query(By.directive(PlaceMovement)).componentInstance.closed.emit();
    await settle();
    expect(q('place-movement')).toBeNull();
    expect(chosenCodes()).toEqual([]);
  });

  // ——— a nearer view follows what it is asked to show ———

  /** A long floor, a rack at its near end and one at its far end, seen four times nearer on the near end. */
  async function nearTheEntrance(url?: string): Promise<void> {
    floors.set([upstairs, { ...ground, widthMetres: '40.000', depthMetres: '20.000' }]);
    drawings.set([drawn, { ...rackTwo, x: '34.000', y: '17.000' }]);
    structures.set([wall, { ...wall, id: 's2', name: 'Mur sud', x: '33.000', y: '19.000' }]);
    if (url !== undefined) await TestBed.inject(Router).navigateByUrl(url);
    await settle();
    const svg = surface();
    for (let turn = 0; turn < 4; turn += 1) {
      svg.dispatchEvent(
        new WheelEvent('wheel', { deltaY: -1, clientX: 1, clientY: 101, cancelable: true }),
      );
      await settle();
    }
    expect(seen(drawings()[0]!)).toBe(true);
    expect(seen(drawings()[1]!)).toBe(false);
  }
  /** Whether the whole of an unturned shape is within what the plan shows. */
  const seen = (row: { x: string; y: string; width: string; depth: string }): boolean => {
    const [x, y, width, depth] = viewBox().split(' ').map(Number) as [
      number,
      number,
      number,
      number,
    ];
    return (
      Number(row.x) >= x &&
      Number(row.y) >= y &&
      Number(row.x) + Number(row.width) <= x + width &&
      Number(row.y) + Number(row.depth) <= y + depth
    );
  };

  it('brings a place chosen in the lists or with Tab into a nearer view, at the same scale, and leaves one seen where it is', async () => {
    await nearTheEntrance();
    const scale = partOf(viewBox(), 2);
    const entrance = viewBox();
    press('stock-drawing-R1');
    await settle();
    expect(viewBox()).toBe(entrance);

    boardKey('Tab');
    await settle();
    expect(chosenCodes()).toEqual(['R2']);
    expect(seen(drawings()[1]!)).toBe(true);
    expect(partOf(viewBox(), 2)).toBe(scale);

    press('stock-drawing-R1');
    await settle();
    expect(seen(drawings()[0]!)).toBe(true);
    press('stock-structure-row-s2');
    await settle();
    expect(seen(structures()[1]!)).toBe(true);
    expect(partOf(viewBox(), 2)).toBe(scale);
  });

  it('brings the place a search’s card goes to into a nearer view', async () => {
    drawings.set([drawn]);
    const far = {
      ...vis,
      rows: vis.rows.map((row) =>
        row.locationId === 'l1' ? { ...row, locationId: 'l5', locationCode: 'R2' } : row,
      ),
    };
    await search('/?product=p1', far);
    await nearTheEntrance();

    press('stock-map-where-l5');
    await settle();
    expect(q('stock-map-selection')?.textContent).toContain('R2');
    expect(seen(drawings()[1]!)).toBe(true);
  });

  it('brings the shape a refusal names into a nearer view, its form open beside it', async () => {
    drawings.set([drawn]);
    await nearTheEntrance();
    press('stock-drawing-R2');
    await settle();
    boardKey('ArrowLeft');
    await settle();
    press('stock-drawing-R1');
    await settle();
    facade.changePlan.mockImplementationOnce(async () => {
      error.set('invalid');
      refusedEntry.set('moves[0].x');
      return null;
    });
    press('stock-plan-save');
    await settle();
    await settle();

    expect(q('stock-drawing-form')).not.toBeNull();
    expect(chosenCodes()).toEqual(['R2']);
    expect(seen({ ...drawings()[1]!, x: '33.750' })).toBe(true);
  });

  it('opens another floor whole, whatever part of the last one was looked at', async () => {
    press('stock-map-zoom-in');
    await settle();
    expect((q('stock-map-fit') as HTMLButtonElement).disabled).toBe(false);
    // The same floor read again keeps what is looked at.
    floors.set([upstairs, { ...ground, version: 2 }]);
    await settle();
    expect((q('stock-map-fit') as HTMLButtonElement).disabled).toBe(false);

    press('stock-floor-f2');
    await settle();
    expect((q('stock-map-fit') as HTMLButtonElement).disabled).toBe(true);
    expect(q('stock-map-zoom')?.textContent?.trim()).toMatch(/^100\s%$/);
  });

  it('keeps Space from scrolling the page while it holds a nearer plan, and leaves it alone elsewhere', async () => {
    const space = (target: EventTarget = document.body): boolean => {
      const event = new KeyboardEvent('keydown', { key: ' ', bubbles: true, cancelable: true });
      target.dispatchEvent(event);
      return event.defaultPrevented;
    };
    const svg = surface();
    const board = q('stock-map-board') as HTMLElement;
    svg.dispatchEvent(new MouseEvent('pointerenter'));
    // The whole floor shown leaves nowhere to move to, so Space is still the page's.
    expect(space()).toBe(false);
    expect(space(board)).toBe(false);

    press('stock-map-zoom-in');
    await settle();
    expect(space()).toBe(true);
    expect(space(q('stock-map-zoom-in') as HTMLElement)).toBe(false);

    // Carried past the board's edge, the plan is still held.
    fire(svg, 'pointerdown', 200, 200);
    svg.dispatchEvent(new MouseEvent('pointerleave'));
    expect(space()).toBe(true);
    fire(document, 'pointerup', 260, 200);
    expect(space()).toBe(false);
    expect(space(board)).toBe(true);
  });

  it('shows on a nearer plan the place chosen in the volume, once back on it', async () => {
    await nearTheEntrance('/');
    press('stock-map-view-volume');
    await settle();
    fixture.debugElement.query(By.directive(StockMapVolume)).triggerEventHandler('pick', 'd3');
    await settle();
    press('stock-map-view-plan');
    await settle();

    expect(chosenCodes()).toEqual(['R2']);
    expect(seen(drawings()[1]!)).toBe(true);
  });

  // ——— « Répéter » taken back ———

  /** Two copies made, each on its own version, as the API answers them. */
  async function repeated(): Promise<void> {
    const copies: StockDrawingRow[] = [
      { ...rackTwo, id: 'd8', locationId: 'l8', locationCode: 'R2', version: 1 },
      { ...rackTwo, id: 'd9', locationId: 'l9', locationCode: 'R3', y: '8.000', version: 2 },
    ];
    facade.repeatDrawing.mockImplementationOnce(async () => {
      drawings.set([drawn, ...copies]);
      return copies;
    });
    await openRepeat();
    type('stock-repeat-count', '2');
    await settle();
    press('stock-repeat-save');
    await settle();
    expect(successToasts()).toContain('inventory.plan.repeated');
  }

  it('takes back a repeat whole, its rectangles undrawn and its places deleted', async () => {
    await repeated();
    undoOf('inventory.plan.repeated')();
    await vi.waitFor(() => expect(successToasts()).toContain('inventory.plan.undone'));

    const [company, floor, step] = facade.changePlan.mock.calls.at(-1)! as [
      string,
      string,
      PlanStep,
    ];
    expect([company, floor]).toEqual(['c1', 'f1']);
    expect(step).toEqual({
      draws: [],
      moves: [],
      erasures: [
        { drawingId: 'd8', version: 1 },
        { drawingId: 'd9', version: 2 },
      ],
      newPlaces: [],
      structureBuilds: [],
      structureMoves: [],
      structureErasures: [],
    });
    expect(facade.deleteLocation.mock.calls).toEqual([
      ['c1', 'l8'],
      ['c1', 'l9'],
    ]);
  });

  it('names the copy « Annuler » could not delete after a repeat', async () => {
    await repeated();
    facade.deleteLocation.mockResolvedValueOnce(true).mockResolvedValueOnce(false);
    undoOf('inventory.plan.repeated')();
    await vi.waitFor(() => expect(failures()).toContain('inventory.plan.undone_but_places'));
    expect((TestBed.inject(Feedback) as RecordedFeedback).said.at(-1)?.params).toEqual({
      floor: 'Rez-de-chaussée',
      codes: 'R3',
    });
  });

  it('offers no « Annuler » after a repeat to whoever may not remove places', async () => {
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'stock.remove');
    await repeated();
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said.find(
      (one) => one.key === 'inventory.plan.repeated',
    );
    expect(said).toBeDefined();
    expect(said!.action).toBeUndefined();
  });

  it('says nothing was made when a repeat is refused, its panel still open', async () => {
    facade.repeatDrawing.mockResolvedValueOnce(null);
    await openRepeat();
    press('stock-repeat-save');
    await settle();
    expect(successToasts()).not.toContain('inventory.plan.repeated');
    expect(q('stock-repeat-panel')).not.toBeNull();
  });

  // ——— a layer switched off, and what is reached on it ———

  const layerOn = (layer: string): boolean =>
    q(`stock-layer-shown-${layer}`)!.getAttribute('aria-checked') === 'true';
  const off = async (control: 'shown' | 'locked', layer: string): Promise<void> => {
    press(`stock-layer-${control}-${layer}`);
    await settle();
  };

  it('answers a press in Consulter on a layer locked in Aménager, and keeps it locked for the way back', async () => {
    await off('locked', 'racks');
    await off('locked', 'structure');
    const heldBack = (testId: string): boolean =>
      q(testId)!.classList.contains('pointer-events-none');
    expect(heldBack('stock-drawing-group-R1')).toBe(true);
    expect(heldBack('stock-structure-layer')).toBe(true);

    await consult();
    expect(heldBack('stock-drawing-group-R1')).toBe(false);
    expect(heldBack('stock-structure-layer')).toBe(false);
    surface();
    await boxEverything();
    expect(chosenCodes()).toEqual(['R1']);

    press('stock-map-mode-arrange');
    await settle();
    expect(heldBack('stock-drawing-group-R1')).toBe(true);
  });

  it('shows a layer again when a shape is posed, traced or typed on it', async () => {
    await off('shown', 'racks');
    q('stock-shape-rack')!.click();
    await settle();
    expect(layerOn('racks')).toBe(true);

    await off('shown', 'racks');
    press('stock-map-trace');
    await settle();
    press('stock-map-trace-type');
    await settle();
    expect(layerOn('racks')).toBe(true);

    await off('shown', 'zones');
    q('stock-shape-zone')!.click();
    await settle();
    expect(layerOn('zones')).toBe(true);

    await off('shown', 'structure');
    q('stock-structure-tool-wall')!.click();
    await settle();
    expect(layerOn('structure')).toBe(true);
    expect(q('stock-structure-layer')).not.toBeNull();
  });

  it('shows a layer again when the form moves a shape onto it', async () => {
    await off('shown', 'zones');
    q('stock-shape-rack')!.click();
    await settle();
    expect(layerOn('zones')).toBe(false);
    drawingGroup().patchValue({ newLocationKind: 'zone' });
    await settle();
    expect(layerOn('zones')).toBe(true);
  });

  it('shows a layer again when something on it is chosen in the lists or the volume', async () => {
    drawings.set([drawn, second]);
    await settle();
    await off('shown', 'zones');
    q('stock-drawing-Z1')!.click();
    await settle();
    expect(layerOn('zones')).toBe(true);

    await off('shown', 'structure');
    q('stock-structure-row-s1')!.click();
    await settle();
    expect(layerOn('structure')).toBe(true);

    await off('shown', 'zones');
    press('stock-map-view-volume');
    await settle();
    fixture.debugElement.query(By.directive(StockMapVolume)).triggerEventHandler('pick', 'd2');
    await settle();
    press('stock-map-view-plan');
    await settle();
    expect(layerOn('zones')).toBe(true);
  });

  it('shows the layer a search lights, once: switched off again, it stays off', async () => {
    await consult();
    await off('shown', 'racks');
    await search('/?product=p1', vis);
    expect(layerOn('racks')).toBe(true);
    expect(layerOn('zones')).toBe(true);

    await off('shown', 'racks');
    drawings.set([{ ...drawn, version: 2 }]);
    await settle();
    expect(layerOn('racks')).toBe(false);
    press('stock-map-where-l1');
    await settle();
    expect(layerOn('racks')).toBe(true);
    expect(chosenCodes()).toEqual(['R1']);
  });

  it('takes the next press in the list after a group’s drag that ended off its rectangle', async () => {
    await chooseBoth();
    surface();
    const rack = q('stock-drawing-rect-R1') as unknown as Element;
    fire(rack, 'pointerdown', 100, 100);
    fire(document, 'pointermove', 160, 100);
    // Let go off the drawing: the browser sends no click to the rectangle.
    fire(document, 'pointerup', 900, 100);
    await settle();
    expect(chosenCodes().sort()).toEqual(['R1', 'Z1']);

    q('stock-drawing-Z1')!.click();
    await settle();
    expect(chosenCodes()).toEqual(['Z1']);
  });
});
