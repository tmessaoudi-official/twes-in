# France (FR): fiscal rules behind the preset

Research round of 2026-09-13. **Every rule below is `unvalidated`** until a French chartered accountant
(expert-comptable) confirms it; nothing here is legal advice. `api/config/fiscal/FR.yaml` is derived from this
file: a rule changes here first, with its source, and the preset follows in the same change. Where sources
disagree, both are cited and the preset's choice is stated.

## 1. Currency

| Rule | Preset | Source | Status |
|---|---|---|---|
| The euro (EUR) has two decimals | `currency: EUR`, `minor_unit: 2` | ISO 4217; Unicode CLDR through Symfony Intl | unvalidated |
| A company there starts in metropolitan France's time zone, which its days and dates turn in (not a fiscal rule: what a company opened by an operator starts with; one overseas changes its zone in its profile) | `timezone: Europe/Paris` | IANA time zone database, `zone1970.tab` (FR: Europe/Paris for metropolitan France; the overseas departments have zones of their own) | unvalidated |

## 1a. Keeping records

| Rule | Preset | Source | Status |
|---|---|---|---|
| Documents a tax return rests on are kept six years from the last operation they record or their date | — | LPF art. L102 B [22] | unvalidated |
| Accounting documents and their supporting documents are kept ten years | `retention_years: 10` | Code de commerce art. L123-22 [23] | unvalidated |

The preset keeps the longer of the two. Neither article's start can run later than the end of the year a company stops
trading, so a company closed down in the app is kept until 31 December of the year it closed plus ten years.
Unvalidated.

The start is the preset's `retention_counted_from: closing_year_end`, its only value today: a start the law names
later, once sourced, is a new value there. The platform's setting « Années gardées en plus après fermeture »
(`company.retention_extra_years`) adds whole years (0 by default, at most 20), never fewer, so the law's years stay the floor. The day is fixed when the company closes:
a company already closed keeps the day it was given, whatever either value says later.

## 2. VAT (TVA)

| Rule | Preset | Source | Status |
|---|---|---|---|
| Normal rate 20 % | component `TVA20`, default | CGI art. 278, read on Légifrance [1] | unvalidated |
| Intermediate rate 10 % | component `TVA10` | CGI art. 279 [3] | unvalidated |
| Reduced rate 5.5 % | component `TVA5_5` | CGI art. 278-0 bis [2] | unvalidated |
| Special rate 2.1 % | component `TVA2_1` | CGI art. 281 quater to 281 nonies [3] | unvalidated |
| A supplier's invoice states the VAT by rate, so a receipt may carry several | an expense is entered as its bill prints it: a line a rate, each rate's base and amount kept, a printed amount within a cent a line of the worked-out one kept as printed; the VAT summary adds the purchases rate by rate | CGI annexe II art. 242 nonies A (« le taux et le montant de la taxe » by rate) [6] | unvalidated |

**Recodification.** Ordonnance n° 2025-1247 du 17 décembre 2025 moves the VAT rules from the CGI into the Code des
impositions sur les biens et services (CIBS, book II, from art. L. 211-1). It was to apply on 1 September 2026;
ordonnance n° 2026-671 du 27 juillet 2026 postpones it to 1 January 2027 [4]. The rates do not change, only the
articles that carry them. Secondary sources only. This file cites the CGI articles in force today.

## 2a. When VAT is due, and when it is declared (row 112, 2026-09-25)

| Rule | What the software does | Source | Status |
|---|---|---|---|
| VAT on a delivery of goods is due when the power to dispose of them as owner passes (the delivery); since 1 January 2023 an advance received before it makes VAT due on the advance, when the goods are precisely identified | a delivered invoice's VAT counts in the month of its issue date, and so does a deposit invoice's (§ 2b); an advance received before its deposit invoice is a known gap | CGI art. 269-1-a and 269-2-a; BOI-TVA-BASE-20-10 § 40 and § 65 [10] | unvalidated |
| VAT on a service is due on receipt of the price or of advances (« encaissements »), unless the business opted to pay it on the invoices (« débits ») | the issue date, which matches only the débits option | CGI art. 269-2-c; BOI-TVA-BASE-20-20 § 30 [11] | unvalidated |
| Régime réel normal: a monthly CA3 declaration; quarterly when the year's tax is under 4,000 € | nothing yet: no declaration is produced (row 91) | CGI art. 287-2 (in force since 1 January 2025) [12] | unvalidated |
| The CA3 is due between the 15th and the 24th of the following month, the day set by the business's legal form, its département and its name or SIREN | not modelled | BOI-TVA-DECLA-20-20-10-10 § 200 [13] | unvalidated |
| Régime simplifié: one annual CA12, with two instalments of 55 % (July) and 40 % (December) of the previous year's tax before VAT on fixed assets; the CA12 is due by the second working day after 1 May for a calendar year, within the three months after the year closes otherwise | not modelled | CGI art. 287-3 [12]; impots.gouv.fr [14] | unvalidated |
| Franchise en base: no VAT charged, no declaration of it (§ 3) | the company regime `franchise` | § 3 | unvalidated |

What the home shows is therefore the VAT **on the invoices issued in the month**, labelled « TVA collectée »
(docs/SPEC.md § 7, 2026-09-24 11:40). For goods it is close to the month's due VAT; for services, unless the company
opted for the débits, what is due is the VAT on what was received in the month, which the software does not compute
yet. It is never called « à déclarer ».

## 2b. Advances (acomptes) and the facture d'acompte (row 208, 2026-10-07)

| Rule | What the software does | Source | Status |
|---|---|---|---|
| Every taxable person issues an invoice for each advance paid to them before the supply | built: a deposit invoice, numbered in the invoice series, issued for an amount or a share of an accepted quote | CGI art. 289-I-1-c, as cited in BOI-TVA-DECLA-30-20-20-20 § 160 [16] | unvalidated |
| VAT on an advance for goods is due at its receipt, up to its amount, since 1 January 2023, when every relevant element of the future supply is known, the goods precisely identified | built: the deposit invoice carries VAT, split over the quote's sets of taxes in proportion to each set's share of its net after the discount (an accepted quote identifies the goods) | CGI art. 269-2-a as amended by loi n° 2021-1900 art. 30; BOFiP actualité ACTU-2022-00148 of 21 December 2022; BOI-TVA-BASE-20-10 § 65 [10][17] | unvalidated |
| VAT on an advance for a service is due at its receipt (the encaissements basis), unless the business opted for the débits | same as above | CGI art. 269-2-c [11] | unvalidated |
| A deposit invoice may leave out a mention not known when it is issued (the exchange rate, the exact supply date, a variable quantity or price) | built: the deposit invoice names the quote it is drawn from and the share, in lines of its own | BOI-TVA-DECLA-30-20-20-20 § 160 and § 170 [16] | unvalidated |
| The date of the advance is printed when it differs from the invoice's date and is known then | built: the deposit invoice is issued as the request for the advance, before it is received; an advance received before its invoice is a known gap | CGI annexe II art. 242 nonies A-I-10°; BOI-TVA-DECLA-30-20-20-10 § 160 [15] | unvalidated |
| Deposit invoices are numbered and dated like any invoice, and the final invoice refers to each of them | built: the final invoice made from the quote names each deposit invoice by number and date and subtracts it as lines of its own, net and VAT rate by rate, so its totals stay exact; its Factur-X names each deposit invoice it gives back as a preceding invoice (BG-3: number BT-25, issue day BT-26), once, in the order its lines give them back | BOI-TVA-DECLA-30-20-20-10 § 60 [15]; EN 16931-1 BG-3 (0..n) and Factur-X 1.09 EN16931 XSD (`InvoiceReferencedDocument` 0..unbounded) [21]; XP Z12-014 use case 21, through a secondary summary [20] | unvalidated |
| In the electronic invoice, a deposit invoice is type code 386; the final invoice either deducts the deposits as negative lines or reports them as the amount already paid (EN 16931 BT-113), the first keeping each rate's VAT exact | built: the deposit invoice's Factur-X is a 386, and the final invoice, a 380, deducts it as lines of minus one at its price (§ 9) | AFNOR XP Z12-014 use cases 20 and 21, through a secondary summary (Legifiscal) [18] | unvalidated |
| A credit note of part of a final invoice gives no deposit back: the goods or services returned are credited at what they cost, the deposit staying taken off what is kept | built: only a credit note of every line the final invoice sold, each charged as invoiced, carries its deposit lines; one of part of it carries none, and a return worth more than the final invoice still owes is refused there, the rest being corrected by a credit note of the deposit invoice; once credited whole, the final invoice no longer gives the deposit back, so the invoice replacing it does, once, and a deposit invoice counts against its quote for what its own credit notes left of it | the developer's ruling (docs/SPEC.md § 7, 2026-10-14 21:54); no text found | unvalidated |
| Money received beyond what the customer's invoices owe is not an advance on a supply | the customer's « trop-perçu », recorded only while no issued invoice of theirs is still due | follows from the rules above; no text found | unvalidated |

What is **not** found in a text: whether a deposit drawn from several rates must be split rate by rate or may be
invoiced at one rate (the proportional split is the software's choice, the one that keeps the final invoice's VAT per
rate exact); and how a refunded advance is corrected (a credit note on the deposit invoice is assumed, type 503 in the
electronic invoice [18]).

## 3. Company VAT regime: franchise en base

| Rule | Preset | Source | Status |
|---|---|---|---|
| A business under the thresholds charges no VAT: 85,000 € for sales of goods, 37,500 € for services (2026). The reform lowering it to 25,000 € was abandoned | company regime `franchise` excludes the `vat` family for the company that chooses it | secondary sources [5] | unvalidated |
| Its invoices carry "TVA non applicable, art. 293 B du CGI" | mention `fiscal.mention.fr.franchise` | CGI art. 293 B, secondary sources [5] | unvalidated |

**Source conflict on the new wording.** Under the CIBS the reference becomes art. L. 233-3 (one source writes
"223-3") [5]. Sources disagree on when the old wording stops being accepted: 31 December 2027 in one, 30 June 2028
in another [4][5]. The preset keeps the art. 293 B wording; changing it later is a translation edit.

## 4. What an invoice must carry

- CGI annexe II art. 242 nonies A [6]: among others, the seller's and customer's names and addresses, the seller's
  VAT number, the customer's VAT number for an intra-EU supply, the date, a number from a chronological continuous
  series, the quantity and exact designation, the unit price excluding VAT, the rate and amount of VAT per rate,
  any discounts, the supply date, the reference of the exemption provision (12°), and "Autoliquidation" when the
  customer is liable for the tax (13°).
- The reference of the exemption provision (12°) is printed from two places: the mention of the customer's or the
  company's regime (§ 6), and, for a line carrying a VAT at 0 %, the « Mention d'exonération » the company wrote on that
  tax (preset `invoice_fields.exemption_mentions`), on invoices, deposit invoices and credit notes, kept as it read at
  issue. An invoice carrying a VAT at 0 % whose tax words none is issued without it, never refused, until an accountant
  rules; the question asked before the issue names each such tax and where its mention is written. Unvalidated.
- The e-invoicing reform adds the customer's SIREN, the delivery address when it differs, the category of the
  operation (goods, services or both) and whether the seller opted to pay VAT on debits. They apply from
  1 September 2026 for large and mid-sized companies and from 1 September 2027 for SMEs and micro-businesses [6][7].

What issuing refuses without, of the two parties, is a floor kept in code under every preset: the seller's legal name,
address and city, the customer's address and city, and each registration number its identifier requires. A preset may
only add to it (`parties.required_fields`: the seller's `postalCode`, the customer's `billingPostalCode`), never take
from it. France's adds nothing: whether « adresse » in art. 242 nonies A reads with the postal code is the accountant's
to confirm, and today's invoices issue without one. Unvalidated.

### 4a. The category of the operations and the débits option (row 44, 2026-10-09)

Art. 242 nonies A, version in force since 1 January 2025 (décret n° 2024-1195), read on Légifrance [6]:

| Rule | What the software does | Source | Status |
|---|---|---|---|
| I 8° bis: « L'information selon laquelle les opérations donnant lieu à facture sont constituées exclusivement de livraisons de biens ou exclusivement de prestations de services ou sont constituées de ces deux catégories d'opérations » | built: an invoice's `operation_category` (`goods`, `services`, `both`) is chosen on the draft or worked out at issue from its lines' products, fixed at issue and printed « Nature des opérations : … »; a line naming no product, with no choice, refuses the issue; a credit note takes its invoice's | CGI ann. II art. 242 nonies A I 8° bis [6] | unvalidated |
| I 11° bis: « Lorsque le prestataire a opté pour le paiement de la taxe d'après les débits, la mention : « Option pour le paiement de la taxe d'après les débits » » | built: the company's option `vat_on_debits` (profile); fixed on the invoice at issue; the mention printed word for word on every invoice of a company that opted (preset `invoice_fields.vat_on_debits.mention_scope: every_invoice`, ruled 2026-11-18 11:25, A53; `services_only` is the other reading the preset can hold) | CGI ann. II art. 242 nonies A I 11° bis [6]; the option itself CGI art. 269-2-c [11] | unvalidated |
| III: these items apply from 1 September 2026, and from 1 September 2027 for micro, small and medium-sized businesses | printed on every French invoice from now on: the software does not know a company's size, and printing early states only true facts | CGI ann. II art. 242 nonies A III [6] | unvalidated |

The 11° bis mention is fixed text and is printed as the article writes it. The 8° bis line is « l'information »,
with no wording given: « Nature des opérations : Livraisons de biens / Prestations de services / Livraisons de biens
et prestations de services » is the software's own wording, unsourced beyond the article. The débits mention is printed on
every invoice of a company that opted, goods alone included, because the article says only « lorsque le prestataire a
opté », with no condition on the operations. Printing it only where the operations include services, which the software
did until 2026-12-02, read the option as concerning services alone (VAT on goods is due at delivery, CGI art. 269-1-a
[10]); that reading stays available to a preset as `mention_scope: services_only`. An invoice issued before keeps the
mentions it was issued with. Neither item is
written into the Factur-X yet (Known gaps).
- Code de commerce art. L441-9 [8]: the payment date, the conditions of any early-payment discount, the rate of late
  payment penalties, and the fixed recovery indemnity. Art. D441-5 [8] sets that indemnity at 40 €.

The invoice prints these fields. The preset lists the printed wordings as translation keys:
`fiscal.mention.fr.late_payment`, `fiscal.mention.fr.recovery_indemnity` and `fiscal.mention.fr.no_early_discount`.
Their wording is unsourced beyond the articles named.

French invoices are not customarily closed with their total written out in words, and no mention requires it: the
preset turns `document.amount_in_words` off by default under `settings`, and a company may turn it on. Status: custom,
unsourced as law.

## 5. Identifiers

| Identifier | Preset pattern | Source | Status |
|---|---|---|---|
| SIREN: 9 digits, the last a Luhn check digit | `^[0-9]{9}$` | INSEE, secondary sources | unvalidated |
| SIRET: 14 digits (SIREN + 5-digit NIC), Luhn over all 14, or for La Poste's establishments a digit sum divisible by five | `^[0-9]{14}$` | INSEE (situation notices), secondary sources | unvalidated |
| The NIC, the SIRET's last five digits, tells a company's establishments apart | `establishment.code_pattern` `^[0-9]{5}$`; a company's first establishment starts as `00001`, a placeholder the company corrects to its real NIC | INSEE, secondary sources | unvalidated |
| Intra-EU VAT number: `FR`, a two-character key, the SIREN; key = (12 + 3 × (SIREN mod 97)) mod 97 | `^FR[0-9A-Z]{2}[0-9]{9}$` | secondary sources | unvalidated |

The preset names each identifier's check beside its pattern: `luhn` for the SIREN and the SIRET, and `fr_vat_key` for
the VAT number, whose key is checked only when it is two digits. La Poste's establishments are the SIRET's one known
exception, so the preset names it as data, `check_alternatives`: for the numbers starting with La Poste's SIREN
356000000, a digit sum divisible by five (`digit_sum_5`) is a second way in, beside Luhn and never instead of it, as its
head office 35600000000048 passes Luhn and not the sum, while 35600000009075 passes only the sum. Another such exception
is a line of data once sourced here, never code. Unvalidated, like the rest of this section.

Each identifier also carries an `example` the preset itself accepts (`123456782`, `12345678200010`, `FR11123456782`,
synthetic numbers that pass their checks), which an import guide shows; the reader refuses a preset whose example its own
pattern or check refuses. A customer's or supplier's number is kept without spaces and in capitals, as documents print it.
A customer file may bring a business customer without its SIREN: the customer is created with a note in the preview, and
the SIREN is still required on the invoice.

## 5a. Other member states' VAT numbers

An intra-community customer is named on the invoice by its own VAT number, issued by its own state (CGI annexe II
art. 242 nonies A [6]; in the electronic invoice BT-48, which BR-IC-04 requires for an intra-community supply [9]). So a
customer, or a supplier, may hold another member state's number, held to that state's shape; the company's own number
keeps France's pattern and key above. The shapes are the European Commission's, as its VIES service publishes them
(« VAT identification number structure » [19]). VIES writes some numbers with spaces between blocks (`FRXX 999999999`,
`DK99 99 99 99`); the patterns take the number without them, as § 5 does for France's. No other state's check digits
are applied (Known gaps).

| Prefix | VIES format | Preset pattern (`vat_number.foreign_patterns`) | Status |
|---|---|---|---|
| AT | ATU99999999 (the first position after the prefix is always « U ») | `^ATU[0-9]{8}$` | unvalidated |
| BE | BE0999999999, BE1999999999 | `^BE[01][0-9]{9}$` | unvalidated |
| BG | BG999999999 or BG9999999999 | `^BG[0-9]{9,10}$` | unvalidated |
| CY | CY99999999L | `^CY[0-9]{8}[A-Z]$` | unvalidated |
| CZ | CZ99999999, CZ999999999 or CZ9999999999 | `^CZ[0-9]{8,10}$` | unvalidated |
| DE | DE999999999 | `^DE[0-9]{9}$` | unvalidated |
| DK | DK99 99 99 99 | `^DK[0-9]{8}$` | unvalidated |
| EE | EE999999999 | `^EE[0-9]{9}$` | unvalidated |
| EL (Greece) | EL999999999 | `^EL[0-9]{9}$` | unvalidated |
| ES | ESX9999999X, the first and last characters a letter or a digit, never both digits | `^ES(?:[0-9A-Z][0-9]{7}[A-Z]\|[A-Z][0-9]{7}[0-9])$` | unvalidated |
| FI | FI99999999 | `^FI[0-9]{8}$` | unvalidated |
| HR | HR99999999999 | `^HR[0-9]{11}$` | unvalidated |
| HU | HU99999999 | `^HU[0-9]{8}$` | unvalidated |
| IE | IE9S99999L or IE9999999WI (W and I read as letters, which the legend does not define) | `^IE(?:[0-9][0-9A-Z+*][0-9]{5}[A-Z]\|[0-9]{7}[A-Z]{2})$` | unvalidated |
| IT | IT99999999999 | `^IT[0-9]{11}$` | unvalidated |
| LT | LT999999999 or LT999999999999 | `^LT(?:[0-9]{9}\|[0-9]{12})$` | unvalidated |
| LU | LU99999999 | `^LU[0-9]{8}$` | unvalidated |
| LV | LV99999999999 | `^LV[0-9]{11}$` | unvalidated |
| MT | MT99999999 | `^MT[0-9]{8}$` | unvalidated |
| NL | NLSSSSSSSSSSSS (S a letter, a digit, « + » or « * ») | `^NL[0-9A-Z+*]{12}$` | unvalidated |
| PL | PL9999999999 | `^PL[0-9]{10}$` | unvalidated |
| PT | PT999999999 | `^PT[0-9]{9}$` | unvalidated |
| RO | RO999999999, 2 to 10 digits | `^RO[0-9]{2,10}$` | unvalidated |
| SE | SE999999999999 | `^SE[0-9]{12}$` | unvalidated |
| SI | SI99999999 | `^SI[0-9]{8}$` | unvalidated |
| SK | SK9999999999 | `^SK[0-9]{10}$` | unvalidated |
| XI (Northern Ireland) | XI999 9999 99, XI999 9999 99 999, XIGD999, XIHA999 | `^XI(?:[0-9]{9}\|[0-9]{12}\|GD[0-9]{3}\|HA[0-9]{3})$` | unvalidated |

Northern Ireland is not a member state, but VIES checks its numbers for the goods it trades with the Union under the
prefix XI; a customer there holds one.

## 6. Customer tax regimes

| Code | Excludes | Mention | Status |
|---|---|---|---|
| `standard` | nothing | none | unvalidated |
| `exempt` | the `vat` family | `fiscal.mention.fr.exempt`: the exemption's legal reference is still required on the invoice (242 nonies A 12°) | unvalidated |
| `intra_eu` | the `vat` family | `fiscal.mention.fr.intra_eu`: "Autoliquidation" for services (CGI art. 283-2), "Exonération de TVA, article 262 ter I du CGI" for goods | unvalidated |
| `export` | the `vat` family | `fiscal.mention.fr.export`: "Exonération de TVA, article 262 I du CGI" | unvalidated |

In an EN 16931 invoice (Factur-X), a line without VAT carries the VAT category and VATEX exemption code its regime
declares: `intra_eu` K and `VATEX-EU-IC`, `export` G and `VATEX-EU-G`, and the company regime `franchise` E and
`VATEX-FR-FRANCHISE` (EN 16931-1 BT-118, BT-121; codes read in the CEN validation artefacts' code list, CEF VATEX).
`exempt` declares neither, because it does not say which article exempts the sale, so such an invoice is not written
as Factur-X until it does. Unvalidated; `intra_eu` covers goods and services alike, while the printed mention says
« Autoliquidation » for services.

The data model's list `standard, exempt, suspended, export` is Tunisia's. Regime codes are preset data, not a
closed set, and France has no suspended regime in this preset.

## 7. Rounding

EN 16931 BR-CO-17 computes the VAT of each category on the category's taxable amount and rounds the result, not the
sum of rounded line amounts [9]. The preset rounds half-up to the cent, once per rate group (`per_rate_group`), and
allows no other point (`rounding.vat_points`): issuing electronic invoices becomes mandatory (§ 9, [7]), and an EN 16931
invoice whose VAT was summed line by line can break BR-CO-17 (the Factur-X description already reports
`vat_rounding_differs`). A French company is therefore refused « Ligne par ligne » in « Arrondi de la TVA »
(`document.vat_rounding_point`), where a Tunisian one may choose it (TN.md § 10). Unvalidated.

Two documents carry a VAT rounded in several documents, a cent or so away from their base times their rate: a final
invoice, which gives back the VAT each deposit charged, rounded there (20 % of 100.03 less the 6.00 charged on 30.01 is
14.01, where 20 % of 70.02 is 14.00); and the credit note completing an invoice credited in parts, which gives back what
the others left of its VAT. The rule's official check compares the two amounts within one currency unit either way [24],
so their Factur-X is written with the VAT they charge. The description lets a rate differ by one cent for each deposit
line given back and each other credit note of the invoice, and still reports `vat_rounding_differs` beyond that: a
deposit charged at another rate than the invoice's is not a rounding. Unvalidated.

## 7a. A stamp on a credit note

The preset ships no stamp component: no stamp duty on French invoices was found to model. A company may still add a
fixed charge per document of its own, so the preset states what a credit note does with such a charge: `given_back_once`,
the credit note completing the invoice gives it back once, as the Tunisian preset does (docs/fiscal/TN.md § 4a). No
French text was looked for, as no French stamp is modelled; this is the preset's choice, and the starting value of the
company setting « Timbre de la facture sur un avoir » (`credit_note.stamp`), which may say `kept` instead. Unvalidated.

## 8. Numbering and languages

- One or more chronological continuous series, with no gaps (242 nonies A) [6]. The preset's defaults are one
  series per document type, written `FA-{YYYY}-{MM}-{SEQ:5}`, `AV-…` and `BL-…` (month printed since 2026-10-04), the
  sequence reset every year. Unvalidated.
- The preset's document language is French.

## 9. Out of POC scope: electronic invoicing

Receiving electronic invoices is mandatory for every business from 1 September 2026. Issuing them is mandatory for
large and mid-sized companies from 1 September 2026 and for SMEs and micro-businesses from 1 September 2027 [7].
E-invoicing comes after the POC (docs/SPEC.md § 2).

Which e-invoice formats a country's invoices are written in is the law's, so the preset's (`e_invoicing.formats`), never
a company switch: France's preset names `factur_x`, the hybrid PDF/A-3 and CII format in its EN 16931 profile [21],
which twes-in writes on request of an issued invoice or credit note. Whether the reform's platforms take it is not read
in a primary source here (the calendar's page refused the fetch, [7]). No other format is built; one becomes a preset
value once written and sourced here. Unvalidated.

## Known gaps

- The CIBS article numbers replace the CGI references from 1 January 2027 (§ 2, § 3), not yet reflected.
- La Poste's SIRET exception (§ 5): INSEE states no rule; it is read from INSEE's situation notices of 35600000009075
  and 35600000000048 (https://api-avis-situation-sirene.insee.fr/identification/pdf/35600000009075, read 2026-10-21).
- The encaissements basis for services (§ 2a): the VAT on what was received in a period, not computed; the débits
  option is recorded on the company and printed (§ 4a), but nothing computes the VAT due from it.
- The category of the operations and the débits option (§ 4a) are printed but not written into the Factur-X: where the
  French extension carries them was not researched.
- The CA3/CA12 themselves and the CIBS article numbers for § 2a, not researched.
- A VAT key of letters (numbers issued without a SIREN) is accepted unchecked (§ 5).
- Another member state's VAT number (§ 5a) is checked for its shape only, never for that state's check digits, and its
  prefix is not compared with the customer's country.
- Mention wording (§ 4, § 6) is unsourced beyond the articles named.
- Advances (§ 2b): the split of a deposit over several rates and the correction of a refunded advance are not in any text found; CGI art. 289 itself was read only as cited by the BOFiP; an advance received before its deposit invoice (its date printed) is not offered.

## Sources

1. CGI art. 278: https://www.legifrance.gouv.fr/codes/article_lc/LEGIARTI000026950057
2. CGI art. 278-0 bis: https://www.legifrance.gouv.fr/codes/article_lc/LEGIARTI000051215148
3. CGI, rates section (art. 278-0 to 281 octies): https://www.legifrance.gouv.fr/codes/section_lc/LEGITEXT000006069577/LEGISCTA000006179654/
4. CIBS postponement: https://fiscalonline.com/Entreprise/report-1er-janvier-2027-recodification-tva-cibs ; https://www.cridon-ne.org/recodification-tva-cibs-reportee/ ; https://www.pwcavocats.com/fr/ealertes/ealertes-france/2026/fevrier/la-recodification-de-la-tva-dans-le-cibs-un-nouveau-referentiel-a-apprivoiser.html
5. Franchise mention: https://gesticompta.com/franchise-de-tva-la-mention-obligatoire-sur-les-factures-des-micro-entrepreneurs-change-au-1er-septembre/ ; https://synapx.fr/blog/mention-tva-franchise-cibs-facture/
6. CGI annexe II art. 242 nonies A: https://www.legifrance.gouv.fr/codes/article_lc/LEGIARTI000050811276
7. E-invoicing calendar: economie.gouv.fr (fetch refused with 403 in this round) and secondary sources.
8. Code de commerce art. L441-9 and D441-5 (décret n° 2012-1115), Légifrance.
9. EN 16931-1:2017, business rule BR-CO-17.
10. BOI-TVA-BASE-20-10 (delivery of goods): https://bofip.impots.gouv.fr/bofip/534-PGP.html/identifiant=BOI-TVA-BASE-20-10-20221221
11. BOI-TVA-BASE-20-20 (services): https://bofip.impots.gouv.fr/bofip/283-PGP.html/identifiant=BOI-TVA-BASE-20-20-20181107
12. CGI art. 287: https://www.legifrance.gouv.fr/codes/article_lc/LEGIARTI000048826856
13. BOI-TVA-DECLA-20-20-10-10 (filing dates): https://bofip.impots.gouv.fr/bofip/1001-PGP.html/identifiant=BOI-TVA-DECLA-20-20-10-10-20150506
14. impots.gouv.fr, CA12 due date: https://www.impots.gouv.fr/professionnel/questions/je-suis-soumis-au-regime-simplifie-dimposition-la-tva-quelle-echeance-dois
15. BOI-TVA-DECLA-30-20-20-10 (invoice mentions), 18 October 2013: https://bofip.impots.gouv.fr/export/pdf/319741
16. BOI-TVA-DECLA-30-20-20-20 (simplified and particular invoices), 25 September 2019: https://bofip.impots.gouv.fr/export/pdf/320369
17. BOFiP actualité ACTU-2022-00148, « Exigibilité de la TVA sur les acomptes perçus dans le cadre de livraisons de biens », 21 December 2022: https://bofip.impots.gouv.fr/bofip/13758-PGP.html/ACTU-2022-00148
18. Legifiscal, « Facturation électronique – cas d'usage n° 20 et 21 : les acomptes » (secondary, on AFNOR XP Z12-014): https://www.legifiscal.fr/creation-entreprise/facturation-obligations/facturation-electronique-cas-usage-n20-21-acomptes.html
19. European Commission, VIES, FAQ « VAT identification number structure »: https://ec.europa.eu/taxation_customs/vies/#/faq ; the table was read from the page's own English text, https://ec.europa.eu/taxation_customs/vies/assets/i18n/en.json (keys `faq_label_<prefix>format`, `faq_lbl_remarks`, `faq_txt_notes`), on 2026-10-09.
20. Sovos, « Use case 21: Final invoice after advance payment » (secondary, on AFNOR XP Z12-014 § 3.2.19: the final invoice is a 380 and BG-3 names each pre-payment invoice, BT-25 and BT-26): https://docs.sovos.com/indirect-tax/indirect-tax-products/einvoicing/compliance-network/country-setup-guides/france/lifecycles-and-use-cases/use-case-21-final-invoice-after-advance-payment
21. Factur-X 1.09, EN16931 profile XSD, `HeaderTradeSettlementType/InvoiceReferencedDocument` minOccurs 0, maxOccurs unbounded, read in the copy shipped by the BSD-licensed `factur-x` library (akretion/factur-x, src/facturx/xsd_and_schematron/facturx-en16931/) on 2026-10-09; Peppol's semantic model gives BG-3 « one or more preceding invoices », 0..n: https://docs.peppol.eu/tdd/sk/tdd-sk/trn-tdd/semantic-model/bg-03/
22. Livre des procédures fiscales, art. L102 B: https://www.legifrance.gouv.fr/codes/article_lc/LEGIARTI000041471233/ (read through docs/research/tax-data-france.md § 3).
23. Code de commerce, art. L123-22: https://www.legifrance.gouv.fr/codes/article_lc/LEGIARTI000006219327 (read through docs/research/tax-data-france.md § 3).
24. CEN's validation artefacts for EN 16931, the CII schematron's BR-CO-17 assertion (`CalculatedAmount` within 1 of the rounded base times rate, either way): https://github.com/ConnectingEurope/eInvoicing-EN16931/blob/master/cii/schematron/CII/EN16931-CII-model.sch (read 2026-12-21).
