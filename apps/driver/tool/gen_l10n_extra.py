"""
Write lib/l10n/app_localizations_{ln,sw,lua}.dart from the .arb files, in
the shape `flutter gen-l10n` writes, for environments where Flutter is not
installed. `flutter pub get` (generate: true) rewrites them the same way.

    python3 tool/build_ln_arb.py && python3 tool/gen_l10n_extra.py
"""
import json
import pathlib
import re

here = pathlib.Path(__file__).resolve().parent.parent / "lib" / "l10n"
NAMES = {"ln": ("Ln", "Lingala"), "sw": ("Sw", "Swahili"), "lua": ("Lua", "Luba-Lulua")}

en_dart = (here / "app_localizations_en.dart").read_text()
signatures = {}
for m in re.finditer(r"@override\n  String get (\w+)\s*=>", en_dart):
    signatures[m.group(1)] = None
for m in re.finditer(r"@override\n  String (\w+)\(([^)]*)\) \{", en_dart):
    signatures[m.group(1)] = m.group(2)


def lit(text, params):
    out = text.replace("\\", "\\\\").replace("'", "\\'").replace("$", "\\$").replace("\n", "\\n")
    for p in sorted(params, key=len, reverse=True):
        out = re.sub(r"\{" + p + r"\}(?=[A-Za-z0-9_])", "${" + p + "}", out)
        out = out.replace("{" + p + "}", "$" + p)
    return "'" + out + "'"


def plural(text):
    m = re.fullmatch(r"\{(\w+), plural, (.*)\}", text, re.S)
    var, body = m.group(1), m.group(2)
    forms = dict(re.findall(r"(=\d+|zero|one|two|few|many|other)\{((?:[^{}]|\{[^{}]*\})*)\}", body))
    return var, forms


KEYWORD = {"=0": "zero", "=1": "one", "=2": "two"}

for code, (suffix, name) in NAMES.items():
    arb = json.loads((here / f"app_{code}.arb").read_text())
    lines = [
        "// ignore: unused_import",
        "import 'package:intl/intl.dart' as intl;",
        "import 'app_localizations.dart';",
        "",
        "// ignore_for_file: type=lint",
        "",
        f"/// The translations for {name} (`{code}`).",
        f"class AppLocalizations{suffix} extends AppLocalizations {{",
        f"  AppLocalizations{suffix}([String locale = '{code}']) : super(locale);",
        "",
    ]
    for key, sig in signatures.items():
        value = arb[key]
        lines.append("  @override")
        if sig is None:
            lines.append(f"  String get {key} => {lit(value, [])};")
        else:
            params = [p.split()[-1] for p in sig.split(",") if p.strip()]
            if ", plural," in value:
                var, forms = plural(value)
                lines.append(f"  String {key}({sig}) {{")
                lines.append("    String _temp0 = intl.Intl.pluralLogic(")
                lines.append(f"      {var},")
                lines.append("      locale: localeName,")
                for form in sorted(forms, key=lambda f: f != "other"):
                    lines.append(f"      {KEYWORD.get(form, form)}: {lit(forms[form], params)},")
                lines.append("    );")
                lines.append("    return '$_temp0';")
                lines.append("  }")
            else:
                lines.append(f"  String {key}({sig}) {{")
                lines.append(f"    return {lit(value, params)};")
                lines.append("  }")
        lines.append("")
    lines[-1] = "}"
    (here / f"app_localizations_{code}.dart").write_text("\n".join(lines) + "\n")
    print(f"app_localizations_{code}.dart: {len(signatures)} messages")
