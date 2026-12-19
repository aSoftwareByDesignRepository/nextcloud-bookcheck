#!/usr/bin/env python3
"""Generate the JS translation bundles (l10n/<lang>.js) from the JSON catalogs.

Nextcloud's server-side `$l->t()` reads the JSON catalogs, but `window.t()` /
`window.n()` in the browser read `OC.L10N` bundles that only exist as JS.
Without this step the German UI silently renders English on every JS-driven
string, and plurals never resolve.

Usage:
  python3 tools/build-l10n-js.py          # write l10n/*.js
  python3 tools/build-l10n-js.py --check  # fail if the bundles are stale
"""
from __future__ import annotations

import json
import sys
from pathlib import Path

APP = 'bookcheck'
L10N = Path(__file__).resolve().parent.parent / 'l10n'
LANGS = ['en', 'de']

# English singular → plural msgid pairs used through window.n(). The JS bundle
# stores them under Nextcloud's combined key `_singular_::_plural_` with an
# array of localized forms.
PLURAL_PAIRS = {
    '%n book': '%n books',
    '%n day': '%n days',
    '%n book finished': '%n books finished',
    '%n rule': '%n rules',
    '%n entry': '%n entries',
    '%n book matches': '%n books match',
    '%n page': '%n pages',
}
# German forms for one/other (German plural rule: n != 1).
DE_PLURALS = {
    '%n book': ['%n Buch', '%n Bücher'],
    '%n day': ['%n Tag', '%n Tage'],
    '%n book finished': ['%n Buch beendet', '%n Bücher beendet'],
    '%n rule': ['%n Regel', '%n Regeln'],
    '%n entry': ['%n Eintrag', '%n Einträge'],
    '%n book matches': ['%n Buch passt', '%n Bücher passen'],
    '%n page': ['%n Seite', '%n Seiten'],
}
# Nextcloud plural formula per language (same one/other rule for en and de).
PLURAL_FORMULA = 'nplurals=2; plural=(n != 1);'


def bundle(lang: str) -> str:
    data = json.loads((L10N / f'{lang}.json').read_text(encoding='utf-8'))
    translations = data['translations']
    entries: dict[str, object] = {}
    for key in sorted(translations):
        entries[key] = translations[key]
    if lang == 'de':
        for singular, plural in PLURAL_PAIRS.items():
            if singular in translations:
                entries[f'_{singular}_::_{plural}_'] = DE_PLURALS[singular]
    lines = []
    for key in sorted(entries):
        value = entries[key]
        lines.append('\t' + json.dumps(key, ensure_ascii=False) + ' : ' + json.dumps(value, ensure_ascii=False))
    body = ',\n'.join(lines)
    return (
        'OC.L10N.register(\n'
        f'\t"{APP}",\n'
        '\t{\n' + body + '\n\t},\n'
        f'\t"{PLURAL_FORMULA}"\n'
        ');\n'
    )


def main() -> int:
    check = '--check' in sys.argv
    stale = []
    for lang in LANGS:
        target = L10N / f'{lang}.js'
        content = bundle(lang)
        if check:
            if not target.is_file() or target.read_text(encoding='utf-8') != content:
                stale.append(target.name)
        else:
            target.write_text(content, encoding='utf-8')
            print(f'wrote {target}')
    if check and stale:
        print('stale JS bundles: ' + ', '.join(stale) + ' (run tools/build-l10n-js.py)')
        return 1
    if check:
        print('l10n JS bundles are in sync')
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
