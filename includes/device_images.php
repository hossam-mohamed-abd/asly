<?php
/**
 * منطق صور الأجهزة — بيستخدمه image.php (اللي المتصفح بينده) و tools/fetch_device_images.php.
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
    $slug = preg_replace('/[^a-z0-9._-]+/', '-', $slug) ?? '';
    $slug = preg_replace('/-{2,}/', '-', $slug) ?? '';
    return trim($slug, '-.');
}

/**
 * يرجّع مسار الصورة محليًا، وينزّلها من المصدر لو مش موجودة.
 *   ['path' => string|null, 'slug' => string, 'fetched' => bool]
 */
function deviceImageFetch(string $slug, string $alt = ''): array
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

    $candidates = deviceImageCandidates($slug, $alt);
    foreach ($candidates as $cand) {
        $bytes = deviceImageDownload($cand);
        if ($bytes !== null) {
            if (@file_put_contents($file, $bytes) !== false) {
                @unlink($tried . '/' . $slug . '.miss');
                return ['path' => $file, 'slug' => $cand, 'fetched' => true];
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
function deviceImageCandidates(string $slug, string $alt = ''): array
{
    $slug = deviceImageSafeSlug($slug);
    $altSafe = deviceImageSafeSlug($alt);
    $rawAlt = preg_replace('/[^A-Za-z0-9._-]+/', '_', trim($alt)) ?? '';
    $out = [];
    foreach ([$slug, $altSafe, str_replace('-', '_', $slug), trim($rawAlt, '_.')] as $c) {
        $c = strtolower(trim((string)$c));
        if ($c !== '' && !in_array($c, $out, true)) {
            $out[] = $c;
        }
    }
    return array_slice($out, 0, 4);
}

/** يجيب بايتات الصورة من GSMArena (الفولدر الكبير أول، وبعده الوسط) */
function deviceImageDownload(string $slug): ?string
{
    if (!function_exists('curl_init')) {
        $ctx = stream_context_create([
            'http' => [
                'timeout' => 8,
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
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 6,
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
