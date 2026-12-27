# Tunisia (TN): fiscal rules behind the preset

Research round of 2026-09-13. **Every rule below is `unvalidated`** until a Tunisian chartered accountant
(expert-comptable) confirms it; nothing here is legal advice. `api/config/fiscal/TN.yaml` is derived from this
file: a rule changes here first, with its source, and the preset follows in the same change. Where sources
disagree, both are cited and the preset's choice is stated.

## 1. Currency

| Rule | Preset | Source | Status |
|---|---|---|---|
| The dinar (TND) has three decimals (1 dinar = 1000 millimes) | `currency: TND`, `minor_unit: 3` | ISO 4217; Unicode CLDR through Symfony Intl (`Currencies::getFractionDigits('TND')` = 3) | unvalidated |
| A company there starts in Tunisia's one time zone, which its days and dates turn in (not a fiscal rule: what a company opened by an operator starts with, changed in its profile) | `timezone: Africa/Tunis` | IANA time zone database, `zone1970.tab` (TN: Africa/Tunis, the only zone) | unvalidated |

## 1a. Keeping records

| Rule | Preset | Source | Status |
|---|---|---|---|
| Every accounting document is kept ten years | `retention_years: 10` | Code de l'IRPP et de l'IS, art. 62 [19] | unvalidated |

The article does not say from when the ten years run, so a company closed down in the app is kept until 31 December of
the year it closed plus ten years, which is never shorter than the law whichever start applies. Unvalidated.

The start is the preset's `retention_counted_from: closing_year_end`, its only value today: a start the law names
later, once sourced, is a new value there. The platform's setting « Années gardées en plus après fermeture »
(`company.retention_extra_years`) adds whole years (0 by default, at most 20), never fewer, so the law's years stay the floor. The day is fixed when the company closes:
a company already closed keeps the day it was given, whatever either value says later.

## 2. VAT (TVA)

| Rule | Preset | Source | Status |
|---|---|---|---|
| Rates: 19 % normal, 13 % intermediate, 7 % reduced | components `TVA19` (default), `TVA13`, `TVA7` | Code de la TVA art. 7, as amended by loi n° 2017-66 du 18 décembre 2017 (LF 2018) [1]; LF 2026 (loi n° 2025-17 du 12 décembre 2025) leaves them unchanged [5] | unvalidated |
| The VAT base is the price "tous frais, droits et taxes inclus … à l'exclusion de la TVA", so FODEC enters it | FODEC `enters_vat_base: true` | Code de la TVA art. 6-I [2] | unvalidated |
| Exports are outside VAT (no VAT charged) | customer regime `export` excludes the `vat` family | Code de la TVA art. 11 (exportations), cited in [1] | unvalidated |

**Source conflict.** The Ministry of Finance's overview page [9] still lists 18 %, 12 % and 6 %, the rates in force
before LF 2018. It is stale; the preset follows the amended code [1].

## 2a. When VAT is due, and when it is declared (row 112, 2026-09-25)

| Rule | What the software does | Source | Status |
|---|---|---|---|
| The taxable event of a sale of goods is the delivery; for successive orders it is the delivery, at the latest the invoice date | a delivered invoice's VAT counts in the month of its issue date | Code de la TVA art. 5-2 [17]; Ministère des Finances FAQ [18] | unvalidated |
| The taxable event of a service is its performance, or the receipt of the price or of an advance when that comes first | same as above: the issue date, not the performance or the receipt | Code de la TVA art. 5-3 [17] | unvalidated |
| Every VAT-registered business outside the régime forfaitaire declares monthly, even when nothing is due: within the first 15 days of the following month for a natural person, the first 28 days for a legal person | nothing yet: no declaration is produced (row 91) | Code de la TVA art. 18-I [12] | unvalidated |
| A natural person under IRPP art. 62 III ter declares quarterly, within the first 15 days of the month after each calendar quarter (LF 2023 art. 57) | not modelled | Code de la TVA art. 18 as amended by loi n° 2022-22 [12] | unvalidated |

What the home shows is therefore the VAT **on the invoices issued in the month**, labelled « TVA collectée »
(docs/SPEC.md § 7, 2026-09-24 11:40). For goods invoiced on delivery it is the month's due VAT; for a service invoiced
before its performance and before any payment it comes early, and for a service paid in advance of its invoice it comes
late. It is never called « à déclarer ».

## 2b. Advances (avances, acomptes) and the deposit invoice (row 208, 2026-10-07)

| Rule | What the software does | Source | Status |
|---|---|---|---|
| For a service, the receipt of the price or of an advance before the service is performed is the taxable event: VAT is due on the advance | built: a deposit invoice drawn from an accepted quote, carrying VAT on the advance, split over the quote's sets of taxes in proportion to each set's share of its net after the discount | Code de la TVA art. 5-3 [17] | unvalidated |
| For a sale of goods the taxable event is the delivery: an advance received before it is not a taxable event | built: the deposit invoice carries VAT on a goods advance too, which collects it earlier than the law requires, never later; an untaxed goods advance is a known gap | Code de la TVA art. 5-2 [17] | unvalidated |
| For building works, a provisional statement or partial invoice makes VAT due | not modelled (no works regime) | Code de la TVA art. 5-5-a [17] | unvalidated |
| Every VAT-registered business outside the régime forfaitaire issues an invoice for each operation it carries out, unless the contract stands as proof | built: the deposit invoice is an invoice, numbered in the invoice series, with the mentions of § 7; the final invoice subtracts each deposit as lines of its own, net and tax rate by rate | Code de la TVA art. 18-II [13] | unvalidated |
| A credit note of part of a final invoice gives no deposit back: the goods or services returned are credited at what they cost, the deposit staying taken off what is kept | built: only a credit note of every line the final invoice sold, each charged as invoiced, carries its deposit lines; one of part of it carries none, and a return worth more than the final invoice still owes is refused there, the rest being corrected by a credit note of the deposit invoice; once credited whole, the final invoice no longer gives the deposit back, so the invoice replacing it does, once, and a deposit invoice counts against its quote for what its own credit notes left of it | the developer's ruling (docs/SPEC.md § 7, 2026-10-14 21:54); no text found | unvalidated |
| Money received beyond what the customer's invoices owe is not an advance on a supply | the customer's « trop-perçu », recorded only while no issued invoice of theirs is still due | follows from the rules above; no text found | unvalidated |

What is **not** found in a text: whether issuing an invoice that shows VAT on a goods advance makes that VAT due anyway
(France has such a rule; none was found here); whether the 1 TND stamp of § 4 is due on a deposit invoice as on any
invoice; and how FODEC (§ 3) applies to an advance on goods it covers. All three are open questions for the accountant.

## 3. FODEC (taxe professionnelle de compétitivité)

| Rule | Preset | Source | Status |
|---|---|---|---|
| 1 % of the price excluding taxes, for listed industrial products, due at the production and import stages | component `FODEC`, rate 1, **not** a default: it applies to listed products only, chosen per product | décret n° 2000-634 du 13 mars 2000 (product list) [6]; Note commune n° 13 (product list) [7] | unvalidated |
| FODEC enters the VAT base | `enters_vat_base: true` | Code de la TVA art. 6-I [2] | unvalidated |
| FODEC is rounded where VAT is rounded | follows `rounding.vat_point` | no source found; the preset's choice | unvalidated |
| Products and services exported by a person liable to FODEC are exempt: « Sont exonérés de la taxe les produits et services exportés par les personnes soumises à cette taxe » | **not applied yet**: the customer regime `export` excludes `vat` only, so an export line keeps its FODEC; the texts' answer is `excluded_families: [vat, levy, stamp]`, a preset change alone (`ManageInvoicesTest::testAnExportRegimeExcludingTheLevyAndTheStampAsTheTextsSayIsAPresetChangeAlone`), made once the accountant confirms (ruled 2026-11-18 11:25, C107) | loi n° 99-101 du 31 décembre 1999 (LF 2000) art. 36 al. 3, as widened to services by LF 2010-58 art. 15, Recueil 2026 pp. 167-168 [31]; the 1999 wording « les produits exportés par les fabricants soumis à cette taxe », JORT n° 105 pp. 2744-2745 [32] | unvalidated |

**The founding text.** FODEC was instituted by loi n° 99-101 du 31 décembre 1999 (LF 2000), art. 36 (« Est instituée
au profit du fonds de développement de la compétitivité dans les secteurs industriel, de services et de l'artisanat une
taxe due sur les services et sur les produits importés ou fabriqués localement »), and art. 37 sets its rate, « La taxe
est due au taux de 1% » on turnover before VAT [31] [32]. The secondary sources' loi n° 88-145 and loi n° 94-127 [6][8]
were not read and nothing here rests on them.

## 4. Stamp duty on invoices (droit de timbre)

| Rule | Preset | Source | Status |
|---|---|---|---|
| 1.000 TND per invoice, since 1 January 2023 (was 0.600) | component `TIMBRE`, `fixed_document`, amount 1.000, default | Code des droits d'enregistrement et de timbre art. 117 n° 6, as amended by décret-loi n° 2022-79 (LF 2023) art. 69; Note commune DGELF n° 02/2023 du 14 février 2023 [3] | unvalidated |
| The stamp is outside every tax base and untouched by every discount | calculator rule, pinned by pricing vectors | follows from its nature as a per-document duty; no explicit text found, and the VAT code's art. 6-I counts « tous frais, droits et taxes » in the base (VAT aside) [17], which could be read to take the stamp in: an accountant question | unvalidated |
| Large retail outlets pay 1.5 TND on invoices of 50 to 100 TND and 2 TND above | **not modelled** (ruled 2026-09-13; amount editable per company) | LF 2026 (loi n° 2025-17) art. 20 n° 6, new n° 6 bis of art. 117-I: « Les factures délivrées par les grandes surfaces commerciales … dont le montant varie de 50 dinars à 100 dinars 1,500 par facture ; dont le montant est supérieur à 100 dinars 2,000 par facture », JORT n° 148 pp. 3344-3345 [23]; earlier read from an audit firm's commentary [5]; LF 2027 leaves it unchanged (§ 13) | unvalidated |
| Invoices relating to exports are exempt from the stamp: art. 118 « Sont exonérés du droit de timbre dû sur les actes et écrits : … 29- les factures relatives à des opérations d'exportation »; the DGI adds invoices made out to totally exporting companies | **not applied yet**: the regime `export` excludes `vat` only, so an export invoice is stamped; the texts' answer is the regime excluding `stamp` too (§ 3, § 9), made once the accountant confirms (C107) | art. 118-29°, added by LF 98-111 art. 69 [21]; Note commune n° 6/2004 § II.3 [20] (the totally exporting companies: doctrine, not the code) | unvalidated |
| A company liable to corporate tax pays the invoice stamp on its monthly declaration, by law; another person may do so with an authorization from its tax office, revocable and ending with any change of operator | **not modelled**: the stamp stays in every invoice's figures either way | arts. 124 and 125 [21]; the authorization's model, Note commune n° 5/2004 [36] | unvalidated |
| Whoever pays it on declaration writes on each invoice « droit de timbre payé sur déclaration » and, « le cas échéant », the number and date of the authorization | printed when the company says so on its profile (« Droit de timbre payé sur déclaration », off by default, offered by the preset's `invoice_fields.stamp_on_declaration`), on every invoice and credit note issued afterwards, with the authorization as the company writes it when given, optional since a company paying by law holds none; kept at issue, so a reprint says it; the stamp stays in the figures (C107, plan row S0.10x-c107s) | art. 127, amended by LF 2003-80 art. 95 [21]; NC 5/2004's model says the documents « comportent obligatoirement le numéro et la date de cette autorisation » [36] | unvalidated |
| Large retail (grandes surfaces, multi-department stores, franchises; in practice DGE/DME enterprises) pay **0.100 TND on each till receipt** (ticket de caisse), issued in a continuous series | a component of its own for the till, opt-in per company and **never an invoice default** (ruled 2026-10-04); built with the till module, not yet modelled | LF 2022 art. 54, in force 1 February 2022, reported as « new art. 135 bis » of the Code des droits d'enregistrement et de timbre by press summaries only (Gnet, Tunisie Numérique, tustex, Tekiano); LF 2026 art. 20 n° 7 names it « le droit sur les tickets de vente délivrés aux clients, prévu par le numéro 10 du paragraphe I de l'article 117 » [23], so in today's code it is **art. 117-I n° 10**, whose amount was not re-read; the ministry's Note commune n° 15 not opened; a 50 TND threshold appeared in one draft-stage article and is not confirmed | unvalidated |

## 4a. Correcting an invoice: the stamp and a discount on a credit note

| Rule | Preset | Source | Status |
|---|---|---|---|
| A credit note (facture d'avoir) is itself an invoice subject to the stamp of art. 117-I 6°: « le droit de timbre couvre : toutes les factures y compris les factures partielles ainsi que les factures d'avoir » | `corrections.stamp: given_back_once`: the credit note completing the invoice gives its stamp back once, a partial one none (below; developer ruling, the treatment the texts leave open) | Note commune n° 6/2004 [20], commenting art. 76 of LF 2003-80, the text the 2025 code still cites as the source of n° 6's wording [21]; the duty was 0.200 then, 1.000 now (§ 4) | unvalidated |
| The invoice's stamp falls due when the invoice is issued, so a later credit note does not undo it; no text found provides for giving it back through a credit note | as above | Code des droits d'enregistrement et de timbre art. 119-I 7° « à l'émission pour les factures » [21] | unvalidated |
| Who bears the stamp on a credit note is not settled by a text: art. 129 makes everyone who drew up a stamped writing jointly liable, and says nothing of passing it on | as above | art. 129-I [21] | unvalidated |
| A discount on the whole document leaves the base of the lines it was shared over; a credit note of part of the lines gives back their share, not the whole discount, because the base is the price actually charged | built: a credit note gives back its share of the document discount by its lines' base and of each line's discount amount by quantity, the completing one what is left (below) | Code de la TVA art. 6-I, the base is « le prix des marchandises, des travaux ou des services » [17]; the sharing itself is the calculator's (§ 10), not a text's | unvalidated |

**What the 2004 note covers.** Its scope sentence reads « Le droit de timbre fixé à 0.200 dinars prévu par le n° 6 du
paragraphe I de l'article 117 … s'applique aux factures et documents en tenant lieu utilisés par les professions
libérales ainsi que par les entrepreneurs de bâtiments et de travaux », and the list that follows opens with « toutes les
factures y compris les factures partielles ainsi que les factures d'avoir » before the documents of those professions.
It is read here as covering every invoice, the professions' documents being added to them; an accountant should confirm
that reading.

**Two readings left open.** Art. 118-13° exempts « les factures des commerçants non acceptées par les débiteurs ou non
acquittées par ces derniers » [21]: read literally it would free an invoice the customer refuses or never pays, against
art. 119-I 7°, which makes the duty due at issue. Art. 74, which makes duties « devenus restituables suite à la survenance
d'un événement postérieur » restituable, sits in the registration part of the same code [21]; whether it reaches a stamp
paid on an invoice later credited was not found. Nothing is built on either.

**What twes-in does, until an accountant reads this section.** The preset says `corrections.stamp: given_back_once`,
the starting value of the company setting « Timbre de la facture sur un avoir » (`credit_note.stamp`), which a company
may set to `kept` after asking its accountant (Q2); a change reaches only the credit notes still in draft or drafted
afterwards, since one issued or cancelled keeps the figures it had then. Under `given_back_once`, a credit note gives the invoice's stamp back
once at most, all of it on the credit note completing the invoice (the one
crediting at least what the invoice's lines came to, less what its credit notes already issued credited), and none on a
partial one, whose editor says under the charges that the completing credit note gives it back (the preview names
why a chosen stamp is left out, so a note of an invoice that charged none promises nothing). That keeps the full
refund the product made before, bounded so the stamp is never given back twice; the
other value, `kept`, never gives it back. A credit note gives back its share of the document discount by its lines'
base, and each line naming the invoice line it credits gives back its share of that line's discount amount by quantity;
the credit note completing the invoice, or the line, takes what is left, so the credit notes add up to the invoice's
discount exactly and never to more. A credit note takes no document discount of its own. Developer ruling, unvalidated.
Each percentage tax goes the same way: the invoice rounds a rate's tax once over its lines and each credit note rounds
its own, so the credit notes of its lines one by one could come to a millime more than it charged and the last be
refused; the credit note completing the invoice takes what is left of each tax instead, where the difference is no
more than that rounding (one smallest unit a credit note, or one a line carrying the tax where the company rounds VAT
line by line), and a credit note taxing other figures keeps its own. A line returned piece by piece goes the same way:
the credit note completing the line takes what is left of its net, where the difference is no more than one smallest
unit each time the line was rounded, and a line credited at another price keeps its own.
Arithmetic, not a text: unvalidated.

**The credit note's own stamp, not offered yet (C107).** The ruling of 2026-11-18 11:25 names a third value,
`stamped_as_invoice`: the credit note bears the stamp as an invoice does (NC 6/2004 [20]) instead of giving the
invoice's back. It is not built: what such a stamp does to the credit note's figures, added to what the customer is
given back or taken from it, and who bears it (art. 129 [21]), is in no text read, and building it would choose that
answer for the company. It waits for the accountant (plan row S0.10x-c107n); the company setting keeps its two values.

## 5. Withholding on payments (retenue à la source)

| Rule | Preset | Source | Status |
|---|---|---|---|
| 1 % of amounts of 1000 TND or more, VAT included, paid by the State, local authorities, legal persons and individuals under the real regime | component `RS1`, `withholding_total`, rate 1, threshold 1000.000, **not** a default: it depends on the customer being a withholding payer, chosen on the customer | Code de l'IRPP et de l'IS art. 52-I; rate lowered from 1.5 % to 1 % by loi n° 2020-46 du 23 décembre 2020 (LF 2021) art. 14 [4] | unvalidated |
| The threshold and the base are the amount including VAT; the stamp duty is **not** part of either | calculator rule: base = total of lines and percentage taxes, fixed charges excluded | "y compris la TVA" is in the text [11]; nothing found on the stamp, so this is the preset's choice | unvalidated |
| A credit note of an invoice that withheld withholds at the same rate, whatever the credit note's own total, so the credit notes of an invoice add up to it exactly | calculator rule: a correction takes the withholdings its document charged, threshold aside, and the one completing the invoice's withholding base takes what is left of its amount instead of rounding a share of its own | nothing found on correcting a withheld invoice; this is the preset's choice | unvalidated |
| Exclusions: subscriptions, insurance contracts, leasing and Islamic finance contracts, price-controlled products, purchases from farmers and fishers | not modelled (customer and product level) | art. 52-I as shown by [11] | unvalidated |
| Reduced rates of 0.5 % apply to some suppliers (for example those taxed at the 10 % corporate rate) | not modelled; the rate is editable per company | [11] | unvalidated |

**The rate, read in the code (C107).** The ministry's French Code de l'IRPP et de l'IS (file of 16 July 2025, carrying
LF 2024-48) keeps **1,5 %** as art. 52-I g)'s rate on « montants égaux ou supérieurs à 1000 D y compris la taxe sur
la valeur ajoutée » paid for goods, equipment and services, and goes on: « Ce taux est réduit à 1% pour les montants
dont les bénéfices en provenant sont soumis à l'impôt sur les sociétés au taux de 20% … et à 0.5% pour les montants
dont les revenus en provenant bénéficient de la déduction des deux tiers ou … au taux de 10% »; its footnote: « Ce
taux s'applique aux montants payés à partir du 1er janvier 2021 au profit des personnes morales soumises à l'IS selon
le taux général » [33]. So the 9anoun mirror's 1.5 % [11] is the article's general rate, not a stale one, and 1 % is
the reduced rate for a supplier at the general corporate rate, which the code now writes as 20 % (§ 5a's « 15 % » is
the LF 2021 commentators' figure [4]). The preset keeps `RS1` at 1 %, the rate most sales to a company meet; which
rate a payer applies depends on the supplier, an accountant question (the reading after LF 2026 is not checked: the
French code read predates it).

**The threshold: an invoice or a payment.** « la retenue à la source de 1,5% s'effectue : sur tout montant payé dans
le cadre d'une facture comportant un montant égal ou supérieur à 1000 D TTC, même si le montant payé est inférieur à
ce montant, — sur tout montant payé égal ou supérieur à 1000 D TTC, même si le montant porté sur la facture est
inférieur à ce montant, c'est le cas d'un paiement se rapportant à plusieurs factures » (Note commune n° 4/2014 § 2.1
[34]; the same rule for public buyers since NC 19/2004, whose example withholds on one payment of 2000 D for invoices of
800, 700 and 500 D [35]). twes-in tests the threshold per document. One payment settles one invoice, and an expense has
one payment, so a payment of 1000 D or more never covers documents each under it: a « per payment » basis would read
the same today, and is not offered (plan row S0.10x-c107w, deferred until a payment can settle several documents). A
purchase split into several invoices and payments each under 1000 D is aggregated by no text read: an accountant
question.

### 5a. When the company pays a supplier (row 111, 2026-09-25)

The same article binds the company as a PAYER: a legal person, or an individual under the real regime, withholds on
what it pays for goods, equipment and services from 1000 TND VAT included, and hands the supplier the rest [4] [11].

| Rule | Modelled as | Source | Status |
|---|---|---|---|
| Paying a supplier 1000 TND or more, VAT included, withholds 1 % | an expense's payment withholds the preset's one active `withholding_total` component (`RS1`, rate 1, threshold 1000.000) when its gross reaches the threshold; `withholding_rate`, `withholding_amount` and the amount paid are kept on the expense | art. 52-I; LF 2021 art. 14 [4] [11] | unvalidated |
| The rate depends on the SUPPLIER: 1 % for one whose profits bear the 15 % corporate tax, 1.5 % in the article's general case, 0.5 % for one at the 10 % rate or with the two-thirds deduction | the payment says its own rate, which replaces the default; "0" withholds nothing (an excluded purchase, an exempt supplier) | [11]; the 0.5 / 1 / 1.5 split is also reported by [16] | unvalidated |
| The threshold is compared with the amount VAT included, and the withholding is taken on it | the gross of the expense (its lines, their FODEC and their VAT) less its fixed charges: the stamp is in neither the threshold nor the base | "y compris la taxe sur la valeur ajoutée" [11]; one secondary source [16] says the base is the amount before VAT, contradicting the article's text; the stamp's place is not found in a text (accountant question) | unvalidated |
| A bill at several VAT rates is withheld rate by rate | the payment withholds on each VAT rate's part taxes included (its base, FODEC inside it, plus its VAT) and rounds each part; the expense's withholding is their sum, and its TEJ certificate carries one operation a rate, adding up to the amount the payment kept: where a part worked out again is a millime off it, the largest part takes the difference | TEJ cahier des charges, September 2026 § 7.3.2.4: one `TauxTVA` an operation, `MontantRS = MontantTTC × TauxRS` [22] | unvalidated |
| Other natures: fees 3 %, commercial rents 15 %, and others | **not modelled**: an expense does not say its nature; the rate is said on the payment | [16], not checked against the code | unvalidated |
| The certificate of withholding given to the supplier, and the monthly declaration | the month's TEJ file (`DeclareTejWithholdings`), one certificate a payment and one operation a VAT rate of its bill; a payment to a vendor merged away since stays under that vendor's name, what its card lacks read from the vendor kept; a payment withholds from a vendor's record alone, and one named by mistake is put right until the books are closed; the stamp has no place in it, so what the supplier is handed exceeds the declared net served by the stamp | TEJ cahier des charges, September 2026 [22]; FODEC inside `MontantHT` and the stamp left out are an accountant question | unvalidated |

## 6. VAT withholding by public buyers (art. 19 bis): deferred

The State, local authorities and public establishments and enterprises withhold 25 % of the VAT on purchases of
1000 TND or more, VAT included, since 1 January 2016, with exceptions (utilities, leasing, microfinance,
price-controlled products) [12]. Its base is the VAT amount, which none of the three tax kinds expresses. **Deferred
by ruling of 2026-09-13**; the revisit is a fourth kind when public-sector invoicing is in scope.

## 7. What an invoice must carry

Code de la TVA art. 18-II [13]: the date; a serial number from an uninterrupted series; the name, address and tax
identifier of the seller; the name and address of the customer and, with exceptions, its tax identifier; the
designation and the price excluding VAT of each item; the VAT rates and amounts; and, for operations under VAT
suspension, « le montant de la taxe sur la valeur ajoutée ayant fait l'objet de suspension », with a quarterly list of
those invoices naming each one's purchase attestation [17]. The printed invoice's template writes these fields
(`api/templates/pdf/invoice.html.twig`), **except the suspended VAT amount, which it does not print** (C107: a
suspended line's VAT is left out, not computed). The preset's `mentions` lists none of them; each customer regime
names its own mention.

What issuing refuses without, of the two parties, is a floor kept in code under every preset: the seller's legal name,
address and city, the customer's address and city, and the tax identifier each holder must carry. A preset may only
add to it (`parties.required_fields`: the seller's `postalCode`, the customer's `billingPostalCode`); Tunisia's adds
nothing, as art. 18-II names an address and no postal code. Unvalidated.

**The regime mentions' wording (C107).** Code de la TVA art. 11-I: « Pour les affaires réalisées à l'exportation ou
en suspension de la taxe sur la valeur ajoutée, l'une des mentions suivantes doit être portée sur la facture « vente à
l'exportation » ou « vente en suspension de la taxe sur la valeur ajoutée suivant attestation d'achat en suspension de
la taxe sur la valeur ajoutée n°.......... du........................ » », and the seller's copy keeps the goods' exit
certificate or the attestation's number and date [17]; the Arabic code « محيّنة في غرة جانفي 2026 » keeps both [37].
twes-in prints « Exportation exonérée de la TVA. » and « Vente en suspension de la TVA. » (`fiscal.mention.tn.export`,
`fiscal.mention.tn.suspended`), with no attestation printed: an invoice to a customer whose regime asks one keeps the
attestation's number and date (the preset's `purchase_attestation`, plan row S0.10x-c107p), optional and not printed
until the accountant confirms. The texts' wording is a preset change for the export mention
and needs the attestation's number and date on the invoice for the suspension one, with the suspended amount above:
ruled 2026-11-18 11:25 to be built at today's defaults and switched once the accountant confirms (plan rows
S0.10x-c107e and S0.10x-c107p). No text prescribes a mention for an exempt sale, so a tax's
« Mention d'exonération » is neither offered nor printed here (it is where a preset sets `invoice_fields.exemption_mentions`).

The total written out in words beneath the figures (« Arrêtée la présente facture à la somme de … ») is a custom of
Tunisian invoices, not a requirement found in art. 18-II: the preset turns `document.amount_in_words` on by default
under `settings`, and a company may turn it off. Status: custom, unsourced as law.

## 8. Tax identifier (matricule fiscal)

| Rule | Preset | Source | Status |
|---|---|---|---|
| Seven digits, a check letter, the VAT code, the category code and a three-digit establishment number: `1234567A/B/M/000` (13 characters, the ministry's cahier des charges « Déclaration d'employeur », 2006, p. 43-44) | identifier `matricule_fiscal` read by `parts` (`number`, `key`, `vat_code`, `category`, `establishment`), stored as `written` `{number}{key}/{vat_code}/{category}/{establishment}`; required for the company and business customers | the layout: the cahier; the rest: secondary sources only [8] | unvalidated |
| The check letter is never I, O or U; the VAT code is one of A, B, D, N, P; the category one of C, M, N, P, or E for a secondary establishment | the parts' patterns `[A-HJ-NP-TV-Z]`, `[ABDNP]`, `[CEMNP]`; a value outside them is refused, its part named, as each letter part's `on_mismatch: refuse` (the default) says; `on_mismatch: mark` keeps it instead and marks the holder « À vérifier » (below) | secondary sources only, which disagree (F as a VAT code); refused as ruled 2026-10-20 22:38, the switch per letter part ruled 2026-11-18 11:25 with no F and `refuse` everywhere (SPEC § 7, B75, C113) | unvalidated |
| An establishment other than the seat (`000`) is category E | `part_rules` `secondary_establishment` | secondary sources only [8] | unvalidated |
| The establishment number is the establishment's code | `establishment.code_pattern` `^[0-9]{3}$`; a company's first establishment starts as `000`, which the company corrects if its matricule says otherwise | same | unvalidated |
| The check letter has an algorithm | **not implemented** (no primary source) | none | unvalidated |

The preset's `example` for the matricule is `1234567A/B/M/000`, the shape above, which an import guide and the forms show,
with a hint (`hint_key`) that it starts with its seven digits. Every holder's matricule, the company's own too, is kept
without spaces or invisible characters and in capitals, and read whatever separates its parts: « 1234567 a / b / m / 000 »,
`1234567aam000` and `1234567/A/B/M/000` are all stored as `1234567A/B/M/000`. One that cannot be read names its first part
that does not fit (`identifier_part`), the rule it breaks (`identifier_part_rule`), or says it is written back to front
(`identifier_reversed`, `000/M/B/A1234567`), each with the example; the letters are never guessed.

**What a letter outside its set does, per part (`on_mismatch`).** Each part of a single capital letter (`key`,
`vat_code`, `category`) may say in the preset what happens to a letter its pattern does not list, so a letter the
secondary sources disagree on (F as a VAT code) can be let in once a source or the accountant says so, without a code
change and without loosening the others:

| Value | What it does | Where it is used today |
|---|---|---|
| `refuse` (the default, written or not) | the number is refused, its part named (`identifier_part`), on a form, through the API and in a file, where the import sets the cell aside and marks the record « À vérifier » with what the file held | every part of `TN.yaml` |
| `mark` | the number is kept as stored, any capital letter accepted in that part; the customer or vendor is marked « À vérifier » with a line naming the number and the part to check, written only when the number changes (taking the mark off sticks while the same number is sent back); an import says it on the cell (`identifier_kept_to_check`); the company's own profile, which carries no mark, says it in its « À vérifier » line and in « À surveiller » (`identifiers`) until the number changes | no part |

The digit parts (`number`, `establishment`) always refuse: the preset refuses `mark` on any part whose pattern is not
one capital letter, as it refuses any other value. A rule between parts (`part_rules`, category E for an establishment
other than `000`) and a number written back to front stay refused whatever the letter parts say. A marked number still
reaches the TEJ declaration, whose schema checks the matricule's shape, not its letters (`TejMatricule`); a
category letter it does not know names no kind of person there, as N and E already do, and is never guessed. A customer file may bring a business customer without its matricule: the customer is created with a
note in the preview, and the matricule is still required on the invoice.

## 9. Customer tax regimes

| Code | Excludes | Mention | Status |
|---|---|---|---|
| `standard` | nothing | none | unvalidated |
| `exempt` | the `vat` family | `fiscal.mention.tn.exempt` | unvalidated |
| `suspended` | the `vat` family | `fiscal.mention.tn.suspended` (loi n° 2006-85) | unvalidated |
| `export` | the `vat` family | `fiscal.mention.tn.export` | unvalidated |

The regimes exclude VAT only. For an export the texts exclude FODEC (§ 3, loi 99-101 art. 36) and the stamp (§ 4,
art. 118-29°) as well: `excluded_families: [vat, levy, stamp]`, a preset change made once the accountant confirms
(C107). Whether FODEC applies to exempt or suspended sales was not established (art. 36 provides a suspension for
FODEC's own non-liable exporters, not for a VAT suspension).

## 9a. Company VAT regimes

| Rule | Preset | Source | Status |
|---|---|---|---|
| A person under the income tax's « forfaitaire » regime (art. 44 bis of the Code de l'IRPP et de l'IS) is outside VAT unless it opts to become liable for all its activity | company regime `forfaitaire` excludes the `vat` family | Code de la TVA art. 2-I-3 [17] | unvalidated |
| Whoever writes VAT on an invoice owes it from that alone, so a forfaitaire company's documents charge none | the regime removes VAT from every line; a line naming it is refused | Code de la TVA art. 2-I-2 [17] | unvalidated |
| The invoice duty of art. 18-II is laid on liable persons « autres que ceux soumis au régime forfaitaire »; nothing forbids a forfaitaire from issuing one | the company still issues its documents, under the same numbering | Code de la TVA art. 18-II [17] | unvalidated |
| VAT on goods sold by a person under the art. 44 bis tax gives its buyer no deduction | the mention `fiscal.mention.tn.forfaitaire` says so on each document | Code de la TVA art. 10-2 [17] | unvalidated |
| Only a liable person deducts the VAT it paid, so a forfaitaire company's purchase cost is the price with its tax | an import's cost given with its tax is kept as it is under `forfaitaire`, brought to the price before tax otherwise | Code de la TVA art. 9-I [17]: « les assujettis imputent » the VAT on their purchases (the cost that follows is inferred) | unvalidated |

Not established: whether FODEC (§ 3) and the stamp duty of § 4 fall on a forfaitaire's documents (the regime removes
VAT only, so both stay as the products and the document carry them), the mention's
wording (no text prescribes one), and which turnover keeps a retailer in the regime (art. 44 bis's thresholds, not read).

## 10. Rounding

No official rounding rule was found. The preset uses half-up to the millime and rounds each tax once per rate group
(`per_rate_group`), the order EN 16931 BR-CO-17 prescribes for a VAT category [14]. Since no Tunisian text decides
it, the preset allows both points (`rounding.vat_points`) and a company may choose `per_line` in its settings (« Arrondi
de la TVA », `document.vat_rounding_point`); the preset's point is where it starts. An invoice, a quote and a delivery
note keep the point they were issued, sent, validated or cancelled under, and a credit note rounds as its invoice did, so
a change moves only what is still a draft. FODEC follows the same point (§ 3). Unvalidated (accountant packet Q16).

## 11. Numbering and languages

- Invoices are numbered from an uninterrupted series (art. 18-II) [13]. The preset's defaults are one series per
  document type, written `FAC-{YYYY}-{MM}-{SEQ:5}`, `AV-…` and `BL-…` (ruled 2026-10-04), the sequence reset every year, so
  the month is printed but never restarts the count. A company changes the format in the app. Unvalidated.
- The preset's document language is French. Arabic is not in the POC.

## 12. Out of POC scope: El Fatoora e-invoicing

Electronic invoicing through Tunisie TradeNet (TTN) with an ANCE signature was mandatory for companies under the
Direction des grandes entreprises dealing with the State and public bodies, and for sales of medicines and
hydrocarbons. LF 2026 art. 53 extends it to all provision of services from 1 January 2026. Fines are 100 to 500 TND
per paper invoice, capped at 50,000 TND, and 250 to 10,000 TND for missing mentions [5]. The DGI's Note commune
n° 02/2026, in Arabic only, comments art. 53 and recalls art. 18-II's invoice contents, the suspended VAT amount
among them [38]. Unvalidated; e-invoicing
comes after the POC (docs/SPEC.md § 2). LF 2027 art. 69 postpones the sanctions, not the obligation, to 1 January
2028 (§ 13).

## 13. The finance law for 2027 (read 2026-12-26)

Loi n° 2026-22 du 10 décembre 2026 portant loi de finances pour 2027 was published in the JORT n° 118 of 11 December
2026, pp. 2950 and after [39], adopted by the two chambers in joint plenary on 4 December [40]. It applies from
**1 January 2027** unless an article says otherwise (art. 100). It was read from the Arabic edition's own text layer,
articles 1 to 100, against the lines this file and the preset hold; the French translation and the DGI's note commune
were not out. The bill of October 2026, read here on 2 December, had 70 articles: every number below is the law's.

| Subject | What the law says | What it changes here | Source | Status |
|---|---|---|---|---|
| VAT rates 19 / 13 / 7 % | Code TVA art. 7 is not amended. Tableau B, the 7 % list, gains occupational-medicine groups (art. 28) and every professional service of **lawyers, notaries (« عدول الإشهاد »), bailiffs (« عدول التنفيذ ») and judicial experts**, whoever the client is (art. 66). Tableau A, the exempt list, gains electronic payment terminals, tariff 847050 (n° 21 bis, art. 80) | nothing in the preset, which holds the three rates; a law office, a bailiff or a judicial expert invoices at `TVA7` instead of `TVA19` from 1 January 2027, a choice on its own tax page and products; a shop selling payment terminals sells them exempt | JORT [39] | unvalidated |
| Purchases under VAT suspension | more buyers hold a suspension: suppliers of the State and public bodies for contracts paid by a foreign grant or loan (art. 50, Code TVA art. 11-I quinquies, on a certificate of the tax office), ship repairers (art. 47, art. 13 nonies), pilot training (art. 49), the Union tunisienne de solidarité sociale (art. 32) and sports associations (art. 68) under art. 13 bis; art. 50 suspends FODEC on the same contracts' purchases (its n° 2) | nothing in the preset: the customer regime `suspended` prints the certificate's number and date (§ 7); it leaves FODEC on the line, which art. 50's buyers would not owe: the line's component is removed by hand | JORT [39]; loi 99-101 art. 36 is FODEC's [31] [32] | unvalidated |
| Stamp on invoices (art. 117-I n° 6 and n° 6 bis) | unchanged; art. 78 adds 20 TND per mobile-phone registration after the first (art. 117-**II** n° 14, an administrative document) and **repeals LF 2026 art. 20 n° 4**, the 0.100 TND « droit supplémentaire » on each phone top-up of 5 TND or more [23] | nothing in the preset (`TIMBRE` stays 1.000); a shop charging the top-up duty stops from 1 January 2027; the app models no top-up duty | JORT [39]; LF 2026 [23] | unvalidated |
| Withholding (IRPP-IS art. 52-I, 1 % from 1 000 TND) | unchanged; art. 24 adds art. 8 bis to décret-loi n° 2020-33: what an **auto-entrepreneur** collects for the activity declared in the national register is not withheld, for amounts paid from 1 January 2027 | nothing in the preset; paying such a supplier is the payment's rate « 0 » § 5a already allows; a supplier marked auto-entrepreneur would make it automatic (not built) | JORT [39] | unvalidated |
| Excises and FODEC | FODEC's rate unchanged; art. 25 raises the consumption duty on beer (0.03 TND a centilitre), wine (3 TND a litre) and spirits (150 %), art. 67 revises marble's and granite's | nothing: a consumption duty is not modelled; it reaches a shop inside its purchase price | JORT [39] | unvalidated |
| El Fatoora (§ 12) | art. 69: the sanctions' date in LF 2025 (loi n° 2024-48) art. 71, fifth paragraph, moves from 1 July 2025 to **1 January 2028**; the obligation is kept | nothing in the preset; a service provider stays obliged to issue through El Fatoora, only the fines wait | JORT [39] | unvalidated |
| Sales through delivery services | art. 77 (Code des droits et procédures fiscaux art. 16 bis): those delivering goods sold on the internet or on air, and the platforms joining them to sellers, report to the tax office within the first fifteen days of each half-year the sellers they served (matricule, amounts), or pay 5 % of what was not declared | nothing on an invoice; a shop selling through a delivery service has its sales reported by it | JORT [39] | unvalidated |
| Public tenders in foreign currency | art. 96 lets a Tunisian bidder price its offer and invoice in foreign currency, paid in dinars | nothing: whether such an invoice's tax amounts are in dinars is a question for the accountant | JORT [39] | unvalidated |
| Invoice mentions, cash limits, numbering, régime forfaitaire | no article | nothing | JORT [39], searched for « فوترة », « فاتورة », « نقدا », « النظام التقديري » | unvalidated |

**What a change of these values would reach.** A company's tax components are copied from the preset when the
company is created, so a value changed in `api/config/fiscal/TN.yaml` reaches only companies created afterwards; an
existing company changes its own components on its tax page or through the tax-components import (matched by code,
dry run first). The law changes no value the preset holds, so the preset stays as it is.

## Known gaps

- Art. 19 bis VAT withholding by public buyers (§ 6), deferred.
- LF 2026 stamp brackets for large retail (§ 4), not modelled.
- The finance law for 2027 (§ 13): the DGI's note commune on it (usually January-February) and the French translation, read once out.
- The till-receipt duty's amount in art. 117-I n° 10 (§ 4), not re-read in the 2025 code.
- Tax-inclusive entry with FODEC and VAT on one line, refused by the calculator (ruling of 2026-09-13).
- Withholding exclusions and reduced rates (§ 5), not modelled.
- On supplier payments (§ 5a): the withholding by nature (fees, rents), not modelled; whether FODEC belongs in a TEJ operation's `MontantHT` and the stamp outside every operation and the withholding base, not found in a text.
- The monthly declaration itself and its forms (§ 2a), not produced; the declaration of a régime forfaitaire, not researched.
- Matricule check letter (§ 8), not verified.
- C107's eight places where the product disagrees with the texts (§ 3, § 4, § 4a, § 5, § 7, § 9): sourced, each kept
  at today's behaviour until the accountant confirms; the suspended VAT amount not printed yet.
- The forfaitaire's mention wording (§ 9a), unsourced; the stamp on a forfaitaire's invoice and the regime's thresholds (§ 9a), not read.
- Credit notes (§ 4a): who bears a credit note's own stamp, whether a refused or fully credited invoice's stamp is ever given back (art. 118-13°, art. 74), and whether art. 6-I's « droits et taxes » takes the stamp into the VAT base (§ 4).
- Stock written off (S6.12): Code de la TVA art. 9 § IV.1 asks the VAT deducted on goods that disappear without
  justification to be regularised as § III says (read in a private consolidation to 22-12-2022,
  jurisitetunisie.com/tunisie/codes/tva/tva1040.htm, not the JORT); what counts as justified (theft reported, a
  breakage witnessed, a destruction recorded) and the proof asked were not found. The product records a loss and
  regularises nothing; the accountant says which losses owe it before anything is built. France: not sourced.
- Advances (§ 2b): VAT shown on a goods advance, the stamp on a deposit invoice and FODEC on an advance, not found in a text; an untaxed goods advance (art. 5-2) is not offered.

## Sources

1. Code de la TVA, art. 7 (rates), jurisitetunisie mirror: https://www.jurisitetunisie.com/tunisie/codes/tva/tva1035.htm
2. Code de la TVA, art. 6 (base): https://www.jurisitetunisie.com/tunisie/codes/tva/tva1030.htm
3. Note commune DGELF n° 02/2023 (stamp duty of 1 dinar on invoices), read from the jurisitetunisie PDF.
4. LF 2021 withholding changes: https://www.ilboursa.com/marches/les-taux-de-la-retenue-a-la-source-applicables-en-2021_25887 ; https://cktaudit.com/les-taux-des-retenues-a-la-source/ ; https://swiver.io/blog/retenues-a-la-source/ ; http://kapitalis.com/tunisie/2020/12/28/document-les-principales-dispositions-de-la-loi-de-finances-2021/
5. InFirst Auditors, commentary on LF 2026 (art. 20 stamp brackets p. 20, art. 53 El Fatoora pp. 30–31).
6. FODEC overview: https://finco.tn/blog/fodec-tunisie-guide-complet ; https://swiver.io/blog/fodec/
7. Note commune n° 13 (FODEC product list): https://jibaya.tn/docs/note-commune-numero-13-fixation-de-la-liste-des-produits-soumis-a-la-taxe-professionnelle-au-taux-de-1-au-profit-du-fonds-de-developpement-de-la-competitivite-dans-les-secteurs-indust/
8. Digest de la fiscalité tunisienne: http://www.profiscal.com/Impot_en_Tunisie/Digest5.htm
9. Ministère des Finances, overview (stale rates): https://www.finances.gov.tn/fr/apercu-general-sur-la-fiscalite
10. Recueil des textes relatifs aux droits et taxes non incorporés dans les codes fiscaux (2017): https://www.finances.gov.tn/sites/default/files/RECUEIL%20DES%20TEXTES%20RELATIFS%20AUX%20DROITS%20ET%20TAXES%20NON%20INCORPORES%20DANS%20LES%20CODES%20FISCAUX%202017.pdf
11. Code de l'IRPP et de l'IS, art. 52, 9anoun mirror: https://9anoun.tn/fr/kb/codes/code-impot-sur-revenu-personnes-physiques-impot-sur-les-societes/code-impot-sur-revenu-personnes-physiques-impot-sur-les-societes-article-52
12. VAT withholding (art. 19 bis): https://www.finances.gov.tn/fr/node/905 ; https://www.jurisitetunisie.com/tunisie/codes/tva/tva1060.htm
13. Code de la TVA, art. 18 (invoices), jurisitetunisie mirror of the code.
14. EN 16931-1:2017, business rule BR-CO-17 (VAT category tax amount).
15. Note commune n° 6/2025 (LF 2025 art. 68, 3 % withheld by delivery services from sellers without a tax card, not modelled): https://jibaya.tn/wp-content/uploads/2025/03/Note-Commune-N%C2%B006.pdf
16. Hesabi, « Taux de retenue à la source en Tunisie 2026 » (secondary): https://hesabi.tn/actualites/taux-retenue-source-tunisie-2026
17. Code de la TVA, art. 5 (fait générateur) and art. 6-I (base), read from the 2024 consolidated code: https://alliance-tunisie.com/wp-content/uploads/2024/06/CODE-DE-LA-TVA-2024.pdf ; and from the ministry's edition « mis à jour au 1er janvier 2023 » (art. 5 and 18-II): https://jibaya.tn/wp-content/uploads/2024/02/Code-de-la-taxe-sur-la-valeur-ajoutee-2023_compressed.pdf
18. Ministère des Finances, FAQ « Quel est le fait générateur de la TVA en cas de vente de marchandises (cas des commandes successives) ? »: https://www.finances.gov.tn/fr/node/895
19. Code de l'IRPP et de l'IS, art. 62, 9anoun mirror: https://9anoun.tn/fr/kb/codes/code-impot-sur-revenu-personnes-physiques-impot-sur-les-societes/code-impot-sur-revenu-personnes-physiques-impot-sur-les-societes-article-62 (read through docs/research/tax-data-tunisia.md § 3).
20. Note commune n° 6/2004 (Texte DGI 2004/07, Bulletin officiel des douanes et des impôts n° 2004/01/05), commenting arts. 76 and 77 of LF 2003-80, read from an audit firm's copy: https://www.exacomaudit.com/docs/notes-communes-tunisie/2004/Note-Commune-N-06-2004.pdf
21. Code des droits d'enregistrement et de timbre, DGELF edition of 2025 (arts. 74, 117-I 6°, 118-13°, 119-I 7°, 129): https://jibaya.tn/wp-content/uploads/2025/04/Code-des-Droits-dEnregistrement-et-de-Timbre-2025.pdf
22. Cahier des charges des certificats de retenue à la source TEJ, September 2026, § 7.3.2.4: https://jibaya.tn/wp-content/uploads/2026/09/cahier%20des%20chargesRS_TEJ_09_26.pdf (read through docs/research/tax-data-tunisia.md § 2.2).
23. Loi n° 2025-17 du 12 décembre 2025 portant loi de finances pour 2026, JORT n° 148 (arts. 20, 53), reprinted by the CCI du Centre: https://www.ccicentre.org.tn/flashinfo2026/loi%20de%20finances%202026.pdf
24. مشروع قانون المالية لسنة 2027, the bill as filed (Arabic, 52 pp., PDF created 14 October 2026), hosted by L'Économiste Maghrébin: https://www.leconomistemaghrebin.com/wp-content/uploads/2026/10/مشروع-قانون-المالية-لسنة-2027-1.pdf ; the Parliament's record (65 pp., download behind a login, not read): https://www.diwan.tn/fr/document/card/d1e07a62-2f19-4402-bfd7-ebaca0bb1e7e
25. TAP via Babnet, 26 November 2026, the four government articles struck and the e-invoicing sanctions postponed: https://www.babnet.net/cadredetail-340556.asp ; 27 November 2026, the joint plenary from 30 November: https://www.babnet.net/cadredetail-340628.asp
26. Business News, 16 October 2026, the bill sent to the finance committee: https://businessnews.com.tn/2026/10/16/le-parlement-fait-sa-rentree-le-27-octobre-le-plf-2027-transmis-a-la-commission-des-finances/1423478/
27. L'Économiste Maghrébin, 26 November 2026, adoption in committee: https://www.leconomistemaghrebin.com/2026/11/26/loi-de-finances-2027-adoption-en-commissions-du-plf/ ; Tustex (United Advisers), 27 November 2026: https://www.tustex.com/economie-actualites-economiques/projet-de-loi-de-finances-2027-nouvelles-mesures-adoptees-en-commission-par-united-advisers ; La Presse via AllAfrica, 25 November 2026: https://fr.allafrica.com/stories/202611250655.html
28. TAP via AllAfrica, 2 December 2026, arts. 22 and 23 adopted in plenary: https://fr.allafrica.com/stories/202612020317.html
29. CHA Expertise et Conseil, 19 October 2026, on the bill as filed: https://chaexpert.com/tunisie-projet-de-loi-de-finances-2027/
30. Business News, 26 November 2026, the obligation kept, its sanctions postponed: https://businessnews.com.tn/2026/11/26/plf-2027-amnistie-douaniere-avantages-fiscaux-et-soutien-aux-entreprises-les-principales-mesures-adoptees-en-commission/1430840/ ; African Manager, 29 November 2026: https://africanmanager.com/plf-2027-le-budget-des-reports-en-serie/
31. Recueil des textes relatifs aux droits et taxes non incorporés dans les codes fiscaux, « Mis à jour au 1er Janvier 2026 », pp. 167-168 (loi 99-101 arts. 36 to 38): https://jibaya.tn/wp-content/uploads/2026/06/RECUEIL-DES-TEXTES-RELATIFS-AUX-DROITS-ET-TAXES-NON-INCORPORES-DANS-LES-CODES-FISCAUX-2026.pdf
32. Loi n° 99-101 du 31 décembre 1999 (LF 2000), JORT n° 105, pp. 2744-2745, read through a decoded text layer checked against [31]: https://jibaya.tn/wp-content/uploads/2024/01/Loi-de-finances-2000.pdf
33. Code de l'IRPP et de l'IS, French, the ministry's file of 16 July 2025 (art. 52-I g)): https://jibaya.tn/wp-content/uploads/2025/07/code-IS-et-IRPP-francais-1.pdf
34. Note commune n° 4/2014, § 2.1 (LF 2013-54 art. 51): https://jibaya.tn/wp-content/uploads/2024/02/Note-commune-n-04-2.pdf
35. Note commune n° 19/2004 (Texte DGI 2004/23), example 2: https://jibaya.tn/wp-content/uploads/2024/02/Note-commune-n-19-11.pdf
36. Note commune n° 5/2004, annex « Modèle de l'autorisation de paiement du droit de timbre sur déclaration »: https://jibaya.tn/wp-content/uploads/2024/02/Note-commune-n-05-9.pdf ; Note commune n° 6/2004 on the ministry's site: https://jibaya.tn/wp-content/uploads/2024/02/Note-commune-n-06-9.pdf
37. Code de la TVA, Arabic, « محيّنة في غرة جانفي 2026 » (arts. 11 and 18): https://jibaya.tn/wp-content/uploads/2026/05/Code-TVA-2026.pdf
38. Note commune n° 02/2026 (Arabic; LF 2026 art. 53): https://jibaya.tn/wp-content/uploads/2026/01/مذكرة-عامة-عدد-2-لسنة-2026.pdf
39. القانون عدد 22 لسنة 2026 المؤرخ في 10 ديسمبر 2026 المتعلق بقانون المالية لسنة 2027, JORT n° 118 du 11 décembre 2026 (Arabic, 160 pp., sha256 `df50f37f78b3e9a48a18fbfa84e1594c964f8a3b4dfca83372d7d4f372f04080`), hosted by La Presse: https://www.lapresse.tn/wp-content/uploads/2026/12/Journal-Arabe-1182026.pdf ; it replaces the bill [24] and the press on it [25] to [30], kept for the record.
40. Business News, 11 December 2026, the law promulgated and published: https://businessnews.com.tn/2026/12/11/loi-de-finances-2027-le-texte-promulgue-et-publie-au-jort/1433476/ ; Webmanagercenter, same day: https://www.webmanagercenter.com/2026/12/11/579168/tunisie-la-loi-de-finances-2027-publiee-au-journal-officiel/
