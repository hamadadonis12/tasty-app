"""
Build lib/l10n/app_{ln,sw,lua}.arb: French, with each language's
translations laid on top (lib/l10n/{ln,sw,lua}_drafts.json).

The driver app speaks five languages: English (the template), French,
Lingala, Swahili and Tshiluba. gen-l10n fills a missing key from the
template, which is English; a driver in the DRC reads French, so French is
the right fallback for a sentence not yet translated. This gives every key a
value. Re-run after editing app_fr.arb or a *_drafts.json file:

    python3 tool/build_ln_arb.py

The drafts are machine-drafted, to be reviewed by native speakers.
"""
import json
import pathlib
import re

here = pathlib.Path(__file__).resolve().parent.parent / "lib" / "l10n"
french = json.loads((here / "app_fr.arb").read_text())
english = json.loads((here / "app_en.arb").read_text())


def placeholders(text):
    return sorted(set(re.findall(r"\{(\w+)[,}]", text)))


for code in ("ln", "sw", "lua"):
    drafts = json.loads((here / f"{code}_drafts.json").read_text())
    out = {"@@locale": code}
    translated = 0
    for key, value in french.items():
        if key.startswith("@"):
            continue
        text = drafts.get(key)
        if text and placeholders(text) == placeholders(english[key]):
            out[key] = text
            translated += 1
        else:
            out[key] = value
    (here / f"app_{code}.arb").write_text(json.dumps(out, ensure_ascii=False, indent=2) + "\n")
    total = sum(1 for k in french if not k.startswith("@"))
    print(f"app_{code}.arb: {translated} of {total} translated, the rest French")
