<?php
/**
 * Повний наскрізний HTTP-тест системи керування документами сторінок.
 * Перевіряє: авторизацію, CSRF, path traversal, білий список розширень,
 * відхилення PHP-файлів під виглядом PDF, завантаження одного та кількох файлів,
 * додавання посилань, перейменування, заміну файлу з архівуванням, сортування,
 * приховування/відновлення HTML-документів, відновлення/очищення архіву,
 * створення/редагування/видалення власних підрозділів та публічний /api/documents.php.
 *
 * Запуск: php -c php-local.ini tests/test-docs.php
 * (за потреби передати VSP_TEST_USER та VSP_TEST_PASS у змінних оточення)
 */

$base = getenv('VSP_TEST_BASE') ?: 'http://127.0.0.1:8000';
$user = getenv('VSP_TEST_USER') ?: 'admin';
$pass = getenv('VSP_TEST_PASS') ?: 'admin123';

$passCount = 0;
$failCount = 0;

function t_ok($cond, $msg, $detail = '')
{
    global $passCount, $failCount;
    if ($cond) {
        $passCount++;
        echo "[OK] $msg\n";
    } else {
        $failCount++;
        echo "[FAIL] $msg" . ($detail !== '' ? " ($detail)" : "") . "\n";
    }
}

function t_http($method, $url, $body = null, $headers = [], &$cookieJar = null)
{
    $hdrs = $headers;
    if (is_array($cookieJar) && count($cookieJar) > 0) {
        $pairs = [];
        foreach ($cookieJar as $k => $v) {
            $pairs[] = "$k=$v";
        }
        $hdrs[] = 'Cookie: ' . implode('; ', $pairs);
    }

    $opts = [
        'http' => [
            'method' => $method,
            'ignore_errors' => true,
            'timeout' => 10,
            'header' => implode("\r\n", $hdrs),
        ],
    ];
    if ($body !== null) {
        $opts['http']['content'] = $body;
    }

    $ctx = stream_context_create($opts);
    $resBody = (string)@file_get_contents($url, false, $ctx);
    $status = 0;
    if (isset($http_response_header) && is_array($http_response_header)) {
        if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $status = (int)$m[1];
        }
        if (is_array($cookieJar)) {
            foreach ($http_response_header as $h) {
                if (stripos($h, 'Set-Cookie:') === 0) {
                    $cookieStr = trim(substr($h, 11));
                    $parts = explode(';', $cookieStr);
                    $kv = explode('=', $parts[0], 2);
                    if (count($kv) === 2) {
                        $cookieJar[trim($kv[0])] = trim($kv[1]);
                    }
                }
            }
        }
    }

    return [
        'status' => $status,
        'body' => $resBody,
        'json' => json_decode($resBody, true),
    ];
}

function t_build_multipart($fields, $files, $boundary)
{
    $body = '';
    foreach ($fields as $f) {
        $body .= "--$boundary\r\n";
        $body .= 'Content-Disposition: form-data; name="' . $f['name'] . "\"\r\n\r\n";
        $body .= $f['value'] . "\r\n";
    }
    foreach ($files as $fl) {
        $body .= "--$boundary\r\n";
        $body .= 'Content-Disposition: form-data; name="' . $fl['field'] . '"; filename="' . $fl['filename'] . "\"\r\n";
        $body .= 'Content-Type: ' . $fl['content_type'] . "\r\n\r\n";
        $body .= $fl['content'] . "\r\n";
    }
    $body .= "--$boundary--\r\n";
    return $body;
}

// Мінімальний валідний PDF і 1x1 PNG у пам'яті
$samplePdf1 = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 0/Kids[]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
$samplePdf2 = "%PDF-1.4\n% Second test PDF\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 0/Kids[]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
$samplePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$fakePhpAsPdf = "<?php echo 'hacked'; ?>\n%PDF-1.4\n";

echo "=== Наскрізні HTTP-тести системи документів ($base) ===\n";

$cookies = [];

// 1. Неавторизовані запити
$rUnauth = t_http('GET', "$base/admin/docs-api.php?action=pages", null, [], $cookies);
t_ok($rUnauth['status'] === 401, 'GET docs-api без входу -> 401', 'status=' . $rUnauth['status']);

$rUnauthPost = t_http('POST', "$base/admin/docs-api.php?action=add_link", '{}', ['Content-Type: application/json'], $cookies);
t_ok($rUnauthPost['status'] === 401, 'POST docs-api без входу -> 401', 'status=' . $rUnauthPost['status']);

// 2. Авторизація
$rMe = t_http('GET', "$base/admin/api.php?action=me", null, [], $cookies);
$csrf = (string)($rMe['json']['csrf'] ?? '');
t_ok($rMe['status'] === 200 && $csrf !== '', 'Отримано початковий CSRF-токен');

$rLogin = t_http(
    'POST',
    "$base/admin/api.php?action=login",
    json_encode(['username' => $user, 'password' => $pass, 'csrf' => $csrf]),
    ['Content-Type: application/json'],
    $cookies
);
t_ok($rLogin['status'] === 200 && !empty($rLogin['json']['ok']), 'Авторизація в адмінці -> 200', $rLogin['body']);
$csrf = (string)($rLogin['json']['csrf'] ?? $csrf);

// 3. Поганий CSRF має відхилятися (403)
$rBadCsrf = t_http(
    'POST',
    "$base/admin/docs-api.php?action=add_link",
    json_encode(['page' => 'hrafik_navchalnoho_protsesu.html', 'title' => 'X', 'url' => 'https://example.com', 'csrf' => 'invalid_token']),
    ['Content-Type: application/json'],
    $cookies
);
t_ok($rBadCsrf['status'] === 403, 'POST із недійсним CSRF -> 403', 'status=' . $rBadCsrf['status']);

// 4. Список сторінок
$rPages = t_http('GET', "$base/admin/docs-api.php?action=pages", null, [], $cookies);
t_ok($rPages['status'] === 200 && !empty($rPages['json']['ok']) && count($rPages['json']['pages'] ?? []) >= 80, 'GET action=pages повертає >= 80 сторінок', 'count=' . count($rPages['json']['pages'] ?? []));

// 5. Path traversal на GET page -> 404
$rTrav = t_http('GET', "$base/admin/docs-api.php?action=page&page=../admin/config.php", null, [], $cookies);
t_ok($rTrav['status'] === 404, 'Path traversal у page -> 404', 'status=' . $rTrav['status']);

// 6. Завантаження шкідливих файлів має блокуватися
$b1 = '----VspTestB1';
$badPhpBody = t_build_multipart(
    [
        ['name' => 'csrf', 'value' => $csrf],
        ['name' => 'page', 'value' => 'hrafik_navchalnoho_protsesu.html'],
        ['name' => 'section_id', 'value' => 'sec_0'],
    ],
    [
        ['field' => 'files[]', 'filename' => 'evil.pdf', 'content_type' => 'application/pdf', 'content' => $fakePhpAsPdf],
    ],
    $b1
);
$rEvilPdf = t_http('POST', "$base/admin/docs-api.php?action=upload", $badPhpBody, ["Content-Type: multipart/form-data; boundary=$b1"], $cookies);
t_ok($rEvilPdf['status'] === 400 && empty($rEvilPdf['json']['ok']), 'Завантаження PHP-коду під виглядом .pdf заблоковано (400)', $rEvilPdf['body']);

$b2 = '----VspTestB2';
$badExtBody = t_build_multipart(
    [
        ['name' => 'csrf', 'value' => $csrf],
        ['name' => 'page', 'value' => 'hrafik_navchalnoho_protsesu.html'],
        ['name' => 'section_id', 'value' => 'sec_0'],
    ],
    [
        ['field' => 'files[]', 'filename' => 'shell.php', 'content_type' => 'application/x-php', 'content' => '<?php phpinfo(); ?>'],
    ],
    $b2
);
$rEvilExt = t_http('POST', "$base/admin/docs-api.php?action=upload", $badExtBody, ["Content-Type: multipart/form-data; boundary=$b2"], $cookies);
t_ok($rEvilExt['status'] === 400 && empty($rEvilExt['json']['ok']), 'Завантаження .php заблоковано (400)', $rEvilExt['body']);

// 7. Блокування javascript: URL у add_link
$rJsUrl = t_http(
    'POST',
    "$base/admin/docs-api.php?action=add_link",
    json_encode([
        'csrf' => $csrf,
        'page' => 'hrafik_navchalnoho_protsesu.html',
        'section_id' => 'sec_0',
        'title' => 'XSS',
        'url' => 'javascript:alert(1)',
    ]),
    ['Content-Type: application/json'],
    $cookies
);
t_ok($rJsUrl['status'] === 400, 'Посилання javascript: заблоковано (400)', 'status=' . $rJsUrl['status']);

// 8. Пакетне завантаження (1 PDF + 1 PNG одразу!)
$b3 = '----VspTestB3';
$batchBody = t_build_multipart(
    [
        ['name' => 'csrf', 'value' => $csrf],
        ['name' => 'page', 'value' => 'hrafik_navchalnoho_protsesu.html'],
        ['name' => 'section_id', 'value' => 'sec_0'],
        ['name' => 'position', 'value' => 'top'],
        ['name' => 'icon', 'value' => 'file'],
        ['name' => 'titles[]', 'value' => 'Автотест PDF графік'],
        ['name' => 'titles[]', 'value' => 'Автотест PNG розклад'],
    ],
    [
        ['field' => 'files[]', 'filename' => 'Графік_тест_1.pdf', 'content_type' => 'application/pdf', 'content' => $samplePdf1],
        ['field' => 'files[]', 'filename' => 'rozklad-DP.png', 'content_type' => 'image/png', 'content' => $samplePng],
    ],
    $b3
);
$rBatch = t_http('POST', "$base/admin/docs-api.php?action=upload", $batchBody, ["Content-Type: multipart/form-data; boundary=$b3"], $cookies);
t_ok($rBatch['status'] === 200 && ($rBatch['json']['uploaded_count'] ?? 0) === 2, 'Пакетне завантаження PDF + PNG -> 200 (2 файли)', $rBatch['body']);

$sec0Items = $rBatch['json']['data']['sections'][0]['items'] ?? [];
$uploadedItem1 = $sec0Items[0] ?? null;
$uploadedItem2 = $sec0Items[1] ?? null;
t_ok($uploadedItem1 && $uploadedItem1['title'] === 'Автотест PDF графік' && strpos($uploadedItem1['href'], '/documents/uploads/') === 0, 'Перший завантажений PDF на вершині списку з URL у /documents/uploads/');

// Перевірка, що завантажений файл реально віддається по HTTP 200
$rFileFetch = t_http('GET', $base . $uploadedItem1['href']);
t_ok($rFileFetch['status'] === 200 && strpos($rFileFetch['body'], '%PDF-1.4') === 0, 'Завантажений PDF реально відкривається по HTTP 200');

// 9. Заміна завантаженого файлу -> старий має піти в архів!
$b4 = '----VspTestB4';
$repBody = t_build_multipart(
    [
        ['name' => 'csrf', 'value' => $csrf],
        ['name' => 'page', 'value' => 'hrafik_navchalnoho_protsesu.html'],
        ['name' => 'section_id', 'value' => 'sec_0'],
        ['name' => 'item_key', 'value' => $uploadedItem1['key']],
        ['name' => 'title', 'value' => 'Автотест PDF графік (оновлений)'],
    ],
    [
        ['field' => 'file', 'filename' => 'updated.pdf', 'content_type' => 'application/pdf', 'content' => $samplePdf2],
    ],
    $b4
);
$rRep = t_http('POST', "$base/admin/docs-api.php?action=replace_file", $repBody, ["Content-Type: multipart/form-data; boundary=$b4"], $cookies);
$archList = $rRep['json']['data']['archive'] ?? [];
t_ok($rRep['status'] === 200 && count($archList) === 1 && $archList[0]['reason'] === 'replaced', 'Заміна файлу -> 200 і старий файл збережено в архіві', $rRep['body']);

// 10. Перейменування та сортування
$rEdit = t_http(
    'POST',
    "$base/admin/docs-api.php?action=update_item",
    json_encode([
        'csrf' => $csrf,
        'page' => 'hrafik_navchalnoho_protsesu.html',
        'section_id' => 'sec_0',
        'item_key' => $uploadedItem2['key'],
        'title' => 'Автотест PNG (перейменовано)',
        'icon' => 'web',
    ]),
    ['Content-Type: application/json'],
    $cookies
);
t_ok($rEdit['status'] === 200 && !empty($rEdit['json']['ok']), 'Редагування назви та іконки -> 200');

$curKeys = array_map(function ($it) { return $it['key']; }, $rEdit['json']['data']['sections'][0]['items'] ?? []);
$swapped = $curKeys;
$tmp = $swapped[0]; $swapped[0] = $swapped[1]; $swapped[1] = $tmp;
$rReorder = t_http(
    'POST',
    "$base/admin/docs-api.php?action=reorder",
    json_encode([
        'csrf' => $csrf,
        'page' => 'hrafik_navchalnoho_protsesu.html',
        'section_id' => 'sec_0',
        'order' => $swapped,
    ]),
    ['Content-Type: application/json'],
    $cookies
);
$afterKeys = array_map(function ($it) { return $it['key']; }, $rReorder['json']['data']['sections'][0]['items'] ?? []);
t_ok($rReorder['status'] === 200 && $afterKeys[0] === $swapped[0] && $afterKeys[1] === $swapped[1], 'Сортування (reorder) зберігає новий порядок');

// 11. Приховати старий HTML-документ і відновити його
$rHideHtml = t_http(
    'POST',
    "$base/admin/docs-api.php?action=hide_item",
    json_encode([
        'csrf' => $csrf,
        'page' => 'hrafik_navchalnoho_protsesu.html',
        'section_id' => 'sec_0',
        'item_key' => 'h:0',
    ]),
    ['Content-Type: application/json'],
    $cookies
);
t_ok($rHideHtml['status'] === 200 && count($rHideHtml['json']['data']['hidden_html'] ?? []) === 1, 'Приховування HTML-документа -> потрапляє в hidden_html');

$rRestHtml = t_http(
    'POST',
    "$base/admin/docs-api.php?action=restore_html_item",
    json_encode([
        'csrf' => $csrf,
        'page' => 'hrafik_navchalnoho_protsesu.html',
        'section_id' => 'sec_0',
        'item_key' => 'h:0',
    ]),
    ['Content-Type: application/json'],
    $cookies
);
t_ok($rRestHtml['status'] === 200 && count($rRestHtml['json']['data']['hidden_html'] ?? []) === 0, 'Відновлення HTML-документа -> повертається на сторінку');

// 12. Створення, редагування та додавання посилання у власний підрозділ на сторінці БЕЗ документів (vakansii.html)
$rCreateSec = t_http(
    'POST',
    "$base/admin/docs-api.php?action=create_section",
    json_encode([
        'csrf' => $csrf,
        'page' => 'vakansii.html',
        'title' => 'Актуальні вакансії 2026',
        'position' => 'top',
    ]),
    ['Content-Type: application/json'],
    $cookies
);
$csecId = (string)($rCreateSec['json']['section_id'] ?? '');
t_ok($rCreateSec['status'] === 200 && strpos($csecId, 'csec_') === 0, 'Створення власного підрозділу на сторінці без документів (vakansii.html)');

$rAddLink = t_http(
    'POST',
    "$base/admin/docs-api.php?action=add_link",
    json_encode([
        'csrf' => $csrf,
        'page' => 'vakansii.html',
        'section_id' => $csecId,
        'title' => 'Перелік вакансій (Google Диск)',
        'url' => 'https://drive.google.com/drive/folders/demo',
        'icon' => 'web',
    ]),
    ['Content-Type: application/json'],
    $cookies
);
t_ok($rAddLink['status'] === 200 && count($rAddLink['json']['data']['sections'][0]['items'] ?? []) === 1, 'Додавання Google Drive посилання у власний підрозділ');

// Перевіряємо публічний API для vakansii.html
$rPubVak = t_http('GET', "$base/api/documents.php?page=vakansii.html");
t_ok($rPubVak['status'] === 200 && !empty($rPubVak['json']['modified']) && count($rPubVak['json']['custom_sections'] ?? []) === 1, 'Публічний /api/documents.php?page=vakansii.html віддає власний підрозділ');

// 12b. Перевірка 2-рівневої ієрархії на Атестації викладачів (2 групи: Нормативно-правова база + Документація)
$rAtest = t_http('GET', "$base/admin/docs-api.php?action=page&page=atestatsiia_vykladachiv_pidvyshchennia_kvalifikatsii.html", null, [], $cookies);
$atestGroups = $rAtest['json']['data']['groups'] ?? [];
t_ok(
    count($atestGroups) === 2
    && strpos((string)($atestGroups[0]['title'] ?? ''), 'Нормативно-правова база') !== false
    && count($atestGroups[0]['children'] ?? []) === 3
    && ($atestGroups[1]['title'] ?? '') === 'Документація'
    && count($atestGroups[1]['children'] ?? []) === 5,
    '2-рівнева ієрархія на Атестації викладачів (grp_0=Нормативно-правова база [3], grp_1=Документація [5])'
);

$rPedCreate = t_http(
    'POST',
    "$base/admin/docs-api.php?action=create_section",
    json_encode([
        'csrf' => $csrf,
        'page' => 'pedahohichna_rada_koledzhu.html',
        'title' => 'Витяги з протоколів за 2027 рік',
        'heading_style' => 'sub',
        'parent_group_id' => 'grp_0',
    ]),
    ['Content-Type: application/json'],
    $cookies
);
$pedCsec = (string)($rPedCreate['json']['section_id'] ?? '');
$pedGrp0Children = $rPedCreate['json']['data']['groups'][0]['children'] ?? [];
t_ok(
    $rPedCreate['status'] === 200
    && ($pedGrp0Children[0]['id'] ?? '') === 'sec_0'
    && ($pedGrp0Children[1]['id'] ?? '') === $pedCsec
    && ($pedGrp0Children[1]['heading_style'] ?? '') === 'sub',
    'Створення підрозділу (+ Підрозділ) всередині grp_0 вставляє його одразу після прямих файлів із heading_style=sub'
);

$pedIds = array_map(function ($s) { return $s['id']; }, $pedGrp0Children);
$pedReordered = $pedIds;
if (count($pedReordered) >= 3) {
    $tSwap = $pedReordered[1];
    $pedReordered[1] = $pedReordered[2];
    $pedReordered[2] = $tSwap;
}
$rSecMove = t_http(
    'POST',
    "$base/admin/docs-api.php?action=reorder_sections",
    json_encode([
        'csrf' => $csrf,
        'page' => 'pedahohichna_rada_koledzhu.html',
        'order' => $pedReordered,
    ]),
    ['Content-Type: application/json'],
    $cookies
);
$pedAfterIds = array_map(function ($s) { return $s['id']; }, $rSecMove['json']['data']['groups'][0]['children'] ?? []);
t_ok($rSecMove['status'] === 200 && ($pedAfterIds[2] ?? '') === $pedCsec, 'Переміщення підрозділу всередині батьківського Розділу (reorder_sections)');

// Тест переміщення великих розділів на Атестації викладачів (reorder_groups)
$rGrpMove = t_http(
    'POST',
    "$base/admin/docs-api.php?action=reorder_groups",
    json_encode([
        'csrf' => $csrf,
        'page' => 'atestatsiia_vykladachiv_pidvyshchennia_kvalifikatsii.html',
        'order' => ['grp_1', 'grp_0'],
    ]),
    ['Content-Type: application/json'],
    $cookies
);
$atestAfterGroups = $rGrpMove['json']['data']['groups'] ?? [];
t_ok($rGrpMove['status'] === 200 && ($atestAfterGroups[0]['id'] ?? '') === 'grp_1' && ($atestAfterGroups[1]['id'] ?? '') === 'grp_0', 'Переміщення великих Розділів між собою (reorder_groups)');

$rPubPed = t_http('GET', "$base/api/documents.php?page=pedahohichna_rada_koledzhu.html");
t_ok($rPubPed['status'] === 200 && ($rPubPed['json']['section_order'][2] ?? '') === $pedCsec && ($rPubPed['json']['custom_sections'][0]['parent_group_id'] ?? '') === 'grp_0', 'Публічний API віддає section_order та parent_group_id');

// 12c. Тест перейменування заголовка сторінки, перейменування/приховування/відновлення HTML-розділу і підрозділу та переміщення документа (move_item)
$rPageTitle = t_http('POST', "$base/admin/docs-api.php?action=update_page_title", json_encode([
    'csrf' => $csrf,
    'page' => 'hrafik_osvitnogo_protsesu.html',
    'title' => 'Тестовий заголовок H1',
]), ['Content-Type: application/json'], $cookies);
t_ok($rPageTitle['status'] === 200 && ($rPageTitle['json']['data']['title'] ?? '') === 'Тестовий заголовок H1' && !empty($rPageTitle['json']['data']['title_modified']), 'Зміна головного заголовка сторінки (update_page_title)');

$rPubTitle = t_http('GET', "$base/api/documents.php?page=hrafik_osvitnogo_protsesu.html");
t_ok($rPubTitle['status'] === 200 && ($rPubTitle['json']['page_title'] ?? '') === 'Тестовий заголовок H1', 'Публічний API віддає новий page_title');

t_http('POST', "$base/admin/docs-api.php?action=update_page_title", json_encode([
    'csrf' => $csrf,
    'page' => 'hrafik_osvitnogo_protsesu.html',
    'title' => '',
]), ['Content-Type: application/json'], $cookies);

$rRenGrp = t_http('POST', "$base/admin/docs-api.php?action=update_html_group", json_encode([
    'csrf' => $csrf,
    'page' => 'atestatsiia_vykladachiv_pidvyshchennia_kvalifikatsii.html',
    'group_id' => 'grp_1',
    'title' => 'Оновлена документація',
]), ['Content-Type: application/json'], $cookies);
$atestAfterRen = $rRenGrp['json']['data']['groups'] ?? [];
$grp1Found = null;
foreach ($atestAfterRen as $g) { if (($g['id'] ?? '') === 'grp_1') $grp1Found = $g; }
t_ok($rRenGrp['status'] === 200 && ($grp1Found['title'] ?? '') === 'Оновлена документація', 'Перейменування існуючого HTML-розділу (update_html_group)');

$rHideSub = t_http('POST', "$base/admin/docs-api.php?action=update_html_section", json_encode([
    'csrf' => $csrf,
    'page' => 'atestatsiia_vykladachiv_pidvyshchennia_kvalifikatsii.html',
    'section_id' => 'sec_2',
    'hidden' => true,
]), ['Content-Type: application/json'], $cookies);
t_ok($rHideSub['status'] === 200 && count($rHideSub['json']['data']['hidden_sections'] ?? []) === 1, 'Приховування цілого HTML-підрозділу (update_html_section hidden=true)');

$rRestSub = t_http('POST', "$base/admin/docs-api.php?action=update_html_section", json_encode([
    'csrf' => $csrf,
    'page' => 'atestatsiia_vykladachiv_pidvyshchennia_kvalifikatsii.html',
    'section_id' => 'sec_2',
    'hidden' => false,
]), ['Content-Type: application/json'], $cookies);
t_ok($rRestSub['status'] === 200 && count($rRestSub['json']['data']['hidden_sections'] ?? []) === 0, 'Відновлення прихованого HTML-підрозділу');

// Тест переміщення документа між підрозділами (move_item)
$rMove = t_http('POST', "$base/admin/docs-api.php?action=move_item", json_encode([
    'csrf' => $csrf,
    'page' => 'pedahohichna_rada_koledzhu.html',
    'from_section_id' => 'sec_0',
    'item_key' => 'h:0',
    'to_section_id' => $pedCsec,
]), ['Content-Type: application/json'], $cookies);
$pedMovedSub = null;
foreach (($rMove['json']['data']['sections'] ?? []) as $s) {
    if (($s['id'] ?? '') === $pedCsec) $pedMovedSub = $s;
}
t_ok($rMove['status'] === 200 && count($pedMovedSub['items'] ?? []) === 1, 'Перенесення документа в інший підрозділ (move_item)');

// Прибираємо тестовий підрозділ із pedahohichna_rada_koledzhu.html
t_http('POST', "$base/admin/docs-api.php?action=delete_section", json_encode([
    'csrf' => $csrf,
    'page' => 'pedahohichna_rada_koledzhu.html',
    'section_id' => $pedCsec,
]), ['Content-Type: application/json'], $cookies);

// 13. Відновлення архівного файлу + видалення і повне очищення тестових записів
$archIdToRestore = (string)($archList[0]['id'] ?? '');
$rRestArch = t_http(
    'POST',
    "$base/admin/docs-api.php?action=restore_archive",
    json_encode([
        'csrf' => $csrf,
        'page' => 'hrafik_navchalnoho_protsesu.html',
        'archive_id' => $archIdToRestore,
    ]),
    ['Content-Type: application/json'],
    $cookies
);
t_ok($rRestArch['status'] === 200 && count($rRestArch['json']['data']['archive'] ?? []) === 0, 'Відновлення заміненого файлу з архіву -> 200');

// Видаляємо створений підрозділ на vakansii.html + очищаємо архів на обох сторінках
$rDelSec = t_http(
    'POST',
    "$base/admin/docs-api.php?action=delete_section",
    json_encode([
        'csrf' => $csrf,
        'page' => 'vakansii.html',
        'section_id' => $csecId,
    ]),
    ['Content-Type: application/json'],
    $cookies
);
t_ok($rDelSec['status'] === 200 && count($rDelSec['json']['data']['sections'] ?? []) === 0, 'Видалення власного підрозділу -> 200');

// Очищення всіх доданих тестових файлів через API (hide_item + purge_archive)
foreach (($rRestArch['json']['data']['sections'][0]['items'] ?? []) as $it) {
    if (($it['source'] ?? '') === 'admin') {
        t_http('POST', "$base/admin/docs-api.php?action=hide_item", json_encode([
            'csrf' => $csrf,
            'page' => 'hrafik_navchalnoho_protsesu.html',
            'section_id' => 'sec_0',
            'item_key' => $it['key'],
        ]), ['Content-Type: application/json'], $cookies);
    }
}
foreach (['hrafik_navchalnoho_protsesu.html', 'vakansii.html'] as $tp) {
    $rp = t_http('GET', "$base/admin/docs-api.php?action=page&page=" . urlencode($tp), null, [], $cookies);
    foreach (($rp['json']['data']['archive'] ?? []) as $a) {
        t_http('POST', "$base/admin/docs-api.php?action=purge_archive", json_encode([
            'csrf' => $csrf,
            'page' => $tp,
            'archive_id' => $a['id'],
        ]), ['Content-Type: application/json'], $cookies);
    }
}
$rAfterPurge = t_http('GET', "$base/admin/docs-api.php?action=page&page=hrafik_navchalnoho_protsesu.html", null, [], $cookies);
t_ok(count($rAfterPurge['json']['data']['archive'] ?? []) === 0, 'Очищення архіву (purge_archive) видаляє всі тестові файли');

echo "\nПІДСУМОК test-docs.php: $passCount пройдено, $failCount помилок\n";
exit($failCount > 0 ? 1 : 0);
