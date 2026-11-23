<?php
/**
 * Спільне ядро системи новин ВСП «НФК ЗВО «ПДУ».
 * Розташоване в /includes/, щоб сторінка news-item.php не залежала від назви папки адмінки.
 * Сумісне з PHP 7.4+ та PHP 8.x (без залежностей і без бази даних).
 */

if (!defined('VSP_ADMIN_INIT')) {
    http_response_code(403);
    exit('Forbidden');
}

// Встановлюємо часову зону (сумісно з PHP 7.4 і PHP 8.2+)
$vsp_tz = in_array('Europe/Kyiv', timezone_identifiers_list(), true) ? 'Europe/Kyiv' : 'Europe/Kiev';
date_default_timezone_set($vsp_tz);

/**
 * Повертає ключові шляхи проєкту відносно кореня сайту (dirname(__DIR__)).
 * Якщо викликано з адмінки, VSP_ADMIN_DIR задає її реальну папку (напр., /admin/ або /nfc-panel/).
 */
function vsp_paths()
{
    $rootDir = dirname(__DIR__);
    $adminDir = defined('VSP_ADMIN_DIR') ? (string)VSP_ADMIN_DIR : null;
    $dataDir = $rootDir . DIRECTORY_SEPARATOR . 'data';
    $backupsDir = $dataDir . DIRECTORY_SEPARATOR . 'backups';
    $uploadsDir = $rootDir . DIRECTORY_SEPARATOR . 'image' . DIRECTORY_SEPARATOR . 'news';

    return [
        'admin_dir' => $adminDir,
        'root_dir' => $rootDir,
        'data_dir' => $dataDir,
        'backups_dir' => $backupsDir,
        'news_json' => $dataDir . DIRECTORY_SEPARATOR . 'news.json',
        'news_lock' => $dataDir . DIRECTORY_SEPARATOR . 'news.lock',
        'news_backup' => $dataDir . DIRECTORY_SEPARATOR . 'news.backup.json',
        'attempts_json' => $dataDir . DIRECTORY_SEPARATOR . 'login_attempts.json',
        'attempts_lock' => $dataDir . DIRECTORY_SEPARATOR . 'login_attempts.lock',
        'uploads_dir' => $uploadsDir,
        'uploads_url' => '/image/news',
        'config_file' => $adminDir !== null ? ($adminDir . DIRECTORY_SEPARATOR . 'config.php') : null,
        'config_example' => $adminDir !== null ? ($adminDir . DIRECTORY_SEPARATOR . 'config.example.php') : null,
    ];
}

/**
 * Завантажує конфігурацію (в публічній частині без VSP_ADMIN_DIR повертає безпечні значення за замовчуванням).
 */
function vsp_load_config()
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }

    $paths = vsp_paths();
    $defaults = ($paths['config_example'] !== null && is_file($paths['config_example']))
        ? require $paths['config_example']
        : [];
    $custom = ($paths['config_file'] !== null && is_file($paths['config_file']))
        ? require $paths['config_file']
        : [];

    if (!is_array($defaults)) {
        $defaults = [];
    }
    if (!is_array($custom)) {
        $custom = [];
    }

    $cfg = array_merge([
        'admin_user' => 'admin',
        'admin_password_hash' => '',
        'session_lifetime' => 7200,
        'max_login_attempts' => 5,
        'lockout_seconds' => 900,
        'max_image_width' => 1920,
        'max_image_height' => 2400,
        'jpeg_quality' => 86,
        'thumb_width' => 820,
        'thumb_quality' => 82,
        'max_upload_mb' => 15,
        'max_images_per_news' => 20,
        'max_megapixels' => 40,
        'max_backups' => 15,
        'site_name' => 'Новоушицький фаховий коледж',
        'site_url' => 'https://ntpu.org.ua',
    ], $defaults, $custom);

    return $cfg;
}

/**
 * Конвертує значення з php.ini (напр. "64M", "256M", "1G", "512K") у байти.
 * Повертає -1 для необмеженого значення (-1).
 */
function vsp_ini_bytes($val)
{
    $val = trim((string)$val);
    if ($val === '' || $val === '-1') {
        return -1;
    }
    $num = (float)$val;
    $unit = strtolower(substr($val, -1));
    if ($unit === 'g') {
        return (int)round($num * 1024 * 1024 * 1024);
    }
    if ($unit === 'm') {
        return (int)round($num * 1024 * 1024);
    }
    if ($unit === 'k') {
        return (int)round($num * 1024);
    }
    return (int)round($num);
}

/**
 * Перевіряє, чи перевищив POST-запит серверний ліміт post_max_size (коли PHP тихо очищає $_POST та $_FILES).
 */
function vsp_check_post_size_exceeded()
{
    $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string)$_SERVER['REQUEST_METHOD']) : 'GET';
    if ($method !== 'POST') {
        return null;
    }

    $contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
    if ($contentLength <= 0) {
        return null;
    }

    $postMaxStr = (string)ini_get('post_max_size');
    $postMaxBytes = vsp_ini_bytes($postMaxStr);

    if ($postMaxBytes > 0 && $contentLength > $postMaxBytes) {
        $limitMb = round($postMaxBytes / (1024 * 1024), 1);
        $sentMb = round($contentLength / (1024 * 1024), 1);
        return "Загальний розмір завантаження ({$sentMb} МБ) перевищує ліміт сервера ({$limitMb} МБ). Завантажте менше фото за один раз або зменшіть їхній розмір.";
    }

    return null;
}

/**
 * Гарантує наявність службових директорій і захисних .htaccess.
 */
function vsp_ensure_directories()
{
    $paths = vsp_paths();

    foreach ([$paths['data_dir'], $paths['backups_dir'], $paths['uploads_dir']] as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
    }

    $denyRule = "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n";

    foreach ([$paths['data_dir'], $paths['backups_dir']] as $privDir) {
        $ht = $privDir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, $denyRule);
        }
    }

    $imgHtaccess = $paths['uploads_dir'] . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($imgHtaccess)) {
        @file_put_contents(
            $imgHtaccess,
            "Options -Indexes -ExecCGI\n<IfModule mod_php7.c>\n  php_flag engine off\n</IfModule>\n<IfModule mod_php.c>\n  php_flag engine off\n</IfModule>\n<FilesMatch \"\\.(php|phtml|php3|php4|php5|php7|php8|phar|pl|py|jsp|asp|sh|cgi)$\">\n  <IfModule mod_authz_core.c>\n    Require all denied\n  </IfModule>\n  <IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n  </IfModule>\n</FilesMatch>\n"
        );
    }
}

/**
 * Перевіряє, чи запит прийшов по HTTPS.
 */
function vsp_is_https()
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    if (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
        return true;
    }
    return false;
}

/**
 * Безпечний запуск PHP-сесії.
 */
function vsp_start_session()
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $cfg = vsp_load_config();
    $lifetime = (int)$cfg['session_lifetime'];

    session_name('VSP_NEWS_ADM');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => vsp_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    // Таймаут неактивності
    if (!empty($_SESSION['vsp_auth'])) {
        $last = isset($_SESSION['vsp_last_activity']) ? (int)$_SESSION['vsp_last_activity'] : 0;
        if ($last > 0 && (time() - $last) > $lifetime) {
            vsp_logout_session();
            return;
        }
        $_SESSION['vsp_last_activity'] = time();
    }

    if (empty($_SESSION['vsp_csrf'])) {
        $_SESSION['vsp_csrf'] = bin2hex(random_bytes(32));
    }
}

function vsp_is_authenticated()
{
    return !empty($_SESSION['vsp_auth']) && $_SESSION['vsp_auth'] === true;
}

function vsp_logout_session()
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => 'Lax',
        ]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function vsp_csrf_token()
{
    if (empty($_SESSION['vsp_csrf'])) {
        $_SESSION['vsp_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['vsp_csrf'];
}

function vsp_verify_csrf($token)
{
    if (empty($_SESSION['vsp_csrf']) || !is_string($token) || $token === '') {
        return false;
    }
    return hash_equals($_SESSION['vsp_csrf'], $token);
}

/**
 * Отримує IP клієнта для захисту від підбору пароля.
 */
function vsp_client_ip()
{
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '127.0.0.1';
    return preg_replace('/[^0-9a-fA-F:\.]/', '', $ip);
}

/**
 * Виконує callback під ексклюзивним файловим блокуванням (flock LOCK_EX).
 */
function vsp_with_file_lock($lockPath, $callback)
{
    vsp_ensure_directories();
    $fp = @fopen($lockPath, 'c+');
    if ($fp === false) {
        return $callback();
    }

    $locked = @flock($fp, LOCK_EX);
    try {
        return $callback();
    } finally {
        if ($locked) {
            @flock($fp, LOCK_UN);
        }
        @fclose($fp);
    }
}

/**
 * Виконує операцію читання-зміни-запису news.json під ексклюзивним блокуванням.
 */
function vsp_with_news_lock($callback)
{
    $paths = vsp_paths();
    return vsp_with_file_lock($paths['news_lock'], $callback);
}

/**
 * Перевірка ліміту невдалих спроб входу.
 */
function vsp_check_rate_limit()
{
    vsp_ensure_directories();
    $paths = vsp_paths();
    $ip = vsp_client_ip();

    $data = [];
    if (is_file($paths['attempts_json'])) {
        $raw = @file_get_contents($paths['attempts_json']);
        $decoded = json_decode((string)$raw, true);
        if (is_array($decoded)) {
            $data = $decoded;
        }
    }

    $now = time();
    if (!isset($data[$ip]) || !is_array($data[$ip])) {
        return ['blocked' => false, 'remaining_seconds' => 0, 'attempts' => 0];
    }

    $rec = $data[$ip];
    $lockedUntil = isset($rec['locked_until']) ? (int)$rec['locked_until'] : 0;
    if ($lockedUntil > $now) {
        return [
            'blocked' => true,
            'remaining_seconds' => $lockedUntil - $now,
            'attempts' => isset($rec['count']) ? (int)$rec['count'] : 0,
        ];
    }

    return ['blocked' => false, 'remaining_seconds' => 0, 'attempts' => isset($rec['count']) ? (int)$rec['count'] : 0];
}

function vsp_record_login_failure()
{
    $cfg = vsp_load_config();
    $paths = vsp_paths();
    $ip = vsp_client_ip();

    vsp_with_file_lock($paths['attempts_lock'], function () use ($cfg, $paths, $ip) {
        $now = time();
        $data = [];
        if (is_file($paths['attempts_json'])) {
            $raw = @file_get_contents($paths['attempts_json']);
            $decoded = json_decode((string)$raw, true);
            if (is_array($decoded)) {
                $data = $decoded;
            }
        }

        // Очищаємо застарілі записи (старші за 1 добу)
        foreach ($data as $k => $v) {
            $lastTime = isset($v['last']) ? (int)$v['last'] : 0;
            if (($now - $lastTime) > 86400) {
                unset($data[$k]);
            }
        }

        $count = isset($data[$ip]['count']) ? ((int)$data[$ip]['count'] + 1) : 1;
        $lockedUntil = 0;
        if ($count >= (int)$cfg['max_login_attempts']) {
            $lockedUntil = $now + (int)$cfg['lockout_seconds'];
        }

        $data[$ip] = [
            'count' => $count,
            'last' => $now,
            'locked_until' => $lockedUntil,
        ];

        @file_put_contents($paths['attempts_json'], json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
    });
}

function vsp_clear_login_failures()
{
    $paths = vsp_paths();
    $ip = vsp_client_ip();
    if (!is_file($paths['attempts_json'])) {
        return;
    }

    vsp_with_file_lock($paths['attempts_lock'], function () use ($paths, $ip) {
        $raw = @file_get_contents($paths['attempts_json']);
        $data = json_decode((string)$raw, true);
        if (is_array($data) && isset($data[$ip])) {
            unset($data[$ip]);
            @file_put_contents($paths['attempts_json'], json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
        }
    });
}

/**
 * Транслітерація українського тексту в чистий ASCII slug (DD_MM_YY_nazva).
 */
function vsp_transliterate($text)
{
    $text = trim((string)$text);
    if ($text === '') {
        return '';
    }

    $map = [
        'А' => 'A', 'Б' => 'B', 'В' => 'V', 'Г' => 'H', 'Ґ' => 'G', 'Д' => 'D',
        'Е' => 'E', 'Є' => 'Ye', 'Ж' => 'Zh', 'З' => 'Z', 'И' => 'Y', 'І' => 'I',
        'Ї' => 'Yi', 'Й' => 'Y', 'К' => 'K', 'Л' => 'L', 'М' => 'M', 'Н' => 'N',
        'О' => 'O', 'П' => 'P', 'Р' => 'R', 'С' => 'S', 'Т' => 'T', 'У' => 'U',
        'Ф' => 'F', 'Х' => 'Kh', 'Ц' => 'Ts', 'Ч' => 'Ch', 'Ш' => 'Sh', 'Щ' => 'Shch',
        'Ю' => 'Yu', 'Я' => 'Ya', 'Ь' => '', 'Ъ' => '', 'Ы' => 'Y', 'Э' => 'E', 'Ё' => 'Yo',
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'h', 'ґ' => 'g', 'д' => 'd',
        'е' => 'e', 'є' => 'ye', 'ж' => 'zh', 'з' => 'z', 'и' => 'y', 'і' => 'i',
        'ї' => 'yi', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n',
        'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
        'ф' => 'f', 'х' => 'kh', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'shch',
        'ю' => 'yu', 'я' => 'ya', 'ь' => '', 'ъ' => '', 'ы' => 'y', 'э' => 'e', 'ё' => 'yo',
        "'" => '', '’' => '', '`' => '', '«' => '', '»' => '', '"' => '',
    ];

    $result = strtr($text, $map);
    $result = preg_replace('/[^A-Za-z0-9]+/', '_', $result);
    $result = preg_replace('/_+/', '_', (string)$result);
    $result = trim((string)$result, '_');

    if (strlen($result) > 64) {
        $result = rtrim(substr($result, 0, 64), '_');
    }

    return $result;
}

/**
 * Генерує унікальний slug у форматі DD_MM_YY_translit_name.
 */
function vsp_generate_unique_slug($dateStr, $nameInput, $existingItems)
{
    $ts = strtotime((string)$dateStr);
    if ($ts === false) {
        $ts = time();
    }
    $datePrefix = date('d_m_y', $ts);

    $cleanName = vsp_transliterate($nameInput);

    // Якщо користувач уже сам ввів дату на початку (напр. 23_11_26_den_studenta), не дублюємо її
    if ($cleanName !== '' && preg_match('/^\d{2}_\d{2}_\d{2,4}_/', $cleanName)) {
        $baseSlug = $cleanName;
    } elseif ($cleanName !== '') {
        $baseSlug = $datePrefix . '_' . $cleanName;
    } else {
        $baseSlug = $datePrefix . '_novyna';
    }

    $existingSlugs = [];
    foreach ($existingItems as $item) {
        if (isset($item['slug'])) {
            $existingSlugs[strtolower((string)$item['slug'])] = true;
        }
    }

    $paths = vsp_paths();
    $slug = $baseSlug;
    $counter = 2;
    while (
        isset($existingSlugs[strtolower($slug)]) ||
        is_dir($paths['uploads_dir'] . DIRECTORY_SEPARATOR . $slug)
    ) {
        $slug = $baseSlug . '_' . $counter;
        $counter++;
    }

    return $slug;
}

/**
 * Читає сховище новин data/news.json.
 */
function vsp_read_news_store()
{
    vsp_ensure_directories();
    $paths = vsp_paths();

    if (!is_file($paths['news_json'])) {
        return ['version' => 1, 'updated_at' => date('c'), 'items' => []];
    }

    $raw = @file_get_contents($paths['news_json']);
    if ($raw === false || trim($raw) === '') {
        return ['version' => 1, 'updated_at' => date('c'), 'items' => []];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || !isset($decoded['items']) || !is_array($decoded['items'])) {
        return ['version' => 1, 'updated_at' => date('c'), 'items' => []];
    }

    return $decoded;
}

/**
 * Сортує новини: найновіші зверху (за датою, далі за часом створення).
 */
function vsp_sort_news_items(&$items)
{
    usort($items, function ($a, $b) {
        $dateA = isset($a['date']) ? (string)$a['date'] : '';
        $dateB = isset($b['date']) ? (string)$b['date'] : '';
        if ($dateA !== $dateB) {
            return strcmp($dateB, $dateA);
        }
        $createdA = isset($a['created_at']) ? (string)$a['created_at'] : '';
        $createdB = isset($b['created_at']) ? (string)$b['created_at'] : '';
        return strcmp($createdB, $createdA);
    });
}

/**
 * Створює іменовану резервну копію в data/backups/ та автоматично залишає останні N копій.
 */
function vsp_rotate_news_backups()
{
    $paths = vsp_paths();
    if (!is_file($paths['news_json'])) {
        return;
    }

    // Оновлюємо швидку останню копію (зворотна сумісність)
    @copy($paths['news_json'], $paths['news_backup']);

    // Зберігаємо історичну копію з міткою часу в data/backups/
    $cfg = vsp_load_config();
    $maxBackups = max(1, (int)($cfg['max_backups'] ?? 15));
    $stamp = date('Y-m-d_H-i-s') . '_' . substr(md5(uniqid('', true)), 0, 4);
    $dest = $paths['backups_dir'] . DIRECTORY_SEPARATOR . 'news_' . $stamp . '.json';
    @copy($paths['news_json'], $dest);

    $files = @glob($paths['backups_dir'] . DIRECTORY_SEPARATOR . 'news_*.json');
    if (is_array($files) && count($files) > $maxBackups) {
        sort($files, SORT_STRING);
        $toRemove = array_slice($files, 0, count($files) - $maxBackups);
        foreach ($toRemove as $old) {
            @unlink($old);
        }
    }
}

/**
 * Повертає кількість збережених історичних копій у data/backups/.
 */
function vsp_count_backups()
{
    $paths = vsp_paths();
    if (!is_dir($paths['backups_dir'])) {
        return 0;
    }
    $files = @glob($paths['backups_dir'] . DIRECTORY_SEPARATOR . 'news_*.json');
    return is_array($files) ? count($files) : 0;
}

/**
 * Атомарно зберігає data/news.json із ротацією резервних копій у data/backups/.
 */
function vsp_write_news_store($items)
{
    vsp_ensure_directories();
    $paths = vsp_paths();

    vsp_sort_news_items($items);
    vsp_rotate_news_backups();

    $payload = [
        'version' => 1,
        'updated_at' => date('c'),
        'items' => array_values($items),
    ];

    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }

    $tmpFile = $paths['news_json'] . '.tmp.' . uniqid('', true);
    if (@file_put_contents($tmpFile, $json, LOCK_EX) === false) {
        return false;
    }

    if (!@rename($tmpFile, $paths['news_json'])) {
        // Fallback для Windows, якщо rename поверх існуючого файлу дає збій
        $ok = @file_put_contents($paths['news_json'], $json, LOCK_EX) !== false;
        @unlink($tmpFile);
        return $ok;
    }

    return true;
}

/**
 * Безпечна очистка HTML-тексту статті (захист від XSS).
 */
function vsp_sanitize_html($html)
{
    $html = trim((string)$html);
    if ($html === '') {
        return '';
    }

    // Якщо немає жодних HTML-тегів — конвертуємо переноси рядків в абзаци
    if (strpos($html, '<') === false) {
        $paragraphs = preg_split("/\r?\n\s*\r?\n/", $html);
        $out = [];
        foreach ($paragraphs as $p) {
            $p = trim($p);
            if ($p !== '') {
                $out[] = '<p>' . nl2br(htmlspecialchars($p, ENT_QUOTES, 'UTF-8')) . '</p>';
            }
        }
        return implode("\n", $out);
    }

    $allowedTags = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'h2', 'h3', 'blockquote', 'a'];

    if (!class_exists('DOMDocument')) {
        $tagList = '<' . implode('><', $allowedTags) . '>';
        return strip_tags($html, $tagList);
    }

    $dom = new DOMDocument();
    $prevUseErrors = libxml_use_internal_errors(true);
    $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>';
    $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($prevUseErrors);

    $body = $dom->getElementsByTagName('body')->item(0);
    if (!$body) {
        return '';
    }

    $cleanNode = function ($node) use (&$cleanNode, $allowedTags, $dom) {
        $children = [];
        foreach ($node->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE) {
                $tag = strtolower($child->nodeName);

                // Конвертуємо div у p для охайності
                if ($tag === 'div') {
                    $p = $dom->createElement('p');
                    while ($child->firstChild) {
                        $p->appendChild($child->firstChild);
                    }
                    $node->replaceChild($p, $child);
                    $cleanNode($p);
                    continue;
                }

                // Видаляємо небезпечні теги разом із вмістом
                if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'svg'], true)) {
                    $node->removeChild($child);
                    continue;
                }

                // Якщо тег не дозволений — залишаємо лише його текст/дочірні вузли
                if (!in_array($tag, $allowedTags, true)) {
                    $cleanNode($child);
                    while ($child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);
                    continue;
                }

                // Очищаємо всі атрибути, крім безпечного href у <a>
                if ($child->hasAttributes()) {
                    $attrs = [];
                    foreach ($child->attributes as $attr) {
                        $attrs[] = $attr->name;
                    }
                    $safeHref = null;
                    if ($tag === 'a' && $child->hasAttribute('href')) {
                        $href = trim((string)$child->getAttribute('href'));
                        if (preg_match('#^(https?://|mailto:|tel:|/)#i', $href)) {
                            $safeHref = $href;
                        }
                    }
                    foreach ($attrs as $attrName) {
                        $child->removeAttribute($attrName);
                    }
                    if ($safeHref !== null) {
                        $child->setAttribute('href', $safeHref);
                        if (strpos($safeHref, 'http') === 0) {
                            $child->setAttribute('target', '_blank');
                            $child->setAttribute('rel', 'noopener noreferrer');
                        }
                    }
                }

                $cleanNode($child);
            } elseif ($child->nodeType === XML_COMMENT_NODE) {
                $node->removeChild($child);
            }
        }
    };

    $cleanNode($body);

    // Прибираємо порожні абзаци <p></p> або <p><br></p>, що могли лишитись після редагування
    $pList = [];
    foreach ($body->getElementsByTagName('p') as $pEl) {
        $pList[] = $pEl;
    }
    foreach ($pList as $pEl) {
        $txt = trim(preg_replace('/\x{00A0}|\s+/u', '', (string)$pEl->textContent));
        if ($txt === '' && $pEl->parentNode) {
            $pEl->parentNode->removeChild($pEl);
        }
    }

    $result = '';
    foreach ($body->childNodes as $child) {
        $result .= $dom->saveHTML($child);
    }

    $plainCheck = trim(preg_replace('/\s+/u', ' ', strip_tags($result)));
    if ($plainCheck === '') {
        return '';
    }

    return trim($result);
}

/**
 * Генерує короткий опис (excerpt) із HTML-тексту.
 */
function vsp_make_excerpt($html, $maxLen = 190)
{
    $spaced = preg_replace('#<(br\s*/?|/(p|h1|h2|h3|h4|li|div|blockquote))>#i', ' ', (string)$html);
    $text = html_entity_decode(strip_tags((string)$spaced), ENT_QUOTES, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', $text));
    if ($text === '') {
        return '';
    }
    if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > $maxLen) {
        return rtrim(mb_substr($text, 0, $maxLen - 1, 'UTF-8')) . '…';
    }
    if (!function_exists('mb_strlen') && strlen($text) > $maxLen) {
        return rtrim(substr($text, 0, $maxLen - 1)) . '...';
    }
    return $text;
}

/**
 * Обробляє завантажене зображення: перевіряє тип і піксельний ліміт (захист від OOM),
 * виправляє EXIF-орієнтацію зі звільненням пам'яті, перекодовує через GD і створює прев'ю.
 */
function vsp_process_uploaded_image($fileInfo, $slug, $fileBaseName, $createThumb = true)
{
    $cfg = vsp_load_config();
    $paths = vsp_paths();

    if (!isset($fileInfo['error']) || (int)$fileInfo['error'] !== UPLOAD_ERR_OK) {
        $errCode = (int)($fileInfo['error'] ?? -1);
        if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
            return ['error' => 'Файл перевищує дозволений сервером розмір (' . ini_get('upload_max_filesize') . ').'];
        }
        return ['error' => 'Помилка завантаження файлу (код ' . $errCode . ').'];
    }

    $tmpPath = (string)$fileInfo['tmp_name'];
    if (!is_uploaded_file($tmpPath) && !is_file($tmpPath)) {
        return ['error' => 'Некоректний тимчасовий файл.'];
    }

    $maxBytes = (int)$cfg['max_upload_mb'] * 1024 * 1024;
    if (isset($fileInfo['size']) && (int)$fileInfo['size'] > $maxBytes) {
        return ['error' => 'Файл занадто великий (максимум ' . (int)$cfg['max_upload_mb'] . ' МБ).'];
    }

    // Реальна перевірка типу зображення (не по розширенню!)
    $imgInfo = @getimagesize($tmpPath);
    if ($imgInfo === false || empty($imgInfo['mime'])) {
        return ['error' => 'Файл не є коректним зображенням (дозволені лише JPG, PNG, WebP).'];
    }

    $rawW = (int)($imgInfo[0] ?? 0);
    $rawH = (int)($imgInfo[1] ?? 0);
    if ($rawW <= 0 || $rawH <= 0) {
        return ['error' => 'Порожні розміри зображення.'];
    }

    // Захист пам'яті GD до декодування (запобігає OOM на фото 48–108 Мп)
    $pixels = $rawW * $rawH;
    $maxMp = max(4, (int)($cfg['max_megapixels'] ?? 40));
    if ($pixels > ($maxMp * 1000000)) {
        return ['error' => "Роздільна здатність фото ({$rawW}×{$rawH}) занадто велика (максимум {$maxMp} Мп). Зменшіть зображення перед завантаженням."];
    }

    $memLimit = vsp_ini_bytes(ini_get('memory_limit'));
    if ($memLimit > 0) {
        // Орієнтовний пік пам'яті GD: ~5 байт/піксель × 1.6 (на випадок повороту/ресайзу) + 16 МБ запасу
        $estimatedNeed = (int)round($pixels * 5 * 1.6) + (16 * 1024 * 1024);
        $available = $memLimit - memory_get_usage(true);
        if ($estimatedNeed > $available) {
            return ['error' => "Зображення ({$rawW}×{$rawH}) занадто велике для пам'яті сервера. Зменшіть його роздільну здатність перед завантаженням."];
        }
    }

    $mime = strtolower((string)$imgInfo['mime']);
    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    if (!in_array($mime, $allowedMimes, true)) {
        return ['error' => 'Непідтримуваний формат зображення: ' . $mime . '. Дозволені JPG, PNG, WebP.'];
    }

    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $detected = strtolower((string)finfo_file($finfo, $tmpPath));
            finfo_close($finfo);
            if (!in_array($detected, $allowedMimes, true)) {
                return ['error' => 'Вміст файлу не відповідає формату зображення.'];
            }
        }
    }

    if (!extension_loaded('gd')) {
        return ['error' => 'На сервері не увімкнено розширення PHP GD.'];
    }

    $src = null;
    if ($mime === 'image/jpeg') {
        $src = @imagecreatefromjpeg($tmpPath);
    } elseif ($mime === 'image/png') {
        $src = @imagecreatefrompng($tmpPath);
    } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
        $src = @imagecreatefromwebp($tmpPath);
    } elseif ($mime === 'image/gif') {
        $src = @imagecreatefromgif($tmpPath);
    }

    if (!$src) {
        return ['error' => 'Не вдалося прочитати зображення. Можливо, файл пошкоджений.'];
    }

    // Автоматичне виправлення повороту фото з телефону (EXIF Orientation) зі звільненням старого ресурсу
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($tmpPath);
        if (is_array($exif) && !empty($exif['Orientation'])) {
            $orient = (int)$exif['Orientation'];
            $angle = 0;
            if ($orient === 3) {
                $angle = 180;
            } elseif ($orient === 6) {
                $angle = -90;
            } elseif ($orient === 8) {
                $angle = 90;
            }
            if ($angle !== 0) {
                $rotated = @imagerotate($src, $angle, 0);
                if ($rotated !== false) {
                    imagedestroy($src);
                    $src = $rotated;
                }
            }
        }
    }

    $srcW = imagesx($src);
    $srcH = imagesy($src);
    if ($srcW <= 0 || $srcH <= 0) {
        imagedestroy($src);
        return ['error' => 'Порожні розміри зображення.'];
    }

    $targetDir = $paths['uploads_dir'] . DIRECTORY_SEPARATOR . $slug;
    if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true)) {
        imagedestroy($src);
        return ['error' => 'Не вдалося створити папку для картинок новини.'];
    }

    $safeBase = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string)$fileBaseName);
    if ($safeBase === '') {
        $safeBase = 'img_' . uniqid();
    }

    $mainFileName = $safeBase . '.jpg';
    $thumbFileName = 'thumb_' . $safeBase . '.jpg';

    // Захист від колізії імен при додаванні фото до існуючої новини
    $idx = 2;
    while (is_file($targetDir . DIRECTORY_SEPARATOR . $mainFileName)) {
        $mainFileName = $safeBase . '_' . $idx . '.jpg';
        $thumbFileName = 'thumb_' . $safeBase . '_' . $idx . '.jpg';
        $idx++;
    }

    $mainPath = $targetDir . DIRECTORY_SEPARATOR . $mainFileName;
    $thumbPath = $targetDir . DIRECTORY_SEPARATOR . $thumbFileName;

    // 1. Зберігаємо оптимізоване основне фото
    $savedMain = vsp_gd_save_resized_jpeg(
        $src,
        $srcW,
        $srcH,
        (int)$cfg['max_image_width'],
        (int)$cfg['max_image_height'],
        (int)$cfg['jpeg_quality'],
        $mainPath
    );

    // 2. Зберігаємо легке прев'ю лише коли потрібно (обкладинка або плитки галереї)
    $savedThumb = false;
    if ($createThumb) {
        $savedThumb = vsp_gd_save_resized_jpeg(
            $src,
            $srcW,
            $srcH,
            (int)$cfg['thumb_width'],
            (int)$cfg['thumb_width'] * 2,
            (int)$cfg['thumb_quality'],
            $thumbPath
        );
    }

    imagedestroy($src);

    if (!$savedMain) {
        return ['error' => 'Не вдалося зберегти оптимізоване зображення на диск.'];
    }

    $urlBase = $paths['uploads_url'] . '/' . rawurlencode($slug);
    return [
        'url' => $urlBase . '/' . $mainFileName,
        'thumb' => $savedThumb ? ($urlBase . '/' . $thumbFileName) : '',
        'width' => $savedMain['width'],
        'height' => $savedMain['height'],
        'size' => @filesize($mainPath) ?: 0,
    ];
}

/**
 * Гарантує наявність прев'ю thumb_* для обраної обкладинки або фото галереї.
 * Якщо прев'ю ще не створювалось (напр., фото стало обкладинкою при редагуванні), генерує його з основного файлу.
 */
function vsp_ensure_image_thumb($slug, $imageObj)
{
    if (!is_array($imageObj) || empty($imageObj['url'])) {
        return $imageObj;
    }

    $paths = vsp_paths();
    $cfg = vsp_load_config();
    $safeSlug = basename((string)$slug);
    $slugDir = $paths['uploads_dir'] . DIRECTORY_SEPARATOR . $safeSlug;
    $mainFile = basename((string)$imageObj['url']);

    // Якщо прев'ю вже існує на диску — нічого не переробляємо
    if (!empty($imageObj['thumb']) && (string)$imageObj['thumb'] !== (string)$imageObj['url']) {
        $existingThumbFile = basename((string)$imageObj['thumb']);
        if (is_file($slugDir . DIRECTORY_SEPARATOR . $existingThumbFile)) {
            return $imageObj;
        }
    }

    $mainPath = $slugDir . DIRECTORY_SEPARATOR . $mainFile;
    if (!is_file($mainPath) || !extension_loaded('gd')) {
        return $imageObj;
    }

    $src = @imagecreatefromjpeg($mainPath);
    if (!$src) {
        return $imageObj;
    }

    $srcW = imagesx($src);
    $srcH = imagesy($src);
    $thumbFile = 'thumb_' . $mainFile;
    $thumbPath = $slugDir . DIRECTORY_SEPARATOR . $thumbFile;

    $saved = false;
    if ($srcW > 0 && $srcH > 0) {
        $saved = vsp_gd_save_resized_jpeg(
            $src,
            $srcW,
            $srcH,
            (int)$cfg['thumb_width'],
            (int)$cfg['thumb_width'] * 2,
            (int)$cfg['thumb_quality'],
            $thumbPath
        );
    }
    imagedestroy($src);

    if ($saved) {
        $imageObj['thumb'] = $paths['uploads_url'] . '/' . rawurlencode($safeSlug) . '/' . $thumbFile;
    }

    return $imageObj;
}

/**
 * Зберігає ресайзнуту копію в JPEG на білому фоні (коректно обробляє прозорі PNG).
 */
function vsp_gd_save_resized_jpeg($src, $srcW, $srcH, $maxW, $maxH, $quality, $destPath)
{
    $ratio = min($maxW / $srcW, $maxH / $srcH, 1.0);
    $dstW = max(1, (int)round($srcW * $ratio));
    $dstH = max(1, (int)round($srcH * $ratio));

    $dst = imagecreatetruecolor($dstW, $dstH);
    if (!$dst) {
        return false;
    }

    // Білий фон для прозорих PNG/GIF/WebP
    $white = imagecolorallocate($dst, 255, 255, 255);
    imagefill($dst, 0, 0, $white);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

    // Progressive JPEG для швидшого візуального завантаження
    if (function_exists('imageinterlace')) {
        @imageinterlace($dst, 1);
    }

    $ok = @imagejpeg($dst, $destPath, max(50, min(95, (int)$quality)));
    imagedestroy($dst);

    if (!$ok) {
        return false;
    }

    return ['width' => $dstW, 'height' => $dstH];
}

/**
 * Безпечно видаляє файл картинки (тільки в межах папки image/news/{slug}).
 */
function vsp_delete_image_files($slug, $imageObj)
{
    $paths = vsp_paths();
    $uploadsReal = realpath($paths['uploads_dir']);
    if ($uploadsReal === false) {
        return;
    }

    $slugDir = realpath($uploadsReal . DIRECTORY_SEPARATOR . basename((string)$slug));
    if ($slugDir === false || strpos($slugDir, $uploadsReal . DIRECTORY_SEPARATOR) !== 0) {
        return;
    }

    $candidates = [];
    if (!empty($imageObj['url'])) {
        $candidates[] = basename((string)$imageObj['url']);
    }
    if (!empty($imageObj['thumb'])) {
        $candidates[] = basename((string)$imageObj['thumb']);
    }

    foreach (array_unique($candidates) as $fname) {
        $target = $slugDir . DIRECTORY_SEPARATOR . $fname;
        if (is_file($target)) {
            @unlink($target);
        }
    }
}

/**
 * Безпечно видаляє папку новини (тільки всередині image/news/).
 */
function vsp_delete_news_folder($slug)
{
    $slug = basename((string)$slug);
    if ($slug === '' || $slug === '.' || $slug === '..') {
        return;
    }

    $paths = vsp_paths();
    $uploadsReal = realpath($paths['uploads_dir']);
    if ($uploadsReal === false) {
        return;
    }

    $targetDir = realpath($uploadsReal . DIRECTORY_SEPARATOR . $slug);
    if ($targetDir === false || strpos($targetDir, $uploadsReal . DIRECTORY_SEPARATOR) !== 0) {
        return;
    }

    $files = @scandir($targetDir);
    if (is_array($files)) {
        foreach ($files as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $fp = $targetDir . DIRECTORY_SEPARATOR . $f;
            if (is_file($fp)) {
                @unlink($fp);
            }
        }
    }
    @rmdir($targetDir);
}

/**
 * Нормалізує $_FILES['images'] у зручний масив файлів.
 */
function vsp_normalize_files_array($field)
{
    if (empty($_FILES[$field])) {
        return [];
    }
    $f = $_FILES[$field];
    if (!is_array($f['name'])) {
        return $f['name'] !== '' ? [$f] : [];
    }

    $list = [];
    $count = count($f['name']);
    for ($i = 0; $i < $count; $i++) {
        if ((string)$f['name'][$i] === '' && (int)$f['error'][$i] === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $list[] = [
            'name' => $f['name'][$i],
            'type' => $f['type'][$i],
            'tmp_name' => $f['tmp_name'][$i],
            'error' => $f['error'][$i],
            'size' => $f['size'][$i],
        ];
    }
    return $list;
}

/**
 * Форматує дату YYYY-MM-DD українською (напр., "23 листопада 2026").
 */
function vsp_format_date_uk($dateStr)
{
    $ts = strtotime((string)$dateStr);
    if ($ts === false) {
        return htmlspecialchars((string)$dateStr, ENT_QUOTES, 'UTF-8');
    }
    $months = [
        1 => 'січня', 2 => 'лютого', 3 => 'березня', 4 => 'квітня',
        5 => 'травня', 6 => 'червня', 7 => 'липня', 8 => 'серпня',
        9 => 'вересня', 10 => 'жовтня', 11 => 'листопада', 12 => 'грудня',
    ];
    $d = (int)date('j', $ts);
    $m = (int)date('n', $ts);
    $y = date('Y', $ts);
    return $d . ' ' . ($months[$m] ?? '') . ' ' . $y;
}

/**
 * Зберігає оновлений config.php (при зміні пароля в налаштуваннях).
 */
function vsp_save_config_file($newConfig)
{
    $paths = vsp_paths();
    if ($paths['config_file'] === null) {
        return false;
    }
    $export = "<?php\n/**\n * Активна конфігурація міні-адмінки новин.\n * Оновлено: " . date('Y-m-d H:i:s') . "\n */\n\nreturn " . var_export($newConfig, true) . ";\n";

    $tmp = $paths['config_file'] . '.tmp.' . uniqid('', true);
    if (@file_put_contents($tmp, $export, LOCK_EX) === false) {
        return false;
    }
    if (!@rename($tmp, $paths['config_file'])) {
        $ok = @file_put_contents($paths['config_file'], $export, LOCK_EX) !== false;
        @unlink($tmp);
        return $ok;
    }
    return true;
}

/**
 * Відправляє JSON-відповідь і завершує скрипт.
 */
function vsp_json_response($data, $statusCode = 200)
{
    http_response_code((int)$statusCode);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Підраховує розмір папки (для статистики в налаштуваннях).
 */
function vsp_dir_size_bytes($dir)
{
    if (!is_dir($dir)) {
        return 0;
    }
    $size = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile()) {
            $size += $file->getSize();
        }
    }
    return $size;
}

/**
 * Повертає словник [url => imageObj] усіх зображень новини (cover + images + blocks).
 */
function vsp_collect_item_images_map($item)
{
    $map = [];
    if (!is_array($item)) {
        return $map;
    }

    if (!empty($item['cover']) && is_array($item['cover']) && !empty($item['cover']['url'])) {
        $map[(string)$item['cover']['url']] = $item['cover'];
    }

    if (!empty($item['images']) && is_array($item['images'])) {
        foreach ($item['images'] as $img) {
            if (is_array($img) && !empty($img['url'])) {
                $map[(string)$img['url']] = $img;
            }
        }
    }

    if (!empty($item['blocks']) && is_array($item['blocks'])) {
        foreach ($item['blocks'] as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type = (string)($block['type'] ?? '');
            if ($type === 'image' && !empty($block['url'])) {
                $map[(string)$block['url']] = [
                    'url' => (string)$block['url'],
                    'thumb' => (string)($block['thumb'] ?? $block['url']),
                    'alt' => (string)($block['alt'] ?? ''),
                ];
            } elseif ($type === 'gallery' && !empty($block['images']) && is_array($block['images'])) {
                foreach ($block['images'] as $gImg) {
                    if (is_array($gImg) && !empty($gImg['url'])) {
                        $map[(string)$gImg['url']] = $gImg;
                    }
                }
            }
        }
    }

    return $map;
}

/**
 * Обробляє блочний конструктор статті (text / image / gallery + опційна обкладинка).
 */
function vsp_process_article_blocks($slug, $title, $manifestJson, $coverRef, $existingMap, $fileKeys = [])
{
    $cfg = vsp_load_config();
    $manifest = json_decode((string)$manifestJson, true);
    if (!is_array($manifest)) {
        return ['error' => 'Некоректна структура блоків статті.'];
    }

    $rawFiles = vsp_normalize_files_array('block_files');
    if (!is_array($fileKeys)) {
        $fileKeys = [];
    }

    $filesByKey = [];
    foreach ($rawFiles as $i => $f) {
        $k = isset($fileKeys[$i]) ? (string)$fileKeys[$i] : ('file_' . $i);
        $filesByKey[$k] = $f;
    }

    $uploadedByKey = [];
    $uploadedAll = [];
    $imgCounter = 1;

    $rollbackUploads = function () use (&$uploadedAll, $slug) {
        foreach ($uploadedAll as $uImg) {
            vsp_delete_image_files($slug, $uImg);
        }
    };

    $resolveRef = function ($ref, $altFallback, $needThumb = false) use (
        &$uploadedByKey,
        &$uploadedAll,
        &$imgCounter,
        $filesByKey,
        $existingMap,
        $slug,
        $title,
        $cfg
    ) {
        $ref = trim((string)$ref);
        if ($ref === '') {
            return null;
        }
        if (strpos($ref, 'existing:') === 0) {
            $url = substr($ref, 9);
            if (!isset($existingMap[$url])) {
                return null;
            }
            $img = $existingMap[$url];
            $img['alt'] = $altFallback !== '' ? $altFallback : ($title !== '' ? $title : 'Новина');
            if ($needThumb) {
                $img = vsp_ensure_image_thumb($slug, $img);
            }
            return $img;
        }
        if (strpos($ref, 'file:') === 0) {
            $key = substr($ref, 5);
            if (isset($uploadedByKey[$key])) {
                if ($needThumb) {
                    $uploadedByKey[$key] = vsp_ensure_image_thumb($slug, $uploadedByKey[$key]);
                }
                return $uploadedByKey[$key];
            }
            if (!isset($filesByKey[$key])) {
                return ['error' => 'Не знайдено завантажений файл для одного з блоків.'];
            }
            if (count($uploadedAll) >= (int)$cfg['max_images_per_news']) {
                return ['error' => 'Перевищено максимум фото на одну новину (' . (int)$cfg['max_images_per_news'] . ').'];
            }
            $baseName = $imgCounter === 1
                ? $slug
                : ($slug . '_' . $imgCounter . '_' . substr(md5(uniqid('', true)), 0, 4));
            $res = vsp_process_uploaded_image($filesByKey[$key], $slug, $baseName, (bool)$needThumb);
            if (isset($res['error'])) {
                return ['error' => 'Файл «' . $filesByKey[$key]['name'] . '»: ' . $res['error']];
            }
            $imgObj = [
                'url' => $res['url'],
                'thumb' => $res['thumb'],
                'alt' => $altFallback !== '' ? $altFallback : ($title !== '' ? $title : 'Новина'),
                'width' => $res['width'],
                'height' => $res['height'],
            ];
            $uploadedByKey[$key] = $imgObj;
            $uploadedAll[] = $imgObj;
            $imgCounter++;
            return $imgObj;
        }
        return null;
    };

    $blocks = [];
    $flatImages = [];
    $keptUrls = [];
    $textParts = [];

    foreach ($manifest as $rawBlock) {
        if (!is_array($rawBlock) || empty($rawBlock['type'])) {
            continue;
        }
        $type = (string)$rawBlock['type'];

        if ($type === 'text') {
            $cleanHtml = vsp_sanitize_html((string)($rawBlock['html'] ?? ''));
            if ($cleanHtml !== '') {
                $blocks[] = [
                    'type' => 'text',
                    'html' => $cleanHtml,
                ];
                $textParts[] = $cleanHtml;
            }
        } elseif ($type === 'image') {
            $caption = trim((string)($rawBlock['caption'] ?? ''));
            $img = $resolveRef($rawBlock['ref'] ?? '', $caption, false);
            if (is_array($img) && isset($img['error'])) {
                $rollbackUploads();
                return ['error' => $img['error']];
            }
            if (is_array($img) && !empty($img['url'])) {
                $blocks[] = [
                    'type' => 'image',
                    'url' => $img['url'],
                    'thumb' => $img['thumb'] ?? '',
                    'alt' => $img['alt'] ?? ($title !== '' ? $title : 'Новина'),
                    'caption' => $caption,
                ];
                $flatImages[] = $img;
                $keptUrls[$img['url']] = true;
            }
        } elseif ($type === 'gallery') {
            $caption = trim((string)($rawBlock['caption'] ?? ''));
            $refs = isset($rawBlock['refs']) && is_array($rawBlock['refs']) ? $rawBlock['refs'] : [];
            $galleryImgs = [];
            foreach ($refs as $r) {
                $img = $resolveRef($r, $caption, true);
                if (is_array($img) && isset($img['error'])) {
                    $rollbackUploads();
                    return ['error' => $img['error']];
                }
                if (is_array($img) && !empty($img['url'])) {
                    $galleryImgs[] = $img;
                    $flatImages[] = $img;
                    $keptUrls[$img['url']] = true;
                }
            }
            if (count($galleryImgs) > 0) {
                $blocks[] = [
                    'type' => 'gallery',
                    'caption' => $caption,
                    'images' => $galleryImgs,
                ];
            }
        }
    }

    // Обкладинка (явна або автоматично перше фото зі статті) — для обкладинки завжди гарантуємо thumb_*
    $cover = null;
    if (trim((string)$coverRef) !== '') {
        $coverRes = $resolveRef($coverRef, $title, true);
        if (is_array($coverRes) && isset($coverRes['error'])) {
            $rollbackUploads();
            return ['error' => $coverRes['error']];
        }
        if (is_array($coverRes) && !empty($coverRes['url'])) {
            $cover = vsp_ensure_image_thumb($slug, $coverRes);
            $keptUrls[$cover['url']] = true;
        }
    }
    if ($cover === null && count($flatImages) > 0) {
        $cover = vsp_ensure_image_thumb($slug, $flatImages[0]);
        $flatImages[0] = $cover;
        // Синхронізуємо thumb у відповідному блоці, якщо це було одиночне фото
        foreach ($blocks as $bi => $blk) {
            if (($blk['type'] ?? '') === 'image' && ($blk['url'] ?? '') === ($cover['url'] ?? '')) {
                $blocks[$bi]['thumb'] = $cover['thumb'] ?? '';
                break;
            }
        }
    }

    if (count($blocks) === 0 && $cover === null) {
        $rollbackUploads();
        return ['error' => 'Додайте хоча б один блок із текстом або фотографією.'];
    }

    // Якщо є окрема обкладинка, а в блоках фото не було — додаємо її в images для прев'ю
    if ($cover !== null && count($flatImages) === 0) {
        $flatImages[] = $cover;
    }

    return [
        'blocks' => $blocks,
        'images' => $flatImages,
        'cover' => $cover,
        'combined_html' => implode("\n", $textParts),
        'kept_urls' => $keptUrls,
        'uploaded' => $uploadedAll,
    ];
}
