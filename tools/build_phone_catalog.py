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
import csv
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


def image_matches_device(brand: str, name: str, slug: str) -> bool:
    """اسم ملف الصورة لازم يمتّ للماركة والجهاز بصلة — الداتاسِت فيها صور غلط متبادلة.

    القاعدة الأساسية: الصورة المؤكدة جاية مربوطة بصفحة الجهاز نفسه (page_key)،
    فمش محتاجة تخمين. الفلتر ده بس بيمنع الحالات الشاذة (صورة جهاز تاني متبادلة).
    """
    b = re.sub(r'[^a-z0-9]', '', brand.lower())
    n = re.sub(r'[^a-z0-9]', '', name.lower())
    s = re.sub(r'[^a-z0-9]', '', slug.lower())
    if not s:
        return False
    if b and s.startswith(b[:5]):
        return True
    # بعض الأجهزة القديمة اسم صورتها مختلف خالص (ssa100b.gif لـ Samsung A100) — بنقبلها
    # لو الاسم فيها جزء من اسم الجهاز، أو لو الاسم مش تابع لماركة تانية معروفة
    if n and len(n) >= 2 and n[:4] in s:
        return True
    other = ('apple', 'samsung', 'nokia', 'huawei', 'honor', 'vivo', 'oppo', 'xiaomi',
             'motorola', 'sony', 'lenovo', 'realme', 'tecno', 'infinix', 'itel', 'asus',
             'google', 'oneplus', 'lg', 'htc', 'zte', 'alcatel', 'blackberry', 'nvidia')
    return not any(s.startswith(o) for o in other if o != b)


def page_key(url: str) -> str:
    """هوية صفحة الجهاز على GSMArena — نفس الجزء اللي قبل رقم الصفحة."""
    m = re.search(r'gsmarena\.com/([^/]+?)-\d+\.php', url or '')
    return m.group(1).lower() if m else ''


IMG_RE = re.compile(r'/vv/bigpic/([^/"\s]+?)\.(jpg|jpeg|png|gif|webp)$', re.I)


def real_image_names(dirs: list[Path] | None) -> dict[str, str]:
    """اسم ملف صورة GSMArena الحقيقي لكل صفحة جهاز: {page_key: "file.ext"}.

    GSMArena بيسمّي الصورة باسم مختلف عن صفحة الجهاز (apple_iphone_7 → apple-iphone-7r4.jpg)،
    وبعض الأجهزة القديمة صورتها .gif — فبناخد الاسم الحقيقي من أي داتاسِت فيه الصور نفسها.
    """
    out: dict[str, str] = {}
    for root in (dirs or []):
        if not root.exists():
            continue
        for f in root.glob('**/*.json'):
            if f.name in ('index.json',):
                continue
            try:
                d = json.loads(f.read_text(encoding='utf-8', errors='ignore'))
            except Exception:
                continue
            items = d if isinstance(d, list) else [d]
            for item in items:
                if not isinstance(item, dict):
                    continue
                key = page_key(str(item.get('url') or item.get('gsmarena_link') or ''))
                if not key:
                    continue
                cands = []
                if isinstance(item.get('image'), str):
                    cands.append(item['image'])
                cands += [u for u in (item.get('images') or []) if isinstance(u, str)]
                if isinstance(item.get('img_link'), str):
                    cands.append(item['img_link'])
                for u in cands:
                    m = IMG_RE.search(str(u))
                    if m:
                        out.setdefault(key, f'{m.group(1)}.{m.group(2).lower()}')
                        break
        for f in root.glob('**/*.csv'):
            try:
                rows = list(csv.DictReader(open(f, encoding='utf-8', errors='ignore')))
            except Exception:
                continue
            for r in rows:
                link = str(r.get('gsmarena_link') or r.get('url') or r.get('URL') or '')
                img = str(r.get('img_link') or r.get('image') or r.get('Model Image') or '')
                m = IMG_RE.search(img)
                if not m:
                    continue
                key = page_key(link)
                if key:
                    out.setdefault(key, f'{m.group(1)}.{m.group(2).lower()}')
                    continue
                # مفيش رابط صفحة: بنربط باسم الماركة + الموديل
                brand = str(r.get('brand') or '').strip().lower()
                name = str(r.get('title') or r.get('model_name') or r.get('Model Name') or '')
                name = clean_name(brand.title(), name) if brand else name.strip()
                if brand and name:
                    out.setdefault(f'name:{brand}|{name.lower()}', f'{m.group(1)}.{m.group(2).lower()}')
    return out


def build(source: Path, known: dict[str, str] | None = None) -> dict:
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
        real = (known or {}).get(page_key(row.get('url', '')), '')
        if not real:
            real = (known or {}).get(f'name:{brand.lower()}|{name.lower()}', '')
        if real and not image_matches_device(brand, name, real):
            real = ''
        exact = bool(real)
        ext = 'jpg'
        if exact:
            stem, _dot, real_ext = real.rpartition('.')
            final = stem
            ext = real_ext or 'jpg'
        else:
            final = clean
        out[brand].setdefault(name, {
            'img': f'https://fdn2.gsmarena.com/vv/bigpic/{final}.{ext}',
            'slug': final,
            'ext': ext,
            # الاسم المؤكد من المصدر — ده اللي بيتجرّب الأول في image.php
            **({'real': real} if exact else {}),
            'alt': slug,
        })
    return {b: dict(sorted(out[b].items(), key=lambda kv: kv[0].lower())) for b in BRANDS}


def main() -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument('--source', default='/tmp/gsm_arena-main/discovered_devices.json')
    ap.add_argument('--out', default=str(ROOT / 'database' / 'names' / 'phone_catalog.json'))
    ap.add_argument('--known', default='/tmp/img_sources',
                    help='فولدرات فيها بيانات GSMArena بأسماء الصور الحقيقية (مفصولة بفاصلة)')
    args = ap.parse_args()
    roots = [Path(p.strip()) for p in str(args.known).split(',') if p.strip()]
    known = real_image_names(roots)
    print(f'أسماء صور حقيقية: {len(known)} صفحة')
    data = build(Path(args.source), known)
    Path(args.out).write_text(json.dumps(data, ensure_ascii=False, separators=(',', ':')), encoding='utf-8')
    total = sum(len(v) for v in data.values())
    exact = sum(1 for v in data.values() for i in v.values() if i.get('real'))
    print(f'{args.out}: {total} موديل · صور مؤكدة: {exact} ({exact * 100 // max(1, total)}%)')
    for b in BRANDS:
        print(f'  {b:10s} {len(data[b])}')


if __name__ == '__main__':
    main()
