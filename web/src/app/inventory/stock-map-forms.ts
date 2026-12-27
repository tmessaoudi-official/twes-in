// SPDX-License-Identifier: AGPL-3.0-or-later

import { offeredEstablishments } from '../shared/form/choices/establishment-choices';
import type { FormDescriptor, FormValues } from '../shared/form/form-types';
import { snapAngle, snapMetres, type PlanRectangle } from './stock-map-geometry';
import type { DraftPlace, StructureFacts } from './stock-plan-draft';
import {
  DRAWABLE_STOCK_LOCATION_KINDS,
  type StockDrawingRow,
  type StockFloorInput,
  type StockFloorRow,
  type StockLocationRow,
  type StockLocationKind,
  type StockOptions,
  STRUCTURE_KINDS,
  type StockStructureRow,
  type StockStructureShape,
  type StructureKind,
} from './inventory-types';
import { typedText } from '../shared/form/typed-text';

const FLOOR_FIELDS = 'inventory.plan.floor_fields';
const DRAWING_FIELDS = 'inventory.plan.drawing_fields';
const STRUCTURE_FIELDS = 'inventory.plan.structure_fields';

/** The length the API's column holds, so the box stops where the server would refuse rather than after it. */
const STRUCTURE_NAME_MAX = 120;

/** How many decimals a measurement crosses the wire with, as the API's columns hold them. */
const METRE_DECIMALS = 3;

/** A rectangle a person has just added: big enough to see and to take hold of, on the grid. */
const NEW_WIDTH = 2;
const NEW_DEPTH = 1;
const NEW_HEIGHT = 2;

/** Whole degrees, one circle, in the fifteen-degree steps decision 3 draws in. */
const MAX_ROTATION = 345;

/** A floor of an establishment: which place it is in, what it is called, and which storey it is. */
export function floorForm(options: StockOptions, editing: StockFloorRow | null): FormDescriptor {
  return {
    id: 'stock-floor',
    sections: [
      {
        id: 'floor',
        title: 'inventory.plan.floor_section',
        fields: [
          {
            id: 'establishmentId',
            label: `${FLOOR_FIELDS}.establishmentId`,
            kind: 'select',
            required: true,
            // A floor never moves to another establishment: that is another floor, in another place.
            readOnly: editing !== null,
            options: offeredEstablishments(options.establishments, editing?.establishmentId).map(
              (establishment) => ({
                value: establishment.id,
                label: `${establishment.code} — ${establishment.name}`,
              }),
            ),
          },
          {
            id: 'name',
            label: `${FLOOR_FIELDS}.name`,
            kind: 'text',
            required: true,
            maxLength: 120,
          },
          {
            id: 'level',
            label: `${FLOOR_FIELDS}.level`,
            kind: 'number',
            required: true,
            hint: 'inventory.plan.level_hint',
          },
          // The floor's own size: the board frames and outlines it, so it no longer jumps to fit whatever was last
          // saved, and an empty floor has an edge (docs/SPEC.md § 7, 2026-09-22, findings E and H).
          {
            id: 'widthMetres',
            label: `${FLOOR_FIELDS}.widthMetres`,
            kind: 'decimal',
            required: true,
          },
          {
            id: 'depthMetres',
            label: `${FLOOR_FIELDS}.depthMetres`,
            kind: 'decimal',
            required: true,
          },
        ],
      },
    ],
  };
}

export function floorValues(row: StockFloorRow | null, options: StockOptions): FormValues {
  const offered = offeredEstablishments(options.establishments);
  const only = offered.length === 1 ? (offered[0]?.id ?? '') : '';

  return {
    establishmentId: row?.establishmentId ?? only,
    name: row?.name ?? '',
    level: row?.level ?? 0,
    widthMetres: row?.widthMetres ?? '',
    depthMetres: row?.depthMetres ?? '',
  };
}

/**
 * What the floor form sends. The plan image behind the floor is not on this form, so what the floor already has is
 * carried through rather than cleared: one screen's save must not undo another screen's.
 */
export function floorInput(values: FormValues, editing: StockFloorRow | null): StockFloorInput {
  return {
    establishmentId: text(values['establishmentId']),
    name: text(values['name']),
    level: Math.trunc(Number(values['level'] ?? 0)) || 0,
    widthMetres: text(values['widthMetres']),
    depthMetres: text(values['depthMetres']),
    imageFileId: editing?.imageFileId ?? null,
    imageMetresWide: editing?.imageMetresWide ?? null,
    imageOpacity: editing?.imageOpacity ?? 35,
  };
}

/** Which place a new rectangle is drawn for: one created with it, or one that exists. */
const NEW_PLACE = 'new';
const EXISTING_PLACE = 'existing';

/**
 * One rectangle: which location it is drawn for, and where it sits. A location is drawn in one place, so the ones
 * already drawn, on this floor or on another, are not offered again — except the one being edited, which must stay offered or its own form could
 * not be saved back. A bin is never offered: it is placed in its rack's front view (decision 2). Only the places of
 * the floor's own establishment are offered, since a floor belongs to one.
 *
 * A NEW rectangle draws a new place by default, created with it (the stock map brief § 5.3): a rack posed from the
 * palette is a rack that does not exist yet far more often than one waiting to be drawn. Moving a rectangle never
 * creates a place, so an edited one only offers the picker.
 */
export function drawingForm(
  locations: readonly StockLocationRow[],
  drawings: readonly StockDrawingRow[],
  editing: StockDrawingRow | null,
  floor: Pick<StockFloorRow, 'id' | 'establishmentId'> | null = null,
): FormDescriptor {
  const drawnElsewhere = new Set(
    drawings.filter((drawn) => drawn.id !== editing?.id).map((drawn) => drawn.locationId),
  );
  const offered = locations.filter(
    (location) =>
      DRAWABLE_STOCK_LOCATION_KINDS.includes(location.kind) &&
      !drawnElsewhere.has(location.id) &&
      (floor === null ||
        (location.establishmentId === floor.establishmentId &&
          (location.drawnOnFloorId === null || location.drawnOnFloorId === floor.id))),
  );
  const picker = {
    id: 'locationId',
    label: `${DRAWING_FIELDS}.locationId`,
    kind: 'select' as const,
    required: true,
    span: 2 as const,
    hint: 'inventory.plan.location_hint',
    options: offered.map((location) => ({
      value: location.id,
      label: `${location.code} — ${location.name}`,
    })),
  };
  const isNew = { field: 'origin', oneOf: [NEW_PLACE] };
  const drawnFor =
    editing !== null
      ? [picker]
      : [
          {
            id: 'origin',
            label: `${DRAWING_FIELDS}.origin`,
            kind: 'select' as const,
            required: true,
            span: 2 as const,
            // With every place drawn already, the picker would offer nothing: the new place alone is offered.
            options: [
              { value: NEW_PLACE, label: 'inventory.plan.origin.new' },
              ...(offered.length > 0
                ? [{ value: EXISTING_PLACE, label: 'inventory.plan.origin.existing' }]
                : []),
            ],
          },
          {
            id: 'newLocationKind',
            label: `${DRAWING_FIELDS}.newLocationKind`,
            kind: 'select' as const,
            required: true,
            visibleWhen: isNew,
            options: DRAWABLE_STOCK_LOCATION_KINDS.map((kind) => ({
              value: kind,
              label: `inventory.kinds.${kind}`,
            })),
          },
          {
            id: 'newLocationCode',
            label: `${DRAWING_FIELDS}.newLocationCode`,
            kind: 'text' as const,
            required: true,
            visibleWhen: isNew,
            hint: 'inventory.plan.new_location_hint',
          },
          {
            id: 'newLocationName',
            label: `${DRAWING_FIELDS}.newLocationName`,
            kind: 'text' as const,
            required: true,
            span: 2 as const,
            visibleWhen: isNew,
          },
          { ...picker, visibleWhen: { field: 'origin', oneOf: [EXISTING_PLACE] } },
        ];

  return {
    id: 'stock-drawing',
    sections: [
      {
        id: 'drawn-for',
        title: 'inventory.plan.drawing_section',
        fields: drawnFor,
      },
      {
        id: 'footprint',
        title: 'inventory.plan.footprint_section',
        description: 'inventory.plan.footprint_hint',
        fields: [
          { id: 'x', label: `${DRAWING_FIELDS}.x`, kind: 'decimal', required: true },
          { id: 'y', label: `${DRAWING_FIELDS}.y`, kind: 'decimal', required: true },
          { id: 'width', label: `${DRAWING_FIELDS}.width`, kind: 'decimal', required: true },
          { id: 'depth', label: `${DRAWING_FIELDS}.depth`, kind: 'decimal', required: true },
          { id: 'height', label: `${DRAWING_FIELDS}.height`, kind: 'decimal', required: true },
          {
            id: 'rotation',
            label: `${DRAWING_FIELDS}.rotation`,
            kind: 'number',
            required: true,
            min: 0,
            max: MAX_ROTATION,
            hint: 'inventory.plan.rotation_hint',
          },
        ],
      },
    ],
  };
}

/** The new place a new rectangle proposes: its kind, and the code after the last of that kind. */
export interface NewPlaceProposal {
  kind: StockLocationKind;
  code: string;
}

/** A saved rectangle's form, as the API answered it; a new one's is `newDrawingValues`. */
export function drawingValues(row: StockDrawingRow): FormValues {
  return {
    locationId: row.locationId,
    x: row.x,
    y: row.y,
    width: row.width,
    depth: row.depth,
    rotation: row.rotation,
    height: row.height,
  };
}

/**
 * What a GESTURE writes into the open form — the one road from the plan back into the fields. It is shaped exactly
 * like what the API answered, because the unsaved-change count compares the two: a `1300` written against a saved
 * `1300.000` would read as a change and highlight a field nobody touched.
 *
 * The location is deliberately absent. Dragging a rectangle moves a rack; it never decides which rack it is.
 */
export function rectValues(rect: PlanRectangle): FormValues {
  return { ...footprintValues(rect), rotation: rect.rotation, height: metres(rect.height) };
}

/**
 * Where a rectangle sits and how much floor it takes — and nothing else. It is what a box traced on bare floor
 * decides: an angle and a height are MEASUREMENTS, which decision 3 says are typed rather than dragged, so a trace
 * leaves both at whatever the form offers instead of flattening a new rack to nothing.
 */
export function footprintValues(rect: PlanRectangle): FormValues {
  return {
    x: metres(rect.x),
    y: metres(rect.y),
    width: metres(rect.width),
    depth: metres(rect.depth),
  };
}

/** The fields of a shape's form that measure it, whatever the shape. */
export const MEASURES = ['x', 'y', 'width', 'depth', 'rotation', 'height'] as const;

/**
 * A form's rectangle as it enters the plan: a typed place on the grid and a typed turn in fifteens, as a drag would
 * leave them, so the board shows where « Enregistrer » puts it. The size is a measurement and stays as typed.
 *
 * `standing` is where the shape stood, on the board and as saved: a place or a turn the form still shows as one of
 * those was not typed, so it is taken as it is. A copy made down an aisle and a turned group stand off the grid, and
 * correcting their height must not move them. A field emptied, or holding no number, leaves its measure as it stood:
 * the form says it is wrong, and nothing is drawn at zero meanwhile.
 */
export function typedRect(
  values: FormValues,
  standing: readonly PlanRectangle[] = [],
): PlanRectangle {
  const read = (field: keyof PlanRectangle): number => {
    const typed = values[field];
    const number =
      typed === null || typed === undefined || typed === '' ? Number.NaN : Number(typed);

    return Number.isFinite(number) ? number : (standing[0]?.[field] ?? 0);
  };
  const placed = (field: 'x' | 'y' | 'rotation', snap: (value: number) => number): number => {
    const value = read(field);

    return standing.some((rect) => metres(rect[field]) === metres(value)) ? value : snap(value);
  };

  return {
    x: placed('x', snapMetres),
    y: placed('y', snapMetres),
    width: read('width'),
    depth: read('depth'),
    rotation: placed('rotation', snapAngle),
    height: read('height'),
  };
}

/** What a NEW rectangle's form says it is drawn for: a place created with it, or one that exists. */
export function placeOfValues(values: FormValues): DraftPlace {
  return values['origin'] === EXISTING_PLACE
    ? { locationId: text(values['locationId']) }
    : {
        kind: (text(values['newLocationKind']) || 'rack') as StockLocationKind,
        code: typeof values['newLocationCode'] === 'string' ? values['newLocationCode'] : '',
        name: typeof values['newLocationName'] === 'string' ? values['newLocationName'] : '',
      };
}

/** A new rectangle's form, filled from what the draft holds for it. */
export function newDrawingValues(rect: PlanRectangle, place: DraftPlace): FormValues {
  const drawnFor: FormValues =
    'locationId' in place
      ? {
          origin: EXISTING_PLACE,
          locationId: place.locationId,
          newLocationKind: 'rack',
          newLocationCode: '',
          newLocationName: '',
        }
      : {
          origin: NEW_PLACE,
          locationId: '',
          newLocationKind: place.kind,
          newLocationCode: place.code,
          newLocationName: place.name,
        };

  return { ...drawnFor, ...rectValues(rect) };
}

/** Where a rectangle added without a gesture starts: the floor's corner, at the size a new one is drawn. */
export function newRect(): PlanRectangle {
  return { x: 0, y: 0, width: NEW_WIDTH, depth: NEW_DEPTH, rotation: 0, height: NEW_HEIGHT };
}

/** The rectangles of a floor as the drawing works in them: metres as numbers, never the API's strings. */
export function planRectangles(drawings: readonly StockDrawingRow[]): PlanRectangle[] {
  return drawings.map((drawn) => ({
    x: Number(drawn.x),
    y: Number(drawn.y),
    width: Number(drawn.width),
    depth: Number(drawn.depth),
    rotation: drawn.rotation,
    height: Number(drawn.height),
  }));
}

function metres(value: number): string {
  return value.toFixed(METRE_DECIMALS);
}

function text(value: unknown): string {
  return typeof value === 'string' ? typedText(value) : '';
}

/**
 * The codes a repeat will create: the first as it was typed, then its number counted on, keeping the width it was
 * written with so `R01` is followed by `R02` and not by `R2`. It mirrors `DrawStockMap::codes()` so the panel can
 * list what will be made BEFORE it is made — the approved canvas's "Codes à créer" and "Ce qui sera créé".
 *
 * A code with no number to count on from gives nothing back, which is how the panel knows to refuse the gesture
 * rather than offer one the API would answer 422 to.
 */
export function nextCodes(firstCode: string, count: number): string[] {
  const found = /^(.*?)(\d+)$/.exec(typedText(firstCode));
  if (found === null || count < 1) return [];
  const [, stem, number] = found;

  return Array.from(
    { length: count },
    (_, made) =>
      // Padded back to the width it was typed with, and never truncated: R99 is followed by R100.
      `${stem}${String(Number(number) + made).padStart(number.length, '0')}`,
  );
}

/**
 * The code proposed for a new place: the one after the highest-numbered code of the same kind in the establishment,
 * counted on as a repeat counts (`R08` → `R09`). With no place of that kind yet there is nothing to count on from,
 * and the code is the person's to type.
 */
export function proposedCode(
  locations: readonly StockLocationRow[],
  establishmentId: string,
  kind: StockLocationKind,
): string {
  let highest: { code: string; number: number } | null = null;
  for (const location of locations) {
    if (location.establishmentId !== establishmentId || location.kind !== kind) continue;
    const found = /(\d+)$/.exec(location.code);
    if (found === null) continue;
    const number = Number(found[1]);
    if (highest === null || number > highest.number) highest = { code: location.code, number };
  }

  return highest === null ? '' : (nextCodes(highest.code, 2)[1] ?? '');
}

/**
 * The kind of place a ready-made shape of the palette creates: its rack is a rack, and every other shape (a zone,
 * an aisle, a dock) is an area of the floor, which is what a zone is.
 */
export function kindOfShape(shape: string): StockLocationKind {
  return shape === 'rack' ? 'rack' : 'zone';
}

/**
 * A piece of the building: which of the four tools it is, and its footprint. There is deliberately NO location
 * field and never will be — nothing on this layer holds goods, which is the whole reason it is a layer apart.
 *
 * The kind sits in its own section and comes first, because it is the one field that changes what the rectangle
 * MEANS rather than where it is, and because correcting it is the common repair: a doorway traced with the wall
 * tool is right in every measurement and wrong in exactly this one.
 */
export function structureForm(): FormDescriptor {
  return {
    id: 'stock-structure',
    sections: [
      {
        id: 'built-as',
        title: 'inventory.plan.structure_section',
        description: 'inventory.plan.structure_hint',
        fields: [
          {
            id: 'kind',
            label: `${STRUCTURE_FIELDS}.kind`,
            kind: 'select',
            required: true,
            span: 2,
            options: STRUCTURE_KINDS.map((kind) => ({
              value: kind,
              label: `inventory.plan.structure_kinds.${kind}`,
            })),
          },
          // Never required: a store arrives having numbered its own building, and most walls are still just walls.
          {
            id: 'name',
            label: `${STRUCTURE_FIELDS}.name`,
            kind: 'text',
            span: 2,
            maxLength: STRUCTURE_NAME_MAX,
            hint: 'inventory.plan.structure_name_hint',
          },
        ],
      },
      {
        id: 'footprint',
        title: 'inventory.plan.footprint_section',
        description: 'inventory.plan.footprint_hint',
        fields: [
          { id: 'x', label: `${DRAWING_FIELDS}.x`, kind: 'decimal', required: true },
          { id: 'y', label: `${DRAWING_FIELDS}.y`, kind: 'decimal', required: true },
          { id: 'width', label: `${STRUCTURE_FIELDS}.width`, kind: 'decimal', required: true },
          { id: 'depth', label: `${STRUCTURE_FIELDS}.depth`, kind: 'decimal', required: true },
          { id: 'height', label: `${DRAWING_FIELDS}.height`, kind: 'decimal', required: true },
          {
            id: 'rotation',
            label: `${DRAWING_FIELDS}.rotation`,
            kind: 'number',
            required: true,
            min: 0,
            max: MAX_ROTATION,
            hint: 'inventory.plan.rotation_hint',
          },
        ],
      },
    ],
  };
}

/**
 * A piece as it was saved, or a new one at the size THIS company builds at. Nothing here invents a measurement:
 * a tool the company's settings say nothing about opens at zero rather than at a constant written in this file,
 * so a palette that could not be read is visibly empty instead of quietly wrong.
 */
export function structureValues(
  row: StockStructureRow | null,
  tools: readonly StockStructureShape[],
  kind: StructureKind = 'wall',
): FormValues {
  if (row !== null) {
    return {
      kind: row.kind,
      name: row.name,
      x: row.x,
      y: row.y,
      width: row.width,
      depth: row.depth,
      rotation: row.rotation,
      height: row.height,
    };
  }
  const tool = tools.find((one) => one.kind === kind);

  return {
    kind,
    name: '',
    x: metres(0),
    y: metres(0),
    width: metres(tool?.width ?? 0),
    depth: metres(tool?.depth ?? 0),
    rotation: 0,
    height: metres(tool?.height ?? 0),
  };
}

/**
 * What a piece of the building is, out of its form. An unknown kind becomes a wall rather than travelling on: the
 * select is the only way in, so this guards against a future caller, and fails to the one kind always drawable.
 */
export function structureFacts(values: FormValues): StructureFacts {
  const asked = text(values['kind']);

  return {
    kind: STRUCTURE_KINDS.find((kind) => kind === asked) ?? 'wall',
    name: text(values['name']),
  };
}

/** The building of a floor as the drawing works in it: metres as numbers, never the API's strings. */
export function structureRectangles(structures: readonly StockStructureRow[]): PlanRectangle[] {
  return structures.map((piece) => ({
    x: Number(piece.x),
    y: Number(piece.y),
    width: Number(piece.width),
    depth: Number(piece.depth),
    rotation: piece.rotation,
    height: Number(piece.height),
  }));
}
