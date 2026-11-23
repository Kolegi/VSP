<?php
/**
 * Комплексний набір автотестів для локальної перевірки міні-адмінки та публічної частини сайту.
 *
 * Запуск (при запущеному локальному PHP-сервері на http://localhost:8000):
 *   php -c php-local.ini tests/run-all.php
 *
 * Змінні середовища (необов'язково):
 *   VSP_TEST_URL   — базовий URL сервера (за замовчуванням http://localhost:8000)
 *   VSP_TEST_USER  — логін адмінки (за замовчуванням admin)
 *   VSP_TEST_PASS  — пароль адмінки (за замовчуванням Test2026!)
 *
 * Сумісний із PHP 7.4+ та PHP 8.x. Не зачіпає існуючі новини у build/data/news.json.
 */

$base = rtrim((string)(getenv('VSP_TEST_URL') ?: 'http://localhost:8000'), '/');
$user = (string)(getenv('VSP_TEST_USER') ?: 'admin');
$pass = (string)(getenv('VSP_TEST_PASS') ?: 'Test2026!');

$projectRoot = dirname(__DIR__);
$buildRoot = $projectRoot . DIRECTORY_SEPARATOR . 'build';

$passed = 0;
$createdSlugs = [];
$authCookieJar = '';
$authCsrf = '';

function ok($cond, $msg) {
    global $passed;
    if (!$cond) {
        fwrite(STDERR, "[FAIL] $msg\n");
        exit(1);
    }
    $passed++;
    echo "[OK] $msg\n";
}

function httpCall($method, $url, $body = null, $headers = [], &$cookieJar = '') {
    $hdrs = [];
    foreach ($headers as $k => $v) {
        $hdrs[] = "$k: $v";
    }
    if ($cookieJar !== '') {
        $hdrs[] = "Cookie: $cookieJar";
    }
    $opts = [
        'http' => [
            'method'        => $method,
            'header'        => implode("\r\n", $hdrs),
            'ignore_errors' => true,
            'timeout'       => 15,
        ],
    ];
    if ($body !== null) {
        $opts['http']['content'] = $body;
    }
    $resp = @file_get_contents($url, false, stream_context_create($opts));
    $status = 0;
    $rawHeaders = isset($http_response_header) && is_array($http_response_header) ? $http_response_header : [];
    if (!empty($rawHeaders) && preg_match('#HTTP/\S+\s+(\d{3})#', $rawHeaders[0], $m)) {
        $status = (int)$m[1];
    }
    foreach ($rawHeaders as $h) {
        if (stripos($h, 'Set-Cookie:') === 0) {
            $kv = trim(explode(';', trim(substr($h, 11)))[0]);
            if (strpos($kv, 'VSP_NEWS_ADM=') === 0) {
                $cookieJar = $kv;
            }
        }
    }
    return ['status' => $status, 'headers' => $rawHeaders, 'body' => (string)$resp];
}

function makeJpg($r, $g, $b, $w = 900, $h = 600) {
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, $r, $g, $b));
    ob_start();
    imagejpeg($im, null, 85);
    $bytes = ob_get_clean();
    imagedestroy($im);
    return $bytes;
}

function buildMultipart($fields, $files, &$boundaryOut) {
    $boundaryOut = '----VspTest' . bin2hex(random_bytes(8));
    $parts = [];
    foreach ($fields as $item) {
        $parts[] = "--$boundaryOut\r\n"
                 . "Content-Disposition: form-data; name=\"{$item[0]}\"\r\n\r\n"
                 . "{$item[1]}\r\n";
    }
    foreach ($files as $f) {
        $mime = isset($f[3]) ? $f[3] : 'image/jpeg';
        $parts[] = "--$boundaryOut\r\n"
                 . "Content-Disposition: form-data; name=\"{$f[0]}\"; filename=\"{$f[1]}\"\r\n"
                 . "Content-Type: $mime\r\n\r\n"
                 . "{$f[2]}\r\n";
    }
    $parts[] = "--$boundaryOut--\r\n";
    return implode('', $parts);
}

// Гарантоване прибирання тимчасових тестових новин навіть у разі падіння тесту
register_shutdown_function(function () use (&$createdSlugs, &$authCookieJar, &$authCsrf, $base) {
    if (empty($createdSlugs) || $authCookieJar === '' || $authCsrf === '') {
        return;
    }
    foreach (array_unique($createdSlugs) as $slug) {
        httpCall('POST', "$base/admin/api.php?action=delete", json_encode(['id' => $slug]), [
            'Content-Type' => 'application/json',
            'X-CSRF-Token' => $authCsrf,
        ], $authCookieJar);
    }
});

echo "=== 1. Статичні перевірки збірки (build/) ===\n";

ok(is_dir($buildRoot), 'Каталог build/ існує');
ok(!is_dir($buildRoot . '/tests'), '#28: Папка tests/ НЕ копіюється в build/');
ok(is_file($buildRoot . '/includes/news-helpers.php') && is_file($buildRoot . '/includes/.htaccess'), '#5: includes/news-helpers.php та includes/.htaccess зібрані в build/');
ok(!is_dir($buildRoot . '/admin/lib'), '#5: Застарілу папку build/admin/lib прибрано');

$newsItemSrc = (string)@file_get_contents($buildRoot . '/news-item.php');
ok(strpos($newsItemSrc, '/admin/lib/helpers.php') === false, '#5: news-item.php не залежить від папки /admin/');
ok(strpos($newsItemSrc, '<style>') === false, '#10: У build/news-item.php немає вбудованого блоку <style>');
ok(strpos($newsItemSrc, 'aos.css') === false && strpos($newsItemSrc, 'aos.js') === false, '#11: Зайві CDN-теги AOS прибрано з news-item.php');

$indexHtml = (string)@file_get_contents($buildRoot . '/index.html');
ok(strpos($indexHtml, 'news-1.png') === false, '#8/#25: У build/index.html прибрано хардкод-заглушки news-1.png');

$styleCss = (string)@file_get_contents($buildRoot . '/style.css');
ok(strpos($styleCss, '../assets/fonts/') === false, '#26: У style.css немає битих шляхів ../assets/fonts/');
ok(strpos($styleCss, '/fonts/e-Ukraine/e-Ukraine-Bold.woff2') !== false, '#26: style.css посилається на /fonts/e-Ukraine/e-Ukraine-Bold.woff2');
ok(
    strpos($styleCss, '.vsp-article-body') !== false &&
    strpos($styleCss, '.vsp-figure') !== false &&
    strpos($styleCss, '.vsp-gallery-grid') !== false &&
    strpos($styleCss, '.vsp-lightbox') !== false,
    '#10: Усі .vsp-* стилі скомпільовано у кешований build/style.css (' . strlen($styleCss) . ' байт)'
);
ok(
    strpos($styleCss, 'backdrop-blur') === false &&
    strpos($styleCss, 'grid-cols-4') === false,
    '#14: Класи адмінки (backdrop-blur, grid-cols-4) не потрапляють у публічний build/style.css'
);

$adminIndexSrc = (string)@file_get_contents($buildRoot . '/admin/index.php');
ok(
    is_file($buildRoot . '/admin/assets/rich-editor.js') && is_file($buildRoot . '/admin/assets/admin.js'),
    '#27: Модулі rich-editor.js та admin.js зібрані в build/admin/assets/'
);
$posRich = strpos($adminIndexSrc, 'rich-editor.js');
$posAdm = strpos($adminIndexSrc, 'admin.js');
ok($posRich !== false && $posAdm !== false && $posRich < $posAdm, '#27: rich-editor.js підключається в admin/index.php перед admin.js');

echo "\n=== 2. Юніт-перевірки PHP-ядра (includes/news-helpers.php) ===\n";

define('VSP_ADMIN_INIT', true);
define('VSP_ADMIN_DIR', $buildRoot . DIRECTORY_SEPARATOR . 'admin');
require_once $buildRoot . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'news-helpers.php';

ok(
    vsp_ini_bytes('64M') === 64 * 1024 * 1024 &&
    vsp_ini_bytes('512K') === 512 * 1024 &&
    vsp_ini_bytes('1G') === 1024 * 1024 * 1024 &&
    vsp_ini_bytes('-1') === -1,
    '#7: vsp_ini_bytes() коректно парсить M/K/G/-1'
);

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['CONTENT_LENGTH'] = (string)(200 * 1024 * 1024);
$errPost = vsp_check_post_size_exceeded();
ok($errPost !== null && strpos($errPost, 'перевищує ліміт сервера') !== false, '#7: vsp_check_post_size_exceeded() виявляє перевищення post_max_size');
unset($_SERVER['CONTENT_LENGTH'], $_SERVER['REQUEST_METHOD']);

// Валідний PNG-заголовок 10000x5000 (50 Мп) для перевірки GD-захисту без витрати RAM
$tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$hugeHeaderPng = substr($tinyPng, 0, 16) . pack('NN', 10000, 5000) . substr($tinyPng, 24);
$tmpHuge = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vsp_huge_test_' . bin2hex(random_bytes(4)) . '.png';
file_put_contents($tmpHuge, $hugeHeaderPng);
$gdRes = vsp_process_uploaded_image([
    'name'     => 'huge50mp.png',
    'tmp_name' => $tmpHuge,
    'error'    => UPLOAD_ERR_OK,
    'size'     => filesize($tmpHuge),
], 'test_slug_guard', 'test');
@unlink($tmpHuge);
ok(isset($gdRes['error']) && strpos($gdRes['error'], '10000×5000') !== false, '#3: GD-захист відхиляє фото 50 Мп до декодування');

$lockObserved = false;
vsp_with_news_lock(function () use (&$lockObserved) {
    $paths = vsp_paths();
    $fp2 = fopen($paths['news_lock'], 'c+');
    $couldLock = flock($fp2, LOCK_EX | LOCK_NB);
    $lockObserved = !$couldLock;
    if ($couldLock) {
        flock($fp2, LOCK_UN);
    }
    fclose($fp2);
});
ok($lockObserved, '#1: vsp_with_news_lock() тримає ексклюзивне блокування flock LOCK_EX');

$excerptCheck = vsp_make_excerpt('<h2>Заголовок</h2><p>Абзац тексту.</p>', 160);
ok(strpos($excerptCheck, 'Заголовок Абзац') !== false, 'vsp_make_excerpt() не склеює слова між сусідніми HTML-тегами');

$sanitized = vsp_sanitize_html('<h2 onclick="alert(1)">Ок</h2><p><a href="javascript:evil()">bad</a><a href="https://ntpu.org.ua">good</a></p><script>x()</script>');
ok(
    strpos($sanitized, '<script>') === false &&
    strpos($sanitized, 'onclick') === false &&
    strpos($sanitized, 'javascript:') === false &&
    strpos($sanitized, 'https://ntpu.org.ua') !== false &&
    strpos($sanitized, '<h2>Ок</h2>') !== false,
    'vsp_sanitize_html() вирізає XSS та зберігає безпечну розмітку'
);

echo "\n=== 3. Живі HTTP-перевірки ($base) ===\n";

$rCss = httpCall('GET', "$base/style.css");
ok($rCss['status'] === 200, "GET /style.css -> 200 (сервер $base доступний)");

$rFont = httpCall('GET', "$base/fonts/e-Ukraine/e-Ukraine-Bold.woff2");
ok($rFont['status'] === 200 && strlen($rFont['body']) > 5000, '#26: /fonts/e-Ukraine/e-Ukraine-Bold.woff2 -> 200 OK');

$rRich = httpCall('GET', "$base/admin/assets/rich-editor.js");
$rAdmJs = httpCall('GET', "$base/admin/assets/admin.js");
ok($rRich['status'] === 200 && strpos($rRich['body'], 'window.VspRichEditor') !== false, '#27: /admin/assets/rich-editor.js віддається HTTP 200');
ok($rAdmJs['status'] === 200 && strpos($rAdmJs['body'], 'VspRichEditor.attachEditor') !== false, '#27: /admin/assets/admin.js підключає VspRichEditor');

$rPublicApi = httpCall('GET', "$base/api/news.php");
$pubList = json_decode($rPublicApi['body'], true);
ok($rPublicApi['status'] === 200 && is_array($pubList), 'GET /api/news.php -> 200 та валідний JSON');

// Авторизація
$rUnauth = httpCall('POST', "$base/admin/api.php?action=delete", json_encode(['id' => 'nonexistent']), ['Content-Type' => 'application/json']);
ok($rUnauth['status'] === 401 || $rUnauth['status'] === 403, 'Неавторизований POST delete відхилено (HTTP ' . $rUnauth['status'] . ')');

$rMe = httpCall('GET', "$base/admin/api.php?action=me", null, [], $authCookieJar);
$me = json_decode($rMe['body'], true);
ok($rMe['status'] === 200 && !empty($me['csrf']), 'Отримано початковий CSRF-токен');
$authCsrf = $me['csrf'];

$rLogin = httpCall('POST', "$base/admin/api.php?action=login", json_encode([
    'username' => $user,
    'password' => $pass,
    'csrf'     => $authCsrf,
]), ['Content-Type' => 'application/json'], $authCookieJar);
$login = json_decode($rLogin['body'], true);
ok($rLogin['status'] === 200 && !empty($login['ok']) && !empty($login['csrf']), 'Вхід в адмінку -> 200 + новий CSRF');
$authCsrf = $login['csrf'];

// #12: action=list без дискового сканування, action=system_info з усіма метриками
$rList = httpCall('GET', "$base/admin/api.php?action=list", null, [], $authCookieJar);
$listData = json_decode($rList['body'], true);
ok($rList['status'] === 200 && !array_key_exists('uploads_mb', $listData['stats'] ?? []), '#12: action=list не сканує папку image/news');

$rSys = httpCall('GET', "$base/admin/api.php?action=system_info", null, [], $authCookieJar);
$sysData = json_decode($rSys['body'], true);
ok(
    $rSys['status'] === 200 &&
    isset($sysData['info']['uploads_mb']) &&
    isset($sysData['info']['php_version']) &&
    isset($sysData['info']['backups_count']),
    '#12/#2: action=system_info повертає uploads_mb=' . $sysData['info']['uploads_mb'] . ' МБ, backups=' . $sysData['info']['backups_count']
);

echo "\n=== 4. Тест швидкої новини та вибіркових мініатюр (#13A, #13B) ===\n";

$bQ = '';
$bodyQ = buildMultipart([
    ['csrf', $authCsrf],
    ['mode', 'photos'],
    ['date', '2026-11-23'],
    ['folder_name', 'autotest_quick_thumbs'],
    ['status', 'published'],
], [
    ['images[]', 'p1.jpg', makeJpg(10, 140, 80)],
    ['images[]', 'p2.jpg', makeJpg(80, 100, 200)],
    ['images[]', 'p3.jpg', makeJpg(200, 120, 40)],
], $bQ);

$rQ = httpCall('POST', "$base/admin/api.php?action=create", $bodyQ, [
    'Content-Type' => "multipart/form-data; boundary=$bQ",
    'X-CSRF-Token' => $authCsrf,
], $authCookieJar);
$crQ = json_decode($rQ['body'], true);
ok($rQ['status'] === 201 && !empty($crQ['ok']), '#13A: Створено швидку новину з 3 фото (HTTP 201)');
$slugQ = $crQ['item']['slug'];
$createdSlugs[] = $slugQ;

$thumbsQ = glob($buildRoot . '/image/news/' . $slugQ . '/thumb_*.jpg');
ok(count($thumbsQ) === 1, '#13A: Для 3 фото створено рівно 1 thumb_* (тільки обкладинка)');
ok(
    !empty($crQ['item']['images'][0]['thumb']) &&
    empty($crQ['item']['images'][1]['thumb']) &&
    empty($crQ['item']['images'][2]['thumb']),
    '#13A: Поле thumb заповнене лише у першого фото'
);

// Міняємо обкладинку на 2-ге фото -> thumb має догенеруватись автоматично
$u0 = $crQ['item']['images'][0]['url'];
$u1 = $crQ['item']['images'][1]['url'];
$u2 = $crQ['item']['images'][2]['url'];
$bQ2 = '';
$bodyQ2 = buildMultipart([
    ['csrf', $authCsrf],
    ['id', $slugQ],
    ['mode', 'photos'],
    ['date', '2026-11-23'],
    ['status', 'published'],
    ['keep_images', json_encode([$u1, $u0, $u2])],
    ['image_order', json_encode(["existing:$u1", "existing:$u0", "existing:$u2"])],
], [], $bQ2);

$rQ2 = httpCall('POST', "$base/admin/api.php?action=update", $bodyQ2, [
    'Content-Type' => "multipart/form-data; boundary=$bQ2",
    'X-CSRF-Token' => $authCsrf,
], $authCookieJar);
$upQ = json_decode($rQ2['body'], true);
ok($rQ2['status'] === 200 && !empty($upQ['item']['cover']['thumb']), '#13B: Після зміни обкладинки thumb_* догенеровано автоматично');
ok(is_file($buildRoot . $upQ['item']['cover']['thumb']), '#13B: Новий файл thumb_* існує на диску');

$rDelQ = httpCall('POST', "$base/admin/api.php?action=delete", json_encode(['id' => $slugQ]), [
    'Content-Type' => 'application/json',
    'X-CSRF-Token' => $authCsrf,
], $authCookieJar);
clearstatcache();
ok($rDelQ['status'] === 200 && !is_dir($buildRoot . '/image/news/' . $slugQ), 'Швидку тестову новину та її папку видалено чисто');
$createdSlugs = array_values(array_diff($createdSlugs, [$slugQ]));

echo "\n=== 5. Тест блочної статті, XSS, JSON_HEX_TAG, сесій, бекапів та очистки (#2, #4, #6, #13C) ===\n";

$backupsBefore = vsp_count_backups();
$manifest = [
    ['type' => 'text', 'html' => '<p>Вступний абзац автотесту.</p><script>evil()</script>'],
    ['type' => 'image', 'ref' => 'file:u_0', 'caption' => 'Підпис </script><script>alert("xss")</script> & OK'],
    ['type' => 'image', 'ref' => 'file:u_1', 'caption' => 'Друге повноширинне фото'],
    ['type' => 'text', 'html' => '<h2>Другий розділ</h2><p>Продовження тексту після фото.</p>'],
    ['type' => 'gallery', 'caption' => 'Фотозвіт із події', 'refs' => ['file:u_2', 'file:u_3']],
];

$bA = '';
$bodyA = buildMultipart([
    ['csrf', $authCsrf],
    ['mode', 'article'],
    ['date', '2026-11-23'],
    ['folder_name', 'autotest_block_article'],
    ['title', 'Автотест блочної статті'],
    ['status', 'published'],
    ['blocks_manifest', json_encode($manifest, JSON_UNESCAPED_UNICODE)],
    ['cover_ref', ''],
    ['block_file_keys[]', 'u_0'],
    ['block_file_keys[]', 'u_1'],
    ['block_file_keys[]', 'u_2'],
    ['block_file_keys[]', 'u_3'],
], [
    ['block_files[]', 'img1.jpg', makeJpg(7, 159, 93)],
    ['block_files[]', 'img2.jpg', makeJpg(40, 120, 190)],
    ['block_files[]', 'gal1.jpg', makeJpg(180, 140, 50)],
    ['block_files[]', 'gal2.jpg', makeJpg(150, 70, 160)],
], $bA);

$rA = httpCall('POST', "$base/admin/api.php?action=create", $bodyA, [
    'Content-Type' => "multipart/form-data; boundary=$bA",
    'X-CSRF-Token' => $authCsrf,
], $authCookieJar);
$crA = json_decode($rA['body'], true);
ok($rA['status'] === 201 && !empty($crA['ok']), 'Створено блочну статтю з 5 блоками (HTTP 201)');
$slugA = $crA['item']['slug'];
$createdSlugs[] = $slugA;
$blocks = $crA['item']['blocks'];

ok(count($blocks) === 5 && $blocks[0]['type'] === 'text' && $blocks[1]['type'] === 'image' && $blocks[2]['type'] === 'image' && $blocks[3]['type'] === 'text' && $blocks[4]['type'] === 'gallery', 'Порядок 5 блоків збережено точно');
ok(strpos($blocks[0]['html'], '<script>') === false, 'XSS у текстовому блоці вирізано');
ok(strpos($crA['item']['excerpt'], 'Другий розділ Продовження') !== false, 'Автоопис розділяє H2 і P пробілом');

$thumbsA = glob($buildRoot . '/image/news/' . $slugA . '/thumb_*.jpg');
ok(count($thumbsA) === 3 && empty($blocks[2]['thumb']), '#13C: На 4 фото статті створено рівно 3 thumb_* (автообкладинка + 2 у галереї; друге одиночне фото без thumb)');

$backupsAfter = vsp_count_backups();
ok($backupsAfter >= 1 && $backupsAfter >= $backupsBefore, "#2: Ротація бекапів у data/backups/ працює (файлів: $backupsAfter)");

// Анонімний запит на news-item.php -> перевіряємо #4 (без сесії), #6 (JSON_HEX_TAG), порядок блоків і відсутність лінії
$anonJar = '';
$rPage = httpCall('GET', "$base/news-item.php?id=" . rawurlencode($slugA), null, [], $anonJar);
$pageHtml = $rPage['body'];
ok($rPage['status'] === 200, 'GET /news-item.php (анонімний) -> 200');

$gotSessionCookie = false;
foreach ($rPage['headers'] as $h) {
    if (stripos($h, 'Set-Cookie:') === 0 && stripos($h, 'VSP_NEWS_ADM') !== false) {
        $gotSessionCookie = true;
    }
}
ok(!$gotSessionCookie, '#4: Анонімному відвідувачу news-item.php НЕ створюється сесія VSP_NEWS_ADM');
ok(strpos($pageHtml, '</script><script>alert') === false, '#6: Сирий </script><script> не потрапив у HTML/JS');
ok(strpos($pageHtml, '\u003C/script\u003E') !== false, '#6: JSON_HEX_TAG безпечно екранував </script> у lightbox-даних');
ok(strpos($pageHtml, 'border-top: 1px solid #E2E2E2') === false, 'Розділювальної лінії над «Усі новини коледжу» немає');

$flowPos = strpos($pageHtml, 'class="vsp-article-flow"');
ok($flowPos !== false, 'Знайдено контейнер vsp-article-flow');
$flowHtml = substr($pageHtml, $flowPos);
$p1 = strpos($flowHtml, 'Вступний абзац автотесту');
$p2 = strpos($flowHtml, 'Друге повноширинне фото');
$p3 = strpos($flowHtml, 'Продовження тексту після фото');
$p4 = strpos($flowHtml, 'Фотозвіт із події');
ok($p1 !== false && $p2 > $p1 && $p3 > $p2 && $p4 > $p3, 'Блоки рендеряться у точному порядку на сторінці');

// Редагування: прибираємо 2-ге фото галереї -> файл і thumb мають зникнути з диска
$removedImgUrl = $blocks[4]['images'][1]['url'];
$removedThumbUrl = $blocks[4]['images'][1]['thumb'];
$removedImgPath = $buildRoot . $removedImgUrl;
$removedThumbPath = $buildRoot . $removedThumbUrl;
ok(is_file($removedImgPath) && is_file($removedThumbPath), 'Файли 2-го фото галереї існують до редагування');

$updatedManifest = [
    ['type' => 'text', 'html' => '<p>Оновлений абзац.</p>'],
    ['type' => 'image', 'ref' => 'existing:' . $blocks[1]['url'], 'caption' => 'Оновлений підпис'],
    ['type' => 'gallery', 'caption' => 'Оновлена галерея', 'refs' => ['existing:' . $blocks[4]['images'][0]['url']]],
];
$bA2 = '';
$bodyA2 = buildMultipart([
    ['csrf', $authCsrf],
    ['id', $slugA],
    ['mode', 'article'],
    ['date', '2026-11-23'],
    ['title', 'Автотест блочної статті (оновлено)'],
    ['status', 'published'],
    ['blocks_manifest', json_encode($updatedManifest, JSON_UNESCAPED_UNICODE)],
    ['cover_ref', ''],
], [], $bA2);

$rA2 = httpCall('POST', "$base/admin/api.php?action=update", $bodyA2, [
    'Content-Type' => "multipart/form-data; boundary=$bA2",
    'X-CSRF-Token' => $authCsrf,
], $authCookieJar);
ok($rA2['status'] === 200, 'Оновлення блочної статті -> 200');
clearstatcache(true, $removedImgPath);
clearstatcache(true, $removedThumbPath);
ok(!is_file($removedImgPath) && !is_file($removedThumbPath), 'Прибране фото та його thumb_* автоматично видалені з диска');

// Остаточне прибирання
$rDelA = httpCall('POST', "$base/admin/api.php?action=delete", json_encode(['id' => $slugA]), [
    'Content-Type' => 'application/json',
    'X-CSRF-Token' => $authCsrf,
], $authCookieJar);
clearstatcache();
ok($rDelA['status'] === 200 && !is_dir($buildRoot . '/image/news/' . $slugA), 'Тестову статтю та її папку видалено чисто');
$createdSlugs = array_values(array_diff($createdSlugs, [$slugA]));

echo "\n========================================\n";
echo "ALL $passed CHECKS PASSED!\n";
echo "========================================\n";
