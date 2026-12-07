# A change or a delete sent again after its answer was lost (S1.8k7, 2026-12-06)

S1.8k traced the POSTs: a write named by an `Idempotency-Key` is made once, and its resend after a lost answer is said
« made, its answer lost » (`feedback.submission_unanswered`). This note traces the other state changes, the PUTs and
DELETEs (the API declares no PATCH), for the same moment: the person presses again because no answer came.

Two lost answers are distinct:

- **The API failed after its commit** (its database lost while the answer was built): `AnswerLostAfterCommit` answers
  409 `/problems/submission-unanswered` for every method, and the submissions interceptor says it. Covered.
- **The answer was lost on the way** (the network, a proxy, a tab put to sleep): the API answered well, nobody heard
  it, and the person presses again. A PUT or a DELETE carries no key, so the second request is an ordinary one. This
  note is about that one.

## Inventory

Read with `git grep -nE "new (Delete|Patch)\(" -- api/src` (20 DELETE operations, every one `read: false`, no PATCH),
the plain routes with `methods: ['DELETE'|'PUT']`, and each screen's reader of the answer. The API's answer to the
second DELETE, and what the screen then says:

| Delete | Second answer | Screen says | Reader |
|---|---|---|---|
| a contact | 404 | « Client introuvable » (the parent) | `customers-api.ts:295` |
| a customer group | 404 | the group « introuvable » as a failure | `customers-api.ts:241` |
| an expense attachment | 404 | the expense « introuvable » | `expenses-api.ts:368` |
| a stock location | 404 | « introuvable » as a failure | `inventory-api.ts:497` |
| a stock loss attachment | 404 | the loss « introuvable » | `inventory-api.ts:783` |
| a stock floor | 404 | « introuvable » as a failure | `inventory-api.ts:568` |
| a failed stock move | 404 | « introuvable » as a failure | `inventory-api.ts:306` |
| a payment | 404 | « Facture introuvable. » | `invoices-api.ts:447` |
| a quote attachment | 404 | the quote « introuvable » | `quotes-api.ts:381` |
| a member | 404 | « introuvable » as a failure | `company-api.ts:151` |
| an invitation | 404 | « introuvable » as a failure | `company-api.ts:164` |
| a platform owner invitation | 404 | « introuvable » as a failure | `platform-api.ts:109` |
| a role | 404 | « introuvable » as a failure | `roles-api.ts:109` |
| the platform subscription | 409 `record_changed` | « modifié entre-temps » | `platform-api.ts:332` |
| the person's own session | 404 | « n'a pas pu être terminée » | `connected-devices.ts:79` |
| a product photo | 404 | « Cette photo n'existe plus. » | said as gone |
| a passkey | 404 | « Cette clé d'accès n'existe plus. » | said as gone |
| another member's device | 404 | « Cet appareil est déjà déconnecté. » | said as gone |
| a home location, a reorder point, a setting, a text's wording | 204 | nothing: the same result | idempotent (`OverrideText::reset` answers 204 when nothing was there) |

Unclear, left to read with the row: deleting one's account and changing one's password answer 401 on a resend (the
session they ended), and leaving the customer screen asks the proof again.

## The class

« A repeat after a committed delete said as a refusal ». Of the twenty-two deletes above:

- fourteen readers say the second answer as a failure: five name the PARENT (a contact, an expense attachment, a stock
  loss attachment, a payment, a quote attachment: « Facture introuvable » for a payment already gone reads as the whole
  invoice lost), eight say the record itself « introuvable » as a failure, and the person's own session says it could
  not be ended;
- the platform subscription answers 409 `record_changed`, whose words (« modifié entre-temps ») are already right;
- three readers already say the record is gone (`n'existe plus`, `déjà déconnecté`), and four deletes answer 204.

A PUT sent again carries the version it read, so its second answer is 409 `record_changed` (the text catalogue's
`text-catalogue-api.ts:55` included), which every editor said and merged as another person's change over the person's
own save: a member, S1.8k8. An editor kept by `LiveRecord` now reads the record again and takes it as its own save when
what is saved is exactly what it showed; the readers outside it are S1.8k10.

RFC 9110 § 9.2.2 lets a repeated DELETE answer 404: idempotence is about the server's state, not the status. So the
API's 404 is correct; what is wrong is the screen's word for it. Executed: `api/tests/Functional/InvoicesTest.php:819`
(« a payment is deleted once ») asserts the second DELETE of a payment answers 404.

## What tells the two 404s apart

API Platform answers a delete of a record that is not there with a problem naming no code of its own (`title`,
`status`, `type: /errors/404`); a reader that has words for its own 404 gets a body with a string `error`
(`session_not_found`, `passkey_not_found`, `member_not_found`). Observed on the live stack with a throwaway probe
(`web/e2e/gone-body.local.spec.ts`, never committed) and held in the web by `foundNothing`
(`web/src/app/shared/submissions/found-nothing-api.ts`).

## Decision

The API keeps its 404 (ASSUMED, logged in the plan's Decisions Log under S1.8k7). The web says a DELETE answered with a
404 naming no code once, wherever it was sent from, as « no longer there », never « deleted » and never as a failure:
the submissions interceptor marks the answer (`sayNothingFound`), so `saidAlready` keeps every screen's own catch silent
under any refusal built from it, has `LiveChanges.readAgain()` read every `reloadOn` and `LiveRecord` of the tab again
(an open editor merges what changed quietly and keeps what is being typed), and says `delete_gone.said` from a texts
part of its own (`web/public/i18n/delete-gone/`), the root's texts being past 98 % of their reserve. A 404 naming its
own code stays its reader's: connected devices now says `session_not_found` as « Cet appareil était déjà déconnecté. »,
a notice, and a company left already is taken as left (`CompanyFacade.leave`).

## What it does not tell apart

A refused action answers like a stranger, 404 with no code (`api/tests/Functional/InvoicesTest.php:426`: issuing
without `invoice.issue`). So a DELETE sent by a person whose right was taken away while the screen stayed open is said
as « no longer there » too. The page is read again at once, so a record still there stays on screen; the person is told
of the role change itself (`membership.role_changed`, `web/src/app/notifications/notifications-types.ts`), which is what
explains it. Telling the two apart would need the API to give its refusals a code, which the tenancy ruling keeps
out (a non-member learns nothing). Left as is, ASSUMED under S1.8k7.
