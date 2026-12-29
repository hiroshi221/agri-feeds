# AgriFeeds Digital

## Partner Profit & Equity module

Apply `db/add_partner_profit_equity.sql`, then load the feasibility-study demonstration with `db/seed_partner_profit_demo.sql`. The demo records are isolated under `demo` mode and tagged `feasibility-study-year1`; the dashboard keeps them separate from real order and advertising records. Remove the demonstration in one database command:

```text
mysql -u root agrifeeds < db/remove_partner_profit_demo.sql
```

The demo uses 2026 calendar months for its Jan-Dec forecast and has four placeholder partners. Configure the four real partner records separately and map each to a distinct existing admin account before using real partner votes. This first version uses existing admin logins only; it does not create partner login accounts. Assign the Finance and Managing roles from the module before editing expenses or recording advertising entries or proposing distributions.

All calculation rates and advertising service prices are stored in the `partner_profit_config` singleton row and are editable in the module. Revenue is reported through four streams:

1. **Profit from Feed Sales Commissions** — category commission on the product subtotal of completed partner-store orders.
2. **Profit from Delivery Fees** — delivery fees paid by customers on completed orders.
3. **Profit from Advertising Services** — dated Sponsored Post, TikTok AgriShort, Featured Banner, Category Top Billing, and Push Broadcast entries.
4. **Profit from Payment Processing Fees** — the configured fixed fee (currently ₱10) per completed order.

The live `Other Agricultural Products` category defaults to a 0% commission because no study rate was supplied; configure it if needed. Digital-wallet charges remain a cost inside cost of services and are not revenue.

Open `admin/partner_profit_equity.php` from the admin sidebar after applying the migration. Configure four real partners and map each to a distinct admin login; their percentages must total 100.00%. Assign the Finance Partner role to the account that maintains monthly expenses and advertising entries, and the Managing Partner role to the account that proposes and records distributions. All other admins can view reports and close periods. Customers, drivers, and merchants do not have access to Profit & Equity; the separate merchant portal grants no access to AgriFeeds finances.

The report supports real data and the isolated feasibility-study demo, with month/year views, statement/equity CSV exports, and browser Print / Save PDF. A closed month stores revenue, rates, expenses, statement totals, and partner profit allocations as snapshots. Editing a closed month requires an admin override plus a reason, which is written to the audit log. Payout defaults to 0%; raise the configured payout rate before distribution proposals can be made. A distribution requires three partner approvals, and its withdrawals are allocated by share and checked against available retained earnings.

The revenue report reads completed order rows from the existing `customer_orders`, `product`, `product_category`, and `partner_stores` tables. Advertising receipts are recorded as dated entries in the module's advertising table. The feasibility-study demo keeps its monthly revenue as one unsplit “Study forecast total (not split by stream)” amount until a source breakdown is available.

## Merchant Portal

Apply the limited merchant portal schema with `db/add_merchant_portal.sql`; it is additive and does not change or remove existing tables. The migration is prepared for the database administrator to apply:

```text
mysql -u root agrifeeds < db/add_merchant_portal.sql
```

Create separate merchant credentials from `admin/partners.php` for an active partner store. There is no self-registration, and merchant logins are not administrator accounts. Temporary passwords are displayed once and must be changed on first login. The portal at `merchant/merchant_login.php` scopes orders, products, and statements to the store assigned to the authenticated session. Order status changes are read-only until the project provides shared store-step transition guards. Merchants can update only their product stock quantity and availability; product creation and prices remain admin-managed.

Administrators generate monthly fee statements from `admin/merchant_statements.php`, review them, issue immutable snapshots, and record payments with a remittance reference. Merchants can view and export only Issued or Paid statements. Completed order commission rates and the fixed payment fee use the Partner Profit & Equity configuration and cent-based calculation helpers. Customer-paid delivery fees are listed for information and are not deducted. Advertising deductions use dated merchant advertising entries.

The settlement schedule is configurable; **monthly is the initial assumption**, not a confirmed contractual schedule. The optional digital-wallet fee defaults off. If enabled, its configurable rate (currently 1.50%) is applied per completed order to the merchant's product subtotal multiplied by the wallet-paid share of the order total; customer-paid delivery fees are excluded from the fee base. For mixed wallet/COD payments, only the wallet-paid share is charged. COD and bank-transfer amounts are not charged this fee. No merchant subscription plans or subscription statement fields are part of the portal.

Run the portal calculation and access-policy tests with:

```text
php tests/merchant_portal_test.php
```

### Year 1 rounding note

The feasibility study reports net income of ₱841,345.33. With the provided rounded operating expenses of ₱1,497,118.33, income before tax is ₱1,051,681.67; rounded 20% tax is ₱210,336.33; subtracting those rounded statement lines yields net income of **₱841,345.34**. The one-centavo difference is consistent with the study retaining unrounded amortization. Partner allocations use the largest-remainder rule so their centavo shares always sum exactly to net income.

Run the focused calculations and authorization tests with:

```text
php tests/partner_profit_equity_test.php
```

## Legacy print-shop cleanup

For databases being migrated to AgriFeeds, remove the old catalog categories and disable their products with `db/convert_catalog_to_feeds.sql`. Remove the retired chat-payment table and jersey-only variant pricing columns with:

```text
mysql -u root agrifeeds < db/remove_legacy_printshop_features.sql
```
