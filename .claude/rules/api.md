---
paths:
  - "api/**"
---
# API — twes-in

What a session needs while working in `api/`, beside CLAUDE.md, which keeps the process, the licensing
invariants, git, the commands and the lessons that apply before any file is read. A new lesson of this area goes at
the end of § Lessons here; one about writing a test goes to
`.claude/rules/api-tests.md`, which loads when you read a file under `api/tests/` (this file loads then too).

## Where things live

- `scripts/fiscal/fetch-xsd.sh` — the published schemas the fiscal XML tests read (TEJ, Factur-X EN 16931, the CEN's CII),
  fetched anew into the toolchain's temporary directory and pinned (`xsd-sources.tsv`: a git folder's tree id, the TEJ zip's
  SHA-256), never kept here; `make gate-api`, `gate-api-tests` and `test-api` run the suite through it (`WITH_FISCAL_XSD`).
  A source that does not answer is « not run » and its tests skip: a warning on GitHub, a red anywhere else, since the suite's
  run (`tests/parallel.php`, `Support/SkippedTests`) holds every skip to `api/tests/skips-allowed.txt`, empty today; a changed
  schema stops the run.
- The fiscal inventory: a context declares its issued documents, their ledger and what is kept beside them with
  `DeclaresFiscalRecords` in its own `Infrastructure/FiscalInventory/`; `app:fiscal:inventory` (`--company`, `--json`,
  `--summary`) counts them per company, exit 3 when anything fiscal is there; `FiscalInventoryCoverage` reds on a table
  with an issued state, a link to a counted table or a `pdf_file_id` column that no member counts and no reason excuses.
  `app:platform:reset` (`Tenancy/Infrastructure/Console`, on the owner connection, run as the migrate service is) empties
  an installation in place, its schema kept, and refuses with exit 3 anything fiscal: that goes volume-level
  (`twes reset`, `deploy.sh --reset`); `make reset-empty` runs it on development.
- Stored bytes no file row names (a write cut short) are removed by `Files/Infrastructure/Scheduler/RemoveUnnamedBytesEveryHour`
  once older than `app.files.unnamed_removed_after`; `Files/Infrastructure/Doctrine/StoredBytes` reads a company's folder
  against its rows for it and for the `files.stored` data check, the folder of a company removed whole included. A
  test run starts by emptying its own `var/test-files<token>`: the cases' rows are rolled back, their files are not.
- `api/src/Shared/Infrastructure/Scheduler/Schedule.php` — the worker's one Symfony Scheduler schedule (`default`,
  consumed as `scheduler_default` beside `async`); a module adds a task with `#[AsPeriodicTask]` or `#[AsCronTask]` on its
  own service (the reminder run: `Module/Invoices/Infrastructure/Scheduler/`). Every task is idempotent, as one worker is
  assumed but not locked. A pass over independent items (companies, records past their window) keeps their ids, reads each again and
  hands one that fails to `Shared/Application/Pass/PassFailures`, which says it and lets go what it left in the entity manager. An issued document's PDF that could not be stored at issue is stored by `StoreMissingInvoicePdfsEveryQuarterHour` and `StoreMissingDeliveryNotePdfsEveryQuarterHour`, at most `app.documents.pdf_catch_up_batch` a company per pass.
- `api/src/Shared/Infrastructure/Doctrine/HeldLocks/` — `LocksHeldInATransaction`, a DBAL middleware on every connection:
  a row lock or a `pg_advisory_xact_lock` written in SQL throws outside a transaction, as Doctrine's own locks do, since it
  would be let go with its statement. It counts the transactions begun through DBAL, so never open one in raw SQL. A test
  writing through a repository does so in `self::inATransaction(…)` (`Tests/Support/WritesInATransaction`).
- A write decided on a row read before it is refused or decided again when that row moved: `Shared/Infrastructure/Doctrine/Meeting/`
  names the failures two writes meeting give (`TwoWritesMet`, answered « busy » by `BusyListener`, tried again by an import run),
  and an `onFlush` listener that finds what it was decided on changed throws `ChangedMeanwhile`, as Inventory's
  `MovedAsTheProductIs` does for a movement and its product's unit, kind and tracking. A rule on a value no unique index holds
  (a company's name, an open invitation) takes an advisory lock named after it first. Each has its race in `api/tests/Concurrency`.
- Logs (docs/SPEC.md § 7, 2026-09-17): one file per channel and day under `api/var/log` in development; in production
  JSON through `fingers_crossed` into `Shared/Infrastructure/Logging/ChannelStreams`, on STDERR, or one file per
  channel under `LOG_DIRECTORY` when self-hosted, rotated by `infra/self-hosted/logrotate.conf` (its test rotates for
  real). A service picks its channel with `#[WithMonologChannel]`; list them with `bin/console debug:autowiring logger`.
- `api/src/Demo/Infrastructure/Dataset/` — the demo dataset, production code (the demo sandbox writes it too):
  `DemoCatalogue` is the data, `DemoDataset` writes one company through the use cases only, under a moved clock
  (`Timeline` runs dated steps in order), for whoever the caller makes its owner. A new workflow or state belongs in it;
  `DemoFixturesTest` loads it. `api/src/DataFixtures/` is DoctrineFixturesBundle's own place, development only, outside
  the contexts (`LayerDependenciesTest` reds on a context naming it): `DemoCompanies` gives the catalogue to the seeded
  operator with one tester per role (`make fixtures`, `docs/START.md` § 4).
  `DataFixtures/Scale/` is the large-data generator (`make scale-data`, docs/START.md § 4): it clones the demo company's
  invoice graph in SQL, and `ScaleGenerator::unaccounted` fails when a new table reaching that graph is not classified.
- `api/src/<Context>/{Domain,Application,Infrastructure}/` — `Identity` (a change to how an account signs in, thirteen of them (a lock set by wrong guesses among them, and an operator's
  deactivation, reactivation or ending of its sessions, which say what follows rather than ask whether it was you), is mailed to it through `Application/Security/SecurityNotices`, queued in the change's transaction, never switched off), `Tenancy`, `Audit` (the one trail: a class recording an action declares it and where it is recorded, a company's, an account's or either, with `DeclaresAuditActions`, collected into `AuditVocabulary`; the trail refuses an undeclared or misplaced action under kernel.debug, `UndeclaredAuditAction`, and warns in production; an entry holds names, never a value reaching or naming a person or a business: a key of `Application/NamesOnly` (`email`, `phone`, `iban`, `address`, `company`, `customer`, `vendor`) at any depth is refused the same way, `JournalHoldsNamesOnly`, dropped with a warning in production, and refused by the tests' `InMemoryAuditTrail`; `AuditActionWordsTest` holds what a journal shows to the web's `ACTIVITY_ACTIONS` and its words in the `activity` part, both ways; the journal's search finds an entry by the words its page shows in the reader's language, `Application/JournalWords`, and its file by those of the language it was asked in; `ListenedKindsStagedTest` holds every kind a screen listens to, through `reloadOn`, `liveRecord`, `listRecord` or `LiveChanges.on`, to one the API stages, a heard audit action's kind, a `LiveChange` named by a literal or a constant, or the erasure catalogue's, so no screen waits on a kind nothing says), `Inbox` (the notification
  centre behind the `Notifications` port; a `NotificationKind` names its payload's amounts, quantities, days and moments,
  which a mail writes through `Shared/Infrastructure/Mail/MailFigures` in its reader's formats, `Settings/Application/
  ReaderFormats`, and the bell through its `notificationRecord`; `NotificationFieldsTest` reds on a word's field left unnamed; what a later event makes untrue is followed by a notice to those told, read through
  `NotificationsTold`; a queued mail to an account `MailsAnAccount`, so the operators are told by the bell whose it was when the
  worker gives it up, and `UnsentMailsToldTest` reds on one that says nothing), `Fiscal`, `Settings` (the settings engine: declarations collected from every
  `DeclaresSettings` service, the chains of `SettingChain`, `ReadSetting`), `ModuleRegistry` (the catalogue collected from every
  `DeclaresModule` service and the planned ones in `PlannedModules`, `module_state`, `module_interest` (« Me prévenir », told at start by `app:modules:announce-arrivals`, which `infra/api/docker-entrypoint.sh` runs after the migrations), the 404 guard for a switched-off module's resources and plain controllers),
  `CustomFields`, `Files` (the `file` table and the `FileStorage` port on Flysystem, on whichever filesystem
  `FILES_STORAGE` names: `local`, a volume under `FILES_DIRECTORY`, which `api/.env` ships, or `s3`, any
  S3-compatible bucket, which refuses to start without its own variables), `ImportExport` (a module declares an
  import with `DeclaresImport`; `RunImport` reads the file, the guide at `GET .../imports/{subject}` describes its
  columns, and every rejected row carries a `code` and `params` the screen translates, from a refusal's `reason`; a row
  imported may carry notes, `RowNotes`, such as the reference its new product was given, and an undo or its restore says those of the values it writes back; a doubtful cell (an identifier's
  shape or check, an e-mail, a phone, an IBAN, a BIC, a barcode) is set aside by `SetAside` rather than refusing its row: the
  record is written without it and marked « À vérifier » by `Infrastructure/Import/SetAsideMarks` (the `imports` text
  domain, in the language its job was asked in and the company's own words: every writer of a note goes through
  `TextsInForce::for`, held by `CompanyWordingTest`), and the report notes `set_aside` on that cell (a phone kept outside its country's ranges under « Garder et marquer » is noted `phone_kept_to_check`, judged by the use case's own `phoneKept` before the write); a subject offers switches,
  `ImportSwitch`, worded by the screen alone, which may name the company setting it starts from (`$setting`, read by
  `ImportDefaults` for the guide's `ticked` and `answer` and for the run alike, which also gives a CSV the company's
  notation, `Application/Notation/ImportNotation`, the guide's `decimalMark` and `dayOrder`, which a request's own may
  replace for one file; a workbook's cells keep their own) (`ImportColumnsTest` holds every label and note to each language; the
  products file's: `default_taxes`, the line defaults for a new product naming no tax, and `unpriced_inactive`, a new
  product with no price created switched off at 0; its `cost_price_gross` column is a cost with taxes, kept less the
  VAT the company gets back), says what a row names for duplicates, `identityOf`, and what is said once per file, `finished`; a
  committed file is kept as an `ImportRun` under its SHA-256, so the same file is flagged, and the stock it moved
  carries its id: `Inventory/Application/ImportStock` is every file's quantities; a file in the shop's own headings
  is read through `pairing`, a JSON object of heading to column (`''` sets a column aside), which the committed run
  keeps and the guide offers again as `lastPairing`; « Annuler cet import », `Application/Undo/UndoImport`, a job at `POST …/import-runs/{id}/undo-job`, takes back within
  the window the run kept when made (`import_run.undoable_until`; NULL for an older run, which reads the operator's
  `app.records.undoable_for`) and behind a step-up what the run created that nothing uses, as a `RecordRemoval` of kind
  `import` the bin puts back through `RestoreUndoneImport`, the stock it moved through `ImportedStock` (reversals at their
  own cost) and the rows a module wrote through `UndoesImportedRows`, then puts back what a file that replaces a list
  removed (`ImportContext::removed`, kept in `import_run_removal`, handed to the module's `PutsBackImportRemovals`, as
  the product-vendors file's « Remplacer » drops each vendor no row names; a vendor's code it moved to another goes back first, `beforeWhatWasAddedGoes`), saying what cannot come back; « Imports récents » is `GET …/import-runs`; a file sent to `POST …/import-jobs/{subject}` (no import runs inside its request) is kept as an `ImportJob` (its bytes in `import_job_file`, gone once it ends, the job after `app.imports.jobs_kept_for`) and run on the `imports` transport, which the `import-worker` container alone consumes, by `Messenger/RunImportJob` acting for the company through `Tenancy/Infrastructure/Worker/ActingForCompany`, the sender judged again, the step-up proof judged when sent and carried by `Identity/Infrastructure/StepUp/ProofsCarried`; an undo and the bin's restore of what one took, `…/record-removals/{id}/restore-job` (the bin's own `…/restore` answering 404 for it), are jobs too (`ImportJobKind`), and a list's file, `POST …/exports/{subject}.{format}` (a `DeclaresExport`, `AlsoNeeds` when it is made of another module's records too, unknown while either is off; `ExportController`, written by `Application/Export/ExportFiles`, every page read as the list stood at the first, `Shared/Infrastructure/Doctrine/OneMoment`), kept as the job's bytes for its sender alone to fetch at `GET …/export-jobs/{id}/file` (`ExportFileController`, the permissions and the step-up judged again and each fetch audited; a filter the worker refuses, `filter_refused`, is kept whole, `InvalidFilter::report`, and said by the fetch as the ask says it), and a file a module declares the worker makes, `DeclaresMadeFile` collected by `MadeFiles` (a selection of invoices printed, `…/exports/invoices.{pdf,zip}`, `PrintedInvoiceSelection`; the month's TEJ declaration, `…/exports/tej.xml?month=YYYY-MM`, `TejDeclarationFile`, whose own refusal, the payments holding the month back, `ExportRefused::$answer` carries from the worker to the fetch; a report's figures, `…/exports/reports.{csv,xlsx}?report=<key>&…`, `Module/Reports/Infrastructure/Export/ReportFile`, which a person who may not read that report's subject is answered 404 for when asking, when the worker makes it and when fetching, `readable`, written in the language it was asked in, `ImportJob::language`, a report of today reading the day it was asked on), asked for and fetched the same way, the job marked as one (`ImportJob::madeFile`), what stops it said before the proof (`asked`) and again by the worker as `file_refused`, refused at once for what the request can know (`UndoImport::refusing`, `RestoreRecords::refusing`), the same job answered while it waits; what the work said beyond its subject, which no answer carries from a worker, is kept on the job as `X-Effects` says it, `EffectsAnswer::bounded` over `StagedEffects::standing`),
  `Watch` (« À surveiller »: a module declares its live conditions with `DeclaresWatch` in its own
  `Infrastructure/Watch/`, one statement per kind, gated by its module and permission; a core context's subject has no module and is always on, as `Tenancy`'s unsent invitations, marked by `InvitationMailFailed` when the worker gives up, and its contacts to check, `ContactsToCheckWatch` (the profile's and each establishment's, as `StoredContacts::toCheck` judges them, records with no mark of their own); a part counting from the clock rather than the company's day also says when it next changes with nothing written, `ComesDueWithTime`, and the summary's `readAgainIn`, seconds from now, carries the earliest, or the next day, which the web's `WatchFacade` reads again at; `WatchKindsTest` holds every part whose constructor takes the clock to it),
  `Texts` (« Textes »: any text the screens, the mails and the printed documents show, worded otherwise for the installation by
  an operator, then for a company by its owner (`company.texts`), which wins there; `ShippedTexts` is the release's catalogue
  the images carry, the `TextsInForce` port (`OverridingTranslator`, the translator itself) what a mail or a PDF writes, the fiscal texts locked; a changed original is flagged; a wording is stored under the file that shipped its text, and
  `FollowMovedTexts`, `app:texts:follow-moved`, a start step of the api's entrypoint, copies it there after a text moved into a page's part, or as `MovedTexts` says for the API's own, the row it was in left for the release before; `copied_from` tells a copy, which goes once the release before took its row back),
  `Legal` (the legal pages' versions, read by anyone at `GET /api/legal/{page}/{language}`; the shipped drafts are
  `api/resources/legal/<page>.<language>.md`, written at start where a page has none; the operator writes a new
  version and validates the latest through `/api/platform/legal-texts`, from `/platform/legal`; each version keeps the
  hash of the shipped draft it was written beside, so the overview's `draftChanged` tells a release's changed draft,
  read at `…/legal-texts/{page}/{language}/draft`),
  `Tenancy` also holds « Accès du support » (the owner's `SupportGrant`, with what is wrong if they say, which only the operator
  reading it is given, on /platform and in the banner, which also says it when the owner closes it mid-visit; `Application/Support/SupportAccess`, which `CompanyGuard`
  and `PermissionVoter` ask for an operator's read-only way in; `SupportReadOnlyListener`, which refuses anything but a GET
  and every file a controller marked `BulkFile` answers under a grant (`BulkFilesTest`: every action recording
  `export.downloaded` carries the mark), and records each page read),
  `FirstSteps` (« Premiers pas »: a context declares its step with `DeclaresFirstStep` in its own
  `Infrastructure/FirstSteps/`, done worked out from what is there, shown to whoever may do it),
  `DataHealth` (the data checks: a context declares what no constraint states with `DeclaresDataChecks` in its own
  `Infrastructure/DataHealth/`; `RunDataChecks` runs them all, nightly through the worker and as `app:data:check`,
  and tells the operators each check, company and count, never a document's contents),
  `Installation` (what a shop's installation script, `scripts/onprem/twes`, tells through `app:installation:tell`: a release
  out to each company's owners, a failed or rolled-back update, a failing health check or backup to the operators; a line
  it refuses exits 2, which the script drops),
  `Records` (deleting what nothing names, and « Récemment supprimés », which also lists the files taken off a record (a
  receipt, a signed copy, a loss's proof, a photo, the logo): their context declares them with `DeclaresRemovedFiles` in
  its own `Infrastructure/Records/`, naming the record's own restore route, which `RemovedFileRoutesTest` holds every file's
  `*_restore` route to, and `GET …/removed-files` lists them for the window; a context declares what names its records with
  `DeclaresRecordReferences` in its own `Infrastructure/Records/`, which `RecordReferenceCoverage` holds to every column
  that names one; `RemoveRecords` refuses a record in use, takes the rows a reference says belong to it (`owned`: a
  product's codes, photos, places, settings; a row owned through such a row, a line's tax, is declared `below` it and goes
  before it; a link that only sets something up is declared `cleared`, a subcategory's category or a vendor's default
  expense category, a use unless the company's `records.configuration_links`, `Links/ConfigurationLinks`, says « clear »:
  the delete then empties it, said as the effect `records.links_cleared`, and the restore writes it back where it is still
  empty and makes no loop, saying the rest as `records.links_not_restored`), keeps them in `record_removal_row` for `RestoreRecords` for the company's `records.undoable_for`,
  `RecordsUndoSettings` (whole hours, an hour up to the operator's `app.records.undoable_for`, which `/auth/me`'s
  `company.recordsUndoableSeconds` says to every screen through `DurationWords`), stamped when made and as long as another undo still offered may put back rows naming them, `Window/KeepsRemovalsUntil`, a waiting erasure's, never past the operator's, and the
  worker makes them final every quarter hour, letting go the files nothing names any more through the Files context's
  `UnnamedFiles`, which the erasure shares; `Merge/MergeRecords` merges records of a subject that says how, its
  `MergedAway`: an alias stays switched off pointing at the record kept (`merged_into_id`, which `RecordReferenceCoverage`
  requires of its table), records sitting under one another (product and expense categories, stock locations) change their links one request at a time per company and table, `HeldTree`, which a move takes before its row and a merge or a restore before any of theirs; and what an alias names, its group, its category, is no use nor counted, `RecordCatalogue::counted`, a delete emptying that link without a word and its restore writing it back; a removed one goes as a delete does; a merge whose kept record was merged since is undone only after that later one, whichever way its subject goes; a subject that says nothing is not merged; a subject may be only some of its table's rows (`whereColumn`: a document's drafts, an issued one answering
  404) and named through another table (`labelTable`: a draft by its customer), and a kind of them may take a further right (`kindRights`: a credit note's draft `invoice.credit`), deleted, listed in the bin and put back only by whoever holds it; `PreviewMerge`
  says what moves and what stays, and what a module's `MergeEffects` carries beyond the rows (`previewing`: a product's
  stock, its places and, to a cost reader, its worth, or the refusal known whichever is kept, `MergedStockHeld`; a customer's `main_contacts`), and `refusing` says a module's refusal before the proof is asked, read only, `merging` deciding again under the merge's locks; the undo is the removal's restore, a row the merge moved and that was deleted since taken back in its copy (`takeCopiesBack`), so it comes back where it came from, while a row deleted or erased before the merge and put back after it is pointed at the record kept first and noted under that merge, `Merge/FollowMerges`, said as `records.followed_merge`, the records and what the merge moved locked before the refusals read them (`lockMovedDocuments`, `lockMoved`), so a document sent at the same moment counts; every writer takes its locks in one order, a document or what is filed under what goes, then lots, then stock, then the records' own rows, then what else moves (`lockDocumentsToMove` before `MergeEffects::holding`, a record whose save holds its row before the one it names declared `heldFirst()` on its reference, an expense or a product under its category, a vendor's default one, and held so by a merge, its undo and a delete that empties the link, against its own save alone (`FOR NO KEY UPDATE`), never against a receipt naming it, `ErasureStore::hold` the drafts before the stock, `ProductFileStock::hold` before a product's row, `ImportedStock::hold` before an undo's), or PostgreSQL ends one of two that meet; a row moved whole with a value of its own (`MovesOrDrops`) is remembered as it was moved, `record_merge_move.snapshot`, so one changed or taken off the record kept since stays as it was set there, said as `records.merge_values_kept`, and the record merged away finds its own again; what a merge dropped as a twin stands again for the record kept once the undo of another merge into it takes the twin back (`CopiedRows::parting`, `standApart`); a row that links two records each merged, a product's vendor, is put before an undo where the merges still standing would have put it had the one undone never been made (`Merge/CrossedRows`, `DbalCrossedRows`: each row back to the two it first named, then those merges made again; `VendorMergeTest` holds every case of two crossing merges to it); a row a flush newly points at a record merged since it was read is refused busy and sent again (`Shared/Infrastructure/Doctrine/Meeting/NothingUnderAnAlias`; `Records/Infrastructure/Doctrine/NamedRecordsHeld` for a column naming it by its id alone, read from the references declared, one deleted since refused the same; a foreign key's own refusal answers busy too, `TwoWritesMet`), and what is no such column holds its record first: a setting through `Settings/Application/Rules/HoldsSettingRecord`, which every module whose records keep settings implements; what no row carries a module does through
  `MergeEffects`, asking `MergeActor` for a right the merge needs, such as the stock a product held, which
  `Inventory/Application/Merge/CarryMergedStock` carries to the product kept as `merge` movements and back on an undo,
  after which the stock store refuses any movement of the product merged away; a screen naming a vendor merged away
  names the one kept, or the one recorded under `vendors.merged_names_on_screens`, `Vendors/Application/VendorNameSettings`,
  whose key and choices the modules read as constants, while the books keep the vendor recorded; a document's number
  for a party deactivated since its draft follows `document.inactive_party_at_issue`, `Customers/Application/PartyAtIssueSettings`,
  read by the four documents' workflows, never by a credit note; invoicing delivery notes of several customers at once
  follows `delivery_note.mixed_customers_invoicing`, `DeliveryNotes/Application/Invoicing/DeliveryNoteInvoicingSettings`: the
  first note's customer alone, or a draft for each customer and establishment, `InvoiceDeliveryNotes::draftInvoices`
  behind `POST …/invoices/from-delivery-notes/each`, which the check's `invoices` count sends the list to),
  `Demo` (« Essayer la démo »: a visitor with no account claims a `demo_sandbox`, a whole company written by
  `Dataset/DemoDataset` and owned by a throwaway account; the pool is topped up by `KeepSandboxPool`, its builds on the
  `demo` transport, which the `demo-worker` container alone consumes, so no mail waits behind one; `DemoAccountGuard`
  refuses what would make the account a real one (403 `demo_refused`); a mail to a sandbox's owner is kept by
  `CaptureDemoMailListener` for « Courriers de la démo », never sent, and `DemoMailReachTest` names every mail writer;
  every PDF carries the « DÉMO » band, and Factur-X, the TEJ withholding declaration and every export declared
  `ExportForTheBooks` (the accountant's journals and tax summary) are refused; a sandbox goes at sign-out or after `app.demo.idle_ttl`
  away, taken by `TendDemoSandboxesEveryFiveMinutes`; operators' lists and the data checks leave sandboxes out through
  the `DemoCompanies` and `DemoAccounts` ports; `demo.enabled` and `demo.sandboxes_max` are the platform's « Démo » card, `demo.enabled` off by default where `APP_INSTALLATION=onprem` (`compose.onprem.yaml`), on otherwise, and refused at the first read if neither),
  and the modules one level down in `api/src/Module/<Name>/`, the scanner among them (`Module/Scanning`: a phone lent
  to a computer tab as a scanner, `scan_pairing`, the tab's endpoints under its company and the phone's four public ones
  behind its key, named in `UnauthenticatedSweepTest`, which check the module themselves through `ScannerSwitch`), and the reports (`Module/Reports`: a module declares its reports with `DeclaresReport` in its own `Infrastructure/Reports/`, each read with its subject's permission; `RunReport` reads a period against another (`ReportComparison`), a report's `options()` are `ReportOption`s named in its address (the first choice its default; the sales reports' `SalesReportOptions`: the net before each discount, a merged product on its own), read from `ReportContext::$options`, refused by a report not offering one, `ReportRequest` parses the question for the screen and for a report's file, `ReportFile`, a made file at `…/exports/reports.{csv,xlsx}?report=<key>&…`, audited as `report:<key>`; a column's `ReportColumnKind` says how it reads, `Days` a span of days; a row's `ReportDrill` names the list it opens and its filters, or none for its documents; activity leaves out `LoginAudit::PREFIX`'s events), and the orders to vendors (`Module/Purchases`: draft, sent, partly received, received, closed, cancelled, numbered when sent from the `purchase_order` series; a receipt, `GoodsReceipt`, moves the stock through the module's own `StockIntake` port inside the order's transaction, so a line the stock refuses refuses the whole receipt; `ReceivingPlaces` answers where the goods go, `GET …/purchase-orders/{id}/receiving`, with `purchase.receive` alone; a price or a cost is read and written only with `product.cost.read`; what an order comes to is `PurchaseOrderTotals`, which the screen and the printed order share; the printed « Bon de commande », `PrintPurchaseOrder` at `…/purchase-orders/{id}/pdf`, is rendered on request, never stored, printing once sent from what sending kept (`PurchaseOrderPrint`: its language, formats and design, its units' names under `document.names_as_issued` and its design under `document.look_as_issued`, `DocumentFormats::reprintDesign`, which every copy and reprint reads, the design carrying the logo it was sent with, `KeptLogo`, a `logo_file_id` the document names so no erasure or undo takes it, printed by `CompanyLogo::printed`, which reads today's for a document that kept none, as the four documents do, and the wording of its printed labels, `KeptWording`, the `pdf` texts worded otherwise that day (`Texts/Application/PrintedWordings`, the release's locked ones left out), which `TextsInForce::for` prints in place of today's, a label it kept none for as shipped), as a sent quote does, and answered with `product.cost.read` beside `purchase.read`, or, where the company chose `purchase_order.print_for_non_cost_readers` « Imprimé sans prix » (`Application/Printing/PurchaseOrderPrintSettings`), to the others without its prices, totals and vendor codes, marked « Sans prix », each order saying `printable` to its reader; a line keeps the vendor's own code for its product, `OrderProducts::vendorCodes` (its supplier code entering one piece), read again on every draft save and when sent, never typed, and read only with `product.cost.read`) (a module reaches another only through a port it owns in its
  `Application/`, answered in the other's `Infrastructure/<Caller>/`, such as `Inventory/Application/ReceiptCost/ReceiptCosts`;
  `tests/Architecture/ModuleBoundariesTest` reds on another module's class that runs, `AllowedJoinsTest` on another module's
  table its SQL names, but the reports' and watches' reads it lists until the release, S5.72b), `Shared` (docs/SPEC.md § 3
  "Architecture style"; `Shared/Domain/Service/CompanyOwned` marks an entity the `Shared/Infrastructure/Doctrine/CompanyFilter`
  scopes to the company a request acts for, and `tests/Architecture/CompanyColumnTest` requires it; a paged list's provider
  uses `Shared/Infrastructure/ApiPlatform/Payload/Paging`, its repository `ListOrder` and the `SEARCH_TEXT` expression its trigram
  index is built on, and `SearchIndexesTest` names the pair; an editable record's revision sends back its `version`, checked
  through `Shared/Application/RecordVersions` and refused as `/problems/record-changed`, which the web's `isRecordChanged`
  (`shared/errors/`) reads, docs/SPEC.md § 3 « Saving over someone else », `RecordVersionsTest`; a failure an interceptor has said in words is not said again: `RequestState` and the screens that catch for themselves ask `saidAlready` (`shared/errors/said-already.ts`), which reads the answer each feature refusal keeps through `refusedFor`; a write that adds is made once per `Idempotency-Key`, `Shared/Infrastructure/Submissions`, on the routes whose default `Submissions::ROUTE_DEFAULT` is set, which `SubmissionStancesTest` holds every POST to, docs/SPEC.md § 3 « One submission, one write »). Each class sits in the folder of its role (docs/SPEC.md § 3 « Folders by role »; `SourceLayoutTest`
  reds on one out of place or a folder past 25 files; `scripts/refactor/move-classes.py` moves classes and
  `scripts/refactor/layout-oracle.sh` proves the move). Domain: entities with Doctrine attributes, value objects (`Email`), repository interfaces.
  Application: use cases and ports (no framework import; `tests/Architecture/` enforces it). Infrastructure: Doctrine
  repositories, Symfony security (`SecurityUser` snapshot, `UserProvider`, handlers, listeners, `CsrfRequestListener`),
  API Platform resources (`Me`) and the OpenAPI decorator, the console command, the session handler. Every port has one
  adapter and Symfony aliases them (`services.yaml` scans `src/`); policy values are parameters there.
- `api/translations/*.{fr,en,ar}.yaml` — the only strings the API itself emits: the invitation mail (`emails`), fiscal
  labels and mentions (`fiscal`), the « À vérifier » note an import leaves on a record (`imports`), and printed documents (`pdf`, laid out in `api/templates/pdf/`, whose `_document.css.twig` every document shares with the
  built-in layouts and the accent, and rendered by
  Gotenberg). `ApiTranslationParityTest` keeps each pair's keys identical. Everything a person reads in the SPA lives
  in `web/public/i18n/` instead, with its own parity test.

## Gates (`scripts/gates/`)

The gates holding the API and the web together (`effect-kinds.sh`, `typed-emails.sh`, `language-literals.sh`,
`value-direction.sh`, `stored-items.sh`) are listed in `web.md`.

  - `row-defaults.sh` (a raw read never falls back to a value of its own: in a file reading rows straight from the database, `is_numeric($x) ? (int) $x : 0`, `$row['q'] ?? 0` or `\is_array($found) ? $found : []` is refused; read through `Shared/Infrastructure/Doctrine/Rows`, which throws on what the query does not name, or say why with `// row-default: <why>`; a floor of 133 files reading rows)
  - `database-clock.sh` (no query decides on PostgreSQL's `now()` or `CURRENT_DATE` where the application decides on its own `ClockInterface`: the moment goes in as a parameter, or the line says `// database-clock: <why>` (`--` inside SQL), as the health check's queue age does)
  - `app-clock.sh` (its PHP half: no read of the system clock in `api/src`, a bare or relative `new \DateTimeImmutable()`, `time()`, `date()`, `strtotime()`: every moment comes from `ClockInterface`, a domain method taking it as a required parameter, but where the line or the one above says `// system-clock: <why>`, as the session handler and the rate limiter's wait do; every PHP file git tracks under `api/src` is read, one passed over reds with its name)
  - `day-parsing.sh` (a day parsed with a format reads back as written: `createFromFormat('!Y-m-d', '2026-13-45')` rolls into the next year rather than failing, so a written day or moment is read through the one canon, `Shared/Domain/Service/WrittenDay::parsed($text, $format, $zone)`, null for one that does not read back; every other `createFromFormat` and `date_create[_immutable]_from_format` in `api/src` is refused unless its line or the one above says `// day-parse: <why>` (a moment the application wrote), and the helper must still compare; a `new \DateTimeImmutable($day)` is left to the constraint on the property it reads, `Assert\Date` beside a `NotBlank` on a day a request must give and `Shared/Infrastructure/Validation/Day` on one it may leave out, which refuses the empty text the constructor would read as today, held by `OptionalDaysTest`; a floor of 15 read through it)
  - `float-casts.sh` (no `(float)` or `floatval` in `api/src`: money is a decimal string, and a cast that carries none says so on its line with `// float: <why>`)
  - `taken-conflicts.sh` (a value another record holds, a `*Taken`, `AlreadyAMember` or `*Overlap` caught in `api/src`, is refused on its field, `DomainRule::conflict(<field>, …, '<reason>')`, so the form says it under that field, never a bare `ConflictHttpException`, which only the line above the form can say; a number taken while an act gives it out says so with `// taken-conflict: <why>` on the throw's line or the one above; a floor of 42 catches)
  - `unavailable-answers.sh` (a part of the installation that did not do its work while the API answered, the PDF renderer or a file to prepare, says so with its reason, `new Unavailable(<message>, Unavailable::<REASON>)`, `Shared/Infrastructure/ApiPlatform/Output/Unavailable`: 503, a Retry-After and the reason as a refusal of the whole request, which the web's `isUnreachable` reads as the API answering; no bare `ServiceUnavailableHttpException`, thrown or extended, and no response answered 503 by its constant or number in `api/src`, unless its line or the one above says `// unavailable: <why>` (the health checks' verdict, the demo's `demo_busy`, the database out of reach); a controller answering one, itself or through `ScratchFiles`, has `'_api_respond' => true` on its routes, where API Platform words the error with its reason, or is a link the browser follows and says `// unavailable-link: <why>`; a floor of 12 reasoned answers)
  - `fiscal-test-door.sh` (the database keeps an issued invoice, its lines and taxes as issued, and only `fiscal_release_company` lets one go with a company whose keeping time ended or a demo sandbox; a statement trigger refuses a TRUNCATE of invoice, its lines or taxes, the owner's too, while any issued invoice exists; the tests' doors, every `fiscal_guard_test_*` (the release, `PastFiscalGuard::pastFiscalGuard($why, …)`, and the owner's TRUNCATE FiscalGuardTest empties a table through), are made by `api/tests/bootstrap.php` alone, each refusing any database not named `twes_test…`, and named only under `api/tests` and by the scale generator: every file git tracks or would is searched, whatever its extension and wherever it sits, the documents aside)
  - `sort-directions.sh` (every query order in `api/src` and `api/tests` says its direction with PHP's `\SortDirection`, as Doctrine's upgrade notes ask: no 'ASC', 'DESC' or null to `orderBy`, `addOrderBy`, `Expr\OrderBy` or an `#[ORM\OrderBy]` mapping, which Doctrine ORM 3 deprecates, but where the line says `// sort-direction: <why>` (DBAL's builder takes a string); `ListOrder::direction` turns a request's `asc` or `desc` into one; a floor of 129 uses, so losing the largest file of them reds)
  - `order-ties.sh` (no order in `api/src` ends on a moment, `createdAt`, `ends_at`, `at`, `issue_date`, `paidOn`, `date`, `day`, which two rows can share: a query builder chain's last `orderBy`/`addOrderBy` and every `ORDER BY` in a SQL or DQL string, an inner query's on its own, a collection's `#[ORM\OrderBy]` mapping, a `findBy` or `findOneBy`'s order array, written there, and the tie-break handed to `ListOrder::apply`, put the id last, or the line or the one above says `// order-tie: <why>`; a last key put in at run time, a variable or a constant, cannot be read and is refused the same way; a floor of 251 orders read)
  - `refusal-shapes.sh` (a refusal the screen words is a violation with its reason, `DomainRule::refused` or `::conflict`, on the field it names or, for an act sending none such as a file put back, on the whole request, read by the web's `refusalsIn`: no `new JsonResponse([… 'code' => …` in `api/src`, but where its line or the one above says `// refusal-shape: <why>` (TEJ's and Factur-X's refusals carry the list of what stops them); a floor of 159 JSON answers read, under what is left once the `{error}` answers moving to violations have moved)
  - `error-codes.sh` (the second canon: an act or the session's state refused answers `{error: <code>}`, every code declared in `scripts/gates/error-codes.allowed` with what it refuses, `act` or `moving` (a field's refusal on its way to a violation, row S5.38, under a ceiling that only comes down, 0 since every field-like code moved); a constant is resolved, a code made at run time names its codes or its exception class in `// error-codes: <tokens>` on its line or the one above, and the string-backed enum such a class is built from beside it; a declared code nothing answers reds; a floor of 97 answers read, under what is left once the moving ones have moved)
  - `list-limits.sh` (every list a request writes to a class under `ApiPlatform/`, a resource or a body's own, is bounded: `#[ListLimit(…)]`, the operator's `app.list_limits` read through the `ListLimits` port (`document.lines`, 1,000, on every document's lines, and `ManageInvoices` holds a draft built from delivery notes to it), or `Assert\Count(max: …)`, or its block says `// count: <why>`; a function of a use case or of `Infrastructure/Http` taking `mixed $x` and reading it as an array, what a plain controller hands on past every constraint, names `ListLimits::` or says the same; a floor of 46; the ids a read names, `ids[]`, are read through `Shared/Infrastructure/ApiPlatform/Payload/AskedIds`: every one answered, more than `lookup.ids` refused as `selection_count`, never cut, the web asking in questions of `IDS_PER_QUESTION`)
  - `business-caps.sh` (a number a business could want otherwise is a parameter or a setting: every `const int` of `api/src` is named in `business-caps.allowed`, `kept <why>` (a standard, a format, a technical chunk, a typo guard, a setting's own range or default, the demo's data) or `moving <where it goes>`, a cap on its way to a parameter under a ceiling in the script that only comes down, 5 since S6.7, resting on rows S6.7b and S6.7c; a text's length, a decimal scale, bytes, a version and a rank are not read, a bare `MAX` is; a new constant reds until classified, a line naming none reds; a floor of 97, 3 below the 100 kept ones, since the moving ones leave)
  - `typed-trims.sh` (what a person typed keeps no invisible character at its ends: every one-argument `trim()` in `api/src` goes through `Shared/Domain/Service/TypedText::trimmed()`, which takes every space and format character (`\p{Z}`, `\p{Cf}`: no-break and zero-width spaces, byte-order and direction marks), or its line says `// trim: <why>`; a `trim()` given its own characters is another operation; a constraint's `normalizer: 'trim'` is refused too, for `[TypedText::class, 'trimmed']`; a floor of 226)
  - `exact-patterns.sh` (a pattern ending in `$` lets a last line feed through, which then fails in the database or is
    stored unseen: every one of `api/src` carries the `D` modifier, or its line says `// line-end: <why>`; the contract
    still publishes it, `Shared/Infrastructure/Validation/ExactRegexSchema`; a floor of 150)
  - `additive-migrations.sh` (a shallow clone refused, since it holds no release tag and « no release yet » would pass anything; after the newest release tag `vYYYY.MM.DD.N`, no migration's `up()` drops, renames or narrows what that release reads, unless its line says `// contract: <why>`: a shop's unhealthy update starts the release before it on the new schema; a table or column is read however it is named (digits, quotes), a drop of anything inside an `ALTER TABLE` and a materialized view's included, and each `ADD COLUMN` is judged by its own clause; a statement is read whole over its lines and the strings PHP joins, a heredoc too, a released migration edited or deleted, a new CHECK, UNIQUE, EXCLUDE, trigger or foreign key on columns it does not add on a table the release holds, a rule whose table is not written out, and `CONCURRENTLY` are refused too; every method but `down()` is read as `up()`; judged against the newest release HEAD descends from; nothing is checked before the first tag)
  - `xml-reads.sh` (XML from outside is parsed only where a declared document type is refused first: every XMLReader, SimpleXML, DOM load, `xml_parse` or openspout XLSX/ODS reader in `api/src` sits in a file the gate allows with its reason, today `OpenSpoutReader`, which refuses a workbook any part of which declares one, and `XlsxPercentCells`, which it alone calls; an allowed file that parses nothing any more reds too)
  - `test-issue-shortcut.sh` (a test builds an issued invoice, a sent quote, a validated note or a sent order through the use case: an SQL statement in `api/tests` setting one's status, or DBAL's table API, `->update`/`->insert('<table>', ['status' => …])` read whole over its lines, is refused unless its line or the one above says `// issue-shortcut: <why>`, as a data check proving it notices a state no use case makes does; every PHP file git tracks under `api/tests` is read, one passed over named)
  - `test-clock.sh` (a day a PHP test sends or counts from goes through `ApiTestCase::dayOf`, `dayAsDate` or `apiNow`: no DateTime from a clock word or a day shift, no `date()` or `strtotime()` in `api/tests`, but a moment and a line saying `// test-clock: <why>`; under `Functional/` and `Concurrency/`, where the case's clock is held, no `new NativeClock()`, no mock clock or authenticator code from the wall's now: `moveClock`, `clockBack`, `authenticatorCode`; and no database clock in their SQL (`now()`, `CURRENT_DATE`, `CURRENT_TIMESTAMP`, `localtimestamp`, `*_timestamp()`, `'now'::timestamp`, `date 'today'`, a one-argument `age()`, any case): a bound `apiNow('-1 hour')` or `dayOf($company)`, or `-- test-clock: <why>` inside the SQL; every PHP file git tracks under `api/tests` is read, one passed over named)

## Lessons

- A raw DBAL result is `mixed` under PHPStan max and a bare cast is refused: read it through a validating helper
  (`Shared/Infrastructure/Doctrine/Rows`) that throws on the unexpected. A sort or uniqueness check over numbers must partition by
  the series (company, establishment, document type), or another company's own numbers interleave (2026-09-29).
- A module numbering its documents says the numbers its table holds (`Tenancy/Application/Numbering/NumbersGiven`, one class per
  document type, held by `NumbersGivenTest`): a series is refused a format under which it would give one of them again.
- An import's undo and redo each name the imported movement they are about (`reverses_source_id`): a figure over stock movements
  leaves out what was taken back through `Inventory/Infrastructure/Reports/GoodsTakenBack`, never by pairing opposite rows.
- A merge giving one row of several a role (main contact, main photo) gives it, when the first of two merges is undone, to the
  one the other made step down (`MergeChanges::takenByOthers`), and only where the role leaves with the undo.
- What left with a quote's invoices is read from every invoice the quote was given (`Quote::getInvoiceIds()`), never from the
  invoice's own `quoteId`: an invoice a quote was added to names another origin, or none.
- `doctrine:fixtures:load` (`make fixtures`; or `make tools CMD='cd api && bin/console doctrine:fixtures:load --append'`, on the
  host's network) needs Mailpit (`docker compose up -d --wait mailpit`, SMTP on :8093), or it dies
  mid-load with a connection refused; Centrifugo being down only warns (2026-09-29).
- `make api-openapi` exports from the dev cache, so a stale `api/var/cache/dev` exports an OLD schema and the web gate
  fails locally while CI (fresh cache) passes, or the reverse. After an API resource change: `make tools CMD='cd api && bin/console cache:clear'`
  before `make gate-web` (2026-09-13: `Me` exported without `mfa`, three days after `MeMfa` landed).
- A setting or a parameter added, renamed or given other limits: `make configuration` rewrites its line of docs/CONFIGURATION.md's
  tables, which `ConfigurationGuideTest` holds to the code; never by hand.
- API Platform's metadata pools survive `cache:clear`: a property added to a resource is then silently dropped on write and
  missing from the OpenAPI export. After a resource property change run `make tools CMD='cd api && bin/console cache:pool:clear --all && bin/console cache:pool:clear --all --env=test'` (dev and test) (2026-09-14: `customFields` arrived empty until the pools were cleared).
- A `@var list<string>` on an API Platform property refuses nothing: a JSON object is denormalized with its keys and
  stored as a JSON object. A writable list property carries `#[Assert\Type('list')]` (2026-09-14: `choices` and
  `defaultTaxComponentIds` both accepted `{"first": …}` with 201).
- The API runs in FrankenPHP's worker mode: one kernel serves many requests. A service keeping anything a request set
  after construction implements `ResetInterface`, or it reaches the next person's request; `WorkerModeTest` runs requests
  on one kernel as the worker does (2026-09-27, row 167), and `StatefulServicesTest` reds on any service of the test, dev
  or production container writing a property outside its constructor that neither resets nor is listed with its reason.
- An array under `api_platform.defaults` (`output_formats`, `normalization_context`…) is MERGED into an operation's own
  value, never replaced by it: a default `output_formats: json` left a list declared JSON-LD answering plain JSON first.
  Restrict per operation, or through a metadata factory decorator (`JsonLdOnlyWhereNamed`, 2026-09-17).
- An entity's property default must be a literal, never another class's constant (`= Other::X`): the class then needs
  its defaults resolved at runtime, Doctrine's lazy ghosts skip that, and the local debug PHP aborts the whole PHPUnit
  run in `zend_lazy_object_init` (CI's release PHP does not assert, so only the local gate shows it). 2026-09-13.
- Judge a rendered PDF by looking at it: `magick -trim -format '%@'` answered `+0+0` on pages whose content was visibly
  inset, which read as "Gotenberg ignores its margins". What was wrong was a template's `@page { margin: 0 }`, which
  overrides the renderer's margin fields in Chromium: every delivery note and invoice printed flush to the paper's edge
  (2026-09-14; `PdfTemplateMarginsTest` pins it).
- A mutated migration mutates its `down()` too: migrate the test database down before applying the mutant, and down with the
  mutant before restoring it, or what the mutant removed never leaves the schema (2026-09-15: a dropped CHECK stayed, and read green).
- A Doctrine inverse `OneToMany` is filled by a LOAD, so an in-memory repository never fills it and a unit test reads it
  empty. A domain rule that reads an entity's siblings — what a credit note's withholding leaves for the next one —
  needs the inverse side maintained in the entity beside the owning assignment, as the other collections here are
  (2026-09-16, `Invoice::creditNoteFor`). Adding the inverse side alone is a mapping change, not a migration: the
  owning column and its index already exist.
- php-cs-fixer rewrites a `/** @var */` above a `static $x = []` inside a method into `/* @var */`, and PHPStan then
  ignores it and reports `return.type` on what the method returns. Cache in a typed `private static array` property
  instead of a static variable (2026-09-20).
- An audit entry is also the realtime signal — `DoctrineAuditTrail` stages each one as a live change whose kind is the
  entity type. A use case that records nothing leaves `reloadOn([...])` on its screen permanently dead, with no error
  anywhere (2026-09-20, `ManageRoles`).
- A promoted `public readonly ?string $code` on an `\Exception` subclass is a FATAL redeclaration at class-load time
  (`\Exception::$code` is not readonly), reported nowhere near where it is written — and rtk condensed that fatal to
  `PHPUnit: ok`. Name it anything else, and read a suite's own tally through `rtk proxy` before believing a pass.
- A nested API Platform resource serializes as an IRI, not as an object: a property holding other resources needs
  `#[ApiProperty(readableLink: true)]` AND the nested resource's own read group in the operation's
  `normalizationContext`. Without both, a POST that answers what it created answers `/api/.well-known/genid/…`.
- Run PHPStan through `composer stan` (what `make gate-api` does), never bare — the script warms the test
  container XML first, without which the Symfony extension resolves service types as `mixed` (2026-09-22).
- `DateTimeImmutable::createFromFormat('!Y-m-d', '2026-13-45')` does not fail, it rolls into the next year: read a day a request sent through `WrittenDay::parsed`, which compares `format()` with the input. A functional test probing database constraints runs inside the suite's own transaction, where the first violation aborts the rest: open a nested `beginTransaction()` (a savepoint) per probe and `rollBack()` it (2026-10-02, price lists).
- A `RequestEvent` listener that asks `Security::getUser()` on every API path makes the lazy firewall read a session for an
  anonymous request too, and Symfony then answers it `max-age=0, must-revalidate, private`: return first unless
  `$request->hasPreviousSession()`. Only the e2e of `/api/health`'s header saw it (2026-10-06, the customer-screen lock).
- The API suite runs on paratest (`api/tests/parallel.php`). The rate limiters' pool is `cache.app`, under `%kernel.share_dir%`
  (`APP_SHARE_DIR=var/share`), not the cache dir: a per-worker cache dir alone left eight workers sharing it, and thirteen limiter
  tests failed. A worker's container keeps the paths it was compiled with: after changing them, delete `api/var/cache/paratest-*` (2026-10-14).
- PHP's mbstring has no Windows-1256 (Excel's Arabic CSV): `mb_convert_encoding(…, 'Windows-1256')` throws; glibc's iconv
  `CP1256` converts it. mbstring maps Windows-1252's five undefined bytes to C1 controls, where iconv fails on them, and keeps
  a UTF-16 byte-order mark as EF BB BF; a lone UTF-16 high surrogate becomes « ? » (2026-10-16, `CsvTranscoder`).
- openspout hands over neither a cell's number format nor a column's style: a cell Excel shows as « 5 % » arrives as 0.05
  (`XlsxPercentCells` reads `styles.xml` for it), and a template column formatted as Text is a `<col style>` the writer adds
  once openspout has closed the file. A row whose cells are all empty is never written, so formatting empty rows in
  advance is no way round it (2026-10-16).
- Move classes with `scripts/refactor/move-classes.py` and prove the move with `scripts/refactor/layout-oracle.sh`. The mover
  rewrites names and `src/<path>` strings only: a path relative to `src/Module` (`ModuleBoundariesTest`'s keys) and a gate
  test's `mkdir` of a fixture folder are followed by hand. A class moved into a folder of its own changes API Platform's
  discovery order, which the oracle reads as another order, not another content; two routes that can match one request
  must not change places (2026-10-16; flagged for the next expertise refresh).
- Doctrine reads `Query::HINT_REFRESH` with `isset()`: `setHint(HINT_REFRESH, false)` still refreshes, so a mutant flipping it
  to false is equivalent and survives. Sabotage a locked re-read by removing the hint line (2026-10-17).
- Symfony's `Request::create`, under every BrowserKit test request, sends `Accept-Language: en-us,en;q=0.5`, and the API now
  answers in the language a request names: `ApiTestCase` sends `fr` as the web does, and a test of another language sets it
  per request. A screen word the API writes follows the request, never `User.locale`, which only mails read (2026-10-19).
- A default added to a shared declaration reaches every declaration written before it: `RecordSubject`'s merged-away
  default of « alias » made every product delete ask for a column products lack, and only the product suite saw it.
  Run the suites of the existing declarers, not only the new one's; prefer a default that does nothing (2026-10-20).
- Measure a request's memory with `memory_reset_peak_usage()` first and `memory_get_peak_usage()` (not `true`) after: a
  FrankenPHP worker thread keeps the memory earlier requests took, so the real size read 123 MB for 39 rows. In development
  the profiler's collectors (Doctrine's queries, Monolog's records) hold most of a long request; they are capped now, and
  production keeps none, so a development peak is an upper bound, never production's figure (2026-10-21).
- A rate limiter is spent by a person's whole path, not by one endpoint: putting the setup confirms on `mfa_verify` let a
  step-up, an enrolment, a recovery-code sign-in, a step-up and one typo exhaust it, and the right code answered 429 (red
  on CI only, 2ccf0bb7). Before giving an endpoint a limiter, list every endpoint already on it and run every e2e walking
  more than one of them (`git grep` the limiter's name over `api/src`, the routes over `web/e2e`) (2026-10-25).
  `LimiterPathsTest` declares every method spending each limiter with its family, and reds on one undeclared.
- A container compiled without debug is never checked against the source, and `bin/console` reads no test bootstrap:
  the race harness clears its cache with `APP_CACHE_DIR` passed in, or racers boot the last run's container (2026-11-01).
  The suite's own debug-off cases met the same: `tests/bootstrap.php` now removes `App_KernelTestContainer.php` at every
  run, after the snapshot gate's worktree booted one from its previous run and answered 500 at sign-in (2026-11-15).
- A late answer undoes a newer state: Symfony's session listener deletes the session cookie whenever a request came with
  one and its session reads empty, and the browser deletes by NAME, so a read sent before a sign-in and answered after it
  signed the person out (CI-only, the trace's cookies showed it; `KeepSessionCookieListener` now drops every deletion).
  Read a lost-session e2e through the trace's Cookie and Set-Cookie headers per request, never the screenshot (2026-11-07).
- A `file` row deleted in SQL leaves its bytes: `make scale-data` grew 100k invoices, then its closing `files.stored` check
  refused the 33 PDFs renumbering dropped, and the VACUUM never ran. Its test passed because that check leaves bytes younger
  than the longest request, and a test's always are: assert a company's stored keys against its rows through
  `FileStorage::keysUnder`, never through the check (2026-11-12, `ScaleGeneratorTest`).
- A change to `api/tests/bootstrap.php` or to a database trigger needs `make stress`, which CI's api job runs and the gate
  does not: `prepare.php` reads the bootstrap before it makes `twes_test_stress`, and the racers read it at once against one
  database, where two `CREATE OR REPLACE FUNCTION` collide (« tuple concurrently updated »). S1.7's test doors reddened
  master's api job on both; the bootstrap now skips them for `prepare.php` and makes them under a lock (2026-11-15).
- A `DeclaresSettings` class is built by `SettingCatalog`, so it can never inject `ReadSetting` (or anything reading the
  catalog): the catalog then recurses into itself, and the OpenAPI export, PHPUnit and the web's types all go red at once.
  A reader goes in a class of its own (`RecordsUndoWindow` beside `RecordsUndoSettings`), or a static method taking
  `ReadSetting`, as `QuoteSettings` does (2026-11-17, B56).
- A resource constraint needs no payload: `Shared/Infrastructure/Validation/DefaultRefusalReasons` (handed to
  `validator.builder`) gives it its kind's reason; write one only where the form already says better (`lines_required`).
  A `Regex` has no default: give it its own reason, as `RefusalReasonsTest` takes no exception. Never name the
  `Email` constraint, even in a test: `EmailRuleTest` refuses it anywhere outside `ContactRules` (2026-11-30, row 156).
- A calendar shift (`+N days`, `+N month`) on a stored moment counts on UTC's calendar: a subscription paid at 00:28 on 1
  December in Tunis (23:28 UTC on 30 November) counted its two months to 31 January, and in Paris a day's last second
  ended an hour into the next once summer time began. Shift in the company's zone and give the moment back in its own
  (`Subscription::onTheCompanysCalendar`); CI ran it in that hour only (2026-12-01, S0.10z2).
- Doctrine's `getSingleColumnResult()` hands each value back as the database gives it, its type never converted
  (`ScalarColumnHydrator` is `fetchFirstColumn()`): a uuid column comes back as its text under a `@var list<Uuid>`
  nobody checks. Read it through `Uuid::fromString(Rows::text($id))`; `PurchaseOrderRepository::vendorIds` and
  `VendorRepository::idsNamed` do (2026-12-01, S0.10t-po2).
- php-cs-fixer is not idempotent on a long `match` either: `make check FIX=1` broke one over lines without its trailing
  comma, the next `make check` said « ok » from the fixer's cache, and the snapshot gate's run reddened on the comma
  (2026-12-06, S5.68). After `FIX=1`, check the PHP files with `--using-cache=no` before staging.
- An exception extending one of API Platform's error resources (`Unavailable extends ValidationException`, for its
  Retry-After) is taken for a resource but described by nothing, attributes not being inherited, and the error listener
  failed with « Operation "" not found »: `Shared/Infrastructure/ApiPlatform/Metadata/ErrorsAsTheirParent` describes it
  by its parent. A plain controller's error is API Platform's only under `'_api_respond' => true`; without it Symfony
  answers with no violations, or an HTML page to a request that is not JSON (2026-12-09, S5.49). A thrown
  `ProblemExceptionInterface` is taken there on every route by `Shared/Infrastructure/Http/ProblemsOnEveryRouteListener`,
  a link the browser follows aside; a new problem class is added to `ProblemsOnEveryRouteTest`.
- Packagist's advisory ranges can be wrong where GitHub's are right: CVE-2025-23204 read « >v3.3.8 » and CVE-2023-25575
  « …|>=2.6.0 », so `composer audit` reddened CI on every api-platform release and Composer refused to install the fixed
  5.0.13 at all. Compare the range with OSV (`api.osv.dev/v1/vulns/<GHSA>`) before bumping around it; a range wrong at the
  source goes in `config.audit.ignore` with its reason, the verdict staying in `.advisoryignore` (2026-12-10).
- A subject added to the Records engine (a `RecordSubject` a delete or the bin takes) is held by seven registries, all red at
  once: `RemovePermissionsTest` (its `removePermission` is `<family>.remove`), `RecordReferenceCoverage` (`setting.level_id`
  and every column naming its rows declared; a column naming rows another subject owns, `received_by_contact_id`, declared
  against both subjects, the second `->below(<table>, <column>)`), `RecordWordsTest` (`DELETABLE_SUBJECTS` and the
  `records` part's `recent.subjects.<table>`), `RemovalStepUpTest`'s routes, `RecordVersionsTest`'s `DELETES_NOT_YET`, the
  bin page's spec of kinds, and `SourceLayoutTest`'s cap on `Records/Application` (2026-12-11, S5.64's contacts).
- A turned box keeps its flat width in layout: a watermark word sized for its turned footprint widened a
  `repeat(n, 1fr)` grid track and pushed the spread's last column off the page, while every CSS and formula test
  passed. Grid tracks under a turned word are `minmax(0, 1fr)`. Certify a printed look by rendering it through
  Gotenberg and looking, with the longest reworded word in fr and ar (2026-12-11, S6.7's turn).
