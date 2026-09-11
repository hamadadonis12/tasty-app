# Layout harness

Development tools, not part of the default test run — they are deliberately
*not* named `*_test.dart` so `flutter test` stays fast. Run them by path.

## layout_smoke.dart

Renders every screen in the gallery catalog at 320x568, 390x844 and 1280x720,
each at 1.0x and 1.3x text scale (306 combinations), and prints one line per
combination:

```
LAYOUT|PASS|customer|smart_search|390x844@1.0|inf=0|ovf=0|total=0
```

`inf` counts "forces an infinite width/height" constraint errors, `ovf` counts
RenderFlex overflows. Unlike the original QA harness this logs each exception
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
