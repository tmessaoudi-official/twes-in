---
paths:
  - "api/tests/**"
---
# API tests — twes-in

What a session needs while writing the API's tests, beside `.claude/rules/api.md`, which loads with it
(every file under `api/` matches it) and keeps the API's layout, its gates and the lessons met while reading its
source, a migration or a repository. A new lesson about writing a test goes at the end of § Lessons here; one about running the
suite, its cache or its harness goes to `api.md`, which loads beside the commands' own files.

## Lessons

- Never name a PHPUnit helper `run()`, `count()` or `name()`: all are final on `TestCase` and the whole file fails to load.
- `\DomainException` extends `\LogicException`, so a test catching `\LogicException` also passes on every domain refusal
  (`InvalidInvoice` and the like): assert the refusal is not the domain one, or the guard under test can vanish unseen
  (2026-09-15: a credit note of another invoice looked refused while only its amount was). `NamedLogicRefusalsTest` now
  refuses an expected or caught `\LogicException` that is not named by its message.
- BrowserKit adds a same-origin `Referer` from its history to every request, and Symfony's CSRF manager accepts it
  as origin proof: a functional test of a cross-site request must set `Sec-Fetch-Site: cross-site` and a foreign
  Referer, and a "no origin at all" request needs `getHistory()->clear()` as well as empty server parameters.
- `KernelTestCase::ensureKernelShutdown()` BOOTS the kernel to read its container for the cache directories, so a kernel a
  refusal left assigned but unbooted is booted again by the teardown — and refused there, turning a passing case into an
  error in a method that never asked for a kernel. Drop it instead (`static::$kernel = null; static::$booted = false;`)
  when testing anything that refuses to boot (2026-09-16, `DevelopmentKeysTest`).
- `audit_log.at` is a `timestamp(0)`, so several writes inside one second tie: assert the SET of audit actions, never
  their order, or the case passes or fails by the second it happened to run in (2026-09-20).
- Assigning to a typed public array property (`$recorder->staged = []`) narrows PHPStan's view of it to `array{}`, and
  the next method call widens it back to the NATIVE `array` — the `@var list<X>` is gone, so every read after that is
  `mixed` and a `$x->id?->toRfc4122()` on it errors while the identical line in a test that never reset reads fine.
  Assert over what is there rather than clearing first (2026-09-21, `KeepStockTest`).
- A test placing a row on a clock the database reads with `now()` must use that clock: inside the test's transaction it
  stands at the transaction's start, which DAMA opened at the previous test's teardown, before PHP's clock. A TIMESTAMP(0)
  column rounds half a second up: cut with `date_trunc('second', now())`. DeepHealthTest failed 4 runs in 10 on both (2026-10-18). The reverse holds too: a row a test writes « after » an API request is stamped `self::apiNow()` (`ApiTestCase`), never
  `now()`, which reads as before a request made in the next second (`ProductMergeTest` red one run in three, 2026-10-21).
- A day a test sends or counts from is the company's, `ApiTestCase::dayOf($company, '-3 days')`, never PHP's `date()` or
  `new \DateTimeImmutable('today')`: between 23:00 and 00:00 UTC Tunis is already on the next day, the API reads the
  company's, and five suites went red on CI only in that hour. Run the whole API suite inside that window to find the
  class's members (2026-10-21). A test's day helper reads the clock once per test (`$this->today ??= …`): read again
  for the expectation, it crossed midnight in Tunis after the request and expected the next day (2026-10-26).
  `test-clock.sh` refuses any other read of a day in `api/tests`. Reading once is not enough: the API reads its own
  clock when the request arrives, and a case that read 10 November just before 23:00:00 UTC had it closed as yesterday
  (CI only, 2026-11-10). So every functional case runs on a clock `ApiTestCase::setUp` holds still on a whole second
  (`ClockSensitiveTrait`), and what a test computes beside the API reads it: `dayOf`, `apiNow`, `heldNow`, an
  authenticator's code (`authenticatorCode`). Move it with `$this->moveClock('+16 minutes')`, back with `clockBack()`:
  `self::mockTime('+…')` counts from the clock as it stands, so a case's second move added to its first.
- A numbering series' row lock already serializes two sales of one kind, so a race of two notes cannot tell whether the
  stock's own lock is held: race a delivery note against an invoice (two series) to prove it (2026-11-01, S1.2).
- To find a clock race, pin `ApiTestCase`'s held instant (uncommitted) at a past 23:30 UTC, already the next day in Tunis,
  and run the whole suite: a pin in the FUTURE answers 401 everywhere, as the absolute session limit compares the held
  clock with `MetadataBag`'s `time()`. A relative shift passed through a helper's variable (`entry(…, '-2 days')`,
  `openedSandbox('TN', '-2 hours')`) escapes `test-clock.sh`: read every `new \DateTimeImmutable($x)` (2026-11-12).
  Pin it a day or more back, not hours: the company's day must differ from the database's `CURRENT_DATE` (UTC's, the
  wall's) for a date read off the database to red. Local storage dates bytes by the machine's clock, never the held one:
  move the API's clock from the `$written` the storage lists (`DataCheckMembersTest`), not from `new MockClock()`, which
  reads the held clock through `DatePoint` (2026-11-12).
- Since Symfony 8.2 the mailer assertions see the mails of every request a test made, not only the last one's: a
  `getMailerMessage()` after a second request reads the first request's mail, and `assertEmailCount(0)` counts them all.
  Ten cases went red and others could pass on the wrong mail. Read what one step sent through `ApiTestCase::mailMark()`
  taken before it and `mailsSince($mark)`, or the test's last mail through `newestMail()` (2026-11-28, Symfony 8.2 RC1).
- `X-Live-Changes` names nothing for a request that names no tab: `StagedLiveChanges` keeps a change for the answer only
  when the request carried a valid `X-Tab`. A test asserting the header sends `server: ['HTTP_X_TAB' => 'tab-1']`, or
  it reads a missing header as a defect (2026-12-01, S1.8f).
- A migration not yet pushed but already applied stays as first applied in every database that ran it: the test
  databases (`twes_test`, the paratest workers' `twes_test1..4`, the gate's) and the live `twes`. After editing one, drop
  its tables and its `doctrine_migration_versions` row there, then run `make check`, which migrates and grants the
  application role; a bare `vendor/bin/phpunit` does neither, and every request then answers 500 on « permission
  denied ». `SchemaInSyncTest` names the index and key names Doctrine expects (2026-12-09, S1.10a).
- A « never says the value » assertion reads text that also names its record, whose number is drawn at random: the
  needle `111` was found in `CLI-8c7111` and the API job went red on CI once in many runs. Give the record a number holding
  the value, and use needles no number can hold (a space, or longer than the number) (2026-12-10, `DataCheckTest`).
