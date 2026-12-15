# Xendit Payment Gateway

The marketplace uses Xendit's hosted Payment Sessions checkout in `PAYMENT_LINK` mode. Listing prices and order totals are calculated by Laravel from database records; the browser never submits the amount to charge. An order is marked paid only after Laravel authenticates the webhook and verifies the session with Xendit.

## Local project demo

Local development defaults to `MARKETPLACE_CHECKOUT_MODE=demo`. The cart offers GCash, Maya, and cash at a campus meetup as simulated choices. Completing checkout records a `simulated` order and updates inventory, but does not contact Xendit or collect money. This mode needs no public URL or Xendit credentials.

To use the real Xendit flow after deploying or setting up public HTTPS URLs, set `MARKETPLACE_CHECKOUT_MODE=xendit` in `backend/.env`, then clear Laravel's config cache and restart the API.

## Configure credentials

1. In the Xendit Dashboard, use the test-mode secret API key and configure a webhook callback token.
   Enable the test payment methods you want to exercise in the Dashboard as well.
2. Put both values in `backend/.env` (never in a frontend environment file):

   ```dotenv
   XENDIT_SECRET_KEY=
   XENDIT_CALLBACK_TOKEN=
   XENDIT_API_URL=https://api.xendit.co
   XENDIT_COUNTRY=PH
   XENDIT_CURRENCY=PHP
   ```

3. Keep `XENDIT_SECRET_KEY` and `XENDIT_CALLBACK_TOKEN` private. Do not commit `backend/.env` or paste either value into chat, screenshots, or terminal commands.
4. Run `php artisan config:clear` in `backend/` after changing local environment values.
5. Apply the new database tables with `php artisan migrate`. If starter roles or categories are missing, seed them from `backend/`:

   ```powershell
   php artisan db:seed --class=RoleSeeder
   php artisan db:seed --class=CategorySeeder
   ```

## Webhook setup

Xendit cannot deliver callbacks to a `localhost` URL. For local testing, expose the Laravel server with a trusted HTTPS tunnel, then configure the Xendit callback URL as:

```text
https://<your-public-https-host>/api/webhooks/xendit
```

Subscribe to `payment_session.completed` and `payment_session.expired`. Copy the matching callback token from the Dashboard into `XENDIT_CALLBACK_TOKEN`. Keep the tunnel open while testing and do not expose the Xendit secret key through the tunnel or frontend.

Laravel checks `x-callback-token`, correlates the event's payment session ID to the session created for that order, and checks reference, amount, currency, session type, and status when those fields are included in the callback. It responds without making a second network request to Xendit. Repeated notifications do not mark an order twice or release reserved inventory more than once. A browser return URL is only for navigation; it is not proof of payment. On a success return or manual status refresh, Laravel independently fetches the session from Xendit before updating the order; this also supports local testing when a webhook tunnel is unavailable.

On an Xendit cancellation return, Laravel fetches the session and cancels it server-to-server before releasing inventory. Cart rows are preserved until payment succeeds; they are removed after the verified completion webhook. A new checkout is blocked while an order is pending. Xendit warns that a payment can still arrive after session cancellation, so keep the webhook reachable and investigate Laravel's warning if a completion arrives after inventory was released.

## Try the marketplace flow

1. Start the Laravel API and Next.js frontend as usual.
2. Sign in with a student account and open **Marketplace**.
3. To sell, choose **Become a seller**, then publish a listing with its PHP price, available quantity, and optional item image. Manage your listings in **Your listings**; removing a listing marks it inactive and preserves past orders.
4. In demo mode, choose a simulated payment method and complete checkout. No real payment is made.
5. In Xendit mode, add an item to the cart and choose **Checkout** to open Xendit. Complete a test payment; the order remains pending until the verified webhook reaches Laravel.

The API persists the cart, order, item price snapshots, selected demo payment method or Xendit session ID, and order status. Orders use `pending`, `paid`, `expired`, `cancelled`, `failed`, and `simulated` states. Hosted Xendit sessions do not include app success or cancel return URLs, so Xendit's own result page remains visible; open the local order page separately to verify its status with Xendit. Expired or verified-cancelled Xendit sessions release reserved listing quantity. Payment credentials are not required to run the automated tests; Xendit requests are mocked there.
