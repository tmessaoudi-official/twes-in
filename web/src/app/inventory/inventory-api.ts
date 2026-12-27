// SPDX-License-Identifier: AGPL-3.0-or-later

import { isRecordChanged } from '../shared/errors/record-changed';
import { HttpClient, HttpContext, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { inject, Injectable, Injector } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import type {
  ApiCompaniesCompanyIdstockLevelsGetCollectionResponse,
  LocationHomeLocationHomeRead,
  ApiCompaniesCompanyIdstockMovementsGetCollectionResponse,
  RepeatStockDrawingRepeatStockDrawingReadStockDrawingReadValidationRepeatStockDrawingWrite as RepeatStockDrawingRepeatStockDrawingReadStockDrawingRead,
  RepeatStockDrawingRepeatStockDrawingWriteValidationRepeatStockDrawingWrite as RepeatStockDrawingRepeatStockDrawingWrite,
  StockDrawingChangesStockDrawingChangesReadStockDrawingReadValidationStockDrawingChangesWrite as StockDrawingChangesStockDrawingChangesReadStockDrawingRead,
  StockDrawingChangesStockDrawingChangesWriteValidationStockDrawingChangesWrite as StockDrawingChangesStockDrawingChangesWrite,
  StockDrawingStockDrawingRead,
  StockHoldingStockHoldingRead,
  StockFloorStockFloorRead,
  StockFloorStockFloorWriteValidationStockFloorWriteStockFloorCreate as StockFloorStockFloorWrite,
  StockFloorStockFloorWriteRecordReviseValidationStockFloorWriteRecordRevise as StockFloorStockFloorRevise,
  StockLevelJsonldStockLevelRead,
  StockMovementJsonldStockMovementRead,
  StockLocationStockLocationRead,
  StockLocationStockLocationWriteValidationStockLocationWrite as StockLocationStockLocationWrite,
  StockLocationStockLocationWriteRecordReviseValidationStockLocationWriteRecordRevise as StockLocationStockLocationRevise,
  StockMovementStockMovementReadValidationStockMovementWrite as StockMovementStockMovementRead,
  StockMovementStockMovementWriteValidationStockMovementWrite as StockMovementStockMovementWrite,
  StockValuationStockValuationRead,
  StockOptionsStockOptionsRead,
  StockStructureStockStructureRead,
  StockProductPickStockProductPickRead,
  StockVendorPickStockVendorPickRead,
  StockWhereaboutStockWhereaboutRead,
  StockReceiptStockReceiptReadValidationStockReceiptWrite as StockReceiptStockReceiptRead,
  StockCountStockCountReadValidationStockCountWrite as StockCountStockCountRead,
  StockCountStockCountWriteValidationStockCountWrite as StockCountStockCountWrite,
  StockReceiptStockReceiptWriteValidationStockReceiptWrite as StockReceiptStockReceiptWrite,
  ReceiptCostCorrectionReceiptCostCorrectionWriteValidationReceiptCostCorrectionWrite,
  ReceiptCostHistoryReceiptCostHistoryRead,
  ReceiptCostReceiptCostRead,
  StockOnHandStockOnHandRead,
  StockCountContextStockCountContextRead,
  ReceiptCostEntryReceiptCostEntryWriteValidationReceiptCostEntryWrite as ReceiptCostEntryWrite,
  StockLossAttachmentStockLossAttachmentRead,
  StockMoveFailureStockMoveFailureRead,
  StockLotStockLotDateValidationStockLotDate as StockLotStockLotDate,
  StockLotStockLotRead,
} from '../api/types.gen';
import { type ExportFormat, exportAddress } from '../shared/list/export-address';
import { apiRangeKey } from '../shared/list/list-filters';
import type { ListPage } from '../shared/list/list-types';
import { type PickAsked, pickRows, idQuestions } from '../shared/form/pick-api';
import {
  type CostBasis,
  type CountContext,
  type InventoryError,
  type LocationHomeRow,
  type Whereabouts,
  type StockDrawingRow,
  type StructureKind,
  type StockStructureRow,
  type StockRepeatInput,
  type StockFloorInput,
  type StockFloorRow,
  STOCK_LOCATION_KINDS,
  STRUCTURE_KINDS,
  STOCK_MOVEMENT_KINDS,
  STOCK_LOSS_REASONS,
  STOCK_SOURCE_TYPES,
  TAKE_BACK_REFUSALS,
  type StockLevelRow,
  type StockLocationInput,
  type StockLocationRow,
  type StockMovementInput,
  type StockCountInput,
  type StockReceiptInput,
  type StockMovementRow,
  type StockLossFile,
  type StockMoveFailureRow,
  API_DECIMALS,
  type StockOptions,
  type StockProductOption,
  type StockVendorOption,
  type ReceiptCostHistory,
  type ReceiptCostView,
  type StockMovementSearch,
  type StockSearch,
  type StockOnHand,
  type StockValuation,
  type StockPlanSaved,
  StockLotRow,
} from './inventory-types';
import { SILENT } from '../shared/feedback/activity-interceptor';
import { restoreRefusalsIn } from '../shared/files/restore-refusals-api';
import type { PlanStep } from './stock-plan-draft';
import { refusedFor } from '../shared/errors/said-already';
import { type FieldRefusal, refusalsIn, WHOLE_REQUEST } from '../shared/form/field-refusals';
import { formRefusalsIn } from '../shared/form/form-refusals-api';
import { typedText } from '../shared/form/typed-text';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';

/** Thrown when the API refuses; carries the code the UI translates. */
export class InventoryRefused extends Error {
  /**
   * The entry of a step the API named in its refusal (`newPlaces[1].code`), when it named one; and each field a form's
   * save was refused on, for the form to say it under that field.
   */
  constructor(
    readonly code: InventoryError | UnknownRefusal,
    readonly entry: string | null = null,
    readonly refusals: readonly FieldRefusal[] = [],
  ) {
    super(codeText(code));
  }
}

/** The HTTP edge of the inventory feature: the only code here that knows endpoints and generated types. */
@Injectable({ providedIn: 'root' })
export class InventoryApi {
  private readonly http = inject(HttpClient);
  private readonly injector = inject(Injector);

  async options(companyId: string): Promise<StockOptions> {
    return this.guard(async () =>
      toOptions(
        await firstValueFrom(
          this.http.get<StockOptionsStockOptionsRead>(path(companyId, 'stock-options')),
        ),
      ),
    );
  }

  /**
   * The few stocked products a person means, or — given ids — exactly the ones a movement already names, whether or
   * not stock is still kept of them. The catalogue is never read whole (docs/SPEC.md § 7, 2026-09-17, ruling 3).
   */
  async pickProducts(companyId: string, asked: PickAsked): Promise<StockProductOption[]> {
    return this.guard(async () => {
      const rows = await pickRows<StockProductPickStockProductPickRead>(
        this.http,
        `${path(companyId, 'stock-options')}/products`,
        asked,
      );
      return rows.map((product) => ({
        id: product.id ?? '',
        reference: product.reference,
        name: product.name,
        unitCode: product.unitCode,
        unitDecimals: product.unitDecimals,
        homeLocationId: product.homeLocationId ?? null,
        tracking: product.tracking ?? 'none',
      }));
    });
  }

  /**
   * What the establishment's shelves hold of the products a document's lines name, for those whose stock is kept; the
   * main establishment's when none is named. Asked in the background while lines are typed, so it shows no activity.
   */
  async onHand(
    companyId: string,
    establishmentId: string | null,
    productIds: readonly string[],
  ): Promise<StockOnHand[]> {
    if (productIds.length === 0) return [];
    return this.guard(async () => {
      // Every product the lines name is answered: a longer document is asked in several questions.
      const answers = [];
      for (const ids of idQuestions(productIds)) {
        let params = new HttpParams();
        for (const id of ids) params = params.append('ids[]', id);
        if (establishmentId !== null) params = params.set('establishmentId', establishmentId);
        const answer = await firstValueFrom(
          this.http.get<StockOnHandStockOnHandRead>(`${path(companyId, 'stock-options')}/on-hand`, {
            params,
            context: new HttpContext().set(SILENT, true),
          }),
        );
        answers.push(answer.items ?? []);
      }
      return answers.flat().map((item) => ({
        productId: item.productId,
        unitId: item.unitId,
        onHand: item.onHand,
      }));
    });
  }

  /**
   * What a count of these products would change, asked in the background while a count is typed or scanned, so it
   * shows no activity. One question names `IDS_PER_QUESTION` products at most; a longer sheet is asked in parts.
   */
  async countContexts(companyId: string, productIds: readonly string[]): Promise<CountContext[]> {
    const asked = [...new Set(productIds)];
    const answers: CountContext[] = [];
    for (const question of idQuestions(asked)) {
      answers.push(
        ...(await this.guard(async () => {
          let params = new HttpParams();
          for (const id of question) {
            params = params.append('productIds[]', id);
          }
          const answer = await firstValueFrom(
            this.http.get<StockCountContextStockCountContextRead>(
              `${path(companyId, 'stock-counts')}/context`,
              { params, context: new HttpContext().set(SILENT, true) },
            ),
          );
          return answer.items.map((item) => ({
            productId: item.productId,
            places: item.places.map((place) => ({
              locationId: place.locationId,
              lotCode: place.lotCode,
              quantity: place.quantity,
            })),
            homeLocationIds: [...item.homeLocationIds],
          }));
        })),
      );
    }
    return answers;
  }

  /**
   * The few vendors a person means, or — given ids — exactly the ones a movement names. A person without the right to
   * receive stock is answered 404 and reads as none; the book is never read whole.
   */
  async pickVendors(companyId: string, asked: PickAsked): Promise<StockVendorOption[]> {
    return this.guard(async () => {
      const rows = await pickRows<StockVendorPickStockVendorPickRead>(
        this.http,
        `${path(companyId, 'stock-options')}/vendors`,
        asked,
      );
      return rows.map((vendor) => ({
        id: vendor.id ?? '',
        number: vendor.number,
        name: vendor.name,
      }));
    });
  }

  /**
   * What a receipt of the product would do to its cost, before it is saved: a quantity or a cost that is not typed yet
   * is simply left out of the question. A person who may not read costs is answered 404, which reads as no answer.
   */
  async receiptCost(
    companyId: string,
    productId: string,
    quantity: string,
    unitCost: string,
  ): Promise<ReceiptCostView> {
    return this.guard(async () => {
      let params = new HttpParams().set('productId', productId);
      if (quantity !== '') params = params.set('quantity', quantity);
      if (unitCost !== '') params = params.set('unitCost', unitCost);
      const cost = await firstValueFrom(
        this.http.get<ReceiptCostReceiptCostRead>(
          `${path(companyId, 'stock-options')}/receipt-cost`,
          {
            params,
          },
        ),
      );
      return {
        mode: cost.mode ?? 'suggest',
        costNow: cost.costNow ?? null,
        average: cost.average ?? null,
        lastCost: cost.lastCost ?? null,
        lastAt: cost.lastAt ?? null,
      };
    });
  }

  /** The stock moves of a delivery note, invoice or credit note that failed and wait to be moved again. */
  async failedMoves(companyId: string, documentId: string): Promise<StockMoveFailureRow[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<StockMoveFailureStockMoveFailureRead[]>(
            path(companyId, 'stock-move-failures'),
            {
              params: new HttpParams().set('document', documentId),
            },
          ),
        )
      ).map(toMoveFailure),
    );
  }

  /** Moves a failed move again; true when the stock moved and the failure is gone, false when it failed again. */
  async replayMove(companyId: string, failureId: string): Promise<boolean> {
    return this.guard(
      async () =>
        (
          await firstValueFrom(
            this.http.post<StockMoveFailureStockMoveFailureRead>(
              `${path(companyId, 'stock-move-failures', failureId)}/replay`,
              null,
            ),
          )
        ).settled === true,
    );
  }

  /** Says a failed move settled without moving anything, the stock having been set right otherwise. */
  async settleMove(companyId: string, failureId: string): Promise<void> {
    await this.guard(async () => {
      await firstValueFrom(this.http.delete(path(companyId, 'stock-move-failures', failureId)));
    });
  }

  /** One page of the stock the company holds, grouped, searched, narrowed and sorted by the API. */
  async levels(companyId: string, search: StockSearch): Promise<ListPage<StockLevelRow>> {
    return this.guard(async () => {
      const page = await firstValueFrom(
        this.http.get<ApiCompaniesCompanyIdstockLevelsGetCollectionResponse>(
          path(companyId, 'stock-levels'),
          { headers: { Accept: 'application/ld+json' }, params: toSearchParams(search) },
        ),
      );
      if (page.totalItems === undefined) throw new Error('A page of stock came without its total.');
      return { rows: page.member.map(toLevel), total: page.totalItems };
    });
  }

  /** The goods whose home is this place or a place under it, for the stock map's « Ce qu'il y a ici ». */
  async locationHomes(companyId: string, locationId: string): Promise<LocationHomeRow[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<LocationHomeLocationHomeRead[]>(
            `${path(companyId, 'stock-locations', locationId)}/homes`,
          ),
        )
      ).map((raw) => ({
        productId: raw.productId ?? '',
        productReference: raw.productReference ?? '',
        productName: raw.productName ?? '',
        locationId: raw.locationId ?? '',
        locationCode: raw.locationCode ?? '',
        main: raw.main ?? false,
      })),
    );
  }

  /**
   * Where goods are, as the map lights them: one answer per product that is somewhere, in the order asked. A product
   * found nowhere answers no row, so it is absent here and the caller, which knows what it asked for, says so. A list
   * longer than one question names is asked in questions of `IDS_PER_QUESTION`, one after the other.
   */
  async whereabouts(companyId: string, productIds: readonly string[]): Promise<Whereabouts[]> {
    if (productIds.length === 0) return [];
    return this.guard(async () => {
      const raw: StockWhereaboutStockWhereaboutRead[] = [];
      for (const question of idQuestions(productIds)) {
        let params = new HttpParams();
        for (const id of question) params = params.append('productId[]', id);
        raw.push(
          ...(await firstValueFrom(
            this.http.get<StockWhereaboutStockWhereaboutRead[]>(
              path(companyId, 'stock-whereabouts'),
              {
                params,
              },
            ),
          )),
        );
      }
      const found = new Map<string, Whereabouts>();
      for (const row of raw) {
        const product = found.get(row.productId) ?? {
          productId: row.productId,
          productReference: row.productReference,
          productName: row.productName,
          unitName: row.unitName,
          unitDecimals: row.unitDecimals,
          rows: [],
        };
        found.set(row.productId, {
          ...product,
          rows: [
            ...product.rows,
            {
              floorId: row.floorId ?? null,
              locationId: row.locationId ?? null,
              locationCode: row.locationCode ?? null,
              locationName: row.locationName ?? null,
              quantity: row.quantity,
              lines: row.lines.map((line) => ({
                locationId: line.locationId,
                locationCode: line.locationCode,
                locationName: line.locationName,
                quantity: line.quantity,
              })),
            },
          ],
        });
      }
      return [...found.values()];
    });
  }

  /** Every location of the company; reading them gives each establishment its default location. */
  async locations(companyId: string): Promise<StockLocationRow[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<StockLocationStockLocationRead[]>(path(companyId, 'stock-locations')),
        )
      ).map(toLocation),
    );
  }

  /** Where the stock levels the search finds are downloaded as a file, every page of them. */
  exportLevelsUrl(companyId: string, search: StockSearch, format: ExportFormat): string {
    return exportAddress(companyId, 'stock-levels', toSearchParams(search), format);
  }

  /** Where what the stock is worth is downloaded as a file, every product's line as the screen shows it. */
  exportValuationUrl(companyId: string, format: ExportFormat): string {
    return exportAddress(companyId, 'stock-valuation', new HttpParams(), format);
  }

  /** Where the movements the search finds are downloaded as a file, every page of them. */
  exportMovementsUrl(companyId: string, search: StockMovementSearch, format: ExportFormat): string {
    return exportAddress(companyId, 'stock-movements', toMovementParams(search), format);
  }

  /** One page of the company's movements, narrowed, sorted and paged by the API; newest first by default. */
  async movements(
    companyId: string,
    search: StockMovementSearch,
  ): Promise<ListPage<StockMovementRow>> {
    return this.guard(async () => {
      const page = await firstValueFrom(
        this.http.get<ApiCompaniesCompanyIdstockMovementsGetCollectionResponse>(
          path(companyId, 'stock-movements'),
          { headers: { Accept: 'application/ld+json' }, params: toMovementParams(search) },
        ),
      );
      if (page.totalItems === undefined)
        throw new Error('A page of movements came without its total.');
      return { rows: page.member.map(toMovement), total: page.totalItems };
    });
  }

  /** What the stock is worth, per product and in all; needs the right to read what things cost. */
  async valuation(companyId: string): Promise<StockValuation> {
    return this.guard(async () => {
      const raw = await firstValueFrom(
        this.http.get<StockValuationStockValuationRead>(path(companyId, 'stock-valuation')),
      );
      return {
        total: raw.total ?? '0.000',
        estimated: raw.estimated ?? false,
        lines: (raw.lines ?? []).map((line) => ({
          productId: String(line['productId'] ?? ''),
          productReference: String(line['productReference'] ?? ''),
          productName: String(line['productName'] ?? ''),
          unitCode: String(line['unitCode'] ?? ''),
          unitName: String(line['unitName'] ?? ''),
          quantity: String(line['quantity'] ?? '0.000'),
          unitCost: line['unitCost'] == null ? null : String(line['unitCost']),
          value: String(line['value'] ?? '0.000'),
          unvaluedQuantity: String(line['unvaluedQuantity'] ?? '0.000'),
          estimatedQuantity: String(line['estimatedQuantity'] ?? '0.000'),
        })),
      };
    });
  }

  /** 409 when another location of the establishment has the code; 422 naming the field the API refused. */
  async createLocation(companyId: string, input: StockLocationInput): Promise<StockLocationRow> {
    const body: StockLocationStockLocationWrite = { ...input };
    return this.saving(
      async () =>
        toLocation(
          await firstValueFrom(
            this.http.post<StockLocationStockLocationRead>(
              path(companyId, 'stock-locations'),
              body,
            ),
          ),
        ),
      'code_taken',
    );
  }

  async reviseLocation(
    companyId: string,
    id: string,
    input: StockLocationInput,
    version: number | null,
  ): Promise<StockLocationRow> {
    const body: StockLocationStockLocationRevise = { ...input, version };
    return this.saving(
      async () =>
        toLocation(
          await firstValueFrom(
            this.http.put<StockLocationStockLocationRead>(
              path(companyId, 'stock-locations', id),
              body,
            ),
          ),
        ),
      'code_taken',
    );
  }

  /**
   * Deletes a place through the records' one delete, the bin keeping it for the company's undo window; only the plan's
   * « Annuler » calls it, for the places its step had just created. The list's own delete goes through `RecordDeletes`.
   */
  async deleteLocation(companyId: string, id: string): Promise<void> {
    try {
      await firstValueFrom(
        this.http.post(path(companyId, 'record-removals'), {
          subject: 'stock_location',
          ids: [id],
        }),
      );
    } catch (error) {
      throw refusedFor(error, new InventoryRefused(codeOf(error, 'in_use')));
    }
  }

  /** Every floor the company's stock is drawn on, each carrying how many rectangles it already holds. */
  async floors(companyId: string): Promise<StockFloorRow[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<StockFloorStockFloorRead[]>(path(companyId, 'stock-floors')),
        )
      ).map(toFloor),
    );
  }

  /**
   * 409 when another floor of the same establishment is already at that level; 422 naming each field refused, for the
   * floor form to say it there.
   */
  async createFloor(companyId: string, input: StockFloorInput): Promise<StockFloorRow> {
    return this.saving(
      async () =>
        toFloor(
          await firstValueFrom(
            this.http.post<StockFloorStockFloorRead>(
              path(companyId, 'stock-floors'),
              floorBody(input),
            ),
          ),
        ),
      'level_taken',
    );
  }

  /** A floor's name, its level and the plan behind it are one form, so they are one request. */
  async reviseFloor(
    companyId: string,
    id: string,
    input: StockFloorInput,
    version: number | null,
  ): Promise<StockFloorRow> {
    const body: StockFloorStockFloorRevise = { ...floorBody(input), version };
    return this.saving(
      async () =>
        toFloor(
          await firstValueFrom(
            this.http.put<StockFloorStockFloorRead>(path(companyId, 'stock-floors', id), body),
          ),
        ),
      'level_taken',
    );
  }

  /** Lets an expired lot leave after all; a lot still in date is refused. */
  async releaseLot(companyId: string, lotId: string): Promise<void> {
    await this.saving(async () =>
      firstValueFrom(this.http.post(`${path(companyId, 'stock-lots', lotId)}/release`, null)),
    );
  }

  /** The date a lot is used by, put right; null for goods that carry none. In date again, the lot loses its release. */
  async correctLotDate(
    companyId: string,
    lotId: string,
    expiresOn: string | null,
  ): Promise<StockLotRow> {
    const body: StockLotStockLotDate = { expiresOn };
    return this.saving(async () => {
      const lot = await firstValueFrom(
        this.http.put<StockLotStockLotRead>(`${path(companyId, 'stock-lots', lotId)}/use-by`, body),
      );
      return {
        id: lot.id ?? lotId,
        expiresOn: lot.expiresOn ?? null,
        releasedAt: lot.releasedAt ?? null,
      };
    });
  }

  /** What is drawn on one floor. Only bound rectangles come back: an unlabelled one is on no screen. */
  async drawings(companyId: string, floorId: string): Promise<StockDrawingRow[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<StockDrawingStockDrawingRead[]>(
            `${path(companyId, 'stock-floors', floorId)}/drawings`,
          ),
        )
      ).map(toDrawing),
    );
  }

  /** How many products each drawn place of a floor holds, places holding nothing left out. */
  async holdings(companyId: string, floorId: string): Promise<ReadonlyMap<string, number>> {
    return this.guard(
      async () =>
        new Map(
          (
            await firstValueFrom(
              this.http.get<StockHoldingStockHoldingRead[]>(
                `${path(companyId, 'stock-floors', floorId)}/holdings`,
              ),
            )
          ).map((raw) => [raw.locationId ?? '', raw.products ?? 0] as const),
        ),
    );
  }

  /**
   * Repeats a rectangle down an aisle: N more of it AND the stock locations they are, in one call, because it is one
   * decision. It answers what it created, so the screen never has to read the floor back to learn what it had just
   * asked for — a read that would race anyone else drawing on the same plan.
   *
   * A code already taken answers 409 naming it on the first code; a copy stepping off the floor 422 naming the side it
   * left by. Each is said in its own words above the panel.
   */
  async repeatDrawing(
    companyId: string,
    drawingId: string,
    input: StockRepeatInput,
  ): Promise<StockDrawingRow[]> {
    const body: RepeatStockDrawingRepeatStockDrawingWrite = { ...input };

    return this.saving(
      async () =>
        (
          await firstValueFrom(
            this.http.post<RepeatStockDrawingRepeatStockDrawingReadStockDrawingRead>(
              `${path(companyId, 'stock-drawings', drawingId)}/repeat`,
              body,
            ),
          )
        ).drawings?.map(toDrawing) ?? [],
    );
  }

  /**
   * A floor's whole draft in one request: rectangles drawn, moved and undrawn, places created with theirs, the
   * building's pieces and the floor's own size, all of it or none of it. A refusal names the entry it refuses.
   */
  async changePlan(companyId: string, floorId: string, step: PlanStep): Promise<StockPlanSaved> {
    try {
      const body: StockDrawingChangesStockDrawingChangesWrite = step;
      const raw = await firstValueFrom(
        this.http.post<StockDrawingChangesStockDrawingChangesReadStockDrawingRead>(
          `${path(companyId, 'stock-floors', floorId)}/drawing-changes`,
          body,
        ),
      );

      return {
        drawings: raw.drawings?.map(toDrawing) ?? [],
        structures: raw.structures?.map(toStructure) ?? [],
        created: {
          draws: raw.created?.draws ?? [],
          newPlaces: raw.created?.newPlaces ?? [],
          structureBuilds: raw.created?.structureBuilds ?? [],
        },
        floorVersion: raw.floorVersion ?? null,
      };
    } catch (error) {
      // The entry opens the shape it names, and each refusal is said under its field in that shape's editor.
      const refusals = await formRefusalsIn(this.injector, error);
      throw refusedFor(
        error,
        new InventoryRefused(codeOf(error, 'invalid'), refusedEntry(error), refusals),
      );
    }
  }

  /** The building drawn on one floor. It names no location: nothing on this layer holds goods. */
  async structures(companyId: string, floorId: string): Promise<StockStructureRow[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<StockStructureStockStructureRead[]>(
            `${path(companyId, 'stock-floors', floorId)}/structures`,
          ),
        )
      ).map(toStructure),
    );
  }

  /** 422 naming the field refused: a product whose stock is not kept, a quantity finer than its unit. */
  async record(companyId: string, input: StockMovementInput): Promise<StockMovementRow> {
    const body: StockMovementStockMovementWrite = { ...input };
    return this.saving(async () =>
      toMovement(
        await firstValueFrom(
          this.http.post<StockMovementStockMovementRead>(path(companyId, 'stock-movements'), body),
        ),
      ),
    );
  }

  /**
   * One delivery shared over several places, all stored or none: the ids of the movements written, one per place, in
   * the order given. 422 naming the field refused, a place the company does not have or one named twice.
   */
  async receiveSplit(companyId: string, input: StockReceiptInput): Promise<string[]> {
    const body: StockReceiptStockReceiptWrite = {
      ...input,
      parts: input.parts.map((part) => ({ ...part })),
    };
    return this.saving(async () => {
      const receipt = await firstValueFrom(
        this.http.post<StockReceiptStockReceiptRead>(path(companyId, 'stock-receipts'), body),
      );
      return receipt.movementIds ?? [];
    });
  }

  /**
   * What was found at several places, all stored or none: the ids of the counts written, one per place, in the order
   * given. 422 naming the field refused, a place the company does not have, one named twice or a count below nothing.
   */
  async countSplit(companyId: string, input: StockCountInput): Promise<string[]> {
    const body: StockCountStockCountWrite = {
      ...input,
      parts: input.parts.map((part) => ({ ...part })),
    };
    return this.saving(async () => {
      const count = await firstValueFrom(
        this.http.post<StockCountStockCountRead>(path(companyId, 'stock-counts'), body),
      );
      return count.movementIds ?? [];
    });
  }

  /**
   * The cost of a receipt left « à compléter », entered by a cost reader (docs/SPEC.md § 7, audit 2026-10-06 C
   * challenge 9); one whose cost is known already or that was taken back is refused, its reason kept.
   */
  async enterReceiptCost(
    companyId: string,
    movementId: string,
    unitCost: string,
    applyCost: CostBasis | null,
  ): Promise<StockMovementRow> {
    const body: ReceiptCostEntryWrite = { unitCost, ...(applyCost === null ? {} : { applyCost }) };
    return this.saving(async () =>
      toMovement(
        await firstValueFrom(
          this.http.post<StockMovementStockMovementRead>(
            `${path(companyId, 'stock-movements', movementId)}/cost`,
            body,
          ),
        ),
      ),
    );
  }

  /** The unit cost a receipt has and those it replaced, for « Corriger le coût »; read by a cost reader alone. */
  async receiptCostHistory(companyId: string, movementId: string): Promise<ReceiptCostHistory> {
    return this.guard(async () => {
      const held = await firstValueFrom(
        this.http.get<ReceiptCostHistoryReceiptCostHistoryRead>(
          `${path(companyId, 'stock-movements', movementId)}/cost`,
        ),
      );
      return {
        unitCost: held.unitCost ?? null,
        typed: held.typed ?? false,
        typedBy: held.typedBy ?? null,
        corrections: held.corrections ?? [],
      };
    });
  }

  /** The cost of a receipt put right (« Corriger le coût »); refused when the one it replaces is no longer there. */
  async correctReceiptCost(
    companyId: string,
    movementId: string,
    unitCost: string,
    replaces: string | null,
    applyCost: CostBasis | null,
  ): Promise<StockMovementRow> {
    const body: ReceiptCostCorrectionReceiptCostCorrectionWriteValidationReceiptCostCorrectionWrite =
      { unitCost, replaces, ...(applyCost === null ? {} : { applyCost }) };
    return this.saving(async () =>
      toMovement(
        await firstValueFrom(
          this.http.put<StockMovementStockMovementRead>(
            `${path(companyId, 'stock-movements', movementId)}/cost`,
            body,
          ),
        ),
      ),
    );
  }

  /**
   * A movement taken back by its opposite (« Annuler ce mouvement »): the reversal it records. A refusal keeps the
   * reason the API gave it (`reversed`, `counted_since`, …), which the screen says as it is.
   */
  async takeBackMovement(companyId: string, movementId: string): Promise<StockMovementRow> {
    try {
      return toMovement(
        await firstValueFrom(
          this.http.post<StockMovementStockMovementRead>(
            `${path(companyId, 'stock-movements', movementId)}/reversal`,
            null,
          ),
        ),
      );
    } catch (error) {
      const reason =
        error instanceof HttpErrorResponse && error.status === 409
          ? refusalsIn(error.error).find((refusal) => refusal.field === WHOLE_REQUEST)?.reason
          : undefined;
      const code = TAKE_BACK_REFUSALS.find((known) => known === reason) ?? codeOf(error, 'invalid');
      throw refusedFor(error, new InventoryRefused(code));
    }
  }

  /** The files a loss keeps; 404 for a movement that is not one of the company's losses. */
  async lossFiles(companyId: string, movementId: string): Promise<StockLossFile[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<StockLossAttachmentStockLossAttachmentRead[]>(
            lossFilesPath(companyId, movementId),
          ),
        )
      ).map(toLossFile),
    );
  }

  /** A multipart part named `file`; 422 for a file the API does not keep, 413 when the proxy finds it too large. */
  async attachToLoss(companyId: string, movementId: string, file: File): Promise<StockLossFile> {
    const body = new FormData();
    body.append('file', file, file.name);
    try {
      return toLossFile(
        await firstValueFrom(
          this.http.post<StockLossAttachmentStockLossAttachmentRead>(
            lossFilesPath(companyId, movementId),
            body,
          ),
        ),
      );
    } catch (error) {
      // What was refused of the file (empty, too large, of a type not taken, one too many), for the zone to say.
      const refusals = await formRefusalsIn(this.injector, error);
      throw refusedFor(error, new InventoryRefused(fileCodeOf(error), null, refusals));
    }
  }

  async detachFromLoss(companyId: string, movementId: string, fileId: string): Promise<void> {
    await this.guard(async () =>
      firstValueFrom(
        this.http.delete(`${lossFilesPath(companyId, movementId)}/${encodeURIComponent(fileId)}`),
      ),
    );
  }

  /** A file taken off put back where it was: 422 once the loss holds as many files as it may. */
  async restoreToLoss(companyId: string, movementId: string, fileId: string): Promise<void> {
    try {
      await firstValueFrom(
        this.http.post(
          `${lossFilesPath(companyId, movementId)}/${encodeURIComponent(fileId)}/restore`,
          null,
        ),
      );
    } catch (error) {
      throw refusedFor(
        error,
        new InventoryRefused(
          codeOf(error, 'invalid', 'files_full'),
          null,
          await restoreRefusalsIn(this.injector, error),
        ),
      );
    }
  }

  /** Where the browser opens a loss's file: a same-origin address the session cookie reaches. */
  lossFileUrl(companyId: string, movementId: string, fileId: string): string {
    return `${lossFilesPath(companyId, movementId)}/${encodeURIComponent(fileId)}/content`;
  }

  /**
   * A save whose refusals name the fields of its form, with their words opened: a stock location's, a movement's, a
   * receipt or a count over several places, a lot's release or its date.
   */
  private async saving<T>(
    call: () => Promise<T>,
    conflict: InventoryError = 'invalid',
  ): Promise<T> {
    try {
      return await call();
    } catch (error) {
      const refusals = await formRefusalsIn(this.injector, error);
      throw refusedFor(error, new InventoryRefused(codeOf(error, conflict), null, refusals));
    }
  }

  private async guard<T>(
    call: () => Promise<T>,
    conflict: InventoryError = 'invalid',
    invalid: InventoryError = 'invalid',
  ): Promise<T> {
    try {
      return await call();
    } catch (error) {
      throw refusedFor(error, new InventoryRefused(codeOf(error, conflict, invalid)));
    }
  }
}

function toMoveFailure(failure: StockMoveFailureStockMoveFailureRead): StockMoveFailureRow {
  return {
    id: failure.id ?? '',
    move: failure.move ?? 'delivery_note',
    documentId: failure.documentId ?? '',
    number: failure.number ?? '',
    failedAt: failure.failedAt ?? '',
  };
}

function codeOf(
  error: unknown,
  conflict: InventoryError,
  invalid: InventoryError = 'invalid',
): InventoryError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return failureOf(error);
  }
  switch (error.status) {
    case 404:
      return 'not_found';
    case 409:
      // A value another record holds is refused on its field, said there as any refused value is.
      if (isRecordChanged(error.error)) return 'record_changed';
      return refusalsIn(error.error).length > 0 ? 'invalid' : conflict;
    default:
      return unnamedRefusal(error, invalid);
  }
}

/** A file sent up: refused for what it is (422), or found too large before the API saw it (413). */
function fileCodeOf(error: unknown): InventoryError | UnknownRefusal {
  if (error instanceof HttpErrorResponse && error.status === 422) return 'file_refused';
  if (error instanceof HttpErrorResponse && error.status === 413) return 'file_too_large';
  return codeOf(error, 'invalid');
}

const lossFilesPath = (companyId: string, movementId: string): string =>
  `${path(companyId, 'stock-movements', movementId)}/attachments`;

function toLossFile(raw: StockLossAttachmentStockLossAttachmentRead): StockLossFile {
  return {
    id: raw.id ?? '',
    name: raw.name ?? '',
    mime: raw.mime ?? '',
    size: raw.size ?? 0,
    createdAt: raw.createdAt ?? '',
  };
}

/** What a floor shows a plan image at when it says nothing else, matching the API's own default. */
const DEFAULT_PLAN_OPACITY = 35;

const path = (companyId: string, collection: string, id?: string): string =>
  `/api/companies/${encodeURIComponent(companyId)}/${collection}${id === undefined ? '' : `/${encodeURIComponent(id)}`}`;

function toOptions(raw: StockOptionsStockOptionsRead): StockOptions {
  return {
    establishments: (raw.establishments ?? []).map((establishment) => ({ ...establishment })),
    // Metres as numbers, as every other measurement on the plan is: the API holds them as decimal strings.
    planShapes: (raw.planShapes ?? []).map((shape) => ({
      shape: shape.shape,
      width: Number(shape.width),
      depth: Number(shape.depth),
    })),
    // The structure tools carry a height as well, which the palette's shapes have none of: a wall's height is the
    // whole building's until the company says otherwise, while a rack's is a fact somebody measured about it.
    structureShapes: (raw.structureShapes ?? []).map((shape) => ({
      kind: shape.kind as StructureKind,
      width: Number(shape.width),
      depth: Number(shape.depth),
      height: Number(shape.height),
    })),
    // An older API that does not say it scans as it always did: the place of the establishment in hand.
    sharedLocationCode: raw.sharedLocationCode === 'label' ? 'label' : 'in_hand',
  };
}

/** Only what the search asks for: an absent parameter is the API's own default, never an empty one. */
function toSearchParams(search: StockSearch): HttpParams {
  let params = new HttpParams().set('page', search.page).set('itemsPerPage', search.itemsPerPage);
  if (typedText(search.q) !== '') params = params.set('q', typedText(search.q));
  for (const id of search.locationIds) params = params.append('locationId[]', id);
  for (const id of search.establishmentIds) params = params.append('establishmentId[]', id);
  for (const id of search.productIds) params = params.append('productId[]', id);
  if (search.negative !== null) params = params.set('negative', search.negative);
  if (search.expired !== null) params = params.set('expired', search.expired);
  for (const [key, value] of Object.entries(search.intervals)) {
    params = params.set(apiRangeKey(key), value);
  }
  if (search.order !== null)
    params = params.set(`order[${search.order.key}]`, search.order.direction);
  return params;
}

/** Only what the search asks for: an absent parameter is the API's own default, never an empty one. */
function toMovementParams(search: StockMovementSearch): HttpParams {
  let params = new HttpParams().set('page', search.page).set('itemsPerPage', search.itemsPerPage);
  if (typedText(search.q) !== '') params = params.set('q', typedText(search.q));
  for (const id of search.productIds) params = params.append('productId[]', id);
  for (const id of search.locationIds) params = params.append('locationId[]', id);
  for (const kind of search.kinds) params = params.append('kind[]', kind);
  for (const type of search.sourceTypes) params = params.append('sourceType[]', type);
  for (const reason of search.reasons) params = params.append('reason[]', reason);
  if (search.costToComplete !== null) params = params.set('costToComplete', search.costToComplete);
  if (search.withoutStock !== null) params = params.set('withoutStock', search.withoutStock);
  for (const [key, value] of Object.entries(search.intervals)) {
    params = params.set(apiRangeKey(key), value);
  }
  if (search.lot !== null && typedText(search.lot) !== '')
    params = params.set('lot', typedText(search.lot));
  if (search.order !== null)
    params = params.set(`order[${search.order.key}]`, search.order.direction);
  return params;
}

function toLevel(raw: StockLevelJsonldStockLevelRead): StockLevelRow {
  return {
    id: raw.id ?? '',
    productId: raw.productId ?? '',
    productReference: raw.productReference ?? '',
    productName: raw.productName ?? '',
    unitCode: raw.unitCode ?? '',
    unitName: raw.unitName ?? '',
    unitDecimals: raw.unitDecimals ?? API_DECIMALS,
    locationId: raw.locationId ?? '',
    locationCode: raw.locationCode ?? '',
    locationName: raw.locationName ?? '',
    establishmentId: raw.establishmentId ?? '',
    quantity: raw.quantity ?? '0.000',
    lotId: raw.lotId ?? null,
    lotCode: raw.lotCode ?? null,
    lotExpiresOn: raw.lotExpiresOn ?? null,
    lotReleased: raw.lotReleased ?? false,
    mainPhotoId: raw.mainPhotoId ?? null,
  };
}

/** A revision keeps the establishment it was created under; the API ignores the field, the generated type wants it. */
function floorBody(input: StockFloorInput): StockFloorStockFloorWrite {
  return { ...input };
}

function toFloor(raw: StockFloorStockFloorRead): StockFloorRow {
  return {
    id: raw.id ?? '',
    establishmentId: raw.establishmentId ?? '',
    name: raw.name ?? '',
    level: raw.level ?? 0,
    widthMetres: raw.widthMetres ?? null,
    depthMetres: raw.depthMetres ?? null,
    imageFileId: raw.imageFileId ?? null,
    imageMetresWide: raw.imageMetresWide ?? null,
    imageOpacity: raw.imageOpacity ?? DEFAULT_PLAN_OPACITY,
    drawingCount: raw.drawingCount ?? 0,
    // Every read carries it; a 0 would be refused by the API rather than taken for a version.
    version: raw.version ?? 0,
  };
}

/** The entry a 422 names first, as API Platform writes its violations. */
function refusedEntry(error: unknown): string | null {
  if (!(error instanceof HttpErrorResponse) || error.status !== 422) return null;
  const violations: unknown = (error.error as { violations?: unknown } | null)?.violations;
  const first: unknown = Array.isArray(violations) ? violations[0] : null;
  const entry = (first as { propertyPath?: unknown } | null)?.propertyPath;

  return typeof entry === 'string' && entry !== '' ? entry : null;
}

/**
 * A piece of the building, as the screen works in it. An unknown kind falls back to `wall`, the only one that is
 * always drawable: a piece the screen could not name would otherwise disappear off a plan it is really on.
 */
function toStructure(raw: StockStructureStockStructureRead): StockStructureRow {
  return {
    id: raw.id ?? '',
    floorId: raw.floorId ?? '',
    kind: STRUCTURE_KINDS.find((kind) => kind === raw.kind) ?? 'wall',
    name: raw.name ?? '',
    x: raw.x ?? '0.000',
    y: raw.y ?? '0.000',
    width: raw.width ?? '0.000',
    depth: raw.depth ?? '0.000',
    rotation: raw.rotation ?? 0,
    height: raw.height ?? '0.000',
    // Every read carries it; a 0 would be refused by the API rather than taken for a version.
    version: raw.version ?? 0,
  };
}

function toDrawing(raw: StockDrawingStockDrawingRead): StockDrawingRow {
  return {
    id: raw.id ?? '',
    floorId: raw.floorId ?? '',
    locationId: raw.locationId ?? '',
    locationCode: raw.locationCode ?? '',
    locationName: raw.locationName ?? '',
    locationKind: STOCK_LOCATION_KINDS.find((kind) => kind === raw.locationKind) ?? 'zone',
    x: raw.x ?? '0.000',
    y: raw.y ?? '0.000',
    width: raw.width ?? '0.000',
    depth: raw.depth ?? '0.000',
    rotation: raw.rotation ?? 0,
    height: raw.height ?? '0.000',
    // Every read carries it; a 0 would be refused by the API rather than taken for a version.
    version: raw.version ?? 0,
  };
}

function toLocation(raw: StockLocationStockLocationRead): StockLocationRow {
  return {
    id: raw.id ?? '',
    establishmentId: raw.establishmentId ?? '',
    parentId: raw.parentId ?? null,
    kind: STOCK_LOCATION_KINDS.find((kind) => kind === raw.kind) ?? 'zone',
    code: raw.code ?? '',
    name: raw.name ?? '',
    isDefault: raw.isDefault ?? false,
    childCount: raw.childCount ?? 0,
    movementCount: raw.movementCount ?? 0,
    drawnOnFloorId: raw.drawnOnFloorId ?? null,
    // Every read carries it; a 0 would be refused by the API rather than taken for a version.
    version: raw.version ?? 0,
  };
}

function toMovement(
  raw: StockMovementStockMovementRead | StockMovementJsonldStockMovementRead,
): StockMovementRow {
  return {
    id: raw.id ?? '',
    productId: raw.productId ?? '',
    productReference: raw.productReference ?? '',
    productName: raw.productName ?? '',
    unitCode: raw.unitCode ?? '',
    unitDecimals: raw.unitDecimals ?? API_DECIMALS,
    locationId: raw.locationId ?? '',
    locationCode: raw.locationCode ?? '',
    locationName: raw.locationName ?? '',
    kind: STOCK_MOVEMENT_KINDS.find((kind) => kind === raw.kind) ?? 'adjustment',
    quantity: raw.quantity ?? '0.000',
    sourceType: STOCK_SOURCE_TYPES.find((type) => type === raw.sourceType) ?? 'receipt',
    sourceId: raw.sourceId ?? null,
    lotCode: raw.lotCode ?? null,
    reason: STOCK_LOSS_REASONS.find((reason) => reason === raw.reason) ?? null,
    note: raw.note ?? null,
    recordedBy: raw.recordedBy ?? null,
    vendorId: raw.vendorId ?? null,
    vendorName: raw.vendorName ?? null,
    supplierReference: raw.supplierReference ?? null,
    receivedOn: raw.receivedOn ?? null,
    at: raw.at ?? '',
    costTyped: raw.costTyped ?? false,
    costToComplete: raw.costToComplete ?? false,
    withoutStock: raw.withoutStock ?? false,
    attachmentCount: raw.attachmentCount ?? null,
    reversesMovementId: raw.reversesMovementId ?? null,
    reversedById: raw.reversedById ?? null,
    reversible: raw.reversible ?? false,
  };
}
