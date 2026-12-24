// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';
import type { StockDrawingRow, StockLocationRow, StockStructureRow } from './inventory-types';
import type { FieldRefusal } from '../shared/form/field-refusals';
import {
  addDrawing,
  addStructure,
  carriedOver,
  changeCount,
  changesWhatStepDoes,
  emptyDraft,
  erase,
  inverseOf,
  overOwnStep,
  parseDraft,
  placeDrawing,
  placeFor,
  placeStructure,
  type PlanStepLeft,
  rebased,
  shapeRefusals,
  shownDrawings,
  shownFloorSize,
  shownStructures,
  sizeFloor,
  sourceOf,
  stepOf,
} from './stock-plan-draft';

const rack = (id: string, code: string, x: number, version = 1): StockDrawingRow => ({
  id,
  floorId: 'f1',
  locationId: `loc-${id}`,
  locationCode: code,
  locationName: `Rayon ${code}`,
  locationKind: 'rack',
  x: x.toFixed(3),
  y: '2.000',
  width: '4.000',
  depth: '1.500',
  rotation: 0,
  height: '2.000',
  version,
});

const wall: StockStructureRow = {
  id: 'w1',
  floorId: 'f1',
  kind: 'wall',
  name: '',
  x: '3.000',
  y: '8.000',
  width: '8.000',
  depth: '0.250',
  rotation: 0,
  height: '3.000',
  version: 4,
};

const place = (id: string, code: string): StockLocationRow => ({
  id,
  establishmentId: 'e1',
  parentId: null,
  kind: 'rack',
  code,
  name: `Rayon ${code}`,
  isDefault: false,
  childCount: 0,
  movementCount: 0,
  drawnOnFloorId: null,
  version: 1,
});

const A = rack('a', 'R1', 3);
const B = rack('b', 'R2', 10, 3);
const at = (x: number, y = 2) => ({ x, y, width: 4, depth: 1.5, rotation: 0, height: 2 });

describe('the plan draft', () => {
  it('moves the shape it is told, and never another one', () => {
    let draft = placeDrawing(emptyDraft('f1'), 'a', at(5), A);
    draft = placeDrawing(draft, 'b', at(10, 6), B);

    const shown = shownDrawings(draft, [A, B], []);

    expect(shown.find((one) => one.id === 'a')).toMatchObject({ x: '5.000', y: '2.000' });
    expect(shown.find((one) => one.id === 'b')).toMatchObject({ x: '10.000', y: '6.000' });
    expect(changeCount(draft)).toBe(2);
  });

  it('keeps every shape changed while another one is worked on', () => {
    let draft = placeStructure(emptyDraft('f1'), 'w1', { ...at(4, 9), depth: 0.25 }, wall);
    draft = placeDrawing(draft, 'a', at(1), A);

    expect(shownStructures(draft, [wall])[0]).toMatchObject({ x: '4.000', y: '9.000' });
    expect(shownDrawings(draft, [A], [])[0]).toMatchObject({ x: '1.000' });
    expect(changeCount(draft)).toBe(2);
  });

  it('forgets a shape put back exactly where it was saved', () => {
    let draft = placeDrawing(emptyDraft('f1'), 'a', at(5), A);
    draft = placeDrawing(draft, 'a', at(3), A);

    expect(changeCount(draft)).toBe(0);
  });

  it('keeps the version read when the shape was first changed, not a later one', () => {
    let draft = placeDrawing(emptyDraft('f1'), 'b', at(11), B);
    draft = placeDrawing(draft, 'b', at(12), { ...B, version: 9 });

    expect(stepOf(draft, [B]).step.moves).toEqual([
      expect.objectContaining({ drawingId: 'b', x: '12.000', version: 3 }),
    ]);
  });

  it('draws new shapes under keys of their own, and forgets one erased before it was saved', () => {
    const first = addDrawing(emptyDraft('f1'), at(1, 1), {
      kind: 'rack',
      code: 'R9',
      name: 'Neuf',
    });
    const second = addStructure(
      first.draft,
      { ...at(0, 0), depth: 0.2 },
      { kind: 'door', name: '' },
    );

    expect(first.key).not.toBe(second.key);
    expect(shownDrawings(second.draft, [], []).map((one) => one.locationCode)).toEqual(['R9']);
    expect(shownStructures(second.draft, []).map((one) => one.kind)).toEqual(['door']);

    const gone = erase(second.draft, [first.key], [], []);
    expect(shownDrawings(gone, [], [])).toEqual([]);
    expect(changeCount(gone)).toBe(1);
  });

  it('erases saved shapes on the version read, the place itself untouched', () => {
    let draft = placeDrawing(emptyDraft('f1'), 'b', at(13), B);
    draft = erase(draft, ['b', 'w1'], [A, B], [wall]);

    expect(shownDrawings(draft, [A, B], []).map((one) => one.id)).toEqual(['a']);
    expect(shownStructures(draft, [wall])).toEqual([]);
    const { step } = stepOf(draft, [A, B]);
    expect(step.erasures).toEqual([{ drawingId: 'b', version: 3 }]);
    expect(step.moves).toEqual([]);
    expect(step.structureErasures).toEqual([{ structureId: 'w1', version: 4 }]);
    // An erased shape takes no more gestures: its rectangle is gone from the board.
    expect(placeDrawing(draft, 'b', at(1), B)).toBe(draft);
  });

  it('sends a move its place only when the place changed', () => {
    const draft = placeDrawing(emptyDraft('f1'), 'a', at(3), A, 'loc-other');
    const shown = shownDrawings(draft, [A], [place('loc-other', 'Z1')]);

    expect(shown[0]).toMatchObject({ locationId: 'loc-other', locationCode: 'Z1' });
    expect(stepOf(draft, [A]).step.moves).toEqual([
      expect.objectContaining({ drawingId: 'a', locationId: 'loc-other' }),
    ]);
    expect(
      stepOf(placeDrawing(emptyDraft('f1'), 'a', at(4), A), [A]).step.moves[0],
    ).not.toHaveProperty('locationId');
  });

  it('lays the draft out as one step, and finds the shape a refusal names', () => {
    let draft = placeStructure(emptyDraft('f1'), 'w1', { ...at(3, 8), depth: 0.25 }, wall, {
      kind: 'wall',
      name: 'Fond',
    });
    const drawn = addDrawing(draft, at(1, 1), { locationId: 'loc-free' });
    const made = addDrawing(drawn.draft, at(6, 6), { kind: 'zone', code: ' Z2 ', name: 'Quai' });
    draft = placeFor(made.draft, made.key, { kind: 'zone', code: ' Z3 ', name: 'Quai' });

    const { step, sources } = stepOf(draft, [A]);

    expect(step.draws).toEqual([expect.objectContaining({ locationId: 'loc-free', x: '1.000' })]);
    expect(step.newPlaces).toEqual([
      expect.objectContaining({ kind: 'zone', code: 'Z3', name: 'Quai' }),
    ]);
    expect(step.structureMoves).toEqual([
      expect.objectContaining({ structureId: 'w1', name: 'Fond', version: 4, depth: '0.250' }),
    ]);
    expect(sourceOf(sources, 'newPlaces[0].code: This code is taken.')).toBe(made.key);
    expect(sourceOf(sources, 'draws[0].locationId: …')).toBe(drawn.key);
    expect(sourceOf(sources, 'structureMoves[0].x: …')).toBe('w1');
    expect(sourceOf(sources, 'Something else.')).toBeNull();
  });

  it('says each refusal of the refused entry under the field of the editor it opens', () => {
    const refusals: readonly FieldRefusal[] = [
      { field: 'newPlaces[0].code', reason: 'invalid_text', params: { max: 20 } },
      { field: 'newPlaces[0].x', reason: 'leaves_the_floor', params: {} },
      { field: 'newPlaces[1].code', reason: 'invalid_text', params: { max: 20 } },
      { field: 'structureBuilds[0].width', reason: 'above_zero', params: {} },
      { field: 'floor.widthMetres', reason: 'above_zero', params: {} },
    ];

    // A new place's code, name and kind are the drawing editor's new location fields; its rectangle's are its own.
    expect(shapeRefusals(refusals, 'newPlaces[0].code')).toEqual([
      { field: 'newLocationCode', reason: 'invalid_text', params: { max: 20 } },
      { field: 'x', reason: 'leaves_the_floor', params: {} },
    ]);
    expect(shapeRefusals(refusals, 'structureBuilds[0].width')).toEqual([
      { field: 'width', reason: 'above_zero', params: {} },
    ]);
    expect(shapeRefusals(refusals, 'floor.widthMetres')).toEqual([]);
    expect(shapeRefusals(refusals, null)).toEqual([]);
  });

  it('builds the step that puts a saved one back', () => {
    let draft = placeDrawing(emptyDraft('f1'), 'a', at(5), A);
    draft = erase(draft, ['b'], [A, B], []);
    draft = placeStructure(draft, 'w1', { ...at(4, 8), depth: 0.25 }, wall);
    draft = addDrawing(draft, at(1, 1), { kind: 'rack', code: 'R9', name: 'Neuf' }).draft;
    draft = addStructure(draft, at(0, 0), { kind: 'post', name: '' }).draft;
    const { step } = stepOf(draft, [A, B]);

    const back = inverseOf(
      step,
      { draws: [], newPlaces: [{ drawingId: 'd9', locationId: 'l9' }], structureBuilds: ['s9'] },
      [A, B],
      [wall],
      [
        { ...A, x: '5.000', version: 2 },
        { ...rack('d9', 'R9', 1), version: 1 },
      ],
      [
        { ...wall, version: 5 },
        { ...wall, id: 's9', kind: 'post', version: 1 },
      ],
    );

    expect(back.step.moves).toEqual([
      expect.objectContaining({ drawingId: 'a', x: '3.000', version: 2 }),
    ]);
    expect(back.step.draws).toEqual([
      expect.objectContaining({ locationId: 'loc-b', x: '10.000' }),
    ]);
    expect(back.step.erasures).toEqual([{ drawingId: 'd9', version: 1 }]);
    expect(back.step.structureMoves).toEqual([
      expect.objectContaining({ structureId: 'w1', x: '3.000', version: 5 }),
    ]);
    expect(back.step.structureErasures).toEqual([{ structureId: 's9', version: 1 }]);
    expect(back.createdPlaces).toEqual(['l9']);
  });

  it('lets go what someone else saved or removed since, and keeps the rest', () => {
    let draft = placeDrawing(emptyDraft('f1'), 'a', at(5), A);
    draft = placeDrawing(draft, 'b', at(12), B);
    draft = placeStructure(draft, 'w1', { ...at(4, 8), depth: 0.25 }, wall);
    draft = addDrawing(draft, at(1, 1), { locationId: 'loc-gone' }).draft;
    draft = addDrawing(draft, at(2, 2), { locationId: 'loc-free' }).draft;
    draft = addDrawing(draft, at(3, 3), { locationId: 'loc-upstairs' }).draft;

    const { draft: kept, dropped } = rebased(
      draft,
      [A, { ...B, version: 4 }],
      [],
      [place('loc-free', 'R7'), { ...place('loc-upstairs', 'R8'), drawnOnFloorId: 'f2' }],
    );

    expect(dropped).toBe(4);
    expect(Object.keys(kept.drawings)).toEqual(['a']);
    expect(kept.structures).toEqual({});
    expect(kept.newDrawings.map((one) => one.place)).toEqual([{ locationId: 'loc-free' }]);
  });

  it('counts nothing of its own as saved elsewhere: a place not picked yet, one it erases, one it gives another place', () => {
    let draft = erase(emptyDraft('f1'), ['a'], [A, B], []);
    draft = placeDrawing(draft, 'b', at(10), B, 'loc-free');
    draft = addDrawing(draft, at(1, 1), { locationId: '' }).draft;
    draft = addDrawing(draft, at(2, 2), { locationId: 'loc-a' }).draft;
    draft = addDrawing(draft, at(3, 3), { locationId: 'loc-b' }).draft;
    const places = [place('loc-a', 'R1'), place('loc-b', 'R2'), place('loc-free', 'R7')];

    const again = rebased(draft, [A, B], [], places);
    expect(again.dropped).toBe(0);
    expect(again.draft).toEqual(draft);

    // Saved by somebody else since, the two rectangles are theirs again, and their places are taken.
    const since = rebased(
      draft,
      [
        { ...A, version: 9 },
        { ...B, version: 9 },
      ],
      [],
      places,
    );
    expect(since.dropped).toBe(4);
    expect(since.draft.newDrawings.map((one) => one.place)).toEqual([{ locationId: '' }]);
  });

  it('widens and lengthens the floor in the same step, on the version read, and forgets a size put back', () => {
    const floor = { widthMetres: '20.000', depthMetres: '12.000', version: 6 };
    let draft = sizeFloor(emptyDraft('f1'), { width: 24, depth: 15.5 }, floor);

    expect(changeCount(draft)).toBe(1);
    expect(shownFloorSize(draft, floor)).toEqual({ width: 24, depth: 15.5 });
    expect(stepOf(draft, []).step.floor).toEqual({
      widthMetres: '24.000',
      depthMetres: '15.500',
      version: 6,
    });
    // A later read of the floor does not move the version the size stands on.
    draft = sizeFloor(draft, { width: 25, depth: 15.5 }, { ...floor, version: 7 });
    expect(stepOf(draft, []).step.floor?.version).toBe(6);

    const back = inverseOf(
      stepOf(draft, []).step,
      { draws: [], newPlaces: [], structureBuilds: [] },
      [],
      [],
      [],
      [],
      {
        before: floor,
        version: 8,
      },
    );
    expect(back.step.floor).toEqual({ widthMetres: '20.000', depthMetres: '12.000', version: 8 });

    expect(changeCount(sizeFloor(draft, { width: 20, depth: 12 }, floor))).toBe(0);
    expect(stepOf(emptyDraft('f1'), []).step).not.toHaveProperty('floor');
    expect(rebased(draft, [], [], [], { ...floor, version: 7 }).dropped).toBe(1);
    expect(parseDraft(JSON.stringify(draft), 'f1')).toEqual(draft);
  });

  /** A gesture already lands on the grid; a group turned about its centre lands off it, and must keep its spacing. */
  it('sends each rectangle where the draft holds it, never rounded one by one', () => {
    let draft = placeDrawing(emptyDraft('f1'), 'a', { ...at(2.844), y: 3.288, rotation: 15 }, A);
    draft = placeDrawing(draft, 'b', { ...at(8.156), y: 4.712, rotation: 15 }, B);

    expect(stepOf(draft, [A, B]).step.moves).toEqual([
      expect.objectContaining({ drawingId: 'a', x: '2.844', y: '3.288', rotation: 15 }),
      expect.objectContaining({ drawingId: 'b', x: '8.156', y: '4.712', rotation: 15 }),
    ]);
  });

  it('reads back only a well-formed draft of the same floor', () => {
    const draft = placeDrawing(emptyDraft('f1'), 'a', at(5), A);
    const text = JSON.stringify(draft);

    expect(parseDraft(text, 'f1')).toEqual(draft);
    expect(parseDraft(text, 'f2')).toBeNull();
    expect(parseDraft('not json', 'f1')).toBeNull();
    expect(parseDraft(null, 'f1')).toBeNull();
    expect(
      parseDraft(JSON.stringify({ ...draft, drawings: { a: { rect: { x: 'one' } } } }), 'f1'),
    ).toBeNull();
  });

  describe('over a step of its own', () => {
    const rows = [rack('a', 'R1', 2), rack('b', 'R2', 10, 7)];
    const floor = { widthMetres: '20.000', depthMetres: '10.000', version: 3 };
    const before = { drawings: rows, structures: [wall], floor };
    const rectOfRow = (row: { x: string; y: string; width: string; depth: string }) => ({
      x: Number(row.x),
      y: Number(row.y),
      width: Number(row.width),
      depth: Number(row.depth),
      rotation: 0,
      height: 2,
    });
    const at = (x: number) => ({ ...rectOfRow(rows[0]!), x });
    const left = (over: Partial<PlanStepLeft> = {}): PlanStepLeft => ({
      drawings: [rack('a', 'R1', 5, 2), rows[1]!],
      structures: [{ ...wall, name: 'Nord', version: 5 }],
      created: { draws: [], newPlaces: [], structureBuilds: [] },
      floorVersion: null,
      ...over,
    });

    it('is empty once what was sent is saved, and nothing was touched since', () => {
      let sent = placeDrawing(emptyDraft('f1'), 'a', at(5), rows[0]!);
      sent = placeStructure(sent, 'w1', { ...rectOfRow(wall), height: 3 }, wall, {
        kind: 'wall',
        name: 'Nord',
      });
      sent = sizeFloor(sent, { width: 24, depth: 10 }, floor);
      expect(changeCount(sent)).toBe(3);

      const { draft, late } = carriedOver(sent, sent, before, left({ floorVersion: 4 }));
      expect(changeCount(draft)).toBe(0);
      expect(late).toEqual([]);
    });

    it('goes back to where a shape stood when it was put back during the save, on the version left', () => {
      const sent = placeDrawing(emptyDraft('f1'), 'a', at(5), rows[0]!);
      const now = placeDrawing(sent, 'a', at(2), rows[0]!);
      expect(changeCount(now)).toBe(0);

      const { draft } = carriedOver(now, sent, before, left());
      expect(draft.drawings).toEqual({
        a: { rect: at(2), locationId: 'loc-a', version: 2 },
      });
    });

    it('erases what was erased during the save, saved or new, on the version left', () => {
      const added = addDrawing(
        placeStructure(
          placeDrawing(emptyDraft('f1'), 'a', at(5), rows[0]!),
          'w1',
          { ...rectOfRow(wall), height: 3 },
          wall,
          { kind: 'wall', name: 'Nord' },
        ),
        at(14),
        { kind: 'rack', code: 'R3', name: 'Rayon R3' },
      );
      const sent = added.draft;
      const now = erase(sent, ['a', added.key, 'b', 'w1'], rows, [wall]);
      const { draft, ids } = carriedOver(
        now,
        sent,
        before,
        left({
          drawings: [rack('a', 'R1', 5, 2), rows[1]!, rack('c', 'R3', 14)],
          created: {
            draws: [],
            newPlaces: [{ drawingId: 'c', locationId: 'loc-c' }],
            structureBuilds: [],
          },
        }),
      );

      expect(ids).toEqual(new Map([[added.key, 'c']]));
      expect(draft.erasedDrawings).toEqual({ a: 2, b: 7, c: 1 });
      expect(draft.erasedStructures).toEqual({ w1: 5 });
      expect(draft.newDrawings).toEqual([]);
      expect(draft.drawings).toEqual({});
    });

    it('keeps a new piece of the building renamed during the save under the id it was given', () => {
      const made = addStructure(emptyDraft('f1'), at(1), { kind: 'post', name: '' });
      const now = placeStructure(made.draft, made.key, at(1), null, { kind: 'post', name: 'P1' });
      const posted = { ...wall, id: 'p9', kind: 'post' as const, version: 1 };
      const { draft } = carriedOver(
        now,
        made.draft,
        before,
        left({
          structures: [wall, posted],
          created: { draws: [], newPlaces: [], structureBuilds: ['p9'] },
        }),
      );

      expect(draft.newStructures).toEqual([]);
      expect(draft.structures).toEqual({
        p9: { rect: at(1), kind: 'post', name: 'P1', version: 1 },
      });
    });

    it('keeps the floor pulled again during the save on the version left', () => {
      const sent = sizeFloor(emptyDraft('f1'), { width: 24, depth: 10 }, floor);
      const now = sizeFloor(sent, { width: 26, depth: 10 }, floor);
      const { draft } = carriedOver(now, sent, before, left({ floorVersion: 4 }));
      expect(draft.floor).toEqual({ width: 26, depth: 10, version: 4 });

      const back = sizeFloor(sent, { width: 20, depth: 10 }, floor);
      expect(back.floor).toBeNull();
      expect(carriedOver(back, sent, before, left({ floorVersion: 4 })).draft.floor).toEqual({
        width: 20,
        depth: 10,
        version: 4,
      });
    });

    it('is seen to change what a step does only on the shapes, the places and the floor that step names', () => {
      const step = stepOf(placeDrawing(emptyDraft('f1'), 'a', at(5), rows[0]!), rows).step;
      expect(changesWhatStepDoes(emptyDraft('f1'), step)).toBe(false);
      expect(changesWhatStepDoes(placeDrawing(emptyDraft('f1'), 'b', at(5), rows[1]!), step)).toBe(
        false,
      );
      expect(changesWhatStepDoes(erase(emptyDraft('f1'), ['a'], rows, []), step)).toBe(true);

      const redraws = {
        ...stepOf(emptyDraft('f1'), rows).step,
        draws: [{ locationId: 'loc-a', ...step.moves[0]! }],
      };
      const drawnAgain = addDrawing(emptyDraft('f1'), at(1), { locationId: 'loc-a' }).draft;
      expect(changesWhatStepDoes(drawnAgain, redraws)).toBe(true);

      const pulled = sizeFloor(emptyDraft('f1'), { width: 26, depth: 10 }, floor);
      expect(changesWhatStepDoes(pulled, step)).toBe(false);
      expect(changesWhatStepDoes(pulled, stepOf(pulled, rows).step)).toBe(true);
    });

    it('goes on from the version its own step left, and lets go what that step took off', () => {
      const step = {
        ...stepOf(placeDrawing(emptyDraft('f1'), 'a', at(5), rows[0]!), rows).step,
        erasures: [{ drawingId: 'b', version: 7 }],
      };
      let draft = placeDrawing(emptyDraft('f1'), 'a', at(6), rows[0]!);
      draft = placeDrawing(draft, 'b', at(12), rows[1]!);

      expect(overOwnStep(draft, step, left()).drawings).toEqual({
        a: { rect: at(6), locationId: 'loc-a', version: 2 },
      });
      // Begun on somebody else's version: left as it is, for the save to refuse.
      const older = placeDrawing(emptyDraft('f1'), 'a', at(6), { ...rows[0]!, version: 9 });
      expect(overOwnStep(older, step, left()).drawings['a']?.version).toBe(9);
    });
  });
});
