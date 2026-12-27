# Configuring twes-in

Everything that can be set, from the outside in: what sits outside this repository, what an installation's file holds,
what `twes` changes, what the platform's operator, a company, one of its places, a role or a person chooses on a screen,
and last the parameters built into a release. A value is looked for in one place only, named by its heading here.

| Where | Who changes it | Where it is written | It counts from |
|---|---|---|---|
| [1. Outside](#1-outside-the-installation) | whoever holds the account | a router, a DNS zone, a mail provider, Tailscale, a bucket | at once |
| [2. The installation's values](#2-the-installations-values) | whoever runs the machine | one file, `~/.twes-in/install.env` in a shop | the next `twes start` or `deploy.sh` |
| [3. The `twes` commands](#3-the-twes-commands) | whoever runs a shop's computer | that file and `state/` beside it | at once |
| [4. Settings](#4-settings-on-the-screens) | operators, owners, admins, each person | the database, on the screens | at once, in every open tab |
| [5. What a country brings](#5-what-a-country-brings) | a release | `api/config/fiscal/<CC>.yaml` | when a company is created |
| [6. Parameters](#6-parameters-of-a-release) | whoever builds the image | `api/config/services.yaml` | the image's next build |

What the law fixes is none of these: it is code, and no switch changes it (docs/SPEC.md § 3). The development stack's own
ports and addresses are in docs/START.md § 2 and § 8, versions in docs/UPDATE.md.

## 1. Outside the installation

None of this is in the repository, and no backup of the installation holds it.

| What | Needed for | Where to read about it |
|---|---|---|
| A mail account, or a relay | invitations, documents and alerts leaving | docs/START.md § 16 |
| The router's address reservation for the computer | the phones' address staying the same | docs/START.md § 16 |
| A Tailscale account and its access rules | the shop reached by its own devices from anywhere | docs/START.md § 16 |
| A name with dynamic DNS and one forwarded port | the shop opened on the internet | docs/START.md § 16 |
| A bucket and its keys, or the shop's Google account | the off-site copy of the backups | docs/START.md §§ 13 and 16 |
| The sealed keys (`twes escrow`) and the yearly archive | recovering a lost computer; the ten years of documents | docs/RUNBOOK.md |
| A monitor on a machine of its own | being told when the installation stops answering | docs/START.md § 15 |

## 2. The installation's values

`scripts/deploy/new-instance.sh` writes the file with every secret made for it; the facts are filled in by hand, and
`twes` writes the ones its commands change. A shop's is `~/.twes-in/install.env`, read by `scripts/onprem/twes`; a server's
is wherever it was asked for, handed to `scripts/deploy/deploy.sh`. A value the file lacks after an update is filled from
`infra/onprem/values.defaults`.

| Value | Shop | Server | What it is |
|---|---|---|---|
| `TWES_INSTALL` | `onprem` | none | what this installation is; it chooses the compose files |
| `DEPLOY_ENV` | none | `staging` for staging | the deployment's name, carried by error reports and the footer |
| `TWES_HOST` | none | needed | the name the server answers on; passkeys are bound to it, so it never changes |
| `EDGE_TLS` | none | needed | the address Let's Encrypt writes to before a certificate expires |
| `MAILER_DSN`, `MAILER_SENDER` | needed for mail | needed | the mail relay, and the address mails come from |
| `ALERT_EMAIL` | needed for alerts | none | who is mailed when an update, a backup or the application fails |
| `ALERT_SIGN_IN_FAILURES`, `ALERT_LOCKOUTS`, `ALERT_REFUSED`, `ALERT_SERVER_ERRORS` | 20, 2, 100, 10 | none | how many of each in an hour are told |
| `SHOP_TIME_ZONE` | the computer's | none | the zone of the update window and of the hours told |
| `UPDATE_POLICY`, `UPDATE_WINDOW` | `notify`, none | none | what a new release does (`twes policy`) |
| `LAN_HOST` | read at each start | none | the computer's address in the shop, when the router reserves one |
| `TAILNET_HOST`, `TAILNET_DOOR_PORT` | empty while off | none | the computer's Tailscale name (`twes tailscale`), and the port its proxy asks |
| `PUBLIC_HOST`, `PUBLIC_HTTPS_PORT`, `PUBLIC_HTTP_PORT`, `PUBLIC_DOOR_PORT` | empty while off | none | the name on the internet (`twes public`), and its ports |
| `BACKUP_DIRECTORY` | a volume when empty | none | the folder, on another disk, the backups go to |
| `BACKUP_FOLDER_ID` | written by `twes` | none | the name it gave that folder, so another drive in its place is never taken for it |
| `BACKUP_OFFSITE`, `BACKUP_OFFSITE_KIND` | `off`, `s3` | none | the off-site copy (`twes offsite`), and where it goes: `s3`, a bucket, or `drive`, the shop's Google Drive |
| `BACKUP_S3_ENDPOINT`, `BACKUP_S3_BUCKET`, `BACKUP_S3_REGION`, `BACKUP_S3_KEY`, `BACKUP_S3_SECRET` | for the off-site copy | needed | the bucket |
| `BACKUP_DRIVE_CLIENT_ID`, `BACKUP_DRIVE_CLIENT_SECRET`, `BACKUP_DRIVE_TOKEN`, `BACKUP_DRIVE_FOLDER` | written by `twes offsite drive` | none | the shop's Google Drive: the developer's Google client, the access the shop gave it, the folder it writes in |
| `BACKUP_S3_PORT`, `BACKUP_S3_URI_STYLE`, `BACKUP_S3_PREFIX` | 443, `host`, none | the same | where the bucket's service differs from AWS's; the folder inside it |
| `BACKUP_OFFSITE_EVERY` | 3000 seconds | none | how often the off-site copy is made |
| `BACKUP_STEP_LIMIT`, `BACKUP_OFFSITE_LIMIT` | 14400, 43200 seconds | the same | how long a backup step, and the off-site copy, may take before being stopped and told |
| `BACKUP_READ_PARTS`, `BACKUP_OFFSITE_READ_PARTS`, `BACKUP_YEARLY_READ_PARTS` | the whole at once, 28, 84 | 4 in a bucket, none, 84 | in how many parts a backup's files are read back, one each time: more parts, less downloaded |
| `BACKUP_ARCHIVE_WAITING_LIMIT` | 1024 MB | the same | the changes waiting for an archive out of reach past which it is told |
| `RESTORE_CHECK_SERVE_FOR` | 2400 seconds | none | how long the monthly restored copy is served for its last checks |
| `FILES_STORAGE` | none | `s3` for a bucket | where uploaded files live |
| `MONITOR_URL`, `SENTRY_DSN` | optional | optional | the status page's address, and where errors are reported |
| `APP_MFA_KEY`, `APP_SECRET` | made for it | made for it | the key the authenticators are sealed under; the key links and tokens are signed with |
| `REALTIME_TOKEN_KEY`, `REALTIME_API_KEY` | made for it | made for it | the realtime server's |
| `POSTGRES_PASSWORD`, `POSTGRES_APP_PASSWORD` | made for it | made for it | the database owner's, and the application's own |
| `BACKUP_DATABASE_PASSPHRASE`, `BACKUP_FILES_PASSPHRASE` | made for it | made for it | what the backups are encrypted with: kept elsewhere too |
| `MONITOR_TOKEN`, `MONITOR_HEARTBEAT_TOKEN` | made for it | made for it | what the monitor reads health with, and what the backups' heartbeats carry |

`TWES_SECRETS_DIGEST` and `TWES_MOUNTS_DIGEST` are computed at each start and never written in the file: a change of a
secret or of a mounted file recreates the containers holding it. The monitor's own values (`ERRORS_HOST`, `STATUS_HOST`,
`ALERT_TO`, `ALERT_FROM`, `ALERT_SMTP_HOST`, `ALERT_SMTP_PORT`, `ALERT_SMTP_STARTTLS`, `ALERT_SMTP_USERNAME`,
`TELEGRAM_CHAT_ID`, `PUBLIC_CERTIFICATE`) are in a file of its own, on its own machine, explained in docs/START.md § 15.

## 3. The `twes` commands

Run on the shop's computer; docs/START.md § 16 describes each.

| Command | What it sets or does |
|---|---|
| `twes install`, `twes start`, `twes schedule` | sets the shop up, starts it, and starts it again with the computer |
| `twes update`, `twes policy`, `twes hold`, `twes pin-key` | takes a release now, chooses what a new one does, keeps the shop where it is, names the key releases are signed with |
| `twes offsite`, `twes yearly`, `twes escrow` | the off-site copy, the year's archive, and the sealed keys |
| `twes tailscale`, `twes public` | who reaches the shop from outside |
| `twes status`, `twes doctor`, `twes restore-commands` | says how things stand; none changes anything |
| `twes rehearse` | tries a release on a copy of the shop's own data, beside the shop, which goes on |
| `twes export`, `twes verify-export`, `twes import`, `twes recover` | moves the shop to another computer, or brings back a lost one's |
| `twes reset` | takes the installation back to a new one: everything, or issued documents too with `--with-issued-documents` |
| `twes tick` | what the schedule runs every quarter hour; nobody types it |

## 4. Settings on the screens

A setting has one default in the code and may be set at several levels, each more precise one winning over the one before:
a company's choice over the platform's, a place's or a role's over the company's, a customer's over its group's, one
document's over its customer's. An operator sets the platform's under « Gérer la plateforme », an owner or admin the
company's under « Paramètres », a person their own under their name. A screen says where the value it shows comes from.

Below, one table for each family, its levels from the most general to the most precise. « Set for » names the ones a value
may be written at. A row whose label is « — » would have no name on any screen.

<!-- generated: settings -->

#### `parties`: platform → company → customer group → customer → document

| Setting | Key | Value | Default | Set for |
|---|---|---|---|---|
| How long the activity journal is kept (months, 12 to 36) | `activity.retention_months` | whole number 12 to 36 | `12` | company |
| Encoding of imported CSV files | `import.csv_encoding` | one of `auto`, `utf-8`, `windows-1252`, `windows-1256`, `utf-16` | `auto` | company |
| Reuse the last import’s headings | `import.reuse_last_pairing` | yes or no | yes | company |
| Same file imported twice | `import.repeat_file` | one of `warn`, `refuse` | `warn` | company |
| Undo an import whose stock was used | `import.undo_stock_conflict` | one of `keep`, `refuse` | `keep` | company |
| Decimal mark of CSV files | `import.decimal_mark` | one of `auto`, `point`, `comma` | `auto` | company |
| Date order of CSV files | `import.day_order` | one of `day_first`, `month_first`, `year_first` | `day_first` | company |
| Show prices on delivery notes | `delivery_note.show_prices` | yes or no | yes | company, customer group, customer, document |
| Print the receipt block (date and time, name, signature and stamp, reservations) | `delivery_note.reception_block` | yes or no | yes | company, customer group, customer, document |
| Name who received the goods | `delivery_note.receiver` | one of `off`, `optional`, `required` | `optional` | company, customer group, customer |
| Expenses: days of grace before “Late” | `expense.late_grace_days` | whole number 0 to 90 | `0` | company |
| Late flag (days) | `watch.late_after_days` | whole number 1 to 365 | `30` | company |
| Name who received, on invoices | `invoice.receiver` | one of `off`, `optional`, `required` | `optional` | company, customer group, customer |
| Late fees | `late_fees.enabled` | yes or no | no | company, customer group, customer |
| Fee per reminder stage | `late_fees.tiers` | text | nothing | company |
| Late fee taxes | `late_fees.line_taxes` | kept by its screen | nothing | company |
| Reminders of late invoices | `reminders.enabled` | yes or no | yes | company, customer group, customer |
| Reminder stages (days late) | `reminders.stages` | text | `7, 15, 30` | company |
| Reminder hour | `reminders.hour` | whole number 0 to 23 | `9` | company |
| Name who received purchases | `purchase_receipt.receiver` | one of `off`, `optional`, `required` | `optional` | company |
| Tolerance above the order (%) | `purchase_receipt.over_receipt_tolerance_percent` | whole number 0 to 100 | `0` | company |
| Orders: days of grace before “Late” | `purchase_order.late_grace_days` | whole number 0 to 90 | `0` | company |
| How long a quote binds (days) | `quote.validity_days` | whole number 1 to 365 | `30` | company, customer group, customer |
| Print the “Agreed” block (date, name, signature) on quotes | `quote.signature_block` | yes or no | yes | company, customer group, customer |
| Name who accepted or refused a quote | `quote.receiver` | one of `off`, `optional`, `required` | `optional` | company, customer group, customer |
| Watch: quotes flagged this many days before their validity ends | `watch.quotes_ending_days` | whole number 1 to 90 | `3` | company |
| Payment terms (days) | `document.payment_terms_days` | whole number 0 to 365 | `30` | company, customer group, customer, document |
| Document language | `document.language` | one of `fr`, `en`, `ar` | `fr` | company, customer group, customer, document |
| Notes printed on documents | `document.printed_notes` | text, 2000 characters at most | nothing | company, customer group, customer, document |
| Print how to pay on invoices and quotes (IBAN, BIC, number to quote) | `document.how_to_pay` | yes or no | yes | company, customer group, customer, document |
| Write the total out in words on documents | `document.amount_in_words` | yes or no | yes | company, customer group, customer, document |
| Late payment penalty rate | `document.late_payment_rate` | text, 200 characters at most | nothing | company, customer group, customer |
| VAT exemption provision | `document.exemption_reference` | text, 200 characters at most | nothing | company, customer group, customer |
| Document layout | `document.layout` | one of `classic`, `modern`, `compact` | `classic` | company |
| Document accent colour | `document.accent` | colour, `#rrggbb` | `#1f2328` | company |
| Watermark strength | `document.watermark_intensity` | one of `discreet`, `normal`, `marked` | `normal` | company |
| Watermark copies | `document.watermark_copies` | one of `1`, `3`, `6`, `12` | `1` | company |
| Watermark layout | `document.watermark_spread` | one of `grouped`, `spread` | `grouped` | company |
| Watermark angle | `document.watermark_turn` | one of `0`, `30`, `45` | `30` | company |
| Logo width (mm) | `document.logo_width` | whole number 10 to 105 | `48` | company |
| Logo height (mm) | `document.logo_height` | whole number 5 to 70 | `17` | company |
| The logo keeps its proportions | `document.logo_keep_proportions` | yes or no | yes | company |
| Stamp what became of the invoice on its up-to-date copy (“Paid”, “Settled”, “Partly paid”) | `document.paid_stamp` | yes or no | no | company |
| Print under the totals what the discounts save (“You save …”) | `document.savings_line` | yes or no | no | company, customer group, customer, document |
| Print copies with the unit and tax names of the day they were issued (otherwise, today’s) | `document.names_as_issued` | yes or no | yes | company |
| Print copies in the layout of the day they were issued (otherwise, today’s) | `document.look_as_issued` | yes or no | yes | company |
| Customer credit limit | `credit.limit` | amount from 0 | `0` | company, customer group, customer |
| Aged balance: end of the 1st bracket (days) | `aged_balance.first_days` | whole number 1 to 730 | `30` | company |
| Aged balance: end of the 2nd bracket (days) | `aged_balance.second_days` | whole number 1 to 730 | `60` | company |
| Aged balance: end of the 3rd bracket (days) | `aged_balance.third_days` | whole number 1 to 730 | `90` | company |
| Home: end of the 1st late bracket (days) | `aged_balance.home_first_days` | whole number 1 to 730 | `15` | company |
| Home: end of the 2nd late bracket (days) | `aged_balance.home_second_days` | whole number 1 to 730 | `30` | company |
| Home: end of the 3rd late bracket (days) | `aged_balance.home_third_days` | whole number 1 to 730 | `45` | company |
| Watch: cheques and traites flagged this many days before they fall due | `watch.instruments_days` | whole number 1 to 90 | `7` | company |
| Customer or vendor deactivated since the draft | `document.inactive_party_at_issue` | one of `allowed`, `refused` | `allowed` | company |
| Merging customers that each have a primary contact | `customer.merge_main_contact` | one of `kept_main_wins`, `refuse_while_both_have_one` | `kept_main_wins` | company |
| Credit notes start with goods back in stock | `credit_note.returned_by_default` | yes or no | no | company |
| Cost a credit note takes back | `credit_note.cost` | one of `at_issue`, `as_credited` | `at_issue` | company |
| Invoice stamp on a credit note | `credit_note.stamp` | one of `given_back_once`, `kept` | `given_back_once` | company |
| Two price lists of the same kind | `price_list.same_kind_tie` | one of `lowest`, `highest` | `lowest` | company |
| Invoicing notes of several customers at once | `delivery_note.mixed_customers_invoicing` | one of `first_customer`, `invoice_each` | `first_customer` | company |
| Purchase orders for those who cannot see costs | `purchase_order.print_for_non_cost_readers` | one of `refused`, `without_prices` | `refused` | company |
| Merged vendor, as screens name it | `vendors.merged_names_on_screens` | one of `kept`, `recorded` | `kept` | company |
| Admins give the admin role | `members.admin_grants_admin` | yes or no | yes | company |
| Days an invitation is valid | `members.invitation_valid_days` | whole number 1 to 30 | `7` | company |
| Offer to abandon a draft | `document.drafts_offer_cancel` | one of `always`, `when_delete_refused` | `always` | company |
| Deleting a category other records are filed under | `records.configuration_links` | one of `block_delete`, `clear` | `block_delete` | company |
| Time to undo a delete (hours) | `records.undoable_for` | whole number 1 to 24 | `24` | company |
| Report file headings | `reports.export_headers` | one of `keys`, `words` | `keys` | company |
| Accounts in the accounting files | `accounting_export.account_codes` | one of `off`, `columns` | `off` | company |
| Times in the files | `export.moments` | one of `local`, `iso8601` | `local` | company |
| VAT rounding | `document.vat_rounding_point` | one of `per_rate_group`, `per_line` | `per_rate_group` | company |
| Prices typed | `document.tax_basis` | one of `exclusive`, `inclusive` | `exclusive` | company |
| Discount as an amount | `document.line_discount_amount_entry` | one of `per_line`, `per_unit` | `per_line` | company |
| Who hears a member joined | `notifications.reach.invitation.accepted` | one of `owners`, `owners_and_admins`, `everyone` | `everyone` | company |
| Who hears the company closed | `notifications.reach.company.closed_down` | one of `owners`, `owners_and_admins`, `everyone` | `everyone` | company |
| Who hears it reopened | `notifications.reach.company.reopened` | one of `owners`, `owners_and_admins`, `everyone` | `everyone` | company |
| Who hears its removal is near | `notifications.reach.company.removal_near` | one of `owners`, `owners_and_admins`, `everyone` | `owners` | company |
| Who hears support was let in | `notifications.reach.support_access.granted` | one of `owners`, `owners_and_admins`, `everyone` | `owners` | company |
| Who hears support access ended | `notifications.reach.support_access.ended` | one of `owners`, `owners_and_admins`, `everyone` | `owners` | company |
| Who hears the subscription changed | `notifications.reach.subscription.set` | one of `owners`, `owners_and_admins`, `everyone` | `owners` | company |
| Who hears the subscription stopped | `notifications.reach.subscription.stopped` | one of `owners`, `owners_and_admins`, `everyone` | `owners` | company |
| Who hears the subscription ends soon | `notifications.reach.subscription.lapsing` | one of `owners`, `owners_and_admins`, `everyone` | `owners` | company |
| Who hears a payment’s answer | `notifications.reach.subscription.payment_decided` | one of `owners`, `owners_and_admins`, `everyone` | `owners` | company |
| Who hears a new version is out | `notifications.reach.installation.update_available` | one of `owners`, `owners_and_admins`, `everyone` | `owners` | company |
| Who hears the address moved | `notifications.reach.installation.address_moved` | one of `owners`, `owners_and_admins`, `everyone` | `owners` | company |
| Who hears a security update | `notifications.reach.installation.security_updated` | one of `owners`, `owners_and_admins`, `everyone` | `owners` | company |

#### `articles`: platform → company → establishment → role → product category → product → document line

| Setting | Key | Value | Default | Set for |
|---|---|---|---|---|
| Say on the customer screen whether a product is in stock or not | `customer_screen.show_stock` | yes or no | no | company, establishment |
| What a stock receipt does to a product's cost | `stock.cost_on_receive` | one of `suggest`, `average`, `last`, `manual` | `suggest` | company |
| Cost of an imported addition with none | `import.stock_cost_fallback` | one of `product`, `average` | `product` | company |
| Line in another unit | `stock.line_in_other_unit` | one of `say`, `refuse` | `say` | company |
| Named lot unavailable | `stock.named_lot_unavailable` | one of `say`, `refuse` | `say` | company |
| Sale without recorded stock | `stock.sale_without_stock` | one of `allow`, `confirm`, `refuse` | `allow` | company, establishment, role |
| Stock exit order | `stock.exit_order` | one of `homes_first`, `default_first` | `homes_first` | company |
| Shortage counted on | `stock.shortage_place` | one of `main`, `default` | `main` | company |
| Quarantine in stock on hand | `stock.quarantine_on_hand` | one of `left_out`, `counted` | `left_out` | company |
| Shared location code | `scan.shared_location_code` | one of `in_hand`, `label` | `in_hand` | company |
| Watch: a lot is flagged this many days before its expiry date | `watch.lot_expiry_days` | whole number 1 to 365 | `30` | company |
| Watch: restocking lead time (days) under which stock running out is flagged | `watch.lead_days` | whole number 1 to 90 | `7` | company |
| Watch: pace of goods out read over this many days | `watch.pace_days` | whole number 7 to 365 | `30` | company |
| Watch: a default reorder point for products that have none | `stock.default_reorder_point_applies` | yes or no | no | company |
| Default reorder point | `stock.default_reorder_point` | number 0 to 99999999999.999 | `0` | company |
| Unsold flag (days) | `watch.unsold_after_days` | whole number 7 to 730 | `90` | company |
| Import products with no price switched off | `import.products_unpriced_inactive` | yes or no | no | company |
| Imported price under the cost | `import.products_below_cost` | one of `note`, `refuse` | `note` | company |
| Imported price with more than four decimals | `import.products_excess_decimals` | one of `refuse`, `round` | `refuse` | company |
| Import of products’ vendors | `import.product_vendors_mode` | one of `add`, `replace` | `add` | company |
| Price after a new cost | `article.price_on_cost_change` | one of `offer`, `keep`, `follow` | `offer` | company, product category |
| After undoing a price that followed its cost | `article.after_price_restore` | one of `close`, `reopen` | `close` | company |
| What a price following its cost keeps | `article.price_follow_keeps` | one of `rate`, `amount` | `rate` | company |
| Format of generated references | `article.reference_format` | text, 20 characters at most | `ART-{SEQ:5}` | company, product category |
| Take the reference when the form opens | `article.reference_reserved_on_open` | yes or no | no | company |
| Default unit | `article.default_unit` | text | `C62` | company, product category, product |
| Track stock | `article.stock_tracking` | yes or no | no | company, product category, product |
| Traceability of a new product | `article.traceability` | one of `none`, `lot`, `serial` | `none` | company, product category |
| Also show the price without tax to what faces a customer | `article.show_price_excl_tax` | yes or no | no | company |
| Reasons not flagged | `article.check_left_out` | any of `price_missing`, `vendor_missing`, `vat_missing`, `cost_missing`, `barcode_missing`, `category_missing` | nothing | company |
| Photos without their metadata | `article.photo_strip_metadata` | yes or no | no | company |

#### `presentation`: platform → company → role → user

| Setting | Key | Value | Default | Set for |
|---|---|---|---|---|
| Enter with a passkey | `identity.passkey_entry` | yes or no | yes | company, role |
| Accent colour | `presentation.accent` | colour, `#rrggbb` | `#1f6feb` | company, role, user |
| Colour scheme | `presentation.scheme` | one of `auto`, `light`, `dark` | `auto` | company, role, user |
| Colour style | `presentation.theme-preset` | one of `calme`, `vif` | `vif` | user |
| Density | `presentation.density` | one of `comfortable`, `compact` | `comfortable` | company, role, user |
| Sidebar | `presentation.sidebar` | one of `expanded`, `rail` | `expanded` | company, role, user |
| Settings menu | `presentation.sidebar-settings` | one of `expanded`, `rail` | `expanded` | company, role, user |
| Plan labels | `presentation.plan-labels` | one of `code`, `name`, `both` | `code` | company, role, user |
| Stock plan view | `presentation.stock-map-view` | one of `plan`, `volume` | `plan` | company, role, user |
| Rows per page | `presentation.page-size` | one of `auto`, `10`, `25`, `50`, `100`, `200` | `auto` | company, role, user |
| Margin in percent | `presentation.margin-basis` | one of `margin`, `markup` | `margin` | company, role, user |
| Expense line added or removed | `presentation.expense-line-change` | one of `nets`, `totals` | `nets` | company, role, user |
| Serial numbers when receiving | `presentation.receive-serials` | one of `column`, `fields` | `column` | company, role, user |
| Language | `presentation.language` | one of `fr`, `en`, `ar` | `fr` | company, role, user |
| Show what is coming | `presentation.show-coming` | yes or no | no | platform, company, role, user |
| Beep and buzz on each scan | `presentation.scan-feedback` | yes or no | yes | company, role, user |
| Camera scan: delay before a code counts again (ms) | `presentation.scan-recount-ms` | whole number 200 to 5000 | `700` | company |
| Keyboard shortcuts | `presentation.shortcuts` | kept by its screen | nothing | user |
| Date format | `presentation.date-format` | one of `auto`, `dmy`, `mdy`, `ymd`, `dmy-dots` | `auto` | company, role, user |
| Number format | `presentation.number-format` | one of `auto`, `space-comma`, `dot-comma`, `comma-dot` | `auto` | company, role, user |
| Folded menu sections | `presentation.folded-sections` | kept by its screen | nothing | user |
| Settings list | `presentation.settings-list` | one of `expanded`, `rail` | `expanded` | user |
| One for each list | `presentation.list.<id>` | kept by its screen | nothing | user |
| One for each list | `presentation.list.<id>.views` | kept by its screen | nothing | user |

#### `venue`: platform → company

| Setting | Key | Value | Default | Set for |
|---|---|---|---|---|
| Rack — width (m) | `venue.shape.rack.width` | number 0.250 to 9999.999 | `3.900` | company |
| Rack — depth (m) | `venue.shape.rack.depth` | number 0.250 to 9999.999 | `0.600` | company |
| Zone — width (m) | `venue.shape.zone.width` | number 0.250 to 9999.999 | `6.000` | company |
| Zone — depth (m) | `venue.shape.zone.depth` | number 0.250 to 9999.999 | `4.000` | company |
| Aisle — width (m) | `venue.shape.aisle.width` | number 0.250 to 9999.999 | `10.000` | company |
| Aisle — depth (m) | `venue.shape.aisle.depth` | number 0.250 to 9999.999 | `1.200` | company |
| Dock — width (m) | `venue.shape.dock.width` | number 0.250 to 9999.999 | `3.000` | company |
| Dock — depth (m) | `venue.shape.dock.depth` | number 0.250 to 9999.999 | `2.500` | company |
| Wall — length (m) | `venue.structure.wall.length` | number 0.050 to 9999.999 | `6.900` | company |
| Wall — thickness (m) | `venue.structure.wall.thickness` | number 0.050 to 9999.999 | `0.200` | company |
| Wall — ceiling height (m) | `venue.structure.wall.height` | number 0.050 to 9999.999 | `3.000` | company |
| Door — width (m) | `venue.structure.door.width` | number 0.050 to 9999.999 | `0.900` | company |
| Door — height (m) | `venue.structure.door.height` | number 0.050 to 9999.999 | `2.100` | company |
| Post — side (m) | `venue.structure.post.side` | number 0.050 to 9999.999 | `0.400` | company |
| Dock door — width (m) | `venue.structure.dock.width` | number 0.050 to 9999.999 | `3.000` | company |
| Dock door — height (m) | `venue.structure.dock.height` | number 0.050 to 9999.999 | `4.000` | company |

#### `platform`: platform

| Setting | Key | Value | Default | Set for |
|---|---|---|---|---|
| Demo open to visitors, through Try the demo | `demo.enabled` | yes or no | yes | platform |
| Most demos at the same time | `demo.sandboxes_max` | whole number 3 to 100 | `10` | platform |
| Platform country | `platform.country` | one of `FR`, `TN` | `TN` | platform |
| Days before a deleted account is erased | `account.deletion_days` | whole number 1 to 90 | `7` | platform |
| A deletion asked by an account since become a company’s only owner is withdrawn and the person told, rather than tried again every night | `account.deletion_withdrawn_when_sole_owner` | yes or no | no | platform |
| Sign-in with a passkey alone | `identity.passkey_sign_in` | yes or no | yes | platform |
| Most rows in one imported file | `import.max_rows` | whole number 1 to 5000 | `5000` | platform |
| Publisher’s name or company name | `legal.publisher.name` | text | nothing | platform |
| Registered address | `legal.publisher.address` | text | nothing | platform |
| Registration (RNE, RCS, tax number…) | `legal.publisher.registration` | text | nothing | platform |
| Publisher’s contact address | `legal.publisher.email` | text, 254 characters at most | nothing | platform |
| Publisher’s phone | `legal.publisher.phone` | phone number | nothing | platform |
| Director of publication | `legal.publisher.director` | text | nothing | platform |
| Host | `legal.host.name` | text | nothing | platform |
| Host’s address | `legal.host.address` | text | nothing | platform |
| Host’s phone | `legal.host.phone` | phone number | nothing | platform |
| Country where the data is hosted | `legal.host.country` | text | nothing | platform |
| Contact for personal data | `legal.privacy.email` | text, 254 characters at most | nothing | platform |
| Contact to report a vulnerability | `legal.security.email` | text, 254 characters at most | nothing | platform |
| Contact for the commercial licence | `legal.commercial.email` | text, 254 characters at most | nothing | platform |
| Email sending provider | `legal.mail.provider` | text | nothing | platform |
| Backup provider and country | `legal.backup.provider` | text | nothing | platform |
| Monitoring provider and country | `legal.monitor.provider` | text | nothing | platform |
| Source code address | `legal.source.url` | https address | nothing | platform |
| Competent courts | `legal.jurisdiction` | text | nothing | platform |
| Days of grace after a subscription ends | `licensing.grace_days` | whole number 0 to 365 | `7` | platform |
| Access of a company that has not paid | `licensing.unpaid_mode` | one of `read_only`, `locked` | `read_only` | platform |
| Days of access while a payment is confirmed | `licensing.hold_days` | whole number 0 to 365 | `7` | platform |
| Phone number outside the known ranges | `platform.phones.outside_ranges` | one of `refuse`, `keep` | `refuse` | platform |
| Anyone may sign up | `signup.enabled` | yes or no | no | platform |
| A company that signs up waits for approval | `signup.approval_required` | yes or no | yes | platform |
| A second “Suspend” with another reason replaces it and tells the owners | `approval.resuspend_updates_reason` | yes or no | no | platform |
| Support phone | `support.phone` | phone number | nothing | platform |
| Support WhatsApp | `support.whatsapp` | phone number | nothing | platform |
| Support email address | `support.email` | text, 254 characters at most | nothing | platform |
| Service status page | `support.status_url` | https address | nothing | platform |
| Days a closed company can be reopened | `company.reopen_days` | whole number 1 to 90 | `7` | platform |
| Extra years kept after closing | `company.retention_extra_years` | whole number 0 to 20 | `0` | platform |

<!-- end: settings -->

Which modules a company has, its roles and what each may do, its numbering, its taxes and its texts are records of their
own, on screens of their own, rather than settings.

## 5. What a country brings

A company is created with its country's preset (`api/config/fiscal/TN.yaml`, `api/config/fiscal/FR.yaml`): its taxes and
their rates, its mandatory mentions, its identifiers, its number formats and the retention its law asks. What the law fixes
in it cannot be changed; what the law leaves open becomes the company's own setting. docs/fiscal/ gives each rule's source.

## 6. Parameters of a release

Built into the image from `api/config/services.yaml`; changing one means building an image, and a value outside its bounds
stops that build. A shop runs the image it was sent, so it changes none of them.

<!-- generated: parameters -->

Empty: production logs go to STDERR (docs/SPEC.md § 7, 2026-09-17).

```yaml
env(LOG_DIRECTORY): ''
```

Session limits in seconds: 30 minutes idle, 12 hours absolute (docs/SPEC.md § 3 Auth). Checked when the container is built (SessionBounds): 300 to 1,800 idle and 3,600 to 43,200 in all; the ceilings are the ruled values, which an operator may only shorten.

```yaml
app.session.idle_ttl: 1800
app.session.absolute_ttl: 43200
```

How closely a session's record knows its last use: it is written again at most this often, so a request costs one read and a write only now and then. « Où vous êtes connecté » and the demo's sweep read the use this closely. Checked when the container is built (SessionBounds): PT1M to PT15M.

```yaml
app.session.touch_every: 'PT5M'
```

Password lockout: after this many consecutive failures from one address the password is locked from that address for this long; after the account's ceiling, counting each address's first failures alone, it is locked everywhere for as long. Checked when the container is built (LockoutBounds): 3 to 20 failures, the ceiling from twice that to 1000, PT5M to PT24H.

```yaml
app.auth.lock_after_failures: 5
app.auth.account_lock_after_failures: 50
app.auth.lock_duration: 'PT15M'
```

The rate limiters' budgets, how many over how long (config/packages/rate_limiter.yaml says what each guards), and the sign-in throttling's: Symfony's default login limiter, per account and address, five times that per address. Each is checked when the container is built (RateLimitBounds): 1 to 1,000 tries over one minute to a day, in words.

```yaml
app.rate_limit.login.limit: 10
app.rate_limit.login.interval: '15 minutes'
app.rate_limit.mfa_verify.limit: 5
app.rate_limit.mfa_verify.interval: '5 minutes'
app.rate_limit.mfa_way_in.limit: 5
app.rate_limit.mfa_way_in.interval: '5 minutes'
app.rate_limit.passkey_sign_in.limit: 50
app.rate_limit.passkey_sign_in.interval: '15 minutes'
app.rate_limit.mfa_confirm.limit: 5
app.rate_limit.mfa_confirm.interval: '5 minutes'
app.rate_limit.signup_client.limit: 5
app.rate_limit.signup_client.interval: '1 hour'
app.rate_limit.signup_address.limit: 1
app.rate_limit.signup_address.interval: '15 minutes'
app.rate_limit.signup_complete.limit: 10
app.rate_limit.signup_complete.interval: '15 minutes'
app.rate_limit.password_reset_client.limit: 5
app.rate_limit.password_reset_client.interval: '1 hour'
app.rate_limit.password_reset_address.limit: 1
app.rate_limit.password_reset_address.interval: '15 minutes'
app.rate_limit.password_reset_use.limit: 20
app.rate_limit.password_reset_use.interval: '15 minutes'
app.rate_limit.email_change_account.limit: 5
app.rate_limit.email_change_account.interval: '1 hour'
app.rate_limit.email_change_address.limit: 3
app.rate_limit.email_change_address.interval: '1 hour'
app.rate_limit.invitation_link.limit: 20
app.rate_limit.invitation_link.interval: '15 minutes'
app.rate_limit.scan_pairing_claim.limit: 10
app.rate_limit.scan_pairing_claim.interval: '15 minutes'
app.rate_limit.scan_pairing_phone.limit: 240
app.rate_limit.scan_pairing_phone.interval: '1 minute'
app.rate_limit.scan_pairing_photo.limit: 20
app.rate_limit.scan_pairing_photo.interval: '5 minutes'
app.rate_limit.notification_mail_stop.limit: 30
app.rate_limit.notification_mail_stop.interval: '15 minutes'
app.rate_limit.client_errors.limit: 20
app.rate_limit.client_errors.interval: '15 minutes'
```

A report of an error in someone's browser (POST /api/client-errors, ClientErrorController): the body refused unread past its bytes, the message and the stack cut to their characters, and the reports one page load sends; the web reads all four from /api/health and cuts a report to them before sending (0 reports: it sends none, and the API logs none it is sent). The CSRF proof, the page kept without its query or fragment and the scrubbing stay code. Checked when the container is built (ClientErrorBounds): 1,024 to 65,536 bytes; 100 to 2,000 and 500 to 16,000 characters; 0 to 20 reports.

```yaml
app.client_errors.max_body: 16384
app.client_errors.max_message: 500
app.client_errors.max_stack: 4000
app.client_errors.per_page: 5
app.rate_limit.demo_entry.limit: 10
app.rate_limit.demo_entry.interval: '1 hour'
```

Invitations: the page a mailed link points at, built from the same origin the SPA is served from, because the link is opened from a mail client with no session. How long it works is the company's setting (members.invitation_valid_days, InvitationSettings). How long the members list keeps an invitation whose link ran out unused, marked expired, to be sent again. Checked when the container is built (InvitationBounds): P1D to P90D.

```yaml
app.invitation.expired_shown_for: 'P30D'
app.invitation.accept_url: '%env(DEFAULT_URI)%/invitations/{token}'
app.signup.link_url: '%env(DEFAULT_URI)%/signup/{token}'
app.signup.login_url: '%env(DEFAULT_URI)%/login'
```

How long a signup link works, said in whole hours in its mail, checked when the container is built (SignupBounds): PT1H to P7D.

```yaml
app.signup.valid_for: 'PT24H'
```

Forgot password: the page a reset link opens, and how long it works, checked when the container is built (PasswordResetBounds): PT15M to PT24H.

```yaml
app.password_reset.link_url: '%env(DEFAULT_URI)%/reset-password/{token}'
app.password_reset.valid_for: 'PT1H'
```

How long the code mailed for a change of sign-in address works, checked when the container is built (EmailChangeBounds): PT5M to PT24H.

```yaml
app.email_change.valid_for: 'PT15M'
```

The fewest characters a new password needs, every way one is chosen (signing up, an invitation, a change, a reset); the screens read it through GET /api/auth/password/rule. Checked when the container is built (PasswordLengthBounds): 12 to 64, raise only: the floor of twelve is the request's own, which no installation goes under.

```yaml
app.password.min_length: 12
```

The keys a notification mail's stop link is signed under: the first signs, every one listed reads, since a stop link never expires; put a new key first and drop the old one once its mails no longer matter. The application secret by default, so rotating APP_SECRET voids the links already sent unless a key of its own is listed here (`'%env(MAIL_STOP_KEY)%'`). Checked when the container is built (MailStopKeysBounds): a list of one key or more, a key written out at least 32 characters.

```yaml
app.notification.stop_keys: ['%kernel.secret%']
```

The windows an owner may open the company to support for, in hours, and the one the page offers first. Support stays time-boxed: checked when the container is built (SupportWindowBounds), whole hours from 1 to 72, each once, shortest first, the first offered among them; fewer or shorter windows only.

```yaml
app.support.windows_hours: [1, 24, 72]
app.support.default_window_hours: 24
```

How much of its build /api/health says to anyone: `full` (version, commit, the kernel's mode and the deployment, the footer's build line) or `version` (the release alone, without « -dirty »). Checked when the container is built (HealthBounds).

```yaml
app.health.public_build: full
```

A notification's mail: where its button opens the app, and the page its stop link opens, which asks before turning that kind's mail off.

```yaml
app.notification.open_url: '%env(DEFAULT_URI)%/'
app.notification.stop_url: '%env(DEFAULT_URI)%/notifications/stop/{token}'
```

The seconds a request that adds may take before its claim is taken back as never made (SubmissionGuard): longer than any request runs. A request whose work grows with what a person chose (an import, its undo, a list's file, a printed selection) runs on the import worker instead. Checked when the container is built (LongRequestBounds): 60 to 900.

```yaml
app.long_request.max_seconds: 240
```

The hours a key sent with a write that adds is kept, with what the write answered, for a retry to be answered again rather than made again (SubmissionGuard): a lost answer is retried within minutes; the hourly purge forgets the rest. A claim whose work never committed is taken back once it is older than app.long_request.max_seconds.

```yaml
app.submissions.kept_hours: 24
```

The minutes the web keeps a write's key while no answer came, for the same write sent again to carry it (the web's SubmissionKeys, told it through /api/health): past them the same values sent again are a new write. Checked when the container is built (SubmissionRetryBounds): from 1 minute to below what the API keeps a key, app.submissions.kept_hours.

```yaml
app.submissions.retry_minutes: 15
```

What an imported workbook's parts may inflate to, together (64 MiB): a few kilobytes of zip can hold gigabytes, while 5,000 rows (the row cap's ceiling) of twenty forty-character cells inflate to about 10 MB. Checked when the container is built (InflatedWorkbookBounds): 16 MiB to 512 MiB.

```yaml
app.import.max_inflated_bytes: 67108864
```

The most entries a list handed in may hold (ListLimits): a document of 10,000 lines took 15 s to create on a developer's machine and held the worker all that while; 1,000 take under 2 s, more than a shop's longest invoice. Checked when the container is built (ListLimitsBounds): every list named, each a whole number from its floor.

```yaml
app.list_limits:
    document.lines: 1000
    # The other written lists, each far above what a business reaches, so the default refuses nothing anyone sends
    # today while a crafted request of millions of entries is refused before the work it would cause.
    record.names: 50
    record.identifiers: 50
    record.taxes: 100
    record.custom_fields: 200
    product.vendors: 100
    product.places: 1000
    product.photos: 1000
    stock_map.changes: 5000
    role.permissions: 500
    price_list.items: 1000
    custom_field.choices: 50
    # The records one question names by id (a form's lines, a stock column): the web asks a hundred at a time, so
    # it is at least that (ParameterListLimits::FLOORS); more is refused, never cut.
    lookup.ids: 200
    # What one action on a list's selection takes (invoices checked, printed or paid at once, delivery notes
    # invoiced at once, a sheet of labels): at least a whole list page (ParameterListLimits::FLOORS, 100), since
    # a list selects within its page.
    bulk.selection: 100
```

The queries and the log records one request keeps for the profiler, in development (BoundedDebugQueries, BoundedDebugLogs): enough for any screen, while an import of thousands of rows would keep them all with their parameters and run out of memory. Checked when the container is built (DebugRecordsBounds): 100 to 20,000 each.

```yaml
app.debug.queries_kept: 2000
app.debug.logs_kept: 2000
```

The reasons of a product's « À vérifier » the home's « À surveiller » leaves out (ProductCheckWatch): what clears only product by product, which the products list's filter still finds. An import of 4,100 products lacking both read 4,013.

```yaml
app.watch.product_check_left_out: ['barcode_missing', 'category_missing']
```

The hours a draft delivery note with lines waits, unsaved, before « À surveiller » tells whoever may validate it (DeliveryNoteWatch): long enough for a clerk to finish writing it, short enough for the customer still waiting. Checked when the container is built (DraftWatchBounds): 1 to 72.

```yaml
app.watch.drafts_to_validate_after_hours: 2
```

What one pass of the worker drafts for one recurring invoice or expense at most, the rest waiting for the next pass (RunRecurringInvoices, RunRecurringExpenses): a schedule missed for a month while the shop's computer was off catches up in a day of passes without one pass holding the worker. Checked when the container is built (RecurringPassBounds, RecurringExpensePassBounds): 1 to 366.

```yaml
app.recurring.invoices_per_pass: 24
app.recurring.expenses_per_pass: 24
```

The quality a photo's smaller pictures are written at (GdPictures): the loss is not seen, the bytes are a fifth of a lossless copy's. Checked when the container is built (PhotoQualityBounds): 50 to 100.

```yaml
app.files.photo_quality: 82
```

How many of a product's cost changes its history shows, the latest first (ManageProducts). Checked when the container is built (CostHistoryBounds): 10 to 1,000.

```yaml
app.products.cost_history_shown: 200
```

How many documents a report's row lists behind its figure, the rest said to be there (ReportDocumentsProvider). Checked when the container is built (ReportDocumentsBounds): 10 to 1,000.

```yaml
app.reports.documents_shown: 200
```

The most days a report reads at once, both ends included (ReportRequest: the screen and a report's file alike): a year and a day, so a year compared with the one before reads whole; more is a longer read of every document in it. Checked when the container is built (ReportPeriodBounds): 31 to 3,660.

```yaml
app.reports.longest_days: 366
```

The most days an accountant's file covers, both ends included (the journals and the tax summary, PeriodAsked): a leap year's days, so a year's books come in one file. Checked when the container is built (JournalPeriodBounds): 366 to 3,660.

```yaml
app.accounting_export.longest_days: 366
```

How many of a role's holders a refusal to delete it names, the rest counted (ManageRoles). Checked when the container is built (RoleHoldersBounds): 1 to 50.

```yaml
app.roles.named_holders: 5
```

How many records a picker shows at once while a person types: every form's product, customer and vendor pickers, the order's and the product's own, and the stock screens' (PickProducts, PickCustomers, PickVendors). Checked when the container is built (PickerBounds): 5 to 100.

```yaml
app.pickers.shown: 20
```

How many products the customer screen lists at once (CustomerScreenProducts). Checked when the container is built (CustomerScreenBounds): 1 to 100, what one lookup by id may always name.

```yaml
app.customer_screen.shown: 8
```

How many past payment declarations a company's subscription page shows, the latest first (CompanySubscriptionProvider). Checked when the container is built (SubscriptionHistoryBounds): 1 to 120.

```yaml
app.subscription.history_shown: 10
```

How many of a person's companies are read for the switcher, the company pinned at sign-in and the notification choices (ListCompaniesOfUser, PinCompanyAtSignIn, NotificationPreferences): more than one person plausibly works in. Checked when the container is built (CompaniesPerPersonBounds): 10 to 1,000.

```yaml
app.companies.per_person: 200
```

Text overrides (docs/plans/text-overrides.plan.md). The screens' texts as shipped: the image's copy of the web's public/i18n, mounted over it in live mode, read from the tree itself in tests.

```yaml
app.texts.screen_directory: '%kernel.project_dir%/resources/screen-texts'
```

The longest text an override may say, in characters. Checked when the container is built (TextCatalogueBounds): 1,000 to 10,000; the web's own limit (texts/text-rules.ts) is held to it by a test.

```yaml
app.texts.max_length: 2000
```

The texts a page of the writers' catalogue lists unless it asks another number, and the most it may ask. Checked when the container is built (TextCatalogueBounds): 1 to 200, and 200, what the writers' list asks, to 1,000.

```yaml
app.texts.catalogue_page_size: 50
app.texts.catalogue_page_max: 200
```

What no override may change, by domain: `*` a whole domain, an exact key, or `prefix.*`. The fiscal texts, and the printed labels a mandatory mention or a legal status prints through (TN Code de la TVA art. 18-II, FR CGI annexe II art. 242 nonies A, docs/fiscal/TN.md § 7, FR.md § 4): the HT and TTC figures, the withholding, what a credit note corrects, the operation's category and date, the marks of a draft, a duplicate or a demo, and the formats.

```yaml
app.texts.locked:
    fiscal: ['*']
    pdf: ['format.*', 'invoice.corrects', 'invoice.reason', 'invoice.supply_date', 'invoice.operations', 'invoice.operations_goods', 'invoice.operations_services', 'invoice.operations_both', 'invoice.fingerprint', 'line.unit_price', 'line.unit_price_taxes_included', 'line.net', 'totals.subtotal', 'totals.total_net', 'totals.document_discount_taxes_included', 'totals.total_tax', 'totals.total', 'totals.withheld', 'watermark.*', 'demo.*', 'copy.*']
```

The printed labels a company or the operator may word their own way; with the locked ones they class every key of pdf, so a label added is classed in the change that adds it (ShippedTextsTest).

```yaml
app.texts.open:
    pdf: ['company.*', 'delivery_note.*', 'purchase_order.*', 'invoice.title', 'invoice.deposit_title', 'invoice.deposit_share_line', 'invoice.deposit_line', 'invoice.deduction_line', 'invoice.late_fee_line', 'invoice.credit_note_title', 'invoice.customer', 'invoice.customer_number', 'invoice.issue_date', 'invoice.due_date', 'invoice.customer_reference', 'invoice.payment', 'invoice.payment_terms', 'invoice.remarks', 'invoice.received_by', 'quote.*', 'line.discount', 'line.description', 'line.quantity', 'line.unit', 'line.taxes', 'line.section_subtotal', 'totals.document_discount', 'totals.amount_due', 'totals.left_due', 'totals.in_words', 'totals.in_words_credit_note', 'totals.in_words_quote', 'totals.savings', 'totals.savings_taxes_included', 'totals.quantities', 'totals.currency', 'payment.*', 'stamp.*', 'statement.*']
```

The hour, in the server's time, at which the data checks run each day (CheckDataEveryNight). This hour and the nightly ones below are checked when the container is built: 00:00 to 23:59, two digits each (DataCheckBounds, FailedSignInPurgeBounds, AccountDeletionBounds, RemovalNoticeBounds).

```yaml
app.data_check.at: '02:30'
```

How long a failed sign-in keeps the address typed and the network address it came from (at least 12 months: the database refuses fewer), and the hour the nightly purge runs (PurgeFailedSignInAddressesEveryNight). The months are checked when the container is built (FailedSignInPurgeBounds): 12 to 60.

```yaml
app.audit.failed_sign_in_months: 12
app.audit.purge_at: '02:45'
```

The nightly run that deletes the accounts whose days have passed (AccountDeletionSettings).

```yaml
app.account.deletion_at: '03:15'
```

The nightly run that removes the closed companies whose retention has ended (RemoveClosedCompanies).

```yaml
app.company.removal_at: '03:30'
```

How many days before that night a closed company's owners and the platform's operators are told it goes (TellClosedCompaniesNearRemoval). None goes untold: one told late is kept these days from then. Checked when the container is built (RemovalNoticeBounds): 7 to 90.

```yaml
app.company.removal_notice_days: 30
```

How many days before the time a company paid for ends its owners are told (TellLapsingSubscriptions). Checked when the container is built (LapseNoticeBounds): 1 to 30.

```yaml
app.subscription.lapse_notice_days: 7
```

Mail the API sends itself.

```yaml
app.mail.sender: '%env(MAILER_SENDER)%'
app.product_name: 'twes-in'
```

The platform's own country until an operator picks another under « Gérer la plateforme » (platform.country): one a fiscal preset is written for (api/config/fiscal), which the phones of the platform's support and legal pages start on.

```yaml
app.platform.country: 'TN'
```

The breached-password check reaches Have I Been Pwned over the network. Off in tests, which must never depend on an external service (docs/SPEC.md § 7, 2026-09-09).

```yaml
app.password.breach_check_enabled: true
```

Encrypts TOTP secrets at rest (ruling of 2026-09-10). Not APP_SECRET: that one rotates for unrelated reasons, and rotating this one leaves every authenticator refused until its secret is resealed under the new key (`app:keys:rotate-mfa`, docs/RUNBOOK.md).

```yaml
app.mfa.key: '%env(APP_MFA_KEY)%'
```

How long the half-authenticated state between password and second factor survives, and a passkey's options wait for their answer. Checked when the container is built (PendingSecondFactorBounds): PT1M to PT15M.

```yaml
app.mfa.pending_ttl: 'PT5M'
```

How long a confirmed step-up opens what the API checks it for (the step-up list, docs/SPEC.md § 7), within the same sign-in, and how many wrong answers a sign-in may give before it ends. A deployment's to set, within bounds checked when the container is built (StepUpBounds): PT1M to PT15M, and 3 to 10.

```yaml
app.step_up.valid_for: 'PT5M'
app.step_up.attempts: 5
```

Whether restoring from « Récemment supprimés » (a delete, an import's undo) asks that proof too; a merge's undo always does. false asks none, as the restore only puts back what the person's own action took. true or false itself, checked when the container is built (RestoreStepUpBounds): it may add a proof, never take one away.

```yaml
app.step_up.on_restore: false
```

How many recovery codes a set holds, shown once at enrolment and on each renewal; each code's shape and hashing stay code. Checked when the container is built (RecoveryCodeBounds): 8 to 16.

```yaml
app.recovery_codes.per_set: 10
```

How often a page support reads under an owner's grant is written again to the company's activity log: support's entry always is, and PT0M records every read. Checked when the container is built (SupportVisitBounds): PT0M to PT1H.

```yaml
app.support.read_recorded_every: 'PT15M'
```

Masks of the operator's own for an error report, each {pattern: a PCRE regular expression, replacement: text}, applied after the built-in ones of ScrubPersonalData, which none can change: what a deployment's own data looks like (a branch code, a client's reference). A pattern PHP cannot compile refuses the container (ErrorReportingMasksBounds).

```yaml
app.error_reporting.extra_masks: []
```

How long a company an account with several companies has proved itself for stays open to this sign-in: as long as it is used within the idle time, and no longer than the lifetime in all; signing out forgets it at once. Checked when the container is built (CompanyProofBounds): PT5M to PT30M idle and PT1H to PT12H in all; the ceilings are the ruled values, which an operator may only shorten.

```yaml
app.company_proof.idle: 'PT30M'
app.company_proof.lifetime: 'PT12H'
```

How long « Effacer des données » keeps what it took, for its undo; then the copy and the files only it named go. Checked when the container is built (ErasureUndoBounds): PT1H to P7D.

```yaml
app.erasure.undoable_for: 'PT24H'
```

How long « Récemment supprimés » keeps a deleted record, for its restore; then the copy goes and the delete is final. Checked when the container is built (RecordUndoBounds): PT1H to P30D.

```yaml
app.records.undoable_for: 'PT24H'
```

How many issued documents of one company, at most, each quarter-hourly pass stores the PDF of when it could not be stored at issue: enough to catch up after a renderer outage, few enough that a pass ends well inside its quarter (a renderer that stopped answering ends it sooner, RendererPatience). Checked when the container is built (PdfCatchUpBounds): 1 to 500.

```yaml
app.documents.pdf_catch_up_batch: 50
```

How many hours at most an operator lets a company's series take a day before their last number's, after its computer's clock ran ahead (app:numbering:allow-earlier-days): long enough to issue the day's documents again. Checked when the container is built (EarlierNumberingDaysBounds): 1 to 72, which an operator may only shorten.

```yaml
app.numbering.earlier_days_hours_max: 72
```

How long a demo sandbox may stay half built before it is taken away, its company and owner with it, so its country is queued again: a build takes under a minute, and a stuck one would keep that country's demo closed. Checked when the container is built (DemoBounds): PT10M to PT6H.

```yaml
app.demo.build_gives_up_after: 'PT1H'
```

How long a demo's visitor may step away and stay signed in, in seconds (a real account's is app.session.idle_ttl); once that session ends, at sign-out or here, the worker takes its sandbox away. Checked when the container is built (DemoBounds): from 1,800 to app.session.absolute_ttl, which ends a demo's session as it ends anyone's.

```yaml
app.demo.idle_ttl: 7200
```

What this installation is: « server », a hosted one, or « onprem », a shop's own computer (compose.onprem.yaml), where the demo stays closed until an operator opens it (DemoSettings). Anything else is refused at the first read.

```yaml
app.installation: '%env(APP_INSTALLATION)%'
```

The issuer an authenticator app shows beside the account.

```yaml
app.mfa.issuer: '%app.product_name%'
```

Passkeys are bound to a relying party: the installation's own name, which its subdomains share, and beside it the host of every other exact origin (scheme, host and port) the SPA is served from. A request only chooses among them.

```yaml
app.webauthn.rp_id: '%env(APP_WEBAUTHN_RP_ID)%'
app.webauthn.origins: '%env(csv:APP_WEBAUTHN_ORIGINS)%'
```

Realtime notifications through Centrifugo (docs/SPEC.md § 7, 2026-09-13). The token key signs the browser's connection token and is the same secret Centrifugo holds as client.token.hmac_secret_key; the API key authorises publishing through its HTTP API. The token is short-lived: the browser asks for a new one, which a session ended no longer gets, so a connection that escaped its close hears at most this many seconds more. The lifetime is checked when the container is built (RealtimeTokenBounds): 60 to 300.

```yaml
app.realtime.token_key: '%env(REALTIME_TOKEN_KEY)%'
app.realtime.token_lifetime: 120
app.realtime.api_url: '%env(REALTIME_API_URL)%'
app.realtime.api_key: '%env(REALTIME_API_KEY)%'
app.realtime.push_enabled: true
```

What /platform shows of a company, said to operators on the platform's channel by kind alone: a support grant, the company's standing and approval, an owner invited or joined, its subscription and the payments it declares. The platform's own settings are said to everyone on the installation's channel, which operators hear as well.

```yaml
app.realtime.platform_kinds: [company, signup, invitation, membership, support_grant, subscription, payment_declaration, account, platform_setting]
```

How many notifications the centre returns at once; the unread count always covers all of them. Checked when the container is built (InboxPageBounds): 10 to 200.

```yaml
app.inbox.page_size: 50
```

PDFs are rendered by a Gotenberg container (docs/SPEC.md § 2 PDF).

```yaml
app.pdf.gotenberg_url: '%env(GOTENBERG_URL)%'
```

Files live on a local volume through Flysystem, or in an S3-compatible bucket when FILES_STORAGE=s3 (docs/SPEC.md § 2 Files).

```yaml
app.files.directory: '%env(resolve:FILES_DIRECTORY)%'
```

How old bytes under a company's folder that no file row names must be before the hourly task removes them: a write cut short between the bytes and the row, by a process killed or a disk that filled, leaves them, and nobody can open them. Far past what any write takes between its bytes and its row, a worker's included, which no request bound holds; the data check reports them once the task should have taken them. Checked when the container is built (UnnamedBytesBounds): PT6H to P30D.

```yaml
app.files.unnamed_removed_after: 'PT24H'
```

How long a job of the import worker (a file to import, an import's undo, the restore of what one took, a file to write) is kept, with its report, from when it was asked for. A file to import goes as soon as its job ends, one written to be fetched with the job. Checked when the container is built (ImportJobBounds): PT1H to P30D.

```yaml
app.imports.jobs_kept_for: 'PT24H'
```

How long a removed product photo is kept, restorable, before it and its three files go and stop counting in what the company keeps: null keeps it as long as its product (the shipped default), else an ISO 8601 duration from a day to ten years. Checked when the container is built (RemovedPhotosBounds). A removed attachment is not let go here: an expense's receipt is kept with the document it supports, whatever the gallery's time.

```yaml
app.products.removed_photos_kept_for: ~
```

Under how many bytes left a disk on which a file the request prepares (a download, an import's working copy) could not be written is read as out of room, and said so (ScratchFiles): the writers say only that they could not write, and the largest file a request prepares, a full export, stays under this. Checked when the container is built (ScratchRoomBounds): 16 MiB to 1 GiB.

```yaml
app.files.scratch_room_minimum: 67108864
```

What /api/health/deep fails on (docs/START.md § 15): a message due for the worker and waiting longer than this, and less than this share of the disk under the stored files left free. The wait is checked when the container is built (HealthBounds): 60 to 3,600; so is the share: 0, which never fails, to 0.9. An import or a demo's build waiting its turn behind another still running is due only after a longer wait, 600 to 86,400: each runs for minutes, one at a time.

```yaml
app.health.oldest_waiting_seconds: 600
app.health.behind_a_job_seconds: 7200
app.health.disk_free_minimum: 0.2
```

Where the api's start keeps a start step that failed (infra/api/docker-entrypoint.sh, TWES_START_STEPS_DIR), which the deep health names until a later start runs it through.

```yaml
app.health.start_steps_directory: '%kernel.project_dir%/var/start-steps'
```

What a person may attach to a record (docs/SPEC.md § 7, 2026-09-15): a document or a picture of one, read from its bytes. nginx's client_max_body_size and PHP's upload_max_filesize/post_max_size sit just above the size. Checked when the container is built: 100 KiB to 11 MiB (UploadWeightBounds), 1 to 100 files a record (AttachmentBounds).

```yaml
app.files.upload_max_bytes: 10485760
app.files.attachment_types: ['application/pdf', 'image/png', 'image/jpeg', 'image/webp']
app.files.attachments_per_subject: 10
```

A product's photos: how many, how large one may be, and the longest side of the two copies the server cuts, small for a line and large for a page. The megapixels bound what one decode costs: a 16 MP picture takes 64 MB of memory, which the API's workers can afford. Checked when the container is built: 1 to 50 photos, 1 to 24 megapixels, 64 to 480 and 481 to 4,096 pixels (ProductPhotoBounds), 100 KiB to 11 MiB (UploadWeightBounds).

```yaml
app.products.photos_per_product: 6
app.products.photo_max_bytes: 5242880
app.products.photo_max_megapixels: 16
app.products.photo_small_side: 160
app.products.photo_large_side: 960
```

How long a browser keeps a photo's pictures without asking again, in seconds: a year, since a picture never changes under its id; 0 asks again each time it is shown. Checked when the container is built (PhotoCacheBounds).

```yaml
app.products.photo_cache_max_age: 31536000
```

<!-- end: parameters -->
