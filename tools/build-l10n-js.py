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
import re
import sys
from pathlib import Path

APP = 'bookcheck'
L10N = Path(__file__).resolve().parent.parent / 'l10n'
LANGS = ['en', 'de', 'da', 'es', 'fr', 'it', 'nb', 'nl', 'pl', 'pt', 'pt_BR',
         'ru', 'sv', 'tr', 'zh_CN', 'zh_TW']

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
    '%n book selected': '%n books selected',
    '%n page': '%n pages',
}
# Singular/plural values are pulled from each locale's own .json. Locales with
# nplurals=3 additionally need the middle ("few") form, which has no msgid —
# authored here only.
PLURAL_EXTRA = {
    'pl': {
        '%n book': '%n książki',
        '%n day': '%n dni',
        '%n book finished': '%n książki przeczytane',
        '%n rule': '%n reguły',
        '%n entry': '%n wpisy',
        '%n book matches': '%n książki pasują',
        '%n book selected': '%n książki wybrane',
        '%n page': '%n strony',
    },
    'ru': {
        '%n book': '%n книги',
        '%n day': '%n дня',
        '%n book finished': '%n книги прочитаны',
        '%n rule': '%n правила',
        '%n entry': '%n записи',
        '%n book matches': '%n книги подходят',
        '%n book selected': 'Выбрано %n книги',
        '%n page': '%n страницы',
    },
}


def nplurals(lang: str, data: dict) -> int:
    header = data.get('pluralForm', '')
    match = re.search(r'nplurals=(\d+)', header)
    return int(match.group(1)) if match else 2


def plural_forms(lang: str, data: dict, singular: str, plural: str) -> list:
    translations = data['translations']
    forms = [translations[singular], translations[plural]]
    extra = PLURAL_EXTRA.get(lang, {}).get(singular)
    if extra is not None:
        forms.insert(1, extra)
    return forms[:nplurals(lang, data)]


def bundle(lang: str) -> str:
    data = json.loads((L10N / f'{lang}.json').read_text(encoding='utf-8'))
    translations = data['translations']
    entries: dict[str, object] = {}
    for key in sorted(translations):
        entries[key] = translations[key]
    for singular, plural in PLURAL_PAIRS.items():
        if singular in translations:
            entries[f'_{singular}_::_{plural}_'] = plural_forms(lang, data, singular, plural)
    lines = []
    for key in sorted(entries):
        value = entries[key]
        lines.append('\t' + json.dumps(key, ensure_ascii=False) + ' : ' + json.dumps(value, ensure_ascii=False))
    body = ',\n'.join(lines)
    return (
        'OC.L10N.register(\n'
        f'\t"{APP}",\n'
        '\t{\n' + body + '\n\t},\n'
        f'\t"{data.get("pluralForm", "nplurals=2; plural=(n != 1);")}"\n'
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
