---
paths:
  - "scripts/gates/**"
  - "scripts/tests/**"
---
# Writing a gate or its test — twes-in

What a session needs while working in `scripts/gates/` or `scripts/tests/`, beside CLAUDE.md, which keeps the process, the licensing
invariants, git, the commands and the lessons that apply before any file is read. A new lesson of this area goes at
the end of § Lessons here.

## Lessons

- The toolchain's `TMPDIR` is outside the working tree: `vendoredFonts` asks git which paths are ignored, and a fixture
  built under `var/` (ignored) is invisible to it, which read as four gate-test failures that passed on the host.
- A gate that checks the leaves does not check the branch: `permission-labels.sh` passed green while the two biggest
  group HEADINGS above those labels were raw dotted keys. Ask what sits one level up from whatever a new gate
  enumerates (2026-09-20). Its floor is what then caught the follow-up — the gate read the `KnownPermissions` PORT,
  whose file exists and holds no groups, so three headings vanished silently; a discovery input that names a file must
  red when the file yields nothing, and the floor must sit ABOVE what the other half alone produces.
- The other half of that: a key BUILT by interpolation is invisible to the gate that greps for it. `VenuePlanSettings`
  first wrote `"settings.venue.shape.$shape.$side"` in a loop, so `setting-labels.sh` saw eleven keys where nineteen
  were declared and passed — its floor was below what the other declarations alone make (2026-09-21). Write a key a
  gate must find out in full, and set the floor so losing one file's worth reds.
- `GROUPS` is a bash special variable (the current user's group ids): assigning to it is silently ignored and it
  expands to a number. A test fixture whose JSON came out as `{1000,...}` was that, not a quoting bug (2026-09-20).
- A mutant that does not TYPE-CHECK tests nothing, and reads exactly like a test that fails to notice: two sabotages
  showed no failures because the build had died, not because the guarantee was uncovered. Print the tally, not just
  the failures — an absent `Tests N passed` line is the tell (2026-09-20).
- A test's `mktemp -d` with no `trap … EXIT` stays in the toolchain's TMPDIR, which lives on the host's tmpfs across runs: 35,098
  per-case git fixtures (about 22 inodes each) used all of `/tmp`'s inodes and froze every session on the machine (2026-10-09).
  Every gate test now runs through `scripts/gates/tests/no-leftovers.sh`; a new one starts with the `TMPDIR=$(mktemp -d) || exit 1` line (`test-tmpdir.sh`).
  A PHP test's `tempnam` is the same leak: `ApiTestCase::uploadFile` left one file per upload, 142 a suite run, until it removed it.
- A test that makes commits or tags exports `GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1` (and `no-leftovers.sh`
  does for every gate test): on the host, the developer's global `commit.gpgsign` signed every fixture with the real
  release key, and a locked agent turned the same tests red. A repository's own `.git/config` still applies (2026-10-17).
- `git commit-tree` never reads `commit.gpgsign`: every `make commit-gated` from 21 to 23 Oct went to master unsigned
  (67, and 9 more on 10 Oct that a recovery rebuilt and moved there by `update-ref`; all re-signed on 2026-10-24). A commit made through plumbing
  passes `-S` itself; check `git log --format=%G?` after one. A gate test exporting `GIT_CONFIG_GLOBAL=/dev/null` cannot
  see it: its fixture sets the repository's own `commit.gpgsign` and a stand-in `gpg.program`.
- An exclude pathspec lies under the toolchain's git: `git ls-files -- 'web/src/app/*.ts' ':!*.spec.ts'` listed the files
  on the host's git 2.56 and NOTHING in the tools image's 2.47 once a spec was staged, so `read-retry.sh`'s test passed
  on the host and reddened the snapshot gate. Filter with `| grep -v '\.spec\.ts$'`, as the sibling gates do, and run a
  new gate's test once through `make tools CMD=…` before gating (2026-11-06).
- A gate reading a template or an object literal reads it as prettier lays it out, not as it was typed: `product-pickers-explain.sh`
  first read a descriptor entry on one line, passed, and went red an hour later once `make check FIX=1` put one property a
  line. Read an entry to the brace closing it (counting braces), give the test a fixture in prettier's layout, and run the
  gate again after `FIX=1` (2026-11-09).
- A gate that reads `scripts/` reads its own source: `npm-install-scripts.sh` first went red on the tree on its own refusal
  message, which spelled out the npm flag it refuses. Print the match (`bypass.group(0)`) rather than the literal, and run
  a new gate on the real tree, not only on its test's fixtures, before gating (2026-11-23).
- Under pipefail a reader that leaves early fails its producer once the output passes one pipe write: `head -n 1`, `grep -q`,
  an awk `exit` (the backup copy's `dump_keys` failed 141 one run in a few, and `twes update` 4 runs in 50 at 300 release
  tags, every run at 3,000). It passes on a small fixture: what fails is a producer still writing in several pieces when the reader leaves, so a
  test gives it a long tail after the match (`DUMP_TAIL`, 3,000 tags, a log of 20,000 lines). Read to
  the end (`sed -n 1p`, an awk that skips rather than exits); `git-pipe-readers.sh` holds git listings to it (2026-12-02).
- A floor ages: it is set a little below the day's count, the count grows, and a whole folder can then leave the
  reading unseen (`app-clock.sh` asked for 2,418 files of 2,754). Where git can say what must be read, compare with
  `git ls-files` and name what was passed over instead of counting; where only a count is possible, keep the floor about
  three below today's, and raise it with the lines that make the count grow.
- A reader inside `< <(…)` whose exit nobody asks for turns a crash into « nothing found », an OK: a file Python could not
  open, a warning Docker printed into the configuration. Capture its output and status (`found=$(python3 …) || problem …`),
  and test it with a broken link or a command on `PATH` that stops. Never `wait "$!"` on it after the loop: under load
  bash lost that status and answered -1, twice, which reddened a gate over files nothing was wrong with.
- A gate reading code by pattern needs a third answer beside « fine » and « refused »: « cannot be read », refused too. Five
  gates skipped in silence what their pattern missed (a label built by `sprintf`, an order in a variable, a cookie function
  kept for later), and `order-ties.sh` read the PHP after a heredoc as its last key, hiding a real tie. Match the call first,
  whatever its arguments, then judge what they say; print what the gate read on the real tree once and look at the odd ones.
- A constant, a method or a class named between backticks in a rules file or in CLAUDE.md is held to the tree by
  `charter-names.sh`: four had gone while the rules still sent their reader there. A name that is a library's or a tool's
  is added to that gate's own list of them, saying whose; one that went is said in words, or the rule rewritten.
