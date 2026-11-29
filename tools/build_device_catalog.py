#!/usr/bin/env python3
"""
يبني قايمة أجهزة كاملة لموديول الاسكرينات.

المصدرين:
 ١) كتالوج GSMArena المسكراب (gsmarena-scraper: all_devices.json) — ٢٧٥١ جهاز
 ٢) قايمة مكتوبة بإيدينا لعائلات مش موجودة في الداتاسيت (تكنو، انفينكس، ايتل…)
النتيجة بتتضاف على database/asly_store_data.sql كـ INSERT IGNORE (آمن يتنفذ ألف مرة).
"""
import json
import os
import re
import sqlite3
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DATA = os.path.join(ROOT, 'database', 'asly_store_data.sql')

BRAND_MAP = {
    'oneplus': 'OnePlus', 'honor': 'Honor', 'realme': 'Realme', 'oppo': 'Oppo',
    'vivo': 'Vivo', 'xiaomi': 'Xiaomi', 'samsung': 'Samsung', 'apple': 'Apple',
    'google': 'Google', 'huawei': 'Huawei', 'nokia': 'Nokia', 'motorola': 'Motorola',
    'nothing': 'Nothing',
}

# ---------------------------------------------------------------- القايمة المكتوبة
MANUAL = """
Tecno|Spark 4|phone
Tecno|Spark 4 Air|phone
Tecno|Spark 5|phone
Tecno|Spark 5 Air|phone
Tecno|Spark 5 Pro|phone
Tecno|Spark 6 Air|phone
Tecno|Spark 6 Go|phone
Tecno|Spark 7|phone
Tecno|Spark 7 Pro|phone
Tecno|Spark 7P|phone
Tecno|Spark 8 (2020)|phone
Tecno|Spark 8C|phone
Tecno|Spark 8P|phone
Tecno|Spark 9|phone
Tecno|Spark 9 Pro|phone
Tecno|Spark 9T|phone
Tecno|Spark 10|phone
Tecno|Spark 10 Pro|phone
Tecno|Spark 10C|phone
Tecno|Spark 20|phone
Tecno|Spark 20 Pro|phone
Tecno|Spark 20C|phone
Tecno|Spark 20 Pro+|phone
Tecno|Spark 30|phone
Tecno|Spark 30 Pro|phone
Tecno|Spark 30C|phone
Tecno|Spark 40|phone
Tecno|Spark 40C|phone
Tecno|Spark Go 2020|phone
Tecno|Spark Go 2021|phone
Tecno|Spark Go 2023|phone
Tecno|Spark Go 2024|phone
Tecno|Camon 12|phone
Tecno|Camon 12 Air|phone
Tecno|Camon 12 Pro|phone
Tecno|Camon 15|phone
Tecno|Camon 15 Air|phone
Tecno|Camon 15 Pro|phone
Tecno|Camon 16|phone
Tecno|Camon 16 Pro|phone
Tecno|Camon 17|phone
Tecno|Camon 17P|phone
Tecno|Camon 17 Pro|phone
Tecno|Camon 18|phone
Tecno|Camon 18P|phone
Tecno|Camon 18 Pro|phone
Tecno|Camon 19|phone
Tecno|Camon 19 Pro|phone
Tecno|Camon 19 Neo|phone
Tecno|Camon 20|phone
Tecno|Camon 20 Pro|phone
Tecno|Camon 20 Pro 5G|phone
Tecno|Camon 30|phone
Tecno|Camon 30 Pro|phone
Tecno|Camon 30 5G|phone
Tecno|Camon 40|phone
Tecno|Camon 40 Pro|phone
Tecno|Pova|phone
Tecno|Pova 2|phone
Tecno|Pova 3|phone
Tecno|Pova 4|phone
Tecno|Pova 4 Pro|phone
Tecno|Pova 5|phone
Tecno|Pova 5 Pro|phone
Tecno|Pova 6|phone
Tecno|Pova 6 Pro|phone
Tecno|Pova 6 Neo|phone
Tecno|Phantom 9|phone
Tecno|Phantom X|phone
Tecno|Phantom X2|phone
Tecno|Phantom X2 Pro|phone
Tecno|Phantom V Fold|phone
Tecno|POP 4|phone
Tecno|POP 4 LTE|phone
Tecno|POP 5|phone
Tecno|POP 5 LTE|phone
Tecno|POP 6|phone
Tecno|POP 6 Go|phone
Tecno|POP 7|phone
Tecno|POP 7 Pro|phone
Tecno|POP 8|phone
Tecno|POP 8P|phone
Tecno|POP 10|phone
Tecno|POP 10C|phone
Tecno|POP 2F|phone
Tecno|POP 2 Power|phone
Tecno|POP 3|phone
Tecno|POP 3 Plus|phone
Tecno|LC7|phone
Tecno|LC8|phone
Tecno|BD4|phone
Tecno|BD5|phone
Infinix|Hot 9|phone
Infinix|Hot 9 Play|phone
Infinix|Hot 9 Pro|phone
Infinix|Hot 10|phone
Infinix|Hot 10 Lite|phone
Infinix|Hot 10 Play|phone
Infinix|Hot 10S|phone
Infinix|Hot 11|phone
Infinix|Hot 11 Play|phone
Infinix|Hot 11S|phone
Infinix|Hot 12|phone
Infinix|Hot 12 Play|phone
Infinix|Hot 12i|phone
Infinix|Hot 12 Pro|phone
Infinix|Hot 20|phone
Infinix|Hot 20i|phone
Infinix|Hot 20 Play|phone
Infinix|Hot 20S|phone
Infinix|Hot 30|phone
Infinix|Hot 30i|phone
Infinix|Hot 30 Play|phone
Infinix|Hot 30 Free Fire|phone
Infinix|Hot 40|phone
Infinix|Hot 40i|phone
Infinix|Hot 40 Pro|phone
Infinix|Hot 50|phone
Infinix|Hot 50i|phone
Infinix|Hot 50 Pro|phone
Infinix|Hot 60|phone
Infinix|Hot 60i|phone
Infinix|Note 7|phone
Infinix|Note 7 Lite|phone
Infinix|Note 8|phone
Infinix|Note 8i|phone
Infinix|Note 9|phone
Infinix|Note 10|phone
Infinix|Note 10 Lite|phone
Infinix|Note 10 Pro|phone
Infinix|Note 11|phone
Infinix|Note 11S|phone
Infinix|Note 11 Pro|phone
Infinix|Note 12|phone
Infinix|Note 12 G96|phone
Infinix|Note 12i|phone
Infinix|Note 12 Pro|phone
Infinix|Note 12 VIP|phone
Infinix|Note 30|phone
Infinix|Note 30 Pro|phone
Infinix|Note 30 5G|phone
Infinix|Note 30i|phone
Infinix|Note 40|phone
Infinix|Note 40 Pro|phone
Infinix|Note 40 Pro 5G|phone
Infinix|Note 40i|phone
Infinix|Note 50|phone
Infinix|Note 50 Pro|phone
Infinix|Note 50 Pro+|phone
Infinix|Smart 4|phone
Infinix|Smart 4 Plus|phone
Infinix|Smart 5|phone
Infinix|Smart 5 Pro|phone
Infinix|Smart 6|phone
Infinix|Smart 6 HD|phone
Infinix|Smart 6 Plus|phone
Infinix|Smart 7|phone
Infinix|Smart 7 HD|phone
Infinix|Smart 7 Plus|phone
Infinix|Smart 8|phone
Infinix|Smart 8 HD|phone
Infinix|Smart 8 Plus|phone
Infinix|Smart 9|phone
Infinix|Zero 5|phone
Infinix|Zero 6|phone
Infinix|Zero 6 Pro|phone
Infinix|Zero 8|phone
Infinix|Zero 8i|phone
Infinix|Zero 9|phone
Infinix|Zero X|phone
Infinix|Zero X Pro|phone
Infinix|Zero 20|phone
Infinix|Zero 30|phone
Infinix|Zero 30 5G|phone
Infinix|Zero 40|phone
Infinix|GT 10 Pro|phone
Infinix|GT 20 Pro|phone
Infinix|GT 30 Pro|phone
Infinix|S5|phone
Infinix|S5 Pro|phone
Itel|A56|phone
Itel|A57|phone
Itel|A58|phone
Itel|A60|phone
Itel|A61|phone
Itel|A70|phone
Itel|P36|phone
Itel|P37|phone
Itel|P38|phone
Itel|P40|phone
Itel|P55|phone
Itel|Vision 1|phone
Itel|Vision 2|phone
Itel|Vision 3|phone
Itel|Vision 5|phone
Itel|S23|phone
Itel|S25|phone
Itel|S32|phone
Itel|S33|phone
Realme|C51|phone
Realme|C53|phone
Realme|C55|phone
Realme|C61|phone
Realme|C63|phone
Realme|C65|phone
Realme|C67|phone
Realme|C71|phone
Realme|C75|phone
Realme|C75 Pro|phone
Realme|C85|phone
Realme|C85 Pro|phone
Realme|Narzo N55|phone
Realme|Narzo N61|phone
Realme|Narzo N63|phone
Realme|Narzo N65|phone
Realme|12|phone
Realme|12 Pro|phone
Realme|12 Pro+|phone
Realme|12x|phone
Realme|13|phone
Realme|13 Pro|phone
Realme|13 Pro+|phone
Realme|14|phone
Realme|14 Pro|phone
Realme|14 Pro+|phone
Realme|Note 50|phone
Realme|Note 60|phone
Realme|Note 70|phone
Realme|GT 6|phone
Realme|GT 6T|phone
Realme|GT 7|phone
Realme|GT 7 Pro|phone
Xiaomi|Redmi 13C|phone
Xiaomi|Redmi 14C|phone
Xiaomi|Redmi 15|phone
Xiaomi|Redmi 15C|phone
Xiaomi|Redmi A3|phone
Xiaomi|Redmi A3x|phone
Xiaomi|Redmi A5|phone
Xiaomi|Redmi Note 13|phone
Xiaomi|Redmi Note 13 Pro|phone
Xiaomi|Redmi Note 13 Pro+|phone
Xiaomi|Redmi Note 14|phone
Xiaomi|Redmi Note 14 Pro|phone
Xiaomi|Redmi Note 14 Pro+|phone
Xiaomi|Poco C61|phone
Xiaomi|Poco C65|phone
Xiaomi|Poco C75|phone
Xiaomi|Poco M6|phone
Xiaomi|Poco M6 Pro|phone
Xiaomi|Poco X6|phone
Xiaomi|Poco X6 Pro|phone
Xiaomi|Poco X7|phone
Xiaomi|Poco F6|phone
Xiaomi|Poco F6 Pro|phone
Xiaomi|14T|phone
Xiaomi|14T Pro|phone
Xiaomi|15|phone
Xiaomi|15 Pro|phone
Xiaomi|15 Ultra|phone
Samsung|Galaxy A05|phone
Samsung|Galaxy A05s|phone
Samsung|Galaxy A06|phone
Samsung|Galaxy A06 5G|phone
Samsung|Galaxy A07|phone
Samsung|Galaxy A16|phone
Samsung|Galaxy A16 5G|phone
Samsung|Galaxy A26|phone
Samsung|Galaxy A36|phone
Samsung|Galaxy A56|phone
Samsung|Galaxy S24|phone
Samsung|Galaxy S24+|phone
Samsung|Galaxy S24 Ultra|phone
Samsung|Galaxy S25|phone
Samsung|Galaxy S25+|phone
Samsung|Galaxy S25 Ultra|phone
Samsung|Galaxy S25 Edge|phone
Samsung|Galaxy Z Flip 6|phone
Samsung|Galaxy Z Fold 6|phone
Samsung|Galaxy Z Flip 7|phone
Samsung|Galaxy Z Fold 7|phone
Samsung|Galaxy M15|phone
Samsung|Galaxy M35|phone
Samsung|Galaxy M55|phone
Oppo|A3|phone
Oppo|A3 Pro|phone
Oppo|A5 Pro|phone
Oppo|A5x|phone
Oppo|A6|phone
Oppo|A6 Pro|phone
Oppo|A6x|phone
Oppo|A18|phone
Oppo|A40|phone
Oppo|A60|phone
Oppo|A79|phone
Oppo|A80|phone
Oppo|A83|phone
Oppo|A85|phone
Oppo|Reno 11|phone
Oppo|Reno 11F|phone
Oppo|Reno 12|phone
Oppo|Reno 12F|phone
Oppo|Reno 12 Pro|phone
Oppo|Reno 13|phone
Oppo|Reno 13 Pro|phone
Oppo|Reno 14|phone
Oppo|Reno 14 Pro|phone
Vivo|Y02|phone
Vivo|Y02s|phone
Vivo|Y03|phone
Vivo|Y16|phone
Vivo|Y17s|phone
Vivo|Y18|phone
Vivo|Y19s|phone
Vivo|Y21|phone
Vivo|Y27|phone
Vivo|Y28|phone
Vivo|Y29|phone
Vivo|Y36|phone
Vivo|Y37|phone
Vivo|Y38|phone
Vivo|Y39|phone
Vivo|V27|phone
Vivo|V29|phone
Vivo|V30|phone
Vivo|V40|phone
Vivo|V50|phone
Vivo|X100|phone
Vivo|X100 Pro|phone
Vivo|X200|phone
Vivo|X200 Pro|phone
Honor|X6a|phone
Honor|X6b|phone
Honor|X7a|phone
Honor|X7b|phone
Honor|X8|phone
Honor|X8a|phone
Honor|X8b|phone
Honor|X9a|phone
Honor|X9b|phone
Honor|Magic 6 Lite|phone
Honor|Magic 6 Pro|phone
Honor|Magic 7 Pro|phone
Honor|200|phone
Honor|200 Lite|phone
Honor|200 Pro|phone
Huawei|Nova 12|phone
Huawei|Nova 12s|phone
Huawei|Nova 13|phone
Huawei|Pura 70|phone
Huawei|Mate 60|phone
Motorola|Moto G04|phone
Motorola|Moto G24|phone
Motorola|Moto G34|phone
Motorola|Moto G54|phone
Motorola|Moto G64|phone
Motorola|Moto G85|phone
Motorola|Moto E14|phone
Motorola|Edge 50|phone
Motorola|Edge 50 Pro|phone
Nokia|C12|phone
Nokia|C22|phone
Nokia|C32|phone
Nokia|G11|phone
Nokia|G21|phone
Nokia|G22|phone
Nokia|G42|phone
Nokia|X30|phone
OnePlus|Nord CE 4|phone
OnePlus|Nord CE 4 Lite|phone
OnePlus|Nord 4|phone
OnePlus|12|phone
OnePlus|12R|phone
OnePlus|13|phone
OnePlus|13R|phone
Apple|iPhone 15|phone
Apple|iPhone 15 Plus|phone
Apple|iPhone 15 Pro|phone
Apple|iPhone 15 Pro Max|phone
Apple|iPhone 16|phone
Apple|iPhone 16 Plus|phone
Apple|iPhone 16 Pro|phone
Apple|iPhone 16 Pro Max|phone
Apple|iPhone 16e|phone
Apple|iPhone 17|phone
Apple|iPhone 17 Pro|phone
Apple|iPhone 17 Pro Max|phone
Apple|iPhone Air|phone
Apple|iPad 10.9 (2022)|tablet
Apple|iPad Air 11 (2024)|tablet
Apple|iPad Pro 11 (2024)|tablet
Xiaomi|Pad 6|tablet
Xiaomi|Redmi Pad SE|tablet
Samsung|Galaxy Tab A9|tablet
Samsung|Galaxy Tab A9+|tablet
Samsung|Galaxy Tab S9 FE|tablet
Lenovo|Tab M11|tablet
Lenovo|Tab P12|tablet
Tecno|Megapad 10|tablet
Infinix|XPad|tablet
Honor|Pad X8a|tablet
Honor|Pad X9|tablet
"""


def norm(s: str) -> str:
    return re.sub(r'\s+', ' ', s).strip()


def main() -> int:
    gsm_path = sys.argv[1] if len(sys.argv) > 1 else '/tmp/gsmx/gsmarena-scraper-main/all_devices.json'
    existing = set()
    db = os.environ.get('ASLY_SQLITE', '/tmp/fresh.sqlite')
    if os.path.isfile(db):
        c = sqlite3.connect(db)
        existing = {(b.strip().lower(), m.strip().lower()) for b, m in c.execute('select brand, model_name from device_models')}

    rows = []
    if os.path.isfile(gsm_path):
        for d in json.load(open(gsm_path, encoding='utf-8')):
            brand = BRAND_MAP.get(str(d.get('brand', '')).strip().lower(), norm(str(d.get('brand', ''))))
            name = norm(str(d.get('name', '')))
            if brand and name:
                rows.append((brand, name, 'phone'))

    for line in MANUAL.strip().splitlines():
        parts = line.split('|')
        if len(parts) == 3:
            rows.append((norm(parts[0]), norm(parts[1]), parts[2]))

    seen = set(existing)
    out = []
    for brand, name, kind in rows:
        key = (brand.lower(), name.lower())
        if key in seen:
            continue
        seen.add(key)
        out.append((brand, name, kind))

    print('new rows:', len(out), '| total catalog:', len(seen))
    if not out:
        return 0

    def esc(v: str) -> str:
        return v.replace('\\', '\\\\').replace("'", "''")

    chunk = 120
    lines = ["-- كتالوج الأجهزة الموسّع (سكراب GSMArena + عائلات تكنو/انفينكس/ايتل) — INSERT IGNORE، آمن يتنفذ ألف مرة", ""]
    for i in range(0, len(out), chunk):
        part = out[i:i + chunk]
        vals = ",\n".join(
            f"('{esc(b)}', '{esc(n)}', NULL, NULL, NULL, NULL, '{k}', 1)" for b, n, k in part
        )
        lines.append('INSERT IGNORE INTO `device_models` (`brand`, `model_name`, `model_name_ar`, `screen_inch`, `width_mm`, `height_mm`, `device_kind`, `is_active`) VALUES')
        lines.append(vals + ';')
        lines.append('')
    with open(DATA, 'a', encoding='utf-8') as fh:
        fh.write('\n'.join(lines) + '\n')
    print('appended to', DATA)
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
