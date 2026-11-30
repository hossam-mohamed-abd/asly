<?php
/**
 * منطق صور الأجهزة — بيستخدمه image.php (اللي المتصفح بينده) و tools/prime_images.php.
 *
 * الفكرة: كل صورة بتتخزّن في uploads/devices/<slug>.jpg أول مرة، وبعد كده بتتقدم
 * من نفس السيرفر. لو مفيش نت أو المصدر رفض، بنرجّع صورة بديلة فيها اسم الجهاز.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    require_once __DIR__ . '/../config/config.php';
}

function deviceImageDirs(): array
{
    $dir = APP_ROOT . '/uploads/devices';
    return [$dir, APP_ROOT . '/uploads/devices/tried'];
}

/** يضمن إن فولدرات الصور موجودة */
function deviceImageEnsureDirs(): bool
{
    [$dir, $tried] = deviceImageDirs();
    foreach ([$dir, $tried] as $d) {
        if (!is_dir($d) && !@mkdir($d, 0775, true) && !is_dir($d)) {
            return false;
        }
    }
    return true;
}

/** اسم ملف آمن من أي slug */
function deviceImageSafeSlug(string $slug): string
{
    $slug = strtolower(trim($slug));
    // الاسم المؤكد ممكن ييجي بالامتداد (ssa100b.gif) — الـ slug من غيره
    $slug = preg_replace('/\.(jpe?g|png|gif|webp)$/i', '', $slug) ?? $slug;
    $slug = preg_replace('/[^a-z0-9._-]+/', '-', $slug) ?? '';
    $slug = preg_replace('/-{2,}/', '-', $slug) ?? '';
    return trim($slug, '-.');
}

/** لينك الصورة الأصلي على GSMArena (بأي امتداد: jpg / gif / png) */
function deviceImageSourceUrl(string $file): string
{
    $file = trim($file);
    if ($file === '') {
        return '';
    }
    if (!preg_match('/\.(jpe?g|png|gif|webp)$/i', $file)) {
        $file .= '.jpg';
    }
    return 'https://fdn2.gsmarena.com/vv/bigpic/' . ltrim($file, '/');
}

/** نوع الصورة من امتداد الملف */
function deviceImageMime(string $path): string
{
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    return match ($ext) {
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        default => 'image/jpeg',
    };
}

/** مسار الصورة لو موجودة عندنا (مفيش أي اتصال شبكي في الدالة دي) */
function deviceImageLocalPath(string $slug): ?string
{
    $slug = deviceImageSafeSlug($slug);
    if ($slug === '') {
        return null;
    }
    [$dir] = deviceImageDirs();
    // الصورة ممكن تكون .jpg أو .gif (الأجهزة القديمة) أو png
    foreach (['jpg', 'jpeg', 'gif', 'png', 'webp'] as $ext) {
        $file = $dir . '/' . $slug . '.' . $ext;
        if (is_file($file) && (int)@filesize($file) > 1024) {
            return $file;
        }
    }
    // ملف محفوظ باسم فيه الامتداد نفسه (ssa100b.gif)
    $base = preg_replace('/\.[a-z0-9]+$/i', '', $slug);
    foreach (['gif', 'jpg', 'png', 'webp'] as $ext) {
        $file = $dir . '/' . $base . '.' . $ext;
        if (is_file($file) && (int)@filesize($file) > 1024) {
            return $file;
        }
    }
    return null;
}

/**
 * يرجّع مسار الصورة محليًا، وينزّلها من المصدر لو مش موجودة.
 *   ['path' => string|null, 'slug' => string, 'fetched' => bool]
 */
function deviceImageFetch(string $slug, string $alt = '', string $real = ''): array
{
    [$dir, $tried] = deviceImageDirs();
    $slug = deviceImageSafeSlug($slug);
    if ($slug === '' || !deviceImageEnsureDirs()) {
        return ['path' => null, 'slug' => $slug, 'fetched' => false];
    }

    $file = $dir . '/' . $slug . '.jpg';
    if (is_file($file) && (int)@filesize($file) > 1024) {
        return ['path' => $file, 'slug' => $slug, 'fetched' => false];
    }

    $marker = $tried . '/' . $slug . '.miss';
    // جرّبنا قبل كده وفشل؟ منعملش محاولة كل طلب (بس بعد يوم بنعيد)
    if (is_file($marker) && (time() - (int)@filemtime($marker)) < 86400) {
        return ['path' => null, 'slug' => $slug, 'fetched' => false];
    }

    // الاسم المؤكد من الكتالوج ليه الأولوية، وبعده التجارب
    if ($real === '') {
        $real = deviceImageSlugFromCatalog($slug);
    }
    $candidates = deviceImageCandidates($slug, $alt, $real);
    foreach ($candidates as $cand) {
        // الاسم المؤكد ممكن يكون بالامتداد (ssa100b.gif) — بنجرّبه زي ما هو وبـ .jpg
        $bytes = deviceImageDownload($cand);
        if ($bytes === null && preg_match('/\.(gif|png|webp)$/i', $cand)) {
            $bytes = deviceImageDownload(preg_replace('/\.[^.]+$/', '', $cand));
        }
        if ($bytes !== null) {
            // بنحفظ باسم الـ slug الأساسي (بامتداده الحقيقي لو مش jpg) عشان image.php يلاقيه على طول
            $ext = preg_match('/\.(gif|png|webp)$/i', $cand, $m) ? strtolower($m[1]) : 'jpg';
            if ($ext !== 'jpg') {
                $file = $dir . '/' . $slug . '.' . $ext;
            }
            if (@file_put_contents($file, $bytes) !== false) {
                @unlink($tried . '/' . $slug . '.miss');
                return ['path' => $file, 'slug' => $slug, 'fetched' => true];
            }
        }
    }

    @file_put_contents($marker, (string)time());
    return ['path' => null, 'slug' => $slug, 'fetched' => false];
}

/**
 * أسماء الملفات اللي بنجرّبها على GSMArena بالترتيب.
 * الصور القديمة عندهم بالشرطة السفلية (samsung_a100) والجديدة بالشرطة (samsung-a100)
 * واسم الملف مش دايمًا نفس اسم الصفحة — فبنجرّب كل الصيغ المعقولة مرة واحدة وبنخزّن النتيجة.
 */
function deviceImageCandidates(string $slug, string $alt = '', string $real = ''): array
{
    $slug = deviceImageSafeSlug($slug);
    $altSafe = deviceImageSafeSlug($alt);
    $rawAlt = preg_replace('/[^A-Za-z0-9._-]+/', '_', trim($alt)) ?? '';
    $out = [];
    foreach ([$real, $slug, $altSafe, str_replace('-', '_', $slug), trim($rawAlt, '_.')] as $c) {
        $c = strtolower(trim((string)$c));
        if ($c !== '' && !in_array($c, $out, true)) {
            $out[] = $c;
        }
    }
    return array_slice($out, 0, 4);
}

/**
 * خريطة: slug الكتالوج → اسم الملف المؤكد على GSMArena.
 * الكتالوج فيه `slug` (اللي بنجرّبه) و `alt` (الاسم الأصلي) و `real` (المؤكد من السكرابر).
 */
function deviceImageCatalogMap(): array
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }
    $map = [];
    $file = APP_ROOT . '/database/names/phone_catalog.json';
    if (!is_file($file)) {
        return $map;
    }
    $cat = json_decode((string)@file_get_contents($file), true);
    if (!is_array($cat)) {
        return $map;
    }
    foreach ($cat as $models) {
        if (!is_array($models)) {
            continue;
        }
        foreach ($models as $info) {
            if (!is_array($info)) {
                continue;
            }
            $slugKey = deviceImageSafeSlug((string)($info['slug'] ?? ''));
            if ($slugKey === '') {
                continue;
            }
            $real = (string)($info['real'] ?? '');
            if ($real !== '') {
                $map[$slugKey] = $real;
            }
        }
    }
    return $map;
}

function deviceImageSlugFromCatalog(string $slug): string
{
    return deviceImageCatalogMap()[deviceImageSafeSlug($slug)] ?? '';
}

/**
 * صورة الجهاز الجاهزة للعرض: مسار محلي لو موجودة، وإلا لينك image.php
 * (اللي بيحوّل على المصدر أو بيرجّع البديل) — فالكارت دايمًا فيه صورة.
 */
function deviceImageUrlFor(array $row): string
{
    $brand = trim((string)($row['brand'] ?? ''));
    $model = trim((string)($row['model_name'] ?? ''));
    $slug  = deviceImageSafeSlug((string)($row['image_slug'] ?? ''));

    $local = trim((string)($row['image_url'] ?? ''));
    // لينك الأدمن (جوجل درايف/أي صورة على النت) هو اللي يظهر على طول
    if ($local !== '' && preg_match('#^https?://#i', $local)
        && stripos($local, 'gsmarena.com') === false) {
        return $local;
    }
    if ($local !== '' && !preg_match('#^https?://#i', $local)) {
        return appUrl($local);
    }
    if ($slug !== '' && ($file = deviceImageLocalPath($slug)) !== null) {
        return appUrl('uploads/devices/' . basename($file));
    }
    $real = trim((string)($row['image_real'] ?? ''));
    if ($real === '') {
        $real = deviceImageSlugFromCatalog($slug);
    }
    if ($slug === '' && $real === '') {
        // مفيش أي صورة معروفة → البديل اللي فيه الاسم على طول
        $q = ['ph' => '1', 'b' => $brand, 'm' => $model];
        return appUrl('image.php') . '?' . http_build_query($q);
    }
    $q = ['slug' => $slug];
    $alt = trim((string)($row['image_alt'] ?? ''));
    if ($alt !== '') {
        $q['alt'] = $alt;
    }
    if ($real !== '' && $real !== $slug) {
        $q['real'] = $real;
    }
    if ($brand !== '') {
        $q['b'] = $brand;
    }
    if ($model !== '') {
        $q['m'] = $model;
    }
    return appUrl('image.php') . '?' . http_build_query($q);
}

/** يجيب بايتات الصورة من GSMArena (الفولدر الكبير أول، وبعده الوسط) */
function deviceImageDownload(string $slug): ?string
{
    if (!function_exists('curl_init')) {
        $ctx = stream_context_create([
            'http' => [
                'timeout' => 5,
                'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
                'header' => "Referer: https://www.gsmarena.com/\r\nAccept: image/avif,image/webp,image/jpeg,*/*\r\n",
                'follow_location' => 1,
            ],
        ]);
        foreach (['https://fdn2.gsmarena.com/vv/bigpic/', 'https://cdn2.gsmarena.com/vv/bigpic/'] as $base) {
            $bytes = @file_get_contents($base . $slug . '.jpg', false, $ctx);
            if (is_string($bytes) && strlen($bytes) > 1024) {
                return $bytes;
            }
        }
        return null;
    }

    foreach (['https://fdn2.gsmarena.com/vv/bigpic/', 'https://cdn2.gsmarena.com/vv/bigpic/'] as $base) {
        $ch = curl_init($base . $slug . '.jpg');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
            CURLOPT_HTTPHEADER => ['Accept: image/avif,image/webp,image/jpeg,*/*'],
            CURLOPT_REFERER => 'https://www.gsmarena.com/',
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $bytes = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 200 && is_string($bytes) && strlen($bytes) > 1024) {
            return $bytes;
        }
    }
    return null;
}

/**
 * يحلّ صورة الجهاز للعرض في المتصفح. لو الملف موجود بيرجّعه، ولو لأ بيحاول
 * ينزّله مرة واحدة (بحد زمني قصير) وبعدها بيرجّع null عشان تتعرض الصورة البديلة.
 */
function deviceImageResolve(string $slug, string $alt = ''): array
{
    $slug = deviceImageSafeSlug($slug);
    if ($slug === '') {
        return ['path' => null, 'slug' => ''];
    }
    [$dir] = deviceImageDirs();
    $file = $dir . '/' . $slug . '.jpg';
    if (is_file($file) && (int)@filesize($file) > 1024) {
        return ['path' => $file, 'slug' => $slug];
    }
    $got = deviceImageFetch($slug, $alt);
    return ['path' => $got['path'], 'slug' => $got['slug']];
}

/** صورة بديلة (SVG) فيها اسم الجهاز — عشان الكارت يبقى فيه حاجة مفهومة مش مربع مكسور */
function deviceImagePlaceholderSvg(string $brand = '', string $name = ''): string
{
    $brand = trim($brand);
    $name  = trim($name);
    if ($name === '' && $brand === '') {
        $name = 'Asly';
    }
    $text = $name !== '' ? $name : $brand;
    $sub  = ($brand !== '' && $brand !== $text) ? $brand : '';
    $h = static function (string $s): string {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    $len = mb_strlen($text, 'UTF-8');
    $size = $len > 26 ? 15 : ($len > 18 ? 18 : ($len > 12 ? 22 : 26));
    $esc = $h(mb_substr($text, 0, 40, 'UTF-8'));
    $escSub = $h(mb_substr($sub, 0, 24, 'UTF-8'));
    return '<svg xmlns="http://www.w3.org/2000/svg" width="240" height="240" viewBox="0 0 240 240">'
        . '<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1">'
        . '<stop offset="0" stop-color="#eef7f7"/><stop offset="1" stop-color="#dfeef0"/></linearGradient></defs>'
        . '<rect width="240" height="240" rx="18" fill="url(#g)"/>'
        . '<rect x="88" y="34" width="64" height="104" rx="10" fill="none" stroke="#9fc4c7" stroke-width="3"/>'
        . '<rect x="104" y="46" width="32" height="66" rx="4" fill="#cfe3e5"/>'
        . '<circle cx="120" cy="126" r="4" fill="#9fc4c7"/>'
        . '<text x="120" y="176" font-family="system-ui,-apple-system,Segoe UI,Roboto,sans-serif" font-size="' . $size . '"'
        . ' font-weight="700" fill="#0f172a" text-anchor="middle">' . $esc . '</text>'
        . ($escSub !== ''
            ? '<text x="120" y="200" font-family="system-ui,-apple-system,Segoe UI,Roboto,sans-serif" font-size="14"'
              . ' font-weight="600" fill="#64748b" text-anchor="middle">' . $escSub . '</text>'
            : '')
        . '</svg>';
}
