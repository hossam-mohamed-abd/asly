#!/usr/bin/env python3
"""
يبني كتالوج الأنواع اللي بيجي مع النسخة.

قبل كده كان الملف فيه ٣٥ «زجاجة» جاهزة و١٨ اسكرينة وهمية — وده اللي كان بيلخبط
الأدمن: أنواع مقفولة، ورفوف وأرقام جاهزة مش بتاعته. دلوقتي الملف بيجي بـ:
  • الأنواع (اسم + سعر) — الأدمن بيزوّد عليها زي ما يحب
  • سعر كل نوع
ومش بيجي معاه أي رقم زجاجة ولا أي اسكرينة ولا أي ربط بأجهزة.
الأجهزة بأسمائها بتتزرع من data/device_names.tsv عن طريق ensureDeviceNames().

Usage: python3 tools/build_catalog.py
"""
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parent.parent
DATA = ROOT / 'database' / 'asly_store_data.sql'

TYPES = [
    ('hd', 'HD', 'HD', 10, 'زجاج HD', 100, 45, 90),
    ('banda', 'باندا', 'Banda', 20, 'زجاج باندا', 130, 60, 117),
    ('privacy', 'برايفسي', 'Privacy', 30, 'مانع الرؤية الجانبية', 180, 90, 162),
]


def main() -> None:
    lines = [
        '-- كتالوج النسخة: الأنواع وسعرها بس.',
        '-- مفيش أرقام زجاجات ولا اسكرينات جاهزة: الأدمن بيعملهم من الشاشة.',
        '',
        'INSERT IGNORE INTO `screen_types` (`slug`, `name_ar`, `name_en`, `sort_order`, `notes`, `is_active`) VALUES',
    ]
    rows = [f"('{s}', '{ar}', '{en}', {order}, '{note}', 1)" for s, ar, en, order, note, *_ in TYPES]
    lines.append(',\n'.join(rows) + ';')
    lines.append('')
    lines.append('INSERT IGNORE INTO `screen_type_prices` (`type_slug`, `size_tier`, `sell_price`, `cost_price`, `min_sell_price`) VALUES')
    prows = [f"('{s}', 0, {sell}, {cost}, {mn})" for s, _ar, _en, _o, _n, sell, cost, mn in TYPES]
    lines.append(',\n'.join(prows) + ';')
    lines.append('')
    DATA.write_text('\n'.join(lines), encoding='utf-8')
    print(f'wrote {DATA.relative_to(ROOT)}: {len(TYPES)} types')


if __name__ == '__main__':
    main()
