# Layout harness

Development tools, not part of the default test run — they are deliberately
*not* named `*_test.dart`, so `flutter test` stays fast (~5s) and green while
this harness is red. Run them by path.

## This command is intentionally red

`layout_smoke.dart` **asserts**; it does not merely report. Any supported
production screen that raises a layout exception fails the run, as does a
`GATED_BROKEN` device gate. It therefore **exits non-zero today, by design**,
and will keep doing so until the production matrix is clean.

Do not wire it into CI as a required gate yet — it would block every build.
Wire it up once the matrix reaches zero failures; until then run it manually
to measure progress. It was previously print-only, which meant a matrix with
239 failures still exited 0 and reported "All tests passed".

## layout_smoke.dart

Renders every screen in the gallery catalog at 320x568, 390x844 and 1280x720,
each at 1.0x and 1.3x text scale (306 combinations), and prints one line per
combination:

```
LAYOUT|PASS|customer|smart_search|390x844@1.0|inf=0|ovf=0|total=0
```

`inf` counts "forces an infinite width/height" constraint errors, `ovf` counts
RenderFlex overflows. The four statuses are:

| Status | Meaning |
|---|---|
| `PASS` | Supported screen, no exceptions. |
| `FAIL` | Supported screen with exceptions — **fails the run**. |
| `GATED` | Admin/Kitchen OS below 900px correctly showing the supported-device screen, no exceptions. Expected, not a failure. |
| `GATED_BROKEN` | The device screen itself raised exceptions — **fails the run**. |

Coverage is 320/390/900/1024/1280 at 1.0x, 1.3x and 2.0x text scale, over the
production catalog only (`productionScreens` excludes the developer-only
design-system and project-overview showcases). Unlike the original QA harness this logs each exception
individually rather than Flutter's collapsed "Multiple exceptions (N)" summary,
which is what hid the shared button-theme root cause.

```bash
flutter test test/harness/layout_smoke.dart 2>&1 | grep '^LAYOUT|' > /tmp/layout.txt
awk -F'|' '{print $2}' /tmp/layout.txt | sort | uniq -c        # pass/fail totals
awk -F'|' '$2=="FAIL"{print $4}' /tmp/layout.txt | sort | uniq -c | sort -rn
```

## diagnose_screen.dart

Full error text — including the offending widget and its source location — for
one screen at one size.

```bash
flutter test test/harness/diagnose_screen.dart \
  --dart-define=slug=checkout_payment --dart-define=w=320 --dart-define=h=568
```
