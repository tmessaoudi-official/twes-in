# certification-2026-12 Plan

## Goal
The developer asked on 2026-12-21: verify and certify everything implemented here, in as many rounds as it takes, until no
finding of any severity (P0 to P4) is left.

What « clean » means here: for a layer below, two rounds in a row with fresh reviewers found nothing new, every check
that can run was run, and every one that could not is named. It is a statement about that layer, never « no bug exists ».

## Decisions Log
- [2026-12-21 22:18] AGREED: Certify everything implemented here, in as many rounds as it takes, until no finding from P0 to P4 is left (the developer, 2026-12-21).
- [2026-12-21 22:18] ASSUMED (review): Scope is the widest reading, the whole tree, worked narrowest first: the red scans, the last batch, everything since the last release tag, then the rest — because the developer said absolutely everything and this session had written no code; advisor() agreed. Alternatives: the last batch alone, or since the last tag alone.
- [2026-12-21 22:18] ASSUMED (review): For this certification only, independent reviewers find and refute beside advisor(), the five-round cap is lifted and P2 and P3 are fixed rather than deferred — because the developer asked for rounds until nothing is left with multi-agent work switched on, which is later than the advisor-only ruling of 2026-11-15 and the deferral ruling of 2026-11-10; both stand for everything else. Alternatives: advisor() alone, which cannot read the code itself.
- [2026-12-21 22:19] AGREED: The scope is the whole platform, every area of the tree, not the last batch nor what a session wrote (the developer, 2026-12-21, by message).
- [2026-12-22 05:59] AGREED: Wrap up: everything green, committed and pushed, then stop (the developer, 2026-12-22, by message). It ends « until nothing is left » above: the rounds stopped before any area had two clean ones.
- [2026-12-22 05:59] AGREED: Every version, pin, dependency and package goes to the latest possible (the developer, 2026-12-22, by message).
- [2026-12-22 05:59] ASSUMED (review): Doctrine ORM stays at 3.7 — because 3.8 compares a date by its stored value, so two saves in one second no longer move the version of a document whose lines alone changed, and a stale editor was not refused; the four documents' own test caught it. Alternatives: a version moved by hand wherever children change, to be built before 3.8 is taken.
- [2026-12-22 05:59] ASSUMED (review): The 148 other picks made while the fixes were written are in `certification-2026-12.picks.md`, one line each — because they are too many to read here. Alternatives: all of them in this log.
- [2026-12-22 09:39] AGREED: The thirteen P1 findings left open are fixed on the session's branch, a failing test first, then pushed and read in CI (the developer, 2026-12-22). Their five picks are at the end of the picks file.
- [2026-12-23 15:44] AGREED: Resume this certification and finish it before any new work or feature: everything certified and working correctly first, the red CI runs fixed on the way (the developer, 2026-12-23, by message).
- [2026-12-23 15:54] ASSUMED (review): The open findings are read against today's code and fixed by at most two builders at a time, one on the API and one on the web, each in its own worktree; fresh reviewers read only on a frozen commit, at most five — because the ruled cap is two builders (2026-10-07) and the weekly limit is shared with the developer's other sessions; advisor() agreed. Alternatives: everything in one session, or five builders at once.
- [2026-12-23 18:04] ASSUMED (review): an update is judged against the health read before it: a check that already failed counts only when it is worse, and a full disk never counts against a release — because an update blamed for what it did not do is taken back for nothing. Alternatives: any failing check rolls back
- [2026-12-23 18:04] ASSUMED (review): a release a restore went back from is applied again only by hand — because the night's window would put back what the restore undid. Alternatives: the window takes it again
- [2026-12-23 18:04] ASSUMED (review): a shop's off-site copy carries the mark of the installation that writes it; another one adopts it only through offsite-adopt — because an empty installation would overwrite the copy it is restored from. Alternatives: last writer wins
- [2026-12-23 18:04] ASSUMED (review): texts moved between files are followed as a start step of the api, not as a migration — because a failing step then warns instead of stopping the shop. Alternatives: kept in migrate
- [2026-12-23 18:04] ASSUMED (review): a release tag dated after today or sorting below one already out is refused — because a shop takes the highest tag. Alternatives: a warning
- [2026-12-23 18:04] ASSUMED (review): one delete or merge takes as many records as one selection does (bulk.selection), a gallery's order a thousand photos (product.photos), since a merge joins galleries — because what a request holds is bounded everywhere else. Alternatives: a limit of its own
- [2026-12-23 18:04] ASSUMED (review): the staging installation reports to a monitor project of its own — because its errors would hide the shops'. Alternatives: one project, an environment label
- [2026-12-23 20:15] ASSUMED (review): the picks of the second pass's builders are listed batch by batch in certification-2026-12.picks.md — because they are too many to read here. Alternatives: all of them here
- [2026-12-23 20:15] ASSUMED (review): a TEJ certificate adds up to the withholding the payment kept, its largest part taking a millime worked out otherwise since — because what was withheld and kept from the supplier is what is declared. Alternatives: each part worked out again, a millime off what was kept; the accountant confirms
- [2026-12-23 22:37] AGREED: the six open questions, as recommended (« Apply all six »): docs/SPEC.md § 7, 2026-12-23 22:37
- [2026-12-24 07:24] AGREED: Wrap up: everything committed, pushed and green, a report, then stop (the developer, 2026-12-24, by message). The third review round is not started; no area has two clean rounds.
- [2026-12-24 09:31] AGREED: Go on fixing defects and running review rounds until a round finds nothing new, then stop; new work on the stable plan is decided together after that (the developer, 2026-12-24, by message).
- [2026-12-24 09:36] AGREED: Save everything and stop, to update the kit; the rounds go on in a new session (the developer, 2026-12-24, by message).
- [2026-12-24 21:43] AGREED: Finish the half-built guards, push them once green, then stop (the developer, 2026-12-24, by question)
- [2026-12-24 21:43] ASSUMED (review): The lock guard refuses in production as in the tests — because Doctrine refuses its own locks there the same way, and a lock that holds nothing lets two people write over each other unsaid; advisor() agreed. Alternatives: only under the tests, or a warning in production
- [2026-12-24 21:43] ASSUMED (review): A chosen value wraps in descriptor forms alone — because a filter bar has no room for a second line. Alternatives: every select of the application
- [2026-12-24 22:08] AGREED: Stop the guards here; they go on in a cloud session later (the developer, 2026-12-24, by question)
- [2026-12-26 11:24] AGREED: Keep working until everything is certified and correct, then finish the stable version (the developer, 2026-12-26, by message). It replaces « decided together after that » of 2026-12-24 09:31; the rounds still end when one finds nothing new.
- [2026-12-26 12:19] ASSUMED (review): Round C, sign-in: an operator's session is ended as soon as it is used outside the shop's network, whatever the path — because the operator's sign-in is already refused there (SPEC § 7, the platform reach). Alternatives: refuse the platform endpoints only
- [2026-12-26 12:19] ASSUMED (review): Round C, credit notes: the credit note completing an invoice line takes what is left of the line's net, within one unit a rounding — because the credit notes of an invoice add up to it (docs/fiscal/TN.md § 4a). Alternatives: leave the millime over
- [2026-12-26 12:19] ASSUMED (review): Round C, prices: a cost falling to nothing offers no price and moves none; the review waits for the next real cost — because a margin kept over nothing gives the goods away. Alternatives: propose a price of nothing
- [2026-12-26 12:19] ASSUMED (review): Round C, lots: a product merged into another brings its lot's release with it — because one code and one date are one batch. Alternatives: ask again after the merge
- [2026-12-26 12:19] ASSUMED (review): Round C, a shop's computer: a LAN_HOST fixed by hand that this computer no longer holds gives way to the address detected, and an import of a moved shop drops it — because the certificate and the phones follow the address held. Alternatives: refuse to start
- [2026-12-26 12:19] ASSUMED (review): Round C, imports: a workbook part naming an encoding that hides its markup from the check is refused — because no spreadsheet application writes one. Alternatives: decode every encoding
- [2026-12-26 12:19] ASSUMED (review): Round C, establishments: a code that would make two series print one number is refused on the code — because the first issue would be refused instead, too late. Alternatives: rename the format silently
- [2026-12-26 12:19] ASSUMED (review): Round C, imports: « oui » and « non » in « À vérifier » set and lift the mark — because every other yes-or-no column reads them so. Alternatives: keep them as a note
- [2026-12-26 12:19] ASSUMED (review): Round C, sessions: a company switched or left, and a factor added or removed, are said to the person's other tabs — because every outcome shows at once in every tab (ruled). Alternatives: at the next request
- [2026-12-26 12:19] ASSUMED (review): Round C, roles: every company role holds company.read, saved ones included — because the code's own rule is that every member reads the company. Alternatives: a menu that opens on a refusal
- [2026-12-26 12:19] ASSUMED (review): Round C, delivery notes: a delivered note no invoice carries is cancelled like a validated one, its goods brought back — because a delivery said by mistake had no way back (the 2026-09-21 ruling calls it recoverable by cancelling). Alternatives: an invoice and its credit note
- [2026-12-26 12:19] ASSUMED (review): Round C, accounts: a company the platform never opened keeps nobody's account — because it holds no record. Alternatives: ask the operator to refuse it first
- [2026-12-26 12:19] ASSUMED (review): Round C, invitations: two invitations sent at once to one address are kept to one by a lock, with no unique index — because an expired or revoked one stays in the journal. Alternatives: a partial unique index
- [2026-12-26 12:19] ASSUMED (review): Round C: correcting a lot's date, a receipt, a quote's answer and a payment declaration are rows S5.112 to S5.115 of the stable plan — because each is a new capability. Alternatives: build them inside the review
- [2026-12-26 12:40] ASSUMED (review): The earlier pick that every role of a company holds company.read is taken back: docs/SPEC.md rules that managing customers asks customer.read and customer.write only. No role changes; the API answers a member without it for their own choices, the presentation settings, the settings and custom fields of the records they read, and the company's texts. Basis: docs/SPEC.md § 5, and EstablishmentsTest which holds the ruling. Alternatives: the role editor ticking it for everyone.
- [2026-12-26 12:40] ASSUMED (review): A stock movement taken back, and the one taking it back, no longer hold the product's unit, kind and tracking: nothing of them is left in stock. Basis: mistakes are put right on the screen (docs/SPEC.md § 7), and the rule's own reason, stock being the sum of its movements in the product's unit. Alternatives: a product received by mistake keeps a wrong unit for good.
- [2026-12-26 12:59] ASSUMED (review): Round C, documents on the web: « Comptabiliser » on an expense with changes not saved saves them first, then asks; what is typed while a new record's first save is on its way is saved into it before the page goes on; turning a document into an invoice stops when the customer's drafts cannot be read, rather than making a second draft; a refusal said on a document clears at its next change. Basis: never silent, nothing typed lost (docs/SPEC.md § 7). Alternatives: refuse to post until saved by hand; keep the page on the record created.
- [2026-12-26 12:59] ASSUMED (review): Round C, shared web: a session found moved to another company by another tab asks before it loses what is typed, and whoever stays is not asked again for that move; with no factor left on the two-step page the set-up is offered, never started; a heading opened by the settings filter folds back once the filter is emptied; a built-in role's editor takes the cursor to its title. Basis: never silent, nothing typed lost. Alternatives: ask at each session read; remember the fold.
- [2026-12-26 12:59] ASSUMED (review): The platform reads one company by its id (GET /api/platform/companies/{companyId}), so a sheet opened by its address shows and stays fresh whatever page of the list holds the company; a visitor's sandbox answers 404, as the list leaves it out. Basis: an address reopened shows what it named. Alternatives: search the list by name.
- [2026-12-26 13:32] ASSUMED (review): Round C, access on the web: a closed company leads its members home rather than to a refusal; one opened again leads to its profile, and one whose removal nears to the accounting export; a new sort goes back to the first page; an e-mail typo is not suggested when both letters of its ending differ. Basis: docs/SPEC.md rules a closed company read-only with its accounting export until retention ends, and guide but never choose. Alternatives: the refusal's page; the sort kept on the page it was
- [2026-12-29 23:30] AGREED: Run certification round F (the developer, 2026-12-29, by question)
- [2026-12-29 23:30] ASSUMED (review): Round F reads what rounds C to E fixed and what was built beside them (ab9ca0b08..e85503b1c, 1,123 files), in five areas, rather than the parts round E left unread — because the reports naming those parts stay on the developer's computer, and code no fresh person has read is the likeliest to be wrong. Alternatives: wait for the reports; read the whole platform again
- [2026-12-29 23:34] ASSUMED (review): Round F closes nothing by itself: the parts round E left unread stay owed whatever it finds, every changed file has one reader, and what a reader leaves unread is given back to it — because the round's own reviewer found 79 files with no reader, and the scope chosen was those unread parts. Alternatives: call a clean round F the last one
- [2026-12-29 23:34] ASSUMED (review): Round F's five readers run on opus - source their agent files. Alternatives: the session's model
- [2026-12-30 00:10] ASSUMED (review): Round F, deposits: a deposit put back from the bin is issued only while its quote is still accepted, and a deposit invoice is never duplicated: another is drawn from the quote. Basis: the rule its first drafting already holds, and a copy no quote would ever give back. Alternatives: a copy turned into an ordinary invoice
- [2026-12-30 00:10] ASSUMED (review): Round F, delivery notes: a line drawn from an issued invoice keeps the taxes that invoice charged, at the rates it charged them, whatever regime the customer or the company has since, and « À surveiller » no longer counts it. Basis: the issued invoice is the fiscal document and never changes. Alternatives: refuse until the regime is put back
- [2026-12-30 00:10] ASSUMED (review): Round F, establishments: one put back from the bin whose series would print a number another series prints since is refused whole, naming the series. Basis: the check every other write of a series makes. Alternatives: put it back with its series renamed silently
- [2026-12-30 00:10] ASSUMED (review): Round F, off-site copies: the folder remembers every place its copies went to, and a copy made elsewhere says nothing of the place they go to now. Basis: never silent, and a shop going back to a former place finds its own copies. Alternatives: only the last place
- [2026-12-30 00:10] ASSUMED (review): Round F, left as it is: a payment made from a customer's credit is told by its stored word, which a person could type as a reference of « other » (P4): such a reference would only be hidden. Basis: a column of its own is a migration on issued data for a word nobody types. Alternatives: the column
- [2026-12-30 01:15] ASSUMED (review): Round F, numbering: an establishment created, recoded or put back, whose series would begin on numbers documents already carry, is refused, naming the first and the last. Basis: the check every change of a series' format makes already. Alternatives: a warning; starting past them by itself.
- [2026-12-30 01:15] ASSUMED (review): Round F, subscription: a payment typed while one is being sent stays on the screen once that one is declared, counted as unsaved. Basis: nothing typed is lost, the platform's own rule for a company opened. Alternatives: the form closed, as before.
- [2026-12-30 01:27] ASSUMED (review): Round F, numbering: a format printing the month without its year is read against the numbers of all twelve months, since they come round; an establishment put back over numbers documents carry says them, and one over a series that merely prints the same is refused as before. Basis: a refusal names what is wrong and the way out. Alternatives: refuse every format without its year, which the law does not ask.
- [2026-12-30 01:27] ASSUMED (review): Round F, merges: a merge, and its undo, hold the lots and the stock before the records' own rows, in the order a receipt holds them. Basis: the one order of locks; PostgreSQL ended one of the two otherwise. Alternatives: none kept.
- [2026-12-30 03:11] ASSUMED (review): Round F, locks: a record filed under a category (an expense, a product, a vendor's default) is held before it by a merge, its undo and a delete that empties the link, said by heldFirst() on its reference; a price list is not, as its save names its customer first. Basis: the one order of locks, each proven by a race that ends in a deadlock without it. Alternatives: every moving link held first (refused: new deadlocks for the saves that name first).
- [2026-12-30 03:11] ASSUMED (review): Round F, numbering: a series saved while the clock is ahead is not held against the days in between; said in the runbook, and an issue refuses a number already taken. Basis: the real date cannot be known while the clock is wrong, and no number is given twice. Alternatives: every period since the last document read at each save (kept for S1.9b's answer).
- [2026-12-30 08:36] AGREED: Round F's fifth reading: its three points are fixed with race tests and the whole gate, with no sixth review; everything is committed, pushed and green, then a status report, then stop (the developer, 2026-12-30, by question).

## Formal Plan

1. **L0, the red scans**: every advisory and image finding of `advisory-feeds` and `image-scan` taken by its fixed release.
   One with no fixed release is triaged with its verdict and date, and stays listed below as open.
2. **L1, the baseline by execution**: `make gate`, `make stress`, `make e2e`, on the frozen commit.
3. **L2, the last batch**: `a9964850b..dd867bbae` (36 commits, 439 files), read as changes.
4. **L3, the whole platform, area by area** (6,123 files): every API context and module, every web feature and its shared
   canon, the images, scripts, gates and documents. Money, fiscal, tenancy and sign-in first.
5. **L4, the whole platform across areas**: each role's jobs, each record's life, each write's stale screens, each input's
   way back, and the running application in a browser.

A round: reviewers read a frozen commit in `.claude/worktrees/cert-r<N>`, read-only, at most five at once, running no
suite. Others then try to refute each finding. What survives gets a failing test, its fix, its class swept, and one gate
per batch. The next round reads the fixes too, and is told what was already found or refuted.

Severity: P0 breaks a law, loses data or opens a hole; P1 a wrong result a person meets; P2 a wrong result in a corner, or
a missing guard; P3 a quality defect with no wrong result; P4 wording, a stale comment, a stale document.

A security finding is named here in general terms only (docs/SPEC.md § 7, 2026-12-02); its detail stays out of the tree.

## Status
<!-- progress-block v1 -->
| # | Step | Size | State | Evidence | Files |
|---|------|------|-------|----------|-------|
| L0 | The red weekly scans | M | done | runs 51039334376 and 51359615936 | scripts/security/runtime-advisories.sh, .github/workflows/advisory-feeds.yml |
| L1 | Baseline: gate, stress, e2e | M | doing | - | - |
| L2 | The last batch, 36 commits | L | doing | - | - |
| L3 | The whole platform, area by area | L | doing | - | - |
| L4 | The whole platform across areas, and in a browser | L | doing | - | - |
<!-- /progress-block -->
Where each stands:

- L0: done, 2026-12-23. Both scans are green on `ae2135b56` (advisory-feeds run 51039334376, second attempt; image-scan run 51359615936). The first attempt was red because it read the published images before that push had published its own; a push now reads the base images its own Dockerfiles name.
- L1: the API and web suites, the licence gates, the race tests, the production images, the restore drill and the deployment, monitoring and staging checks pass; of 352 browser tests here, 350 passed in one run and the two others once corrected (one said an old wording, the other met a full disk). 2026-12-23: the chaos run loses nothing and its sabotage reddens; the release-candidate lane is green in CI; the update rehearsal takes a shop from v2026.10.30.1 to `d9bf6f5b1` with nothing lost, on a made-up shop of the first shop's size (its real files are the developer's to run). The rehearsal itself could not pass before that day: it built the old release again, whose packages are gone, and its count of rows compared two lists in the wrong order. Left: the race and browser tests on the final tree.
- L2: one round read and fixed; no second clean round.
- L3: the API read in three rounds, the web and the operations in one; no area had two clean rounds. No P1 found so far is left open: the last thirteen are fixed. 2026-12-23: the second round of the operations is built and green in CI (`7ca12ecf4`), the chaos run, the restore drill and the race tests with it; of the second and third rounds' findings, 275 are built (money, rights, the bin and merges, the workers and the update, documents, products, purchases, stock, the stock plan, the company's screens, scanning, the missing tests, sign-in, lists and imports, the browser tests, the texts, the web forms, the deleted and merged records), the rest are being built, the plans' deferred rows with them, and fresh rounds follow. The first 53 commits were read by five fresh reviewers: nothing P0 or P1, thirteen points confirmed, one of them P2, all built since. The browser tests passed on `1779a77c5`, 386 of 386 in CI. 2026-12-24: the six rulings of 2026-12-23 22:37 and those rows are built, 295 findings in all; a first whole round of fresh readers over the platform at `b4d1f9910`, in two passes, confirmed 45 findings, two of them P1 (a partial credit note taking back too much of a document's discount where a deposit was deducted, and a support access said closed by the wrong side), 44 of which are built, both P1 among them, the last waiting for a ruling. A second whole round, at `bafa99602` with fresh readers in the same two passes, confirmed 38, none P0 or P1 (9 P2, 17 P3, 12 P4), all built; no area read clean, so a third is due. In CI on `9678545a2` two browser tests of about 390 failed, a selected row's contrast and a payment sent without its key; all 393 pass on `8fbab0370`.
- L4: the browser walk of 2026-12-24, on the built images filled with the demonstration companies: every screen photographed
  and measured in Arabic and French (light, computer and phone, 224 each), in dark (170) and in English on a tablet (106),
  none missed; then every action of every state of an invoice, a quote, a delivery note and an order opened. Found, that the
  code reviews had not: the figures of a draft of delivery notes answered a server error while typed (`85ee0fc47`), « Supprimer »
  shown as its key when a draft is opened from its address, two reads at once after signing in answering busy, a lines table
  cut on the quote and the order, two choices cut on a tablet; no other server error in 20,900 requests. The actions
  of the records, the settings and the platform were then opened in Arabic on a phone, 41 windows, all right. All but the
  choices cut on a tablet are fixed; the lines' new layout, the refused checkbox and the texts now opened by six routes were
  not looked at on a screen since. The third round: not started, on the API nor elsewhere.
- Round F, 2026-12-30: what rounds C to E fixed and what was built beside them (`ab9ca0b08..e85503b1c`, 1,123 files), read by
  five fresh readers. Confirmed: one P1 (the account's address form, whose own advice could not be followed once a code had
  run out), twelve P2, one P3, and about forty smaller points in the readers' margins; no P0. All are fixed but the ones
  listed under Known issues. Their classes, each swept over the application: a focus moved after a wait on a page left
  meanwhile (`onceDrawn`, every awaited one), a value typed while its save is on its way, an answer overtaken by a later one,
  a record coming back from the bin against what changed since (deposits, series), locks of several lots taken in one order,
  a mark that names one place or computer read as another's, a test helper that opens its page unseen by its gate. A clean
  round F would not have closed anything: what round E left unread is still owed, its list on the developer's computer.
  A review of the fixes themselves, in five turns, found seventeen smaller points more (four P2, the others P3), fixed as
  they came or kept as a limit the runbook says: two people at work at once whom the database ended one of (a merge, its undo, an import, a delete, an erasure
  against a save, a receipt or an issue), numbers a clock run ahead gave in a later month, a yearly archive never finished
  read as made, two halves of one account change left apart, and a company switch stored early, which let a logout made at the
  same moment be undone (taken back before it was ever committed). The fifth turn's own fixes were read by no reviewer, as
  the developer chose; their races were seen red first. A clock two weeks ahead was tried on the real restic: the
  off-site copies keep every real day.
  Two more advisories came out while it was built (Centrifugo's six and minimatch's, 2026-12-29), taken by their fixed releases.
  Certified by execution: 124 race tests, 430 cases of the backup steps, each fix's sabotage; the first run of those sabotages
  found two behaviours of the backup steps no case held (a copy moved elsewhere is late at once, the yearly archive's year is
  the shop's), now held.
- Chaos and load, owed on round F's tree, run 2027-01-02 from a cloud session on `cd34f0edd`: `make chaos` green (568 sales
  through four kills, nothing lost or kept twice); `make load` green (the slowest p95 386 ms of 500), which measures that
  machine and not the promise, still to be measured on the PC.

### Blocked
### Needs input
- For the accountant: whether a Tunisian invoice prints a tax's exemption mention, and whether a French one with a 0 % VAT line and no mention is refused at issue (docs/fiscal/FR.md § 4); meanwhile it is said before the issue (docs/SPEC.md § 7, 2026-12-23 22:37).
- Which right decides who is told of the drafts a change of tax regime reaches: the count and the list ask different ones.
- The upgrade path to PostgreSQL 19, whose major rewrites a shop's stored data.
- Whether docs/SPEC.md § 7, 2026-10-06 02:42 is amended: an export is now one snapshot read whole, not batches.
- A delivery note of goods and a service, whose invoice was credited whole with the goods returned, can neither be billed again nor cancelled. Recommended: it is cancelled, only what no credit note gave back returning to stock.
- A quote's discount shared among its notes and among its invoices may differ by a millime when the second note is invoiced first. Recommended: both are kept, the invoice being the fiscal document (first-client plan, row 293).
- Until when a paid expense's vendor can be corrected: the ruling of 2026-12-23 22:37 (3) says until the month is closed or its withholding declared, and nothing records a declaration, only an export. Recommended: the closed month alone, the dialog's warning staying.
- When an invoice drawn from a quote was credited whole and then copied, whether the copy takes the quote over: today the quote reads as open beside the copy, and invoicing it bills the goods twice. Recommended: say it, never refuse; the copy remembers its source, the quote names the copy, and invoicing it asks first. The same answer decides the copy credited in its turn without its goods, which the quote's next invoice does not see either.
- Whether an operator writes a note when confirming or refusing a declared payment: the company's page shows one, no screen writes it.
### Needs research
### Fragile
### Known issues
- 2026-12-30, round F's doubts, none reproduced: the on-site check compares backup labels a half-hourly backup may change meanwhile; the undo of a large import reads every movement of its run, its time not measured; a draft written with a product while that product's merge waits, then issued before it ends, may answer busy once; a lot's date corrected after a merge returns to the old one when the merge is undone.
- 2026-12-30: another tab told of a company switch reads the session as soon as it hears, a moment before the switching request stores it: it could then show the company left until it is reloaded. Reasoned from the code, never seen; storing it early undid a logout, so the way out is to tell the tabs after the answer is sent.
- 2026-12-30: a yearly archive that failed on a computer lost before the next day's retry reads as made on its replacement (docs/RUNBOOK.md, « The yearly archive »).
- 2026-12-30, not read by round F: the recurring documents' files, sixteen API tests beyond their changed parts, and what round E left unread.
- 2026-12-24, a chosen value is read whole in every descriptor form now; the `app-select` placed by hand outside one (`git grep '<app-select' -- web/src/app`: the document lines, « Mon compte », the members, the platform, the price lists, the barcodes, the import, the texts) still keep one line, not looked at one by one on a tablet.
- 2026-12-24, seen and left: a contact deleted and put back after a merge's undo gave its role to another does not take it again, and says so.
- 2026-12-22, the third round of the API confirmed 47 findings, none P0 nor P1; part of them are fixed, the rest are listed in the session's private notes and read against the code before being built.
- 2026-12-22, not read a second time: the web, the images, the deployment and backup scripts; never read: the texts and browser-test batches queued, the switched-off choices of the web's lists.
- 2026-12-22, Doctrine ORM 3.8 and DBAL 4.6 wait until a record's version moves whenever its lines do (docs/UPDATE.md, rule 5).
- 2026-12-22 00:35: rows of `stable-release.plan.md` marked `deferred` (P2/P3 for the next release, S1.15c among them) are open findings of this platform; the certification counts them until fixed.
- 2026-12-24, compose-restart.sh went red once in gate-docs with no word of jq's, then green 360 times over under load: cause not found; it and its three neighbours now give the exit they met. 2026-12-27: secrets-overlay.sh met it again and gave the exit, -1, which no program can end with: bash lost the status of a reader it was asked for through `wait` (not reproduced in 39,600 tries). The five gates take it from a command substitution now; closed unless one reds so again.
- 2026-12-24, fifty issued documents of one company whose PDF could never be drawn would keep later ones waiting in the catch-up; each failure is logged. Reading past them would send every one to the renderer each quarter hour.
