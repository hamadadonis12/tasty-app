#!/usr/bin/env python3
"""Regenerate lib/l10n/strings_{ln,sw,lua}.dart from l10n/translations.json.

translations.json is the master list (en, fr, ln, sw, lua per phrase) that
native speakers review. Run from apps/customer:  python3 tool/l10n_gen.py
Also writes l10n/translations.csv for spreadsheet review, and
`python3 tool/l10n_gen.py --import l10n/translations.csv` reads a reviewed
CSV back into the JSON first.
"""
import csv, json, re, sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
MASTER = ROOT / 'l10n' / 'translations.json'
LANGS = {'ln': ('lingalaStrings', 'Lingala (ln)'), 'sw': ('swahiliStrings', 'Swahili (sw)'), 'lua': ('tshilubaStrings', 'Tshiluba (lua)')}
PLACEHOLDER = re.compile(r'\{[^}]+\}')


def q(s):
    return "'" + s.replace("'", "\\'").replace('$', '\\$') + "'"


def main():
    rows = json.loads(MASTER.read_text(encoding='utf-8'))
    if len(sys.argv) == 3 and sys.argv[1] == '--import':
        by_en = {r['en']: r for r in rows}
        with open(sys.argv[2], encoding='utf-8-sig', newline='') as f:
            for line in csv.DictReader(f):
                row = by_en.get(line['English'])
                if row:
                    for code, col in (('ln', 'Lingala'), ('sw', 'Swahili'), ('lua', 'Tshiluba')):
                        if line.get(col, '').strip():
                            row[code] = line[col]
        MASTER.write_text(json.dumps(rows, ensure_ascii=False, indent=1), encoding='utf-8')

    errors = []
    for r in rows:
        want = sorted(PLACEHOLDER.findall(r['en']))
        for code in LANGS:
            if not r.get(code, '').strip():
                errors.append(f'{code} missing: {r["en"]}')
            elif sorted(PLACEHOLDER.findall(r[code])) != want:
                errors.append(f'{code} placeholders differ: {r["en"]} -> {r[code]}')
    if errors:
        print('\n'.join(errors))
        sys.exit(1)

    for code, (var, name) in LANGS.items():
        lines = [f'// {name}: every phrase of the customer app (generated from',
                 '// l10n/translations.json by tool/l10n_gen.py; edit the JSON, not this file).',
                 '//', '// Machine-drafted; to be reviewed by a native speaker before release.',
                 '// test/localization_test.dart fails if a phrase or a placeholder is missing.', '',
                 f'const {var} = <String, String>{{']
        lines += [f"  {q(r['en'])}: {q(r[code])}," for r in rows]
        lines.append('};\n')
        (ROOT / 'lib' / 'l10n' / f'strings_{code}.dart').write_text('\n'.join(lines), encoding='utf-8')

    with open(ROOT / 'l10n' / 'translations.csv', 'w', encoding='utf-8-sig', newline='') as f:
        w = csv.writer(f)
        w.writerow(['English', 'French', 'Lingala', 'Swahili', 'Tshiluba'])
        for r in rows:
            w.writerow([r['en'], r['fr'], r['ln'], r['sw'], r['lua']])
    print(f'{len(rows)} phrases, 0 missing, 0 placeholder errors')


if __name__ == '__main__':
    main()
