# Order status and delivery status map

`customer_orders.status` and `customer_orders.delivery_status` are separate
fields. Roles below are established by the endpoint guards; no database
trigger or other status writer was found in active PHP/SQL source.

| Location / trigger | Role | From → to | Other field / side effects |
|---|---|---|---|
| `customer/customer_dashboard.php:379,727` and `customer/customer_shop.php:124,261` — checkout inserts | Authenticated customer | new → `Order Placed` | Inserts with `delivery_status='pending'`; reserves stock. Sends admin/customer notifications and optional SMS (`customer_dashboard.php:613-634`, `customer_shop.php:160-172`). |
| `customer/customer_dashboard.php:571` — bank-transfer checkout | Authenticated customer | `Order Placed` → `Awaiting payment verification` | Does not change delivery status; creates bank-transfer payment/proof records and notifies the customer. |
| `admin/orders.php:14-100` — bank-transfer review | Admin | awaiting verification → `Order Placed` (approve) or `Payment rejected` (reject) | Updates `payment_status` to paid/rejected and the bank-transfer record; notifies customer after commit. `delivery_status` is untouched. |
| `admin/orders.php:166-329` — general status action | Admin | Existing status → any allow-listed status; forward-only unless an override reason is supplied | For delivery orders, maps recognized order states to delivery states; requires an assigned driver for intermediate delivery steps, but can set `Delivered` directly. Records delivery tracking and sends customer notification/SMS; completion also sends a rating message (`admin/orders.php:258-329,350-440`). |
| `admin/deliveries.php:8-138` — dispatch/status form | Admin | Existing delivery state → any allowed state, including failure/cancellation | Maps confirmed-through-delivered and cancelled states to `status`; `pending`, `assigned`, `accepted`, and `failed` only change `delivery_status`. Requires a note when changing state and an active driver for most active stages. Adds tracking/audit records and sends status/review notifications (`admin/deliveries.php:145-205`). |
| `driver/driver_location_api.php:144-227` — accept request | Authenticated, approved driver | pending/unassigned (or same-driver legacy assignment) → `accepted`; `Order Placed` → `Driver Assigned` | Sets `driver_id`; adds tracking and customer assignment notification. |
| `driver/driver_location_api.php:250-370` — sequential delivery action | Authenticated, approved assigned driver | accepted → order confirmed → preparing → ready → picked up → out for delivery → delivered | Updates both fields at each stage. Delivered may store a proof image, sets `delivered_at`, may mark COD paid, adds tracking, and sends customer/review notifications. |
| `customer/customer_orders.php:100-160` — receipt confirmation | Authenticated owning customer | `Delivered` → `Completed` | Requires `delivery_status='delivered'`; leaves delivery state unchanged and writes tracking history. |
| `customer/customer_orders.php:300-345` — cancel eligible order | Authenticated owning customer | `In Cart`, `Order Placed`, `Order Confirmed`, or `Processing` → `Cancelled` | Restores inventory. Does not change `delivery_status` or clear `driver_id`. |
| `bank_transfer_payment_helper.php:91-146`, invoked by `admin/orders.php:11` and `customer/customer_orders.php:8` or the CLI runner | System during an admin/customer request or scheduled CLI job | `Awaiting payment verification` → `Cancelled` | Sets `payment_status='expired'`, expires payment record, restores inventory; does not change delivery state or clear a driver. |
| `delivery_status_helper.php:73-128`, invoked by `customer/customer_orders.php:20` and `customer/poll_api.php:24` | System during customer-page/poll request | `Delivered` → `Completed` after configured seven-day period | Requires `delivery_status='delivered'`; leaves delivery state unchanged and writes tracking history. |
| `admin/payments.php:4-65` | Admin | No order/delivery status transition | Updates `order_payments.status` and `customer_orders.payment_status` only. |
| `driver/driver_location_api.php:376-470` | None at runtime | Legacy SQL contains an out-for-delivery → delivered update | Both legacy actions return an error before reaching the SQL; unreachable code, not an active transition. The sequential workflow above is active. |

## Consistency and ownership notes

- Customer cancellation and bank-transfer expiry set `status='Cancelled'` but
  leave `delivery_status` and possibly `driver_id` unchanged
  (`customer/customer_orders.php:338`, `bank_transfer_payment_helper.php:115`).
  These records can appear as cancelled orders with an active-looking delivery
  state; driver request queries exclude cancelled overall statuses.
- `admin/orders.php` can advance a delivery order's overall status without a
  matching delivery update when no driver is assigned. It can also set
  `Delivered` without traversing driver milestones; unlike the sequential
  driver endpoint, this path does not require delivery proof
  (`admin/orders.php:258-329`, `driver/driver_location_api.php:250-370`).
- `admin/deliveries.php` deliberately provides an admin dispatch/override path
  for driver-owned milestones. It requires a note and writes audit history, but
  admins can set the stages directly. Whether admins should retain this
  authority is a product/role decision.
- `Completed` after delivery intentionally leaves `delivery_status='delivered'`;
  this is the receipt-completion model, not an inconsistency.
