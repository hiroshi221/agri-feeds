# Live Rider Location

## Partner Applications

For an existing installation, run `db/add_partner_type.sql` and then `db/add_partner_documents.sql` once against the `agrifeeds` database. If `db/add_partner_type.sql` was already run, run only `db/add_partner_documents.sql`. Fresh installations using either `db/agrifeeds.sql` or `agrifeeds.sql` already include partner type and document fields. In Admin > Partners, use **Add Partner** to submit an application with its business name, type, representative, email, contact number, address, business permit, and applicable licenses/certifications. New applications default to pending approval. Uploaded documents are stored in `uploads/partner_documents`, denied direct public access, and viewable to admins from the partner details.

## Driver Accounts and Applications

For an existing installation, run `driver/db/add_driver_registration.sql` once after the `drivers` table exists. Fresh installations using either `db/agrifeeds.sql` or `agrifeeds.sql` already include the driver account fields. The migration preserves existing drivers as approved; new applications are created as pending and inactive.

For database-backed rider order alerts on an existing installation, run `driver/db/add_driver_presence.sql` once after `drivers` exists. Fresh installations include the `last_seen_at` field. The dashboard updates it while open; riders are considered online for 15 seconds after a successful check.

Drivers can apply and sign in at `driver/driver_portal.php`. Applications require contact and vehicle details, a driver license number, and license and valid-ID documents (PDF or image, up to 5 MB each). Uploaded documents are stored under `uploads/driver_documents` and are not publicly accessible; administrators review them in Admin > Delivery Drivers and approve or reject each application. Only approved, active riders can sign in. While a dashboard is open, it checks MySQL every three seconds and heartbeats rider presence; an unassigned delivery offer is shown only to a recently-online rider without another active job. Accepting an offer is validated and committed transactionally so a job can only be claimed once. Accepted job status is loaded from MySQL on refresh.

On the driver workspace, an assigned request must be accepted before GPS sharing starts its delivery route. The driver then starts GPS at pickup, navigates to the customer, and confirms delivery in the app.

## Local Setup

The live AgriFeeds database has the rider-link table. For another installation, run `driver/db/add_driver_location_access.sql` after the `drivers` table exists.

In Admin > Delivery Drivers, generate a rider link for an active driver and send the one-time URL to that rider. The link grants access only to that driver's location and assigned deliveries. Generate a new link to revoke the old one, or use Revoke link to disable access. Do not post rider links publicly.

The rider opens the link on their phone, chooses **Start sharing**, and grants browser location permission. GPS works on `localhost` or an HTTPS site. Dispatch can open the live map from Admin > Deliveries; customers see the map in the order details after a driver is assigned.

For rider phones outside the admin device, set `AGRIFEEDS_APP_URL` to the base address riders can reach, such as `https://agrifeeds.example.com/agrifeeds` or a reachable HTTPS LAN host. Without it, links use the address currently used by the admin browser; a `localhost` link only works on that same device.

## Firebase Realtime Database

MySQL polling is used for rider delivery-order alerts. Eligible approved riders check for unassigned orders every three seconds while their dashboard is open; acceptance is validated and committed in a database transaction. Firebase is not required for order alerts.

Rider coordinates are saved to `drivers` and `delivery_tracking`. Firebase Realtime Database remains an optional synchronization path for live location updates. Configure it only if that optional location integration is needed.

1. Create a Firebase project and enable Realtime Database.
2. In Realtime Database, copy the exact database URL shown in the console. The web app configuration snippet alone does not include this URL.
3. Enable Firebase Authentication for the project. The driver dashboard uses Firebase custom authentication tokens signed by the server; do not enable public/anonymous database access.
4. Create a service account key with access to the project's Realtime Database. Store the JSON key outside the web root and repository, for example `C:/xampp/secrets/agrifeeds-firebase-service-account.json`.
5. Set these variables for Apache, then restart Apache:

```apache
SetEnv AGRIFEEDS_FIREBASE_DATABASE_URL https://live-loc-78b67-default-rtdb.firebaseio.com
SetEnv AGRIFEEDS_FIREBASE_SERVICE_ACCOUNT_FILE C:/xampp/secrets/agrifeeds-firebase-service-account.json
SetEnv AGRIFEEDS_APP_URL https://YOUR-PUBLIC-HOST/agrifeeds
```

The database URL is also built into this project as a fallback. Set the Apache variable if you use another database instance. The service-account file variable is still required for server-side publishing and driver authentication.

6. Merge rules equivalent to these into Realtime Database Rules. Preserve any unrelated existing rules:

```json
{
  "rules": {
    "driver_order_events": {
      ".read": "auth != null && auth.token.role == 'driver'",
      ".write": false,
      ".indexOn": ["published_at"]
    }
  }
}
```

The PHP server uses the service account to publish events, and issues short-lived custom tokens only to approved drivers with a valid AgriFeeds session. Never place the service account key in this project or expose it to browser JavaScript. On the driver dashboard, **Live alerts: Firebase live alerts connected** means the realtime listener is active; otherwise the existing polling remains available.
