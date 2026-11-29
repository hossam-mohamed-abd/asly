<?php
/**
 * صور الأجهزة: بتيجي من على السيرفر بتاعنا مش من لينك خارجي مباشر.
 *
 *   image.php?slug=samsung-galaxy-a15
 *   image.php?slug=samsung-galaxy-a15&alt=samsung_galaxy_a15&b=Samsung&m=Galaxy A15
 *
 * ليه؟ GSMArena بتمنع إن الصورة تتحمّل من موقع تاني (hotlink)، فاللينك المباشر
 * بيطلع مربع مكسور. هنا السيرفر بيجيب الصورة مرة واحدة، يخزّنها في
 * uploads/devices/ ويبعتها من نفس الدومين — فبتشتغل وبتتخزن في كاش المتصفح.
 *
 * ولو الصورة مش موجودة على المصدر، بيرجّع صورة بديلة فيها اسم الجهاز —
 * يعني مفيش كارت فاضي أبدًا.
 */
declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/device_images.php';

$slug  = (string)($_GET['slug'] ?? '');
$alt   = (string)($_GET['alt'] ?? '');
$brand = (string)($_GET['b'] ?? '');
$model = (string)($_GET['m'] ?? '');

$resolved = deviceImageResolve($slug, $alt);

if ($resolved['path'] !== null) {
    $mtime = (int)@filemtime($resolved['path']);
    $etag  = '"' . $resolved['slug'] . '-' . $mtime . '"';
    if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . (string)@filesize($resolved['path']));
    header('Cache-Control: public, max-age=2592000');
    header('ETag: ' . $etag);
    readfile($resolved['path']);
    exit;
}

// مفيش صورة من المصدر → صورة بديلة فيها اسم الجهاز (ومعاها كاش قصير عشان نعيد المحاولة بعدين)
header('Content-Type: image/svg+xml; charset=utf-8');
header('Cache-Control: public, max-age=86400');
echo deviceImagePlaceholderSvg($brand, $model !== '' ? $model : $slug);
