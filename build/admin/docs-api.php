<?php
/**
 * JSON API адмінки для керування документами на будь-якій сторінці сайту.
 * Захищено авторизацією та CSRF-токеном. Сумісно з PHP 7.4+ та PHP 8.x.
 */

define('VSP_ADMIN_INIT', true);
define('VSP_ADMIN_DIR', __DIR__);
require_once dirname(__DIR__) . '/includes/docs-helpers.php';

vsp_docs_ensure_directories();
vsp_start_session();

$action = isset($_GET['action']) ? trim((string)$_GET['action']) : '';
$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string)$_SERVER['REQUEST_METHOD']) : 'GET';

$postLimitErr = vsp_check_post_size_exceeded();
if ($postLimitErr !== null) {
    vsp_json_response(['ok' => false, 'error' => $postLimitErr], 413);
}

if (!vsp_is_authenticated()) {
    vsp_json_response(['ok' => false, 'error' => 'Потрібна авторизація.'], 401);
}

if ($method === 'POST') {
    $csrf = isset($_POST['csrf']) ? (string)$_POST['csrf'] : (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($csrf === '') {
        $rawBody = (string)file_get_contents('php://input');
        $jsonBody = json_decode($rawBody, true);
        if (is_array($jsonBody) && isset($jsonBody['csrf'])) {
            $csrf = (string)$jsonBody['csrf'];
        }
    }
    if (!vsp_verify_csrf($csrf)) {
        vsp_json_response(['ok' => false, 'error' => 'Сесія застаріла. Оновіть сторінку та спробуйте ще раз.'], 403);
    }
}

/**
 * Допоміжна функція читання JSON або POST-параметрів.
 */
function vsp_docs_read_input()
{
    $ct = isset($_SERVER['CONTENT_TYPE']) ? strtolower((string)$_SERVER['CONTENT_TYPE']) : '';
    if (strpos($ct, 'application/json') !== false) {
        $decoded = json_decode((string)file_get_contents('php://input'), true);
        return is_array($decoded) ? $decoded : [];
    }
    return $_POST;
}

// 1. Список усіх сторінок + нещодавно редаговані + ліміти
if ($action === 'pages' && $method === 'GET') {
    $store = vsp_docs_read_store();
    $pages = vsp_docs_list_site_pages($store);
    $cfg = vsp_load_config();
    $maxDocMb = max(15, (int)($cfg['max_doc_upload_mb'] ?? 50));

    $serverUploadBytes = vsp_ini_bytes((string)ini_get('upload_max_filesize'));
    $serverPostBytes = vsp_ini_bytes((string)ini_get('post_max_size'));
    $effectiveMb = $maxDocMb;
    if ($serverUploadBytes > 0) {
        $effectiveMb = min($effectiveMb, (int)floor($serverUploadBytes / (1024 * 1024)));
    }
    if ($serverPostBytes > 0) {
        $effectiveMb = min($effectiveMb, (int)floor($serverPostBytes / (1024 * 1024)));
    }
    if ($effectiveMb < 1) {
        $effectiveMb = 1;
    }

    $recentValid = [];
    $existingSet = [];
    foreach ($pages as $p) {
        $existingSet[$p['page']] = true;
    }
    foreach ($store['recent_pages'] as $rp) {
        if (isset($existingSet[$rp])) {
            $recentValid[] = $rp;
        }
    }

    vsp_json_response([
        'ok' => true,
        'pages' => $pages,
        'recent_pages' => $recentValid,
        'limits' => [
            'max_doc_mb' => $effectiveMb,
            'post_max_size' => (string)ini_get('post_max_size'),
            'upload_max_filesize' => (string)ini_get('upload_max_filesize'),
            'allowed_ext' => vsp_docs_allowed_extensions(),
        ],
    ]);
}

// 2. Повний стан обраної сторінки
if ($action === 'page' && $method === 'GET') {
    $page = vsp_docs_validate_page($_GET['page'] ?? '');
    if ($page === null) {
        vsp_json_response(['ok' => false, 'error' => 'Сторінку не знайдено.'], 404);
    }
    $store = vsp_docs_read_store();
    $merged = vsp_docs_get_merged_page($page, $store);
    if ($merged === null) {
        vsp_json_response(['ok' => false, 'error' => 'Не вдалося прочитати структуру сторінки.'], 500);
    }
    vsp_json_response(['ok' => true, 'data' => $merged]);
}

// 3. Завантаження 1 або кількох файлів (пакетне завантаження)
if ($action === 'upload' && $method === 'POST') {
    $page = vsp_docs_validate_page($_POST['page'] ?? '');
    if ($page === null) {
        vsp_json_response(['ok' => false, 'error' => 'Сторінку не знайдено.'], 400);
    }

    $sectionId = trim((string)($_POST['section_id'] ?? ''));
    $position = (string)($_POST['position'] ?? 'top') === 'bottom' ? 'bottom' : 'top';
    $icon = (string)($_POST['icon'] ?? 'file') === 'web' ? 'web' : 'file';
    $titles = isset($_POST['titles']) && is_array($_POST['titles']) ? $_POST['titles'] : [];

    $files = [];
    if (isset($_FILES['files'])) {
        $files = vsp_normalize_files_array('files');
    } elseif (isset($_FILES['file'])) {
        $files = vsp_normalize_files_array('file');
    }

    if (count($files) === 0) {
        vsp_json_response(['ok' => false, 'error' => 'Не вибрано жодного файлу для завантаження.'], 400);
    }
    if (count($files) > 30) {
        vsp_json_response(['ok' => false, 'error' => 'За один раз можна завантажити не більше 30 файлів.'], 400);
    }

    try {
        $savedFiles = [];
        foreach ($files as $idx => $fInfo) {
            $saved = vsp_docs_save_uploaded_file($fInfo, $page);
            $customTitle = isset($titles[$idx]) ? trim((string)$titles[$idx]) : '';
            $saved['title'] = $customTitle !== '' ? $customTitle : $saved['suggested_title'];
            $savedFiles[] = $saved;
        }

        $result = vsp_docs_with_lock(function () use ($page, $sectionId, $position, $icon, $savedFiles) {
            $store = vsp_docs_read_store();
            vsp_docs_ensure_page_entry($store, $page);

            $newItems = [];
            foreach ($savedFiles as $sf) {
                $newItems[] = [
                    'id' => 'doc_' . time() . '_' . bin2hex(random_bytes(3)),
                    'title' => $sf['title'],
                    'href' => $sf['url'],
                    'kind' => 'file',
                    'icon' => $icon,
                    'original_name' => $sf['original_name'],
                    'size' => $sf['size'],
                    'created_at' => date('c'),
                    'version' => $sf['version'],
                ];
            }

            if ($sectionId === '' || $sectionId === '__auto__') {
                // Якщо на сторінці ще немає жодної секції — створюємо стандартну «Документація»
                $scan = vsp_docs_scan_page_html($page);
                if ($scan !== null && count($scan['sections']) > 0) {
                    $sectionId = $scan['sections'][0]['id'];
                } elseif (!empty($store['pages'][$page]['custom_sections'])) {
                    $sectionId = $store['pages'][$page]['custom_sections'][0]['id'];
                } else {
                    $newSecId = 'csec_' . time() . '_' . bin2hex(random_bytes(2));
                    $store['pages'][$page]['custom_sections'][] = [
                        'id' => $newSecId,
                        'title' => 'Документація',
                        'position' => 'top',
                        'heading_style' => 'main',
                        'items' => [],
                    ];
                    $sectionId = $newSecId;
                }
            }

            if (strpos($sectionId, 'csec_') === 0) {
                $found = false;
                foreach ($store['pages'][$page]['custom_sections'] as &$cs) {
                    if (($cs['id'] ?? '') === $sectionId) {
                        if (!isset($cs['items']) || !is_array($cs['items'])) {
                            $cs['items'] = [];
                        }
                        if ($position === 'top') {
                            $cs['items'] = array_merge($newItems, $cs['items']);
                        } else {
                            $cs['items'] = array_merge($cs['items'], $newItems);
                        }
                        $found = true;
                        break;
                    }
                }
                unset($cs);
                if (!$found) {
                    throw new RuntimeException('Обраний підрозділ не знайдено.');
                }
            } else {
                vsp_docs_ensure_html_section($store, $page, $sectionId);
                $curOrder = vsp_docs_current_order_for_section($page, $sectionId, $store);
                $sec = &$store['pages'][$page]['sections'][$sectionId];
                $newKeys = [];
                foreach ($newItems as $it) {
                    $sec['added'][] = $it;
                    $newKeys[] = 'd:' . $it['id'];
                }
                if ($position === 'top') {
                    $sec['order'] = array_merge($newKeys, $curOrder);
                } else {
                    $sec['order'] = array_merge($curOrder, $newKeys);
                }
                unset($sec);
            }

            $store['pages'][$page]['updated_at'] = date('c');
            vsp_docs_touch_recent($store, $page);
            vsp_docs_write_store($store);
            return vsp_docs_get_merged_page($page, $store);
        });

        vsp_json_response([
            'ok' => true,
            'uploaded_count' => count($savedFiles),
            'data' => $result,
        ]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

// 4. Додавання посилання (Google Диск / зовнішній URL)
if ($action === 'add_link' && $method === 'POST') {
    $input = vsp_docs_read_input();
    $page = vsp_docs_validate_page($input['page'] ?? '');
    if ($page === null) {
        vsp_json_response(['ok' => false, 'error' => 'Сторінку не знайдено.'], 400);
    }

    $title = trim((string)($input['title'] ?? ''));
    $url = vsp_docs_validate_url($input['url'] ?? '');
    $sectionId = trim((string)($input['section_id'] ?? ''));
    $position = (string)($input['position'] ?? 'top') === 'bottom' ? 'bottom' : 'top';
    $icon = (string)($input['icon'] ?? 'web') === 'file' ? 'file' : 'web';

    if ($title === '') {
        vsp_json_response(['ok' => false, 'error' => 'Вкажіть назву документа або посилання.'], 400);
    }
    if ($url === null) {
        vsp_json_response(['ok' => false, 'error' => 'Вкажіть коректне посилання (https://... або /...).'], 400);
    }

    try {
        $result = vsp_docs_with_lock(function () use ($page, $sectionId, $position, $icon, $title, $url) {
            $store = vsp_docs_read_store();
            vsp_docs_ensure_page_entry($store, $page);

            $newItem = [
                'id' => 'doc_' . time() . '_' . bin2hex(random_bytes(3)),
                'title' => $title,
                'href' => $url,
                'kind' => 'link',
                'icon' => $icon,
                'original_name' => '',
                'size' => 0,
                'created_at' => date('c'),
                'version' => time(),
            ];

            if ($sectionId === '' || $sectionId === '__auto__') {
                $scan = vsp_docs_scan_page_html($page);
                if ($scan !== null && count($scan['sections']) > 0) {
                    $sectionId = $scan['sections'][0]['id'];
                } elseif (!empty($store['pages'][$page]['custom_sections'])) {
                    $sectionId = $store['pages'][$page]['custom_sections'][0]['id'];
                } else {
                    $newSecId = 'csec_' . time() . '_' . bin2hex(random_bytes(2));
                    $store['pages'][$page]['custom_sections'][] = [
                        'id' => $newSecId,
                        'title' => 'Документація',
                        'position' => 'top',
                        'heading_style' => 'main',
                        'items' => [],
                    ];
                    $sectionId = $newSecId;
                }
            }

            if (strpos($sectionId, 'csec_') === 0) {
                $found = false;
                foreach ($store['pages'][$page]['custom_sections'] as &$cs) {
                    if (($cs['id'] ?? '') === $sectionId) {
                        if (!isset($cs['items']) || !is_array($cs['items'])) {
                            $cs['items'] = [];
                        }
                        if ($position === 'top') {
                            array_unshift($cs['items'], $newItem);
                        } else {
                            $cs['items'][] = $newItem;
                        }
                        $found = true;
                        break;
                    }
                }
                unset($cs);
                if (!$found) {
                    throw new RuntimeException('Обраний підрозділ не знайдено.');
                }
            } else {
                vsp_docs_ensure_html_section($store, $page, $sectionId);
                $curOrder = vsp_docs_current_order_for_section($page, $sectionId, $store);
                $sec = &$store['pages'][$page]['sections'][$sectionId];
                $sec['added'][] = $newItem;
                $newKey = 'd:' . $newItem['id'];
                $sec['order'] = $position === 'top'
                    ? array_merge([$newKey], $curOrder)
                    : array_merge($curOrder, [$newKey]);
                unset($sec);
            }

            $store['pages'][$page]['updated_at'] = date('c');
            vsp_docs_touch_recent($store, $page);
            vsp_docs_write_store($store);
            return vsp_docs_get_merged_page($page, $store);
        });

        vsp_json_response(['ok' => true, 'data' => $result]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

// 5. Редагування назви / посилання / іконки документа
if ($action === 'update_item' && $method === 'POST') {
    $input = vsp_docs_read_input();
    $page = vsp_docs_validate_page($input['page'] ?? '');
    $sectionId = trim((string)($input['section_id'] ?? ''));
    $itemKey = trim((string)($input['item_key'] ?? ''));
    $title = trim((string)($input['title'] ?? ''));
    $icon = (string)($input['icon'] ?? 'file') === 'web' ? 'web' : 'file';
    $newUrlRaw = isset($input['url']) ? trim((string)$input['url']) : '';

    if ($page === null || $sectionId === '' || $itemKey === '') {
        vsp_json_response(['ok' => false, 'error' => 'Некоректні параметри запиту.'], 400);
    }
    if ($title === '') {
        vsp_json_response(['ok' => false, 'error' => 'Назва документа не може бути порожньою.'], 400);
    }

    $validatedUrl = null;
    if ($newUrlRaw !== '') {
        $validatedUrl = vsp_docs_validate_url($newUrlRaw);
        if ($validatedUrl === null) {
            vsp_json_response(['ok' => false, 'error' => 'Некоректний формат посилання.'], 400);
        }
    }

    try {
        $result = vsp_docs_with_lock(function () use ($page, $sectionId, $itemKey, $title, $icon, $validatedUrl) {
            $store = vsp_docs_read_store();
            vsp_docs_ensure_page_entry($store, $page);

            if (strpos($sectionId, 'csec_') === 0) {
                $docId = strpos($itemKey, 'd:') === 0 ? substr($itemKey, 2) : $itemKey;
                $updated = false;
                foreach ($store['pages'][$page]['custom_sections'] as &$cs) {
                    if (($cs['id'] ?? '') !== $sectionId) {
                        continue;
                    }
                    foreach ($cs['items'] as &$it) {
                        if (($it['id'] ?? '') === $docId) {
                            $it['title'] = $title;
                            $it['icon'] = $icon;
                            if ($validatedUrl !== null && $validatedUrl !== (string)($it['href'] ?? '')) {
                                // Якщо завантажений файл замінюється на зовнішнє посилання — архівуємо старий файл
                                if (vsp_docs_resolve_upload_path($it['href'] ?? '') !== null) {
                                    vsp_docs_archive_entry($store, [
                                        'page' => $page,
                                        'section_id' => $sectionId,
                                        'section_title' => (string)($cs['title'] ?? ''),
                                        'title' => (string)($it['title'] ?? ''),
                                        'kind' => (string)($it['kind'] ?? 'file'),
                                        'icon' => (string)($it['icon'] ?? 'file'),
                                        'original_url' => (string)($it['href'] ?? ''),
                                        'original_name' => (string)($it['original_name'] ?? ''),
                                        'size' => (int)($it['size'] ?? 0),
                                        'reason' => 'replaced',
                                    ]);
                                }
                                $it['href'] = $validatedUrl;
                                $it['kind'] = 'link';
                                $it['original_name'] = '';
                                $it['size'] = 0;
                            }
                            $updated = true;
                            break;
                        }
                    }
                    unset($it);
                }
                unset($cs);
                if (!$updated) {
                    throw new RuntimeException('Документ не знайдено.');
                }
            } elseif (strpos($itemKey, 'd:') === 0) {
                $docId = substr($itemKey, 2);
                vsp_docs_ensure_html_section($store, $page, $sectionId);
                $updated = false;
                foreach ($store['pages'][$page]['sections'][$sectionId]['added'] as &$it) {
                    if (($it['id'] ?? '') === $docId) {
                        $it['title'] = $title;
                        $it['icon'] = $icon;
                        if ($validatedUrl !== null && $validatedUrl !== (string)($it['href'] ?? '')) {
                            if (vsp_docs_resolve_upload_path($it['href'] ?? '') !== null) {
                                vsp_docs_archive_entry($store, [
                                    'page' => $page,
                                    'section_id' => $sectionId,
                                    'section_title' => '',
                                    'title' => (string)($it['title'] ?? ''),
                                    'kind' => (string)($it['kind'] ?? 'file'),
                                    'icon' => (string)($it['icon'] ?? 'file'),
                                    'original_url' => (string)($it['href'] ?? ''),
                                    'original_name' => (string)($it['original_name'] ?? ''),
                                    'size' => (int)($it['size'] ?? 0),
                                    'reason' => 'replaced',
                                ]);
                            }
                            $it['href'] = $validatedUrl;
                            $it['kind'] = 'link';
                            $it['original_name'] = '';
                            $it['size'] = 0;
                        }
                        $updated = true;
                        break;
                    }
                }
                unset($it);
                if (!$updated) {
                    throw new RuntimeException('Документ не знайдено.');
                }
            } else {
                // HTML-пункт h:N
                vsp_docs_ensure_html_section($store, $page, $sectionId);
                $ov = $store['pages'][$page]['sections'][$sectionId]['overrides'][$itemKey] ?? [];
                $ov['title'] = $title;
                $ov['icon'] = $icon;
                if ($validatedUrl !== null) {
                    $ov['href'] = $validatedUrl;
                }
                $store['pages'][$page]['sections'][$sectionId]['overrides'][$itemKey] = $ov;
            }

            $store['pages'][$page]['updated_at'] = date('c');
            vsp_docs_touch_recent($store, $page);
            vsp_docs_write_store($store);
            return vsp_docs_get_merged_page($page, $store);
        });

        vsp_json_response(['ok' => true, 'data' => $result]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

// 6. Заміна файлу документа (з автоматичним архівуванням попереднього завантаженого файлу)
if ($action === 'replace_file' && $method === 'POST') {
    $page = vsp_docs_validate_page($_POST['page'] ?? '');
    $sectionId = trim((string)($_POST['section_id'] ?? ''));
    $itemKey = trim((string)($_POST['item_key'] ?? ''));
    $newTitle = trim((string)($_POST['title'] ?? ''));

    if ($page === null || $sectionId === '' || $itemKey === '') {
        vsp_json_response(['ok' => false, 'error' => 'Некоректні параметри запиту.'], 400);
    }
    if (!isset($_FILES['file'])) {
        vsp_json_response(['ok' => false, 'error' => 'Виберіть новий файл для заміни.'], 400);
    }

    try {
        $saved = vsp_docs_save_uploaded_file($_FILES['file'], $page);

        $result = vsp_docs_with_lock(function () use ($page, $sectionId, $itemKey, $newTitle, $saved) {
            $store = vsp_docs_read_store();
            vsp_docs_ensure_page_entry($store, $page);
            $mergedBefore = vsp_docs_get_merged_page($page, $store);
            $secTitle = '';
            if ($mergedBefore !== null) {
                foreach ($mergedBefore['sections'] as $s) {
                    if ($s['id'] === $sectionId) {
                        $secTitle = $s['title'];
                        break;
                    }
                }
            }

            if (strpos($sectionId, 'csec_') === 0) {
                $docId = strpos($itemKey, 'd:') === 0 ? substr($itemKey, 2) : $itemKey;
                $updated = false;
                foreach ($store['pages'][$page]['custom_sections'] as &$cs) {
                    if (($cs['id'] ?? '') !== $sectionId) {
                        continue;
                    }
                    foreach ($cs['items'] as &$it) {
                        if (($it['id'] ?? '') === $docId) {
                            // Архівуємо попередній файл, якщо він був у /documents/uploads/
                            if (vsp_docs_resolve_upload_path($it['href'] ?? '') !== null) {
                                vsp_docs_archive_entry($store, [
                                    'page' => $page,
                                    'section_id' => $sectionId,
                                    'section_title' => $secTitle,
                                    'title' => (string)($it['title'] ?? ''),
                                    'kind' => (string)($it['kind'] ?? 'file'),
                                    'icon' => (string)($it['icon'] ?? 'file'),
                                    'original_url' => (string)($it['href'] ?? ''),
                                    'original_name' => (string)($it['original_name'] ?? ''),
                                    'size' => (int)($it['size'] ?? 0),
                                    'reason' => 'replaced',
                                ]);
                            }
                            $it['href'] = $saved['url'];
                            $it['kind'] = 'file';
                            $it['icon'] = 'file';
                            $it['original_name'] = $saved['original_name'];
                            $it['size'] = $saved['size'];
                            $it['version'] = $saved['version'];
                            if ($newTitle !== '') {
                                $it['title'] = $newTitle;
                            }
                            $updated = true;
                            break;
                        }
                    }
                    unset($it);
                }
                unset($cs);
                if (!$updated) {
                    throw new RuntimeException('Документ не знайдено.');
                }
            } elseif (strpos($itemKey, 'd:') === 0) {
                $docId = substr($itemKey, 2);
                vsp_docs_ensure_html_section($store, $page, $sectionId);
                $updated = false;
                foreach ($store['pages'][$page]['sections'][$sectionId]['added'] as &$it) {
                    if (($it['id'] ?? '') === $docId) {
                        if (vsp_docs_resolve_upload_path($it['href'] ?? '') !== null) {
                            vsp_docs_archive_entry($store, [
                                'page' => $page,
                                'section_id' => $sectionId,
                                'section_title' => $secTitle,
                                'title' => (string)($it['title'] ?? ''),
                                'kind' => (string)($it['kind'] ?? 'file'),
                                'icon' => (string)($it['icon'] ?? 'file'),
                                'original_url' => (string)($it['href'] ?? ''),
                                'original_name' => (string)($it['original_name'] ?? ''),
                                'size' => (int)($it['size'] ?? 0),
                                'reason' => 'replaced',
                            ]);
                        }
                        $it['href'] = $saved['url'];
                        $it['kind'] = 'file';
                        $it['icon'] = 'file';
                        $it['original_name'] = $saved['original_name'];
                        $it['size'] = $saved['size'];
                        $it['version'] = $saved['version'];
                        if ($newTitle !== '') {
                            $it['title'] = $newTitle;
                        }
                        $updated = true;
                        break;
                    }
                }
                unset($it);
                if (!$updated) {
                    throw new RuntimeException('Документ не знайдено.');
                }
            } else {
                // Заміна файлу для HTML-пункту (h:N): оригінальний HTML-файл на хостингу НЕ перезаписується!
                vsp_docs_ensure_html_section($store, $page, $sectionId);
                $ov = $store['pages'][$page]['sections'][$sectionId]['overrides'][$itemKey] ?? [];
                if (!empty($ov['href']) && vsp_docs_resolve_upload_path($ov['href']) !== null) {
                    vsp_docs_archive_entry($store, [
                        'page' => $page,
                        'section_id' => $sectionId,
                        'section_title' => $secTitle,
                        'title' => (string)($ov['title'] ?? $newTitle),
                        'kind' => 'file',
                        'icon' => (string)($ov['icon'] ?? 'file'),
                        'original_url' => (string)$ov['href'],
                        'original_name' => (string)($ov['original_name'] ?? ''),
                        'size' => (int)($ov['size'] ?? 0),
                        'reason' => 'replaced',
                    ]);
                }
                $ov['href'] = $saved['url'];
                $ov['icon'] = 'file';
                $ov['original_name'] = $saved['original_name'];
                $ov['size'] = $saved['size'];
                $ov['version'] = $saved['version'];
                if ($newTitle !== '') {
                    $ov['title'] = $newTitle;
                }
                $store['pages'][$page]['sections'][$sectionId]['overrides'][$itemKey] = $ov;
            }

            $store['pages'][$page]['updated_at'] = date('c');
            vsp_docs_touch_recent($store, $page);
            vsp_docs_write_store($store);
            return vsp_docs_get_merged_page($page, $store);
        });

        vsp_json_response(['ok' => true, 'data' => $result]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

// 7. Приховати старий HTML-документ або перемістити доданий документ в архів
if ($action === 'hide_item' && $method === 'POST') {
    $input = vsp_docs_read_input();
    $page = vsp_docs_validate_page($input['page'] ?? '');
    $sectionId = trim((string)($input['section_id'] ?? ''));
    $itemKey = trim((string)($input['item_key'] ?? ''));

    if ($page === null || $sectionId === '' || $itemKey === '') {
        vsp_json_response(['ok' => false, 'error' => 'Некоректні параметри запиту.'], 400);
    }

    try {
        $result = vsp_docs_with_lock(function () use ($page, $sectionId, $itemKey) {
            $store = vsp_docs_read_store();
            vsp_docs_ensure_page_entry($store, $page);
            $mergedBefore = vsp_docs_get_merged_page($page, $store);
            $secTitle = '';
            if ($mergedBefore !== null) {
                foreach ($mergedBefore['sections'] as $s) {
                    if ($s['id'] === $sectionId) {
                        $secTitle = $s['title'];
                        break;
                    }
                }
            }

            if (strpos($sectionId, 'csec_') === 0) {
                $docId = strpos($itemKey, 'd:') === 0 ? substr($itemKey, 2) : $itemKey;
                foreach ($store['pages'][$page]['custom_sections'] as &$cs) {
                    if (($cs['id'] ?? '') !== $sectionId) {
                        continue;
                    }
                    $newList = [];
                    foreach ($cs['items'] as $it) {
                        if (($it['id'] ?? '') === $docId) {
                            vsp_docs_archive_entry($store, [
                                'page' => $page,
                                'section_id' => $sectionId,
                                'section_title' => $secTitle,
                                'title' => (string)($it['title'] ?? ''),
                                'kind' => (string)($it['kind'] ?? 'file'),
                                'icon' => (string)($it['icon'] ?? 'file'),
                                'original_url' => (string)($it['href'] ?? ''),
                                'original_name' => (string)($it['original_name'] ?? ''),
                                'size' => (int)($it['size'] ?? 0),
                                'reason' => 'deleted',
                            ]);
                        } else {
                            $newList[] = $it;
                        }
                    }
                    $cs['items'] = $newList;
                }
                unset($cs);
            } elseif (strpos($itemKey, 'd:') === 0) {
                $docId = substr($itemKey, 2);
                vsp_docs_ensure_html_section($store, $page, $sectionId);
                $sec = &$store['pages'][$page]['sections'][$sectionId];
                $newList = [];
                foreach ($sec['added'] as $it) {
                    if (($it['id'] ?? '') === $docId) {
                        vsp_docs_archive_entry($store, [
                            'page' => $page,
                            'section_id' => $sectionId,
                            'section_title' => $secTitle,
                            'title' => (string)($it['title'] ?? ''),
                            'kind' => (string)($it['kind'] ?? 'file'),
                            'icon' => (string)($it['icon'] ?? 'file'),
                            'original_url' => (string)($it['href'] ?? ''),
                            'original_name' => (string)($it['original_name'] ?? ''),
                            'size' => (int)($it['size'] ?? 0),
                            'reason' => 'deleted',
                        ]);
                    } else {
                        $newList[] = $it;
                    }
                }
                $sec['added'] = $newList;
                $sec['order'] = array_values(array_filter($sec['order'], function ($k) use ($itemKey) {
                    return $k !== $itemKey;
                }));
                unset($sec);
            } else {
                // HTML-пункт h:N -> просто приховуємо (завжди можна повернути в 1 клік!)
                vsp_docs_ensure_html_section($store, $page, $sectionId);
                $ov = $store['pages'][$page]['sections'][$sectionId]['overrides'][$itemKey] ?? [];
                $ov['hidden'] = true;
                $store['pages'][$page]['sections'][$sectionId]['overrides'][$itemKey] = $ov;
            }

            $store['pages'][$page]['updated_at'] = date('c');
            vsp_docs_touch_recent($store, $page);
            vsp_docs_write_store($store);
            return vsp_docs_get_merged_page($page, $store);
        });

        vsp_json_response(['ok' => true, 'data' => $result]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

// 8. Відновлення прихованого HTML-документа або скидання до оригіналу
if (($action === 'restore_html_item' || $action === 'reset_html_item') && $method === 'POST') {
    $input = vsp_docs_read_input();
    $page = vsp_docs_validate_page($input['page'] ?? '');
    $sectionId = trim((string)($input['section_id'] ?? ''));
    $itemKey = trim((string)($input['item_key'] ?? ''));

    if ($page === null || $sectionId === '' || $itemKey === '') {
        vsp_json_response(['ok' => false, 'error' => 'Некоректні параметри запиту.'], 400);
    }

    try {
        $result = vsp_docs_with_lock(function () use ($action, $page, $sectionId, $itemKey) {
            $store = vsp_docs_read_store();
            vsp_docs_ensure_html_section($store, $page, $sectionId);
            $sec = &$store['pages'][$page]['sections'][$sectionId];

            if ($action === 'reset_html_item') {
                if (isset($sec['overrides'][$itemKey])) {
                    $ov = $sec['overrides'][$itemKey];
                    if (!empty($ov['href']) && vsp_docs_resolve_upload_path($ov['href']) !== null) {
                        vsp_docs_archive_entry($store, [
                            'page' => $page,
                            'section_id' => $sectionId,
                            'section_title' => '',
                            'title' => (string)($ov['title'] ?? 'Замінений файл'),
                            'kind' => 'file',
                            'icon' => (string)($ov['icon'] ?? 'file'),
                            'original_url' => (string)$ov['href'],
                            'original_name' => (string)($ov['original_name'] ?? ''),
                            'size' => (int)($ov['size'] ?? 0),
                            'reason' => 'reset',
                        ]);
                    }
                    unset($sec['overrides'][$itemKey]);
                }
            } else {
                if (isset($sec['overrides'][$itemKey])) {
                    unset($sec['overrides'][$itemKey]['hidden']);
                    if (empty($sec['overrides'][$itemKey])) {
                        unset($sec['overrides'][$itemKey]);
                    }
                }
                if (!empty($sec['order']) && !in_array($itemKey, $sec['order'], true)) {
                    $sec['order'][] = $itemKey;
                }
            }
            unset($sec);

            $store['pages'][$page]['updated_at'] = date('c');
            vsp_docs_touch_recent($store, $page);
            vsp_docs_write_store($store);
            return vsp_docs_get_merged_page($page, $store);
        });

        vsp_json_response(['ok' => true, 'data' => $result]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

// 9. Відновлення або безповоротне видалення з архіву
if (($action === 'restore_archive' || $action === 'purge_archive') && $method === 'POST') {
    $input = vsp_docs_read_input();
    $page = vsp_docs_validate_page($input['page'] ?? '');
    $archiveId = trim((string)($input['archive_id'] ?? ''));

    if ($page === null || $archiveId === '') {
        vsp_json_response(['ok' => false, 'error' => 'Некоректні параметри запиту.'], 400);
    }

    try {
        $result = vsp_docs_with_lock(function () use ($action, $page, $archiveId) {
            $store = vsp_docs_read_store();
            if ($action === 'restore_archive') {
                vsp_docs_restore_archive_entry($store, $archiveId);
            } else {
                vsp_docs_purge_archive_entry($store, $archiveId);
            }
            vsp_docs_write_store($store);
            return vsp_docs_get_merged_page($page, $store);
        });

        vsp_json_response(['ok' => true, 'data' => $result]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

// 10. Зміна порядку документів у розділі
if ($action === 'reorder' && $method === 'POST') {
    $input = vsp_docs_read_input();
    $page = vsp_docs_validate_page($input['page'] ?? '');
    $sectionId = trim((string)($input['section_id'] ?? ''));
    $order = isset($input['order']) && is_array($input['order']) ? $input['order'] : [];

    if ($page === null || $sectionId === '' || count($order) === 0) {
        vsp_json_response(['ok' => false, 'error' => 'Некоректні параметри сортування.'], 400);
    }

    $cleanOrder = [];
    foreach ($order as $k) {
        $k = trim((string)$k);
        if ($k !== '' && !in_array($k, $cleanOrder, true)) {
            $cleanOrder[] = $k;
        }
    }

    try {
        $result = vsp_docs_with_lock(function () use ($page, $sectionId, $cleanOrder) {
            $store = vsp_docs_read_store();
            vsp_docs_ensure_page_entry($store, $page);

            if (strpos($sectionId, 'csec_') === 0) {
                foreach ($store['pages'][$page]['custom_sections'] as &$cs) {
                    if (($cs['id'] ?? '') !== $sectionId) {
                        continue;
                    }
                    $byKey = [];
                    foreach ($cs['items'] as $it) {
                        $byKey['d:' . $it['id']] = $it;
                    }
                    $reordered = [];
                    $used = [];
                    foreach ($cleanOrder as $k) {
                        if (isset($byKey[$k])) {
                            $reordered[] = $byKey[$k];
                            $used[$k] = true;
                        }
                    }
                    foreach ($byKey as $k => $it) {
                        if (!isset($used[$k])) {
                            $reordered[] = $it;
                        }
                    }
                    $cs['items'] = $reordered;
                }
                unset($cs);
            } else {
                vsp_docs_ensure_html_section($store, $page, $sectionId);
                $store['pages'][$page]['sections'][$sectionId]['order'] = $cleanOrder;
            }

            $store['pages'][$page]['updated_at'] = date('c');
            vsp_docs_touch_recent($store, $page);
            vsp_docs_write_store($store);
            return vsp_docs_get_merged_page($page, $store);
        });

        vsp_json_response(['ok' => true, 'data' => $result]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

// 11. Створення нового розділу (main) або підрозділу (sub) всередині конкретного розділу
if ($action === 'create_section' && $method === 'POST') {
    $input = vsp_docs_read_input();
    $page = vsp_docs_validate_page($input['page'] ?? '');
    $title = trim((string)($input['title'] ?? ''));
    $position = (string)($input['position'] ?? 'top') === 'bottom' ? 'bottom' : 'top';
    $headingStyle = (string)($input['heading_style'] ?? 'main') === 'sub' ? 'sub' : 'main';
    $parentGroupId = trim((string)($input['parent_group_id'] ?? ''));
    $afterSectionId = trim((string)($input['after_section_id'] ?? ''));

    if ($page === null) {
        vsp_json_response(['ok' => false, 'error' => 'Сторінку не знайдено.'], 400);
    }
    if ($title === '') {
        vsp_json_response(['ok' => false, 'error' => 'Вкажіть назву розділу або підрозділу.'], 400);
    }

    try {
        $result = vsp_docs_with_lock(function () use ($page, $title, $position, $headingStyle, $parentGroupId, $afterSectionId) {
            $store = vsp_docs_read_store();
            vsp_docs_ensure_page_entry($store, $page);

            $mergedBefore = vsp_docs_get_merged_page($page, $store);
            $currentIds = [];
            if ($mergedBefore !== null && !empty($mergedBefore['sections'])) {
                foreach ($mergedBefore['sections'] as $s) {
                    $currentIds[] = $s['id'];
                }
            }

            $newSec = [
                'id' => 'csec_' . time() . '_' . bin2hex(random_bytes(2)),
                'title' => $title,
                'position' => $position,
                'heading_style' => $headingStyle,
                'parent_group_id' => $headingStyle === 'sub' ? $parentGroupId : '',
                'items' => [],
            ];
            if ($position === 'top') {
                array_unshift($store['pages'][$page]['custom_sections'], $newSec);
            } else {
                $store['pages'][$page]['custom_sections'][] = $newSec;
            }

            if ($headingStyle === 'main') {
                if (!empty($store['pages'][$page]['group_order']) && is_array($store['pages'][$page]['group_order'])) {
                    if ($position === 'top') {
                        array_unshift($store['pages'][$page]['group_order'], $newSec['id']);
                    } else {
                        $store['pages'][$page]['group_order'][] = $newSec['id'];
                    }
                }
            } else {
                // Підрозділ всередині батьківського Розділу: ставимо одразу після after_section_id (або першим серед підрозділів цієї групи)
                $insertAfter = $afterSectionId;
                if ($insertAfter === '' && $parentGroupId !== '' && $mergedBefore !== null) {
                    foreach ($mergedBefore['groups'] as $grp) {
                        if ($grp['id'] === $parentGroupId && !empty($grp['direct_section_id'])) {
                            $insertAfter = (string)$grp['direct_section_id'];
                            break;
                        }
                    }
                }
                if ($insertAfter !== '' && in_array($insertAfter, $currentIds, true)) {
                    $newOrder = [];
                    foreach ($currentIds as $cid) {
                        $newOrder[] = $cid;
                        if ($cid === $insertAfter) {
                            $newOrder[] = $newSec['id'];
                        }
                    }
                    $store['pages'][$page]['section_order'] = $newOrder;
                } elseif (!empty($store['pages'][$page]['section_order']) && is_array($store['pages'][$page]['section_order'])) {
                    array_unshift($store['pages'][$page]['section_order'], $newSec['id']);
                }
            }

            $store['pages'][$page]['updated_at'] = date('c');
            vsp_docs_touch_recent($store, $page);
            vsp_docs_write_store($store);
            return [
                'section_id' => $newSec['id'],
                'data' => vsp_docs_get_merged_page($page, $store),
            ];
        });

        vsp_json_response(['ok' => true, 'section_id' => $result['section_id'], 'data' => $result['data']]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

// 12. Редагування або видалення власного підрозділу
if (($action === 'update_section' || $action === 'delete_section') && $method === 'POST') {
    $input = vsp_docs_read_input();
    $page = vsp_docs_validate_page($input['page'] ?? '');
    $sectionId = trim((string)($input['section_id'] ?? ''));

    if ($page === null || strpos($sectionId, 'csec_') !== 0) {
        vsp_json_response(['ok' => false, 'error' => 'Некоректний підрозділ.'], 400);
    }

    try {
        $result = vsp_docs_with_lock(function () use ($action, $input, $page, $sectionId) {
            $store = vsp_docs_read_store();
            vsp_docs_ensure_page_entry($store, $page);

            if ($action === 'update_section') {
                $title = trim((string)($input['title'] ?? ''));
                $headingStyle = (string)($input['heading_style'] ?? 'main') === 'sub' ? 'sub' : 'main';
                if ($title === '') {
                    throw new RuntimeException('Назва розділу не може бути порожньою.');
                }
                $found = false;
                foreach ($store['pages'][$page]['custom_sections'] as &$cs) {
                    if (($cs['id'] ?? '') === $sectionId) {
                        $cs['title'] = $title;
                        $cs['heading_style'] = $headingStyle;
                        if (isset($input['position'])) {
                            $cs['position'] = (string)$input['position'] === 'bottom' ? 'bottom' : 'top';
                        }
                        $found = true;
                        break;
                    }
                }
                unset($cs);
                if (!$found) {
                    throw new RuntimeException('Розділ не знайдено.');
                }
            } else {
                $newList = [];
                $removedIds = [$sectionId];
                foreach ($store['pages'][$page]['custom_sections'] as $cs) {
                    $isTarget = (($cs['id'] ?? '') === $sectionId) || (($cs['parent_group_id'] ?? '') === $sectionId);
                    if ($isTarget) {
                        if (!empty($cs['id'])) {
                            $removedIds[] = (string)$cs['id'];
                        }
                        if (!empty($cs['items']) && is_array($cs['items'])) {
                            foreach ($cs['items'] as $it) {
                                vsp_docs_archive_entry($store, [
                                    'page' => $page,
                                    'section_id' => (string)($cs['id'] ?? $sectionId),
                                    'section_title' => (string)($cs['title'] ?? ''),
                                    'title' => (string)($it['title'] ?? ''),
                                    'kind' => (string)($it['kind'] ?? 'file'),
                                    'icon' => (string)($it['icon'] ?? 'file'),
                                    'original_url' => (string)($it['href'] ?? ''),
                                    'original_name' => (string)($it['original_name'] ?? ''),
                                    'size' => (int)($it['size'] ?? 0),
                                    'reason' => 'section_deleted',
                                ]);
                            }
                        }
                    } else {
                        $newList[] = $cs;
                    }
                }
                $store['pages'][$page]['custom_sections'] = $newList;
                if (!empty($store['pages'][$page]['section_order']) && is_array($store['pages'][$page]['section_order'])) {
                    $store['pages'][$page]['section_order'] = array_values(array_filter(
                        $store['pages'][$page]['section_order'],
                        function ($sid) use ($removedIds) {
                            return !in_array($sid, $removedIds, true);
                        }
                    ));
                }
                if (!empty($store['pages'][$page]['group_order']) && is_array($store['pages'][$page]['group_order'])) {
                    $store['pages'][$page]['group_order'] = array_values(array_filter(
                        $store['pages'][$page]['group_order'],
                        function ($gid) use ($removedIds) {
                            return !in_array($gid, $removedIds, true);
                        }
                    ));
                }
            }

            $store['pages'][$page]['updated_at'] = date('c');
            vsp_docs_touch_recent($store, $page);
            vsp_docs_write_store($store);
            return vsp_docs_get_merged_page($page, $store);
        });

        vsp_json_response(['ok' => true, 'data' => $result]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

// 13. Зміна порядку розділів на сторінці (включно з переміщенням створених підрозділів між існуючими)
if ($action === 'reorder_sections' && $method === 'POST') {
    $input = vsp_docs_read_input();
    $page = vsp_docs_validate_page($input['page'] ?? '');
    $order = isset($input['order']) && is_array($input['order']) ? $input['order'] : [];

    if ($page === null || count($order) === 0) {
        vsp_json_response(['ok' => false, 'error' => 'Некоректні параметри порядку розділів.'], 400);
    }

    $cleanOrder = [];
    foreach ($order as $sid) {
        $sid = trim((string)$sid);
        if (preg_match('/^(?:sec_\d+|csec_[a-zA-Z0-9_]+)$/', $sid) && !in_array($sid, $cleanOrder, true)) {
            $cleanOrder[] = $sid;
        }
    }

    if (count($cleanOrder) === 0) {
        vsp_json_response(['ok' => false, 'error' => 'Не вказано жодного коректного розділу.'], 400);
    }

    try {
        $result = vsp_docs_with_lock(function () use ($page, $cleanOrder) {
            $store = vsp_docs_read_store();
            vsp_docs_ensure_page_entry($store, $page);
            $store['pages'][$page]['section_order'] = $cleanOrder;
            $store['pages'][$page]['updated_at'] = date('c');
            vsp_docs_touch_recent($store, $page);
            vsp_docs_write_store($store);
            return vsp_docs_get_merged_page($page, $store);
        });

        vsp_json_response(['ok' => true, 'data' => $result]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

// 14. Зміна порядку великих розділів (group_order)
if ($action === 'reorder_groups' && $method === 'POST') {
    $input = vsp_docs_read_input();
    $page = vsp_docs_validate_page($input['page'] ?? '');
    $order = isset($input['order']) && is_array($input['order']) ? $input['order'] : [];

    if ($page === null || count($order) === 0) {
        vsp_json_response(['ok' => false, 'error' => 'Некоректні параметри порядку розділів.'], 400);
    }

    $cleanOrder = [];
    foreach ($order as $gid) {
        $gid = trim((string)$gid);
        if (preg_match('/^(?:grp_\d+|csec_[a-zA-Z0-9_]+)$/', $gid) && !in_array($gid, $cleanOrder, true)) {
            $cleanOrder[] = $gid;
        }
    }

    if (count($cleanOrder) === 0) {
        vsp_json_response(['ok' => false, 'error' => 'Не вказано жодного коректного розділу.'], 400);
    }

    try {
        $result = vsp_docs_with_lock(function () use ($page, $cleanOrder) {
            $store = vsp_docs_read_store();
            vsp_docs_ensure_page_entry($store, $page);
            $store['pages'][$page]['group_order'] = $cleanOrder;
            $store['pages'][$page]['updated_at'] = date('c');
            vsp_docs_touch_recent($store, $page);
            vsp_docs_write_store($store);
            return vsp_docs_get_merged_page($page, $store);
        });

        vsp_json_response(['ok' => true, 'data' => $result]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

// 15. Редагування або скидання головного заголовка сторінки (<h1>)
if ($action === 'update_page_title' && $method === 'POST') {
    $input = vsp_docs_read_input();
    $page = vsp_docs_validate_page($input['page'] ?? '');
    $title = trim((string)($input['title'] ?? ''));

    if ($page === null) {
        vsp_json_response(['ok' => false, 'error' => 'Сторінку не знайдено.'], 400);
    }

    try {
        $result = vsp_docs_with_lock(function () use ($page, $title) {
            $store = vsp_docs_read_store();
            vsp_docs_ensure_page_entry($store, $page);
            if ($title === '') {
                unset($store['pages'][$page]['page_title']);
            } else {
                $store['pages'][$page]['page_title'] = $title;
            }
            $store['pages'][$page]['updated_at'] = date('c');
            vsp_docs_touch_recent($store, $page);
            vsp_docs_write_store($store);
            return vsp_docs_get_merged_page($page, $store);
        });
        vsp_json_response(['ok' => true, 'data' => $result]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

// 16. Перейменування, приховування, відновлення або скидання існуючого HTML-розділу (grp_N)
if ($action === 'update_html_group' && $method === 'POST') {
    $input = vsp_docs_read_input();
    $page = vsp_docs_validate_page($input['page'] ?? '');
    $groupId = trim((string)($input['group_id'] ?? ''));

    if ($page === null || !preg_match('/^grp_\d+$/', $groupId)) {
        vsp_json_response(['ok' => false, 'error' => 'Некоректний розділ.'], 400);
    }

    try {
        $result = vsp_docs_with_lock(function () use ($input, $page, $groupId) {
            $store = vsp_docs_read_store();
            vsp_docs_ensure_page_entry($store, $page);
            if (!isset($store['pages'][$page]['group_overrides']) || !is_array($store['pages'][$page]['group_overrides'])) {
                $store['pages'][$page]['group_overrides'] = [];
            }
            $ov = isset($store['pages'][$page]['group_overrides'][$groupId]) && is_array($store['pages'][$page]['group_overrides'][$groupId])
                ? $store['pages'][$page]['group_overrides'][$groupId]
                : [];

            if (!empty($input['reset_title'])) {
                unset($ov['title']);
            } elseif (array_key_exists('title', $input)) {
                $t = trim((string)$input['title']);
                if ($t === '') {
                    throw new RuntimeException('Назва розділу не може бути порожньою.');
                }
                $ov['title'] = $t;
            }
            if (array_key_exists('hidden', $input)) {
                if (!empty($input['hidden'])) {
                    $ov['hidden'] = true;
                } else {
                    unset($ov['hidden']);
                }
            }

            if (empty($ov)) {
                unset($store['pages'][$page]['group_overrides'][$groupId]);
            } else {
                $store['pages'][$page]['group_overrides'][$groupId] = $ov;
            }

            $store['pages'][$page]['updated_at'] = date('c');
            vsp_docs_touch_recent($store, $page);
            vsp_docs_write_store($store);
            return vsp_docs_get_merged_page($page, $store);
        });
        vsp_json_response(['ok' => true, 'data' => $result]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

// 17. Перейменування, приховування, відновлення або скидання існуючого HTML-підрозділу (sec_N)
if ($action === 'update_html_section' && $method === 'POST') {
    $input = vsp_docs_read_input();
    $page = vsp_docs_validate_page($input['page'] ?? '');
    $sectionId = trim((string)($input['section_id'] ?? ''));

    if ($page === null || !preg_match('/^sec_\d+$/', $sectionId)) {
        vsp_json_response(['ok' => false, 'error' => 'Некоректний підрозділ.'], 400);
    }

    try {
        $result = vsp_docs_with_lock(function () use ($input, $page, $sectionId) {
            $store = vsp_docs_read_store();
            vsp_docs_ensure_html_section($store, $page, $sectionId);
            $sec = &$store['pages'][$page]['sections'][$sectionId];

            if (!empty($input['reset_title'])) {
                unset($sec['title']);
            } elseif (array_key_exists('title', $input)) {
                $t = trim((string)$input['title']);
                if ($t === '') {
                    throw new RuntimeException('Назва підрозділу не може бути порожньою.');
                }
                $sec['title'] = $t;
            }
            if (array_key_exists('hidden', $input)) {
                if (!empty($input['hidden'])) {
                    $sec['hidden'] = true;
                } else {
                    unset($sec['hidden']);
                }
            }
            unset($sec);

            $store['pages'][$page]['updated_at'] = date('c');
            vsp_docs_touch_recent($store, $page);
            vsp_docs_write_store($store);
            return vsp_docs_get_merged_page($page, $store);
        });
        vsp_json_response(['ok' => true, 'data' => $result]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

// 18. Перенесення документа з одного розділу/підрозділу в інший у межах сторінки
if ($action === 'move_item' && $method === 'POST') {
    $input = vsp_docs_read_input();
    $page = vsp_docs_validate_page($input['page'] ?? '');
    $fromSec = trim((string)($input['from_section_id'] ?? ''));
    $itemKey = trim((string)($input['item_key'] ?? ''));
    $toSec = trim((string)($input['to_section_id'] ?? ''));

    if ($page === null || $fromSec === '' || $itemKey === '' || $toSec === '') {
        vsp_json_response(['ok' => false, 'error' => 'Некоректні параметри переміщення.'], 400);
    }
    if ($fromSec === $toSec) {
        vsp_json_response(['ok' => false, 'error' => 'Документ уже знаходиться в обраному розділі.'], 400);
    }

    try {
        $result = vsp_docs_with_lock(function () use ($page, $fromSec, $itemKey, $toSec) {
            $store = vsp_docs_read_store();
            vsp_docs_ensure_page_entry($store, $page);

            $mergedBefore = vsp_docs_get_merged_page($page, $store);
            if ($mergedBefore === null) {
                throw new RuntimeException('Не вдалося прочитати сторінку.');
            }

            // Знаходимо вихідний об'єкт документа
            $movingObj = null;
            if (strpos($fromSec, 'csec_') === 0) {
                $docId = strpos($itemKey, 'd:') === 0 ? substr($itemKey, 2) : $itemKey;
                foreach ($store['pages'][$page]['custom_sections'] as &$cs) {
                    if (($cs['id'] ?? '') !== $fromSec) {
                        continue;
                    }
                    $kept = [];
                    foreach ($cs['items'] as $it) {
                        if (($it['id'] ?? '') === $docId && $movingObj === null) {
                            $movingObj = $it;
                        } else {
                            $kept[] = $it;
                        }
                    }
                    $cs['items'] = $kept;
                }
                unset($cs);
            } elseif (strpos($itemKey, 'd:') === 0) {
                $docId = substr($itemKey, 2);
                vsp_docs_ensure_html_section($store, $page, $fromSec);
                $sec = &$store['pages'][$page]['sections'][$fromSec];
                $kept = [];
                foreach ($sec['added'] as $it) {
                    if (($it['id'] ?? '') === $docId && $movingObj === null) {
                        $movingObj = $it;
                    } else {
                        $kept[] = $it;
                    }
                }
                $sec['added'] = $kept;
                $sec['order'] = array_values(array_filter($sec['order'], function ($k) use ($itemKey) {
                    return $k !== $itemKey;
                }));
                unset($sec);
            } else {
                // HTML-пункт h:N: беремо його актуальні дані, приховуємо в старому розділі та створюємо запис у новому
                foreach ($mergedBefore['sections'] as $s) {
                    if ($s['id'] !== $fromSec) {
                        continue;
                    }
                    foreach ($s['items'] as $it) {
                        if ($it['key'] === $itemKey) {
                            $movingObj = [
                                'id' => 'doc_' . time() . '_' . bin2hex(random_bytes(3)),
                                'title' => (string)($it['title'] ?? ''),
                                'href' => (string)($it['href'] ?? ''),
                                'kind' => vsp_docs_resolve_upload_path($it['href'] ?? '') !== null ? 'file' : 'link',
                                'icon' => (string)($it['icon'] ?? 'file'),
                                'original_name' => (string)($it['original_name'] ?? ''),
                                'size' => (int)($it['size'] ?? 0),
                                'created_at' => date('c'),
                                'version' => (int)($it['version'] ?? time()),
                            ];
                            break;
                        }
                    }
                }
                if ($movingObj !== null) {
                    vsp_docs_ensure_html_section($store, $page, $fromSec);
                    $ov = $store['pages'][$page]['sections'][$fromSec]['overrides'][$itemKey] ?? [];
                    $ov['hidden'] = true;
                    $store['pages'][$page]['sections'][$fromSec]['overrides'][$itemKey] = $ov;
                }
            }

            if ($movingObj === null) {
                throw new RuntimeException('Документ для перенесення не знайдено.');
            }

            // Вставляємо на початок цільового розділу/підрозділу
            if (strpos($toSec, 'csec_') === 0) {
                $placed = false;
                foreach ($store['pages'][$page]['custom_sections'] as &$cs) {
                    if (($cs['id'] ?? '') === $toSec) {
                        if (!isset($cs['items']) || !is_array($cs['items'])) {
                            $cs['items'] = [];
                        }
                        array_unshift($cs['items'], $movingObj);
                        $placed = true;
                        break;
                    }
                }
                unset($cs);
                if (!$placed) {
                    throw new RuntimeException('Цільовий підрозділ не знайдено.');
                }
            } else {
                vsp_docs_ensure_html_section($store, $page, $toSec);
                $curOrder = vsp_docs_current_order_for_section($page, $toSec, $store);
                $secTo = &$store['pages'][$page]['sections'][$toSec];
                $secTo['added'][] = $movingObj;
                $secTo['order'] = array_merge(['d:' . $movingObj['id']], $curOrder);
                unset($secTo);
            }

            $store['pages'][$page]['updated_at'] = date('c');
            vsp_docs_touch_recent($store, $page);
            vsp_docs_write_store($store);
            return vsp_docs_get_merged_page($page, $store);
        });

        vsp_json_response(['ok' => true, 'data' => $result]);
    } catch (Throwable $e) {
        vsp_json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}

vsp_json_response(['ok' => false, 'error' => 'Невідома дія API.'], 404);
