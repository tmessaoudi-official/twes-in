# The certification's picks, 2026-12

Every choice made without asking while the certification of 2026-12-21 ran, gathered from its builders' own notes on
2026-12-22 05:59. None is a ruling: each stands until the developer writes « AGREED (ratified ASSUMED) » or « REJECTED » on its line.
The name in brackets is the finding it answers. The plan is `certification-2026-12.plan.md`.

## Money, tax and documents

- [2026-12-22 05:59] ASSUMED (review) [invoices-core#0, invoices-core#4, delivery-notes#1]: A quote whose only invoice was credited whole no longer reads « Facturé »: it may be invoiced, given a deposit or delivered again. A deposit counts net of its issued credit notes — because docs/SPEC.md § 7, 2026-10-14 21:54 (credit notes and deposits), and the sibling where a cancelled draft frees its quote. Alternatives: Leave the quote invoiced for ever and ask for a new quote.
- [2026-12-22 05:59] ASSUMED (review) [invoices-core#3]: The refusal sits on the first deduction line's field, at save and at issue, in InvoiceTotals — because The way sibling refusals are placed; drafts already stored must stay readable. Alternatives: Refuse only in the calculator, which would also stop an old draft from being read.
- [2026-12-22 05:59] ASSUMED (review) [invoices-core#5]: Tolerance of one smallest unit per deposit line given back or per other credit note, kept within the CEN schematron's ±1 — because The CEN rule cited in docs/fiscal/FR.md (source 24) and the way each document rounds its own VAT. Alternatives: Accept the full ±1 on every document, or keep refusing.
- [2026-12-22 05:59] ASSUMED (review) [invoices-core#6]: One transaction per invoice or occurrence — because The other scheduled tellers, and the outbox ruling of 2026-11-15 23:06. Alternatives: One transaction for the whole run, where a single failure undoes every other one.
- [2026-12-22 05:59] ASSUMED (review) [invoices-core#7]: A below_threshold reason is said for withholdings too, and the kept and not-charged reasons are worded for the stamp. The words went into the deliveries texts part, because ar.json was near its size reserve — because The ruling that made fixed charges say why they are left out, widened to withholdings; every outcome is shown. Alternatives: Say it for the stamp only.
- [2026-12-22 05:59] ASSUMED (review) [invoices-core#9]: Added a gate for the class — because CLAUDE.md § Process: a gate is added where the class can be found mechanically. Alternatives: Fix the comments only.
- [2026-12-22 05:59] ASSUMED (review) [expenses-purchases-vendors#0]: The TEJ refusal list always names the kept vendor, whatever vendors.merged_names_on_screens says — because Sibling: the vendor_merged_draft refusal names the kept vendor. Only that card can be completed. Alternatives: Follow the setting and name the recorded vendor, whose card is switched off.
- [2026-12-22 05:59] ASSUMED (review) [expenses-purchases-vendors#0b]: A recorded vendor's value that the platform would refuse, not only a missing one, also falls to the kept vendor's — because The kept vendor is the same supplier with the corrected card, and refusing would ask for a correction on a retired one. Alternatives: Fall back only on a missing value.
- [2026-12-22 05:59] ASSUMED (review) [expenses-purchases-vendors#1]: The line's id travels back with the order. A line sent without one takes the next unclaimed line of its product, in order. Side effect: a cost reader's extra line of an already ordered product, sent without a price, starts at the product's cost, as documented for a new line — because An id is the only certain match. The order fallback keeps an API caller that sends no id working. Alternatives: Match by position alone (breaks when a line is removed), or refuse lines without an id.
- [2026-12-22 05:59] ASSUMED (review) [expenses-purchases-vendors#2]: When lines at several VAT rates bear a levy, the printed difference goes whole to the rate bearing the most net of it, the first printed on a tie — because At most one millime per line. One place keeps the parts summing to the bill, and VAT amounts and rates are untouched. No fiscal rule is stated by it. Alternatives: Spread the difference over the rates by largest remainder, or put it on the first rate.
- [2026-12-22 05:59] ASSUMED (review) [expenses-purchases-vendors#3]: A category that has others under it opens the report's own documents dialog — because ReportDrill's own rule: a list only when its filters say exactly which documents make the figure. Sibling: the by-supplier report's payee rows. Alternatives: A new « this category alone » filter on the expenses list, its counts, its export and the web.
- [2026-12-22 05:59] ASSUMED (review) [expenses-purchases-vendors#4]: A printed amount whose rates moved is left out and worked out again without a notice — because A printed amount is that one bill's rounding. The copy is a draft that a person checks before recording. Alternatives: Flag such a draft « montant à vérifier », or keep the printed amount and refuse.
- [2026-12-22 05:59] ASSUMED (review) [expenses-purchases-vendors#7]: Add a gate (doc-comments.sh) covering the API and the web together — because CLAUDE.md « A fix is a class »: a gate is added where the class can be found mechanically. The web had been swept earlier without one. Alternatives: The sweep alone.
- [2026-12-22 05:59] ASSUMED (review) [invoices-infra#2]: Print the country's code after the city, only when the parties' countries differ — because No ruling found; reversible, and closest to how the country is already held. Alternatives: The country's name in the document's language; always printing it.
- [2026-12-22 05:59] ASSUMED (review) [invoices-infra#3]: The credit row sits under the closing balance and is read at the period's end — because The statement's other figures are the period's. Alternatives: Today's credit; a line among the movements.
- [2026-12-22 05:59] ASSUMED (review) [invoices-infra#7]: One Identifier constraint extending Symfony's Uuid, with `nullable`, held by an architecture test — because The house rule that a fix covers its class. Alternatives: Reading an empty id as null; a check in each processor.
- [2026-12-22 05:59] ASSUMED (review) [invoices-infra#7 (stock map)]: The drawing's locationId keeps accepting an empty value, as the test's one named exception — because Its description and its processor both read empty as « create a new place ». Alternatives: Making the field nullable, which changes the API's shape.
- [2026-12-22 05:59] ASSUMED (review) [fiscal#0 (documents)]: The mention prints on invoices, deposit invoices and credit notes, not on quotes or delivery notes — because The cited article speaks of invoices. Alternatives: Printing it on quotes too.
- [2026-12-22 05:59] ASSUMED (review) [fiscal#0 (form)]: The field is hidden where no document prints it, and a stored mention is kept — because The screen must not promise what is not printed, and saving must not erase data. Alternatives: Showing it disabled with an explanation.
- [2026-12-22 05:59] ASSUMED (review) [fiscal#1]: The allowed holders come from the existing IdentifierRules constants — because One source for the list. Alternatives: A list repeated in the configuration.
- [2026-12-22 05:59] ASSUMED (review) [fiscal#3]: The unused classes and vector sections are deleted, not marked — because Nothing runs them, and the web's price calculator has its own tests. Alternatives: Keeping them for a future API calculator.
- [2026-12-22 05:59] ASSUMED (review) [late fee: variant sentences]: Reuse the notification variant mechanism on `reason`. For a rule's refusal, say the rules for invoices refused the draft and that drafting by hand will show why — because Closest sibling: subscription.payment_decided picks its sentence the same way. Alternatives: Translate every refusal code inside the mail; drop the reason entirely.
- [2026-12-22 05:59] ASSUMED (review) [Arabic wording of the late fee]: « وحدة القيس … غير موجودة لديك », « الضريبة … مسحوبة », « رفضت قواعد الفواتير المسودة. أعدّها يدويًا لمعرفة السبب. » — because Glossary words; kept short for the size budget. Worth a proofread by an Arabic reader. Alternatives: « الأداء » for the tax; a longer last sentence.
- [2026-12-22 05:59] ASSUMED (review) [redelivery delay]: 120 s for async and demo, with a 30 s keepalive — because The sibling transports `events` and `imports`; longest silence read as 90 s. Alternatives: A longer delay for demo.

## Records, products and stock

- [2026-12-22 05:59] ASSUMED (review) [customers-records-erasure#1]: The undo of a vendor merge is also refused once an order it moved was sent. The order's updated_at stands for the moment, because no send moment is stored — because Sibling: the customer references on quotes, notes and invoices already refuse the undo this way. Alternatives: Add a sent_at column to orders; or move back only the drafts and leave the sent ones on the record kept.
- [2026-12-22 05:59] ASSUMED (review) [customers-records-erasure#2]: A value changed since the merge stays with the record kept, and the record merged away gets its own value back as it stood. The same holds for a value reset since. A linked row that was removed since (a list price, a product's vendor) stays removed. Changing the position of a usual place counts as a change. Merges made before the new column have no snapshot and undo as before — because The code's own promise: what someone filed elsewhere since stays as they set it. Alternatives: Refuse the whole undo when a value changed; or move the changed value back as before.
- [2026-12-22 05:59] ASSUMED (review) [customers-records-erasure#4]: A new refusal code, erasure_names_deleted, names the missing record's kind and name. A deletion or merge made while an erasure waits is kept as long as the erasure, never past the operator's own window. A NOT NULL violation is no longer reported as a conflict but surfaces as a logged fault. An erased draft whose customer was merged meanwhile still comes back under the merged-away customer, as before — because Closest to the existing erasure_conflict answer and the records undo window. Alternatives: Restore the drafts without their customer; put the deleted customer back automatically; only correct the sentence.
- [2026-12-22 05:59] ASSUMED (review) [customers-records-erasure#5]: The search is resolved in the API, in the reader's language with the company's own wordings, including the words for « nobody » and for a deleted account. Raw codes still match — because SPEC § 7 2026-09-26 23:04: the journal is filtered by text; the exported file must follow the same filter as the screen. Alternatives: Translate the typed words to codes in the web, which would leave the file and any other caller out.
- [2026-12-22 05:59] ASSUMED (review) [customers-records-erasure#6]: Deleting a group or category that only merged-away records name empties their link silently, and restoring it puts the link back — because Sibling: links declared « cleared » behave so; merged-away records are shown on no list, so there is nothing to say. Alternatives: List the merged-away records as what holds the group.
- [2026-12-22 05:59] ASSUMED (review) [customers-records-erasure#7 and #8]: The record is locked before the write. A new contact lands on the customer kept. A setting, photo, usual place, reorder point or count answers « changed meanwhile ». Any other row naming a record merged at that instant answers busy, to be sent again — because SPEC § 7 2026-10-17 01:14 (a system write locks the row), and MergeRecords, which already locks this way. Alternatives: A database trigger; or following the merge silently in every case.
- [2026-12-22 05:59] ASSUMED (review) [customers-records-erasure#9]: One REPEATABLE READ snapshot for the whole file instead of keyset batches. SPEC § 7 2026-10-06 02:42 says « written in keyset batches with memory cleared between them ». Pages of 200 by position were already what the code did, and that stays. The developer may want to amend that entry — because One of the finding's own proposed fixes. It covers every export at one place, whatever its sort order, where a keyset needs a cursor for each list and each sort. Alternatives: Keyset paging in each of the nine exports, for each sort they offer.
- [2026-12-22 05:59] ASSUMED (review) [import-export#5]: A number too long to be held refuses its row with a new reason, number_too_long, which says a Text field holds it — because Closest to how the import already refuses a number it cannot read; nothing is changed silently. Alternatives: Set the cell aside with an « À vérifier » note, or keep it rounded.
- [2026-12-22 05:59] ASSUMED (review) [import-export#1, import-export#2]: Each writer of a note names its company explicitly through TextsInForce::for; a job kept before this change uses the company's language — because TextsInForce's own docblock: named at each place that writes, never read from a request. Alternatives: Read the acting company from CompanyFilter inside the translator.
- [2026-12-22 05:59] ASSUMED (review) [import-export#3]: Write the row again without the refused columns, or without all of them when the refusal names none — because The class's own promise that a value refused stays and the others go back. Alternatives: Write each column in a transaction of its own.
- [2026-12-22 05:59] ASSUMED (review) [reports-watch-health#0]: Numbers written under a series' older format are not checked, formats with a suffix now are; a check that fails is told as a finding of no company — because Extends the SPEC entry of 2026-10-12 04:19 (ASSUMED). Alternatives: Guess the older format; stop the whole run on a failing check.
- [2026-12-22 05:59] ASSUMED (review) [reports-watch-health#4]: sales-by-family after sales-by-product, expenses-by-category then by supplier, dead-stock after stock-movements — because docs/SPEC.md l.2693 names them as pairs in that order. Alternatives: Unplaced reports last, alphabetically.
- [2026-12-22 05:59] ASSUMED (review) [products-prices#3]: A full export brought back with only its costs edited never moves a price, since every row names its price — because docs/SPEC.md l.5638: a price given beside the cost is its author's choice. Alternatives: Treat a price equal to the one in force as not given.
- [2026-12-22 05:59] ASSUMED (review) [products-prices#4]: The final price shows an everyone price list's price only when it is above the shelf price; below it stays an offer beside it — because Never show a price under the one charged; closest to the existing screen. Alternatives: Always show the starting price as the final price.
- [2026-12-22 05:59] ASSUMED (review) [products-prices#5]: One transaction-long advisory lock per company and table, held by every revision of such a record, even one that moves nothing — because Sibling pattern: the advisory locks on stock, lots and import files. Alternatives: Lock each row up the tree (deadlocks between two movers); a database trigger.
- [2026-12-22 05:59] ASSUMED (review) [products-prices#7]: A code moved then changed since the import stays as set and is said; one given back by hand already is not mentioned. A release older than this one cannot undo a run that recorded such a move: it stops with an error — because Same rule as a dropped vendor put back by the same undo. Alternatives: Force the former vendor back.
- [2026-12-22 05:59] ASSUMED (review) [products-prices#8]: Null price for that code and a label printed without a price — because ProductGrossPrice, the sibling, answers null. Alternatives: Refuse the pair of price and pack quantity when saved.
- [2026-12-22 05:59] ASSUMED (review) [products-prices#9]: The mark goes only when the price really changes, and the migration moves the mark of prices that had already followed their cost — because The property's own rule: kept until a price is set. Alternatives: Leave existing products marked until their page is saved.
- [2026-12-22 05:59] ASSUMED (review) [r2-stock-products#1]: A merged product is simply not counted among the products left out — because The catalogue and the pickers already leave merged products out without a word. Alternatives: Count them apart and name the product kept.
- [2026-12-22 05:59] ASSUMED (review) [r2-stock-products#5]: Only a product merged away is refused in a price list; a deactivated one is still accepted — because Closest sibling: the same price list refuses a merged customer and accepts a deactivated one. Alternatives: Refuse deactivated products too, or move the price to the product kept.
- [2026-12-22 05:59] ASSUMED (review) [r2-stock-products#6]: A credit note whose only lines left out are pieces already in stock is logged as a notice and tells no stock keeper; before, it warned them — because Closest sibling: MoveStockOnDeliveryNotes::onCancelled does this for a cancelled note, since nothing is left to do. Alternatives: Keep telling the stock keepers though the replay then settles at once.
- [2026-12-22 05:59] ASSUMED (review) [order-ties: ListOrder, stock levels, stock watch]: Orders the gate cannot read but which are settled by a later key say `// order-tie: <why>` in the source — because The gate's own existing rule for a findBy order it cannot read; the finding asks for the same. Alternatives: An .allowed file, which this gate does not have; or exempting ListOrder.php by name, which would hide a later change there.

## People, companies and the installation

- [2026-12-22 05:59] ASSUMED (review) [identity#2]: A limiter of its own (mfa_way_in, 5 over 5 minutes, the operator's parameters) for the recovery code and the passkey at the sign-in's second step, keyed per person and per kind; a sign-in that holds also resets mfa_verify — because The finding's own first fix; mfa_confirm is the sibling with a budget apart for the same reason. Alternatives: Let the pending sign-in outlast the limiter's window; one budget shared by both ways in.
- [2026-12-22 05:59] ASSUMED (review) [identity#4]: The row's lock is applied to every use case that writes an existing account, and a test holds the class to it; the account's row is locked before the address's lock row — because Ruled 2026-10-17 01:14: a system write locks the row (FOR UPDATE); a fix is a class. Alternatives: Lock only the failed sign-in and the two factor removals.
- [2026-12-22 05:59] ASSUMED (review) [identity#6]: A password change whose password was replaced meanwhile is refused as current_password — because The person's proof was of a password no longer in force, and the code is already worded. Alternatives: The last writer wins; a new refusal code.
- [2026-12-22 05:59] ASSUMED (review) [identity#5]: The kept mail is a message of its own, carrying the companies' names as they were at the withdrawal; it is not sent if the person has asked for deletion again since — because AccountDeletionToMail, its sibling, queued in the change's transaction and re-read when sent. Alternatives: Work the companies out again when sending.
- [2026-12-22 05:59] ASSUMED (review) [identity#7]: Both holds read what is public from Symfony's access map, any method, rather than from a list of their own — because One canon: a path opened in security.yaml is never forgotten by a hold. A search of the public endpoints' processors and controllers found none answering differently to a signed-in person. Alternatives: A shared hand-written list of GET routes plus POST client-errors.
- [2026-12-22 05:59] ASSUMED (review) [identity#8]: The switch lapses by itself, audited and mailed as switching it off is (actor: the person, or none when the installation replaced the factors). The rows already in that state are switched off by a silent data migration — because Closest to SwitchPasskeySignIn's own switch-off; every outcome is said, never silent. Alternatives: Lapse without a mail; ask for a new proof when factors are set up again; leave existing rows alone.
- [2026-12-22 05:59] ASSUMED (review) [identity#10]: customer_screen_locked, enabled_required and not_found stay out of the web's LOGIN_ERRORS, named in a type with what says them; they read as the unknown-refusal sentence, as today — because The first page's Arabic texts have 229 B left in their gzip reserve, and the customer screen's interceptor already answers its own code. Alternatives: Three new texts in fr, en and ar on the first page.
- [2026-12-22 05:59] ASSUMED (review) [identity#15]: The passkey ceremony's timeout follows app.mfa.pending_ttl instead of only correcting its comment — because Everything parametrized; the comment said it matched a value that is now the operator's. Alternatives: Keep five minutes and reword the comment.
- [2026-12-22 05:59] ASSUMED (review) [tenancy#0]: The API answers a read-only nextByResetPeriod, and the preview keeps using the browser's date to choose the period — because The numbering preview reading the editor's own date is already recorded (docs/SPEC.md about line 726). Alternatives: Compute the whole preview on the server at each keystroke.
- [2026-12-22 05:59] ASSUMED (review) [tenancy#1, tenancy#3]: Lock the membership rows for ownership and the company's row for modules; the second writer is refused by the ordinary rule — because Ruling of 2026-10-17 01:14: a system write locks the versioned row. The repository's other locked reads work the same way. Alternatives: A database constraint or an advisory lock.
- [2026-12-22 05:59] ASSUMED (review) [installation-demo-licensing#0]: One rule, Permission::reads(), for closed companies and unpaid ones; support access is left out of it — because docs/SPEC.md about line 879 (3) promises « view, print and export »; support access has no exports by ruling. Alternatives: A second list of permissions for unpaid companies.
- [2026-12-22 05:59] ASSUMED (review) [installation-demo-licensing#2]: A migration brings covered ends already stored to the end of their day, so owners gain at most the rest of that day — because The screen already names that day as « the last day paid for »; the change is additive and one release back still runs on it. Alternatives: Fix new payments only and leave stored rows as they are.
- [2026-12-22 05:59] ASSUMED (review) [installation-demo-licensing#3]: The last day coverable is 2999-12-31, with a refusal reason of its own — because A technical bound: a five-digit year cannot be read back, and the margin covers every time zone. Alternatives: 9999-12-30, or a lower cap on the number of periods.
- [2026-12-22 05:59] ASSUMED (review) [installation-demo-licensing#4]: Bounds: failed sign-ins 12 to 60 months; PDF batch 1 to 500; disk share 0 to 0.9; scratch room 16 MiB to 1 GiB; uploads and photos 100 KiB to 11 MiB; 1 to 100 attachments; 1 to 50 photos; 1 to 24 megapixels; photo sides 64 to 480 and 481 to 4,096; inflated workbook 16 to 512 MiB; text length 1,000 to 10,000; catalogue page 1 to 200, its most 200 to 1,000; notifications 10 to 200; debug records 100 to 20,000; hours 00:00 to 23:59 — because The twelve months come from the database function, 11 MiB from nginx and PHP at 12 MB, 24 megapixels from a 256 MB worker, 1,000 characters from the longest shipped text (750), and 200 from what the web's list asks. The other ceilings follow the sibling passes. Shipped values are unchanged and inside every bound. Alternatives: Hold only the minimums the finding names.
- [2026-12-22 05:59] ASSUMED (review) [installation-demo-licensing#5]: The confirmation is refused and the payment stays declared; the periods really covered are kept in a new column and shown to the company — because House rule: never silent. A refusal leaves the operator every option. Alternatives: Accept the confirmation and only say that it covered nothing.
- [2026-12-22 05:59] ASSUMED (review) [installation-demo-licensing#6]: The D modifier on every pattern ending in $, held by a gate, with the published contract unchanged — because A fix is a class; D keeps the web's copies of the patterns readable. Alternatives: Write \z in place of $, which JavaScript does not know.
- [2026-12-22 05:59] ASSUMED (review) [installation-demo-licensing#7]: One transaction for the whole line, listed in CommandsAndQueriesTest as recorded by its notifications — because The sibling TellLapsingSubscriptions does the same and is listed the same way. Alternatives: Remember who was told and resume after a failure.
- [2026-12-22 05:59] ASSUMED (review) [installation-demo-licensing#8]: Today's steps are dated now when 10:00 has not come yet — because The finding's own fix; the planned order is kept. Alternatives: Date today's steps at yesterday 10:00.
- [2026-12-22 05:59] ASSUMED (review) [installation-demo-licensing#9]: An architecture test over api/src and api/tests rather than a shell gate; web/src was read by hand and holds only file headers — because The same shape as the other source-reading tests in tests/Architecture. Alternatives: A script in scripts/gates.
- [2026-12-22 05:59] ASSUMED (review) [time zone in the lock mail]: « jusqu’au 25/10/2026 14:30, heure d’Europe centrale (Tunis). » — because Symfony's own zone names; a comma avoids brackets inside brackets. Alternatives: The offset (UTC+1); the city alone.
- [2026-12-22 05:59] ASSUMED (review) [Arabic name of a recovery code]: « رمز النجدة / رموز النجدة » (indefinite « رمز نجدة »), recorded in docs/i18n/ar-glossary.md — because The two-step page that hands the codes over and the lockout notices already use it, it is the most frequent on the screens, and it is the finding's own suggestion. It is reversible wording, not checked by a native speaker. Alternatives: « رموز الاسترداد », which the mails and the legal drafts used; « رمز احتياطي », which one step-up refusal used.
- [2026-12-22 05:59] ASSUMED (review) [demo sandboxes no longer used]: ORDER BY s.claimed_at, s.id — because The query just above it in the same file orders by build_started_at, id. Alternatives: Saying the tie is harmless with // order-tie:.

## Backups, updates and scripts

- [2026-12-22 05:59] ASSUMED (review) [country on an address]: The country's full name in the document's language, last, on its own line. A code with no name is kept as it is — because A code must be a word in the reader's language; Symfony ships the names. Alternatives: Name on the same line as the city; name in the destination's language.
- [2026-12-22 05:59] ASSUMED (review) [scripts-backup-monitor-cloud#1]: Files' repository: a local folder read whole weekly; a bucket one part in 4 weekly, the whole in 4 weeks; BACKUP_READ_PARTS (1 to 256) changes it. pgBackRest's repository is read whole weekly in both cases, as it offers no share — because A local disk costs only time. For a bucket, a week's download is the database's repository plus a quarter of the files'. Alternatives: The bucket whole each week (four times the files' download); two parts, the whole within the 14 days backups are kept, at twice the download.
- [2026-12-22 05:59] ASSUMED (review) [scripts-backup-monitor-cloud#3]: Off-site copy: one part in 28 a day by the shop's computer; BACKUP_OFFSITE_READ_PARTS changes it — because Calculated, not measured: for 20 GB, some 700 MB a day, about 12 minutes at 1 MB/s. Read whole in one go it would hold the shop's line for hours, and an update's own backup waits for the step. Alternatives: A weekly part in 4 (about 5 GB at once); only the developer's monthly check.
- [2026-12-22 05:59] ASSUMED (review) [scripts-backup-monitor-cloud#3 (lock)]: The off-site checks run with --no-lock — because The shop's key may never delete, so each check would leave a lock it cannot remove; the steps' own lock already keeps the computer's steps apart. Alternatives: Take the lock and let the monthly prune clear it.
- [2026-12-22 05:59] ASSUMED (review) [infra-compose#0]: Remove stale locks only (restic unlock) and give the services fixed host names, twes-backup and twes-restore — because prune_offsite already does the first. A lock under another host name was seen to survive unlock while under 30 minutes old. Alternatives: unlock --remove-all, which would also break a live restore's lock.
- [2026-12-22 05:59] ASSUMED (review) [infra-compose#2]: An hourly look at the archive, the hole told once, a base backup taken at once, shown on the Base line; the 4 GiB limit unchanged. A look that itself fails is not mailed every hour: « Sauvegarde en retard » tells it once a day — because The verdict asked for detection, an immediate base backup and telling the operator; every outcome is shown, never silent. Alternatives: A reading in the deep health answering 503 for 14 days; a monitor line of its own.
- [2026-12-22 05:59] ASSUMED (review) [infra-compose#3]: The off-site copy sends no heartbeat — because restore-check, the other step only a shop runs, sends none either; twes tick tells both. Alternatives: A fourth Gatus line, which on a server without an off-site copy would alert forever.
- [2026-12-22 05:59] ASSUMED (review) [scripts-backup-monitor-cloud#2]: Failure and success thresholds of 1 for heartbeats — because The verdict's own fix; a heartbeat comes once a night or once a week. Alternatives: 2, which is two nights or two weeks.
- [2026-12-22 05:59] ASSUMED (review) [failed read-backs]: On a shop, a failed verify or offsite-check is tried again once a day, not each half hour — because restore-check already does so; these steps read a lot. Alternatives: Every half hour, as the other steps.
- [2026-12-22 05:59] ASSUMED (review) [infra-compose#4]: Give up after 300 tries with the replay standing still — because No ruling. One segment fetched from a slow bucket may take minutes, and the message says to run the start again. Alternatives: Never give up; keep 60 tries and only change the message.
- [2026-12-22 05:59] ASSUMED (review) [archive-check with no last archived segment (after a crash or a restore)]: Judge nothing and look again at the next run; the step ends ok — because Observed in a container: a crash empties pg_stat_archiver, and a gap then looks the same as a segment still on its way. The account fills at the next archived segment, and the deep health already covers a server that cannot archive. Alternatives: Tell the gap anyway, which gives the same false hole after a power cut; or read pg_ls_archive_statusdir for the .ready segments, a second source for a window that closes by itself.
- [2026-12-22 05:59] ASSUMED (review) [A hole the monitor did not take]: A separate archive-hole-unsent file, resent at each run until taken, instead of leaving the hole out of archive-holes-told as the finding suggested — because A shop may have a monitor too. Telling the hole as new each hour would rewrite archive-hole with a new time, and twes tick would mail it each hour. Alternatives: The suggested fix: record the hole as told only once the heartbeat is taken.
- [2026-12-22 05:59] ASSUMED (review) [Logs rotated under the old name]: Removed automatically by a postrotate step that keeps 14 in all, old and new names together — because It keeps the existing « rotate 14 » promise by count, and needs no command from the person installing the file. Alternatives: A one-time find command in the header, which can be forgotten; or deletion past 14 days, which would drop a quiet log's rotations sooner than today.
- [2026-12-22 05:59] ASSUMED (review) [Share of the stored data read per run]: Left as the earlier fixes set it: the files' repository in a bucket a quarter a week (whole in 4 weeks), a shop's folder whole each week, the off-site copy 1/28 a day (whole in 28 days it runs) — because None of the five findings questions it. A disk costs only time, and a bucket's data crosses the line and may be billed. BACKUP_READ_PARTS and BACKUP_OFFSITE_READ_PARTS change both. Alternatives: Other values of the two settings.
- [2026-12-22 05:59] ASSUMED (review) [scripts-onprem-deploy#8]: A release whose start was never tried is mailed to ALERT_EMAIL only, and automatic updates still try once a day — because The in-app kinds installation.update_failed and rolled_back would tell operators to restore when nothing changed; the once-a-day marker is the existing sibling behaviour. Alternatives: A new in-app kind with fr/en/ar texts; retrying at every tick of the window.
- [2026-12-22 05:59] ASSUMED (review) [scripts-onprem-deploy#8-status]: deploy.sh exits 75 (sysexits EX_TEMPFAIL) for a failed image download and 1 for other failures — because twes needs to tell « try again » from « refused »; an update from an older twes treats any non-zero the same way. Alternatives: Reading docker's error text; a second marker file.
- [2026-12-22 05:59] ASSUMED (review) [scripts-onprem-deploy#0]: twes brings a checkout moved by an older installer back to the running release by itself, and says so in its log — because Older copies of install.ps1 stay on USB keys and in mails; it acts only when the checkout's release has no record here, the running one has, and no update is in progress. Alternatives: Refuse and name the git command to type.
- [2026-12-22 05:59] ASSUMED (review) [scripts-onprem-deploy#10]: twes import, with the reset's own kept-aside export, is the way back from a cut reset — because Sibling of an import cut short, which the same command already takes again; nothing is deleted, the new stanza is kept in after-before-reset-<moment>. Alternatives: A separate twes reset --undo command; the manual restore only, which the RUNBOOK keeps as step 3.
- [2026-12-22 05:59] ASSUMED (review) [scripts-onprem-deploy#1]: On a full disk, notes and log lines that cannot be written stop nothing and are said; what an update, import, hold or reset depends on stops it — because A start or a rollback must not leave the shop closed because of a log, while an update without its way back written down must not begin. Alternatives: Stop on every failed write.
- [2026-12-22 05:59] ASSUMED (review) [scripts-onprem-deploy#5]: An installation from before address-told existed is taken to have been told the address it last ran at — because That is what the previous release compared with, so updating raises no false message. Alternatives: Tell the current address once after the update.
- [2026-12-22 05:59] ASSUMED (review) [cut download: who is told]: Only the developer is mailed, in French; the owners and operators are told nothing — because Closest sibling: release_not_started already does this for images that did not come. Nothing changed in the shop. Alternatives: Tell the operators too; say nothing at all.
- [2026-12-22 05:59] ASSUMED (review) [checkout that cannot go back]: The update stays written down, is retried at every start and tick, and the developer is mailed once a shop day with what to do — because Sibling: backup_folder_missing's once-a-day mail. Alternatives: Mail every quarter hour; take the release back and mark it failed.
- [2026-12-22 05:59] ASSUMED (review) [history line lost on --release]: The deployment still counts as failed, now saying why; only --again passes — because The finding's own proposal: which release runs is read from the history alone. Alternatives: Accept it and read what runs from elsewhere.
- [2026-12-22 05:59] ASSUMED (review) [backups' folder when a reset is taken back]: The path and identity in the current values win over the export's — because The refusal tells the person to name the drive's new path there, and it is the same computer. Alternatives: Keep the export's path and refuse a drive mounted elsewhere.
- [2026-12-22 05:59] ASSUMED (review) [address told while a start step fails]: Told as soon as the application answers, even if a start step alone still fails — because A failing start step only warns (docs/SPEC.md section 7, F13), and the phones need the address meanwhile. Alternatives: Tell only when the health is fully good.
- [2026-12-22 05:59] ASSUMED (review) [infra-compose#9]: Warn at the start and in `twes status` when the edge has no site for a name given. This is read from the Caddyfile, so it stops by itself once the sites exist — because A refusal could stop a shop's morning start after an update; closest to status's existing lines. Alternatives: Refuse TAILNET_HOST and PUBLIC_HOST in deploy.sh; correct the texts only; do nothing.
- [2026-12-22 05:59] ASSUMED (review) [scripts-onprem-deploy#14]: A :master that cannot be read makes the publish run red, after release.env is written — because The existing « kept behind » case in the same script; moving :master blindly could send staging backward. Alternatives: Retry; warn and leave the run green.
- [2026-12-22 05:59] ASSUMED (review) [scripts-onprem-deploy#16]: Document that the previous release's images must be kept — because The rollback is local by design and works offline. Alternatives: Make restore-commands pull the images; have twes prune them itself.
- [2026-12-22 05:59] ASSUMED (review) [scripts-onprem-deploy#19]: A new gate holding every script or configuration named in the tree — because CLAUDE.md « A fix is a class »: a gate where the class can be found mechanically; a second member existed. Alternatives: Correct the two comments only.
- [2026-12-22 05:59] ASSUMED (review) [infra-compose#7]: Drop opcache.preload_user and have the production-image gate refuse it — because PHP ignores it for a user other than root, as observed in the image. Alternatives: Reword the comment and keep the setting.
- [2026-12-22 05:59] ASSUMED (review) [scripts-backup-monitor-cloud#4]: A source that does not answer is « not run »; a local failure stops the run — because The script's existing rule for a source that is down and for a changed schema. Alternatives: Stop on every failure.
- [2026-12-22 05:59] ASSUMED (review) [scripts-backup-monitor-cloud#6]: An advisory naming no package, or filed under « other », fails the weekly run until triaged in .advisoryignore; npm, Go and the like are ignored — because runtime-advisories.sh's existing treatment of an unreadable range. Alternatives: Print a warning and pass; report every ecosystem.
- [2026-12-22 05:59] ASSUMED (review) [scripts-backup-monitor-cloud#8]: A folder given to make check is refused with « name its files », and a file deleted since HEAD is said and passes — because The tools behind it take files only, and a deleted file is a legitimate change. Alternatives: Expand the folder to its files; refuse deleted files too.

## Checks

- [2026-12-22 05:59] ASSUMED (review) [gates-a#2 floors]: Where a count is the only measure, the floor sits a few below today's count (one to three for small counts, a little more for large ones); where git can list what must be read, no number (app-clock) — because gate-scripts.md: set the floor so losing one file's worth reds; app-clock's own old floor was « 3 below the count ». Alternatives: A percentage of the count, or comparing every gate with git ls-files.
- [2026-12-22 05:59] ASSUMED (review) [gates-a#3 rows]: Selection, bulk, row-action and export stances wait on plan row S5.27d; imports on S5.27; tax components and regimes on spec row 334; the stock-locations import on first-client plan row 66; the bin's file on S5.93; the portfolio's import, a design question to put to the developer, on S5.27. The list × action matrix's own per-cell marks are not in the tree, so the reason says « ruled to be offered as the matrix marks it, not built here yet » — because docs/SPEC.md section 7, 2026-10-16 17:17 and 17:40, 2026-10-21 20:31; deferrals-rowed.sh's way of naming a row. Alternatives: source-layout plan step 8 « Ruled bulk actions », whose text covers only some lists; or new plan rows, which this task may not write.
- [2026-12-22 05:59] ASSUMED (review) [gates-a#3 foreign documents]: Issued invoices, quotes and delivery notes: import refused for good (a foreign document enters no series, chain or PDF), with no row to wait on — because docs/SPEC.md section 7, 2026-10-16 17:40: open balances only, quotes and delivery notes are not imported. Alternatives: Name row 333, which would red wrongly once opening balances are built.
- [2026-12-22 05:59] ASSUMED (review) [gates-a#0 scope]: The « names another record » table is applied to templates and to liveRecord's readsAgainOn. The labels picked in an open price-list form, a purchase order's own copy of names and a customer's name used only in a toast are not treated as members — because The rule already ruled for lists (S5.27d lf-stale): a list showing another record's name hears that record's kind; a form being typed in or a document's own copy does not change with it. Alternatives: Listen there too, reloading a form while it is being typed in.
- [2026-12-22 05:59] ASSUMED (review) [gates-a#6 scope]: tests/ folders are not read for switched-off TLS checks — because infra/edge/tests/token-free-logs.test.sh reaches a certificate of its own on the loopback; the existing build-script leg already leaves tests out. Alternatives: Read them and ask each for a reason on its line.
- [2026-12-22 05:59] ASSUMED (review) [gates-a#8 missing layer]: A missing compose layer reds the log-rotation gate — because Sibling compose-restart.sh does the same. Alternatives: Skip a missing layer, as before.
- [2026-12-22 05:59] ASSUMED (review) [F4]: The purchase order hears 'vendor' (and 'product', 'unit'). This corrects the earlier pick that left 'vendor' out — because The earlier pick rested on a wrong fact: PurchaseOrderView answers the vendor's name of today by default, and readsAgainOn merges quietly, keeping what is typed. Closest sibling: the expense page, which already hears 'vendor'. Alternatives: Keep it out and exempt the page in the gate, which would leave the old name on a sent order.
- [2026-12-22 05:59] ASSUMED (review) [F1-picker-name]: When a picked customer or vendor is renamed elsewhere, only its name and number move in an open draft. Its default discount, taxes and terms stay as they were when it was picked — because Those values were already given to the draft's lines when the customer or vendor was picked; moving them unasked would change what the person typed. Rule: guide, never choose. Alternatives: Replace the whole row (would silently change taxes and discounts offered), or leave the old name until the page is reopened.
- [2026-12-22 05:59] ASSUMED (review) [F1-unsaved-choice]: A quiet reread of the same saved version leaves an unsaved customer, vendor or document tax as the person chose it — because Same rule as liveRecord, which keeps what is typed; the specs showed the loss on 'setting' changes before this work. Alternatives: Make the customer a conflict part of liveRecord with its own banner: a larger change. A colleague saving another customer on the same draft still replaces an unsaved pick, as before.
- [2026-12-22 05:59] ASSUMED (review) [F3-siblings]: The reader's exit is asked for only in the gates shown to pass silently: npm-install-scripts, compose-log-rotation, compose-restart, release-overlay and secrets-overlay's anchors — because In deploy-overlay, onprem-overlay, monitor-config and compose-init, later checks on the same configuration should already fail; judged by reading, not run. Alternatives: Add the check to every such loop, unproved by any test that reddens.
- [2026-12-22 05:59] ASSUMED (review) [F5-scope]: build-extra-ca.sh also reads api/config, except reference.php and schema.json — because A mailer's or HTTP client's verify_peer is set there. The two files are generated by Symfony, ignored by git, and only document every option. Alternatives: Read api/.env alone, leaving a switch in framework.yaml unseen.
- [2026-12-22 05:59] ASSUMED (review) [gates-b#0]: An order that is not written out is refused, and the unused ExpenseRepository::ofCompany was removed rather than given a tie-break — because An unreadable input turns a gate red here; nothing called the finder. Alternatives: Skip unreadable orders; keep the dead finder with an id tie-break.
- [2026-12-22 05:59] ASSUMED (review) [gates-b#1]: An expression that falls back from a typed value to a screen text counts as a typed value and takes a <bdi>. The price list's validity range sits in one <bdi>, its dates left as they are — because Closest to the neighbouring templates; a <bdi> around a screen text changes nothing. Alternatives: A written reason on each such line; a <bdi> per date.
- [2026-12-22 05:59] ASSUMED (review) [gates-b#4]: test-clock and test-issue-shortcut compare with git's list instead of keeping a floor, and the aged floors of the sibling gates stand three below today's count — because app-clock.sh already compares with git; 'three below' is the wording of git-pipe-readers.sh. Alternatives: Raise only the floors named in the finding.
- [2026-12-22 05:59] ASSUMED (review) [gates-b#5]: compose.yaml and api/.env must each hold a serverVersion, instead of a numeric floor on copies — because Every clone needs those two; the other copies may come and go. Alternatives: A floor of 6 files.
- [2026-12-22 05:59] ASSUMED (review) [gates-b#6]: Cookie::fromString and a hand-written Set-Cookie header are refused outright, in the API and in infra/ — because The gate could not name such a cookie, and the tree has none. Alternatives: Parse the name out of the header text.
- [2026-12-22 05:59] ASSUMED (review) [gates-b#8/#9]: The page states stay in the gate's own list, with --states and --floor for fixtures. coming-gated also gets a floor, logical-direction does not — because Siblings keep reasoned lists in the script; logical-direction already refuses a missing tree or a failed search. Alternatives: An .allowed file; a floor on every gate.
- [2026-12-22 05:59] ASSUMED (review) [gates-b#10]: Hold every value to `:?` with two reasoned exceptions, rather than only rewording the sentence — because The finding's first fix; the promise is then checked by the gate. Alternatives: Reword to « the values listed »; make the two values required, which would stop a monitor already installed.
- [2026-12-22 05:59] ASSUMED (review) [setting-labels: label passed to a helper]: A bare `$labelKey` is accepted only when it is a string parameter in the same file, its literal being read where it is written — because VenuePlanSettings declares its settings that way today, with every key written out. Alternatives: Refusing every non-literal label and rewriting VenuePlanSettings' 16 declarations.

## Screens and texts

- [2026-12-22 05:59] ASSUMED (review) [web-shared-look#1]: Ask for Latin digits (-u-nu-latn) in every language — because docs/i18n/ar-glossary.md says Latin digits; SPEC on figures in the interface language. Alternatives: Only for Arabic, or only for some countries.
- [2026-12-22 05:59] ASSUMED (review) [web-shared-look#3]: Keep the choices on screen while the settings are unread or unreadable — because Closest to how reloads already keep the last known values. Alternatives: Hide the page until the settings are read.
- [2026-12-22 05:59] ASSUMED (review) [web-shared-look#7]: Ask once more, then refuse the navigation with the existing feedback.page_failed — because Same behaviour as a page whose code cannot be fetched. Alternatives: Open the page on the fallback language.
- [2026-12-22 05:59] ASSUMED (review) [web-shared-look#8]: The tour finds its place again after a navigation without taking focus — because web.md: the tour never blocks the page. Alternatives: End the tour on any navigation.
- [2026-12-22 05:59] ASSUMED (review) [web-shell-import#9]: « il y a 2 jours » rather than « avant-hier » — because One wording for every count of days, no special case per language. Alternatives: Intl's numeric: auto for two days too.
- [2026-12-22 05:59] ASSUMED (review) [figures: quantity]: A quantity is shown without padding zeros wherever the unit's decimals are not at hand — because What most siblings already did (amount: 0, and the private « plain » helpers). Alternatives: Always three decimals.
- [2026-12-22 05:59] ASSUMED (review) [figures: rate]: The percent sign and its space come from the language's own Intl format, through `| rate` — because Same as the existing `signed` pipe; the name `percent` is refused by value-direction.sh. Alternatives: A fixed no-break space and %.
- [2026-12-22 05:59] ASSUMED (review) [figures: file size]: Megabytes to a tenth from 1 Mo, whole kilobytes rounded up below, at least 1 — because The drop zone's sizeText, and the expense page's rounding up. Alternatives: Whole megabytes; rounding to nearest, as the quote page did.
- [2026-12-22 05:59] ASSUMED (review) [figures: custom number columns]: Written with the reader's decimal mark but not grouped — because A custom number may be a year or a code. Alternatives: Grouped as an amount.
- [2026-12-22 05:59] ASSUMED (review) [web-customers-fiscal#11]: The exported file keeps the plain rate; only the screen adds the percent sign — because Amounts and quantities are exported raw in the same way. Alternatives: Export « 19 % » as text.
- [2026-12-22 05:59] ASSUMED (review) [direction: names in sentences]: Set apart in PluralCompiler, for every right-to-left language and only for text values; counts are left alone — because The API already puts every typed value of a mail in a <bdi>; the code search found no such sentence that gets stored as data. Alternatives: A pipe added by hand at each call, or only the four pages the finding names.
- [2026-12-22 05:59] ASSUMED (review) [web-company#1 members list]: The members list is not read again when the person's own new role lacks the right to read users — because The read could only be refused, and would be said over a write that was kept. Alternatives: Read it anyway and say the refused read.
- [2026-12-22 05:59] ASSUMED (review) [web-shared-list#6 standing refusal]: The error of a refused write stays when a later or background read fails — because The refusal is what the person must act on. Alternatives: The latest failure wins, as before.
- [2026-12-22 05:59] ASSUMED (review) [web-shared-list#6 several writes in one call]: Calls that are really several writes (save then send, issue or validate) are allowed inside one write, each with a `write-steps: <why>` comment — because No read follows inside them; this is how the other gates here take exceptions. Alternatives: Split each into separate writes and add a half-done outcome to every screen.
- [2026-12-22 05:59] ASSUMED (review) [web-platform-licensing#10 busy]: The platform lists' reads are marked busy — because Closest siblings: the other lists do it. Alternatives: Leave them unmarked.
- [2026-12-22 05:59] ASSUMED (review) [web-platform-licensing#12 opened, not invited]: Close the form, open the company's sheet with the address filled in, and keep a failure toast up — because The company exists, so a second press would be refused as a name taken; the sheet is where an owner is invited. Alternatives: Stay on the form with an error, or undo the company.
- [2026-12-22 05:59] ASSUMED (review) [web-company#7 expired invitation, role gone]: The form starts on « member », says the role is gone, and offers neither « Renvoyer » nor an undo on withdraw — because Both could only be refused by the API. Alternatives: Leave the role empty and required.
- [2026-12-22 05:59] ASSUMED (review) [web-expenses-buying#7 lent phone]: The phone is told that the computer's screen says why (`products.photos.phone_refused`) — because The interceptor's words appear on the computer, not on the phone. Alternatives: Send the interceptor's own words to the phone.
- [2026-12-22 05:59] ASSUMED (review) [web-expenses-buying#7 file put back]: Quotes and stock losses hand back the whole refusal, as expenses do — because Closest sibling: expense-page. Alternatives: Return the code alone, which loses the reason.
- [2026-12-22 05:59] ASSUMED (review) [web-expenses-buying#7 company switch]: When an interceptor already said why, a refused pin or switch leaves no error and no toast; the switch or choice still goes back to what is true — because Same rule as RequestState: no error means it was already said. Alternatives: Keep the general sentence as well.
- [2026-12-22 05:59] ASSUMED (review) [shared#3]: Bound a workbook's number formats at 65,490 and refuse past it as unreadable — because A format's limit, classified « kept » in business-caps.allowed. Alternatives: An operator parameter.
- [2026-12-22 05:59] ASSUMED (review) [what counts as typed in a notification]: Names, references, document numbers and a quantity with its unit are isolated. Amounts, their currency code, days, moments, counts and translated labels stay in the sentence — because Same split as the printed documents, where a day or a figure keeps trans. Alternatives: Isolate every value.
- [2026-12-22 05:59] ASSUMED (review) [subjects]: Unicode isolates only around a value holding letters that read the other way than the mail's language — because The verdict named isolates as the only means; French and English subjects with Latin names stay unchanged. Alternatives: Always isolate; leave subjects as they were.
- [2026-12-22 05:59] ASSUMED (review) [overrides of role names]: Moved by a migration to the mails' texts. Where a company already worded the name there, that wording wins and the old row stays unread — because Nothing a company wrote is lost. Alternatives: Delete the old rows; keep the `roles` domain.
- [2026-12-22 05:59] ASSUMED (review) [room in the Arabic texts budget]: Delete four texts no screen reads and give the mail-stop page its own texts part (191 B left) — because The gate's own advice: move a page's words into a part. Alternatives: Raise the reserve, which needs a reason in the spec.
- [2026-12-22 05:59] ASSUMED (review) [privacy page, Arabic line]: « عنوان الشبكة الذي تتصل منه والمتصفح أو الجهاز المستعمل، لكل جلسة من جلساتك؛ ويُحفظ هذا العنوان أيضًا مع محاولات الدخول الفاشلة ومع ما يُسجَّل في السجلّ. » — because States what the code stores and promises nothing new. A draft for the lawyer; worth a proofread. Alternatives: Name only the sessions.
- [2026-12-22 05:59] ASSUMED (review) [app.texts.open]: Listed in ParametersReadTest as read by a test alone — because ShippedTextsTest classes the printed labels with it, by design. Alternatives: Move it out of the parameters.
- [2026-12-22 05:59] ASSUMED (review) [scope of the Arabic check]: The checks also refuse « استعادة » and « استرجاع » after « رمز / رموز », though no text uses them today — because They are the other usual translations of « recovery code », so a later text cannot bring in another name. Alternatives: Refuse only the names found in the tree.
- [2026-12-22 09:39] ASSUMED (review) [vendor of a paid expense]: It is given in the step that says the TEJ operation, by whoever may write expenses, only where the expense names none, under the Tunisian preset; no amount changes, and a vendor already named is refused another — because the month's file names a vendor on each certificate and a paid expense is no draft to correct, so one paid in words blocked its whole month for good. Alternatives: Refuse the payment of a withheld expense that names no vendor, which is a rule for the developer to choose; undo the payment.
- [2026-12-22 09:39] ASSUMED (review) [the words « Payé à » of that expense]: The vendor's record takes their place, and the journal says both fields changed — because the database and the domain already refuse an expense holding both. Alternatives: Keep both, which needs a migration.
- [2026-12-22 09:39] ASSUMED (review) [a unit switched off since]: The product's form offers its own unit, marked « unité désactivée », and the API says its name — because the API keeps such a unit on purpose, and the form refused every save of the product. Alternatives: Offer every switched-off unit to every product.
- [2026-12-22 09:39] ASSUMED (review) [the invoice of a note whose product was merged away]: A line may name the product kept or the one the note delivered — because the draft names the kept one by the merge itself. Alternatives: Rewrite the notes, which are issued documents.
- [2026-12-22 09:39] ASSUMED (review) [a decided company that leaves the filtered list]: The operator's page keeps showing the answer of the decision — because no endpoint reads one company alone. Alternatives: Clear the filter after a decision.

## Second pass: web-1-documents

- [2026-12-23 20:15] ASSUMED (review): The delivered toast is said as « corrigeable », the kind already used when a note is validated and delivered in one step (rule: every outcome is shown at once, one canon per family).
- [2026-12-23 20:15] ASSUMED (review): A saved line discount is replaced on a customer change only when it equals the former customer's default; any other saved rate is treated as given by hand (rule: never silent).
- [2026-12-23 20:15] ASSUMED (review): Retired units and taxes come in separate lists beside the offered ones, and a draft offers one only on the line or document that holds it (rule: the API already keeps them on a draft; one canon for the three documents).
- [2026-12-23 20:15] ASSUMED (review): A quote accepted and invoiced through its delivery notes gets its own sentence, separate from one already invoiced (rule: guide, never leave a false next step).
- [2026-12-23 20:15] ASSUMED (review): The live-reload gate now counts `peek` as a read, so the class is caught mechanically (rule: a fix is a class, with a gate where it can be found mechanically).

## Second pass: api-1-money

- [2026-12-23 20:15] ASSUMED (review): An invoice credited whole gives its note quantities back except those returned to stock, and a partial credit frees nothing. Rule: the wanted behaviour recorded in certification-2026-12.plan.md:74, and quotes already behave so.
- [2026-12-23 20:15] ASSUMED (review): A note part of which came back into stock cannot be cancelled, with its own message. Rule: goods return to stock once, and a refusal says its way out.
- [2026-12-23 20:15] ASSUMED (review): Notes already stuck are repaired by a data migration rather than left. Rule: a fix covers every member of its class.
- [2026-12-23 20:15] ASSUMED (review): Invoicing a quote with a deposit credited in part is refused with its way out. Rule: never a silent result; the sibling refusal deposit_still_draft does the same.
- [2026-12-23 20:15] ASSUMED (review): Characters XML cannot hold are dropped when the file is written, not refused when typed. Rule: an issued document keeps its text and cannot be edited.

## Second pass: web-2-products-buyinga

- [2026-12-23 20:15] ASSUMED (review): A customer keeps a default tax switched off since, as a product does. Rule: SPEC § 7, 2026-10-27 17:51 (an old stored value is refused only when changed); the tax regime still refuses an excluded tax.
- [2026-12-23 20:15] ASSUMED (review): A held switched-off tax is shown marked and can be taken off, never offered to a record that does not hold it. Rule: the same treatment as the documents' retired taxes and the product's switched-off unit.
- [2026-12-23 20:15] ASSUMED (review): A price filled in by a pick gives way to the next pick and a typed one is kept. Rule: the order line's description already behaves this way.
- [2026-12-23 20:15] ASSUMED (review): purchase_order is dropped from the vendor purchases' kinds rather than adding received orders to the list. Rule: no new feature, and the API makes no line from an order.

## Second pass: api-2-rights

- [2026-12-23 20:15] ASSUMED (review): Listing and restoring a deleted credit note draft also ask invoice.credit (rule: CreditNoteRight, whatever changes one).
- [2026-12-23 20:15] ASSUMED (review): delivery_note.read is asked by the five invoicing routes (rule: their siblings ask theirs; no built-in role loses anything).
- [2026-12-23 20:15] ASSUMED (review): An operator's invitation to a pending signup that already has an owner is refused, and one already sent answers as a link no longer usable (rule: a company that still has an owner gets new owners from them alone).
- [2026-12-23 20:15] ASSUMED (review): Support is not opened to a company closed since the page was read (rule: a closed company is read-only).
- [2026-12-23 20:15] ASSUMED (review): A passkey made on another name still asks for a second factor but never counts as one left (rule: a password alone must not become enough). Where one is required and only such keys remain, the step-up still asks the passkey and the way out is app:mfa:replace --with-passkeys.
- [2026-12-23 20:15] ASSUMED (review): app:mfa:replace on a passkey-only account without --with-passkeys changes nothing, says so and exits 0 (rule: same as its existing nothing-to-replace answer).

## Second pass: web-2-products-buyingb

- [2026-12-23 20:15] ASSUMED (review): An emptied reorder point is cleared as the cross does, undo offered; rule: undo first, and the screen's own sentence saying empty means no alert
- [2026-12-23 20:15] ASSUMED (review): Dead name_taken removed for customers and expenses too, and the retry given to the invoice, quote, delivery note and stock count pages; rule: a fix is a class
- [2026-12-23 20:15] ASSUMED (review): An answer about a TEJ month left meanwhile is not said; rule: a refusal never shows under another value
- [2026-12-23 20:15] ASSUMED (review): docs/plans/s522-triage.md gains a line saying five failures were misfiled there as refusals, and the read-retry floor goes from 44 to 50, today's count

## Second pass: api-3-records

- [2026-12-23 20:15] ASSUMED (review): A row older than its new column reads today's setting, as import_run.undoable_until does (migrations are additive).
- [2026-12-23 20:15] ASSUMED (review): A file taken off keeps the company's undo window, not the time files are kept (RecordsUndoWindow's own rule).
- [2026-12-23 20:15] ASSUMED (review): Records named by id alone are held by one listener reading the declared references rather than by each use case (a fix is a class).
- [2026-12-23 20:15] ASSUMED (review): A draft that already named a product merged away before it was read can still be saved; only sending refuses it (a document keeps what it names).
- [2026-12-23 20:15] ASSUMED (review): A foreign key refusal answers busy like a unique one, only when nothing was committed yet; the recurring warning in the log is the tell for a bug.
- [2026-12-23 20:15] ASSUMED (review): The replay command leaves the failure recorded when nothing moved, as its twin for invoices does.
- [2026-12-23 20:15] ASSUMED (review): The two-writes-met classes moved to Shared/Infrastructure/Doctrine/Meeting because the folder passed the 25-file cap (SourceLayoutTest).
- [2026-12-23 20:15] ASSUMED (review): The merge undo writes data_erasure_row by SQL, as UnnamedFiles already reads both tables of copies.

## Second pass: web-3-stock

- [2026-12-23 20:15] ASSUMED (review): #6: equal lines are marked and the sheet refused, not added up. Rule: guide, never choose silently; the API also refuses the same place twice
- [2026-12-23 20:15] ASSUMED (review): #5: the page asks for a place instead of taking the default one. Rule: never silent
- [2026-12-23 20:15] ASSUMED (review): #3: scans are still taken while a sheet is being recorded, and undoing a scan takes back that scan alone. Rule: nothing lost, undo first
- [2026-12-23 20:15] ASSUMED (review): #12: the form follows the picker instead of locking the product. Rule: context filled in and changeable (CLAUDE.md, SPEC § 7 2026-10-09 10:31)
- [2026-12-23 20:15] ASSUMED (review): #13: the panel asks the cost instead of saying the average is used, without the before/after figures the Stock page shows. Rule: one canon per family
- [2026-12-23 20:15] ASSUMED (review): Gates: the live-reload.sh exemption for place-movement.ts is removed, as the gate asked, because the panel now listens to stock changes; the read-retry.sh floor goes from 50 to 55, today's count. Rule: a fix is a class

## Second pass: api-4-workers

- [2026-12-23 20:15] ASSUMED (review): Clock: one minute of tolerance, and after a put-back the schedule counts from now
- [2026-12-23 20:15] ASSUMED (review): Renderer: three unanswered in a row end the pass; a 503 counts as no answer (unverified against Gotenberg's documentation)
- [2026-12-23 20:15] ASSUMED (review): One shared PassFailures port for every pass, as the finding asks
- [2026-12-23 20:15] ASSUMED (review): Reminders: stages reached by yesterday are recorded before the hour
- [2026-12-23 20:15] ASSUMED (review): A replay that moved nothing exits 1 even where no line keeps stock, the message saying which (never silent)
- [2026-12-23 20:15] ASSUMED (review): The behind-a-job limit is an operator's parameter of two hours (everything parametrized), so an endless job is still reported
- [2026-12-23 20:15] ASSUMED (review): A failed start step warns instead of failing (ruling F13, 2026-11-01 21:13)
- [2026-12-23 20:15] ASSUMED (review): Wordings are copied, not moved, the one written last in force (a rollback runs the previous release on the current data)
- [2026-12-23 20:15] ASSUMED (review): A subscription's day past the last one is refused only when changed (ruling 2026-10-27 17:51, as the expertise file generalises it)
- [2026-12-23 20:15] ASSUMED (review): Deep health on the schedule's own last pass not built: a new feature

## Second pass: web-4-plana

- [2026-12-23 21:19] ASSUMED (review): a#4: the undo is refused rather than carried over newer work, by the rule « Rétablir »'s undo already states on this page (work begun since is not overwritten by what was let go).
- [2026-12-23 21:19] ASSUMED (review): a#2: work done during a save is kept rather than the board held, by the page spec's own rule that a click swallowed because something is in flight is the worst dead control.
- [2026-12-23 21:19] ASSUMED (review): a#2: a new place's code or name retyped while it is being saved cannot travel with the plan, so a toast says it was saved as sent (never silent); that toast replaces the saved one, so that save offers no « Annuler ».
- [2026-12-23 21:19] ASSUMED (review): a#4: « Rétablir »'s undo now says « the plan has been changed again since » when the person's own work is the reason, in place of live.undo_refused, which spoke of another version saved.

## Second pass: web-4-planb

- [2026-12-23 21:19] ASSUMED (review): Locking a layer keeps a shape whose form is open, as isLocked's comment promises (« its form is untouched »); hiding the layer closes that form, and the draft keeps its changes.
- [2026-12-23 21:19] ASSUMED (review): A locked shape chosen from the list offers no handles and stays out of a group's drag; keys and form still work on it. Rule: isLocked's comment, a locked layer stops answering the pointer.
- [2026-12-23 21:19] ASSUMED (review): A movement being recorded keeps its place when its layer is hidden. Rule: nothing typed is lost.
- [2026-12-23 21:19] ASSUMED (review): Space stays the page's while the whole floor is shown, since the plan cannot move then; this follows the finding's own proposed fix.

## Second pass: web-6-companya

- [2026-12-23 21:19] ASSUMED (review): Members: with several roles offered and no « membre », the role starts empty and required rather than on the first one (guide, never choose; no right granted unseen)
- [2026-12-23 21:19] ASSUMED (review): Reports: two texts, since a report of today has no period to shorten (mistake-proofing says only what is true)
- [2026-12-23 21:19] ASSUMED (review): Texts: taking back a wording already gone stays 204, not a conflict (a lost answer resent is already done)

## Second pass: web-6-companyb

- [2026-12-23 21:19] ASSUMED (review): web-company#10: the failed roles read is said only to holders of user.write or company.settings, since the API always refuses that list to a plain reader. The role filter itself is left to S0.10y2, which the plan records as the developer's call.
- [2026-12-23 21:19] ASSUMED (review): web-company#9: ticks typed for a role deleted elsewhere go with its editor, as nothing could save them; the outcome is said (rule: every outcome shown, never silent).
- [2026-12-23 21:19] ASSUMED (review): web-company#12: a sentence of its own instead of the list's fallback text, because « déconnecté de Appareil inconnu » is not correct French.
- [2026-12-23 21:19] ASSUMED (review): web-platform-licensing#17: when a page already read fails to read again, the line shows above the content instead of replacing it (rule: nothing typed is lost).

## Second pass: web-8-scan-phone

- [2026-12-23 21:19] ASSUMED (review): #5: a different code replaces the open product card, the same code keeps it. Rule: a result is never silent (CLAUDE.md, deciding while the developer is away).
- [2026-12-23 21:19] ASSUMED (review): #4: a pairing refused without a clear end is given up after 90 s, the time after which the API itself lets a silent pairing lapse.
- [2026-12-23 21:19] ASSUMED (review): #7: retry is offered only for a camera that stopped and a decoder that did not load, through the shared app-read-failed line the read-retry gate requires; the browser's own refusals keep their text without a retry.
- [2026-12-23 21:19] ASSUMED (review): #0 and #5 texts: scan.phone.found, retired, unknown and photo moved from the root texts to phone-scanner/, the only page that says them, to stay inside the screen-texts budget (Arabic root file has about 540 bytes left; the gate warns).

## Second pass: api-5-tests

- [2026-12-23 21:19] ASSUMED (review): The rights each write route asks are written out in the test, not read from the code, so a changed permission constant is seen (rule: sabotage the invariant).
- [2026-12-23 21:19] ASSUMED (review): A validator decorator registered in when@test only lets a sweep's empty body reach the guard; production wiring is untouched.
- [2026-12-23 21:19] ASSUMED (review): « Issued » lives in the domain enum as an exhaustive match and InvoiceRules is held to it by a test (rule: one canon per family).
- [2026-12-23 21:19] ASSUMED (review): Two repositories stay allowed by name in MergedRecordFoldTest, each with its reason; a second hand fold in those two files would not be refused.

## Second pass: web-5-autha

- [2026-12-23 23:13] ASSUMED (review): The closed company's account page reloads at the same address when the company opens again: the router ignores a same-address navigation, so it is the way that page leaves at all.
- [2026-12-23 23:13] ASSUMED (review): Pressing a passkey button that was switched off since the page opened withdraws it and says why (rule: never silent; the demo's twin does the same).
- [2026-12-23 23:13] ASSUMED (review): A scan or choice met by a server error is dropped and said by a toast, not kept to resend: a photo in the same case is already dropped, and the finding allowed either.

## Second pass: web-5-authb

- [2026-12-23 23:13] ASSUMED (review): #8: one toast naming the address and the company, with no « connectez-vous », so it is true whoever is signed in (rule: every outcome is said).
- [2026-12-23 23:13] ASSUMED (review): #9: only refusals about the account (locked, disabled, operator outside, second factor to set up) leave the page; any other stays in the dialog, said by its code (rule: never silent, nothing typed is lost).
- [2026-12-23 23:13] ASSUMED (review): #15: the sentence stays general, true of a lost network and of a server error, as the two-step page's own line does (rule: one canon per family).
- [2026-12-23 23:13] ASSUMED (review): #16: the typed password is forgotten rather than savedAndLeaving() called, which would stay pending on the closed company's account page, where no leave question is asked.

## Second pass: web-7-lists-import

- [2026-12-23 23:13] ASSUMED (review): Withdrawn custom choice: offered to the record that holds it alone, marked « (choix retiré) ». This is the existing canon for a tax or a unit switched off, and the API's own rule that a value resent as stored is kept; the form's oneOf rule was not loosened.
- [2026-12-23 23:13] ASSUMED (review): Customer screen with its establishments unread and none remembered on the device: it waits and offers « Réessayer » rather than saying the default establishment's stock (rule: never silent).
- [2026-12-23 23:13] ASSUMED (review): Import report whose run « Imports récents » does not name: the undo stays offered and the API decides.
- [2026-12-23 23:13] ASSUMED (review): The customer screens' connection hears only what changed, never the notifications, which the API refuses while the customer screen holds the sign-in.

## Second pass: web-9-e2e

- [2026-12-23 23:13] ASSUMED (review): e2e#0: took the finding's own alternative (point the case at an existing route) because deleting the folder was refused by the permission check; whether to delete web/e2e-design is left to the developer
- [2026-12-23 23:13] ASSUMED (review): e2e#9: split the walk into one scenario per scheme, 152 s each instead of 180 s for both, by the rule that a test's timeout is never lengthened
- [2026-12-23 23:13] ASSUMED (review): e2e#8: the new invoice scenario sets a 60 s timeout, as other multi-step scenarios do, since it holds two documents and two scanned dialogs
- [2026-12-23 23:13] ASSUMED (review): e2e#3: extended to direction.spec, record-tracks and the signed-out /customer-display walk, by the rule that a fix is a class

## Second pass: w3-stock-plan

- [2026-12-23 23:13] ASSUMED (review): A floor's unsaved work is said in its form before the delete, not in the shared delete toast: guide, and undo first with no question asked.
- [2026-12-23 23:13] ASSUMED (review): A layer reached while hidden is shown again rather than explained in a message: every outcome shown at once.
- [2026-12-23 23:13] ASSUMED (review): The version starts at a drawn number, with no migration, and #[ORM\Version] is dropped on TextOverride and Setting: every writer already holds the row's lock, and the previous release still runs on the same schema.
- [2026-12-23 23:13] ASSUMED (review): Settings, the cost history and the substitutes were fixed in the same change: a fix is a class.
- [2026-12-23 23:13] ASSUMED (review): Tests asserting literal versions 1 and 2 now read the first version and expect +1; they also passed on the old code, so nothing was loosened.

## Second pass: w1-review

- [2026-12-23 23:13] ASSUMED (review): A database trigger forgets a promise with its request, rather than extra columns: the release before cannot be changed, and a fix covers its whole class (CLAUDE.md, « A fix is a class »).
- [2026-12-23 23:13] ASSUMED (review): Every column naming a record by its id alone is held while it is deleted, rather than a flag per column: the class's own rule is that no caller has to remember.
- [2026-12-23 23:13] ASSUMED (review): A message counts as held by its stamp or by its locked row, so a dead consumer is still reported (every outcome shown).
- [2026-12-23 23:13] ASSUMED (review): Role names follow their move only over a copy; the company's own wording of the mails is never replaced (rule recorded in migration Version20261222013600).
- [2026-12-23 23:13] ASSUMED (review): A copy goes when its source wording was taken back, even if reworded since: taking it back on the release before is always the later act.
- [2026-12-23 23:13] ASSUMED (review): docs/SPEC.md § 7 entry on returned quantities is logged ASSUMED (review), for the developer to ratify.
- [2026-12-23 23:13] ASSUMED (review): One bad document must not hold back the rest (pick of 2026-11-06 16:23), and the worker must not be held for a quarter hour: a blank page tells the two cases apart, and a pass waits in vain for twelve pages at most.
- [2026-12-23 23:13] ASSUMED (review): The old units are mailed to the developer once and then stay in `twes status`: they can only be written again with sudo (every outcome shown, no repeated alert).
- [2026-12-23 23:13] ASSUMED (review): New sentence cost_choice.figures_unread (fr, en, ar): the existing one says the choice is missing, which is untrue once it is kept (guide, never mislead).

## Second pass: web-10-texts

- [2026-12-23 23:24] ASSUMED (review): « entreprise » is the one French word for the company, never « société » (rule: one thing has one name). About three texts in four said it already, and it also fits a sole trader. The menu now reads « Entreprise » and « Profil de l'entreprise ».
- [2026-12-23 23:24] ASSUMED (review): « tarif » replaces « liste de prix » (same rule): it is the word of the menu and of the page.
- [2026-12-23 23:24] ASSUMED (review): « Commande fournisseur » names the record everywhere; « Bon de commande » stays only for the printed document, whose title it is.
- [2026-12-23 23:24] ASSUMED (review): In Arabic « صلاحية » is the word for an expiry (most texts already used it) and « حائط » for a wall (the stock plan's own word).
- [2026-12-23 23:24] ASSUMED (review): An unpaid company is « bloquée » / locked on its members' waiting page too, not only on the operators' page (rule: a fix is a class).
- [2026-12-23 23:24] ASSUMED (review): The parity rule « chooses over the French plurals » changed: Arabic must still choose wherever French does, and may now also choose where the French word does not change, as with « mois ». A new, stricter case refuses an Arabic count set bare before a noun.
- [2026-12-23 23:24] ASSUMED (review): The dated entries of docs/SPEC.md § 7 and docs/release-26-install-day.md keep the old name « société ». These picks are not logged in § 7.

## Second pass: w3-web-forms

- [2026-12-24 00:38] ASSUMED (review): Schedule dialogs stay open and send themselves. Rule: one canon per family, the form dialogs' existing one.
- [2026-12-24 00:38] ASSUMED (review): The vendor page's tab goes in the address with the customer's. Rule: a fix is a class.
- [2026-12-24 00:38] ASSUMED (review): Replacing one open contact with another asks first. Rule: the list editors' existing canon.
- [2026-12-24 00:38] ASSUMED (review): The stock plan's forms use the liveRecord merge; a change made over an older version is still refused by the server. Rule: one canon per family.
- [2026-12-24 00:38] ASSUMED (review): A refused merge hides its preview but keeps the choice of record, since another choice can lift the refusal. Rule: guide, never choose.
- [2026-12-24 00:38] ASSUMED (review): Status counts answer filter_refused as their list does; other reads take the default reasons. Rule: one canon per family.
- [2026-12-24 00:38] ASSUMED (review): A withholding among an expense's taxes is said to be entered when the expense is paid, as the expense screen already does; no fiscal rule added. Rule: a refusal says what to change.
- [2026-12-24 00:38] ASSUMED (review): An owner's address being typed when an owner arrives stays on screen. Rule: nothing typed is lost.
- [2026-12-24 00:38] ASSUMED (review): Scanning several pieces with no serial number makes one line a piece, and a label naming a number counts one whatever multiplier was typed. Rule: the stock movement form already counts a serial number as one piece.
- [2026-12-24 00:38] ASSUMED (review): A bare markAllAsTouched() is refused by ESLint rather than by a new shell gate, and web.md says so. Rule: a gate where the class can be found mechanically.

## Second pass: w3-records

- [2026-12-24 00:38] ASSUMED (review): A contact put back follows its merge instead of being refused, reversing the 2026-12-11 00:58 entry; logged ASSUMED (review) in stable-release.plan.md (rule: one canon per family).
- [2026-12-24 00:38] ASSUMED (review): Once a company has an owner, an owner invitation from a platform operator who is no member, or from a deleted account, no longer works, and its link says so before the form (rules: only its owners invite the next; every outcome shown at once).
- [2026-12-24 00:38] ASSUMED (review): Customer and vendor numbers keep text order (an existing test holds it).
- [2026-12-24 00:38] ASSUMED (review): An item a pass could not do is logged and left to the next pass (the existing PassFailures canon).
- [2026-12-24 00:38] ASSUMED (review): A note of an invoice discounted on the whole says its line's part of that discount as an amount, taken from the invoice's own totals (rule: a note reads what the customer was billed).

## Second pass: w3-web-canon

- [2026-12-24] ASSUMED (review): The typing pause is 300 ms on every screen: SPEC § 7, 2026-09-17 ruling 3, and one canon per family
- [2026-12-24] ASSUMED (review): A price review waits for the options instead of showing a figure from a guess: guide, never guess
- [2026-12-24] ASSUMED (review): ReadFailed adds the API's answer with the existing feedback.unknown_refusal sentence and nothing for a lost connection: the canon the row states, no new text
- [2026-12-24] ASSUMED (review): The customer screen names no code, because a customer reads it
- [2026-12-24] ASSUMED (review): Row 13: no shared cache was built; each holder hears the kinds it shows instead (a fix is a class; stale screen), since a cache would trade one request for a freshness risk
- [2026-12-24] ASSUMED (review): A new product, customer or expense form also reads its choices again when they change elsewhere, keeping what is typed: every outcome shown at once in every tab
- [2026-12-24] ASSUMED (review): A support access that ends by its own time says nothing about the owner: unchanged behaviour

## Second pass: w3-states

- [2026-12-24] ASSUMED (review): An undo already undone is said as success (the ALREADY_UNDONE canon)
- [2026-12-24] ASSUMED (review): The price review's state is told before its version (S1.8k ruling)
- [2026-12-24] ASSUMED (review): A 404 on a delete or a merge reads the record again (S1.8k7's canon)
- [2026-12-24] ASSUMED (review): A photo is handed over once, then once more, then let go (the row's own words). This supersedes the 2026-10-09 ASSUMED 'deleted as taken'; I did not edit that entry in SPEC section 7
- [2026-12-24] ASSUMED (review): Every request still holding the ended session gets the 401 that names its end; a changed password offers to sign in again, a deletion never does
- [2026-12-24] ASSUMED (review): The old computer's marks are dropped at import, not at export, so archives already made are covered
- [2026-12-24] ASSUMED (review): A wording goes back to the release before only when the original is the same (never choose the words of a text that differs)
- [2026-12-24] ASSUMED (review): A bucket is waited for 10 s, an upload 60 s as before: with a 1 s bound a 24 MB upload still moving was cut, because only received bytes count as activity

## Second pass: w3-rulings

- [2026-12-24] ASSUMED (review): Ruling 1: goods are marked only when the earlier invoice is credited whole; one still standing bills its own sale, so its copy is another
- [2026-12-24] ASSUMED (review): Ruling 1: what is still out is counted over every invoice of the same goods, and only the remainder leaves stock
- [2026-12-24] ASSUMED (review): Ruling 1: a returned tick on a credit note of goods already out brings them back against the original sale; without the tick nothing moves
- [2026-12-24] ASSUMED (review): Ruling 1: goods already out ask for no lot and no receiver, and leave nothing to deliver
- [2026-12-24] ASSUMED (review): Ruling 1: PDF, exports and recurring drafts deliberately leave the mark; a list says the mark but not the quantity or the earlier invoice
- [2026-12-24] ASSUMED (review): Ruling 2: the missing vendor can be chosen with the payment; the refusal stands with the Vendors module off, said on the rate; a 0 % rate with no vendor stays allowed
- [2026-12-24] ASSUMED (review): Ruling 3: the days of the expense and of its payment must both be in an open period; a vendor switched off since is accepted so that undo always works; an expense naming no vendor is refused
- [2026-12-24] ASSUMED (review): Ruling 4: every VAT at 0 % whose tax words no mention is named, on credit notes too; a line with no VAT at all is outside the ruling; the preview is read again at each issue click

## Second pass: w5-web

- [2026-12-24] ASSUMED (review): A document refused for its state is read again and says why in a toast: the canon its cancel, validate and issue already follow.
- [2026-12-24] ASSUMED (review): A changed bulk selection names the first invoice that moved, in the order sent; the preview read again under it shows the others (every outcome shown at once).
- [2026-12-24] ASSUMED (review): A price review refused with no known reason is said by its code, no longer guessed as « already settled » (a refusal is told by its reason).
- [2026-12-24] ASSUMED (review): The empty-catches floor goes from 105 to 90, with the tree at 103: silent catches are meant to go down, and the gate went red when two of them were replaced by words.

## Second pass: w4-last

- [2026-12-24] ASSUMED (review): A note drafted from a quote hands over only what is not already out with its credited invoice family (docs/SPEC.md § 7, 2026-12-23 22:37)
- [2026-12-24] ASSUMED (review): A copy of an invoice credited whole bills its delivery notes again, up to what is left on them, and what came back is billed apart (docs/SPEC.md § 7, 2026-12-23 21:35); one expectation of testGoodsADeliveryNoteHandedOverAreFoundOutToo changed with it
- [2026-12-24] ASSUMED (review): The three start steps go on past a failing company, then still fail the start (never silent)
- [2026-12-24] ASSUMED (review): Subscription versions use DrawnVersion, the canon settings and texts already follow; tests naming literal versions 1, 2 and 3 now use the version read
- [2026-12-24] ASSUMED (review): A credit note's service line already marked as returned keeps its box, so the mark can be taken off (every input has a way back)
- [2026-12-24] ASSUMED (review): A place whose layer was hidden during a movement is let go when the movement closes, as hiding a layer already does
- [2026-12-24] ASSUMED (review): With no tree recorded green and no branch on the remote, a documents change gets the whole gate (the stricter side)

## Second pass: rA-web

- [2026-12-24] ASSUMED (review): web-goods-1: other goods, or another lot of the same goods, scanned into a shared count or receipt keep the places and empty the quantities; a hand pick keeps them. Rule: one canon per family, as the single-place form has a scan replace the quantity and a pick keep it.
- [2026-12-24] ASSUMED (review): web-goods-2: a location label scanned into a shared movement adds its place and never changes an existing row. Rule: SPEC § 7, 2026-10-06 12:49, a scanned label fills the place on an open movement.
- [2026-12-24] ASSUMED (review): rights-2: the person is still sent to sign in, with words saying another change came first. Rule: a new password ends every session, and every outcome is said.

## Second pass: rA-api

- [2026-12-24] ASSUMED (review): money-1: Invoice completes() stays on its money basis, since changing it would change when the stamp is given back, a fiscal matter (never invent a fiscal rule).
- [2026-12-24] ASSUMED (review): money-2: a quote's earlier invoice is the one it names, or, when that is a draft given up whose lines say nothing or that was erased, the last invoice issued from the quote (§ 7 2026-12-23 22:37 (1): goods already out move no stock).
- [2026-12-24] ASSUMED (review): goods-1: an undo moves no price and opens no review; a restore offers the margin for review and moves no price (an undo puts back what was, never a value typed since).
- [2026-12-24] ASSUMED (review): goods-2: a receipt line in another unit than its product's moves nothing and is said, rather than refusing the receipt (§ 7 2026-09-15, no unit converts into another; StockIntake already lets an order record goods whose stock is not kept).
- [2026-12-24] ASSUMED (review): goods-2: whoever receives is told in the answer; the other stock keepers get no notice, which would need a new notification kind and its texts (no new feature).
- [2026-12-24] ASSUMED (review): rights-1: reading counts as using a company, but the bell, the live connection's renewal and /api/auth/me do not, since an open page asks them by itself (§ 7 2026-10-28 23:40, 30 minutes idle).

## Second pass: rA-ops

- [2026-12-24] ASSUMED (review): The mark is written by the printed restore block, not by `hold on`: hold serves other restores too, and the block is the only place that knows which release is left (rule: fix the origin).
- [2026-12-24] ASSUMED (review): charter-names.sh extended to the rules files and CLAUDE.md (rule: CLAUDE.md § Process, a gate is added where the class can be found mechanically).
- [2026-12-24] ASSUMED (review): SPEC § 4 now says the entities' mapping wins over the table and lists the remaining tables by family, not column by column (rule: SPEC line 5, amend in place).

## Second pass: rA2-web

- [2026-12-24] ASSUMED (review): money2-1: an id merged away answers with the kept record's rows, by the recorded rule on alias ids (SPEC § 7, 2026-10-20 16:49).
- [2026-12-24] ASSUMED (review): web-documents2-1: only substitutes counted in the line's own unit are offered, since no unit converts into another.
- [2026-12-24] ASSUMED (review): web-documents2-2: the API says whether a discount is a share given back; after a save as an amount the screen alone cannot tell a share from a typed one. This follows the documented fiscal rule that only a discount given as an amount is shared (docs/fiscal/TN.md § 4a).
- [2026-12-24] ASSUMED (review): web-platform2-settings-blocked: a held choice switched off since stays offered and marked as such, as the other forms do; an unread one shows its code.

## Second pass: rA3-int

- [2026-12-24] ASSUMED (review): Finding 2 also covers a renamed role and a company removed after its retention, by the rule that a fix is a class: the switcher shows both.
- [2026-12-24] ASSUMED (review): Finding 5: the settings' routes were moved rather than the form field or the toast, because most visits never open them; the other two are needed by the sign-in page and the shell anyway.
- [2026-12-24] ASSUMED (review): The legal pages are now matched before the shell, so reading one does not fetch the settings' routes.

## Second pass: rA4-web

- [2026-12-24] ASSUMED (review): stock-whereabouts answers a merged-away product under the id asked, with the kept product's places, because a note validated before the merge still asks with the old id
- [2026-12-24] ASSUMED (review): The document is named inside the dialog title by its number and party, with no new text, and `subject` is required so an opener that omits it does not compile
- [2026-12-24] ASSUMED (review): The four new read-failure sentences say choices « peuvent manquer », since a later read can fail over choices already read; they sit in the settings, reports and activity text parts because the main ar.json has 174 B left

## Second pass: rA2-api

- [2026-12-24] ASSUMED (review): goods2-1: a place put back retakes the main role only from the place its delete handed it to; rule: one canon per family, as ContactRemovals does
- [2026-12-24] ASSUMED (review): whole2-left-out-cause-is-the-unit-only: one sentence naming every possible cause rather than a new notification kind; rule: never silent, no new feature
- [2026-12-24] ASSUMED (review): returned-on-service: a mark the draft already holds for that product still saves, as the finding asks; any newly set one is refused; rule: a mistake is said, never silent

## Second pass: rB-web

- [2026-12-24] ASSUMED (review): An API refusal that answers after the person moved to another tab brings them back to the record's tab: every outcome is shown at once, never silent (CLAUDE.md § Process).
- [2026-12-24] ASSUMED (review): A file's refusal is forgotten when its record is opened, not when it is reread, as the legal text's forgetBodyRefusal already did (one canon per family).
- [2026-12-24] ASSUMED (review): A list's pick source gives either byIds (the API answers) or held (the page keeps the records). Two spec assertions on byIds, expenses and stock movements, now read held and assert the same names.

## Second pass: rB2-int1

- [2026-12-24] ASSUMED (review): rights2-3: refuse the format rather than jump the sequence past the numbers given. Rule: SPEC § 7 2026-09-15, a number the series already gave is refused on the format, and numbering stays gapless

## Second pass: rB2-web1

- [2026-12-24] ASSUMED (review): A scan made while a movement is being saved waits for the answer instead of filling the form at once: kept by value, the same lot scanned again would have been added to the quantity already being recorded (rule: nothing silent, no double record).
- [2026-12-24] ASSUMED (review): A scan waiting on a save that is then refused is not taken, and a new text says so, inventory.scan.not_recorded in fr, en and ar (rule: every outcome shown). With two scans waiting on the same refused save, only the first is held back; the second fills the form.
- [2026-12-24] ASSUMED (review): Member invitation: if the address or the role changed during the save, both stay, so the next person is never given another role unseen.
- [2026-12-24] ASSUMED (review): Expense whose rate is revised elsewhere: a total typed keeps the total (SPEC § 7, 2026-10-14 20:29: a one-line bill takes the receipt's total); a saved net only shown taxes included keeps the net, so nothing becomes unsaved by itself.

## Second pass: rB2-web2

- [2026-12-24] ASSUMED (review): When the companies cannot be read again, a company whose support access has run out is dropped from the kept list. Rule: an ended grant is no longer offered (CompanyFacade's own documented behaviour).
- [2026-12-24] ASSUMED (review): « TVA à vérifier » left in TODO.md. Rule: the batch says to leave a label that names something of the shop's own files.
- [2026-12-24] ASSUMED (review): docs/release-26-install-day.md corrected with TODO.md. Rule: a fix is a class, and it quoted the same missing label.

## Second pass: rB-api

- [2026-12-24] ASSUMED (review): Operators are offered the bell alone, no mail, for the kinds also told to owners: today's behaviour kept as the default (parameter rule).
- [2026-12-24] ASSUMED (review): A rank the application gave again counts as no person's change, so undoing a merge puts the place back; where several merged records compete for one place, the first merge made is put back first (basis: what someone filed elsewhere since stays as they set it).
- [2026-12-24] ASSUMED (review): Muting a notification kind is said to the person's other tabs too, as reading is (a fix is a class).
- [2026-12-24] ASSUMED (review): Under notify, a computer already mailed for a marked release is mailed once more when the next release brings the same mend while neither is installed (every outcome is told, once per release).
- [2026-12-24] ASSUMED (review): A mark on a tag the newest release does not hold is not read, since that release does not bring its mend.

## Second pass: rB3-web

- [24 December 2026, morning] ASSUMED (review): The words moved out of the first page's texts are those of the company setup pages (establishments, numbering, own fields, modules), read only on their four routes. Rule: one texts file per language per feature, and never raise the reserve.
- [24 December 2026, morning] ASSUMED (review): ShippedTextsTest's floor now counts the main file and every part (over 6350) instead of the main file alone (over 3000), which the move turned red. It is higher in total, and moving words between files no longer trips it. Please review, as it changes an existing test's floor.
- [24 December 2026, morning] ASSUMED (review): A wrong document accent colour now also says its error under the field. Rule: a wrong field says why, one canon per family.
- [24 December 2026, morning] ASSUMED (review): A stock move whose undo met no answer, or a code without words, now says that failure instead of « ce qui a été déplacé n'est plus là où il a été posé », which nothing proved; any refusal is now said by the toast alone, not on the page too. Rule: never silent, no unproven claim.

## Second pass: rB2-merge

- [24 December 2026, morning] ASSUMED (review): ASSUMED (review): undoing one of several crossing merges leaves exactly what the others alone would have made. Basis: undo first, each merge is undone alone.
- [24 December 2026, morning] ASSUMED (review): ASSUMED (review): a supplier link a person removed from the kept product stays removed when another merge is undone, but the product given back gets back what was its own. Basis: the existing test and rule that an undo never restores what a person took off.
- [24 December 2026, morning] ASSUMED (review): ASSUMED (review): a cancelled draft keeps its figures in a column of its own, not in the issued-figure columns, because other credit notes read those as amounts really credited.
- [24 December 2026, morning] ASSUMED (review): ASSUMED (review): drafts already cancelled are not backfilled. Basis: never invent a fiscal figure.

## Second pass: rB3-api

- [24 December 2026, morning] ASSUMED (review): When the main contact or photo leaves with an undo, the first pending merge's one takes the role, then the order its records were chosen in. Rule: CustomerMerges' own, the first merged away customer's in the order chosen, so the result is what the remaining merges alone would have given.

## Second pass: rB4-walk

- [24 December 2026, morning] ASSUMED (review): The establishment's main stock place was fixed with the session record: same class, a row written by a first read.
- [24 December 2026, morning] ASSUMED (review): A 5xx problem keeps its own detail with debug off, because the finding asks for type, title and detail debug on or off. Any other error still says nothing of itself.
- [24 December 2026, morning] ASSUMED (review): A link the browser follows itself keeps an HTML page rather than problem JSON, in line with the existing unavailable-link convention.
- [24 December 2026, morning] ASSUMED (review): Lines switch to rows on a measured overflow rather than at a fixed width, since the width needed depends on the language and the figures.
- [24 December 2026, morning] ASSUMED (review): The list table was not given the new focus stop, as each of its headings already holds a keyboard-focusable handle; a comment the gate requires says so.
- [24 December 2026, morning] ASSUMED (review): The last commit was amended once before any push, because its spec helper broke the application's type-check.

## Second pass: rB5-web

- [24 December 2026, morning] ASSUMED (review): A sentence about two days is tied to both fields, and a received row's sentence to its fieldset (rule: a fix is a class; every outcome said where its subject appears)
- [24 December 2026, morning] ASSUMED (review): Exemptions of the new texts gate are listed with their reason in scripts/gates/screen-texts-opened.allowed, mainly the /new pages' saved-record banners, which cannot show there
