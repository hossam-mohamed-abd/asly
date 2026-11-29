<?php
/**
 * تنزيل صور الأجهزة جوه المشروع نفسه.
 *
 *   php tools/fetch_device_images.php
 *   php tools/fetch_device_images.php --limit=500
 *   php tools/fetch_device_images.php --brand=Samsung
 *
 * ولو مش عندك CLI: افتح اللينك ده وانت داخل كأدمن
 *   http://localhost/asly/tools/fetch_device_images.php?start=0
 * وكل مرة بياخد دفعة (٤٠٠ صورة) ويقولك تعمل إيه بعدها.
 *
 * بيروح لـ uploads/devices/<slug>.jpg. الصور بتتقدم بعد كده من image.php،
 * فمش لازم تلمس device_models — الصورة المحلية بتتقرأ على طول لو موجودة.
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
    $_SERVER['SCRIPT_NAME'] = '/tools/fetch_device_images.php';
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

$limit  = max(1, min(2000, (int)($_GET['limit'] ?? 400)));
$start  = max(0, (int)($_GET['start'] ?? 0));
$brand  = trim((string)($_GET['brand'] ?? ''));
$force  = !empty($_GET['force']);

$dir = __DIR__ . '/../uploads/devices';
if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
    exit("مش قادر أعمل فولدر uploads/devices\n");
}

$pdo = Database::getConnection();

$where = ["(image_slug IS NOT NULL AND image_slug <> '')"];
$params = [];
if ($brand !== '') {
    $where[] = 'LOWER(brand) = LOWER(?)';
    $params[] = $brand;
}
if (!$force) {
    // اللي صورته لسه لينك خارجي بس
    $where[] = "(image_url IS NULL OR image_url = '' OR image_url LIKE 'http%')";
}
$sql = 'SELECT id, brand, model_name, image_slug, image_url, image_alt FROM device_models WHERE ' . implode(' AND ', $where)
     . ' ORDER BY id ASC LIMIT ' . $limit . ' OFFSET ' . $start;
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$total = (int)$pdo->query('SELECT COUNT(*) FROM device_models')->fetchColumn();

echo "الكتالوج: {$total} جهاز · الدفعة دي: " . count($rows) . " (بداية {$start})\n";
if (!$rows) {
    echo "خلصنا — مفيش صور مستنية.\n";
    exit;
}

$ok = 0; $skip = 0; $fail = 0;
$failSamples = [];

$ctx = stream_context_create([
    'http' => [
        'timeout' => 12,
        'user_agent' => 'Mozilla/5.0 (compatible; AslyCatalog/1.0)',
        'follow_location' => 1,
    ],
    'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
]);

foreach ($rows as $r) {
    $slug = (string)$r['image_slug'];
    $file = $dir . '/' . $slug . '.jpg';

    if (is_file($file) && filesize($file) > 1024) {
        $skip++;
        continue;
    }
    $alt = (string)($r['image_alt'] ?? '');
    $got = deviceImageFetch($slug, $alt);
    if ($got['path'] === null) {
        $fail++;
        if (count($failSamples) < 6) {
            $failSamples[] = $r['brand'] . ' ' . $r['model_name'] . ' → ' . $slug;
        }
        continue;
    }
    $ok++;
    if ($ok % 50 === 0) {
        echo "  … {$ok} صورة\n";
    }
}

echo "\nتنزيل جديد: {$ok} · موجودة أصلاً: {$skip} · فشلت: {$fail}\n";
if ($failSamples) {
    echo "أمثلة فشلت:\n  - " . implode("\n  - ", $failSamples) . "\n";
}
$next = $start + count($rows);
echo "\nالصفحة اللي بعدها: ?start={$next}\n";
