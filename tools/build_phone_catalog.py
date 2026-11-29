#!/usr/bin/env python3
"""
يبني كتالوج الأجهزة اللي جوه المشروع: database/names/phone_catalog.json

  {brand: {model: {img: "https://fdn2.gsmarena.com/vv/bigpic/<slug>.jpg",
                   slug: "<slug>"}}}

الصورة بتتخزن كـ URL (نفس مسار GSMArena) — كده الكتالوج خفيف، والصورة بتتحمّل
في المتصفح مرة واحدة وبتتخزن في الكاش. لو حد عايز الصور جوّه المشروع يشغّل
tools/fetch_device_images.php (بيحمّل الصور جوّه المشروع لو حبيت).

المصدر: discovered_devices.json (كتالوج GSMArena اللي بيتحدّث) — الموبيلات بس.

Usage: python3 tools/build_phone_catalog.py [--source ...] [--out ...]
"""
from __future__ import annotations

import argparse
import json
import re
import unicodedata
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent

# الماركات اللي بتتباع عندنا — الـ١٥ اللي في ملف الاكسل + Tecno/OnePlus/Google
BRANDS = ['Samsung', 'Apple', 'Huawei', 'Nokia', 'Sony', 'Motorola', 'Lenovo',
          'Xiaomi', 'Honor', 'Oppo', 'Realme', 'Vivo', 'Infinix', 'Asus', 'Itel',
          'Tecno', 'OnePlus', 'Google']

NOT_A_PHONE = re.compile(
    r'\b(watch|smartwatch|band|pad|tab|tablet|book|laptop|chromebook|buds|earbuds|'
    r'matepad|matebook|vistatab|xpad|megapad|ipad|tv|monitor|router|camera|'
    r'projector|speaker|headphone|charger|console|handheld|airpods)\b', re.I)


def clean_name(brand: str, title: str) -> str:
    name = unicodedata.normalize('NFKC', title).strip()
    name = re.sub(r'\s+', ' ', name)
    if name.lower().startswith(brand.lower() + ' '):
        name = name[len(brand) + 1:]
    return name.strip()


def slug_of(url: str) -> str | None:
    m = re.search(r'/([^/]+)-\d+\.php$', url)
    return m.group(1) if m else None


# رموز مش بتنفع في اسم ملف صورة على السيرفر: بيتحوّل اللي ليها معنى وخلاص
PLUS = 'plus'


def fix_parens(slug: str) -> str:
    """GSMArena بيحطّ الأقواس حرفيًا في اللينك (samsung_ch@t_220) — السيرفر مش بيقبلها.

    البديل اللي بيشتغل: بنشيل القوس ونسيب اللي جواه كلمة لوحده، يعني
    (5g) → 5g و (2017) → 2017. و + → plus و @ → a.
    """
    s = slug
    s = s.replace('+', f' {PLUS} ')
    s = s.replace('@', 'a')
    s = s.replace('(', ' ').replace(')', ' ')
    s = s.replace('&', ' and ')
    # أي رمز تاني مش من حروف/أرقام/شرطة/نقطة يتحوّل لمسافة
    s = re.sub(r'[^A-Za-z0-9._-]+', ' ', s)
    s = s.replace('_', ' ')          # الشرطة السفلية مش مضمونة على كل السيرفرات
    s = re.sub(r'\s+', '-', s.strip())
    s = re.sub(r'-{2,}', '-', s)
    return s.strip('-').lower()


def build(source: Path) -> dict:
    rows = json.loads(source.read_text(encoding='utf-8'))
    wanted = {b.lower(): b for b in BRANDS}
    out: dict[str, dict[str, dict]] = {b: {} for b in BRANDS}
    for row in rows:
        brand = wanted.get(str(row.get('brand', '')).strip().lower())
        if not brand:
            continue
        name = clean_name(row.get('brand', ''), row.get('title', ''))
        slug = slug_of(row.get('url', ''))
        if not name or not slug or NOT_A_PHONE.search(name) or len(name) > 70:
            continue
        clean = fix_parens(slug)
        if not clean:
            continue
        out[brand].setdefault(name, {
            'img': f'https://fdn2.gsmarena.com/vv/bigpic/{clean}.jpg',
            'slug': clean,
            # اسم الملف الأصلي على GSMArena — بنجرّبه لو الأول مافتحش
            'alt': slug,
        })
    return {b: dict(sorted(out[b].items(), key=lambda kv: kv[0].lower())) for b in BRANDS}


def main() -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument('--source', default='/tmp/gsm_arena-main/discovered_devices.json')
    ap.add_argument('--out', default=str(ROOT / 'database' / 'names' / 'phone_catalog.json'))
    args = ap.parse_args()
    data = build(Path(args.source))
    Path(args.out).write_text(json.dumps(data, ensure_ascii=False, separators=(',', ':')), encoding='utf-8')
    total = sum(len(v) for v in data.values())
    print(f'{args.out}: {total} موديل')
    for b in BRANDS:
        print(f'  {b:10s} {len(data[b])}')


if __name__ == '__main__':
    main()
