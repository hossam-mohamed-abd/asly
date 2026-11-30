<?php
/**
 * صور الأجهزة — نقطة واحدة بتيخدم كل الكروت.
 *
 *   image.php?slug=samsung-galaxy-a15&real=samsung-galaxy-a15.jpg&b=Samsung&m=Galaxy A15
 *   image.php?ph=1&b=Samsung&m=Galaxy A15      ← الكارت البديل اللي فيه اسم الجهاز
 *
 * الترتيب:
 *   ١) الصورة متخزّنة عندنا في uploads/devices (أسرع حاجة، كاش شهر) → بنبعتها.
 *   ٢) مش متخزّنة → بنحوّل المتصفح على لينك الصورة الأصلي على GSMArena (302).
 *      التحويل ده فوري: مفيش أي تحميل على السيرفر، فالصفحة مش بتستنّى ومفيش ريلود.
 *   ٣) لو حتى ده فشل (الصورة مش موجودة) → الكارت بيطلب ?ph=1 وبياخد صورة
 *      مكتوب عليها اسم الجهاز. يعني مفيش مربع مكسور أبدًا.
 *
 * التخزين المحلي بيحصل في الخلفية (tools/prime_images.php) — مش هنا.
 */
declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/device_images.php';
appSessionOpenReadOnly();

$brand = trim((string)($_GET['b'] ?? ''));
$model = trim((string)($_GET['m'] ?? ''));

// ٣) الصورة البديلة (اسم الجهاز) — سريعة وبدون أي اتصال شبكي
if (!empty($_GET['ph'])) {
    header('Content-Type: image/svg+xml; charset=utf-8');
    header('Cache-Control: public, max-age=604800');
    echo deviceImagePlaceholderSvg($brand, $model !== '' ? $model : trim((string)($_GET['slug'] ?? '')));
    exit;
}

$slug = deviceImageSafeSlug((string)($_GET['slug'] ?? ''));
$real = deviceImageSafeSlug((string)($_GET['real'] ?? ''));
$alt  = deviceImageSafeSlug((string)($_GET['alt'] ?? ''));

// ١) متخزّنة عندنا؟
$file = null;
foreach (array_unique(array_filter([$slug, $real, $alt, deviceImageSafeSlug(deviceImageSlugFromCatalog($slug))])) as $trySlug) {
    $file = deviceImageLocalPath($trySlug);
    if ($file !== null) {
        $slug = $trySlug;
        break;
    }
}

if ($file !== null) {
    $mtime = (int)@filemtime($file);
    $etag  = '"' . $slug . '-' . $mtime . '"';
    header('Cache-Control: public, max-age=2592000');
    header('ETag: ' . $etag);
    if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    header('Content-Type: ' . deviceImageMime($file));
    header('Content-Length: ' . (string)@filesize($file));
    readfile($file);
    exit;
}

// ٢) تحويل فوري على المصدر (المتصفح هو اللي بيحمّلها — السيرفر مش بيعمل حاجة)
$target = '';
if ($real !== '') {
    $target = deviceImageSourceUrl($real);
} elseif ($slug !== '') {
    $viaCatalog = deviceImageSlugFromCatalog($slug);
    $target = deviceImageSourceUrl($viaCatalog !== '' ? $viaCatalog : $slug);
}

if ($target !== '') {
    header('Cache-Control: public, max-age=3600');
    header('Location: ' . $target, true, 302);
    exit;
}

// مفيش أي اسم صورة → البديل
header('Content-Type: image/svg+xml; charset=utf-8');
header('Cache-Control: public, max-age=604800');
echo deviceImagePlaceholderSvg($brand, $model !== '' ? $model : $slug);
