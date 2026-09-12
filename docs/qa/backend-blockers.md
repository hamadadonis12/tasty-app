# Backend blockers

Deliberately **not** addressed in the frontend stabilization passes. Each is a
release blocker that cannot be closed from the client.

## 1. Orders are not synchronized

`ApiService.saveOrderToDatabase` has its HTTP call commented out; it sleeps
400ms and returns `true`. The Laravel project exposes only its default web
route. An order placed in the customer app never reaches the restaurant,
driver or admin surfaces.

Needed: order/auth/payment API contracts and a database state machine;
**idempotent** order creation (the client now guards duplicate taps locally,
which is not a substitute); one order id and event stream shared by all four
surfaces; a cross-app integration test proving one order travels
customer -> restaurant -> driver -> delivered -> history/admin.

## 2. OTP is not verification

`login_verification_screen.dart` signs the user in when
`_otpCtrl.text.length == 6`. Any six digits work and nothing is sent.

Needed: real OTP lifecycle, delivery, expiry, rate limits and server-side
sessions.

## 3. Payments are labels

Orange Money, Airtel Money, card and cash are selectable labels. Checkout
authorizes nothing and confirms nothing.

Needed: payment provider flows, webhooks, and reconciliation against the
charged currency.

## 4. Delivery PIN is demo-only and insecure

The driver app compares the entered code against a constant on the device
(`_demoHandoverCode`). Anyone who reads the binary can complete a delivery.
The UI no longer displays the expected code, which removes the most obvious
leak but does **not** make the check secure.

Needed: server-generated one-time handoff codes, server-side validation, an
attempt limit, and an audit trail. The driver app must never receive the
expected value.

## 5. Dispatch

Driver assignment is hard-coded. H3-based dispatch, driver supply/demand and
reassignment are a separate planned phase.

v1 architecture note: Tasty drivers only, managed by the Tasty admin portal.
Restaurant owners see the assigned driver, delivery status, ETA and contact
controls for their own orders — nothing more.

## 6. KYC

Driver KYC is hard-coded as approved. Status must come from the backend.
