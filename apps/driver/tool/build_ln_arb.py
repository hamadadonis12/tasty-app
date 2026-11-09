"""
Build lib/l10n/app_ln.arb: French, with the Lingala drafts laid on top.

gen-l10n fills a missing key from the template, which is English. A Lingala
speaker in Kinshasa reads French, so French is the right fallback; this makes
it so by giving every key a value. Re-run after editing app_fr.arb or
ln_drafts.json:

    python3 tool/build_ln_arb.py
"""
import json
import pathlib

here = pathlib.Path(__file__).resolve().parent.parent / "lib" / "l10n"
french = json.loads((here / "app_fr.arb").read_text())
drafts = json.loads((here / "ln_drafts.json").read_text())

lingala = {"@@locale": "ln"}
for key, value in french.items():
    if key.startswith("@"):
        continue
    lingala[key] = drafts.get(key, value)

(here / "app_ln.arb").write_text(json.dumps(lingala, ensure_ascii=False, indent=2) + "\n")
print(f"app_ln.arb: {sum(1 for k in drafts if not k.startswith('@'))} Lingala, the rest French")
