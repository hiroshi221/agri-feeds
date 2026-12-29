# Cleanup candidates (inventory only)

No files were deleted or renamed. “Unreferenced” means no matching basename was
found in other tracked PHP/JS/CSS/Markdown/text source during a literal
reference scan; dynamic URLs, deployment configuration, and manual operator
use can be missed.

## Potentially unreferenced / empty files

| Candidate | Evidence | Recommendation |
|---|---|---|
| `payment_verification_helper.php` | Zero bytes; no source reference found. | Safe to remove only after confirming no external include/deployment dependency. |
| `tests/manual_payment_verification_test.php` | Zero bytes; test runner has nothing to execute. | Fill in or remove after decision; not currently a test. |
| `db/delete_all_orders.php` | No source reference found; direct `DELETE FROM customer_orders` with no auth/CLI guard (`db/delete_all_orders.php:1-4`). | **Do not expose or run.** Restrict/remove only after confirming whether local maintenance depends on it. |
| `db/delete_all_products.php` | No source reference found; deletes all variants and products (`db/delete_all_products.php:1-7`). | **Do not expose or run.** Needs an explicit decision. |
| `db/check_schema.php`, `db/check_products.php`, `db/check_variants.php`, `db/show_schema.php` | No source references found; diagnostic scripts. | Keep only if maintainers use them; otherwise decision. |
| `db/fix_img_paths.php`, `db/create_sms_tables.php`, and standalone `db/add_*.php` | Manual maintenance/migration entry points; no source references found. | Keep as operational scripts until their migration history is confirmed; do not browse-run casually. |
| `driver/driver_portal.txt` | Contains a non-executable copy of driver portal PHP; the live page is `driver/driver_portal.php`. | Likely stale duplicate; compare/reconcile before removal. |
| `lol.png` | No textual source reference found; about 2.19 MB. | Confirm purpose with maintainers before removal. |

## Destructive/legacy database files

| Candidate | Evidence | Recommendation |
|---|---|---|
| `db/remove_unused_tables.sql` | Drops many legacy tables (`db/remove_unused_tables.sql:4-20`). | Review against a production backup/schema before any use. |
| `db/remove_legacy_printshop_features.sql` | Drops `message_payments` and old variant-price columns (`db/remove_legacy_printshop_features.sql:1-5`). | Historical migration; do not run without confirming schema and backup. |
| `db/zian_before_unused_tables_backup.sql`, `db/zian_before_loyalty_account_removal.sql`, `db/zians_printshop.sql` | Historical SQL snapshots contain legacy print-shop data and personal/account records. | Retention/access decision; protect or move to controlled archival storage, not public web access. |
| `agrifeeds.sql` vs `db/agrifeeds.sql` | Different schemas, not duplicate dumps: singular current table names vs plural normalized/legacy names (`agrifeeds.sql:25-59,94-126`; `db/agrifeeds.sql:33-160`). | Keep distinct until the authoritative schema and migration history are settled; setup uses root dump. |
| `driver_portal.php` | Redirects to the live `/driver/` page (`driver_portal.php:1-4`). | Compatibility URL, not a duplicate page; keep until inbound links are checked. |

## Residual print-shop / fulfillment terminology

| Term/area | Evidence | Recommendation |
|---|---|---|
| `Processing` / `Production` | Still mapped to `Order Confirmed` / `Preparing Order` in admin and customer order flows (`admin/orders.php:107-112,170,258-261`; `customer/customer_orders.php:30-37,307-310`). | Compatibility with older records; retain until the database is migrated and old orders are accounted for. |
| `scheduled_release`, `estimated_working_days`, `estimated_finish_date` | Still stored and displayed as pickup/finish dates (`agrifeeds.sql:106-109`; `admin/orders.php:147,229-240`; `customer/customer_orders.php:2339-2466`). | Confirm whether these are still required for agricultural orders; do not remove without data migration and UX decision. |
| `down_payment_amount` | Used in checkout/payment reconciliation and the driver order summary (`agrifeeds.sql:104-105`; `customer/customer_dashboard.php:571-634`; `driver/driver_location_api.php:54-92`). | Appears to support split payments, not only printing; retain unless payment policy changes. |
| Jersey/sublimation/size-chart wording | Not found in current PHP/JS source scan. It remains in historical SQL backups and catalog-conversion migration data (`db/zian_before_unused_tables_backup.sql:562-657`; `db/zian_before_loyalty_account_removal.sql:395-437`; `db/convert_catalog_to_feeds.sql:46-143`). | Historical data/migration decision; current source cleanup appears complete, but archive content remains. |

## Large root files and tracked uploads

Root files over 1 MB: `LOGO.png` (5.32 MB), `AGRIFEEDS DIGITAL (Revised).docx`
(3.82 MB), `AGRIFEEDS DIGITAL.zip` (2.40 MB), and `lol.png` (2.19 MB). The
`.zip` and `.docx` are ignored and untracked; `LOGO.png` and `lol.png` are
tracked. `img/agrifeeds-logo.png` is also tracked at about 2.98 MB.

Git tracks 16 files under `uploads/` (message/order media); `.gitignore` does
not untrack already committed files. No tracked `.zip`, `.rar`, `.docx`, or
`tmp_docx/` paths were found. See `PRODUCTION_READINESS.md` for document-folder
and upload access findings.
