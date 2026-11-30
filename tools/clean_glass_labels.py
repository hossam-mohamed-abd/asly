#!/usr/bin/env python3
"""
بيصلّح أسماء أرقام الزجاج في database/asly_store_data.sql.

المشكلة: أسماء الزجاج كانت جاية من شيت المورد — «ZEUS A15 (6.52-inch)» و«Supplier group A11» —
والكود كان بيعرض الاسم ده كأنه اسم جهاز. الاسم الجديد بيتاخد من الأجهزة الحقيقية اللي على الرقم:
  • رقم عليه أجهزة  → «Samsung Galaxy A15 · Oppo A15 · Infinix Hot 10i» (أول ٣ + العدد)
  • رقم عليه جهاز واحد → اسمه
  • رقم فاضي       → «رقم N — فاضي» (والأدمن يسمّيه براحته)
الاسم القديم بيتحفظ في notes كمرجع للمورد، مش بيتعرض في أي مكان.
"""
import re
import os
import sqlite3

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DB = os.environ.get('ASLY_SQLITE', '/tmp/final4.sqlite')

LEGACY = re.compile(r'^(ZEUS|Supplier group|ZEUS /|ASLY)', re.I)


def device_name(row):
    brand, model = row
    return f"{brand} {model}".strip()


def summary(devices):
    if not devices:
        return ''
    if len(devices) == 1:
        return devices[0]
    head = ' · '.join(devices[:3])
    rest = len(devices) - 3
    return f"{head} +{rest}" if rest else head


def main():
    if not os.path.isfile(DB):
        print('no db at', DB)
        return 1
    con = sqlite3.connect(DB)
    rows = con.execute('SELECT glass_no, label, notes FROM screen_glasses ORDER BY glass_no').fetchall()
    plan = []
    for no, label, notes in rows:
        devices = [device_name(r) for r in con.execute(
            'SELECT d.brand, d.model_name FROM device_glass_map m '
            'JOIN device_models d ON d.id = m.device_id WHERE m.glass_no = ? '
            'ORDER BY d.brand, d.model_name', (no,))]
        new_label = summary(devices) if devices else f'رقم {no} — فاضي'
        note = notes or ''
        if LEGACY.match(label or ''):
            note = (f'اسم المورد: {label}').strip() if not note.startswith('اسم المورد') else note
        plan.append((no, label, new_label, note))

    changed = [p for p in plan if p[1] != p[2]]
    print(f'{len(plan)} glass numbers | {len(changed)} rename')
    for no, old, new, _ in changed[:8]:
        print(f'  #{no}: {old!r} -> {new!r}')

    sql = os.path.join(ROOT, 'database', 'asly_store_data.sql')
    raw = open(sql, encoding='utf-8').read()
    start = raw.index("INSERT IGNORE INTO `screen_glasses`")
    end = raw.index(';', raw.index('VALUES', start)) + 1
    def esc(v):
        return v.replace("'", "''")
    vals = []
    for no, old, new, note in plan:
        vals.append(f"({no}, '{esc(new)}', NULL, NULL, NULL, '{esc(note)}', 1)")
    stmt = ("INSERT IGNORE INTO `screen_glasses` (`glass_no`, `label`, `width_mm`, `height_mm`, `diag_inch`, `notes`, `is_active`) VALUES "
            + ', '.join(vals) + ';')
    raw = raw[:start] + stmt + raw[end:]
    # the glass links used to join on the ZEUS label: join on the number instead
    # the glass links used to join on the supplier label: join on the glass number instead
    labels = {str(no): label for no, label, _new, _n in plan}
    def fix_link(m):
        old_label = m.group(1)
        for no, label, _new, _n in plan:
            if label == old_label:
                return f"JOIN `screen_glasses` g ON g.`glass_no` = {no}"
        return m.group(0)
    raw = re.sub(r"JOIN `screen_glasses` g ON g\.`label` = '([^']*)'", fix_link, raw)
    open(sql, 'w', encoding='utf-8').write(raw)
    print('updated', sql)
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
