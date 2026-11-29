#!/usr/bin/env python3
"""
يبني ملف اكسل فيه كل أسماء الموبيلات من الشركات اللي اتطلبت، ماركة في شيت لوحدها
+ شيت فيه الكل.

المصدر: كتالوج GSMArena اللي بيتحدّث (discovered_devices.json من gsm_arena).
بيتجاهل الساعات والتابلت وباقي الأجهزة: الموبيلات بس.

Usage:
  python3 tools/build_devices_xlsx.py [--source /path/discovered_devices.json]
                                     [--out database/names/phone_models.xlsx]
"""
from __future__ import annotations

import argparse
import json
import re
import unicodedata
import zipfile
from collections import Counter
from pathlib import Path
from xml.sax.saxutils import escape

ROOT = Path(__file__).resolve().parent.parent

# الشركات اللي المستخدم طلبها بالاسم (الترتيب هو ترتيب الشيتات)
BRANDS = [
    ('Samsung', 'Samsung'),
    ('Apple', 'Apple'),
    ('Huawei', 'Huawei'),
    ('Nokia', 'Nokia'),
    ('Sony', 'Sony'),
    ('Motorola', 'Motorola'),
    ('Lenovo', 'Lenovo'),
    ('Xiaomi', 'Xiaomi'),
    ('Honor', 'Honor'),
    ('Oppo', 'Oppo'),
    ('Realme', 'Realme'),
    ('vivo', 'Vivo'),
    ('Infinix', 'Infinix'),
    ('Asus', 'Asus'),
    ('itel', 'Itel'),
]

# مش موبيلات: ساعات، تابلت، اكسسوارات، لابتوب…
NOT_A_PHONE = re.compile(
    r'\b(watch|smartwatch|band|pad|tab|tablet|book|laptop|chromebook|buds|earbuds|'
    r'matepad|matebook|vistatab|xpad|megapad|ipad|tv|monitor|router|camera|'
    r'projector|speaker|headphone|charger|console|handheld|airpods)\b',
    re.I,
)


def clean_name(brand: str, title: str) -> str:
    """'Samsung Galaxy A15' -> 'Galaxy A15' — الاسم من غير تكرار الماركة."""
    name = unicodedata.normalize('NFKC', title).strip()
    name = re.sub(r'\s+', ' ', name)
    if name.lower().startswith(brand.lower() + ' '):
        name = name[len(brand) + 1:]
    return name.strip()


def phone_only(name: str) -> bool:
    return bool(name) and not NOT_A_PHONE.search(name) and len(name) <= 70


def load(source: Path) -> dict[str, list[str]]:
    data = json.loads(source.read_text(encoding='utf-8'))
    by_brand: dict[str, set[str]] = {key: set() for key, _ in BRANDS}
    lookup = {gsm.lower(): key for key, gsm in BRANDS}
    for row in data:
        key = lookup.get(str(row.get('brand', '')).strip().lower())
        if not key:
            continue
        name = clean_name(row.get('brand', ''), row.get('title', ''))
        if phone_only(name):
            by_brand[key].add(name)
    return {k: sorted(v, key=lambda s: s.lower()) for k, v in by_brand.items()}


def col_letter(n: int) -> str:
    out = ''
    while n > 0:
        n -= 1
        out = chr(65 + n % 26) + out
        n //= 26
    return out


def sheet_xml(rows: list[list[str]]) -> str:
    """ورقة اكسل بسيطة: نص فقط، وعرض الأعمدة مضبوط، واتجاه من اليمين لليسار."""
    xml = ['<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
           '<sheetViews><sheetView workbookViewId="0" rightToLeft="1">'
           '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
           '</sheetView></sheetViews>'
           '<cols><col min="1" max="1" width="7" customWidth="1"/>'
           '<col min="2" max="2" width="34" customWidth="1"/></cols>'
           '<sheetData>']
    for r, row in enumerate(rows, start=1):
        xml.append(f'<row r="{r}">')
        for c, value in enumerate(row, start=1):
            ref = f'{col_letter(c)}{r}'
            style = ' s="1"' if r == 1 else ''
            xml.append(f'<c r="{ref}" t="inlineStr"{style}><is><t>{escape(str(value))}</t></is></c>')
        xml.append('</row>')
    xml.append('</sheetData></worksheet>')
    return ''.join(xml)


def build(out: Path, by_brand: dict[str, list[str]]) -> None:
    sheets: list[tuple[str, list[list[str]]]] = []

    # ١) شيت لكل ماركة
    for key, label in BRANDS:
        names = by_brand.get(key, [])
        rows = [['#', f'{label} — كل الموديلات'], ]
        rows += [[str(i), name] for i, name in enumerate(names, start=1)]
        sheets.append((label, rows))

    # ٢) شيت فيه الكل
    everything = [['#', 'الماركة', 'الموديل']]
    idx = 0
    for key, label in BRANDS:
        for name in by_brand.get(key, []):
            idx += 1
            everything.append([str(idx), label, name])
    sheets.append(('كل الماركات', everything))

    # ٣) ملخص
    summary = [['الماركة', 'عدد الموديلات']]
    total = 0
    for key, label in BRANDS:
        n = len(by_brand.get(key, []))
        total += n
        summary.append([label, str(n)])
    summary.append(['الإجمالي', str(total)])
    sheets.append(('ملخص', summary))

    styles = ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
              '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
              '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font>'
              '<font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
              '<fills count="2"><fill><patternFill patternType="none"/></fill>'
              '<fill><patternFill patternType="gray125"/></fill></fills>'
              '<borders count="1"><border/></borders>'
              '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
              '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
              '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
              '</styleSheet>')

    sheet_entries = ''.join(
        f'<sheet name="{escape(name[:28])}" sheetId="{i}" r:id="rId{i}"/>'
        for i, (name, _) in enumerate(sheets, start=1))
    rels = ''.join(
        f'<Relationship Id="rId{i}" '
        'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" '
        f'Target="worksheets/sheet{i}.xml"/>'
        for i in range(1, len(sheets) + 1))
    rels += ('<Relationship Id="rIdStyles" '
             'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" '
             'Target="styles.xml"/>')
    overrides = ''.join(
        f'<Override PartName="/xl/worksheets/sheet{i}.xml" '
        'ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        for i in range(1, len(sheets) + 1))

    with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as z:
        z.writestr('[Content_Types].xml',
                   '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                   '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                   '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                   '<Default Extension="xml" ContentType="application/xml"/>'
                   '<Override PartName="/xl/workbook.xml" '
                   'ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                   '<Override PartName="/xl/styles.xml" '
                   'ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                   f'{overrides}</Types>')
        z.writestr('_rels/.rels',
                   '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                   '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                   '<Relationship Id="rId1" '
                   'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" '
                   'Target="xl/workbook.xml"/></Relationships>')
        z.writestr('xl/workbook.xml',
                   '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                   '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
                   'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                   f'<sheets>{sheet_entries}</sheets></workbook>')
        z.writestr('xl/_rels/workbook.xml.rels',
                   '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                   '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                   f'{rels}</Relationships>')
        z.writestr('xl/styles.xml', styles)
        for i, (_name, rows) in enumerate(sheets, start=1):
            z.writestr(f'xl/worksheets/sheet{i}.xml', sheet_xml(rows))


def main() -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument('--source', default='/tmp/gsm_arena-main/discovered_devices.json')
    ap.add_argument('--out', default=str(ROOT / 'database' / 'names' / 'phone_models.xlsx'))
    args = ap.parse_args()

    data = load(Path(args.source))
    total = sum(len(v) for v in data.values())
    counts = Counter({k: len(v) for k, v in data.items()})
    build(Path(args.out), data)
    print(f'{args.out}: {total} موديل')
    for key, label in BRANDS:
        print(f'  {label:10s} {counts.get(key, 0)}')


if __name__ == '__main__':
    main()
