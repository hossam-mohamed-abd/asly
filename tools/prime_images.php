<?php
/**
 * تجهيز صور الأجهزة — بيمشي في الخلفية بدون ما يعطّل أي صفحة.
 *
 *   php tools/prime_images.php            # دفعة صغيرة (٦٠ صورة / ٢٥ ثانية)
 *   php tools/prime_images.php --limit=500
 *   php tools/prime_images.php --all      # لحد ما يخلص (CLI)
 *   php tools/prime_images.php --status    # كام جهاز ليه صورة وكام لسه
 *
 * الفكرة: الصفحة بتفتح على طول، والصور بتتجهّز في الخلفية. أول ما الصورة تنزل،
 * image.php بيبعتها من عندنا (سريعة + كاش)، ولو لسه مش موجودة بيطلع مكانها كارت
 * فيه اسم الجهاز — يعني مفيش مربع مكسور ومفيش انتظار.
 *
 * بيشتغل لوحده (lock) عشان ميعملش شغل مكرر لو أكتر من حد فتح الصفحة.
 */
declare(strict_types=1);

$isCli = PHP_SAPI === 'cli';

if ($isCli) {
    $args = [];
    foreach (array_slice($argv, 1) as $a) {
        if (preg_match('/^--([a-z_]+)(?:=(.*))?$/', $a, $m)) {
            $args[$m[1]] = $m[2] ?? '1';
        }
    }
    $_GET = array_merge($_GET, $args);
    $_SERVER['SCRIPT_NAME'] = '/tools/prime_images.php';
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REQUEST_METHOD'] = 'GET';
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/device_images.php';

if (!$isCli) {
    if (empty($_SESSION['user_id']) || (($_SESSION['role'] ?? '') !== 'admin')) {
        http_response_code(403);
        exit('لازم تدخل كأدمن الأول.');
    }
    header('Content-Type: text/plain; charset=utf-8');
}

$pdo = Database::getConnection();
$dir = APP_ROOT . '/uploads/devices';
deviceImageEnsureDirs();

if (!empty($_GET['status'])) {
    $total = (int)$pdo->query('SELECT COUNT(*) FROM device_models')->fetchColumn();
    $local = 0;
    foreach ((array)@glob($dir . '/*.jpg') as $f) {
        if ((int)@filesize($f) > 1024) {
            $local++;
        }
    }
    $linked = (int)$pdo->query("SELECT COUNT(*) FROM device_models WHERE image_url LIKE 'uploads/devices/%'")->fetchColumn();
    echo "إجمالي الأجهزة: {$total}\nصور متخزّنة على السيرفر: {$local}\nصفوف مربوطة بالصورة المحلية: {$linked}\nالباقي: " . max(0, $total - $local) . "\n";
    exit;
}

$limit = max(1, min(5000, (int)($_GET['limit'] ?? 60)));
$timeBox = max(5, min(120, (int)($_GET['seconds'] ?? 25)));
$brand = trim((string)($_GET['brand'] ?? ''));
$all = $isCli && !empty($_GET['all']);

// قفل: مفيش نسختين بيشتغلوا في نفس الوقت
$lockFile = sys_get_temp_dir() . '/asly_images_prime.lock';
$lock = @fopen($lockFile, 'c');
if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "فيه نسخة شغالة بالفعل — استنى شوية.\n";
    exit;
}

$start = microtime(true);
$where = ["image_slug IS NOT NULL", "image_slug <> ''"];
$params = [];
if ($brand !== '') {
    $where[] = 'LOWER(brand) = LOWER(?)';
    $params[] = $brand;
}
$rows = [];
$offset = 0;
$chunk = max(200, $limit * 4);
// بنلف على الأسماء لحد ما نلاقي اللي لسه من غير صورة محلية
while (count($rows) < $limit && microtime(true) - $start < $timeBox) {
    $sql = 'SELECT id, brand, model_name, image_slug, image_alt FROM device_models WHERE ' . implode(' AND ', $where)
         . ' ORDER BY id ASC LIMIT ' . $chunk . ' OFFSET ' . $offset;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $page = $stmt->fetchAll();
    if (!$page) {
        break;
    }
    foreach ($page as $r) {
        if (deviceImageLocalPath((string)$r['image_slug']) === null) {
            $rows[] = $r;
            if (count($rows) >= $limit) {
                break;
            }
        }
    }
    $offset += $chunk;
    if (count($page) < $chunk) {
        break;
    }
}

$ok = 0;
$fail = 0;
foreach ($rows as $r) {
    if (microtime(true) - $start > $timeBox) {
        break;
    }
    $real = deviceImageSlugFromCatalog((string)$r['image_slug']);
    $got = deviceImageFetch((string)$r['image_slug'], (string)($r['image_alt'] ?? ''), $real);
    if ($got['path'] !== null) {
        $ok++;
    } else {
        $fail++;
    }
}

echo "الصور: نجحت {$ok} · فشلت {$fail} · الوقت " . round(microtime(true) - $start, 1) . "ث\n";
if ($all) {
    echo "بنكمّل…\n";
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --all --limit=' . $limit);
}
