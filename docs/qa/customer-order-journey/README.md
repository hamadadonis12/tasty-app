# TastyLife customer app: one order, start to finish (light and dark)

A customer opens the app as a visitor, picks a restaurant and a dish, fills the bag, goes to checkout,
signs in with a code when asked, pays cash, follows the order through every state, shows the handover
code to the driver, receives the order, rates it and finds the receipt.

iPhone 17 simulator (1206 × 2622 px), customer app built from `main` at commit `d1b5c3f4`
(after PR 111, the UI audit fixes). Taken on 2026-12-25 against a local API with the seeded demo data.

The customer's steps are taps in the app. What only the restaurant, dispatch or the driver can do
(accept, cook, assign, drive, take the code) was done through their own API endpoints at that moment,
and the app picked each change up by itself.

- `light/` and `dark/`: the same 41 steps, numbered in the order they happened.
- `index.html`: open in a browser to see every step in light and dark side by side.

## The steps

| # | Step | Who acts |
|---|------|----------|
| 1 | Opening the app | Customer |
| 2 | First launch: "Help improve TastyLife?" (answered No thanks) | Customer |
| 3 | Home | Customer |
| 4 | Restaurants that deliver here | Customer |
| 5 | Restaurant page | Customer |
| 6 | The menu | Customer |
| 7 | Dish details | Customer |
| 8 | Required choice made ("Medium") | Customer |
| 9 | Added to the bag | Customer |
| 10 | The bag | Customer |
| 11 | Checkout | Customer |
| 12 | Paying cash on delivery | Customer |
| 13 | Confirm asks the visitor to sign in | Customer |
| 14 | Phone number entered | Customer |
| 15 | Code sent (simulated: shown on screen, no SMS) | Customer |
| 16 | Code typed | Customer |
| 17 | "Placing your order", with a few seconds to edit | Customer |
| 18 | Order placed | Customer |
| 19 | Tracking: waiting for the restaurant | Customer |
| 20 | Tracking: order details | Customer |
| 21 | "Get offers from TastyLife?" (asked once a customer has a delivered order; this one already had) | Customer |
| 22 | Restaurant accepted the order | Restaurant |
| 23 | Being prepared | Restaurant |
| 24 | Ready, waiting for a driver | Restaurant |
| 25 | Driver assigned | Dispatch and driver |
| 26 | Driver assigned: details | Dispatch and driver |
| 27 | Driver heading to the restaurant | Driver |
| 28 | Driver at the restaurant | Driver |
| 29 | Order picked up | Driver |
| 30 | On the way | Driver |
| 31 | On the way: details | Driver |
| 32 | Driver at your door | Driver |
| 33 | "Show my code" | Customer |
| 34 | Handover code to give the driver | Customer |
| 35 | Delivered | Driver |
| 36 | Rate your order | Customer |
| 37 | Rating filled in (5 and 5, with a comment) | Customer |
| 38 | Rating sent | Customer |
| 39 | The order in the Orders tab | Customer |
| 40 | Receipt | Customer |
| 41 | Receipt, continued | Customer |

## What the run did (log of the light run; the dark run did the same)

- The app asked (privacy-question); answered No thanks
- Home: 5 restaurants deliver here
- Opened Burger Lab
- Opened the dish
- Chose "Medium"
- Added Cheese Burger EK to the bag
- Checkout opened; cash chosen
- Signed in with the code from the screen
- Order placed; tracking says "Waiting for Burger Lab to accept your order"
- Restaurant set the order to "accepted" (BACKEND CONTROL, owner API)
- The app asked (offers-question); answered No thanks
- restaurant-accepted: "Burger Lab has accepted your order"
- Restaurant set the order to "preparing" (BACKEND CONTROL, owner API)
- being-prepared: "Burger Lab is preparing your order"
- Demo driver online in Gombe (BACKEND CONTROL, driver API)
- Restaurant set the order to "ready" (BACKEND CONTROL, owner API)
- ready-waiting-for-a-driver: "Your order is ready for its driver"
- Dispatch offered the order to the driver (BACKEND CONTROL, HTTP 201)
- Driver accepted the delivery (BACKEND CONTROL, driver API)
- driver-assigned: "A driver is on the way to the restaurant"
- Driver: "toRestaurant" (BACKEND CONTROL, driver API)
- driver-going-to-the-restaurant: the open screen had not refreshed after 30 s; opened the order again
- driver-going-to-the-restaurant: "A driver is on the way to the restaurant"
- Driver: "atRestaurant" (BACKEND CONTROL, driver API)
- driver-at-the-restaurant: "Your driver is at the restaurant"
- Driver: "pickedUp" (BACKEND CONTROL, driver API)
- order-picked-up: "Your order is on its way"
- Driver: "toCustomer" (BACKEND CONTROL, driver API)
- on-the-way: the open screen had not refreshed after 30 s; opened the order again
- on-the-way: "Your order is on its way"
- Driver: "arrived" (BACKEND CONTROL, driver API)
- driver-at-your-door: "Your driver has arrived"
- Customer showed handover code 3062
- Driver entered the code; order handed over (BACKEND CONTROL, driver API)
- delivered: "Delivered"
- Rated 5 and 5 with a comment

## Problems the runs reported

- flutter error: A RenderFlex overflowed by 12 pixels on the bottom. lib/screens/customer/home_personal_sections.dart:402 (light and dark)

This is the Home "Offers" card (UI audit PR 111 made it 128 px tall; its text needs about 140).
It is not in these screenshots, which do not scroll Home down to the Offers row. The fix is on the
branch `fix/pr111-followups`, waiting for review.

## Things to know

- Demo data: the customer is the seeded "Olivier Mbala" (+243 85 000 0003), the driver "Patrick".
- "Test location (Gombe, Kinshasa)" is the build's simulated location, as in every test build.
- The sign-in code is shown on screen because this local build has no SMS provider (labelled "Simulated").
- Dish photos show the restaurant logo: the local demo data has no dish photos.
- Maps are OpenStreetMap tiles; in dark mode the map stays light (worth a look in the design review).
