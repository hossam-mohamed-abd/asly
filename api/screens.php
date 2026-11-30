<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/device_images.php';

$user = requireLoginApi();
$pdo = Database::getConnection();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = trim((string)($_GET['action'] ?? $_POST['action'] ?? 'list'));
$en = isEn();
$isAdmin = ($user['role'] ?? '') === 'admin';
$GLOBALS['ASLY_IS_ADMIN'] = $isAdmin;
$GLOBALS['ASLY_PDO'] = $pdo;
$writeActions = ['save', 'adjust', 'delete', 'move', 'save_model', 'save_type', 'delete_type', 'link_devices', 'unlink_device', 'save_size', 'add_existing_size', 'delete_size',
    'save_glass', 'delete_glass', 'assign_glass', 'unassign_glass', 'link_glass_screen',
    'set_qty', 'set_shelf', 'rename_glass', 'merge_glass', 'delete_device', 'save_device', 'device_drawer'];
if (in_array($action, $writeActions, true)) {
    requireAdminApi();
}

/* ------------------------------------------------------- glass numbers ("رقم الزجاجة") */

/** one glass number with everything attached to it */
function glassDetail(PDO $pdo, int $glassNo): ?array
{
    $st = $pdo->prepare('SELECT * FROM screen_glasses WHERE glass_no = ? LIMIT 1');
    $st->execute([$glassNo]);
    $g = $st->fetch();
    if (!$g) {
        return null;
    }
    // رف الزجاجة: الأجهزة اللي عليها بتتاخد من نفس الرف
    $g['shelf_code'] = trim((string)($g['shelf_code'] ?? ''));
    $g['drawer_label'] = trim((string)($g['drawer_label'] ?? ''));
    $g['shelf_label'] = trim($g['shelf_code'] . ($g['drawer_label'] !== '' ? ' - ' . $g['drawer_label'] : ''));
    $prot = $pdo->prepare('
        SELECT s.id, s.barcode, s.type_slug, s.sell_price, s.quantity, s.width_mm, s.height_mm, s.shelf_code
        FROM screen_glass_links l
        INNER JOIN screen_protectors s ON s.id = l.screen_id
        WHERE l.glass_no = ? AND s.is_active = 1
        ORDER BY s.sell_price ASC
    ');
    $prot->execute([$glassNo]);
    $protectors = [];
    $typeLabels = [];
    foreach (screenTypes($pdo) as $t) {
        $typeLabels[$t['slug']] = typeLabel($t, false);
    }
    foreach ($prot->fetchAll() as $p) {
        $protectors[] = [
            'id' => (int)$p['id'],
            'barcode' => (string)$p['barcode'],
            'type_slug' => (string)$p['type_slug'],
            'type_label' => $typeLabels[$p['type_slug']] ?? $p['type_slug'],
            'sell_price' => (float)$p['sell_price'],
            'quantity' => (int)$p['quantity'],
        ];
    }
    $dev = $pdo->prepare('
        SELECT d.id, d.brand, d.model_name
        FROM device_glass_map m
        INNER JOIN device_models d ON d.id = m.device_id
        WHERE m.glass_no = ? AND d.is_active = 1
        ORDER BY d.brand ASC, d.model_name ASC
    ');
    $dev->execute([$glassNo]);
    $devices = [];
    foreach ($dev->fetchAll() as $d) {
        $devices[] = [
            'id' => (int)$d['id'],
            'brand' => (string)$d['brand'],
            'model_name' => (string)$d['model_name'],
            'label' => labelForModel($d),
        ];
    }
    return [
        'glass_no' => (int)$g['glass_no'],
        'label' => (string)($g['label'] ?? ''),
        'width_mm' => $g['width_mm'] !== null ? round((float)$g['width_mm'], 2) : null,
        'height_mm' => $g['height_mm'] !== null ? round((float)$g['height_mm'], 2) : null,
        'diag_inch' => $g['diag_inch'] !== null ? round((float)$g['diag_inch'], 2) : null,
        'notes' => (string)($g['notes'] ?? ''),
        'shelf_code' => (string)$g['shelf_code'],
        'drawer_label' => (string)$g['drawer_label'],
        'shelf_label' => (string)$g['shelf_label'],
        'protectors' => $protectors,
        'devices' => $devices,
        'device_count' => count($devices),
    ];
}

/** every glass number, searchable by number, label or by a phone linked to it */
function glassList(PDO $pdo, string $q = '', int $limit = 400): array
{
    $params = [];
    $sql = 'SELECT * FROM screen_glasses WHERE is_active = 1';
    if ($q !== '') {
        $like = '%' . $q . '%';
        $sql .= ' AND (CAST(glass_no AS CHAR) LIKE ? OR label LIKE ? OR notes LIKE ?
                  OR glass_no IN (
                     SELECT m.glass_no FROM device_glass_map m
                     INNER JOIN device_models d ON d.id = m.device_id
                     WHERE d.brand LIKE ? OR d.model_name LIKE ?
                  ))';
        array_push($params, $like, $like, $like, $like, $like);
    }
    $sql .= ' ORDER BY glass_no ASC LIMIT ' . max(1, $limit);
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();
    if (!$rows) {
        return [];
    }
    $nos = array_map(fn($r) => (int)$r['glass_no'], $rows);
    $in = implode(',', $nos);

    $counts = [];
    foreach ($pdo->query("SELECT glass_no, COUNT(*) c FROM device_glass_map WHERE glass_no IN ($in) GROUP BY glass_no") as $r) {
        $counts[(int)$r['glass_no']] = (int)$r['c'];
    }
    // the first few phones, so the list reads like the shop's notebook
    $names = [];
    foreach ($pdo->query("
        SELECT m.glass_no, d.brand, d.model_name
        FROM device_glass_map m
        INNER JOIN device_models d ON d.id = m.device_id
        WHERE m.glass_no IN ($in) AND d.is_active = 1
        ORDER BY d.brand ASC, d.model_name ASC
    ") as $r) {
        $names[(int)$r['glass_no']][] = labelForModel($r);
    }
    $prices = [];
    foreach ($pdo->query("
        SELECT l.glass_no, MIN(s.sell_price) price, COUNT(*) n, COALESCE(SUM(s.quantity), 0) qty
        FROM screen_glass_links l
        INNER JOIN screen_protectors s ON s.id = l.screen_id AND s.is_active = 1
        WHERE l.glass_no IN ($in)
        GROUP BY l.glass_no
    ") as $r) {
        $prices[(int)$r['glass_no']] = $r;
    }
    // أنواع الاسكرينات المتاحة لكل رقم (النوع بسعر النوع، مش سعر الاسكرينة)
    $typeRows = [];
    $typeNames = [];
    foreach (screenTypes($pdo) as $t) {
        $typeNames[$t['slug']] = typeLabel($t, false);
    }
    foreach ($pdo->query("
        SELECT l.glass_no, s.type_slug, COUNT(*) n
        FROM screen_glass_links l
        INNER JOIN screen_protectors s ON s.id = l.screen_id AND s.is_active = 1
        WHERE l.glass_no IN ($in)
        GROUP BY l.glass_no, s.type_slug
    ") as $r) {
        $typeRows[(int)$r['glass_no']][] = (string)$r['type_slug'];
    }
    $out = [];
    foreach ($rows as $r) {
        $no = (int)$r['glass_no'];
        $phones = $names[$no] ?? [];
        $out[] = [
            'glass_no' => $no,
            'label' => (string)($r['label'] ?? ''),
            'width_mm' => $r['width_mm'] !== null ? round((float)$r['width_mm'], 2) : null,
            'height_mm' => $r['height_mm'] !== null ? round((float)$r['height_mm'], 2) : null,
            'diag_inch' => $r['diag_inch'] !== null ? round((float)$r['diag_inch'], 2) : null,
            'device_count' => $counts[$no] ?? 0,
            'examples' => array_slice($phones, 0, 3),
            'shelf' => trim((string)($r['shelf_code'] ?? '') . ((string)($r['drawer_label'] ?? '') !== '' ? ' - ' . $r['drawer_label'] : '')),
            'shelf_code' => (string)($r['shelf_code'] ?? ''),
            'drawer_label' => (string)($r['drawer_label'] ?? ''),
            'protector_count' => isset($prices[$no]) ? (int)$prices[$no]['n'] : 0,
            'types' => array_map(fn($slug) => ['slug' => $slug, 'label' => $typeNames[$slug] ?? $slug], array_values(array_unique($typeRows[$no] ?? []))),
            'quantity' => isset($prices[$no]) ? (int)$prices[$no]['qty'] : 0,
        ];
    }
    return $out;
}

/** the numbers this device already has (a phone can share more than one glass) */
function deviceGlassNumbers(PDO $pdo, int $deviceId): array
{
    if ($deviceId <= 0) {
        return [];
    }
    try {
        $st = $pdo->prepare('SELECT glass_no FROM device_glass_map WHERE device_id = ? ORDER BY glass_no');
        $st->execute([$deviceId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        return [];
    }
}

/** the next free number: numbers are never reused, so a number always means one glass */
function nextGlassNumber(PDO $pdo): int
{
    try {
        return (int)$pdo->query('SELECT COALESCE(MAX(glass_no), 0) + 1 FROM screen_glasses')->fetchColumn();
    } catch (Throwable $e) {
        return 1;
    }
}

/** put the device on a glass number (and, when the glass is stocked, on the protectors of that number) */
/**
 * كل الأرقام اللي فيها أي جهاز من الدول اللي اختارهم المستخدم.
 * الفكرة: لو جهاز واحد فيهم تبع مجموعة كبيرة، كل اللي اختارهم بينضموا للمجموعة دي.
 */
function glassGroupsOfDevices(PDO $pdo, array $deviceIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $deviceIds))));
    if (!$ids) {
        return [];
    }
    $in = implode(',', $ids);
    $out = [];
    foreach ($pdo->query("SELECT DISTINCT glass_no FROM device_glass_map WHERE device_id IN ($in)") as $r) {
        $out[] = (int)$r['glass_no'];
    }
    return $out;
}

/** بيضم أي أرقام لبعض لما يكون في جهاز مشترك بينهم — بيرجّع رقم المجموعة النهائي */
function mergeGlassNumbers(PDO $pdo, array $glassNos): int
{
    $glassNos = array_values(array_unique(array_filter(array_map('intval', $glassNos))));
    if (!$glassNos) {
        return 0;
    }
    sort($glassNos);
    $target = $glassNos[0];
    $others = array_slice($glassNos, 1);
    if (!$others) {
        return $target;
    }
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $orIgnore = $sqlite ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    $updateIgnore = $sqlite ? 'UPDATE OR IGNORE' : 'UPDATE IGNORE';
    $absorbedLabels = [];
    $absorbedShelves = [];
    $touchedScreens = [];
    foreach ($others as $old) {
        $pdo->beginTransaction();
        try {
            $absorbedRow = $pdo->query('SELECT COALESCE(label, \'\') label, COALESCE(shelf_code, \'\') shelf_code, COALESCE(drawer_label, \'\') drawer_label FROM screen_glasses WHERE glass_no = ' . (int)$old)->fetch();
            $label = (string)($absorbedRow['label'] ?? '');
            // المجموعة اللي بتتشال بيسيب رفها لو الرف اللي بيفضل فاضي
            if ((string)($absorbedRow['shelf_code'] ?? '') !== '') {
                $absorbedShelves[] = [(string)$absorbedRow['shelf_code'], (string)($absorbedRow['drawer_label'] ?? '')];
            }
            // الأجهزة تروح على الرقم اللي بيفضل (المكرر بيتشال)
            $pdo->prepare("$updateIgnore device_glass_map SET glass_no = ? WHERE glass_no = ?")->execute([$target, $old]);
            $pdo->prepare('DELETE FROM device_glass_map WHERE glass_no = ?')->execute([$old]);
            // الاسكرينات المربوطة بالرقم القديم تروح على الرقم اللي بيفضل
            foreach ($pdo->query('SELECT screen_id FROM screen_glass_links WHERE glass_no = ' . (int)$old)->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                $touchedScreens[(int)$sid] = true;
                $pdo->prepare($orIgnore . " INTO screen_glass_links (screen_id, glass_no, source) VALUES (?, ?, 'zeus')")->execute([(int)$sid, $target]);
            }
            $pdo->prepare('DELETE FROM screen_glass_links WHERE glass_no = ?')->execute([$old]);
            $pdo->prepare('DELETE FROM screen_glasses WHERE glass_no = ?')->execute([$old]);
            if ($label !== '') {
                $absorbedLabels[] = $label;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
    // ملاحظة واحدة باللي اتضم (من غير تكرار)
    $absorbedLabels = array_values(array_unique(array_diff($absorbedLabels, [(string)$pdo->query('SELECT COALESCE(label, \'\') FROM screen_glasses WHERE glass_no = ' . (int)$target)->fetchColumn()])));
    if ($absorbedLabels) {
        $cur = (string)$pdo->query('SELECT COALESCE(notes, \'\') FROM screen_glasses WHERE glass_no = ' . (int)$target)->fetchColumn();
        $cur = trim(preg_replace('/\s*\/ ضم:.*$/u', '', $cur));
        $newNote = trim($cur . ' / ضم: ' . implode(' + ', $absorbedLabels));
        $pdo->prepare('UPDATE screen_glasses SET notes = ? WHERE glass_no = ?')->execute([mb_substr($newNote, 0, 200), $target]);
    }
    if ($absorbedShelves) {
        $keep = $pdo->query('SELECT COALESCE(shelf_code, \'\') shelf_code FROM screen_glasses WHERE glass_no = ' . (int)$target)->fetchColumn();
        if (trim((string)$keep) === '') {
            [$sc, $dl] = $absorbedShelves[0];
            $pdo->prepare('UPDATE screen_glasses SET shelf_code = ?, drawer_label = ? WHERE glass_no = ?')->execute([$sc, $dl, $target]);
        }
    }
    // التوافقات المتولدة من الأرقام اللي اتشالت تتشال بالكامل، بعدين تتبني على الرقم النهائي
    try {
        $pdo->prepare("DELETE FROM screen_compatibility WHERE link_type = 'sheet' AND screen_id IN (SELECT screen_id FROM screen_glass_links WHERE glass_no = ?)")->execute([$target]);
    } catch (Throwable $e) {
    }
    rebuildGlassCompatibility($pdo, $target);
    return $target;
}

/** بيرجّع توافقات الرقم من الأجهزة اللي عليه × الاسكرينات المربوطة بيه */
function rebuildGlassCompatibility(PDO $pdo, int $glassNo): void
{
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $orIgnore = $sqlite ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    try {
        $pdo->prepare("DELETE FROM screen_compatibility WHERE link_type = 'sheet' AND screen_id IN (SELECT screen_id FROM screen_glass_links WHERE glass_no = ?)")->execute([$glassNo]);
        $pdo->prepare($orIgnore . " INTO screen_compatibility (screen_id, model_id, link_type)
            SELECT l.screen_id, m.device_id, 'sheet'
            FROM screen_glass_links l JOIN device_glass_map m ON m.glass_no = l.glass_no
            WHERE l.glass_no = ?")->execute([$glassNo]);
    } catch (Throwable $e) {
        // مفيش جدول لسه: مش مشكلة
    }
}

function attachDeviceToGlass(PDO $pdo, int $deviceId, int $glassNo, string $source = 'manual'): int
{
    if ($deviceId <= 0 || $glassNo <= 0) {
        return 0;
    }
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $insert = $sqlite
        ? 'INSERT OR IGNORE INTO device_glass_map (device_id, glass_no, source) VALUES (?, ?, ?)'
        : 'INSERT IGNORE INTO device_glass_map (device_id, glass_no, source) VALUES (?, ?, ?)';
    $pdo->prepare($insert)->execute([$deviceId, $glassNo, $source]);

    // every protector that carries this number now fits this device
    $linked = 0;
    $screens = $pdo->prepare('SELECT screen_id FROM screen_glass_links WHERE glass_no = ?');
    $screens->execute([$glassNo]);
    $ins = $pdo->prepare($sqlite
        ? 'INSERT OR IGNORE INTO screen_compatibility (screen_id, model_id, link_type) VALUES (?, ?, ?)'
        : 'INSERT IGNORE INTO screen_compatibility (screen_id, model_id, link_type) VALUES (?, ?, ?)');
    foreach ($screens->fetchAll(PDO::FETCH_COLUMN) as $sid) {
        $before = $pdo->prepare('SELECT COUNT(*) FROM screen_compatibility WHERE screen_id = ? AND model_id = ?');
        $before->execute([(int)$sid, $deviceId]);
        $had = (int)$before->fetchColumn() > 0;
        $ins->execute([(int)$sid, $deviceId, 'glass']);
        if (!$had) {
            $linked++;
        }
    }
    return $linked;
}

/** the same model under another name (a phone re-added by hand) inherits the number */
function inheritGlassByModelName(PDO $pdo, int $deviceId, string $brand, string $modelName): array
{
    $st = $pdo->prepare('
        SELECT DISTINCT m.glass_no
        FROM device_glass_map m
        INNER JOIN device_models d ON d.id = m.device_id
        WHERE d.id <> ? AND d.brand = ? AND d.model_name = ?
    ');
    $st->execute([$deviceId, $brand, $modelName]);
    $numbers = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $linked = 0;
    foreach ($numbers as $no) {
        $linked += attachDeviceToGlass($pdo, $deviceId, $no, 'sheet');
    }
    return $numbers;
}

/** the compatibilities we already know for a model name (used to warn before creating a duplicate) */
function glassNumbersForName(PDO $pdo, string $brand, string $modelName): array
{
    $st = $pdo->prepare('
        SELECT DISTINCT g.glass_no, g.label
        FROM screen_glasses g
        INNER JOIN device_glass_map m ON m.glass_no = g.glass_no
        INNER JOIN device_models d ON d.id = m.device_id
        WHERE d.brand = ? AND d.model_name = ?
        ORDER BY g.glass_no
    ');
    $st->execute([$brand, $modelName]);
    return $st->fetchAll();
}

/* ------------------------------------------------------------------ helpers */

/** words people type that carry no model information */
function modelNoiseWords(): array
{
    return [
        // Arabic
        'شاشه', 'شاشة', 'شاشات', 'زجاج', 'زجاجه', 'زجاجة', 'حمايه', 'حماية', 'سكرين', 'سكرينة', 'سكرينه',
        'اسكرينة', 'اسكرينه', 'اسكرينات', 'فيلم', 'فيلمه', 'فيلمه', 'واقي', 'واقى', 'غطاء', 'كفر', 'سعر', 'اسعار',
        'منتج', 'مقاس', 'موديل', 'جهاز', 'موبايل', 'تليفون', 'محمول', 'بتاع', 'على', 'علي', 'عشان', 'عايز', 'عاوز',
        // English
        'screen', 'screens', 'protector', 'protectors', 'protection', 'glass', 'tempered', 'guard', 'for', 'the',
        'of', 'an', 'price', 'cover', 'film', 'mobile', 'phone', 'model', 'size', 'new', 'original', 'copy',
        '9h', '11d', '2.5d', 'nano',
    ];
}

/** Arabic / spoken-Egyptian brand and family spellings → the canonical latin token */
function modelAliases(): array
{
    return [
        // brands
        'جلاكسي' => 'galaxy', 'جالاكسي' => 'galaxy', 'جلاكسى' => 'galaxy', 'جالكسي' => 'galaxy',
        'جلاكسى' => 'galaxy', 'قلاشي' => 'galaxy', 'جالكسي' => 'galaxy',
        'سامسونج' => 'samsung', 'سامسونغ' => 'samsung', 'سامسونق' => 'samsung', 'سامسونك' => 'samsung',
        'سامسنغ' => 'samsung', 'سامسون' => 'samsung',
        'ايفون' => 'iphone', 'ايفوون' => 'iphone', 'افون' => 'iphone', 'ايفن' => 'iphone',
        'ابل' => 'apple', 'أبل' => 'apple', 'اببل' => 'apple', 'أبل' => 'apple', 'ابل' => 'apple',
        'شاومي' => 'xiaomi', 'شياومي' => 'xiaomi', 'شومي' => 'xiaomi', 'كسياومي' => 'xiaomi',
        'ريدمي' => 'redmi', 'ريدمى' => 'redmi', 'ريدماي' => 'redmi', 'ريديمى' => 'redmi',
        'بوكو' => 'poco', 'بوكوو' => 'poco', 'بوكو' => 'poco',
        'هواوي' => 'huawei', 'هوواوي' => 'huawei', 'هواوى' => 'huawei',
        'اوبو' => 'oppo', 'أوبو' => 'oppo', 'اوبو' => 'oppo', 'اوبوه' => 'oppo',
        'انفينكس' => 'infinix', 'انفنكس' => 'infinix', 'انفينيكس' => 'infinix', 'انفنيكس' => 'infinix',
        'فيفو' => 'vivo', 'فيڤو' => 'vivo', 'فيفوو' => 'vivo',
        'ريلمي' => 'realme', 'ريلمى' => 'realme', 'ريل مي' => 'realme', 'ريالمي' => 'realme',
        'نوكيا' => 'nokia', 'نوكياا' => 'nokia',
        'هونر' => 'honor', 'هونور' => 'honor', 'هنر' => 'honor',
        'تكنو' => 'tecno', 'تكنوو' => 'tecno', 'تيكno' => 'tecno',
        'موتورولا' => 'motorola', 'موتورلا' => 'motorola', 'موتو' => 'moto',
        'بيكسل' => 'pixel', 'بيكسيل' => 'pixel',
        'نوثينج' => 'nothing', 'نو ثينج' => 'nothing',
        'ايتل' => 'itel', 'أيتل' => 'itel',
        'لينوفو' => 'lenovo', 'لينوفوو' => 'lenovo',
        'ون بلس' => 'oneplus', 'ونبلس' => 'oneplus', 'ون بلس' => 'oneplus',
        'جوجل' => 'google',
        'جرينفون' => 'green', 'جرين' => 'green',
        // families / edition words
        'نوت' => 'note', 'برو' => 'pro', 'ماكس' => 'max', 'بلس' => 'plus', 'بلص' => 'plus',
        'لايت' => 'lite', 'الترا' => 'ultra', 'التيمت' => 'ultimate', 'ميني' => 'mini', 'مينى' => 'mini',
        'ايدج' => 'edge', 'فولد' => 'fold', 'فليب' => 'flip', 'نارزو' => 'narzo', 'ريدمي' => 'redmi',
        'بوكو' => 'poco', 'بافا' => 'pova', 'سبارك' => 'spark', 'كامون' => 'camon', 'هوت' => 'hot',
        'ايه' => 'a', 'ايج' => 'a', 'بي' => 'b', 'سي' => 'c', 'دي' => 'd', 'اكس' => 'x', 'اس' => 's',
        'جي' => 'g', 'ام' => 'm', 'تي' => 't', 'زد' => 'z', 'كيه' => 'k', 'في' => 'v', 'واي' => 'y',
        'كي' => 'q', 'اتش' => 'h', 'ان' => 'n', 'ار' => 'r', 'دبليو' => 'w',
        // Arabic letter names spoken in sequence: جالاكسي ايه 21 اس → galaxy a 21 s
        'ايه اس' => 'as', 'ايه اس ايه' => 'asa', 'اس ايه' => 'sa', 'بي اس' => 'bs',
        'اس' => 's', 'اكس اس' => 'xs', 'برو ماكس' => 'pro max',
    ];
}

function norm(string $value): string
{
    $value = \trim($value);
    $digits = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
                '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9'];
    $value = \strtr($value, $digits);
    $value = \mb_strtolower($value, 'UTF-8');
    // unify Arabic letters that people type interchangeably
    $value = \str_replace(
        ['أ', 'إ', 'آ', 'ٱ', 'ى', 'ئ', 'ؤ', 'ة', 'ﻻ', 'ﻷ', 'ﻹ', 'ﻵ'],
        ['ا', 'ا', 'ا', 'ا', 'ي', 'ي', 'و', 'ه', 'لا', 'لا', 'لا', 'لا'],
        $value
    );
    // "5.5" / "6,5" → "5 5" so numbers survive tokenisation
    $value = \preg_replace('/(?<=\d)[.,](?=\d)/u', ' ', $value) ?: $value;
    $value = \preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?: '';
    return \trim(\preg_replace('/\s+/u', ' ', $value) ?: '');
}

/** compact key used for typo tolerance: no spaces, no latin vowels, doubled letters collapsed */
function searchSkeleton(string $value): string
{
    $v = \preg_replace('/[^\p{L}\p{N}]+/u', '', norm($value)) ?: '';
    $v = \preg_replace('/(.)\1+/u', '$1', $v) ?: $v;
    return \str_replace(['a', 'e', 'i', 'o', 'u'], '', $v);
}

function levenshteinUtf8(string $a, string $b): int
{
    $la = \mb_strlen($a, 'UTF-8');
    $lb = \mb_strlen($b, 'UTF-8');
    if ($la === 0) {
        return $lb;
    }
    if ($lb === 0) {
        return $la;
    }
    $prev = \range(0, $lb);
    for ($i = 1; $i <= $la; $i++) {
        $cur = [$i];
        $ca = \mb_substr($a, $i - 1, 1, 'UTF-8');
        for ($j = 1; $j <= $lb; $j++) {
            $cost = $ca === \mb_substr($b, $j - 1, 1, 'UTF-8') ? 0 : 1;
            $cur[$j] = \min($prev[$j] + 1, $cur[$j - 1] + 1, $prev[$j - 1] + $cost);
        }
        $prev = $cur;
    }
    return (int)$prev[$lb];
}

/**
 * tolerant word comparison: exact / prefix / substring / one-or-two typos / missing vowels.
 * Returns a weight in 0..1 (0 = no match).
 */
function tokenWeight(string $word, string $token): float
{
    if ($word === $token) {
        return 1.0;
    }
    if ($token === '') {
        return 0.0;
    }
    $wl = \mb_strlen($word, 'UTF-8');
    $tl = \mb_strlen($token, 'UTF-8');
    if (\mb_strpos($word, $token, 0, 'UTF-8') === 0) {
        return 0.92;
    }
    if (\mb_strpos($word, $token, 0, 'UTF-8') !== false) {
        return 0.8;
    }
    // "a 5 4" vs "a54", "s 2 1" vs "s21": letters+digits typed apart
    $wp = \str_replace(' ', '', $word);
    if ($wp === $token) {
        return 0.95;
    }
    // pure numbers are never typos: 10 ≠ 11
    if (\ctype_digit($token) && \ctype_digit($word)) {
        return 0.0;
    }
    // short letter+digit codes ("a1s" for "a15", "c5x" for "c53"): one wrong character is still a hit
    if ($tl >= 3 && $tl <= 4 && \preg_match('/^[a-z]?\d+[a-z]?$/', $token) && \preg_match('/^[a-z]?\d+[a-z]?$/', $wp)) {
        if (levenshteinUtf8($wp, $token) <= 1) {
            return 0.3;
        }
    }
    // model codes ("a15", "c53") tolerate one wrong character but never outrank an exact hit
    $alnum = \preg_match("/\d/", $token) && \preg_match("/[a-z]/", $token);
    $allowed = $tl <= 2 ? 0 : ($tl <= 5 ? 1 : 2);
    if ($allowed > 0 && \abs($wl - $tl) <= $allowed && levenshteinUtf8($word, $token) <= $allowed) {
        return $alnum ? 0.45 : 0.7;
    }
    $ws = searchSkeleton($word);
    $ts = searchSkeleton($token);
    if ($ts !== '' && $ws !== '' && \mb_strlen($ts, 'UTF-8') >= 3
        && ($ws === $ts || ($tl >= 5 && \mb_strpos($ws, $ts, 0, 'UTF-8') !== false))) {
        return 0.6;
    }
    return 0.0;
}

function modelTokens(string $value): array
{
    $clean = norm($value);
    $noise = modelNoiseWords();
    $aliases = modelAliases();
    $tokens = [];
    foreach (\explode(' ', $clean) as $word) {
        if ($word === '' || \in_array($word, $noise, true)) {
            continue;
        }
        $word = $aliases[$word] ?? $word;
        if ($word === '' || \in_array($word, $noise, true)) {
            continue;
        }
        $tokens[] = $word;
    }
    // people type codes with spaces: "a 1 5", "s 2 1 u l t r a" → glue single characters back
    $merged = [];
    $run = '';
    foreach ($tokens as $token) {
        if (\mb_strlen($token, 'UTF-8') === 1) {
            $run .= $token;
            continue;
        }
        if ($run !== '') {
            $merged[] = $run;
            $run = '';
        }
        $merged[] = $token;
    }
    if ($run !== '') {
        $merged[] = $run;
    }
    // and the other direction: "ايه 21 اس" arrives as a · 21 · s → a21s, the way the code is written
    $glued = [];
    foreach ($merged as $token) {
        $last = $glued ? $glued[count($glued) - 1] : null;
        if ($last !== null && \preg_match('/^\d+$/', $token) && \preg_match('/^[a-z]$/', $last)) {
            $glued[count($glued) - 1] = $last . $token;
            continue;
        }
        if ($last !== null && \preg_match('/^[a-z]$/', $token)
            && \preg_match('/^[a-z]+\d+$/', $last) && \mb_strlen($last, 'UTF-8') <= 5) {
            $glued[count($glued) - 1] = $last . $token;
            continue;
        }
        $glued[] = $token;
    }
    $tokens = $glued;
    if (!$tokens && $clean !== '') {
        $tokens[] = $clean;
    }
    return \array_values(\array_unique($tokens));
}

/**
 * how well one model answers a query: every token must hit something,
 * the score rewards order, brand hits and whole-phrase equality.
 */
function modelMatchScore(string $haystack, array $tokens, string $rawQuery = ''): float
{
    if (!$tokens) {
        return 0.0;
    }
    $words = \explode(' ', $haystack);
    $words = \array_values(\array_filter($words, fn($w) => $w !== ''));
    $compact = \str_replace(' ', '', $haystack);
    $total = 0.0;
    $hits = 0;
    foreach ($tokens as $token) {
        $best = 0.0;
        foreach ($words as $word) {
            $w = tokenWeight($word, $token);
            if ($w > $best) {
                $best = $w;
                if ($best >= 1.0) {
                    break;
                }
            }
        }
        if ($best === 0.0 && \mb_strlen($token, 'UTF-8') >= 3 && \mb_strpos($compact, \str_replace(' ', '', $token), 0, 'UTF-8') !== false) {
            $best = 0.55;
        }
        if ($best === 0.0) {
            continue;
        }
        $total += $best;
        $hits++;
    }
    // something has to land, and the longer the word the more it must actually match
    if ($hits === 0) {
        return 0.0;
    }
    $score = $total / \count($tokens);
    if ($hits < \count($tokens)) {
        $score *= 0.55 + 0.45 * ($hits / \count($tokens));
    }
    // phrase bonus: "galaxy a54" typed in that order inside the name
    $query = \implode(' ', $tokens);
    if ($query !== '') {
        if ($haystack === $query) {
            $score += 0.6;
        } elseif (\mb_strpos($haystack, $query, 0, 'UTF-8') !== false) {
            $score += 0.25;
        } elseif (\mb_strpos($compact, \str_replace(' ', '', $query), 0, 'UTF-8') !== false) {
            $score += 0.15;
        }
    }
    // precision: leftover words in the model name ("pro", "5G") mean it is a different phone
    $extra = 0;
    foreach ($words as $word) {
        $covered = false;
        foreach ($tokens as $token) {
            if (tokenWeight($word, $token) >= 0.8) {
                $covered = true;
                break;
            }
        }
        if (!$covered) {
            $extra++;
        }
    }
    $score -= \min(0.18, 0.035 * $extra);
    // whole-token equality anywhere (the "A15" case)
    foreach ($tokens as $token) {
        if (\in_array($token, $words, true)) {
            $score += 0.12;
            break;
        }
    }
    return $score + \min(0.3, $hits * 0.02);
}

/** all models ordered by how well they answer the query (typos and word order included) */
function searchModels(PDO $pdo, string $q, int $limit = 20): array
{
    $bare = trim($q);
    if (\mb_strlen($bare, 'UTF-8') < 2 && !\preg_match('/\d/', $bare)) {
        return [];
    }
    $tokens = modelTokens($q);
    if (!$tokens) {
        return [];
    }
    $all = $pdo->query('SELECT * FROM device_models WHERE is_active = 1 ORDER BY brand ASC, model_name ASC')->fetchAll();
    $hits = [];
    foreach ($all as $m) {
        $hay = norm($m['brand'] . ' ' . $m['model_name'] . ' ' . (string)($m['model_name_ar'] ?? ''));
        if ($hay === '') {
            continue;
        }
        $score = modelMatchScore($hay, $tokens, $q);
        if ($score <= 0) {
            continue;
        }
        $hits[] = [
            'score' => $score,
            'len' => \mb_strlen((string)$m['model_name'], 'UTF-8'),
            'model' => $m,
        ];
    }
    if (!$hits) {
        return [];
    }
    // a model the shop already stocks glass for is the more useful answer
    $stocked = [];
    try {
        foreach ($pdo->query('SELECT DISTINCT model_id FROM screen_compatibility') as $r) {
            $stocked[(int)$r['model_id']] = true;
        }
    } catch (Throwable $e) {
        $stocked = [];
    }
    \usort($hits, function ($a, $b) use ($stocked) {
        if (\abs($a['score'] - $b['score']) >= 0.0001) {
            return $b['score'] <=> $a['score'];
        }
        $sa = isset($stocked[(int)$a['model']['id']]) ? 0 : 1;
        $sb = isset($stocked[(int)$b['model']['id']]) ? 0 : 1;
        if ($sa !== $sb) {
            return $sa <=> $sb;
        }
        return $a['len'] <=> $b['len'];
    });
    $out = [];
    foreach (\array_slice($hits, 0, $limit) as $row) {
        $m = $row['model'];
        $out[] = [
            'id' => (int)$m['id'],
            'brand' => $m['brand'],
            'model_name' => $m['model_name'],
            'model_name_ar' => $m['model_name_ar'],
            'label' => \trim($m['brand'] . ' ' . $m['model_name']),
            'screen_inch' => $m['screen_inch'] !== null ? (float)$m['screen_inch'] : null,
            'score' => \round((float)$row['score'], 3),
            'glass_numbers' => [],
        ];
    }
    // one query for every number on the page
    $ids = array_map(fn($x) => (int)$x['id'], $out);
    if ($ids) {
        try {
            $map = [];
            $in = implode(',', $ids);
            foreach ($pdo->query("SELECT device_id, glass_no FROM device_glass_map WHERE device_id IN ($in) ORDER BY glass_no") as $r) {
                $map[(int)$r['device_id']][] = (int)$r['glass_no'];
            }
            foreach ($out as &$hit) {
                $hit['glass_numbers'] = $map[$hit['id']] ?? [];
            }
            unset($hit);
        } catch (Throwable $e) {
            // the glass tables are optional until the seed is imported
        }
    }
    return $out;
}

function findModel(PDO $pdo, string $q): ?array
{
    $list = searchModels($pdo, $q, 1);
    if (!$list) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM device_models WHERE id = ?');
    $stmt->execute([(int)$list[0]['id']]);
    return $stmt->fetch() ?: null;
}

function suggestModels(PDO $pdo, string $q, int $limit = 8): array
{
    return searchModels($pdo, $q, $limit);
}

/** live stock expression: the linked product is the source of truth */
function screenQtyExpr(string $alias = ''): string
{
    $p = $alias !== '' ? $alias . '.' : '';
    return "CASE WHEN {$p}product_id IS NOT NULL THEN COALESCE((SELECT p.quantity FROM products p WHERE p.id = {$p}product_id), {$p}quantity) ELSE {$p}quantity END";
}

/** ترتيب الأنواع من جدول الأنواع نفسه — مفيش عدد ثابت ولا أسماء ثابتة */
function typeOrderExpr(string $alias = ''): string
{
    $p = $alias !== '' ? $alias . '.' : '';
    return "COALESCE((SELECT ty.sort_order FROM screen_types ty WHERE ty.slug = {$p}type_slug), 999)";
}

function screenTypes(PDO $pdo): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    try {
        $rows = $pdo->query('SELECT * FROM screen_types WHERE is_active = 1 ORDER BY sort_order ASC, slug ASC')->fetchAll();
    } catch (Throwable $e) {
        $rows = [];
    }
    $cache = $rows ?: [];
    return $cache;
}

function screenTypePrices(PDO $pdo): array
{
    static $rows = null;
    if ($rows !== null) {
        return $rows;
    }
    try {
        $rows = $pdo->query('SELECT * FROM screen_type_prices ORDER BY type_slug ASC, size_tier ASC')->fetchAll();
    } catch (Throwable $e) {
        $rows = [];
    }
    $rows = $rows ?: [];
    return $rows;
}

/** one price per type — size tiers belong to the old catalog */
function typePrice(PDO $pdo, string $slug): ?array
{
    $fallback = null;
    foreach (screenTypePrices($pdo) as $row) {
        if ($row['type_slug'] !== $slug) {
            continue;
        }
        if ((int)$row['size_tier'] === 0) {
            return $row;
        }
        if ($fallback === null) {
            $fallback = $row;
        }
    }
    return $fallback;
}

function typeLabel(array $type, bool $en): string
{
    return trim((string)($en ? ($type['name_en'] ?? '') : ($type['name_ar'] ?? ''))) ?: (string)($type['slug'] ?? '');
}

function sizeLabel(array $row): string
{
    $w = (float)($row['width_mm'] ?? 0);
    $h = (float)($row['height_mm'] ?? 0);
    if ($w <= 0 || $h <= 0) {
        return '';
    }
    $trim = function (float $v): string {
        $s = number_format($v, 1, '.', '');
        return rtrim(rtrim($s, '0'), '.');
    };
    return $trim($w) . ' × ' . $trim($h) . ' mm';
}

function screenRow(array $row, bool $en): array
{
    $types = screenTypes($GLOBALS['ASLY_PDO']);
    $typeMap = [];
    foreach ($types as $t) {
        $typeMap[$t['slug']] = $t;
    }
    $type = $typeMap[$row['type_slug'] ?? ''] ?? null;
    $row['id'] = (int)$row['id'];
    $row['quantity'] = (int)$row['quantity'];
    $row['low_stock_threshold'] = (int)$row['low_stock_threshold'];
    $row['purchase_price'] = (float)$row['purchase_price'];
    if (empty($GLOBALS['ASLY_IS_ADMIN'])) {
        $row['purchase_price'] = 0.0;
        $row['no_cost'] = true;
    }
    $row['sell_price'] = (float)$row['sell_price'];
    $row['min_sell_price'] = (float)$row['min_sell_price'];
    $row['type_slug'] = (string)($row['type_slug'] ?? '');
    $row['type_ar'] = $type ? (string)$type['name_ar'] : $row['type_slug'];
    $row['type_en'] = $type ? (string)$type['name_en'] : $row['type_slug'];
    $row['type_label'] = $type ? typeLabel($type, $en) : $row['type_slug'];
    $row['sort_order'] = $type ? (int)$type['sort_order'] : 99;
    $row['size_label'] = sizeLabel($row);
    $row['width_mm'] = round((float)($row['width_mm'] ?? 0), 2);
    $row['height_mm'] = round((float)($row['height_mm'] ?? 0), 2);
    $row['diag_inch'] = round((float)($row['diag_inch'] ?? 0), 2);
    $row['size_tier'] = (int)($row['size_tier'] ?? 0);
    $price = typePrice($GLOBALS['ASLY_PDO'], (string)$row['type_slug']);
    if ($price) {
        $row['sell_price'] = (float)$price['sell_price'];
        $row['purchase_price'] = empty($GLOBALS['ASLY_IS_ADMIN']) ? 0.0 : (float)$price['cost_price'];
        $row['min_sell_price'] = (float)$price['min_sell_price'];
    }
    $row = applyInventoryStock($GLOBALS['ASLY_PDO'], $row);
    // the card headline: type + physical size
    $row['display_name'] = trim($row['type_label'] . ' · ' . $row['size_label']);
    $row['is_low'] = $row['quantity'] <= $row['low_stock_threshold'];
    $row['is_out'] = $row['quantity'] <= 0;
    $row['shelf_label'] = trim((string)($row['shelf_code'] ?? ''));
    if (!empty($row['drawer_label'])) {
        $row['shelf_label'] = $row['shelf_label'] !== ''
            ? $row['shelf_label'] . ' - ' . $row['drawer_label']
            : (string)$row['drawer_label'];
    }
    if ($row['shelf_label'] === '') {
        $row['shelf_label'] = $en ? 'Not placed' : 'غير محدد';
    }
    $row['place_label'] = $row['shelf_label'];
    return $row;
}

/** devices (models) linked to each protector, with the label used on the cards */
function modelsForScreens(PDO $pdo, array $ids, int $limitPer = 400): array
{
    if (!$ids) {
        return [];
    }
    $safe = implode(',', array_map('intval', $ids));
    $rows = $pdo->query("
        SELECT c.screen_id, c.link_type, m.id, m.brand, m.model_name, m.model_name_ar, m.screen_inch
        FROM screen_compatibility c
        INNER JOIN device_models m ON m.id = c.model_id
        WHERE c.screen_id IN ({$safe})
        ORDER BY m.brand ASC, m.model_name ASC
    ")->fetchAll();
    $map = [];
    foreach ($rows as $r) {
        $sid = (int)$r['screen_id'];
        if (!isset($map[$sid])) {
            $map[$sid] = ['list' => [], 'brands' => []];
        }
        $label = trim($r['brand'] . ' ' . $r['model_name']);
        $map[$sid]['list'][] = [
            'id' => (int)$r['id'],
            'brand' => $r['brand'],
            'model_name' => $r['model_name'],
            'label' => $label,
            'source' => (string)($r['link_type'] ?? 'manual'),
        ];
        $map[$sid]['brands'][$r['brand']] = true;
    }
    $out = [];
    foreach ($map as $sid => $data) {
        $list = $data['list'];
        $out[$sid] = [
            'models' => array_slice($list, 0, $limitPer),
            'count' => count($list),
            'brands' => array_keys($data['brands']),
            'first' => $list[0]['label'] ?? '',
        ];
    }
    return $out;
}

/** attach models/count/price meta to a list of screen rows */
function decorateScreens(PDO $pdo, array $rows): array
{
    $meta = modelsForScreens($pdo, array_column($rows, 'id'));
    foreach ($rows as &$r) {
        $m = $meta[$r['id']] ?? ['models' => [], 'count' => 0, 'brands' => [], 'first' => ''];
        $r['models'] = $m['models'];
        $r['model_count'] = $m['count'];
        $r['model_brands'] = $m['brands'];
        $r['first_model'] = $m['first'];
    }
    unset($r);
    return $rows;
}

function deviceImageUrl($url): string
{
    $url = trim((string)$url);
    if ($url === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $url)) {
        return $url;
    }
    return appUrl($url);
}

/** رابط صورة الجهاز اللي المتصفح يشوفه: الصورة بتتقدم من عندنا (image.php) عشان hotlink GSMArena */
function deviceImageSrc(array $row): string
{
    return deviceImageUrlFor($row);
}

/** لينك صورة حطّه الأدمن بنفسه (مش لينك كتالوج) — ده اللي يبان في نافذة التعديل */
function deviceManualImage(array $row): string
{
    $u = trim((string)($row['image_url'] ?? ''));
    if ($u === '' || !preg_match('#^https?://#i', $u)) {
        return '';
    }
    return stripos($u, 'gsmarena.com') === false ? $u : '';
}

/**
 * يحدّد لينك الصورة اللي الأدمن كتبه (أو يرجّعه تلقائي لو فاضي).
 * لينك مباشر بس — مفيش رفع ملفات ولا تنزيل.
 */
function applyDeviceImageLink(PDO $pdo, int $id, string $url): void
{
    $url = trim($url);
    if ($url !== '' && !preg_match('#^https?://#i', $url)) {
        return; // مش لينك صالح: بنسيب الحالة زي ما هي
    }
    try {
        $pdo->prepare('UPDATE device_models SET image_url = ? WHERE id = ?')
            ->execute([$url !== '' ? $url : null, $id]);
    } catch (Throwable $e) {
        // عمود مش موجود — بنكمّل
    }
}

/** شكل الرف والدرج في سطر واحد: «A-2 · درج ٤» — من غير شرطة زيادة لو واحد منهم فاضي */
function glassShelfLabel(string $shelf, string $drawer): string
{
    $shelf = trim($shelf);
    $drawer = trim($drawer);
    if ($shelf !== '' && $drawer !== '') {
        return $shelf . ' · ' . $drawer;
    }
    return $shelf !== '' ? $shelf : $drawer;
}

function labelForModel(array $model): string
{
    $brand = trim((string)($model['brand'] ?? ''));
    $name = trim((string)($model['model_name'] ?? ''));
    // «Nothing Phone (3a)» مش «Nothing Nothing Phone (3a)»
    if ($brand !== '' && $name !== '' && str_starts_with(mb_strtolower($name), mb_strtolower($brand))) {
        return $name;
    }
    return trim($brand . ' ' . $name);
}

/** two protectors belong on one card when they are the same sheet / same glass */
function screenGroupKey(array $row): string
{
    $barcode = (string)($row['barcode'] ?? '');
    // the ZEUS sheets carry their code in the barcode: ZS-A15-HD → the A15 sheet
    if (preg_match('/^(ZS-[A-Z0-9]+)-/', $barcode, $m)) {
        return $m[1];
    }
    // otherwise: the same device list means the same piece of glass
    $models = $row['models'] ?? [];
    if ($models) {
        $ids = array_map(fn($m) => (int)$m['id'], $models);
        sort($ids);
        return 'set:' . md5(implode(',', $ids));
    }
    return 'size:' . number_format(round((float)($row['width_mm'] ?? 0), 1), 1, '.', '') . 'x'
        . number_format(round((float)($row['height_mm'] ?? 0), 1), 1, '.', '');
}

/**
 * Screens grouped the way a shop shows them: one card per glass (same mm size),
 * with every type it comes in — HD / Banda / Privacy — inside that single card.
 */
function groupScreenRows(PDO $pdo, array $rows, bool $en, ?array $matchedModel = null): array
{
    // the numbers of these protectors, so every card can show its number
    $glassNo = [];
    if ($rows) {
        try {
            $in = implode(',', array_map(fn($r) => (int)$r['id'], $rows));
            foreach ($pdo->query("SELECT screen_id, glass_no FROM screen_glass_links WHERE screen_id IN ($in) ORDER BY glass_no") as $r) {
                $glassNo[(int)$r['screen_id']] = (int)$r['glass_no'];
            }
        } catch (Throwable $e) {
            $glassNo = [];
        }
    }
    $bySize = [];
    foreach ($rows as $row) {
        $key = screenGroupKey($row);
        if (!isset($bySize[$key])) {
            $bySize[$key] = [
                'key' => $key,
                'size_key' => number_format(round((float)($row['width_mm'] ?? 0), 1), 1, '.', '') . 'x'
                    . number_format(round((float)($row['height_mm'] ?? 0), 1), 1, '.', ''),
                'width_mm' => round((float)($row['width_mm'] ?? 0), 1),
                'height_mm' => round((float)($row['height_mm'] ?? 0), 1),
                'diag_inch' => round((float)($row['diag_inch'] ?? 0), 2),
                'size_label' => sizeLabel($row),
                'variants' => [],
            ];
        }
        $bySize[$key]['variants'][] = $row;
        $bySize[$key]['diag_inch'] = max($bySize[$key]['diag_inch'], round((float)($row['diag_inch'] ?? 0), 2));
    }
    $out = [];
    $matchedId = $matchedModel ? (int)$matchedModel['id'] : 0;
    foreach ($bySize as $group) {
        usort($group['variants'], fn($a, $b) => [$a['sort_order'] ?? 99, $a['type_slug']] <=> [$b['sort_order'] ?? 99, $b['type_slug']]);
        $first = $group['variants'][0];
        $allModels = [];
        $types = [];
        foreach ($group['variants'] as $v) {
            foreach (($v['models'] ?? []) as $m) {
                $allModels[(int)$m['id']] = $m;
            }
            $types[] = [
                'id' => (int)$v['id'],
                'type_slug' => (string)$v['type_slug'],
                'type_label' => (string)$v['type_label'],
                'sell_price' => (float)$v['sell_price'],
                'min_sell_price' => (float)$v['min_sell_price'],
                'quantity' => (int)$v['quantity'],
                'is_low' => !empty($v['is_low']),
                'is_out' => !empty($v['is_out']),
                'barcode' => (string)$v['barcode'],
                'shelf_label' => (string)($v['shelf_label'] ?? ''),
                'place_label' => (string)($v['place_label'] ?? ''),
                'product_id' => (int)($v['product_id'] ?? 0),
                'barcode_code' => (string)($v['barcode'] ?? ''),
            ];
        }
        $models = array_values($allModels);
        usort($models, function ($a, $b) use ($matchedId) {
            if ($matchedId > 0) {
                if ((int)$a['id'] === $matchedId) {
                    return -1;
                }
                if ((int)$b['id'] === $matchedId) {
                    return 1;
                }
            }
            return strcmp((string)$a['label'], (string)$b['label']);
        });
        $prices = []; // مش بنبعت أسعار للموظف
        $anyLow = false;
        $anyStock = false;
        foreach ($types as $t) {
            $anyLow = $anyLow || $t['is_low'];
            $anyStock = $anyStock || $t['quantity'] > 0;
        }
        $source = 'manual';
        foreach (($first['models'] ?? []) as $m) {
            if (($m['source'] ?? '') === 'zeus') {
                $source = 'zeus';
                break;
            }
        }
        $card = $first;
        $card['group_key'] = $group['key'];
        foreach ($types as $i => $t) {
            $orig = $group['variants'][$i] ?? null;
            if ($orig) {
                $types[$i]['width_mm'] = round((float)($orig['width_mm'] ?? 0), 2);
                $types[$i]['height_mm'] = round((float)($orig['height_mm'] ?? 0), 2);
                $types[$i]['low_stock_threshold'] = (int)($orig['low_stock_threshold'] ?? 3);
                $types[$i]['product_id'] = (int)($orig['product_id'] ?? 0);
            }
        }
        $card['types'] = $types;
        $card['size_label'] = $group['size_label'];
        $card['diag_inch'] = $group['diag_inch'];
        $card['types'] = $types;
        $card['type_slugs'] = array_column($types, 'type_slug');
        // الموظف مبيشوفش أسعار خالص — بس الأنواع والرف
        $card['type_label'] = implode(' · ', array_map(fn($t) => (string)($t['type_label'] ?? ''), $types));
        $card['place_label'] = $card['place_label'] ?? 'غير محدد';
        $card['shelf_label'] = $card['shelf_label'] ?? 'غير محدد';
        $card['sources'] = $source;
        $card['models'] = $models;
        $card['model_count'] = count($models);
        $card['first_model'] = $models[0]['label'] ?? '';
        // the card answers "which glass is this?": the sheet/group name, then the widest device family
        $sheet = '';
        if (preg_match('/^(ZS-[A-Z0-9]+)-/', (string)($first['barcode'] ?? ''), $mm)) {
            $sheet = $mm[1];
        }
        // عنوان الكارت = اسم جهاز حقيقي من الكتالوج. اسم الشيت/المورد هو باركود جوه النظام بس،
        // ومبيظهرش للمستخدم في أي مكان.
        if ($matchedModel) {
            $card['card_title'] = labelForModel($matchedModel);
        } elseif ($models) {
            $brands = [];
            foreach ($models as $m) {
                $brands[(string)$m['brand']] = true;
            }
            $card['card_title'] = count($brands) === 1
                ? (string)array_key_first($brands)
                : (string)$models[0]['label'];
        } elseif ($glassNo[(int)$first['id']] ?? null) {
            $card['card_title'] = glassLabel($pdo, (int)$glassNo[(int)$first['id']]);
        } else {
            $card['card_title'] = (string)($group['size_label'] ?? '');
        }
        $card['glass_no'] = $glassNo[(int)$first['id']] ?? ($glassNo[(int)($types[0]['id'] ?? 0)] ?? null);
        $card['quantity'] = array_sum(array_map(fn($t) => (int)$t['quantity'], $types));
        $card['is_low'] = $anyLow;
        $card['is_out'] = !$anyStock;
        $card['display_name'] = trim($group['size_label']);
        $out[] = $card;
    }
    usort($out, function ($a, $b) {
        if ($a['model_count'] === $b['model_count']) {
            return $b['height_mm'] <=> $a['height_mm'];
        }
        return $b['model_count'] <=> $a['model_count'];
    });
    return $out;
}

/** ranks each card by the best position of its devices in the search results */
function rankCardsByHits(array $cards, array $hits): array
{
    $rank = [];
    foreach ($hits as $i => $h) {
        $rank[(int)$h['id']] = $i;
    }
    foreach ($cards as &$card) {
        $best = PHP_INT_MAX;
        foreach (($card['models'] ?? []) as $m) {
            $r = $rank[(int)$m['id']] ?? PHP_INT_MAX;
            if ($r < $best) {
                $best = $r;
            }
        }
        $card['rank'] = $best;
    }
    unset($card);
    // re-sort: the card of the best-ranked device comes first
    usort($cards, function ($a, $b) {
        $ra = $a['rank'] ?? PHP_INT_MAX;
        $rb = $b['rank'] ?? PHP_INT_MAX;
        if ($ra !== $rb) {
            return $ra <=> $rb;
        }
        return $b['model_count'] <=> $a['model_count'];
    });
    return $cards;
}

/**
 * الموظف بيكتب اسم الجهاز وبيطلعله الرف بتاعه.
 * بيرجّع الرف + رقم الزجاجة + اسم الزجاجة، ومفيش أي سعر.
 */
/** بيضمن إن كود الرف موجود في جدول الرفوف عشان يظهر في الاختيارات */
function ensureShelfRow(PDO $pdo, string $code, ?string $label): void
{
    $code = trim($code);
    if ($code === '') {
        return;
    }
    $st = $pdo->prepare('SELECT id FROM shelves WHERE shelf_code = ?');
    $st->execute([$code]);
    $id = (int)$st->fetchColumn();
    if ($id > 0) {
        if ($label !== null && $label !== '') {
            $pdo->prepare('UPDATE shelves SET label = ? WHERE id = ?')->execute([$label, $id]);
        }
        return;
    }
    try {
        $pdo->prepare('INSERT INTO shelves (shelf_code, label, sort_order) VALUES (?, ?, 100)')->execute([$code, $label]);
    } catch (Throwable $e) {
        // موجود بالفعل
    }
}

/** بيشيل أي سعر من أي رد بيروح للموظف: البيانات دي للمدير بس */
function stripEmployeePrices($rows)
{
    if (!is_array($rows)) {
        return $rows;
    }
    $drop = ['sell_price', 'purchase_price', 'min_sell_price', 'price_max', 'prices', 'price_label', 'cost_price', 'has_multi_price'];
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            $out[] = $row;
            continue;
        }
        foreach ($drop as $k) {
            unset($row[$k]);
        }
        foreach (['types', 'protectors'] as $listKey) {
            if (isset($row[$listKey]) && is_array($row[$listKey])) {
                foreach ($row[$listKey] as $i => $item) {
                    if (is_array($item)) {
                        foreach ($drop as $k) {
                            unset($row[$listKey][$i][$k]);
                        }
                    }
                }
            }
        }
        $out[] = $row;
    }
    return $out;
}

/** اسم رقم الزجاجة كما هو مخزّن (اسم أجهزة، مش اسم مورد) */
function glassLabel(PDO $pdo, int $glassNo): string
{
    if ($glassNo <= 0) {
        return '';
    }
    try {
        $st = $pdo->prepare('SELECT label FROM screen_glasses WHERE glass_no = ? LIMIT 1');
        $st->execute([$glassNo]);
        return (string)$st->fetchColumn();
    } catch (Throwable $e) {
        return '';
    }
}

function locateDevice(PDO $pdo, string $q, int $onlyModelId = 0): array
{
    $q = trim($q);
    if ($q === '' && $onlyModelId <= 0) {
        return [];
    }
    $like = '%' . $q . '%';
    if ($onlyModelId > 0) {
        $st = $pdo->prepare('
            SELECT d.id, d.brand, d.model_name, m.glass_no, g.label, g.shelf_code, g.drawer_label
            FROM device_models d
            LEFT JOIN device_glass_map m ON m.device_id = d.id
            LEFT JOIN screen_glasses g ON g.glass_no = m.glass_no AND g.is_active = 1
            WHERE d.is_active = 1 AND d.id = ?
            LIMIT 1
        ');
        $st->execute([$onlyModelId]);
        $rows = [];
        foreach ($st->fetchAll() as $r) {
            $rows[] = locateRow($r);
        }
        return mergeLocateRows($rows);
    }
    $st = $pdo->prepare('
        SELECT d.id, d.brand, d.model_name, m.glass_no, g.label, g.shelf_code, g.drawer_label
        FROM device_models d
        LEFT JOIN device_glass_map m ON m.device_id = d.id
        LEFT JOIN screen_glasses g ON g.glass_no = m.glass_no AND g.is_active = 1
        WHERE d.is_active = 1 AND (d.model_name LIKE ? OR d.brand LIKE ? OR (d.brand || \' \' || d.model_name) LIKE ?)
        ORDER BY (d.model_name = ?) DESC, LENGTH(d.model_name) ASC
        LIMIT 25
    ');
    $st->execute([$like, $like, $like, $q]);
    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $rows[] = locateRow($r);
    }
    return mergeLocateRows($rows);
}

/**
 * سطر إجابة البحث: الجهاز نفسه هو الاسم اللي بيتعرض.
 * الجهاز الواحد ممكن يبقى على أكتر من رقم — بنعرضه مرة واحدة بأرقامه كلها.
 */
function locateRow(array $r): array
{
    $shelf = trim((string)($r['shelf_code'] ?? '') . ((string)($r['drawer_label'] ?? '') !== '' ? ' - ' . $r['drawer_label'] : ''));
    return [
        'id' => (int)$r['id'],
        'brand' => (string)$r['brand'],
        'model_name' => (string)$r['model_name'],
        'label' => trim($r['brand'] . ' ' . $r['model_name']),
        'glass_no' => $r['glass_no'] !== null ? (int)$r['glass_no'] : null,
        'glass_numbers' => $r['glass_no'] !== null ? [(int)$r['glass_no']] : [],
        'glass_label' => (string)($r['label'] ?? ''),
        'shelf' => $shelf,
        'shelf_code' => (string)($r['shelf_code'] ?? ''),
        'drawer_label' => (string)($r['drawer_label'] ?? ''),
    ];
}

/** نفس الجهاز على أكتر من رقم = سطر واحد بأرقامه كلها */
function mergeLocateRows(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        if (!isset($out[$id])) {
            $out[$id] = $row;
            continue;
        }
        foreach ($row['glass_numbers'] as $no) {
            if (!in_array($no, $out[$id]['glass_numbers'], true)) {
                $out[$id]['glass_numbers'][] = $no;
            }
        }
        if ($out[$id]['shelf'] === '' && $row['shelf'] !== '') {
            $out[$id]['shelf'] = $row['shelf'];
            $out[$id]['shelf_code'] = $row['shelf_code'];
            $out[$id]['drawer_label'] = $row['drawer_label'];
            $out[$id]['glass_no'] = $row['glass_no'];
        }
        if ($out[$id]['glass_no'] === null) {
            $out[$id]['glass_no'] = $row['glass_no'];
        }
    }
    foreach ($out as &$row) {
        sort($row['glass_numbers']);
        $row['glass_count'] = count($row['glass_numbers']);
    }
    unset($row);
    return array_values($out);
}

/**
 * التقرير: كل زجاجة/مجموعة عندنا — نوعها، رفها، والاستوك بتاعها.
 * لو الاستوك صفر تبقى «ناقصة» وبتطلع في الملف عشان تتعرض على المورد.
 * الأعمدة: اسم الجهاز الأساسي | التوافقات | الكمية
 */
function glassStockReport(PDO $pdo, bool $onlyMissing = false): array
{
    $rows = $pdo->query('SELECT * FROM screen_glasses WHERE is_active = 1 ORDER BY glass_no ASC')->fetchAll();
    if (!$rows) {
        return [];
    }
    $nos = array_map(fn($r) => (int)$r['glass_no'], $rows);
    $in = implode(',', $nos);

    // أجهزة كل رقم (التوافقات) — للعرض في التقرير
    $members = [];
    foreach ($pdo->query("
        SELECT m.glass_no, d.brand, d.model_name
        FROM device_glass_map m
        INNER JOIN device_models d ON d.id = m.device_id AND d.is_active = 1
        WHERE m.glass_no IN ($in)
        ORDER BY d.brand ASC, d.model_name ASC
    ") as $r) {
        $members[(int)$r['glass_no']][] = labelForModel($r);
    }

    $out = [];
    foreach ($rows as $r) {
        $no = (int)$r['glass_no'];
        // العدد الإجمالي اللي الأدمن كتبه — مفيش تقسيم أنواع
        $qty = (int)($r['total_qty'] ?? 0);
        $missing = $qty <= 0;
        if ($onlyMissing && !$missing) {
            continue;
        }
        $list = $members[$no] ?? [];
        $out[] = [
            'glass_no' => $no,
            'main_device' => (string)($r['label'] ?? ''),
            'compatible' => implode(' • ', $list),
            'compatible_count' => count($list),
            'shelf' => trim((string)($r['shelf_code'] ?? '') . ((string)($r['drawer_label'] ?? '') !== '' ? ' - ' . $r['drawer_label'] : '')),
            'quantity' => $qty,
            'pieces' => $qty,
            'missing' => $missing,
            'types' => [],
        ];
    }
    return $out;
}

/** بيكتب ملف Excel حقيقي (xlsx) من غير أي مكتبة خارجية */
/**
 * ملف اكسل بسيط من غير أي مكتبة خارجية.
 * $extraSheets: ['اسم الشيت' => ['header' => [...], 'rows' => [[...], ...]]]
 */
function writeXlsx(string $path, array $header, array $rows, string $sheetName = 'Screens', array $extraSheets = []): bool
{
    $col = static function (int $n): string {
        $out = '';
        while ($n > 0) {
            $n--;
            $out = chr(65 + ($n % 26)) . $out;
            $n = intdiv($n, 26);
        }
        return $out;
    };
    $esc = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_XML1, 'UTF-8');

    $sheetXml = static function (array $head, array $body) use ($col, $esc): string {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0" rightToLeft="1">'
            . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
            . '</sheetView></sheetViews>'
            . '<cols><col min="1" max="1" width="8" customWidth="1"/>'
            . '<col min="2" max="2" width="22" customWidth="1"/>'
            . '<col min="3" max="3" width="34" customWidth="1"/>'
            . '<col min="4" max="4" width="40" customWidth="1"/></cols><sheetData>';
        $line = 1;
        $xml .= '<row r="1">';
        foreach ($head as $i => $h) {
            $xml .= '<c r="' . $col($i + 1) . '1" t="inlineStr" s="1"><is><t>' . $esc($h) . '</t></is></c>';
        }
        $xml .= '</row>';
        foreach ($body as $row) {
            $line++;
            $xml .= '<row r="' . $line . '">';
            $i = 0;
            foreach ($row as $v) {
                $i++;
                $ref = $col($i) . $line;
                if (is_int($v) || is_float($v)) {
                    $xml .= '<c r="' . $ref . '"><v>' . $v . '</v></c>';
                } else {
                    $xml .= '<c r="' . $ref . '" t="inlineStr"><is><t>' . $esc($v) . '</t></is></c>';
                }
            }
            $xml .= '</row>';
        }
        return $xml . '</sheetData></worksheet>';
    };

    $sheets = [mb_substr($sheetName !== '' ? $sheetName : 'Sheet1', 0, 28) => ['header' => $header, 'rows' => $rows]];
    foreach ($extraSheets as $name => $data) {
        if (!is_array($data)) {
            continue;
        }
        $sheets[mb_substr((string)$name, 0, 28)] = [
            'header' => $data['header'] ?? [],
            'rows' => $data['rows'] ?? [],
        ];
    }

    $sheetTags = '';
    $sheetRels = '';
    $overrides = '';
    $parts = [];
    $i = 0;
    foreach ($sheets as $name => $data) {
        $i++;
        $sheetTags .= '<sheet name="' . $esc($name) . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
        $sheetRels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        $overrides .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $parts['xl/worksheets/sheet' . $i . '.xml'] = $sheetXml($data['header'], $data['rows']);
    }

    $files = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' . $overrides . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $sheetTags . '</sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $sheetRels . '<Relationship Id="rId99" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
        'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs></styleSheet>',
    ];
    foreach ($parts as $name => $body) {
        $files[$name] = $body;
    }

    if (!class_exists('ZipArchive')) {
        return false;
    }
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return false;
    }
    foreach ($files as $name => $body) {
        $zip->addFromString($name, $body);
    }
    return $zip->close();
}

/* -------------------------------------------------------------- GET actions */

if ($method === 'GET') {
    if ($action === 'list') {
        $missing = ($_GET['missing'] ?? '') === '1';
        $typeSlug = trim((string)($_GET['type'] ?? ''));
        $brand = trim((string)($_GET['brand'] ?? ''));
        $withTablets = ($_GET['tablets'] ?? '') === '1';
        $where = ['is_active = 1', 'width_mm >= 50'];
        if (!$withTablets) {
            $where[] = '(diag_inch IS NULL OR diag_inch < 7.2)';
        }
        $params = [];
        if ($missing) {
            $where[] = screenQtyExpr() . ' <= low_stock_threshold';
        }
        if ($typeSlug !== '') {
            $where[] = 'type_slug = ?';
            $params[] = $typeSlug;
        }
        if ($brand !== '') {
            $where[] = 'id IN (SELECT c.screen_id FROM screen_compatibility c INNER JOIN device_models m ON m.id = c.model_id WHERE m.brand = ?)';
            $params[] = $brand;
        }
        $perPage = (int)($_GET['per_page'] ?? 24);
        if ($perPage < 6) {
            $perPage = 24;
        }
        if ($perPage > 120) {
            $perPage = 120;
        }
        $whereSql = ' WHERE ' . implode(' AND ', $where);
        // one card per piece of glass: build every card, then paginate the cards
        $sql = 'SELECT * FROM screen_protectors' . $whereSql
            . ' ORDER BY (SELECT COUNT(*) FROM screen_compatibility c WHERE c.screen_id = screen_protectors.id) DESC, height_mm DESC, width_mm DESC, ' . typeOrderExpr();
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = array_map(fn($r) => screenRow($r, $en), $stmt->fetchAll());
        $rows = decorateScreens($pdo, $rows);
        $rows = groupScreenRows($pdo, $rows, $en);
        $totalCount = count($rows);
        $page = max(1, (int)($_GET['page'] ?? 1));
        $offset = ($page - 1) * $perPage;
        $rows = array_slice($rows, $offset, $perPage);

        $stats = [
            'cards' => $totalCount,
            'sizes' => (int)$pdo->query('SELECT COUNT(*) FROM (SELECT width_mm, height_mm FROM screen_protectors WHERE is_active = 1 AND width_mm >= 50 AND (diag_inch IS NULL OR diag_inch < 7.2) GROUP BY width_mm, height_mm) t')->fetchColumn(),
            'types' => count(screenTypes($pdo)),
            'total' => (int)$pdo->query('SELECT COUNT(*) FROM screen_protectors WHERE is_active = 1')->fetchColumn(),
            'units' => (int)$pdo->query('SELECT COALESCE(SUM(' . screenQtyExpr() . '), 0) FROM screen_protectors')->fetchColumn(),
            'missing' => (int)$pdo->query('SELECT COUNT(*) FROM screen_protectors WHERE is_active = 1 AND ' . screenQtyExpr() . ' <= low_stock_threshold')->fetchColumn(),
            'devices' => (int)$pdo->query('SELECT COUNT(*) FROM device_models WHERE is_active = 1')->fetchColumn(),
        ];
        $typeOut = [];
        foreach (screenTypes($pdo) as $t) {
            $typeOut[] = [
                'slug' => $t['slug'],
                'name_ar' => $t['name_ar'],
                'name_en' => $t['name_en'],
                'label' => typeLabel($t, $en),
                'sort_order' => (int)$t['sort_order'],
            ];
        }
        // الموظف مبياخدش أسعار من السيرفر أصلاً — الكروت بتتقلّم قبل ما تتبعت
        if (!$isAdmin) {
            $rows = stripEmployeePrices($rows);
        }
        jsonResponse([
            'ok' => true,
            'screens' => $rows,
            'total' => $totalCount,
            'page' => $page,
            'per_page' => $perPage,
            'stats' => $stats,
            'types' => $typeOut,
            'is_admin' => $isAdmin,
        ]);
    }

    /** free-text search: any spelling, order, typo or Arabic transliteration finds the device */
    /** the numbered glasses: every number, its protectors and its phones */
    if ($action === 'glasses') {
        $q = trim((string)($_GET['q'] ?? ''));
        $list = glassList($pdo, $q, 400);
        jsonResponse([
            'ok' => true,
            'glasses' => $list,
            'total' => count($list),
            'next_no' => nextGlassNumber($pdo),
        ]);
    }

    if ($action === 'missing_report') {
        $rows = glassStockReport($pdo, ($_GET['all'] ?? '') !== '1');
        $total = array_sum(array_map(fn($r) => (int)$r['pieces'], $rows));
        jsonResponse(['ok' => true, 'rows' => $rows, 'count' => count($rows), 'pieces' => $total, 'currency' => 'EGP']);
    }
    if ($action === 'export_missing') {
        // كل الأرقام بكل الأعداد — «الناقص» اللي عدده صفر
        $rows = glassStockReport($pdo, false);
        $table = [];
        foreach ($rows as $r) {
            $table[] = [(string)$r['main_device'], (string)$r['compatible'], (string)$r['shelf'], (int)$r['quantity']];
        }
        // شيت تاني: كل موديلات الموبايل من الشركات اللي بنبيع لها — عشان نطابق اللي عندنا
        $deviceTable = [];
        $n = 0;
        foreach ($pdo->query('SELECT brand, model_name FROM device_models
                              WHERE is_active = 1 ORDER BY brand ASC, model_name ASC') as $d) {
            $n++;
            $deviceTable[] = [$n, (string)$d['brand'], (string)$d['model_name']];
        }
        $file = sys_get_temp_dir() . '/asly_screens_' . date('Ymd_His') . '.xlsx';
        $built = false;
        try {
            $built = writeXlsx(
                $file,
                ['اسم الجهاز الأساسي', 'التوافقات', 'الرف', 'العدد'],
                $table,
                'الاسكرينات',
                ['كل الموديلات' => ['header' => ['اسم', 'الماركة', 'الموديل'], 'rows' => $deviceTable]]
            );
        } catch (Throwable $e) {
            $built = false;
        }
        if (!$built || !is_file($file) || filesize($file) === 0) {
            jsonResponse(['ok' => false, 'error' => $en ? 'Could not build the Excel file.' : 'مش قادر أبني ملف الاكسل.'], 500);
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="asly-missing-screens-' . date('Y-m-d') . '.xlsx"');
        header('Content-Length: ' . filesize($file));
        header('Cache-Control: no-store');
        readfile($file);
        @unlink($file);
        exit;
    }
    if ($action === 'locate') {
        $q = (string)($_GET['q'] ?? '');
        $mid = (int)($_GET['model_id'] ?? 0);
        $rows = locateDevice($pdo, $q, $mid);
        jsonResponse(['ok' => true, 'query' => $q, 'model_id' => $mid, 'results' => $rows]);
    }
    if ($action === 'glass') {
        $no = (int)($_GET['no'] ?? 0);
        $glass = glassDetail($pdo, $no);
        if (!$glass) {
            jsonResponse(['ok' => false, 'error' => $en ? 'No glass with this number.' : 'مفيش زجاجة بالرقم ده.'], 404);
        }
        jsonResponse(['ok' => true, 'glass' => $glass]);
    }

    if ($action === 'search') {
        $q = trim((string)($_GET['q'] ?? ''));
        $typeFilter = trim((string)($_GET['type'] ?? ''));
        $limit = min(30, max(4, (int)($_GET['limit'] ?? 12)));
        if ($q === '') {
            jsonResponse(['ok' => true, 'query' => '', 'hits' => [], 'screens' => [], 'is_admin' => $isAdmin]);
        }
        $hits = searchModels($pdo, $q, $limit);
        $screens = [];
        $withProtector = 0;
        if ($hits) {
            $ids = array_map(fn($h) => (int)$h['id'], $hits);
            $safe = implode(',', $ids);
            $where = ['s.is_active = 1', "c.model_id IN ({$safe})"];
            $params = [];
            if ($typeFilter !== '') {
                $where[] = 's.type_slug = ?';
                $params[] = $typeFilter;
            }
            $stmt = $pdo->prepare('
                SELECT DISTINCT s.* FROM screen_protectors s
                INNER JOIN screen_compatibility c ON c.screen_id = s.id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY (s.diag_inch >= 7) ASC, s.height_mm DESC, s.width_mm DESC, ' . typeOrderExpr('s') . '
            ');
            $stmt->execute($params);
            $rows = array_map(fn($r) => screenRow($r, $en), $stmt->fetchAll());
            if ($rows) {
                $rows = decorateScreens($pdo, $rows);
                $screens = groupScreenRows($pdo, $rows, $en, null);
                $screens = rankCardsByHits($screens, $hits);
                $hitRank = [];
                foreach ($hits as $i => $h) {
                    $hitRank[(int)$h['id']] = $i;
                }
                // each card is titled by its own best-ranked device; ties break alphabetically
                foreach ($screens as &$sc) {
                    $opts = $sc['models'] ?? [];
                    usort($opts, function ($a, $b) use ($hitRank) {
                        $ra = $hitRank[(int)$a['id']] ?? PHP_INT_MAX;
                        $rb = $hitRank[(int)$b['id']] ?? PHP_INT_MAX;
                        if ($ra !== $rb) {
                            return $ra <=> $rb;
                        }
                        return strcmp((string)$a['label'], (string)$b['label']);
                    });
                    $sc['models'] = $opts;
                    $top = $opts[0] ?? null;
                    if ($top) {
                        $sc['first_model'] = $top['label'];
                        $sc['card_title'] = $top['label'];
                        $sc['device_label'] = $top['label'];
                        $sc['matched_model'] = $top;
                    }
                }
                unset($sc);
                $withProtector = count($screens);
            }
        }
        jsonResponse([
            'ok' => true,
            'query' => $q,
            'hits' => $hits,
            'screens' => $isAdmin ? $screens : stripEmployeePrices($screens),
            'with_protector' => $withProtector,
            'model' => $hits[0] ?? null,
            'is_admin' => $isAdmin,
        ]);
    }

    if ($action === 'search_by_model') {
        $q = trim((string)($_GET['q'] ?? ''));
        $modelId = (int)($_GET['model_id'] ?? 0);
        $typeFilter = trim((string)($_GET['type'] ?? ''));
        $model = null;
        if ($modelId > 0) {
            $ms = $pdo->prepare('SELECT * FROM device_models WHERE id = ?');
            $ms->execute([$modelId]);
            $model = $ms->fetch() ?: null;
        } elseif ($q !== '') {
            $model = findModel($pdo, $q);
        }
        if (!$model) {
            jsonResponse([
                'ok' => true,
                'model' => null,
                'suggestions' => $q !== '' ? suggestModels($pdo, $q) : [],
                'screens' => [],
                'is_admin' => $isAdmin,
            ]);
        }
        $where = ['s.is_active = 1', 'c.model_id = ?'];
        $params = [(int)$model['id']];
        if ($typeFilter !== '') {
            $where[] = 's.type_slug = ?';
            $params[] = $typeFilter;
        }
        $stmt = $pdo->prepare('
            SELECT s.* FROM screen_protectors s
            INNER JOIN screen_compatibility c ON c.screen_id = s.id
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY (s.diag_inch >= 7) ASC, s.width_mm DESC, s.height_mm DESC, ' . typeOrderExpr('s') . '
        ');
        $stmt->execute($params);
        $rows = array_map(fn($r) => screenRow($r, $en), $stmt->fetchAll());
        $rows = decorateScreens($pdo, $rows);
        // one card per glass: the three types of the same size are variants of a single card
        $deviceLabel = labelForModel($model);
        $rows = groupScreenRows($pdo, $rows, $en, $model);
        $modelId = (int)$model['id'];
        foreach ($rows as &$r) {
            $r['device_label'] = $deviceLabel;
            $r['matched_model'] = [
                'id' => (int)$model['id'],
                'label' => $deviceLabel,
                'screen_inch' => $model['screen_inch'] !== null ? (float)$model['screen_inch'] : null,
            ];
        }
        unset($r);
        $alts = [];
        if ($q !== '') {
            foreach (suggestModels($pdo, $q, 7) as $alt) {
                if ((int)$alt['id'] === (int)$model['id']) {
                    continue;
                }
                $alts[] = $alt;
            }
        }
        jsonResponse([
            'ok' => true,
            'model' => [
                'id' => (int)$model['id'],
                'brand' => $model['brand'],
                'model_name' => $model['model_name'],
                'model_name_ar' => $model['model_name_ar'],
                'screen_inch' => $model['screen_inch'] !== null ? (float)$model['screen_inch'] : null,
                'width_mm' => $model['width_mm'] !== null ? (float)$model['width_mm'] : null,
                'height_mm' => $model['height_mm'] !== null ? (float)$model['height_mm'] : null,
                'label' => $deviceLabel,
            ],
            'suggestions' => $alts,
            'screens' => $rows,
            'is_admin' => $isAdmin,
        ]);
    }

    if ($action === 'models') {
        $q = trim((string)($_GET['q'] ?? ''));
        $limit = min(60, max(5, (int)($_GET['limit'] ?? 30)));
        $brand = trim((string)($_GET['brand'] ?? ''));
        if ($q !== '') {
            $list = suggestModels($pdo, $q, $limit);
            jsonResponse(['ok' => true, 'models' => $list]);
        }
        $sql = 'SELECT * FROM device_models WHERE is_active = 1';
        $params = [];
        if ($brand !== '') {
            $sql .= ' AND brand = ?';
            $params[] = $brand;
        }
        $sql .= ' ORDER BY brand ASC, model_name ASC LIMIT ' . $limit;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        $glassMap = [];
        if ($rows) {
            try {
                $in = implode(',', array_map(fn($m) => (int)$m['id'], $rows));
                foreach ($pdo->query("SELECT device_id, glass_no FROM device_glass_map WHERE device_id IN ($in) ORDER BY glass_no") as $r) {
                    $glassMap[(int)$r['device_id']][] = (int)$r['glass_no'];
                }
            } catch (Throwable $e) {
                $glassMap = [];
            }
        }
        $out = [];
        foreach ($rows as $m) {
            $out[] = [
                'id' => (int)$m['id'],
                'brand' => $m['brand'],
                'model_name' => $m['model_name'],
                'label' => labelForModel($m),
                'screen_inch' => $m['screen_inch'] !== null ? (float)$m['screen_inch'] : null,
                'glass_numbers' => $glassMap[(int)$m['id']] ?? [],
            ];
        }
        jsonResponse(['ok' => true, 'models' => $out]);
    }

    if ($action === 'brands') {
        // كل ماركة بعدد أجهزتها وعدد اللي عندهم اسكرينة — عشان الأدمن يبدأ من الماركة
        $rows = $pdo->query('
            SELECT d.brand,
                   COUNT(*) AS total,
                   SUM(CASE WHEN EXISTS (SELECT 1 FROM device_glass_map m WHERE m.device_id = d.id) THEN 1 ELSE 0 END) AS stocked
            FROM device_models d
            WHERE d.is_active = 1
            GROUP BY d.brand
            ORDER BY d.brand ASC
        ')->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['brand' => $r['brand'], 'total' => (int)$r['total'], 'stocked' => (int)$r['stocked']];
        }
        jsonResponse(['ok' => true, 'brands' => $out, 'total' => array_sum(array_column($out, 'total'))]);
    }

    /**
     * بحث فوري في كل الأجهزة: بيرجّع الماركة والموديل والصورة.
     * بيستخدمه مربع البحث اللي فوق في قسم الأجهزة.
     */
    if ($action === 'device_search') {
        $q = trim((string)($_GET['q'] ?? ''));
        $per = min(60, max(6, (int)($_GET['per_page'] ?? 12)));
        $page = max(1, (int)($_GET['page'] ?? 1));
        if ($q === '') {
            jsonResponse(['ok' => true, 'query' => '', 'devices' => [], 'total' => 0, 'page' => 1, 'pages' => 1]);
        }
        $like = '%' . $q . '%';
        $brand = trim((string)($_GET['brand'] ?? ''));
        $where = ['d.is_active = 1', '(d.model_name LIKE ? OR d.search_key LIKE ? OR d.brand LIKE ?)'];
        $params = [$like, mb_strtolower($q, 'UTF-8') . '%', $like];
        if ($brand !== '') {
            $where[] = 'LOWER(d.brand) = LOWER(?)';
            $params[] = $brand;
        }
        $sql = 'SELECT d.id, d.brand, d.model_name, d.screen_inch, d.image_url, d.image_slug, d.image_alt
                FROM device_models d WHERE ' . implode(' AND ', $where) . '
                ORDER BY (d.model_name = ?) DESC, (d.model_name LIKE ?) DESC, d.model_name ASC
                LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per);
        $params[] = $q;
        $params[] = $q . '%';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        // الدرج والعدد لكل نتيجة — استعلام واحد للصفحة كلها
        $glassMap = [];
        if ($rows) {
            $ids = implode(',', array_map(fn($r) => (int)$r['id'], $rows));
            foreach ($pdo->query("
                SELECT m.device_id, m.glass_no, g.shelf_code, g.drawer_label, g.total_qty
                FROM device_glass_map m
                LEFT JOIN screen_glasses g ON g.glass_no = m.glass_no
                WHERE m.device_id IN ($ids)
                ORDER BY m.glass_no ASC
            ")->fetchAll() as $g) {
                $drawer = (string)($g['drawer_label'] ?? '');
                $shelfCode = (string)($g['shelf_code'] ?? '');
                $glassMap[(int)$g['device_id']][] = [
                    'glass_no' => (int)$g['glass_no'],
                    'shelf_code' => $shelfCode,
                    'drawer' => $drawer,
                    'quantity' => (int)($g['total_qty'] ?? 0),
                    'shelf' => glassShelfLabel($shelfCode, $drawer),
                ];
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $r['image_real'] = deviceImageSlugFromCatalog((string)($r['image_slug'] ?? ''));
            $out[] = [
                'id' => (int)$r['id'],
                'brand' => (string)$r['brand'],
                'model_name' => (string)$r['model_name'],
                'label' => labelForModel($r),
                'image' => deviceImageSrc($r),
                'image_manual' => deviceManualImage($r),
                'slug' => (string)($r['image_slug'] ?? ''),
                'screen_inch' => $r['screen_inch'] !== null ? (float)$r['screen_inch'] : null,
                'glass_numbers' => array_map(fn($g) => $g['glass_no'], $glassMap[(int)$r['id']] ?? []),
                'glasses' => $glassMap[(int)$r['id']] ?? [],
            ];
        }
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM device_models d WHERE ' . implode(' AND ', $where));
        $cnt->execute(array_slice($params, 0, count($params) - 2));
        $total = (int)$cnt->fetchColumn();
        // مجموعة الجهاز اللي بحثت عنه: كل اللي معاه في نفس الدرج، وهو أول واحد
        $focusGroup = null;
        $focusId = (int)($out[0]['id'] ?? 0);
        if ($focusId > 0) {
            $drawerOfFirst = '';
            foreach (($out[0]['glasses'] ?? []) as $g) {
                if (trim((string)($g['drawer'] ?? '')) !== '') {
                    $drawerOfFirst = trim((string)$g['drawer']);
                    break;
                }
            }
            if ($drawerOfFirst !== '') {
                $mates = [];
                $qs = $pdo->prepare("
                    SELECT d.id FROM device_models d
                    INNER JOIN device_glass_map m ON m.device_id = d.id
                    INNER JOIN screen_glasses g ON g.glass_no = m.glass_no
                    WHERE d.is_active = 1 AND LOWER(TRIM(g.drawer_label)) = LOWER(?)
                    LIMIT 60
                ");
                $qs->execute([$drawerOfFirst]);
                $mateIds = array_map('intval', $qs->fetchAll(PDO::FETCH_COLUMN));
                if ($mateIds) {
                    $in = implode(',', $mateIds);
                    $ms = $pdo->query("SELECT d.id, d.brand, d.model_name, d.image_url, d.image_slug, d.image_alt,
                                              g.drawer_label, g.total_qty, m.glass_no
                                       FROM device_models d
                                       LEFT JOIN device_glass_map m ON m.device_id = d.id
                                       LEFT JOIN screen_glasses g ON g.glass_no = m.glass_no
                                       WHERE d.id IN ($in)
                                       ORDER BY (d.id = $focusId) DESC, d.model_name ASC");
                    foreach ($ms->fetchAll() as $m) {
                        $mm = $m;
                        $mm['image_real'] = deviceImageSlugFromCatalog((string)($m['image_slug'] ?? ''));
                        $mates[] = [
                            'id' => (int)$m['id'],
                            'brand' => (string)$m['brand'],
                            'model_name' => (string)$m['model_name'],
                            'label' => labelForModel($m),
                            'image' => deviceImageSrc($mm),
                            'image_manual' => deviceManualImage($mm),
                            'glass_no' => (int)($m['glass_no'] ?? 0),
                            'drawer' => trim((string)($m['drawer_label'] ?? '')),
                            'quantity' => (int)($m['total_qty'] ?? 0),
                        ];
                    }
                }
                $focusQty = 0;
                foreach ($mates as $mm) {
                    $focusQty = max($focusQty, (int)($mm['quantity'] ?? 0));
                }
                $focusGroup = [
                    'drawer' => $drawerOfFirst,
                    'quantity' => $focusQty,
                    'count' => count($mates),
                    'devices' => $mates,
                ];
            }
        }
        jsonResponse([
            'ok' => true,
            'query' => $q,
            'devices' => $out,
            'focus' => $focusGroup,
            'total' => $total,
            'page' => $page,
            'per_page' => $per,
            'pages' => max(1, (int)ceil($total / $per)),
        ]);
    }

    /**
     * كل أجهزة ماركة واحدة، مقسّمة مجموعات بالدرج.
     * الصفحات على المجموعات مش على الأجهزة: المجموعة بتيجي كاملة في صفحة واحدة
     * (عشان كل هواتف نفس الدرج يفضلوا مع بعض)، والحد الأقصى ١٢ كارت في الصفحة.
     */
    if ($action === 'brand_devices') {
        $brand = trim((string)($_GET['brand'] ?? ''));
        $q = trim((string)($_GET['q'] ?? ''));
        $page = max(1, (int)($_GET['page'] ?? 1));
        $per = min(120, max(6, (int)($_GET['per_page'] ?? 12)));
        if ($brand === '') {
            jsonResponse(['ok' => false, 'error' => $en ? 'Pick a brand.' : 'اختار ماركة.'], 400);
        }
        // الماركة مش حساسة لحالة الحروف (itel / Itel / ITEL)
        $where = ['d.is_active = 1', 'LOWER(d.brand) = LOWER(?)'];
        $params = [$brand];
        if ($q !== '') {
            $where[] = '(d.model_name LIKE ? OR d.search_key LIKE ?)';
            $params[] = '%' . $q . '%';
            $params[] = '%' . mb_strtolower($q) . '%';
        }
        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM device_models d WHERE ' . implode(' AND ', $where));
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();
        $stmt = $pdo->prepare('SELECT d.id, d.brand, d.model_name, d.device_kind, d.screen_inch, d.image_url, d.image_slug, d.image_alt FROM device_models d WHERE '
            . implode(' AND ', $where)
            // اللي عندنا له زجاجة بيظهر الأول، وبعده الأجهزة (مش التابلت) بالاسم
            . ' ORDER BY (EXISTS (SELECT 1 FROM device_glass_map m2 WHERE m2.device_id = d.id)) DESC,'
            . " (d.device_kind = 'tablet') ASC, d.model_name ASC");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        $out = [];
        if ($rows) {
            $ids = implode(',', array_map(fn($r) => (int)$r['id'], $rows));
            $map = [];
            foreach ($pdo->query("
                SELECT m.device_id, m.glass_no, g.label AS glass_label, g.shelf_code, g.drawer_label, g.total_qty
                FROM device_glass_map m
                LEFT JOIN screen_glasses g ON g.glass_no = m.glass_no
                WHERE m.device_id IN ($ids)
                ORDER BY m.glass_no ASC
            ") as $r) {
                $drawer = (string)($r['drawer_label'] ?? '');
                $shelfCode = (string)($r['shelf_code'] ?? '');
                $map[(int)$r['device_id']][] = [
                    'glass_no' => (int)$r['glass_no'],
                    'glass_label' => (string)($r['glass_label'] ?? ''),
                    'shelf_code' => $shelfCode,
                    'drawer' => $drawer,
                    'quantity' => (int)($r['total_qty'] ?? 0),
                    'shelf' => glassShelfLabel($shelfCode, $drawer),
                ];
            }
            foreach ($rows as $r) {
                $dev = labelForModel($r);
                $r['image_real'] = deviceImageSlugFromCatalog((string)($r['image_slug'] ?? ''));
                $out[] = [
                    'id' => (int)$r['id'],
                    'brand' => (string)$r['brand'],
                    'model_name' => (string)$r['model_name'],
                    'label' => $dev,
                    'device_kind' => (string)($r['device_kind'] ?? 'phone'),
                    'screen_inch' => $r['screen_inch'] !== null ? (float)$r['screen_inch'] : null,
                    'image' => deviceImageSrc($r),
                    'image_manual' => deviceManualImage($r),
                    'slug' => (string)($r['image_slug'] ?? ''),
                    'glass_numbers' => array_map(fn($g) => $g['glass_no'], $map[(int)$r['id']] ?? []),
                    'glasses' => $map[(int)$r['id']] ?? [],
                ];
            }
        }
        // المجموعات: كل درج = مجموعة، وباقي الأجهزة في مجموعة «من غير درج» في الآخر
        $grouped = [];
        foreach ($out as $dev) {
            $drawer = '';
            $qty = 0;
            foreach (($dev['glasses'] ?? []) as $g) {
                if (trim((string)($g['drawer'] ?? '')) !== '') {
                    $drawer = trim((string)$g['drawer']);
                    $qty = (int)($g['quantity'] ?? 0);
                    break;
                }
            }
            $key = $drawer !== '' ? 'd:' . mb_strtolower($drawer, 'UTF-8') : 'x:';
            if (!isset($grouped[$key])) {
                $grouped[$key] = ['drawer' => $drawer, 'quantity' => $qty, 'count' => 0, 'devices' => []];
            } else {
                // نفس الدرج بيتسجل على أكتر من زجاجة؟ العدد واحد للدرج — ناخد الأكبر
                $grouped[$key]['quantity'] = max((int)$grouped[$key]['quantity'], $qty);
            }
            $grouped[$key]['count']++;
            $grouped[$key]['devices'][] = [
                'id' => $dev['id'], 'brand' => $dev['brand'], 'model_name' => $dev['model_name'],
                'label' => $dev['label'], 'image' => $dev['image'], 'image_manual' => $dev['image_manual'],
                'glass_no' => (int)($dev['glass_numbers'][0] ?? 0), 'drawer' => $drawer, 'quantity' => $qty,
            ];
        }
        $allGroups = [];
        $noDrawer = null;
        foreach ($grouped as $g) {
            if ($g['drawer'] !== '') $allGroups[] = $g;
            else $noDrawer = $g;
        }
        usort($allGroups, fn($a, $b) => strnatcasecmp($a['drawer'], $b['drawer']));
        if ($noDrawer !== null) $allGroups[] = $noDrawer;

        // صفحات على المجموعات: أي مجموعة تبدأ في الصفحة تكمّل فيها لآخرها.
        // المجموعة الأكبر من صفحة كاملة (زي ماركة كلها من غير درج) هي اللي بتتقسم،
        // وبتاخد أول جزء منها المساحة الفاضلة في الصفحة الحالية.
        $pagesList = [];
        $curChunk = [];
        $curCards = 0;
        $flush = function () use (&$pagesList, &$curChunk, &$curCards) {
            if ($curChunk) {
                $pagesList[] = $curChunk;
                $curChunk = [];
                $curCards = 0;
            }
        };
        foreach ($allGroups as $g) {
            $n = (int)$g['count'];
            if ($n <= $per) {
                if ($curChunk && $curCards + $n > $per) $flush();
                $curChunk[] = $g;
                $curCards += $n;
                continue;
            }
            // مجموعة كبيرة: تتقسم على صفحات، والجزء الأول يكمل الصفحة الحالية
            $remainder = $g['devices'];
            $bigKey = $g['drawer'] !== '' ? 'd:' . mb_strtolower($g['drawer'], 'UTF-8') : 'x:';
            while ($remainder) {
                $room = $per - $curCards;
                if ($room <= 0) $flush();
                $room = $per - $curCards;
                $slice = array_splice($remainder, 0, $room);
                $gg = $g;
                $gg['devices'] = $slice;
                $gg['count'] = count($slice);
                $gg['split_key'] = $bigKey;
                $curChunk[] = $gg;
                $curCards += count($slice);
                if ($remainder) $flush();
            }
        }
        $flush();
        $pages = max(1, count($pagesList));
        if ($page > $pages) $page = $pages;
        $groupsOut = $pagesList[$page - 1] ?? [];
        // ترقيم الأجزاء للمجموعة اللي اتقسمت: (١/٣) (٢/٣) …
        $partTotals = [];
        foreach ($pagesList as $pg) {
            foreach ($pg as $gg) {
                if (!isset($gg['split_key'])) continue;
                $partTotals[$gg['split_key']] = ($partTotals[$gg['split_key']] ?? 0) + 1;
            }
        }
        $partSeen = [];
        foreach ($pagesList as $pi => $pg) {
            foreach ($pg as $gi => $gg) {
                if (!isset($gg['split_key'])) continue;
                $k = $gg['split_key'];
                $partSeen[$k] = ($partSeen[$k] ?? 0) + 1;
                if (isset($pagesList[$pi][$gi])) {
                    $pagesList[$pi][$gi]['part'] = $partSeen[$k];
                    $pagesList[$pi][$gi]['parts'] = $partTotals[$k];
                }
            }
        }
        $groupsOut = $pagesList[$page - 1] ?? [];
        // الأجهزة اللي في الصفحة دي بس — مش الماركة كلها
        $pageDevices = [];
        $seen = [];
        foreach ($groupsOut as $gg) {
            foreach (($gg['devices'] ?? []) as $pd) {
                if (!isset($seen[(int)$pd['id']])) {
                    $seen[(int)$pd['id']] = true;
                    $pageDevices[] = $pd;
                }
            }
        }
        jsonResponse([
            'ok' => true,
            'brand' => $brand,
            // الأجهزة الظاهرة في الصفحة دي (نفس اللي في المجموعات)
            'devices' => $pageDevices,
            'groups' => $groupsOut,
            'total' => $total,
            'page' => $page,
            'per_page' => $per,
            'pages' => $pages,
        ]);
    }

    /**
     * لوحة الرفوف: كل اسم جهاز = مجموعة لوحده (رقمه) — الرف + العدد الإجمالي بس.
     * مفيش أي تقسيم للأنواع هنا: الأدمن بيكتب «الرقم ده فيه كام اسكرينة» وخلاص.
     */
    if ($action === 'stock_board') {
        if (!$isAdmin) {
            jsonResponse(['ok' => false, 'error' => $en ? 'Admins only.' : 'للمدير بس.'], 403);
        }
        $q = trim((string)($_GET['q'] ?? ''));

        $rows = [];
        $stmt = $pdo->query('SELECT glass_no, label, shelf_code, drawer_label,
                                    COALESCE(total_qty, 0) AS total_qty
                             FROM screen_glasses WHERE is_active = 1 ORDER BY glass_no ASC');
        foreach ($stmt->fetchAll() as $r) {
            $no = (int)$r['glass_no'];
            $rows[$no] = [
                'glass_no' => $no,
                'glass_label' => (string)($r['label'] ?? ''),
                'shelf_code' => (string)($r['shelf_code'] ?? ''),
                'drawer_label' => (string)($r['drawer_label'] ?? ''),
                'device_count' => 0,
                'devices' => [],
                'quantity' => (int)$r['total_qty'],
            ];
        }

        // عدد الأجهزة اللي على نفس الرقم (مجموعة التوافق) — ولو جهاز واحد بس يبقى لوحده
        foreach ($pdo->query('SELECT m.glass_no, d.brand, d.model_name
                              FROM device_glass_map m
                              INNER JOIN device_models d ON d.id = m.device_id AND d.is_active = 1
                              ORDER BY d.brand ASC, d.model_name ASC') as $r) {
            $no = (int)$r['glass_no'];
            if (!isset($rows[$no])) {
                continue;
            }
            $rows[$no]['device_count']++;
            if (count($rows[$no]['devices']) < 40) {
                $rows[$no]['devices'][] = labelForModel($r);
            }
        }

        $list = array_values($rows);
        if ($q !== '') {
            $needle = mb_strtolower($q, 'UTF-8');
            $list = array_values(array_filter($list, function ($row) use ($needle) {
                $hay = mb_strtolower($row['glass_no'] . ' ' . $row['glass_label'] . ' '
                    . $row['shelf_code'] . ' ' . $row['drawer_label'] . ' '
                    . implode(' ', array_slice($row['devices'], 0, 40)), 'UTF-8');
                return mb_strpos($hay, $needle) !== false;
            }));
        }

        // قايمة الرفوف اللي عندك فعلًا — بتختار منها بدل ما تكتب
        $shelves = [];
        foreach ($pdo->query("SELECT DISTINCT shelf_code FROM screen_glasses
                             WHERE is_active = 1 AND shelf_code IS NOT NULL AND shelf_code <> ''
                             ORDER BY shelf_code ASC") as $r) {
            $shelves[] = (string)$r['shelf_code'];
        }

        $totalUnits = array_sum(array_column($list, 'quantity'));

        // الأسماء اللي لسه ملهاش رقم/مجموعة = بتقف لوحدها لحد ما تدخل مجموعة
        $soloWhere = "d.is_active = 1 AND NOT EXISTS (
            SELECT 1 FROM device_glass_map m
            INNER JOIN screen_glasses g ON g.glass_no = m.glass_no AND g.is_active = 1
            WHERE m.device_id = d.id
        )";
        $soloTotal = (int)$pdo->query("SELECT COUNT(*) FROM device_models d WHERE $soloWhere")->fetchColumn();
        $solo = [];
        $soloStmt = $pdo->query("SELECT d.id, d.brand, d.model_name FROM device_models d
                                 WHERE $soloWhere ORDER BY d.brand ASC, d.model_name ASC LIMIT 60");
        foreach ($soloStmt->fetchAll() as $d) {
            $solo[] = ['device_id' => (int)$d['id'], 'brand' => (string)$d['brand'], 'label' => labelForModel($d)];
        }

        jsonResponse([
            'ok' => true,
            'rows' => $list,
            'count' => count($list),
            'units' => (int)$totalUnits,
            'shelves' => $shelves,
            'solo' => $solo,
            'solo_total' => $soloTotal,
        ]);
    }

    if ($action === 'shelves') {
        $rows = $pdo->query('SELECT * FROM shelves ORDER BY sort_order ASC, shelf_code ASC')->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int)$r['id'], 'shelf_code' => $r['shelf_code'], 'label' => $r['label'] ?: $r['shelf_code']];
        }
        jsonResponse(['ok' => true, 'shelves' => $out]);
    }

    if ($action === 'types') {
        $out = [];
        foreach (screenTypes($pdo) as $t) {
            $p = typePrice($pdo, (string)$t['slug']);
            $row = [
                'slug' => $t['slug'],
                'name_ar' => $t['name_ar'],
                'name_en' => $t['name_en'],
                'label' => typeLabel($t, $en),
                'sort_order' => (int)$t['sort_order'],
                'is_active' => (int)$t['is_active'],
                'sell_price' => $p ? (float)$p['sell_price'] : 0.0,
                'cost_price' => $p && $isAdmin ? (float)$p['cost_price'] : 0.0,
                'min_sell_price' => $p ? (float)$p['min_sell_price'] : 0.0,
                'screens' => 0,
                'units' => 0,
            ];
            $stmt = $pdo->prepare('SELECT COUNT(*) AS c, COALESCE(SUM(' . screenQtyExpr() . '), 0) AS u FROM screen_protectors WHERE type_slug = ? AND is_active = 1');
            $stmt->execute([$t['slug']]);
            $agg = $stmt->fetch() ?: ['c' => 0, 'u' => 0];
            $row['screens'] = (int)$agg['c'];
            $row['units'] = (int)$agg['u'];
            $out[] = $row;
        }
        jsonResponse(['ok' => true, 'types' => $out, 'is_admin' => $isAdmin]);
    }

    if ($action === 'missing') {
        $rows = $pdo->query('
            SELECT * FROM screen_protectors
            WHERE is_active = 1 AND ' . screenQtyExpr() . ' <= low_stock_threshold
            ORDER BY ' . screenQtyExpr() . ' ASC, height_mm DESC, ' . typeOrderExpr() . '
        ')->fetchAll();
        $list = array_map(fn($r) => screenRow($r, $en), $rows);
        $list = decorateScreens($pdo, $list);
        jsonResponse(['ok' => true, 'screens' => $list, 'count' => count($list)]);
    }

    if ($action === 'get') {
        $id = (int)($_GET['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT * FROM screen_protectors WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            jsonResponse(['ok' => false, 'error' => $en ? 'Screen not found.' : 'الاسكرينة غير موجودة.'], 404);
        }
        $data = screenRow($row, $en);
        $data = decorateScreens($pdo, [$data])[0];
        jsonResponse(['ok' => true, 'screen' => $data]);
    }

    if ($action === 'lookup') {
        $code = trim((string)($_GET['code'] ?? ''));
        $stmt = $pdo->prepare('SELECT * FROM screen_protectors WHERE barcode = ? LIMIT 1');
        $stmt->execute([$code]);
        $row = $stmt->fetch();
        if (!$row) {
            jsonResponse(['ok' => true, 'found' => false, 'scanned_code' => $code]);
        }
        $data = screenRow($row, $en);
        $data = decorateScreens($pdo, [$data])[0];
        jsonResponse(['ok' => true, 'found' => true, 'screen' => $data, 'scanned_code' => $code]);
    }

    jsonResponse(['ok' => false, 'error' => 'Invalid request.'], 400);
}

$input = $_POST;
$raw = file_get_contents('php://input');
if ($raw && empty($_POST)) {
    $json = json_decode($raw, true);
    if (is_array($json)) {
        $input = $json;
    }
}

if ($method !== 'POST') {
    jsonResponse(['ok' => false, 'error' => 'Invalid request.'], 400);
}

/* ------------------------------------------------------------- POST actions */

if ($action === 'save_type') {
    $slug = strtolower(trim((string)($input['slug'] ?? '')));
    $nameAr = trim((string)($input['name_ar'] ?? ''));
    $nameEn = trim((string)($input['name_en'] ?? ''));
    if ($nameAr === '' && $nameEn === '') {
        // الأدمن بيكتب اسم النوع بس
        $nameAr = trim((string)($input['name'] ?? ''));
    }
    $sort = (int)($input['sort_order'] ?? 0);
    if ($slug === '') {
        $slug = preg_replace('/[^a-z0-9]+/', '_', strtolower($nameEn ?: $nameAr)) ?: '';
        $slug = trim((string)$slug, '_');
        if ($slug === '') {
            // اسم عربي بس (مات، نانو…): مفيش حروف لاتينية نعمل منها slug، فبنولّد واحد ثابت
            $slug = 'type_' . substr(md5($nameAr . '|' . $nameEn), 0, 8);
        }
    }
    if ($slug === '' || ($nameAr === '' && $nameEn === '')) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Type name is required.' : 'اسم النوع مطلوب.'], 400);
    }
    if ($sort <= 0) {
        $sort = 10 * (1 + (int)$pdo->query('SELECT COUNT(*) FROM screen_types')->fetchColumn());
    }
    $exists = $pdo->prepare('SELECT slug FROM screen_types WHERE slug = ?');
    $exists->execute([$slug]);
    if ($exists->fetchColumn()) {
        $pdo->prepare('UPDATE screen_types SET name_ar = ?, name_en = ?, sort_order = ?, notes = ? WHERE slug = ?')
            ->execute([$nameAr ?: $nameEn, $nameEn ?: $nameAr, $sort, $input['notes'] ?? null, $slug]);
    } else {
        $pdo->prepare('INSERT INTO screen_types (slug, name_ar, name_en, sort_order, notes) VALUES (?, ?, ?, ?, ?)')
            ->execute([$slug, $nameAr ?: $nameEn, $nameEn ?: $nameAr, $sort, $input['notes'] ?? null]);
    }
    $sell = round((float)($input['sell_price'] ?? -1), 2);
    $cost = round((float)($input['cost_price'] ?? 0), 2);
    $minSell = round((float)($input['min_sell_price'] ?? 0), 2);
    if ($sell >= 0) {
        if ($minSell <= 0) {
            $minSell = round($sell * 0.9, 2);
        }
        $pdo->prepare('DELETE FROM screen_type_prices WHERE type_slug = ?')->execute([$slug]);
        $pdo->prepare('INSERT INTO screen_type_prices (type_slug, size_tier, sell_price, cost_price, min_sell_price) VALUES (?, 0, ?, ?, ?)')
            ->execute([$slug, $sell, $cost, $minSell]);
    }
    // reprice every screen of this type
    $pdo->prepare('UPDATE screen_protectors SET sell_price = COALESCE((SELECT t.sell_price FROM screen_type_prices t WHERE t.type_slug = screen_protectors.type_slug ORDER BY t.size_tier ASC LIMIT 1), sell_price), purchase_price = COALESCE((SELECT t.cost_price FROM screen_type_prices t WHERE t.type_slug = screen_protectors.type_slug ORDER BY t.size_tier ASC LIMIT 1), purchase_price), min_sell_price = COALESCE((SELECT t.min_sell_price FROM screen_type_prices t WHERE t.type_slug = screen_protectors.type_slug ORDER BY t.size_tier ASC LIMIT 1), min_sell_price) WHERE type_slug = ?')
        ->execute([$slug]);
    $ids = $pdo->prepare('SELECT id FROM screen_protectors WHERE type_slug = ?');
    $ids->execute([$slug]);
    foreach ($ids->fetchAll() as $row) {
        syncScreenToProduct($pdo, (int)$row['id'], $en);
    }
    // compatibility never comes from the screen size: the ZEUS sheets and the admin's own links own it
    jsonResponse(['ok' => true, 'message' => $en ? 'Type saved and all prices updated.' : 'تم حفظ النوع وتحديث أسعار كل الاسكرينات.']);
}

/* رف لمجموعة كاملة أو لجهاز لوحده — بنفس المنطق: المجموعة هي اللي بتاخد الرف */
/* اسم رقم الزجاجة بيتكتب بأسماء الأجهزة الحقيقية اللي عليها */
if ($action === 'rename_glass') {
    $no = (int)($input['glass_no'] ?? 0);
    $label = trim((string)($input['label'] ?? ''));
    if ($no <= 0) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Pick a glass number.' : 'اختار رقم زجاجة.'], 400);
    }
    if ($label === '') {
        jsonResponse(['ok' => false, 'error' => $en ? 'Type a name made of real device names.' : 'اكتب اسم من أسماء أجهزة حقيقية.'], 400);
    }
    $chk = $pdo->prepare('SELECT COUNT(*) FROM screen_glasses WHERE glass_no = ?');
    $chk->execute([$no]);
    if (!(int)$chk->fetchColumn()) {
        jsonResponse(['ok' => false, 'error' => $en ? 'No glass with this number.' : 'مفيش زجاجة بالرقم ده.'], 404);
    }
    $pdo->prepare('UPDATE screen_glasses SET label = ? WHERE glass_no = ?')->execute([mb_substr($label, 0, 120), $no]);
    jsonResponse([
        'ok' => true,
        'glass_no' => $no,
        'label' => $label,
        'message' => $en ? 'Glass name updated.' : 'اسم الزجاجة اتغير.',
        'glass' => glassDetail($pdo, $no),
    ]);
}

if ($action === 'set_shelf') {
    $shelf = trim((string)($input['shelf_code'] ?? ''));
    $drawer = trim((string)($input['drawer_label'] ?? ''));
    $glassNo = (int)($input['glass_no'] ?? 0);
    $deviceIds = array_values(array_filter(array_map('intval', (array)($input['device_ids'] ?? []))));
    if ($glassNo <= 0 && $deviceIds) {
        // لو اتبعت أجهزة، بنجيب أرقام الزجاج بتاعتها ونضمها كلها في رقم واحد
        $nos = [];
        $st = $pdo->prepare('SELECT glass_no FROM device_glass_map WHERE device_id = ?');
        foreach ($deviceIds as $did) {
            $st->execute([$did]);
            $nos[] = (int)$st->fetchColumn();
        }
        $nos = array_values(array_filter($nos));
        if ($nos) {
            $glassNo = mergeGlassNumbers($pdo, $nos);
        } else {
            // الجهاز لسه ملوش رقم: بنعمل رقم جديد باسمه ونحطه عليه
            $first = $deviceIds[0];
            $st2 = $pdo->prepare('SELECT brand, model_name FROM device_models WHERE id = ?');
            $st2->execute([$first]);
            $dev = $st2->fetch() ?: [];
            $glassNo = nextGlassNumber($pdo);
            $pdo->prepare('INSERT INTO screen_glasses (glass_no, label, is_active, created_at) VALUES (?, ?, 1, ?)')
                ->execute([$glassNo, trim((string)($dev['brand'] ?? '') . ' ' . (string)($dev['model_name'] ?? '')), date('Y-m-d H:i:s')]);
            foreach ($deviceIds as $did) {
                attachDeviceToGlass($pdo, $did, $glassNo, 'manual');
            }
            rebuildGlassCompatibility($pdo, $glassNo);
        }
        if ($glassNo <= 0) {
            jsonResponse(['ok' => false, 'error' => $en ? 'Those devices are not on any glass yet.' : 'الأجهزة دي مش مربوطة بأي زجاجة لحد دلوقتي.'], 404);
        }
    }
    if ($glassNo <= 0) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Pick a group or a device.' : 'اختار مجموعة یا جهاز.'], 400);
    }
    $st = $pdo->prepare('UPDATE screen_glasses SET shelf_code = ?, drawer_label = ? WHERE glass_no = ?');
    $st->execute([$shelf, $drawer, $glassNo]);
    if ($shelf !== '') {
        ensureShelfRow($pdo, $shelf, null);
    }
    jsonResponse([
        'ok' => true,
        'glass_no' => $glassNo,
        'shelf' => trim($shelf . ($drawer !== '' ? ' - ' . $drawer : '')),
        'message' => $en ? 'Shelf updated for the whole group.' : 'الرف اتظبط للمجموعة كلها.',
        'glass' => glassDetail($pdo, $glassNo),
    ]);
}

if ($action === 'save_shelf') {
    $code = strtoupper(trim((string)($input['shelf_code'] ?? '')));
    $label = trim((string)($input['label'] ?? ''));
    if ($code === '') {
        jsonResponse(['ok' => false, 'error' => $en ? 'Shelf code is required.' : 'كود الرف مطلوب.'], 400);
    }
    ensureShelfRow($pdo, $code, $label !== '' ? $label : null);
    jsonResponse(['ok' => true, 'message' => $en ? 'Shelf saved.' : 'الرف اتسجل.', 'shelf_code' => $code]);
}

if ($action === 'delete_type') {
    $slug = trim((string)($input['slug'] ?? ''));
    if ($slug === '') {
        jsonResponse(['ok' => false, 'error' => 'Invalid request.'], 400);
    }
    $count = $pdo->prepare('SELECT COUNT(*) FROM screen_protectors WHERE type_slug = ?');
    $count->execute([$slug]);
    if ((int)$count->fetchColumn() > 0) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Remove the protectors of this type first.' : 'احذف اسكرينات النوع ده الأول.'], 409);
    }
    $pdo->prepare('DELETE FROM screen_type_prices WHERE type_slug = ?')->execute([$slug]);
    $pdo->prepare('DELETE FROM screen_types WHERE slug = ?')->execute([$slug]);
    jsonResponse(['ok' => true, 'message' => $en ? 'Type deleted.' : 'تم حذف النوع.']);
}

if ($action === 'save') {
    $id = (int)($input['id'] ?? 0);
    $typeSlug = trim((string)($input['type_slug'] ?? ''));
    $width = round((float)($input['width_mm'] ?? 0), 2);
    $height = round((float)($input['height_mm'] ?? 0), 2);
    $shelfCode = trim((string)($input['shelf_code'] ?? ''));
    $drawer = trim((string)($input['drawer_label'] ?? ''));
    $qty = max(0, (int)($input['quantity'] ?? 0));
    $lowStock = max(0, (int)($input['low_stock_threshold'] ?? 3));
    $notes = trim((string)($input['notes'] ?? ''));
    $barcode = trim((string)($input['barcode'] ?? ''));
    $codeType = trim((string)($input['code_type'] ?? 'qr'));

    $typeStmt = $pdo->prepare('SELECT * FROM screen_types WHERE slug = ?');
    $typeStmt->execute([$typeSlug]);
    if (!$typeStmt->fetch()) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Choose the protector type.' : 'اختر نوع الاسكرينة.'], 400);
    }
    if ($width <= 0 || $height <= 0) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Enter the glass size in mm.' : 'اكتب مقاس الاسكرينة بالمليمتر.'], 400);
    }
    $diag = round(sqrt($width ** 2 + $height ** 2) / 25.4, 2);
    $tier = 0;
    $price = typePrice($pdo, $typeSlug);
    $sell = (float)($price['sell_price'] ?? 0);
    $cost = (float)($price['cost_price'] ?? 0);
    $minSell = (float)($price['min_sell_price'] ?? 0);
    if ($sell <= 0) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Set the price of this type first.' : 'حدّد سعر النوع ده الأول من قسم الأنواع.'], 400);
    }

    $now = date('Y-m-d H:i:s');
    if ($id > 0) {
        $cur = $pdo->prepare('SELECT * FROM screen_protectors WHERE id = ?');
        $cur->execute([$id]);
        $existing = $cur->fetch();
        if (!$existing) {
            jsonResponse(['ok' => false, 'error' => $en ? 'Screen not found.' : 'الاسكرينة غير موجودة.'], 404);
        }
        $barcode = $barcode !== '' ? $barcode : (string)$existing['barcode'];
    } else {
        $dup = $pdo->prepare('SELECT id FROM screen_protectors WHERE type_slug = ? AND width_mm = ? AND height_mm = ? LIMIT 1');
        $dup->execute([$typeSlug, $width, $height]);
        if ($dup->fetchColumn()) {
            jsonResponse(['ok' => false, 'error' => $en ? 'This type already exists for this size.' : 'النوع ده موجود بالفعل للمقاس ده.'], 409);
        }
        if ($barcode === '') {
            $barcode = generateUniqueScreenCode($pdo);
            $codeType = 'qr';
        }
    }
    $dupCode = $pdo->prepare('SELECT id FROM screen_protectors WHERE barcode = ? AND id != ? LIMIT 1');
    $dupCode->execute([$barcode, $id]);
    if ($dupCode->fetch()) {
        jsonResponse(['ok' => false, 'error' => $en ? 'This code is already used.' : 'هذا الكود مستخدم بالفعل.'], 409);
    }

    if ($id > 0) {
        $pdo->prepare('
            UPDATE screen_protectors SET barcode = ?, code_type = ?, type_slug = ?, width_mm = ?, height_mm = ?,
                diag_inch = ?, size_tier = ?, shelf_code = ?, drawer_label = ?, purchase_price = ?, sell_price = ?,
                min_sell_price = ?, quantity = ?, low_stock_threshold = ?, notes = ?, updated_at = ?
            WHERE id = ?
        ')->execute([
            $barcode, $codeType, $typeSlug, $width, $height, $diag, $tier, $shelfCode ?: null, $drawer ?: null,
            $cost, $sell, $minSell, $qty, $lowStock, $notes ?: null, $now, $id,
        ]);
    } else {
        $pdo->prepare('
            INSERT INTO screen_protectors
                (barcode, code_type, type_slug, width_mm, height_mm, diag_inch, size_tier, shelf_code, drawer_label,
                 purchase_price, sell_price, min_sell_price, quantity, low_stock_threshold, notes, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $barcode, $codeType, $typeSlug, $width, $height, $diag, $tier, $shelfCode ?: null, $drawer ?: null,
            $cost, $sell, $minSell, $qty, $lowStock, $notes ?: null, $now, $now,
        ]);
        $id = (int)$pdo->lastInsertId();
    }

    // a protector of the same size shares its device list (one sheet = one size, three types)
    copySiblingLinks($pdo, $id);
    $modelIds = $input['model_ids'] ?? [];
    if (is_string($modelIds)) {
        $modelIds = array_filter(array_map('intval', explode(',', $modelIds)));
    }
    if (is_array($modelIds) && $modelIds) {
        $linkSql = DB_DRIVER === 'sqlite'
            ? 'INSERT OR IGNORE INTO screen_compatibility (screen_id, model_id) VALUES (?, ?)'
            : 'INSERT IGNORE INTO screen_compatibility (screen_id, model_id) VALUES (?, ?)';
        $link = $pdo->prepare($linkSql);
        foreach (array_unique(array_map('intval', $modelIds)) as $mid) {
            if ($mid > 0) {
                $link->execute([$id, $mid]);
            }
        }
    }

    syncScreenToProduct($pdo, $id, $en);
    $count = $pdo->prepare('SELECT COUNT(*) FROM screen_compatibility WHERE screen_id = ?');
    $count->execute([$id]);
    jsonResponse([
        'ok' => true,
        'message' => $en ? 'Screen saved.' : 'تم حفظ الاسكرينة.',
        'id' => $id,
        'barcode' => $barcode,
        'devices' => (int)$count->fetchColumn(),
    ]);
}

if ($action === 'link_devices') {
    $id = (int)($input['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM screen_protectors WHERE id = ?');
    $stmt->execute([$id]);
    $screen = $stmt->fetch();
    if (!$screen) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Screen not found.' : 'الاسكرينة غير موجودة.'], 404);
    }
    $modelIds = $input['model_ids'] ?? [];
    if (is_string($modelIds)) {
        $modelIds = array_filter(array_map('intval', explode(',', $modelIds)));
    }
    $linkSql = DB_DRIVER === 'sqlite'
        ? 'INSERT OR IGNORE INTO screen_compatibility (screen_id, model_id, link_type) VALUES (?, ?, ?)'
        : 'INSERT IGNORE INTO screen_compatibility (screen_id, model_id, link_type) VALUES (?, ?, ?)';
    $link = $pdo->prepare($linkSql);
    $added = 0;
    // the three types of one glass share one device list: link them all at once
    foreach (siblingScreenIds($pdo, $screen) as $sid) {
        foreach (array_unique(array_map('intval', (array)$modelIds)) as $mid) {
            if ($mid > 0) {
                $link->execute([$sid, $mid, 'manual']);
                $added++;
            }
        }
    }
    $count = $pdo->prepare('SELECT COUNT(*) FROM screen_compatibility WHERE screen_id = ?');
    $count->execute([$id]);
    jsonResponse([
        'ok' => true,
        'message' => $en ? 'Devices linked.' : 'تم ربط الأجهزة.',
        'devices' => (int)$count->fetchColumn(),
    ]);
}

if ($action === 'unlink_device') {
    $id = (int)($input['id'] ?? 0);
    $modelId = (int)($input['model_id'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM screen_protectors WHERE id = ?');
    $stmt->execute([$id]);
    $screen = $stmt->fetch();
    // one card = one glass: removing a device removes it from all its types, otherwise the card would still show it
    foreach ($screen ? siblingScreenIds($pdo, $screen) : [$id] as $sid) {
        $pdo->prepare('DELETE FROM screen_compatibility WHERE screen_id = ? AND model_id = ?')->execute([$sid, $modelId]);
    }
    jsonResponse(['ok' => true, 'message' => $en ? 'Device removed from this protector.' : 'تم فصل الجهاز عن الاسكرينة.']);
}

/* ------------------------------------------------ glass numbers (write actions) */

/** create or rename a number: { glass_no?, label, notes } */
if ($action === 'save_glass') {
    $no = (int)($input['glass_no'] ?? 0);
    $label = trim((string)($input['label'] ?? ''));
    $notes = trim((string)($input['notes'] ?? ''));
    if ($label === '') {
        jsonResponse(['ok' => false, 'error' => $en ? 'Give the glass a name or its phone model.' : 'اكتب اسم الزجاجة أو موديل الموبايل بتاعها.'], 400);
    }
    $dim = static function ($v): ?float {
        $v = is_string($v) ? str_replace(',', '.', trim($v)) : $v;
        return ($v === null || $v === '' || !is_numeric($v)) ? null : round((float)$v, 2);
    };
    $w = $dim($input['width_mm'] ?? null);
    $h = $dim($input['height_mm'] ?? null);
    $inch = $dim($input['diag_inch'] ?? null);
    $shelf = trim((string)($input['shelf_code'] ?? ''));
    $drawer = trim((string)($input['drawer_label'] ?? ''));
    if ($no > 0) {
        $st = $pdo->prepare('UPDATE screen_glasses SET label = ?, notes = ?, shelf_code = ?, drawer_label = ?, width_mm = ?, height_mm = ?, diag_inch = ? WHERE glass_no = ?');
        $st->execute([$label, $notes, $shelf, $drawer, $w, $h, $inch, $no]);
        if ($st->rowCount() === 0) {
            $chk = $pdo->prepare('SELECT COUNT(*) FROM screen_glasses WHERE glass_no = ?');
            $chk->execute([$no]);
            if (!(int)$chk->fetchColumn()) {
                jsonResponse(['ok' => false, 'error' => $en ? 'No glass with this number.' : 'مفيش زجاجة بالرقم ده.'], 404);
            }
        }
    } else {
        $no = nextGlassNumber($pdo);
        $pdo->prepare('INSERT INTO screen_glasses (glass_no, label, shelf_code, drawer_label, width_mm, height_mm, diag_inch, notes, is_active, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?)')
            ->execute([$no, $label, $shelf, $drawer, $w, $h, $inch, $notes, date('Y-m-d H:i:s')]);
    }
    // a phone picked from the search joins the number straight away
    $linkedDevices = 0;
    foreach ((array)($input['device_ids'] ?? []) as $did) {
        $did = (int)$did;
        if ($did > 0) {
            attachDeviceToGlass($pdo, $did, $no, 'manual');
            $linkedDevices++;
        }
    }
    jsonResponse([
        'ok' => true,
        'glass_no' => $no,
        'message' => $en ? "Glass #{$no} saved." : "الزجاجة رقم {$no} اتسجلت.",
        'glass' => glassDetail($pdo, $no),
        'devices_attached' => $linkedDevices,
    ]);
}

/** remove a number (the phones stay, the number just stops being used) */
/**
 * حذف جهاز نهائيًا من الداتابيز (بالزرار ❌ على الكارت).
 * لازم نبعت confirm=1 بعد ما المستخدم يوافق، وإلا بنرجّع بيانات الجهاز بس
 * عشان الواجهة تسأل «متأكد؟».
 */
if ($action === 'delete_device') {
    $id = (int)($input['id'] ?? 0);
    if ($id <= 0) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Device id is required.' : 'معرف الجهاز مطلوب.'], 400);
    }
    $st = $pdo->prepare('SELECT id, brand, model_name FROM device_models WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $dev = $st->fetch(PDO::FETCH_ASSOC);
    if (!$dev) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Device not found — already deleted.' : 'الجهاز مش موجود — يبدو إنه اتمسح خلاص.'], 404);
    }
    if ((string)($input['confirm'] ?? '') !== '1') {
        jsonResponse([
            'ok' => true,
            'need_confirm' => true,
            'device' => ['id' => (int)$dev['id'], 'brand' => (string)$dev['brand'], 'model_name' => (string)$dev['model_name']],
            'message' => $en
                ? 'Delete ' . $dev['brand'] . ' ' . $dev['model_name'] . ' permanently? Its glass number and all links go with it.'
                : 'متأكد إنك تمسح ' . $dev['brand'] . ' ' . $dev['model_name'] . ' نهائيًا؟ رقم زجاجته وكل الروابط بتاعته هتتشال معاه.',
        ]);
    }
    $gone = purgeDeviceModel($pdo, $id);
    jsonResponse([
        'ok' => true,
        'deleted' => true,
        'id' => $id,
        'brand' => $gone['brand'] ?? '',
        'model_name' => $gone['model_name'] ?? '',
        'glasses_removed' => $gone['glasses'] ?? [],
        'message' => $en
            ? 'Deleted for good: ' . ($gone['brand'] ?? '') . ' ' . ($gone['model_name'] ?? '')
            : 'اتمسح نهائيًا: ' . ($gone['brand'] ?? '') . ' ' . ($gone['model_name'] ?? ''),
    ]);
}

/**
 * تعديل جهاز: الاسم، الماركة، أو صورة من لينك (جوجل درايف/أي لينك مباشر).
 * مبني على نفس الفكرة: الأدمن مش محتاج يرفع صور — بيحطّ لينك وخلاص.
 */
if ($action === 'save_device') {
    $id = (int)($input['id'] ?? 0);
    if ($id <= 0) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Device id is required.' : 'معرف الجهاز مطلوب.'], 400);
    }
    $st = $pdo->prepare('SELECT * FROM device_models WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $dev = $st->fetch(PDO::FETCH_ASSOC);
    if (!$dev) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Device not found.' : 'الجهاز مش موجود.'], 404);
    }

    $brand = trim((string)($input['brand'] ?? $dev['brand']));
    $model = trim((string)($input['model_name'] ?? $dev['model_name']));
    if ($brand === '' || $model === '') {
        jsonResponse(['ok' => false, 'error' => $en ? 'Brand and model are required.' : 'الماركة والاسم مطلوبين.'], 400);
    }

    // اسم جديد لماركة/موديل تاني؟ لازم نتأكد مفيش تكرار
    $dup = $pdo->prepare('SELECT id FROM device_models WHERE LOWER(brand) = LOWER(?) AND LOWER(model_name) = LOWER(?) AND id <> ? LIMIT 1');
    $dup->execute([$brand, $model, $id]);
    if ((int)$dup->fetchColumn() > 0) {
        jsonResponse(['ok' => false, 'error' => $en ? 'There is already a device with that name.' : 'فيه جهاز بنفس الاسم ده بالفعل.'], 409);
    }

    // الصورة: لينك مباشر، أو فاضي = نرجّع الصورة التلقائية
    $imageUrl = trim((string)($input['image_url'] ?? ''));
    $hasImageCol = true;
    try {
        $pdo->query('SELECT image_url FROM device_models LIMIT 1');
    } catch (Throwable $e) {
        $hasImageCol = false;
    }
    if ($hasImageCol) {
        $sets = ['brand = ?', 'model_name = ?', 'search_key = ?'];
        $vals = [$brand, $model, mb_strtolower($brand . ' ' . $model, 'UTF-8')];
        if ($imageUrl !== '') {
            if (!preg_match('#^https?://#i', $imageUrl)) {
                jsonResponse(['ok' => false, 'error' => $en ? 'The photo must be a direct link starting with http(s).' : 'لينك الصورة لازم يبدأ بـ http(s).'], 400);
            }
            $sets[] = 'image_url = ?';
            $vals[] = $imageUrl;
        } else {
            $sets[] = 'image_url = ?';
            $vals[] = null;
        }
        $vals[] = $id;
        $pdo->prepare('UPDATE device_models SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
    } else {
        $pdo->prepare('UPDATE device_models SET brand = ?, model_name = ?, search_key = ? WHERE id = ?')
            ->execute([$brand, $model, mb_strtolower($brand . ' ' . $model, 'UTF-8'), $id]);
    }

    $after = $pdo->prepare('SELECT * FROM device_models WHERE id = ? LIMIT 1');
    $after->execute([$id]);
    $row = $after->fetch(PDO::FETCH_ASSOC) ?: [];
    jsonResponse([
        'ok' => true,
        'saved' => true,
        'device' => [
            'id' => $id,
            'brand' => (string)($row['brand'] ?? $brand),
            'model_name' => (string)($row['model_name'] ?? $model),
            'image' => deviceImageSrc($row),
        ],
        'message' => $en ? 'Device updated.' : 'الجهاز اتعدّل.',
    ]);
}

/**
 * مجموعات الدارج: كل درج = مجموعة، وجواه الهواتف اللي اسكرينتها فيه.
 * بيرجّع [{drawer, quantity, glass_no, devices:[...]}] — عشان يبانوا مجموعات
 * بصورهم، واللي ملوش درج يبان لوحده في الآخر.
 */
function drawerGroups(PDO $pdo, string $brand = '', bool $withDevices = true): array
{
    $where = ["d.is_active = 1"];
    $params = [];
    if ($brand !== '') {
        $where[] = 'LOWER(d.brand) = LOWER(?)';
        $params[] = $brand;
    }
    $rows = [];
    try {
        $st = $pdo->prepare('
            SELECT d.id, d.brand, d.model_name, d.image_url, d.image_slug, d.image_alt,
                   m.glass_no, g.drawer_label, g.shelf_code, g.total_qty, g.label AS glass_label
            FROM device_models d
            LEFT JOIN device_glass_map m ON m.device_id = d.id
            LEFT JOIN screen_glasses g ON g.glass_no = m.glass_no
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY d.brand ASC, d.model_name ASC
        ');
        $st->execute($params);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        return [];
    }

    $groups = [];
    foreach ($rows as $r) {
        $drawer = trim((string)($r['drawer_label'] ?? ''));
        $key = $drawer !== '' ? 'd:' . mb_strtolower($drawer, 'UTF-8') : 'x:';
        if (isset($groups[$key])) {
            $groups[$key]['quantity'] = max((int)$groups[$key]['quantity'], (int)($r['total_qty'] ?? 0));
        }
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'drawer' => $drawer,
                'quantity' => (int)($r['total_qty'] ?? 0),
                'shelf' => trim((string)($r['shelf_code'] ?? '')),
                'glass_no' => (int)($r['glass_no'] ?? 0),
                'count' => 0,
                'devices' => [],
            ];
        }
        $groups[$key]['count']++;
        if ($withDevices) {
            $rr = $r;
            $rr['image_real'] = deviceImageSlugFromCatalog((string)($r['image_slug'] ?? ''));
            $groups[$key]['devices'][] = [
                'id' => (int)$r['id'],
                'brand' => (string)$r['brand'],
                'model_name' => (string)$r['model_name'],
                'label' => labelForModel($r),
                'image' => deviceImageSrc($rr),
                'image_manual' => deviceManualImage($rr),
                'image_slug' => (string)($r['image_slug'] ?? ''),
                'glass_no' => (int)($r['glass_no'] ?? 0),
                'drawer' => $drawer,
                'quantity' => (int)($r['total_qty'] ?? 0),
            ];
        }
    }
    // اللي عليه درج الأول، وبعده اللي ملوش درج
    $with = [];
    $without = [];
    foreach ($groups as $g) {
        if ($g['drawer'] !== '') {
            $with[] = $g;
        } else {
            $without[] = $g;
        }
    }
    usort($with, fn($a, $b) => strnatcasecmp($a['drawer'], $b['drawer']));
    return array_merge($with, $without);
}

/**
 * درج الجهاز: { device_id, drawer, quantity } — بسيطة جدًا:
 * «الاسكرينة بتاعة الجهاز ده في درج كذا، وفيها كذا اسكرينة».
 * لو الجهاز ملوش رقم زجاجة بنعمله واحد على طول، والدرج بيتسجل عليه.
 */
if ($action === 'device_drawer') {
    $deviceId = (int)($input['device_id'] ?? 0);
    if ($deviceId <= 0) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Pick a device first.' : 'اختار جهاز الأول.'], 400);
    }
    $st = $pdo->prepare('SELECT id, brand, model_name FROM device_models WHERE id = ? LIMIT 1');
    $st->execute([$deviceId]);
    $dev = $st->fetch(PDO::FETCH_ASSOC);
    if (!$dev) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Device not found.' : 'الجهاز مش موجود.'], 404);
    }

    $drawer = trim((string)($input['drawer'] ?? ''));
    $hasQty = array_key_exists('quantity', $input);
    $qty = max(0, (int)($input['quantity'] ?? 0));

    // رقم الزجاجة بتاع الجهاز (أو واحد جديد باسمه)
    // الجهاز ملوش رقم؟ giveDeviceNumber بيعمله واحد باسمه على طول
    $no = giveDeviceNumber($pdo, $deviceId);
    if ($no <= 0) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Could not create a glass number.' : 'مقدرناش نعمل رقم زجاجة للجهاز.'], 500);
    }

    $sets = ['drawer_label = ?'];
    $vals = [$drawer !== '' ? $drawer : null];
    if ($hasQty) {
        $sets[] = 'total_qty = ?';
        $vals[] = $qty;
    }
    $vals[] = $no;
    $pdo->prepare('UPDATE screen_glasses SET ' . implode(', ', $sets) . ' WHERE glass_no = ?')->execute($vals);

    // نفس العدد بيتزامن على الاسكرينات المربوطة بالرقم (عشان المخزون يفضل مظبوط)
    if ($hasQty) {
        try {
            $pdo->prepare('UPDATE screen_protectors SET quantity = ?
                           WHERE id IN (SELECT screen_id FROM screen_glass_links WHERE glass_no = ?)')
                ->execute([$qty, $no]);
        } catch (Throwable $e) {
            // الجدول مش موجود
        }
    }
    rebuildGlassCompatibility($pdo, $no);

    $row = $pdo->prepare('SELECT shelf_code, drawer_label, total_qty FROM screen_glasses WHERE glass_no = ? LIMIT 1');
    $row->execute([$no]);
    $g = $row->fetch(PDO::FETCH_ASSOC) ?: [];

    jsonResponse([
        'ok' => true,
        'device_id' => $deviceId,
        'glass_no' => $no,
        'drawer' => (string)($g['drawer_label'] ?? $drawer),
        'shelf' => glassShelfLabel((string)($g['shelf_code'] ?? ''), (string)($g['drawer_label'] ?? '')),
        'quantity' => (int)($g['total_qty'] ?? 0),
        'message' => $en
            ? 'Saved: ' . $dev['model_name'] . ' → ' . ($drawer !== '' ? $drawer : 'no drawer') . ($hasQty ? (' · ' . $qty . ' screen(s)') : '')
            : 'اتسجل: ' . $dev['model_name'] . ' → ' . ($drawer !== '' ? $drawer : 'من غير درج') . ($hasQty ? (' · ' . $qty . ' اسكرينة') : ''),
    ]);
}

if ($action === 'delete_glass') {
    $no = (int)($input['glass_no'] ?? 0);
    // the number stops being used: its phones and protectors go with it (no zombie rows)
    if ($no > 0) {
        $st = $pdo->prepare('SELECT id FROM screen_protectors WHERE id IN (SELECT screen_id FROM screen_glass_links WHERE glass_no = ?)');
        $st->execute([$no]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $sid) {
            $pdo->prepare("DELETE FROM screen_compatibility WHERE screen_id = ? AND link_type = 'sheet' AND model_id IN (SELECT device_id FROM device_glass_map WHERE glass_no = ?)")
                ->execute([(int)$sid, $no]);
        }
    }
    $pdo->prepare('DELETE FROM device_glass_map WHERE glass_no = ?')->execute([$no]);
    $pdo->prepare('UPDATE screen_glasses SET is_active = 0 WHERE glass_no = ?')->execute([$no]);
    $pdo->prepare('DELETE FROM screen_glass_links WHERE glass_no = ?')->execute([$no]);
    jsonResponse(['ok' => true, 'message' => $en ? 'Glass removed.' : 'الزجاجة اتشالت.']);
}

/** put phones on a number: { glass_no, device_ids[] | model_id | device {brand, model_name} } */
if ($action === 'assign_glass') {
    $no = (int)($input['glass_no'] ?? 0);
    $ids = array_map('intval', (array)($input['device_ids'] ?? []));
    if (!empty($input['model_id'])) {
        $ids[] = (int)$input['model_id'];
    }
    $ids = array_values(array_unique(array_filter($ids)));
    // رقم جديد (0 أو رقم مش موجود): بنعمله على طول — مفيش خطوة زيادة على الأدمن
    $chk = $pdo->prepare('SELECT COUNT(*) FROM screen_glasses WHERE glass_no = ? AND is_active = 1');
    $chk->execute([$no]);
    $exists = (int)$chk->fetchColumn() > 0;
    if (!$exists) {
        if (!$ids) {
            jsonResponse(['ok' => false, 'error' => $en ? 'Pick a device or an existing number.' : 'اختار جهاز أو رقم موجود.'], 400);
        }
        $first = null;
        $st0 = $pdo->prepare('SELECT brand, model_name FROM device_models WHERE id = ?');
        foreach ($ids as $did) {
            $st0->execute([$did]);
            $row0 = $st0->fetch();
            if ($row0) {
                $first = $row0;
                break;
            }
        }
        $newNo = nextGlassNumber($pdo);
        $pdo->prepare('INSERT INTO screen_glasses (glass_no, label, is_active, created_at) VALUES (?, ?, 1, ?)')
            ->execute([$newNo, $first ? labelForModel($first) : ('رقم ' . $newNo), date('Y-m-d H:i:s')]);
        $no = $newNo;
        // الرف والعدد من نفس سطر «جهاز لوحده»
        $shelf = trim((string)($input['shelf_code'] ?? ''));
        $qty = max(0, (int)($input['quantity'] ?? -1));
        if ($shelf !== '') {
            $pdo->prepare('UPDATE screen_glasses SET shelf_code = ? WHERE glass_no = ?')->execute([$shelf, $no]);
        }
        if ($qty >= 0) {
            $pdo->prepare('UPDATE screen_glasses SET total_qty = ? WHERE glass_no = ?')->execute([$qty, $no]);
        }
    }

    // لو أي جهاز منهم أصلاً في مجموعة تانية، كله بيتجمع في رقم واحد
    $existing = glassGroupsOfDevices($pdo, $ids);
    $mergeWith = array_values(array_unique(array_merge([$no], $existing)));
    $finalNo = $no;
    if (count($existing) > 0) {
        $finalNo = mergeGlassNumbers($pdo, $mergeWith);
    }

    $linked = 0;
    foreach ($ids as $did) {
        $linked += attachDeviceToGlass($pdo, $did, $finalNo, 'manual');
    }
    rebuildGlassCompatibility($pdo, $finalNo);
    $merged = count($existing) > 0 && $finalNo !== $no;
    jsonResponse([
        'ok' => true,
        'glass_no' => $finalNo,
        'merged' => $mergeWith,
        'message' => $merged
            ? ($en
                ? 'These phones all share one glass — the numbers were merged into #' . $finalNo . '.'
                : 'الأجهزة دي كلها نفس الاسكرينة — الأرقام اتجمعت في رقم ' . $finalNo . '.')
            : ($en
                ? count($ids) . ' device(s) now share glass #' . $finalNo
                : count($ids) . ' جهاز بقوا على زجاجة رقم ' . $finalNo),
        'devices' => count($ids),
        'protectors_linked' => $linked,
        'glass' => glassDetail($pdo, $finalNo),
    ]);
}

/** take phones off a number: { glass_no, device_ids[] } */
if ($action === 'unassign_glass') {
    $no = (int)($input['glass_no'] ?? 0);
    $ids = array_map('intval', (array)($input['device_ids'] ?? []));
    if (!empty($input['model_id'])) {
        $ids[] = (int)$input['model_id'];
    }
    $ids = array_values(array_unique(array_filter($ids)));
    $del = $pdo->prepare('DELETE FROM device_glass_map WHERE glass_no = ? AND device_id = ?');
    foreach ($ids as $did) {
        $del->execute([$no, $did]);
        // the compatibility rows that came only from this number go too
        $pdo->prepare('DELETE FROM screen_compatibility WHERE model_id = ? AND link_type = \'glass\'
            AND screen_id IN (SELECT screen_id FROM screen_glass_links WHERE glass_no = ?)')
            ->execute([$did, $no]);
    }
    jsonResponse([
        'ok' => true,
        'message' => $en ? 'Removed from this glass.' : 'اتشال من الزجاجة دي.',
        'glass' => glassDetail($pdo, $no),
    ]);
}

/** attach an existing protector (one of the 3 types) to a number: { glass_no, screen_id } */
if ($action === 'link_glass_screen') {
    $no = (int)($input['glass_no'] ?? 0);
    $sid = (int)($input['screen_id'] ?? 0);
    $stmt = $pdo->prepare('SELECT id FROM screen_protectors WHERE id = ? AND is_active = 1');
    $stmt->execute([$sid]);
    if (!$stmt->fetchColumn()) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Protector not found.' : 'الاسكرينة مش موجودة.'], 404);
    }
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $pdo->prepare(($sqlite ? 'INSERT OR IGNORE' : 'INSERT IGNORE') . ' INTO screen_glass_links (screen_id, glass_no, source) VALUES (?, ?, \'manual\')')
        ->execute([$sid, $no]);
    jsonResponse(['ok' => true, 'glass' => glassDetail($pdo, $no)]);
}

/** اسم جهاز جديد = رقم زجاجة لوحده على طول، عشان يبقى له رف وعدد */
function giveDeviceNumber(PDO $pdo, int $deviceId): int
{
    $chk = $pdo->prepare('SELECT glass_no FROM device_glass_map WHERE device_id = ? ORDER BY glass_no ASC LIMIT 1');
    $chk->execute([$deviceId]);
    $have = $chk->fetchColumn();
    if ($have !== false && $have !== null) {
        return (int)$have;
    }
    $dev = $pdo->prepare('SELECT brand, model_name FROM device_models WHERE id = ? LIMIT 1');
    $dev->execute([$deviceId]);
    $row = $dev->fetch();
    if (!$row) {
        return 0;
    }
    $no = nextGlassNumber($pdo);
    $pdo->prepare('INSERT INTO screen_glasses (glass_no, label, is_active, created_at) VALUES (?, ?, 1, ?)')
        ->execute([$no, labelForModel($row), date('Y-m-d H:i:s')]);
    $pdo->prepare('INSERT INTO device_glass_map (device_id, glass_no) VALUES (?, ?)')
        ->execute([$deviceId, $no]);
    return $no;
}

/** ماركة جديدة: بتتضاف أول ما تحطّ فيها اسم جهاز */
if ($action === 'add_brand') {
    $brand = trim((string)($input['brand'] ?? ''));
    if ($brand === '') {
        jsonResponse(['ok' => false, 'error' => $en ? 'Type the brand name.' : 'اكتب اسم الماركة.'], 400);
    }
    $exists = $pdo->prepare('SELECT COUNT(*) FROM device_models WHERE LOWER(brand) = LOWER(?)');
    $exists->execute([$brand]);
    jsonResponse(['ok' => true, 'brand' => $brand, 'devices' => (int)$exists->fetchColumn()]);
}

if ($action === 'save_model') {
    $brand = trim((string)($input['brand'] ?? ''));
    $modelName = trim((string)($input['model_name'] ?? ''));
    $inch = (float)($input['screen_inch'] ?? 0);
    $kind = trim((string)($input['device_kind'] ?? 'phone'));
    $linkTo = (int)($input['link_to'] ?? 0);
    $linkScreen = (int)($input['link_screen'] ?? 0);
    if ($brand === '' || $modelName === '') {
        jsonResponse(['ok' => false, 'error' => $en ? 'Brand and model are required.' : 'الماركة والموديل مطلوبين.'], 400);
    }
    $base = null;
    if ($linkTo > 0) {
        $stmt = $pdo->prepare('SELECT id, brand, model_name FROM device_models WHERE id = ? LIMIT 1');
        $stmt->execute([$linkTo]);
        $base = $stmt->fetch();
        if (!$base) {
            jsonResponse(['ok' => false, 'error' => $en ? 'The selected device was not found.' : 'الجهاز اللي اخترته مش موجود.'], 404);
        }
    } elseif ($linkScreen > 0) {
        $stmt = $pdo->prepare('SELECT id FROM screen_protectors WHERE id = ? LIMIT 1');
        $stmt->execute([$linkScreen]);
        if (!$stmt->fetchColumn()) {
            jsonResponse(['ok' => false, 'error' => $en ? 'The selected protector was not found.' : 'الاسكرينة اللي اخترتها مش موجودة.'], 404);
        }
    }
    $dup = $pdo->prepare('SELECT id FROM device_models WHERE brand = ? AND model_name = ? LIMIT 1');
    $dup->execute([$brand, $modelName]);
    $existingId = (int)$dup->fetchColumn();
    $width = 0.0;
    $height = 0.0;
    if ($existingId > 0) {
        $cur = $pdo->prepare('SELECT screen_inch, width_mm, height_mm FROM device_models WHERE id = ?');
        $cur->execute([$existingId]);
        $row = $cur->fetch() ?: [];
        $width = (float)($row['width_mm'] ?? 0);
        $height = (float)($row['height_mm'] ?? 0);
        if ($inch <= 0) {
            $inch = (float)($row['screen_inch'] ?? 0);
        }
    }
    $pdo->beginTransaction();
    if ($existingId > 0) {
        $pdo->prepare('UPDATE device_models SET screen_inch = ?, device_kind = ? WHERE id = ?')
            ->execute([$inch, $kind ?: 'phone', $existingId]);
        $id = $existingId;
        applyDeviceImageLink($pdo, $existingId, (string)($input['image_url'] ?? ''));
    } else {
        $pdo->prepare('INSERT INTO device_models (brand, model_name, screen_inch, width_mm, height_mm, device_kind, is_active, created_at) VALUES (?, ?, ?, 0, 0, ?, 1, ?)')
            ->execute([$brand, $modelName, $inch, $kind ?: 'phone', date('Y-m-d H:i:s')]);
        $id = (int)$pdo->lastInsertId();
        applyDeviceImageLink($pdo, $id, (string)($input['image_url'] ?? ''));
    }
    // the glass number travels with the phone: a new device added "like" an existing one joins its number
    $glassNumbers = [];
    if ($base) {
        $userGlassNo = (int)($input['glass_no'] ?? 0);
        if ($userGlassNo > 0) {
            $chk = $pdo->prepare('SELECT COUNT(*) FROM screen_glasses WHERE glass_no = ? AND is_active = 1');
            $chk->execute([$userGlassNo]);
            if ((int)$chk->fetchColumn() > 0) {
                attachDeviceToGlass($pdo, $id, $userGlassNo, 'manual');
                $glassNumbers[] = $userGlassNo;
            }
        }
        foreach (deviceGlassNumbers($pdo, (int)$base['id']) as $no) {
            attachDeviceToGlass($pdo, $id, $no, 'sheet');
            $glassNumbers[] = $no;
        }
    }
    // a phone typed by hand still inherits the number of the same model if we already know it
    foreach (inheritGlassByModelName($pdo, $id, $brand, $modelName) as $no) {
        $glassNumbers[] = $no;
    }
    // اسم جديد ملوش رقم: بياخد رقم لوحده على طول، عشان يبقى له رف وعدد
    if (!$glassNumbers) {
        $own = giveDeviceNumber($pdo, $id);
        if ($own > 0) {
            $glassNumbers[] = $own;
        }
    }
    // compatibility comes from an existing device (same glass) or a picked protector — never from the screen size
    $linked = 0;
    if ($base) {
        $rows = $pdo->prepare('SELECT screen_id FROM screen_compatibility WHERE model_id = ?');
        $rows->execute([(int)$base['id']]);
        $insert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT OR IGNORE INTO screen_compatibility (screen_id, model_id, link_type) VALUES (?, ?, ?)'
            : 'INSERT IGNORE INTO screen_compatibility (screen_id, model_id, link_type) VALUES (?, ?, ?)';
        $ins = $pdo->prepare($insert);
        foreach ($rows->fetchAll(PDO::FETCH_COLUMN) as $sid) {
            $ins->execute([(int)$sid, $id, 'same_as']);
        }
        $count = $pdo->prepare('SELECT COUNT(*) FROM screen_compatibility WHERE model_id = ?');
        $count->execute([$id]);
        $linked = (int)$count->fetchColumn();
    } elseif ($linkScreen > 0) {
        $insert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT OR IGNORE INTO screen_compatibility (screen_id, model_id, link_type) VALUES (?, ?, ?)'
            : 'INSERT IGNORE INTO screen_compatibility (screen_id, model_id, link_type) VALUES (?, ?, ?)';
        $pdo->prepare($insert)->execute([$linkScreen, $id, 'manual']);
        $linked = 1;
    }
    $pdo->commit();
    $msg = $en ? 'Device saved.' : 'تم حفظ الجهاز.';
    if ($linked > 0 && $base) {
        $msg = $en
            ? "Device saved and linked to {$linked} protector(s) like {$base['brand']} {$base['model_name']}."
            : "تم حفظ الجهاز وربطه بـ{$linked} اسكرينة زي {$base['brand']} {$base['model_name']}.";
    } elseif ($linked > 0) {
        $msg = $en ? 'Device saved and linked to its protector.' : 'تم حفظ الجهاز وربطه بالاسكرينة.';
    } else {
        $msg = $en
            ? 'Device saved on its own — link it to a protector from the protector screen.'
            : 'تم حفظ الجهاز لوحده — اربطه باسكرينة من شاشة الاسكرينات.';
    }
    // the number is the thing the shop actually talks about, so say it back
    $glassNumbers = array_values(array_unique(array_filter($glassNumbers)));
    sort($glassNumbers);
    if ($glassNumbers) {
        $msg .= $en
            ? ' Glass #' . implode(', #', $glassNumbers) . '.'
            : ' زجاجة رقم ' . implode(' و', $glassNumbers) . '.';
    }
    jsonResponse([
        'ok' => true,
        'id' => $id,
        'label' => trim($brand . ' ' . $modelName),
        'screen_inch' => $inch,
        'linked_screens' => $linked,
        'glass_numbers' => $glassNumbers,
        'standalone' => $linked === 0,
        'message' => $msg,
    ]);
}

if ($action === 'save_size') {
    $width = round((float)($input['width_mm'] ?? 0), 2);
    $height = round((float)($input['height_mm'] ?? 0), 2);
    if ($width <= 0 || $height <= 0) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Enter the width and height.' : 'اكتب العرض والطول.'], 400);
    }
    $typeSlugs = $input['types'] ?? [];
    if (is_string($typeSlugs)) {
        $typeSlugs = array_filter(array_map('trim', explode(',', $typeSlugs)));
    }
    if (!is_array($typeSlugs) || !$typeSlugs) {
        $typeSlugs = array_column(screenTypes($pdo), 'slug');
    }
    // snap to an existing glass size so the catalog never fragments into near-duplicates
    $near = $pdo->prepare('SELECT width_mm, height_mm FROM screen_protectors WHERE width_mm BETWEEN ? AND ? AND height_mm BETWEEN ? AND ? ORDER BY ABS(width_mm - ?) + ABS(height_mm - ?) ASC LIMIT 1');
    $near->execute([$width - 1.0, $width + 1.0, $height - 1.5, $height + 1.5, $width, $height]);
    $snapped = $near->fetch();
    if ($snapped) {
        $width = round((float)$snapped['width_mm'], 2);
        $height = round((float)$snapped['height_mm'], 2);
    }
    $diag = round(sqrt($width ** 2 + $height ** 2) / 25.4, 2);
    $tier = 0;
    $created = 0;
    $now = date('Y-m-d H:i:s');
    foreach ($typeSlugs as $slug) {
        $slug = trim((string)$slug);
        if ($slug === '') {
            continue;
        }
        $dup = $pdo->prepare('SELECT id FROM screen_protectors WHERE type_slug = ? AND width_mm = ? AND height_mm = ? LIMIT 1');
        $dup->execute([$slug, $width, $height]);
        if ($dup->fetchColumn()) {
            continue;
        }
        $price = typePrice($pdo, $slug);
        $sell = (float)($price['sell_price'] ?? 0);
        $cost = (float)($price['cost_price'] ?? 0);
        $minSell = (float)($price['min_sell_price'] ?? 0);
        $barcode = generateUniqueScreenCode($pdo);
        $pdo->prepare('
            INSERT INTO screen_protectors
                (barcode, code_type, type_slug, width_mm, height_mm, diag_inch, size_tier,
                 purchase_price, sell_price, min_sell_price, quantity, low_stock_threshold, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 3, ?, ?)
        ')->execute([$barcode, 'qr', $slug, $width, $height, $diag, $tier, $cost, $sell, $minSell, $now, $now]);
        $sid = (int)$pdo->lastInsertId();
        copySiblingLinks($pdo, $sid);
        syncScreenToProduct($pdo, $sid, $en);
        $created++;
    }
    jsonResponse([
        'ok' => true,
        'created' => $created,
        'message' => $en ? "{$created} protector(s) created for this size." : "تم إنشاء {$created} اسكرينة للمقاس ده.",
    ]);
}

if ($action === 'add_existing_size') {
    $width = round((float)($input['width_mm'] ?? 0), 2);
    $height = round((float)($input['height_mm'] ?? 0), 2);
    $typeSlugs = $input['types'] ?? [];
    if (is_string($typeSlugs)) {
        $typeSlugs = array_filter(array_map('trim', explode(',', $typeSlugs)));
    }
    if (!is_array($typeSlugs) || !$typeSlugs || $width <= 0 || $height <= 0) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Pick a size and at least one type.' : 'اختار مقاس ونوع واحد على الأقل.'], 400);
    }
    $diag = round(sqrt($width ** 2 + $height ** 2) / 25.4, 2);
    $tier = 0;
    $now = date('Y-m-d H:i:s');
    $created = 0;
    $ids = [];
    foreach ($typeSlugs as $slug) {
        $slug = trim((string)$slug);
        $dup = $pdo->prepare('SELECT id FROM screen_protectors WHERE type_slug = ? AND width_mm = ? AND height_mm = ? LIMIT 1');
        $dup->execute([$slug, $width, $height]);
        $existing = (int)$dup->fetchColumn();
        if ($existing > 0) {
            $ids[] = $existing;
            continue;
        }
        $price = typePrice($pdo, $slug);
        $barcode = generateUniqueScreenCode($pdo);
        $pdo->prepare('
            INSERT INTO screen_protectors
                (barcode, code_type, type_slug, width_mm, height_mm, diag_inch, size_tier,
                 purchase_price, sell_price, min_sell_price, quantity, low_stock_threshold, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 3, ?, ?)
        ')->execute([
            $barcode, 'qr', $slug, $width, $height, $diag, $tier,
            (float)($price['cost_price'] ?? 0), (float)($price['sell_price'] ?? 0), (float)($price['min_sell_price'] ?? 0),
            $now, $now,
        ]);
        $ids[] = (int)$pdo->lastInsertId();
        $created++;
    }
    foreach ($ids as $sid) {
        copySiblingLinks($pdo, $sid);
        syncScreenToProduct($pdo, $sid, $en);
    }
    jsonResponse([
        'ok' => true,
        'created' => $created,
        'ids' => $ids,
        'message' => $en ? "{$created} protector(s) added for this size." : "تم إضافة {$created} اسكرينة للمقاس ده.",
    ]);
}

if ($action === 'delete_size') {
    $width = round((float)($input['width_mm'] ?? 0), 2);
    $height = round((float)($input['height_mm'] ?? 0), 2);
    $stmt = $pdo->prepare('SELECT id FROM screen_protectors WHERE width_mm = ? AND height_mm = ?');
    $stmt->execute([$width, $height]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    foreach ($ids as $sid) {
        $pdo->prepare('DELETE FROM screen_compatibility WHERE screen_id = ?')->execute([$sid]);
        $pdo->prepare('DELETE FROM screen_protectors WHERE id = ?')->execute([$sid]);
    }
    jsonResponse(['ok' => true, 'deleted' => count($ids), 'message' => $en ? 'Size removed.' : 'تم حذف المقاس.']);
}

/* العدد الإجمالي للرقم: الأدمن بيكتب الرقم اللي هو شايفه في الرف — مفيش تقسيم أنواع */
if ($action === 'set_qty') {
    $id = (int)($input['id'] ?? 0);
    $no = (int)($input['glass_no'] ?? 0);
    if ($no <= 0 && $id > 0) {
        $lk = $pdo->prepare('SELECT glass_no FROM screen_glass_links WHERE screen_id = ? LIMIT 1');
        $lk->execute([$id]);
        $no = (int)($lk->fetchColumn() ?: 0);
    }
    if ($no <= 0) {
        jsonResponse(['ok' => false, 'error' => $en ? 'No glass number.' : 'مفيش رقم زجاجة.'], 404);
    }
    $qty = max(0, (int)($input['quantity'] ?? 0));
    $old = (int)($pdo->query('SELECT COALESCE(total_qty, 0) FROM screen_glasses WHERE glass_no = ' . (int)$no)->fetchColumn() ?: 0);
    $pdo->prepare('UPDATE screen_glasses SET total_qty = ? WHERE glass_no = ?')->execute([$qty, $no]);
    // الاسكرينات القديمة على نفس الرقم بتتزامن عشان تقارير المخزون تفضل متظبطة
    try {
        $pdo->prepare('UPDATE screen_protectors SET quantity = ?
                       WHERE id IN (SELECT screen_id FROM screen_glass_links WHERE glass_no = ?)')
            ->execute([$qty, $no]);
    } catch (Throwable $e) {
        // الجدول مش موجود؟ العدد الأساسي اتسجل
    }
    if ($old !== $qty && $id > 0) {
        try {
            $pdo->prepare('INSERT INTO screen_movements (screen_id, movement_type, qty_before, qty_after, note, user_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$id, 'adjust', $old, $qty, $en ? 'Quantity edited from the shelf board' : 'تعديل العدد من لوحة الرفوف', $user['full_name'] ?? '', date('Y-m-d H:i:s')]);
        } catch (Throwable $e) {
            // الحركة تحسين بس
        }
    }
    jsonResponse(['ok' => true, 'glass_no' => $no, 'quantity' => $qty,
        'message' => $en ? 'Quantity saved.' : 'العدد اتحفظ.']);
}

if ($action === 'adjust') {
    $id = (int)($input['id'] ?? 0);
    $delta = (int)($input['delta'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM screen_protectors WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        jsonResponse(['ok' => false, 'error' => $en ? 'Screen not found.' : 'الاسكرينة غير موجودة.'], 404);
    }
    $before = (int)$row['quantity'];
    $after = max(0, $before + $delta);
    $now = date('Y-m-d H:i:s');
    $pdo->prepare('UPDATE screen_protectors SET quantity = ?, updated_at = ? WHERE id = ?')->execute([$after, $now, $id]);
    $mv = $pdo->prepare('INSERT INTO screen_movements (screen_id, movement_type, qty_before, qty_after, note, user_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $mv->execute([$id, 'adjust', $before, $after, $en ? 'Quick stock adjust' : 'تعديل سريع للرصيد', $user['full_name'] ?? '', $now]);
    syncScreenToProduct($pdo, $id, $en);
    jsonResponse(['ok' => true, 'message' => $en ? 'Stock updated.' : 'تم تحديث الرصيد.', 'quantity' => $after]);
}

if ($action === 'delete') {
    $id = (int)($input['id'] ?? 0);
    $pdo->prepare('DELETE FROM screen_compatibility WHERE screen_id = ?')->execute([$id]);
    $pdo->prepare('DELETE FROM screen_protectors WHERE id = ?')->execute([$id]);
    jsonResponse(['ok' => true, 'message' => $en ? 'Screen removed.' : 'تم حذف الاسكرينة.']);
}

if ($action === 'move') {
    $id = (int)($input['id'] ?? 0);
    $shelf = trim((string)($input['shelf_code'] ?? ''));
    $drawer = trim((string)($input['drawer_label'] ?? ''));
    $pdo->prepare('UPDATE screen_protectors SET shelf_code = ?, drawer_label = ?, updated_at = ? WHERE id = ?')
        ->execute([$shelf ?: null, $drawer ?: null, date('Y-m-d H:i:s'), $id]);
    jsonResponse(['ok' => true, 'message' => $en ? 'Location updated.' : 'تم تحديث المكان.']);
}

jsonResponse(['ok' => false, 'error' => 'Invalid request.'], 400);

/* ------------------------------------------------------------ shared helpers */

/** every protector of the same glass (one card = all its types) */
function siblingScreenIds(PDO $pdo, array $screen): array
{
    $stmt = $pdo->prepare('
        SELECT id FROM screen_protectors
        WHERE is_active = 1 AND ROUND(width_mm, 1) = ROUND(?, 1) AND ROUND(height_mm, 1) = ROUND(?, 1)
    ');
    $stmt->execute([(float)($screen['width_mm'] ?? 0), (float)($screen['height_mm'] ?? 0)]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    if (!in_array((int)$screen['id'], $ids, true)) {
        $ids[] = (int)$screen['id'];
    }
    return $ids;
}

/** a new protector takes the device list of the protectors of the very same size (one ZEUS sheet = one size) */
function copySiblingLinks(PDO $pdo, int $screenId): int
{
    $linkSql = DB_DRIVER === 'sqlite'
        ? 'INSERT OR IGNORE INTO screen_compatibility (screen_id, model_id, link_type)'
        : 'INSERT IGNORE INTO screen_compatibility (screen_id, model_id, link_type)';
    $stmt = $pdo->prepare($linkSql . '
        SELECT DISTINCT ?, c.model_id, c.link_type FROM screen_protectors me
        INNER JOIN screen_protectors sib
            ON ROUND(sib.width_mm, 1) = ROUND(me.width_mm, 1)
           AND ROUND(sib.height_mm, 1) = ROUND(me.height_mm, 1)
           AND sib.id <> me.id
        INNER JOIN screen_compatibility c ON c.screen_id = sib.id
        WHERE me.id = ?
    ');
    $stmt->execute([$screenId, $screenId]);
    $count = $pdo->prepare('SELECT COUNT(*) FROM screen_compatibility WHERE screen_id = ?');
    $count->execute([$screenId]);
    return (int)$count->fetchColumn();
}

function applyInventoryStock(PDO $pdo, array $row): array
{
    if (empty($row['product_id'])) {
        return $row;
    }
    $stmt = $pdo->prepare('SELECT quantity FROM products WHERE id = ?');
    $stmt->execute([(int)$row['product_id']]);
    $qty = $stmt->fetchColumn();
    if ($qty !== false) {
        $row['quantity'] = (int)$qty;
        $row['is_low'] = $row['quantity'] <= (int)$row['low_stock_threshold'];
        $row['is_out'] = $row['quantity'] <= 0;
    }
    return $row;
}

function syncScreenToProduct(PDO $pdo, int $screenId, bool $en): void
{
    $stmt = $pdo->prepare('SELECT * FROM screen_protectors WHERE id = ?');
    $stmt->execute([$screenId]);
    $screen = $stmt->fetch();
    if (!$screen) {
        return;
    }
    $typeStmt = $pdo->prepare('SELECT * FROM screen_types WHERE slug = ? LIMIT 1');
    $typeStmt->execute([$screen['type_slug']]);
    $type = $typeStmt->fetch() ?: null;
    $label = $type ? ((string)$type['name_ar'] . ' · ' . sizeLabel($screen)) : sizeLabel($screen);
    $labelEn = $type ? ((string)$type['name_en'] . ' · ' . sizeLabel($screen)) : sizeLabel($screen);
    $now = date('Y-m-d H:i:s');
    $productId = (int)($screen['product_id'] ?? 0);
    if ($productId > 0) {
        $check = $pdo->prepare('SELECT id FROM products WHERE id = ?');
        $check->execute([$productId]);
        if (!$check->fetch()) {
            $productId = 0;
        }
    }
    if ($productId === 0) {
        $find = $pdo->prepare('SELECT id FROM products WHERE barcode = ? LIMIT 1');
        $find->execute([$screen['barcode']]);
        $existing = (int)$find->fetchColumn();
        if ($existing > 0) {
            $productId = $existing;
            $pdo->prepare('UPDATE screen_protectors SET product_id = ? WHERE id = ?')->execute([$productId, $screenId]);
        }
    }
    if ($productId > 0) {
        $pdo->prepare("
            UPDATE products SET barcode = ?, code_type = ?, name = ?, name_en = ?, category = 'screens',
                screen_type = ?, width_mm = ?, height_mm = ?,
                purchase_price = ?, sell_price = ?, min_sell_price = ?, quantity = ?, low_stock_threshold = ?,
                show_on_landing = 0, updated_at = ?
            WHERE id = ?
        ")->execute([
            $screen['barcode'], $screen['code_type'] ?: 'qr', $label, $labelEn,
            $screen['type_slug'], $screen['width_mm'], $screen['height_mm'],
            $screen['purchase_price'], $screen['sell_price'], $screen['min_sell_price'],
            $screen['quantity'], $screen['low_stock_threshold'], $now, $productId,
        ]);
        return;
    }
    $ins = $pdo->prepare("
        INSERT INTO products
            (barcode, code_type, name, name_en, category, condition_status, screen_type, width_mm, height_mm,
             purchase_price, sell_price, min_sell_price, quantity, low_stock_threshold, show_on_landing, is_featured, created_at, updated_at)
        VALUES (?, ?, ?, ?, 'screens', 'new', ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?)
    ");
    $ins->execute([
        $screen['barcode'], $screen['code_type'] ?: 'qr', $label, $labelEn,
        $screen['type_slug'], $screen['width_mm'], $screen['height_mm'],
        $screen['purchase_price'], $screen['sell_price'], $screen['min_sell_price'],
        $screen['quantity'], $screen['low_stock_threshold'], $now, $now,
    ]);
    $newId = (int)$pdo->lastInsertId();
    $pdo->prepare('UPDATE screen_protectors SET product_id = ? WHERE id = ?')->execute([$newId, $screenId]);
}
