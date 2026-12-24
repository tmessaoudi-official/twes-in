// SPDX-License-Identifier: AGPL-3.0-or-later

import type { CustomFieldValue } from '../shared/custom-fields/custom-fields-types';
import type { UnknownRefusal, UnreadPart } from '../shared/errors/unknown-refusal';

/** Why the API refused, as the products screens translate it. */
export type ProductsError =
  | 'network'
  | 'not_found'
  | 'reference_taken'
  | 'invalid'
  | 'barcode_taken'
  | 'record_changed'
  | 'settled'
  | 'not_restorable';

/** The reasons the API gives for refusing to settle a price's review, each said by the products' screens. */
export const SETTLE_REFUSALS: readonly ProductsError[] = ['settled', 'not_restorable'];

export type ProductKind = 'goods' | 'service';
export const PRODUCT_KINDS: readonly ProductKind[] = ['goods', 'service'];

/** The families of tax charged on a line; a stamp or a withholding belongs to the document. */
export type LineTaxFamily = 'vat' | 'levy';

/**
 * What « À vérifier » says a product lacks, in the API's order. A reader is told only those the product options list:
 * the cost to a cost reader, the count while stock is kept, the VAT where the company charges it.
 */
export type ProductCheckReason =
  | 'price_missing'
  | 'price_not_reached'
  | 'vendor_missing'
  | 'vat_missing'
  | 'cost_missing'
  | 'barcode_missing'
  | 'category_missing'
  | 'unit_to_confirm'
  | 'to_count';
export const PRODUCT_CHECK_REASONS: readonly ProductCheckReason[] = [
  'price_missing',
  'price_not_reached',
  'vendor_missing',
  'vat_missing',
  'cost_missing',
  'barcode_missing',
  'category_missing',
  'unit_to_confirm',
  'to_count',
];

/** What the API sorts products by. */
export type ProductSortKey = 'reference' | 'name' | 'kind' | 'category' | 'isActive';

/** One page of the products list as the API searches, narrows and sorts it (docs/SPEC.md § 7, lists at scale). */
export interface ProductSearch {
  /** Numbered from 1. */
  page: number;
  itemsPerPage: number;
  /** Words found in the reference or name, or one of its codes spelled whole; empty finds all. */
  q: string;
  /** Any of these, each filter's values OR'd and the filters AND'd (row 197). */
  kinds: readonly ProductKind[];
  trackings: readonly ProductTracking[];
  /** Each with every category under it, which the API adds. */
  categoryIds: readonly string[];
  isActive: boolean | null;
  /** Marked or lacking something (true), neither (false), or either (null). */
  toCheck: boolean | null;
  /** Any of these, OR'd; only reasons the product options list. */
  checkReasons: readonly ProductCheckReason[];
  /** The ends of the price interval, `unitPriceNet.min` and `unitPriceNet.max`, each already a valid decimal. */
  intervals: Readonly<Record<string, string>>;
  order: { key: ProductSortKey; direction: 'asc' | 'desc' } | null;
}

export interface ProductRow {
  id: string;
  /** The version read, which a revision sends back (a later one saved elsewhere refuses it). */
  version: number;
  reference: string;
  name: string;
  description: string | null;
  kind: ProductKind;
  unitId: string;
  /** What that unit is called, though it may be switched off since and in no list of units. */
  unitName: string;
  /** A decimal string at four decimals, "1250.5000". */
  unitPriceNet: string;
  costPrice: string | null;
  /** What one unit sells for taxes included, counted by the API at the currency's decimals; null when its taxes cannot be. */
  unitPriceGross: string | null;
  /**
   * The net price less the cost, and that as a percentage of the price and of the cost (the markup), said only to a
   * cost reader; null without a cost, a percentage also without a price or a cost above nothing.
   */
  margin: string | null;
  marginPercent: string | null;
  markupPercent: string | null;
  categoryId: string | null;
  /** The codes it answers to, unit first; written on their own (`ProductsApi.replaceBarcodes`). */
  barcodes: ProductBarcode[];
  defaultTaxComponentIds: string[];
  isActive: boolean;
  /** Values by the company's custom field keys for products; a retired field's value stays here. */
  customFields: Record<string, CustomFieldValue>;
  /** How its stock is told apart; the API keeps it once stock has moved (docs/SPEC.md § 7, 2026-09-23 02:40). */
  tracking: ProductTracking;
  /** The name it shares with the products that can stand in for it; null when it has none. */
  substitutionGroup: string | null;
  /** The photo shown wherever it is picked or seen (`ProductPhotosApi.url`); null when it has none. */
  mainPhotoId: string | null;
  /** The product kept when this one was merged into it: this one then stays only for what already names it. */
  mergedInto: ProductMergedInto | null;
  /** The margin a receipt's cost moved under the price, until it is settled; null when nothing moved it, or for a non cost reader. */
  priceReview: ProductPriceReview | null;
  /** « À vérifier » as a person set it, with why. */
  toCheck: boolean;
  checkNote: string | null;
  /** A price of nothing meant (a gift, a sample): the price is then not asked for, until it moves. */
  zeroPriceIntended: boolean;
  /** What the product lacks, as the API says it to this reader; never written. */
  checkReasons: ProductCheckReason[];
  /** Who it is bought from, by number: the ids a save sends back, and each one as the product page shows it. */
  vendorIds: string[];
  vendors: ProductVendor[];
}

/** A vendor a product is bought from, as the product names it. */
export interface ProductVendor {
  id: string;
  number: string;
  name: string;
}

/**
 * A price kept while the cost under it moved: the cost it was set against, the cost now, the price, the price that keeps
 * the margin (at the currency's decimals) and the margin before and now, percentages of the price to one decimal.
 */
export interface ProductPriceReview {
  previousCost: string;
  cost: string;
  price: string;
  suggestedPrice: string;
  previousMargin: string;
  margin: string;
  /** The same margins as percentages of the cost; null for a cost of nothing. */
  previousMarkup: string | null;
  markup: string | null;
}

/**
 * What settles a moved margin: the price that keeps it, or the price as it is; or, for a price that followed its cost,
 * the price the move replaced (« Annuler »).
 */
export type PriceReviewDecision = 'adjust' | 'keep' | 'restore';

/** The product a product merged away points at, which lists show in its place. */
export interface ProductMergedInto {
  id: string;
  reference: string;
  name: string;
}

/**
 * What moved a product's cost price: its creation, a person's edit, a stock receipt that applied one or a file; or a
 * past purchase a file brought into the history, which moved nothing.
 */
export type ProductCostSource = 'created' | 'edited' | 'receipt' | 'import' | 'purchase';

/** A past purchase in a product's history: the vendor it was bought from, its day when known, its invoice, how many. */
export interface ProductPastPurchase {
  vendorId: string;
  vendorNumber: string;
  vendorName: string;
  /** `YYYY-MM-DD`; null when the file gave no day that can be. */
  day: string | null;
  invoice: string | null;
  /** Three decimals, below zero for a return. */
  quantity: string | null;
}

/** One change of what a product costs the company, as the history lists it, the newest first. */
export interface ProductCostChangeRow {
  id: string;
  /** The cost before and after, four decimals; null when the product had none, or lost it. */
  oldCost: string | null;
  newCost: string | null;
  source: ProductCostSource;
  /** An instant, ISO. */
  at: string;
  /** For a past purchase, what was bought where; null for a change of the cost. */
  purchase: ProductPastPurchase | null;
}

/** A product that can stand in for another, with what is on hand of it when the person may read stock. */
export interface ProductSubstituteRow {
  id: string;
  reference: string;
  name: string;
  isActive: boolean;
  unitPriceNet: string;
  /** Wherever it is, "12.000"; null when stock cannot be read here. */
  onHand: string | null;
}

/** The longest a substitution group's name may be, as the API keeps it. */
export const SUBSTITUTION_GROUP_MAX = 80;

/** Not at all, by lot, or one piece at a time by its serial number (docs/SPEC.md § 7, 2026-09-22 11:10). */
export type ProductTracking = 'none' | 'lot' | 'serial';
export const PRODUCT_TRACKINGS: readonly ProductTracking[] = ['none', 'lot', 'serial'];

/** A tracking the API named; anything else reads as none, which asks for no lot. */
export function trackingOf(value: string): ProductTracking {
  return PRODUCT_TRACKINGS.find((each) => each === value) ?? 'none';
}

/** A lot or serial as a label carries it: printable characters without space or accent, 40 at most, as the API keeps it. */
export const LOT_CODE_PATTERN = /^[\x21-\x7E]{1,40}$/;
/** The pattern's length, which a field checks on its own to say a code too long as such, kept whole. */
export const LOT_CODE_LENGTH = 40;

/** What a save sends: the main photo is the gallery's to say, never the form's, and the merge only « Fusionner… »'s. */
export type ProductInput = Omit<
  ProductRow,
  | 'id'
  | 'version'
  | 'unitName'
  | 'unitPriceGross'
  | 'margin'
  | 'marginPercent'
  | 'markupPercent'
  | 'barcodes'
  | 'mainPhotoId'
  | 'mergedInto'
  | 'priceReview'
  | 'checkReasons'
  | 'vendorIds'
  | 'vendors'
> & {
  /** Exactly the vendors it is bought from; null keeps them, as a form that did not show them sends. */
  vendorIds: string[] | null;
};

/**
 * What a code stands for (docs/SPEC.md § 7, 2026-09-22 11:05): the piece it is sold by, a pack entering several at
 * once, a supplier's own carton, a code the company printed itself.
 */
export type BarcodeRole = 'unit' | 'pack' | 'supplier' | 'internal';
export const BARCODE_ROLES: readonly BarcodeRole[] = ['unit', 'pack', 'supplier', 'internal'];

/** One of a product's codes on a label: what it enters and what a customer pays for that, taxes included. */
export interface LabelCode {
  code: string;
  role: BarcodeRole;
  quantity: number;
  /** The API's decimal string; null when it comes to more than a document could total. */
  priceGross: string | null;
}

/** A product as a sheet of labels prints it: its name, its reference and every code it holds, by role then code. */
export interface LabelledProduct {
  productId: string;
  reference: string;
  name: string;
  codes: readonly LabelCode[];
}

export interface ProductBarcode {
  role: BarcodeRole;
  /** As printed. */
  code: string;
  /** How many pieces one scan enters: 1 for a unit code, more for a pack. */
  quantity: number;
  /** The supplier who prints it, for a supplier's code only. */
  supplierId: string | null;
}

/** Why a list of codes was refused, and which row of it: the one to put the message under. */
export interface BarcodesRefusal {
  code: ProductsError | UnknownRefusal;
  /** The row at fault, counted from 0 in the list that was sent; null when the API named none. */
  index: number | null;
  /** The field of that row: `code`, `role`, `quantity` or `supplierId`. */
  field: string | null;
  /** For `barcode_taken`, the reference of the product that already answers to the code. */
  heldBy: string | null;
  /** The reason the API gave for that row's field, which `import.rejections.*` words, and that text's values. */
  reason: string | null;
  params: Readonly<Record<string, number | string>>;
}

/** What the codes' tab says: a refusal of its codes, or the vendors a supplier's code is chosen from not read. */
export type BarcodesShown = Omit<BarcodesRefusal, 'code'> & {
  readonly code: ProductsError | UnreadPart | UnknownRefusal;
};

/**
 * What one scan names (docs/SPEC.md § 7, 2026-09-23 00:40): the product, the code it holds and its role, how many
 * pieces the scan enters, and for a GS1 scan the lot, use-by date (ISO) and serial it carried.
 */
export interface ProductScan {
  productId: string;
  reference: string;
  name: string;
  isActive: boolean;
  code: string;
  role: BarcodeRole;
  quantity: number;
  lot: string | null;
  useBy: string | null;
  serial: string | null;
  /** What a customer pays for one unit, net; never the cost. */
  unitPriceNet: string;
  /** What a customer pays for one unit, taxes included, as the company's documents count them. */
  unitPriceGross: string;
  /** What a customer pays for what this code enters (`quantity` units), taxes included; null past what is totalled. */
  priceGross: string | null;
  /** The product's main photo, shown on the scan card; null when it has none. */
  mainPhotoId: string | null;
}

/** The reference a new product would be given, and whether the company takes it when the form opens. */
export interface ReferencePreview {
  reference: string;
  reservedOnOpen: boolean;
}

/** A reference a new product's form took when it opened: the number to send again when its category changes. */
export interface ReferenceReservation {
  reference: string;
  number: number;
}

export interface ProductCategoryRow {
  id: string;
  name: string;
  /** Null at the top of the tree. */
  parentId: string | null;
  productCount: number;
  childCount: number;
  /** Whether its delete is offered, as the API says: never over a product, over a subcategory only where the company takes the links off. */
  offersDelete: boolean;
  /** The version read, which a revision sends back; one saved since answers `record_changed`. */
  version: number;
}

export type ProductCategoryInput = Pick<ProductCategoryRow, 'name' | 'parentId'>;

export interface UnitOption {
  id: string;
  code: string;
  name: string;
  decimals: number;
}

export interface LineTaxOption {
  id: string;
  code: string;
  name: string;
  family: LineTaxFamily;
  /** The company's default rate, ticked on a new product as a line naming no product is charged it. */
  isDefault: boolean;
}

/** What the product form offers: the company's currency, its active units and its active line taxes. */
export interface ProductOptions {
  currency: string;
  currencyScale: number;
  units: UnitOption[];
  taxes: LineTaxOption[];
  /** Those switched off since, which a record may still hold: named and kept, offered to no other. */
  retiredTaxes: LineTaxOption[];
  /** How many photos a product may have, and how large one may be in bytes: the API's parameters. */
  photosPerProduct: number;
  photoMaxBytes: number;
  /** The reasons « À vérifier » may say to this reader in this company, which a list offers to narrow by. */
  checkReasons: ProductCheckReason[];
}

/**
 * A product's reorder point in one establishment (docs/SPEC.md § 7, 2026-09-24 11:40): every establishment of the
 * company is listed, `quantity` null where the product has none, which means no alert there.
 */
export interface ProductReorderPointRow {
  establishmentId: string;
  establishmentCode: string;
  establishmentName: string;
  /** A decimal string with three decimals, in the product's unit; null for none. */
  quantity: string | null;
}

/**
 * Where a product normally lives, one entry per establishment that has one (docs/SPEC.md row 101). It is what a
 * receipt proposes, never a rule: stock may still be put anywhere.
 */
export interface ProductHomeRow {
  id: string;
  establishmentId: string;
  establishmentCode: string;
  establishmentName: string;
  locationId: string;
  locationCode: string;
  locationName: string;
  /** Where it stands in its establishment's order, from 0. */
  position: number;
  /** The first of its establishment: the place a receipt proposes. */
  main: boolean;
}

/**
 * A price counted with its line taxes on one line of `quantity` (a unit, a pack) by the API's calculator, the one
 * every document uses: before tax, the taxes and what a customer pays, each at the currency's scale.
 */
export interface PricePreviewLine {
  quantity: string;
  net: string;
  tax: string;
  total: string;
}
