# Customer regression check — 2026-09-23

Run against the `driver-backend-portals-demo` branch, to answer one question:
**do the external Customer commits on this branch change the approved Customer
baseline?**

**They do not.** Details below.

## The external commits

Five Customer commits landed on this branch during backend work. They were not
made by the backend effort and have not been modified, reordered or squashed.

| Commit | Subject |
|---|---|
| `c9399a8` | fix(customer): menu category jumps, Order History back button, saved addresses |
| `204aa8f` | refactor(customer): lead restaurant cards with the official logo |
| `3987888` | feat(customer): let the customer choose the restaurant list layout |
| `1104187` | feat(customer): share the layout switch with Explore, logo leads the detail header |
| `2621938` | build(customer): set build number 4 for the internal TestFlight build |

`c9399a8` fixes three things found on the simulator: a lazy `ListView` meant
`Scrollable.ensureVisible` silently did nothing for a menu section outside the
viewport; `automaticallyImplyLeading: false` removed the back button from Order
History on both the routes it serves; and `AppState` held one saved address
where it should have held a list. The rest are presentation changes and a build
number.

## Results

| Check | Branch baseline (`1add084`) | Now | Verdict |
|---|---|---|---|
| `flutter test` | 117 passed, exit 0 | **142 passed, exit 0** | +25 tests, no failures |
| `flutter analyze` | 76 issues | **76 issues** | unchanged |
| Layout matrix (`test/harness/layout_smoke.dart`) | **+610 −95** | **+610 −95** | byte-for-byte identical |

The matrix was run at both commits, the baseline in a detached worktree, so
the comparison is of the same harness against two trees rather than of two
recollections.

## Two things worth knowing about the matrix

**The 95 failures are not customer screens.** Every one is a gallery mock:
admin, driver or restaurant. No line of the failure output mentions a customer
screen. They split into two kinds:

- **54 are intentional device gates.** The admin and Kitchen OS mocks show a
  supported-width message below 900px, which is correct behaviour being scored
  as a failure by the harness.
- **The rest are real overflows in gallery mocks** — `driver_dashboard_fleet_one`
  overflows twice at 320px, for instance. These are the placeholder screens the
  Driver app and the two portals replace, so they are being rebuilt rather than
  patched.

**The freeze document's "450/450" is stale.** The harness now reports 705
cases, not 450, because the screen catalogue has grown since that figure was
recorded. The number was already out of date at `1add084`; it is not a
regression, but it should not be quoted as current.

**The matrix does not run under `flutter test`.** `layout_smoke.dart` is not
named `*_test.dart`, so the default run skips it and reports 142 passing while
95 matrix cases fail. Anyone reading a green `flutter test` as "the matrix
passes" is reading it wrong. CI runs `flutter analyze` and `flutter test` for
the Customer app; the matrix needs invoking by path.

## Conclusion

The approved Customer baseline is intact: the same analyzer count, the same
matrix result, and 25 more passing tests than when this branch started. No
Customer file was modified by the backend work, and no Customer commit was
altered.
