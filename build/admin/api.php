<?php
/**
 * JSON API міні-адмінки новин ВСП НФК ЗВО ПДУ.
 * Сумісно з PHP 7.4+ та PHP 8.x.
 */

define('VSP_ADMIN_INIT', true);
define('VSP_ADMIN_DIR', __DIR__);
require_once dirname(__DIR__) . '/includes/news-helpers.php';

vsp_ensure_directories();
vsp_start_session();

$action = isset($_GET['action']) ? trim((string)$_GET['action']) : '';
$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string)$_SERVER['REQUEST_METHOD']) : 'GET';

// Перевірка перевищення серверного ліміту post_max_size (коли PHP тихо очищає $_POST та $_FILES)
$postLimitErr = vsp_check_post_size_exceeded();
if ($postLimitErr !== null) {
    vsp_json_response(['ok' => false, 'error' => $postLimitErr], 413);
}

// Перевірка стану авторизації
if ($action === 'me' && $method === 'GET') {
    $cfg = vsp_load_config();
    $paths = vsp_paths();
    $isConfigured = $paths['config_file'] !== null && is_file($paths['config_file']) && !empty($cfg['admin_password_hash']);

    vsp_json_response([
        'authenticated' => vsp_is_authenticated(),
        'configured' => $isConfigured,
        'user' => vsp_is_authenticated() ? (string)($_SESSION['vsp_user'] ?? $cfg['admin_user']) : null,
        'csrf' => vsp_csrf_token(),
        'limits' => [
            'max_upload_mb' => (int)$cfg['max_upload_mb'],
            'max_images' => (int)$cfg['max_images_per_news'],
            'post_max_size' => (string)ini_get('post_max_size'),
        ],
    ]);
}

// Авторизація
if ($action === 'login' && $method === 'POST') {
    $input = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $csrf = isset($input['csrf']) ? (string)$input['csrf'] : (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!vsp_verify_csrf($csrf)) {
        vsp_json_response(['ok' => false, 'error' => 'Сесія застаріла. Оновіть сторінку та спробуйте ще раз.'], 403);
    }

    $limit = vsp_check_rate_limit();
    if ($limit['blocked']) {
        $mins = max(1, (int)ceil($limit['remaining_seconds'] / 60));
        vsp_json_response([
            'ok' => false,
            'error' => "Забагато невдалих спроб. Повторіть через {$mins} хв.",
            'locked_seconds' => $limit['remaining_seconds'],
        ], 429);
    }

    $cfg = vsp_load_config();
    $paths = vsp_paths();
    if ($paths['config_file'] === null || !is_file($paths['config_file']) || empty($cfg['admin_password_hash'])) {
        vsp_json_response([
            'ok' => false,
            'error' => 'Файл config.php не налаштовано. Скопіюйте config.example.php у config.php та задайте пароль.',
        ], 500);
    }

    $user = isset($input['username']) ? trim((string)$input['username']) : '';
    $pass = isset($input['password']) ? (string)$input['password'] : '';

    $validUser = hash_equals((string)$cfg['admin_user'], $user);
    $validPass = password_verify($pass, (string)$cfg['admin_password_hash']);

    if (!$validUser || !$validPass) {
        vsp_record_login_failure();
        usleep(350000);
        vsp_json_response(['ok' => false, 'error' => 'Невірний логін або пароль.'], 401);
    }

    vsp_clear_login_failures();
    session_regenerate_id(true);
    $_SESSION['vsp_auth'] = true;
    $_SESSION['vsp_user'] = (string)$cfg['admin_user'];
    $_SESSION['vsp_last_activity'] = time();
    $_SESSION['vsp_csrf'] = bin2hex(random_bytes(32));

    // Запам'ятовуємо реальний URL папки адмінки (працює навіть після перейменування admin/ -> nfc-panel/)
    $scriptDir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/admin/api.php')));
    $_SESSION['vsp_admin_url'] = rtrim($scriptDir, '/') . '/';

    vsp_json_response([
        'ok' => true,
        'user' => $_SESSION['vsp_user'],
        'csrf' => $_SESSION['vsp_csrf'],
    ]);
}

// Вихід
if ($action === 'logout' && $method === 'POST') {
    $csrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? ''));
    if (!vsp_verify_csrf($csrf)) {
        vsp_json_response(['ok' => false, 'error' => 'Некоректний CSRF-токен.'], 403);
    }
    vsp_logout_session();
    vsp_json_response(['ok' => true]);
}

// Усі дії нижче вимагають авторизації
if (!vsp_is_authenticated()) {
    vsp_json_response(['ok' => false, 'error' => 'Необхідна авторизація.'], 401);
}

// Усі POST-дії вимагають CSRF-токен
if ($method === 'POST') {
    $csrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? ''));
    if ($csrf === '') {
        $rawBody = json_decode((string)file_get_contents('php://input'), true);
        if (is_array($rawBody) && isset($rawBody['csrf'])) {
            $csrf = (string)$rawBody['csrf'];
        }
    }
    if (!vsp_verify_csrf($csrf)) {
        vsp_json_response(['ok' => false, 'error' => 'Некоректний CSRF-токен. Оновіть сторінку.'], 403);
    }
}

// Швидкий список новин (без обходу диска image/news)
if ($action === 'list' && $method === 'GET') {
    $store = vsp_read_news_store();
    $items = $store['items'];

    $publishedCount = 0;
    $draftCount = 0;
    $imagesCount = 0;
    foreach ($items as $item) {
        if (($item['status'] ?? 'published') === 'draft') {
            $draftCount++;
        } else {
            $publishedCount++;
        }
        $imagesCount += is_array($item['images'] ?? null) ? count($item['images']) : 0;
    }

    vsp_json_response([
        'ok' => true,
        'items' => $items,
        'stats' => [
            'total' => count($items),
            'published' => $publishedCount,
            'drafts' => $draftCount,
            'images' => $imagesCount,
            'updated_at' => $store['updated_at'] ?? null,
        ],
    ]);
}

// Лінива системна статистика (викликається лише при відкритті вкладки «Налаштування»)
if ($action === 'system_info' && $method === 'GET') {
    $paths = vsp_paths();
    $uploadsBytes = vsp_dir_size_bytes($paths['uploads_dir']);
    $backupsCount = vsp_count_backups();

    vsp_json_response([
        'ok' => true,
        'info' => [
            'php_version' => PHP_VERSION,
            'gd_enabled' => extension_loaded('gd'),
            'uploads_mb' => round($uploadsBytes / (1024 * 1024), 2),
            'has_backup' => $backupsCount > 0 || is_file($paths['news_backup']),
            'backups_count' => $backupsCount,
            'post_max_size' => (string)ini_get('post_max_size'),
        ],
    ]);
}

// Завантаження резервної копії data/news.json
if ($action === 'download_backup' && $method === 'GET') {
    $store = vsp_read_news_store();
    $filename = 'news-backup-' . date('Y-m-d_H-i') . '.json';
    header('Content-Type: application/json; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    echo json_encode($store, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Попередній перегляд транслітерації slug
if ($action === 'preview_slug' && $method === 'GET') {
    $dateStr = isset($_GET['date']) ? trim((string)$_GET['date']) : date('Y-m-d');
    $name = isset($_GET['name']) ? trim((string)$_GET['name']) : '';
    $store = vsp_read_news_store();
    $slug = vsp_generate_unique_slug($dateStr, $name, $store['items']);
    vsp_json_response(['ok' => true, 'slug' => $slug]);
}

// Створення нової новини (під ексклюзивним блокуванням flock)
if ($action === 'create' && $method === 'POST') {
    $cfg = vsp_load_config();
    $mode = (isset($_POST['mode']) && $_POST['mode'] === 'article') ? 'article' : 'photos';
    $date = isset($_POST['date']) ? trim((string)$_POST['date']) : date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $date = date('Y-m-d');
    }

    $title = isset($_POST['title']) ? trim((string)$_POST['title']) : '';
    $folderName = isset($_POST['folder_name']) ? trim((string)$_POST['folder_name']) : '';
    $excerptInput = isset($_POST['excerpt']) ? trim((string)$_POST['excerpt']) : '';
    $status = (isset($_POST['status']) && $_POST['status'] === 'draft') ? 'draft' : 'published';
    $slugSource = $folderName !== '' ? $folderName : $title;

    $result = vsp_with_news_lock(function () use ($cfg, $mode, $date, $title, $slugSource, $excerptInput, $status) {
        $store = vsp_read_news_store();
        $items = $store['items'];
        $slug = vsp_generate_unique_slug($date, $slugSource, $items);
        $nowIso = date('c');

        if ($mode === 'article') {
            $manifestJson = isset($_POST['blocks_manifest']) ? (string)$_POST['blocks_manifest'] : '[]';
            $coverRef = isset($_POST['cover_ref']) ? (string)$_POST['cover_ref'] : '';
            $fileKeys = isset($_POST['block_file_keys']) && is_array($_POST['block_file_keys'])
                ? $_POST['block_file_keys']
                : [];
            $built = vsp_process_article_blocks($slug, $title, $manifestJson, $coverRef, [], $fileKeys);
            if (isset($built['error'])) {
                vsp_delete_news_folder($slug);
                return ['status' => 400, 'body' => ['ok' => false, 'error' => $built['error']]];
            }

            $excerpt = $excerptInput !== '' ? $excerptInput : vsp_make_excerpt($built['combined_html']);
            $newItem = [
                'id' => $slug,
                'slug' => $slug,
                'mode' => 'article',
                'date' => $date,
                'title' => $title,
                'excerpt' => $excerpt,
                'content_html' => $built['combined_html'],
                'cover' => $built['cover'],
                'images' => $built['images'],
                'blocks' => $built['blocks'],
                'status' => $status,
                'created_at' => $nowIso,
                'updated_at' => $nowIso,
            ];
        } else {
            $contentRaw = isset($_POST['content_html']) ? (string)$_POST['content_html'] : '';
            $files = vsp_normalize_files_array('images');
            if (count($files) === 0) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Додайте хоча б одне зображення для новини.']];
            }
            if (count($files) > (int)$cfg['max_images_per_news']) {
                return [
                    'status' => 400,
                    'body' => [
                        'ok' => false,
                        'error' => 'Забагато фото за один раз (максимум ' . (int)$cfg['max_images_per_news'] . ').',
                    ],
                ];
            }

            $processedImages = [];
            $index = 1;
            foreach ($files as $file) {
                $baseName = $index === 1 ? $slug : ($slug . '_' . $index);
                // Прев'ю thumb_* генеруємо лише для 1-го фото (обкладинки у стрічці)
                $res = vsp_process_uploaded_image($file, $slug, $baseName, $index === 1);
                if (isset($res['error'])) {
                    vsp_delete_news_folder($slug);
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Файл «' . $file['name'] . '»: ' . $res['error']]];
                }
                $processedImages[] = [
                    'url' => $res['url'],
                    'thumb' => $res['thumb'],
                    'alt' => $title !== '' ? $title : 'Новина',
                    'width' => $res['width'],
                    'height' => $res['height'],
                ];
                $index++;
            }

            $contentHtml = vsp_sanitize_html($contentRaw);
            $excerpt = $excerptInput !== '' ? $excerptInput : vsp_make_excerpt($contentHtml);

            $newItem = [
                'id' => $slug,
                'slug' => $slug,
                'mode' => 'photos',
                'date' => $date,
                'title' => $title,
                'excerpt' => $excerpt,
                'content_html' => $contentHtml,
                'cover' => $processedImages[0],
                'images' => $processedImages,
                'blocks' => [],
                'status' => $status,
                'created_at' => $nowIso,
                'updated_at' => $nowIso,
            ];
        }

        array_unshift($items, $newItem);
        if (!vsp_write_news_store($items)) {
            vsp_delete_news_folder($slug);
            return ['status' => 500, 'body' => ['ok' => false, 'error' => 'Не вдалося зберегти data/news.json. Перевірте права на запис.']];
        }

        return [
            'status' => 201,
            'body' => [
                'ok' => true,
                'item' => $newItem,
                'url' => '/news-item.php?id=' . rawurlencode($slug),
            ],
        ];
    });

    vsp_json_response($result['body'], $result['status']);
}

// Редагування існуючої новини (під ексклюзивним блокуванням flock)
if ($action === 'update' && $method === 'POST') {
    $cfg = vsp_load_config();
    $id = isset($_POST['id']) ? trim((string)$_POST['id']) : '';
    $mode = (isset($_POST['mode']) && $_POST['mode'] === 'article') ? 'article' : 'photos';
    $excerptInput = isset($_POST['excerpt']) ? trim((string)$_POST['excerpt']) : '';
    $status = (isset($_POST['status']) && $_POST['status'] === 'draft') ? 'draft' : 'published';

    $result = vsp_with_news_lock(function () use ($cfg, $id, $mode, $excerptInput, $status) {
        $store = vsp_read_news_store();
        $items = $store['items'];

        $foundIndex = -1;
        foreach ($items as $idx => $item) {
            if ((string)($item['id'] ?? '') === $id) {
                $foundIndex = $idx;
                break;
            }
        }

        if ($foundIndex === -1) {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Новину не знайдено.']];
        }

        $current = $items[$foundIndex];
        $slug = (string)$current['slug'];

        $date = isset($_POST['date']) ? trim((string)$_POST['date']) : (string)$current['date'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = (string)$current['date'];
        }

        $title = isset($_POST['title']) ? trim((string)$_POST['title']) : (string)($current['title'] ?? '');
        $existingByUrl = vsp_collect_item_images_map($current);
        $keptLookup = [];

        if ($mode === 'article') {
            $manifestJson = isset($_POST['blocks_manifest']) ? (string)$_POST['blocks_manifest'] : '[]';
            $coverRef = isset($_POST['cover_ref']) ? (string)$_POST['cover_ref'] : '';
            $fileKeys = isset($_POST['block_file_keys']) && is_array($_POST['block_file_keys'])
                ? $_POST['block_file_keys']
                : [];
            $built = vsp_process_article_blocks($slug, $title, $manifestJson, $coverRef, $existingByUrl, $fileKeys);
            if (isset($built['error'])) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => $built['error']]];
            }

            $keptLookup = $built['kept_urls'];
            $excerpt = $excerptInput !== '' ? $excerptInput : vsp_make_excerpt($built['combined_html']);

            $updatedItem = [
                'id' => $current['id'],
                'slug' => $slug,
                'mode' => 'article',
                'date' => $date,
                'title' => $title,
                'excerpt' => $excerpt,
                'content_html' => $built['combined_html'],
                'cover' => $built['cover'],
                'images' => $built['images'],
                'blocks' => $built['blocks'],
                'status' => $status,
                'created_at' => $current['created_at'] ?? date('c'),
                'updated_at' => date('c'),
            ];
        } else {
            $contentRaw = isset($_POST['content_html']) ? (string)$_POST['content_html'] : '';
            $keepUrlsJson = isset($_POST['keep_images']) ? (string)$_POST['keep_images'] : '[]';
            $keepUrls = json_decode($keepUrlsJson, true);
            if (!is_array($keepUrls)) {
                $keepUrls = [];
            }

            $finalImages = [];
            foreach ($keepUrls as $u) {
                $u = (string)$u;
                if (isset($existingByUrl[$u])) {
                    $imgObj = $existingByUrl[$u];
                    $imgObj['alt'] = $title !== '' ? $title : 'Новина';
                    $finalImages[] = $imgObj;
                    $keptLookup[$u] = true;
                }
            }

            $newFiles = vsp_normalize_files_array('images');
            if ((count($finalImages) + count($newFiles)) === 0) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'У новині має залишитись хоча б одне зображення.']];
            }
            if ((count($finalImages) + count($newFiles)) > (int)$cfg['max_images_per_news']) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Перевищено максимум фото на одну новину.']];
            }

            $uploadedNow = [];
            $seq = count($finalImages) + 1;
            foreach ($newFiles as $file) {
                $baseName = $slug . '_' . $seq . '_' . substr(md5(uniqid('', true)), 0, 4);
                $res = vsp_process_uploaded_image($file, $slug, $baseName, false);
                if (isset($res['error'])) {
                    foreach ($uploadedNow as $uImg) {
                        vsp_delete_image_files($slug, $uImg);
                    }
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Файл «' . $file['name'] . '»: ' . $res['error']]];
                }
                $imgObj = [
                    'url' => $res['url'],
                    'thumb' => $res['thumb'],
                    'alt' => $title !== '' ? $title : 'Новина',
                    'width' => $res['width'],
                    'height' => $res['height'],
                ];
                $finalImages[] = $imgObj;
                $uploadedNow[] = $imgObj;
                $seq++;
            }

            $orderJson = isset($_POST['image_order']) ? (string)$_POST['image_order'] : '';
            if ($orderJson !== '') {
                $orderList = json_decode($orderJson, true);
                if (is_array($orderList) && count($orderList) === count($finalImages)) {
                    $reordered = [];
                    foreach ($orderList as $token) {
                        $token = (string)$token;
                        if (strpos($token, 'existing:') === 0) {
                            $u = substr($token, 9);
                            if (isset($existingByUrl[$u]) && isset($keptLookup[$u])) {
                                $imgObj = $existingByUrl[$u];
                                $imgObj['alt'] = $title !== '' ? $title : 'Новина';
                                $reordered[] = $imgObj;
                            }
                        } elseif (strpos($token, 'new:') === 0) {
                            $ni = (int)substr($token, 4);
                            if (isset($uploadedNow[$ni])) {
                                $reordered[] = $uploadedNow[$ni];
                            }
                        }
                    }
                    if (count($reordered) === count($finalImages)) {
                        $finalImages = $reordered;
                    }
                }
            }

            // Гарантуємо наявність прев'ю thumb_* для актуальної обкладинки (першого фото після перестановки)
            if (!empty($finalImages[0])) {
                $finalImages[0] = vsp_ensure_image_thumb($slug, $finalImages[0]);
            }

            $contentHtml = vsp_sanitize_html($contentRaw);
            $excerpt = $excerptInput !== '' ? $excerptInput : vsp_make_excerpt($contentHtml);

            $updatedItem = [
                'id' => $current['id'],
                'slug' => $slug,
                'mode' => 'photos',
                'date' => $date,
                'title' => $title,
                'excerpt' => $excerpt,
                'content_html' => $contentHtml,
                'cover' => $finalImages[0],
                'images' => $finalImages,
                'blocks' => [],
                'status' => $status,
                'created_at' => $current['created_at'] ?? date('c'),
                'updated_at' => date('c'),
            ];
        }

        $items[$foundIndex] = $updatedItem;
        if (!vsp_write_news_store($items)) {
            return ['status' => 500, 'body' => ['ok' => false, 'error' => 'Помилка збереження змін.']];
        }

        // Видаляємо з диска лише ті старі фото, які більше не використовуються
        foreach ($existingByUrl as $u => $imgObj) {
            if (!isset($keptLookup[$u])) {
                vsp_delete_image_files($slug, $imgObj);
            }
        }

        return [
            'status' => 200,
            'body' => [
                'ok' => true,
                'item' => $updatedItem,
                'url' => '/news-item.php?id=' . rawurlencode($slug),
            ],
        ];
    });

    vsp_json_response($result['body'], $result['status']);
}

// Швидке перемикання статусу (під ексклюзивним блокуванням flock)
if ($action === 'toggle_status' && $method === 'POST') {
    $input = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    $id = isset($input['id']) ? trim((string)$input['id']) : '';

    $result = vsp_with_news_lock(function () use ($id) {
        $store = vsp_read_news_store();
        $items = $store['items'];
        $updated = null;

        foreach ($items as $idx => $item) {
            if ((string)($item['id'] ?? '') === $id) {
                $newStatus = (($item['status'] ?? 'published') === 'draft') ? 'published' : 'draft';
                $items[$idx]['status'] = $newStatus;
                $items[$idx]['updated_at'] = date('c');
                $updated = $items[$idx];
                break;
            }
        }

        if ($updated === null) {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Новину не знайдено.']];
        }

        if (!vsp_write_news_store($items)) {
            return ['status' => 500, 'body' => ['ok' => false, 'error' => 'Не вдалося оновити статус.']];
        }

        return ['status' => 200, 'body' => ['ok' => true, 'item' => $updated]];
    });

    vsp_json_response($result['body'], $result['status']);
}

// Видалення новини (під ексклюзивним блокуванням flock)
if ($action === 'delete' && $method === 'POST') {
    $input = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    $id = isset($input['id']) ? trim((string)$input['id']) : '';

    $result = vsp_with_news_lock(function () use ($id) {
        $store = vsp_read_news_store();
        $items = $store['items'];
        $deleted = null;
        $remaining = [];

        foreach ($items as $item) {
            if ((string)($item['id'] ?? '') === $id) {
                $deleted = $item;
            } else {
                $remaining[] = $item;
            }
        }

        if ($deleted === null) {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Новину не знайдено.']];
        }

        if (!vsp_write_news_store($remaining)) {
            return ['status' => 500, 'body' => ['ok' => false, 'error' => 'Не вдалося зберегти оновлений список.']];
        }

        if (!empty($deleted['slug'])) {
            vsp_delete_news_folder((string)$deleted['slug']);
        }

        return ['status' => 200, 'body' => ['ok' => true, 'deleted_id' => $id]];
    });

    vsp_json_response($result['body'], $result['status']);
}

// Зміна пароля адміністратора
if ($action === 'change_password' && $method === 'POST') {
    $input = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $currentPass = isset($input['current_password']) ? (string)$input['current_password'] : '';
    $newUser = isset($input['new_username']) ? trim((string)$input['new_username']) : '';
    $newPass = isset($input['new_password']) ? (string)$input['new_password'] : '';

    $cfg = vsp_load_config();
    if (!password_verify($currentPass, (string)$cfg['admin_password_hash'])) {
        vsp_json_response(['ok' => false, 'error' => 'Поточний пароль введено невірно.'], 400);
    }

    if (strlen($newPass) < 8) {
        vsp_json_response(['ok' => false, 'error' => 'Новий пароль має містити щонайменше 8 символів.'], 400);
    }

    if ($newUser !== '') {
        if (!preg_match('/^[A-Za-z0-9_\-\.]{3,32}$/', $newUser)) {
            vsp_json_response(['ok' => false, 'error' => 'Логін має містити 3–32 символи (латиниця, цифри, _ або -).'], 400);
        }
        $cfg['admin_user'] = $newUser;
        $_SESSION['vsp_user'] = $newUser;
    }

    $cfg['admin_password_hash'] = password_hash($newPass, PASSWORD_BCRYPT);
    if (!vsp_save_config_file($cfg)) {
        vsp_json_response(['ok' => false, 'error' => 'Не вдалося оновити config.php.'], 500);
    }

    session_regenerate_id(true);
    vsp_json_response(['ok' => true, 'user' => $cfg['admin_user']]);
}

vsp_json_response(['ok' => false, 'error' => 'Невідома дія API.'], 404);
