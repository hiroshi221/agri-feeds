# Fresh database setup

## Authoritative schema

Use the repository-root `agrifeeds.sql`. It defines the singular tables used by
the application (`customer`, `product`, `customer_orders`) and includes the
current driver, delivery, review, and payment tables (`agrifeeds.sql:25-45,
158-199,252-255,346-357`). `db/agrifeeds.sql` is a different normalized schema
with `customers`, `products`, and `orders`; it is not interchangeable with the
application schema (`db/agrifeeds.sql:33-160`). The SHA-256 hashes differ.

The root dump has `DROP TABLE` statements. Import it only into a new/empty
database; importing it over an existing database destroys tables of the same
names.

## Requirements and configuration

- PHP 8.0 or newer (the code uses PHP 8 functions and match expressions;
  minimum version is not formally declared; local XAMPP is PHP 8.0.30).
- PHP extensions observed locally: `mysqli` (with mysqlnd for `get_result()`),
  `curl`, `fileinfo`, `mbstring`, `openssl`, `session`; `zip` is present locally
  but its requirement by active PHP code was not verified. Confirm enabled
  extensions in the Apache PHP runtime, not only CLI.
- MySQL/MariaDB with InnoDB and `utf8mb4`. The server version and clean-install
  migration compatibility have not been verified.
- Configure these environment variables for the Apache/PHP process. There is
  no `.env` loader (`db_conn.php:3-6`):

| Variable | Purpose |
|---|---|
| `AGRIFEEDS_DB_HOST` | MySQL host |
| `AGRIFEEDS_DB_USER` | MySQL user |
| `AGRIFEEDS_DB_PASSWORD` | MySQL password |
| `AGRIFEEDS_DB_NAME` | Database name |

Set them outside the web root and restart Apache after changing its environment.
`db_conn.php` falls back to `localhost`, `root`, an empty password, and
`agrifeeds`; these development defaults are not production-safe.

## Import and migrations

From the project root in Windows Command Prompt (replace the database account
as appropriate):

```text
mysql -u root -p -e "CREATE DATABASE agrifeeds CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;"
mysql -u root -p agrifeeds < agrifeeds.sql
```

After importing the root dump, apply only the missing-feature migrations below,
in order, with a backup first:

```text
mysql -u root -p agrifeeds < db/add_checkout_delivery_details.sql
mysql -u root -p agrifeeds < db/add_customer_delivery_profile_fields.sql
mysql -u root -p agrifeeds < db/add_delivery_confirmation_and_audit.sql
mysql -u root -p agrifeeds < db/add_product_review_details.sql
mysql -u root -p agrifeeds < db/add_bank_transfer_payments.sql
mysql -u root -p agrifeeds < db/add_partner_profit_equity.sql
```

These expect the base tables from the root dump: `customer_orders`, `customer`,
`product`, `product_variants`, `delivery_tracking`, `product_reviews`,
`admins`, and `partner_stores`. The dump already includes `drivers`,
`driver_location_access`, `seen_tracking`, `order_payments`, and the driver's
registration/presence fields (`agrifeeds.sql:158-199,252-265,346-357,393-402`),
so the corresponding `driver/db/add_driver_*.sql`, `db/add_seen_tracking.php`,
`db/add_batch_id.php`, and `db/add_last_active.php` migrations are unnecessary
for this base.

Do **not** blindly run every `add_*` migration:

| Migration | Root-dump conflict/dependency |
|---|---|
| `db/add_checkout_delivery_fee.sql` | `delivery_fee` is already in `customer_orders` (`agrifeeds.sql:121`). |
| `db/add_customer_name_columns.sql` | `first_name`/`last_name` already exist and this script also uses `customer.name`, which is absent from the root `customer` table (`agrifeeds.sql:44-59`). It will fail on this base. |
| `db/add_partner_type.sql` | `partner_type` is already in `partner_stores` (`agrifeeds.sql:277-280`). |
| `db/add_partner_documents.sql` | Both document columns are already in `partner_stores` (`agrifeeds.sql:277-282`); it also requires `partner_type` first on older databases. |
| `db/add_manual_payment_verification.sql` | Empty file; no migration is present. |
| `db/add_documented_marketplace_features.sql` | Creates marketplace tables/columns that the root dump already supplies; not needed after this import. |

The root `admins` definition has no corresponding `INSERT` seed in the dump.
Provision the first admin out of band: generate a password hash with
`C:\xampp\php\php.exe -r "echo password_hash('REPLACE_WITH_A_STRONG_PASSWORD', PASSWORD_DEFAULT), PHP_EOL;"`,
then insert that hash and a unique username into `admins` (replace the
placeholder with the generated hash):

```sql
INSERT INTO admins (username, password)
VALUES ('admin@example.com', '<generated-password-hash>');
```

The admin login verifies `password_hash` values (`admin_login.php:11-29`); the
in-app `add_admin` action is behind the admin guard and cannot bootstrap the
first account (`admin/settings.php:75-86`, `admin/check_admin.php:5-9`).

**Not verified:** The migration sequence above is derived from source/schema
inspection, not execution against a newly created MySQL/MariaDB database.
Validate it on a disposable instance before production.

## Scheduled jobs

No cron/Task Scheduler entry is configured in the repository. Recommended:
run the following with Windows Task Scheduler every 5-15 minutes to expire
overdue bank-transfer orders and restore reserved inventory:

```text
C:\xampp\php\php.exe C:\xampp\htdocs\AgriFeeds\expire_unpaid_payment_orders.php
```

The runner is CLI-only (`expire_unpaid_payment_orders.php:3-11`). Delivered
orders are auto-completed after seven days by customer order/poll requests, not
by a scheduled job (`checkout_delivery_config.php:19`,
`customer/customer_orders.php:20`, `customer/poll_api.php:24`).
