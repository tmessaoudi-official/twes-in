// SPDX-License-Identifier: AGPL-3.0-or-later

import type { SaidEffect } from '../shared/effects/effects';
import type { ImportJobEnd, ImportJobKind, ImportJobStatus } from '../shared/import/import-jobs';

/** Why the API refused a request outright, as the import screen translates it under `import.errors.*`. */
export type ImportError =
  | 'network'
  | 'not_found'
  | 'file_too_large'
  | 'step_up_required'
  | 'invalid'
  | 'import_undone'
  | 'import_final'
  // Stock others stand on since, where the company refuses such an undo whole (import.undo_stock_conflict).
  | 'import_stock_stands'
  // A job the worker ended without running the file: the person may no longer import there, or its run broke.
  | ImportJobEnd
  // A job followed from the address, its file no longer here: proved, the person sends the file again.
  | 'step_up_resend'
  // A job followed from the address that the API no longer keeps.
  | 'job_forgotten';

export {
  IMPORT_JOB_ENDS,
  IMPORT_JOB_KIND,
  type ImportJobEnd,
  type ImportJobKind,
  type ImportJobStatus,
} from '../shared/import/import-jobs';

/** A file sent to be imported or previewed, or an import taken back, as the worker left it. */
export interface ImportJob {
  readonly id: string;
  readonly kind: ImportJobKind;
  readonly subject: string;
  readonly status: ImportJobStatus;
  /** Why it ended as it did, for an end with no report. */
  readonly reason: string | null;
  /** What came of a file's rows, once done. */
  readonly report: ImportReport | null;
  /** Why the file was refused whole, for a refused file. */
  readonly refusal: ImportRefusal | null;
  /** What an undo did, once done. */
  readonly undone: ImportUndone | null;
  /** Where stock others stand on since keeps an undo refused (`import_stock_stands`), each as « reference (place) ». */
  readonly stands: string | null;
  /** What the work did beyond its subject, said by whoever saw it end. */
  readonly effects: readonly SaidEffect[];
}

/** How a file is read: only new things, or new things and the ones already there. */
export type ImportMode = 'create' | 'upsert';

/** What a CSV's bytes are written in, as the API names it; a workbook has none. */
export type TextEncoding = 'utf-8' | 'windows-1252' | 'windows-1256' | 'utf-16';

/** The encodings a person may choose for a CSV, in the order the screen offers them. */
export const TEXT_ENCODINGS: readonly TextEncoding[] = [
  'utf-8',
  'windows-1252',
  'windows-1256',
  'utf-16',
];

/** How a CSV writes its decimals: either mark, guessed, or one named, the other then setting thousands apart. */
export type DecimalMark = 'auto' | 'point' | 'comma';

/** The decimal marks a person may choose for a CSV, in the order the screen offers them. */
export const DECIMAL_MARKS: readonly DecimalMark[] = ['auto', 'point', 'comma'];

/** The order a CSV writes a day's parts in. */
export type DayOrder = 'day_first' | 'month_first' | 'year_first';

/** The day orders a person may choose for a CSV, in the order the screen offers them. */
export const DAY_ORDERS: readonly DayOrder[] = ['day_first', 'month_first', 'year_first'];

/** How one CSV writes its numbers and days, chosen for it starting from the company's own. */
export interface ImportNotation {
  decimalMark: DecimalMark;
  dayOrder: DayOrder;
}

/** A file refused WHOLE, before any row ran: its reason, and whatever that reason names. */
export interface ImportRefusal {
  reason:
    // The file did not arrive whole, or no file was sent.
    | 'not_received'
    // A value only the screen builds (the mode, an encoding, a switch, a choice, the pairing) the import does not offer.
    | 'unknown_choice'
    | 'unreadable'
    | 'empty'
    | 'unknown_columns'
    | 'duplicate_columns'
    | 'missing_columns'
    | 'too_many_rows'
    | 'invalid_pairing'
    | 'unreadable_encoding'
    // A file imported before and not taken back, where the company refuses the same file twice (import.repeat_file).
    | 'already_imported'
    // A workbook part declaring a document type, refused before anything parses it.
    | 'xml_doctype';
  /** The columns the reason names, empty when it names none. */
  columns: readonly string[];
  /** The row cap, for `too_many_rows`. */
  limit: number | null;
  /** What a CSV was read as; null for a workbook. */
  encoding: TextEncoding | null;
}

/**
 * Where one of the file's own headings goes: a column of the subject, or nowhere (`''`), the column set aside. A file
 * written in the shop's own words is read once it is paired, and the pairing is kept with the import that used it.
 */
export interface ImportPairing {
  /** The heading as the file writes it. */
  heading: string;
  /** The column it is read as, or `''` for a column not imported. */
  column: string;
}

/** One column of the file, described as the person filling it in reads it. */
export interface ImportColumn {
  key: string;
  required: boolean;
  /** A key of this screen's catalogue; null when `label` carries the words already. */
  headingKey: string | null;
  /** The heading already in the person's words; null when `headingKey` is set. */
  label: string | null;
  example: string | null;
  noteKey: string | null;
}

/**
 * A choice the file offers for one run, off unless ticked: « Recompter »; or, given answers, one of them, the first
 * unless another is chosen: « Prix TTC impossible à atteindre ».
 */
export interface ImportSwitch {
  key: string;
  /** A key of this screen's catalogue. */
  labelKey: string;
  /** A key of this screen's catalogue saying when to tick it. */
  noteKey: string | null;
  /** Its answers; none for a tick. */
  choices: readonly ImportSwitchChoice[];
  /** Whether a tick starts ticked, as the company set it; false for a choice. */
  ticked: boolean;
  /** The answer a choice starts on, the company's else its first; null for a tick. */
  answer: string | null;
}

/** One answer of a switch that is a choice. */
export interface ImportSwitchChoice {
  key: string;
  /** A key of this screen's catalogue. */
  labelKey: string;
}

/** What one subject's file holds, for one company: its columns, what a row is found again by, and the row cap. */
export interface ImportGuide {
  subject: string;
  /** The columns a row is found again by — a number, a reference, or a pair such as a product and its location. */
  identity: readonly string[];
  /** Whether a row already known is changed; false for a file that only adds, where updating is not offered. */
  updates: boolean;
  maxRows: number;
  columns: readonly ImportColumn[];
  switches: readonly ImportSwitch[];
  /** How the last file imported here had its headings paired, offered again for the next one. */
  lastPairing: readonly ImportPairing[];
  /** Whether the company offers its last pairing again (« Paramètres »); off, none is, and the screen says why. */
  reusesLastPairing: boolean;
  /** The encoding the company reads its CSV files in, which the screen starts at; null for one found on the file. */
  csvEncoding: TextEncoding | null;
  /** How the company's CSV files write numbers and days, which the screen starts one file's choice at. */
  notation: ImportNotation;
}

/** One row the file asked for and the rules refused. */
export interface ImportRejection {
  line: number;
  column: string | null;
  /** A stable reason, translated as `import.rejections.<code>`; `message` is the fallback for one we do not know. */
  code: string;
  params: Record<string, string | number>;
  message: string;
}

/** What a row imported was noted for, such as the reference its new product was given; it never stops the file. */
export interface ImportNote {
  line: number;
  column: string | null;
  /** A stable code, translated as `import.notes.<code>`. */
  code: string;
  params: Record<string, string | number>;
}

/** One cell a row found again changes, as the file writes it: an empty value is one the record did not hold. */
export interface ImportChange {
  line: number;
  column: string;
  before: string;
  after: string;
}

/** What a run did, or would do: a preview is the same run rolled back. */
export interface ImportReport {
  committed: boolean;
  /** The import kept, which « Annuler cet import » takes back; null for a preview or a file not kept. */
  run: string | null;
  /** The file's own line numbers, its empty lines counted. */
  created: readonly number[];
  /** The lines found again whose record changes. */
  updated: readonly number[];
  /** The lines found again whose record the row leaves as it is. */
  unchanged: readonly number[];
  rejected: readonly ImportRejection[];
  /** What each line updated changes, cell by cell, in the order of the columns. */
  changes: readonly ImportChange[];
  notes: readonly ImportNote[];
  /** When this very file was last imported into the subject; null when it never was. */
  alreadyImportedAt: string | null;
  /** What a CSV was read as, found on the file or chosen; null for a workbook. */
  encoding: TextEncoding | null;
}

/** The kind the API says an import kept, taken back or put back as (`RunImport::RUN_KIND`). */
export const IMPORT_RUN_KIND = 'import_run';

/** One import of the last day into a subject the person may write, as « Imports récents » lists it. */
export interface ImportRunSummary {
  id: string;
  /** The subject as its path writes it: `customers`, `opening-stock`. */
  subject: string;
  /** ISO moments. */
  at: string;
  /** Who ran it; null for an account gone since. */
  by: string | null;
  created: number;
  updated: number;
  undoableUntil: string;
  /** When it was taken back; null while it stands. */
  undoneAt: string | null;
}

/** A record an import created and its undo left, with what names it now. */
export interface ImportKeptRecord {
  id: string;
  label: string;
  uses: readonly { table: string; column: string; count: number }[];
}

/**
 * What « Annuler cet import » did. The records nothing used went to « Récemment supprimés » under `removal`; the stock
 * the file brought was taken back where nothing moved since; what the file changed was put back as it was, but where
 * it changed since.
 */
export interface ImportUndone {
  /** The bin's entry, which puts it all back; null when the file created no record that could go. */
  removal: string | null;
  removed: readonly { id: string; label: string }[];
  kept: readonly ImportKeptRecord[];
  /** Rows that are no record of their own (a product's link to a vendor) left with why, `vendor_has_code`. */
  rowsKept: readonly { label: string; reason: string }[];
  stockTakenBack: readonly { reference: string; location: string; quantity: string }[];
  /** Why stock stayed: `counted_since`, `below_zero` or `product_merged`. */
  stockKept: readonly { reference: string; location: string; reason: string }[];
  /** The products whose cost the goods had moved, which stays as the file left it, by reference. */
  costsKept: readonly string[];
  updated: number;
  /** The records whose values the file changed, put back as they were. */
  changesPutBack: readonly string[];
  /**
   * A change left as the file made it, and why: `changed_since`, `gone` (no column), `refused` (the old value is no
   * longer accepted) or `not_put_back` (a column the undo does not write back). These lists are empty for a file
   * imported before its changes were kept, whose `updated` records stay as changed.
   */
  changesKept: readonly { label: string; column: string | null; reason: string }[];
  /** What a value put back leads to, noted as the file's own report notes it (`import.notes.<code>`). */
  changesNoted: readonly {
    label: string;
    column: string;
    code: string;
    params: Record<string, string | number>;
  }[];
}
