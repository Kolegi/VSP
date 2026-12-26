<?php
/**
 * Ядро системи керування документами сторінок ВСП «НФК ЗВО «ПДУ».
 * Сумісне з PHP 7.4+ та PHP 8.x (без залежностей і без MySQL).
 * Усі дані зберігаються в /data/documents.json, файли — в /documents/uploads/,
 * архів замінених/видалених файлів — у приватному /data/docs-archive/.
 */

if (!defined('VSP_ADMIN_INIT')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/news-helpers.php';

/**
 * Безпечний підрядок UTF-8 (працює навіть без розширення mbstring).
 */
function vsp_docs_substr($str, $start, $length = null)
{
    if (function_exists('mb_substr')) {
        return $length === null
            ? mb_substr($str, $start, null, 'UTF-8')
            : mb_substr($str, $start, $length, 'UTF-8');
    }
    return $length === null ? substr($str, $start) : substr($str, $start, $length);
}

/**
 * Безпечна довжина рядка UTF-8.
 */
function vsp_docs_strlen($str)
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($str, 'UTF-8');
    }
    return strlen($str);
}

/**
 * Повертає шляхи системи документів відносно кореня сайту.
 */
function vsp_docs_paths()
{
    $base = vsp_paths();
    $rootDir = $base['root_dir'];
    $dataDir = $base['data_dir'];
    $uploadsDir = $rootDir . DIRECTORY_SEPARATOR . 'documents' . DIRECTORY_SEPARATOR . 'uploads';
    $archiveDir = $dataDir . DIRECTORY_SEPARATOR . 'docs-archive';

    return [
        'root_dir' => $rootDir,
        'data_dir' => $dataDir,
        'backups_dir' => $base['backups_dir'],
        'docs_json' => $dataDir . DIRECTORY_SEPARATOR . 'documents.json',
        'docs_lock' => $dataDir . DIRECTORY_SEPARATOR . 'documents.lock',
        'docs_backup' => $dataDir . DIRECTORY_SEPARATOR . 'documents.backup.json',
        'archive_dir' => $archiveDir,
        'uploads_dir' => $uploadsDir,
        'uploads_url' => '/documents/uploads',
    ];
}

/**
 * Створює необхідні каталоги та захисні .htaccess.
 */
function vsp_docs_ensure_directories()
{
    vsp_ensure_directories();
    $paths = vsp_docs_paths();

    foreach ([$paths['archive_dir'], $paths['uploads_dir']] as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
    }

    $denyRule = "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n";
    $archHt = $paths['archive_dir'] . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($archHt)) {
        @file_put_contents($archHt, $denyRule);
    }

    $uploadsHt = $paths['uploads_dir'] . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($uploadsHt)) {
        @file_put_contents(
            $uploadsHt,
            "Options -Indexes -ExecCGI\n"
            . "<IfModule mod_php7.c>\n  php_flag engine off\n</IfModule>\n"
            . "<IfModule mod_php.c>\n  php_flag engine off\n</IfModule>\n"
            . "<FilesMatch \"\\.(php|phtml|php3|php4|php5|php7|php8|phar|pl|py|jsp|asp|sh|cgi|htaccess|shtml)$\">\n"
            . "  <IfModule mod_authz_core.c>\n    Require all denied\n  </IfModule>\n"
            . "  <IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n  </IfModule>\n"
            . "</FilesMatch>\n"
        );
    }
}

/**
 * Виконує операцію під ексклюзивним блокуванням сховища документів.
 */
function vsp_docs_with_lock($callback)
{
    $paths = vsp_docs_paths();
    return vsp_with_file_lock($paths['docs_lock'], $callback);
}

/**
 * Повертає порожню структуру сховища документів.
 */
function vsp_docs_empty_store()
{
    return [
        'version' => 1,
        'updated_at' => date('c'),
        'recent_pages' => [],
        'pages' => [],
        'archive' => [],
    ];
}

/**
 * Читає data/documents.json (з резервним відновленням у разі пошкодження).
 */
function vsp_docs_read_store()
{
    $paths = vsp_docs_paths();
    $filesToTry = [$paths['docs_json'], $paths['docs_backup']];

    foreach ($filesToTry as $file) {
        if (!is_file($file)) {
            continue;
        }
        $raw = @file_get_contents($file);
        if ($raw === false || trim($raw) === '') {
            continue;
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            if (!isset($decoded['recent_pages']) || !is_array($decoded['recent_pages'])) {
                $decoded['recent_pages'] = [];
            }
            if (!isset($decoded['pages']) || !is_array($decoded['pages'])) {
                $decoded['pages'] = [];
            }
            if (!isset($decoded['archive']) || !is_array($decoded['archive'])) {
                $decoded['archive'] = [];
            }
            return $decoded;
        }
    }

    return vsp_docs_empty_store();
}

/**
 * Ротація резервних копій documents.json.
 */
function vsp_docs_rotate_backups()
{
    $paths = vsp_docs_paths();
    if (!is_file($paths['docs_json'])) {
        return;
    }

    @copy($paths['docs_json'], $paths['docs_backup']);

    if (!is_dir($paths['backups_dir'])) {
        @mkdir($paths['backups_dir'], 0755, true);
    }

    $cfg = vsp_load_config();
    $maxBackups = max(5, (int)($cfg['max_backups'] ?? 15));
    $stamp = date('Ymd_His');
    $backupFile = $paths['backups_dir'] . DIRECTORY_SEPARATOR . 'documents_' . $stamp . '.json';
    @copy($paths['docs_json'], $backupFile);

    $files = glob($paths['backups_dir'] . DIRECTORY_SEPARATOR . 'documents_*.json');
    if (is_array($files) && count($files) > $maxBackups) {
        sort($files);
        $toDelete = array_slice($files, 0, count($files) - $maxBackups);
        foreach ($toDelete as $old) {
            @unlink($old);
        }
    }
}

/**
 * Атомарно зберігає data/documents.json.
 */
function vsp_docs_write_store($store)
{
    vsp_docs_ensure_directories();
    $paths = vsp_docs_paths();

    vsp_docs_rotate_backups();

    $store['version'] = 1;
    $store['updated_at'] = date('c');

    $json = json_encode($store, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) {
        throw new RuntimeException('Не вдалося сформувати JSON документів.');
    }

    $tmp = $paths['docs_json'] . '.tmp.' . getmypid() . '.' . mt_rand(1000, 9999);
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        throw new RuntimeException('Не вдалося записати тимчасовий файл documents.json.');
    }

    if (!@rename($tmp, $paths['docs_json'])) {
        @copy($tmp, $paths['docs_json']);
        @unlink($tmp);
    }

    return true;
}

/**
 * Фіксує сторінку у списку нещодавно редагованих (до 8 останніх).
 */
function vsp_docs_touch_recent(&$store, $page)
{
    $recent = isset($store['recent_pages']) && is_array($store['recent_pages']) ? $store['recent_pages'] : [];
    $filtered = [$page];
    foreach ($recent as $p) {
        if ($p !== $page && is_string($p) && $p !== '') {
            $filtered[] = $p;
        }
        if (count($filtered) >= 8) {
            break;
        }
    }
    $store['recent_pages'] = $filtered;
}

/**
 * Перевіряє валідність імені HTML-сторінки (захист від path traversal).
 */
function vsp_docs_validate_page($page)
{
    $page = trim((string)$page);
    if (!preg_match('/^[a-zA-Z0-9_\-]+\.html$/', $page)) {
        return null;
    }
    $excluded = ['header.html', 'footer.html'];
    if (in_array($page, $excluded, true) || strpos($page, 'google') === 0) {
        return null;
    }
    $paths = vsp_docs_paths();
    $full = $paths['root_dir'] . DIRECTORY_SEPARATOR . $page;
    if (!is_file($full) || filesize($full) < 20) {
        return null;
    }
    return $page;
}

/**
 * Очищає пробіли/переноси у тексті з DOM.
 */
function vsp_docs_clean_text($text)
{
    $text = str_replace("\xC2\xA0", ' ', (string)$text);
    $text = preg_replace('/\s+/u', ' ', $text);
    return trim((string)$text);
}

/**
 * Перевіряє, чи елемент має вказаний CSS-клас.
 */
function vsp_docs_has_class($el, $cls)
{
    if (!$el instanceof DOMElement) {
        return false;
    }
    $classAttr = ' ' . preg_replace('/\s+/', ' ', trim($el->getAttribute('class'))) . ' ';
    return strpos($classAttr, ' ' . $cls . ' ') !== false;
}

/**
 * Повертає попередній елемент-сусід (ігнорує текстові вузли та коментарі).
 */
function vsp_docs_prev_element($node)
{
    $prev = $node ? $node->previousSibling : null;
    while ($prev && $prev->nodeType !== XML_ELEMENT_NODE) {
        $prev = $prev->previousSibling;
    }
    return ($prev instanceof DOMElement) ? $prev : null;
}

/**
 * Знаходить найближчий батьківський блок .documets для контейнера (або null).
 */
function vsp_docs_find_documets_ancestor($node)
{
    $cur = $node ? $node->parentNode : null;
    while ($cur instanceof DOMElement) {
        if (vsp_docs_has_class($cur, 'documets')) {
            return $cur;
        }
        $cur = $cur->parentNode;
    }
    return null;
}

/**
 * Знаходить головний заголовок (h1/h2) всередині блоку .documets.
 */
function vsp_docs_extract_documets_title($docBlock, $xp, $groupIdx)
{
    if (!$docBlock instanceof DOMElement) {
        return $groupIdx === 0 ? 'Документація' : ('Розділ ' . ($groupIdx + 1));
    }
    $hNodes = $xp->query('.//h1 | .//h2', $docBlock);
    if ($hNodes && $hNodes->length > 0) {
        $t = vsp_docs_clean_text($hNodes->item(0)->textContent);
        if ($t !== '' && vsp_docs_strlen($t) <= 180) {
            return $t;
        }
    }
    return $groupIdx === 0 ? 'Документація' : ('Розділ ' . ($groupIdx + 1));
}

/**
 * Визначає заголовок та візуальний рівень (main = прямі файли розділу, sub = підрозділ) секції документів.
 */
function vsp_docs_detect_section_meta($container, $index, $groupTitle)
{
    $headingTags = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p'];

    $classify = function ($el) {
        $tag = strtolower($el->tagName);
        $cls = strtolower((string)$el->getAttribute('class'));
        if ($tag === 'h1' || $tag === 'h2' || strpos($cls, 'text-5xl') !== false) {
            return 'main';
        }
        return 'sub';
    };

    // 1. Попередній елемент-сусід контейнера
    $prev = vsp_docs_prev_element($container);
    if ($prev && in_array(strtolower($prev->tagName), $headingTags, true)) {
        $t = vsp_docs_clean_text($prev->textContent);
        if ($t !== '' && vsp_docs_strlen($t) <= 180) {
            $lvl = $classify($prev);
            return [
                'title' => $t,
                'heading_style' => $lvl,
                'is_direct' => ($lvl === 'main'),
            ];
        }
    }

    // 2. Якщо попередній елемент — div із коротким заголовком (без посилань)
    if ($prev && strtolower($prev->tagName) === 'div' && $prev->getElementsByTagName('a')->length === 0) {
        $t = vsp_docs_clean_text($prev->textContent);
        if ($t !== '' && vsp_docs_strlen($t) <= 120) {
            return ['title' => $t, 'heading_style' => 'sub', 'is_direct' => false];
        }
    }

    // 3. Якщо контейнер обгорнутий у батьківський div — дивимось його попереднього сусіда (тільки якщо це заголовок)
    $parent = $container->parentNode;
    if ($parent instanceof DOMElement) {
        $pPrev = vsp_docs_prev_element($parent);
        if ($pPrev && in_array(strtolower($pPrev->tagName), $headingTags, true)) {
            $t = vsp_docs_clean_text($pPrev->textContent);
            if ($t !== '' && vsp_docs_strlen($t) <= 180) {
                $lvl = $classify($pPrev);
                return [
                    'title' => $t,
                    'heading_style' => $lvl,
                    'is_direct' => ($lvl === 'main'),
                ];
            }
        }
    }

    // Без власного підзаголовка — це прямі документи розділу (або окремий блок)
    return [
        'title' => $index === 0 ? $groupTitle : ('Блок документів ' . ($index + 1)),
        'heading_style' => $index === 0 ? 'main' : 'sub',
        'is_direct' => ($index === 0),
    ];
}

/**
 * Визначає заголовок HTML-сторінки.
 */
function vsp_docs_extract_page_title($dom, $xp, $page)
{
    $h1Nodes = $xp->query('//div[contains(@class,"title-page")]//h1');
    if ($h1Nodes && $h1Nodes->length > 0) {
        $t = vsp_docs_clean_text($h1Nodes->item(0)->textContent);
        if ($t !== '') {
            return $t;
        }
    }
    $titleNodes = $dom->getElementsByTagName('title');
    if ($titleNodes->length > 0) {
        $t = vsp_docs_clean_text($titleNodes->item(0)->textContent);
        if ($t !== '') {
            return $t;
        }
    }
    $h1All = $dom->getElementsByTagName('h1');
    if ($h1All->length > 0) {
        $t = vsp_docs_clean_text($h1All->item(0)->textContent);
        if ($t !== '') {
            return $t;
        }
    }
    return str_replace(['_', '.html'], [' ', ''], $page);
}

/**
 * Сканує HTML-сторінку і повертає всі виявлені секції документів та їхні пункти.
 * Алгоритм пошуку секцій 1-в-1 збігається з клієнтським /js/docs-sync.js!
 */
function vsp_docs_scan_page_html($page)
{
    $valid = vsp_docs_validate_page($page);
    if ($valid === null) {
        return null;
    }

    $paths = vsp_docs_paths();
    $full = $paths['root_dir'] . DIRECTORY_SEPARATOR . $valid;
    $html = @file_get_contents($full);
    if ($html === false || trim($html) === '') {
        return null;
    }

    $dom = new DOMDocument();
    $prevUseErrors = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();
    libxml_use_internal_errors($prevUseErrors);

    $xp = new DOMXPath($dom);
    $pageTitle = vsp_docs_extract_page_title($dom, $xp, $valid);

    $sections = [];
    $pageStyle = 'none';

    // 1. Стандартні картки документів: контейнер із прямими дітьми <a class="...rounded-xl...bg-white-09...">
    $cardContainers = $xp->query('//*[./a[contains(@class,"rounded-xl") and contains(@class,"bg-white-09")]]');
    $htmlGroups = [];
    $groupMapByObjectHash = [];
    if ($cardContainers && $cardContainers->length > 0) {
        $pageStyle = 'cards';
        $secIdx = 0;
        foreach ($cardContainers as $container) {
            $items = [];
            $itemIdx = 0;
            foreach ($container->childNodes as $child) {
                if (!$child instanceof DOMElement || strtolower($child->tagName) !== 'a') {
                    continue;
                }
                if (!vsp_docs_has_class($child, 'rounded-xl') || !vsp_docs_has_class($child, 'bg-white-09')) {
                    continue;
                }
                $href = trim($child->getAttribute('href'));
                $pNodes = $child->getElementsByTagName('p');
                $text = $pNodes->length > 0
                    ? vsp_docs_clean_text($pNodes->item(0)->textContent)
                    : vsp_docs_clean_text($child->textContent);

                $icon = 'file';
                $imgs = $child->getElementsByTagName('img');
                if ($imgs->length > 0) {
                    $imgSrc = strtolower($imgs->item(0)->getAttribute('src'));
                    if (strpos($imgSrc, 'web.svg') !== false) {
                        $icon = 'web';
                    }
                }

                $items[] = [
                    'key' => 'h:' . $itemIdx,
                    'source' => 'html',
                    'index' => $itemIdx,
                    'title' => $text,
                    'href' => $href,
                    'orig_title' => $text,
                    'orig_href' => $href,
                    'icon' => $icon,
                ];
                $itemIdx++;
            }

            if (count($items) > 0) {
                $docBlock = vsp_docs_find_documets_ancestor($container);
                $gHash = $docBlock !== null ? spl_object_hash($docBlock) : '__no_documets__';
                if (!isset($groupMapByObjectHash[$gHash])) {
                    $gIdx = count($htmlGroups);
                    $gId = 'grp_' . $gIdx;
                    $gTitle = vsp_docs_extract_documets_title($docBlock, $xp, $gIdx);
                    $groupMapByObjectHash[$gHash] = ['id' => $gId, 'title' => $gTitle, 'index' => $gIdx];
                    $htmlGroups[] = [
                        'id' => $gId,
                        'source' => 'html',
                        'index' => $gIdx,
                        'title' => $gTitle,
                        'style' => 'cards',
                    ];
                }
                $gInfo = $groupMapByObjectHash[$gHash];
                $meta = vsp_docs_detect_section_meta($container, $secIdx, $gInfo['title']);
                $sections[] = [
                    'id' => 'sec_' . $secIdx,
                    'source' => 'html',
                    'index' => $secIdx,
                    'group_id' => $gInfo['id'],
                    'group_title' => $gInfo['title'],
                    'title' => $meta['title'],
                    'heading_style' => $meta['heading_style'],
                    'is_direct' => !empty($meta['is_direct']),
                    'style' => 'cards',
                    'items' => $items,
                ];
                $secIdx++;
            }
        }
    }

    // 2. Текстові сторінки з синіми посиланнями (якщо стандартних карток немає)
    if (count($sections) === 0) {
        $linkContainers = $xp->query('//*[./a[contains(@class,"text-[#07449F]")]]');
        if ($linkContainers && $linkContainers->length > 0) {
            $pageStyle = 'links';
            $secIdx = 0;
            $htmlGroups[] = [
                'id' => 'grp_0',
                'source' => 'html',
                'index' => 0,
                'title' => 'Документи сторінки',
                'style' => 'links',
            ];
            foreach ($linkContainers as $container) {
                $items = [];
                $itemIdx = 0;
                foreach ($container->childNodes as $child) {
                    if (!$child instanceof DOMElement || strtolower($child->tagName) !== 'a') {
                        continue;
                    }
                    if (strpos($child->getAttribute('class'), 'text-[#07449F]') === false) {
                        continue;
                    }
                    $href = trim($child->getAttribute('href'));
                    $text = vsp_docs_clean_text($child->textContent);
                    $icon = (preg_match('/\.pdf(\?|$)/i', $href) || strpos($href, '/documents/') !== false) ? 'file' : 'web';

                    $items[] = [
                        'key' => 'h:' . $itemIdx,
                        'source' => 'html',
                        'index' => $itemIdx,
                        'title' => $text,
                        'href' => $href,
                        'orig_title' => $text,
                        'orig_href' => $href,
                        'icon' => $icon,
                    ];
                    $itemIdx++;
                }

                if (count($items) > 0) {
                    $meta = vsp_docs_detect_section_meta($container, $secIdx, 'Документи сторінки');
                    $sections[] = [
                        'id' => 'sec_' . $secIdx,
                        'source' => 'html',
                        'index' => $secIdx,
                        'group_id' => 'grp_0',
                        'group_title' => 'Документи сторінки',
                        'title' => $meta['title'],
                        'heading_style' => $meta['heading_style'],
                        'is_direct' => ($secIdx === 0),
                        'style' => 'links',
                        'items' => $items,
                    ];
                    $secIdx++;
                }
            }
        }
    }

    return [
        'page' => $valid,
        'title' => $pageTitle,
        'style' => $pageStyle,
        'groups' => $htmlGroups,
        'sections' => $sections,
    ];
}

/**
 * Перевіряє, чи має сторінка активні правки у сховищі documents.json.
 */
function vsp_docs_page_has_edits($pageCfg)
{
    if (!is_array($pageCfg)) {
        return false;
    }
    if (!empty($pageCfg['page_title'])) {
        return true;
    }
    if (!empty($pageCfg['group_overrides']) && is_array($pageCfg['group_overrides'])) {
        return true;
    }
    if (!empty($pageCfg['group_order']) && is_array($pageCfg['group_order'])) {
        return true;
    }
    if (!empty($pageCfg['section_order']) && is_array($pageCfg['section_order'])) {
        return true;
    }
    if (!empty($pageCfg['custom_sections']) && is_array($pageCfg['custom_sections'])) {
        return true;
    }
    if (!empty($pageCfg['sections']) && is_array($pageCfg['sections'])) {
        foreach ($pageCfg['sections'] as $sec) {
            if (!is_array($sec)) {
                continue;
            }
            if (!empty($sec['added']) || !empty($sec['overrides']) || !empty($sec['order']) || !empty($sec['title']) || !empty($sec['hidden'])) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Повертає список усіх сторінок сайту з метаданими для лівої панелі адмінки.
 */
function vsp_docs_list_site_pages($store)
{
    $paths = vsp_docs_paths();
    $files = glob($paths['root_dir'] . DIRECTORY_SEPARATOR . '*.html');
    if (!is_array($files)) {
        return [];
    }

    $pagesMap = isset($store['pages']) && is_array($store['pages']) ? $store['pages'] : [];
    $result = [];

    foreach ($files as $full) {
        $base = basename($full);
        if (vsp_docs_validate_page($base) === null) {
            continue;
        }
        $scan = vsp_docs_scan_page_html($base);
        if ($scan === null) {
            continue;
        }

        $itemsCount = 0;
        foreach ($scan['sections'] as $s) {
            $itemsCount += count($s['items']);
        }

        $pageCfg = isset($pagesMap[$base]) && is_array($pagesMap[$base]) ? $pagesMap[$base] : null;
        $hasEdits = vsp_docs_page_has_edits($pageCfg);
        $addedCount = 0;
        $hiddenCount = 0;
        $customSecCount = 0;

        if ($pageCfg !== null) {
            if (!empty($pageCfg['sections']) && is_array($pageCfg['sections'])) {
                foreach ($pageCfg['sections'] as $sc) {
                    if (!is_array($sc)) {
                        continue;
                    }
                    if (!empty($sc['added']) && is_array($sc['added'])) {
                        $addedCount += count($sc['added']);
                    }
                    if (!empty($sc['overrides']) && is_array($sc['overrides'])) {
                        foreach ($sc['overrides'] as $ov) {
                            if (!empty($ov['hidden'])) {
                                $hiddenCount++;
                            }
                        }
                    }
                }
            }
            if (!empty($pageCfg['custom_sections']) && is_array($pageCfg['custom_sections'])) {
                $customSecCount = count($pageCfg['custom_sections']);
                foreach ($pageCfg['custom_sections'] as $cs) {
                    if (!empty($cs['items']) && is_array($cs['items'])) {
                        $addedCount += count($cs['items']);
                    }
                }
            }
        }

        $result[] = [
            'page' => $base,
            'title' => $scan['title'],
            'style' => $scan['style'],
            'sections_count' => count($scan['sections']) + $customSecCount,
            'items_count' => max(0, $itemsCount + $addedCount - $hiddenCount),
            'has_edits' => $hasEdits,
            'updated_at' => $pageCfg !== null ? (string)($pageCfg['updated_at'] ?? '') : '',
        ];
    }

    usort($result, function ($a, $b) {
        return strcmp($a['title'], $b['title']);
    });

    return $result;
}

/**
 * Формує об'єднаний стан сторінки для редактора в адмінці:
 * HTML-секції з урахуванням overrides/added/order + власні секції + приховані + архів.
 */
function vsp_docs_get_merged_page($page, $store)
{
    $scan = vsp_docs_scan_page_html($page);
    if ($scan === null) {
        return null;
    }

    $pageCfg = isset($store['pages'][$page]) && is_array($store['pages'][$page]) ? $store['pages'][$page] : [];
    $secCfgMap = isset($pageCfg['sections']) && is_array($pageCfg['sections']) ? $pageCfg['sections'] : [];
    $groupOverrides = isset($pageCfg['group_overrides']) && is_array($pageCfg['group_overrides']) ? $pageCfg['group_overrides'] : [];
    $customSections = isset($pageCfg['custom_sections']) && is_array($pageCfg['custom_sections']) ? $pageCfg['custom_sections'] : [];
    $pageTitleOverride = isset($pageCfg['page_title']) ? trim((string)$pageCfg['page_title']) : '';

    $mergedSections = [];
    $hiddenHtmlItems = [];
    $hiddenSections = [];

    foreach ($scan['sections'] as $sec) {
        $secId = $sec['id'];
        $sc = isset($secCfgMap[$secId]) && is_array($secCfgMap[$secId]) ? $secCfgMap[$secId] : [];
        $secTitleOverride = isset($sc['title']) ? trim((string)$sc['title']) : '';
        $secHidden = !empty($sc['hidden']);
        $effectiveSecTitle = $secTitleOverride !== '' ? $secTitleOverride : $sec['title'];

        if ($secHidden) {
            $hiddenSections[] = [
                'kind' => 'section',
                'id' => $secId,
                'group_id' => (string)($sec['group_id'] ?? 'grp_0'),
                'group_title' => (string)($sec['group_title'] ?? 'Документація'),
                'title' => $effectiveSecTitle,
                'orig_title' => $sec['title'],
            ];
            continue;
        }

        $overrides = isset($sc['overrides']) && is_array($sc['overrides']) ? $sc['overrides'] : [];
        $added = isset($sc['added']) && is_array($sc['added']) ? $sc['added'] : [];
        $order = isset($sc['order']) && is_array($sc['order']) ? $sc['order'] : [];

        $itemsByKey = [];

        // 1. HTML-пункти з накладеними правками
        foreach ($sec['items'] as $item) {
            $key = $item['key'];
            $ov = isset($overrides[$key]) && is_array($overrides[$key]) ? $overrides[$key] : null;
            $isHidden = $ov !== null && !empty($ov['hidden']);
            $isModified = $ov !== null && (
                (isset($ov['title']) && $ov['title'] !== $item['orig_title'])
                || (isset($ov['href']) && $ov['href'] !== $item['orig_href'])
                || (isset($ov['icon']) && $ov['icon'] !== $item['icon'])
            );

            $mergedItem = [
                'key' => $key,
                'source' => 'html',
                'title' => ($ov !== null && isset($ov['title'])) ? (string)$ov['title'] : $item['title'],
                'href' => ($ov !== null && isset($ov['href'])) ? (string)$ov['href'] : $item['href'],
                'icon' => ($ov !== null && isset($ov['icon'])) ? (string)$ov['icon'] : $item['icon'],
                'orig_title' => $item['orig_title'],
                'orig_href' => $item['orig_href'],
                'modified' => $isModified,
                'hidden' => $isHidden,
                'version' => ($ov !== null && isset($ov['version'])) ? (int)$ov['version'] : 0,
                'size' => ($ov !== null && isset($ov['size'])) ? (int)$ov['size'] : 0,
                'original_name' => ($ov !== null && isset($ov['original_name'])) ? (string)$ov['original_name'] : '',
            ];

            if ($isHidden) {
                $hiddenHtmlItems[] = [
                    'section_id' => $secId,
                    'section_title' => $sec['title'],
                    'key' => $key,
                    'title' => $mergedItem['title'],
                    'href' => $mergedItem['href'],
                    'orig_title' => $item['orig_title'],
                    'orig_href' => $item['orig_href'],
                ];
            } else {
                $itemsByKey[$key] = $mergedItem;
            }
        }

        // 2. Додані в адмінці пункти
        foreach ($added as $addItem) {
            if (!is_array($addItem) || empty($addItem['id'])) {
                continue;
            }
            $key = 'd:' . $addItem['id'];
            $itemsByKey[$key] = [
                'key' => $key,
                'id' => (string)$addItem['id'],
                'source' => 'admin',
                'kind' => (string)($addItem['kind'] ?? 'file'),
                'title' => (string)($addItem['title'] ?? ''),
                'href' => (string)($addItem['href'] ?? ''),
                'icon' => (string)($addItem['icon'] ?? 'file'),
                'size' => (int)($addItem['size'] ?? 0),
                'original_name' => (string)($addItem['original_name'] ?? ''),
                'created_at' => (string)($addItem['created_at'] ?? ''),
                'version' => (int)($addItem['version'] ?? 0),
                'modified' => false,
                'hidden' => false,
            ];
        }

        // 3. Застосовуємо порядок (спочатку ключі з $order, потім нові додані, потім інші)
        $orderedItems = [];
        $usedKeys = [];
        foreach ($order as $k) {
            if (isset($itemsByKey[$k])) {
                $orderedItems[] = $itemsByKey[$k];
                $usedKeys[$k] = true;
            }
        }
        foreach ($itemsByKey as $k => $val) {
            if (!isset($usedKeys[$k])) {
                $orderedItems[] = $val;
            }
        }

        $mergedSections[] = [
            'id' => $secId,
            'source' => 'html',
            'group_id' => (string)($sec['group_id'] ?? 'grp_0'),
            'group_title' => (string)($sec['group_title'] ?? 'Документація'),
            'is_direct' => !empty($sec['is_direct']),
            'title' => $effectiveSecTitle,
            'orig_title' => $sec['title'],
            'title_modified' => ($secTitleOverride !== '' && $secTitleOverride !== $sec['title']),
            'heading_style' => (string)($sec['heading_style'] ?? 'main'),
            'style' => $sec['style'],
            'items' => $orderedItems,
        ];
    }

    // Власні секції (top спочатку, bottom у кінці)
    $topCustom = [];
    $bottomCustom = [];
    foreach ($customSections as $cs) {
        if (!is_array($cs) || empty($cs['id'])) {
            continue;
        }
        $csItems = [];
        if (!empty($cs['items']) && is_array($cs['items'])) {
            foreach ($cs['items'] as $it) {
                if (!is_array($it) || empty($it['id'])) {
                    continue;
                }
                $csItems[] = [
                    'key' => 'd:' . $it['id'],
                    'id' => (string)$it['id'],
                    'source' => 'admin',
                    'kind' => (string)($it['kind'] ?? 'file'),
                    'title' => (string)($it['title'] ?? ''),
                    'href' => (string)($it['href'] ?? ''),
                    'icon' => (string)($it['icon'] ?? 'file'),
                    'size' => (int)($it['size'] ?? 0),
                    'original_name' => (string)($it['original_name'] ?? ''),
                    'created_at' => (string)($it['created_at'] ?? ''),
                    'version' => (int)($it['version'] ?? 0),
                    'modified' => false,
                    'hidden' => false,
                ];
            }
        }

        $hStyle = (string)($cs['heading_style'] ?? 'main') === 'sub' ? 'sub' : 'main';
        $pGroupId = trim((string)($cs['parent_group_id'] ?? ''));
        $entry = [
            'id' => (string)$cs['id'],
            'source' => 'custom',
            'group_id' => $hStyle === 'sub' && $pGroupId !== '' ? $pGroupId : (string)$cs['id'],
            'parent_group_id' => $pGroupId,
            'is_direct' => ($hStyle === 'main'),
            'title' => (string)($cs['title'] ?? 'Документація'),
            'position' => (string)($cs['position'] ?? 'top') === 'bottom' ? 'bottom' : 'top',
            'heading_style' => $hStyle,
            'style' => 'cards',
            'items' => $csItems,
        ];
        if ($entry['position'] === 'top') {
            $topCustom[] = $entry;
        } else {
            $bottomCustom[] = $entry;
        }
    }

    $defaultSections = array_merge($topCustom, $mergedSections, $bottomCustom);

    // Застосовуємо збережений порядок секцій/підрозділів (section_order), якщо він заданий
    $sectionOrder = isset($pageCfg['section_order']) && is_array($pageCfg['section_order']) ? $pageCfg['section_order'] : [];
    if (count($sectionOrder) > 0) {
        $byId = [];
        foreach ($defaultSections as $s) {
            $byId[$s['id']] = $s;
        }
        $allSections = [];
        $usedSec = [];
        foreach ($sectionOrder as $sid) {
            if (isset($byId[$sid]) && !isset($usedSec[$sid])) {
                $allSections[] = $byId[$sid];
                $usedSec[$sid] = true;
            }
        }
        foreach ($defaultSections as $s) {
            if (!isset($usedSec[$s['id']])) {
                $allSections[] = $s;
            }
        }
    } else {
        $allSections = $defaultSections;
    }

    // Будуємо чітку 2-рівневу ієрархію: groups (Великі розділи) -> children (прямі документи + підрозділи)
    $groupsMap = [];
    $defaultGroupIds = [];

    // 1. Верхні власні великі розділи (position = top, heading_style = main)
    foreach ($topCustom as $cs) {
        if ($cs['heading_style'] === 'main') {
            $groupsMap[$cs['id']] = [
                'id' => $cs['id'],
                'source' => 'custom',
                'title' => $cs['title'],
                'position' => $cs['position'],
                'style' => 'cards',
                'direct_section_id' => $cs['id'],
                'children' => [],
            ];
            $defaultGroupIds[] = $cs['id'];
        }
    }

    // 2. HTML-розділи (.documets блоки) з урахуванням group_overrides (перейменування / приховування)
    $htmlGroups = isset($scan['groups']) && is_array($scan['groups']) ? $scan['groups'] : [];
    $hiddenGroupIds = [];
    foreach ($htmlGroups as $hg) {
        $gov = isset($groupOverrides[$hg['id']]) && is_array($groupOverrides[$hg['id']]) ? $groupOverrides[$hg['id']] : [];
        $gTitleOv = isset($gov['title']) ? trim((string)$gov['title']) : '';
        $effectiveGTitle = $gTitleOv !== '' ? $gTitleOv : $hg['title'];
        if (!empty($gov['hidden'])) {
            $hiddenGroupIds[$hg['id']] = true;
            $hiddenSections[] = [
                'kind' => 'group',
                'id' => $hg['id'],
                'group_id' => $hg['id'],
                'group_title' => '',
                'title' => $effectiveGTitle,
                'orig_title' => $hg['title'],
            ];
            continue;
        }
        $groupsMap[$hg['id']] = [
            'id' => $hg['id'],
            'source' => 'html',
            'title' => $effectiveGTitle,
            'orig_title' => $hg['title'],
            'title_modified' => ($gTitleOv !== '' && $gTitleOv !== $hg['title']),
            'style' => $hg['style'],
            'direct_section_id' => null,
            'children' => [],
        ];
        $defaultGroupIds[] = $hg['id'];
    }

    // 3. Нижні власні великі розділи (position = bottom, heading_style = main)
    foreach ($bottomCustom as $cs) {
        if ($cs['heading_style'] === 'main') {
            $groupsMap[$cs['id']] = [
                'id' => $cs['id'],
                'source' => 'custom',
                'title' => $cs['title'],
                'position' => $cs['position'],
                'style' => 'cards',
                'direct_section_id' => $cs['id'],
                'children' => [],
            ];
            $defaultGroupIds[] = $cs['id'];
        }
    }

    // Розкладаємо всі секції та підрозділи у відповідні батьківські Розділи в їхньому поточному порядку
    foreach ($allSections as $sec) {
        $targetGid = $sec['group_id'];
        if (isset($hiddenGroupIds[$targetGid])) {
            continue;
        }
        if (!isset($groupsMap[$targetGid])) {
            // Запасний варіант для підрозділу без вказаного parent_group_id -> прикріплюємо до першого наявного розділу
            if (count($defaultGroupIds) > 0) {
                $targetGid = $defaultGroupIds[0];
            } else {
                $groupsMap[$sec['id']] = [
                    'id' => $sec['id'],
                    'source' => $sec['source'],
                    'title' => $sec['title'],
                    'style' => $sec['style'],
                    'direct_section_id' => $sec['id'],
                    'children' => [],
                ];
                $defaultGroupIds[] = $sec['id'];
                $targetGid = $sec['id'];
            }
        }
        if ($sec['source'] === 'html' && !empty($sec['is_direct']) && $groupsMap[$targetGid]['direct_section_id'] === null) {
            $groupsMap[$targetGid]['direct_section_id'] = $sec['id'];
        }
        $groupsMap[$targetGid]['children'][] = $sec;
    }

    // Порядок великих розділів (group_order)
    $groupOrder = isset($pageCfg['group_order']) && is_array($pageCfg['group_order']) ? $pageCfg['group_order'] : [];
    $orderedGroups = [];
    $usedGrp = [];
    foreach ($groupOrder as $gid) {
        if (isset($groupsMap[$gid]) && !isset($usedGrp[$gid])) {
            $orderedGroups[] = $groupsMap[$gid];
            $usedGrp[$gid] = true;
        }
    }
    foreach ($defaultGroupIds as $gid) {
        if (isset($groupsMap[$gid]) && !isset($usedGrp[$gid])) {
            $orderedGroups[] = $groupsMap[$gid];
            $usedGrp[$gid] = true;
        }
    }

    // Архівні файли для цієї сторінки
    $pageArchive = [];
    $archiveAll = isset($store['archive']) && is_array($store['archive']) ? $store['archive'] : [];
    foreach ($archiveAll as $arch) {
        if (is_array($arch) && ($arch['page'] ?? '') === $page) {
            $pageArchive[] = [
                'id' => (string)($arch['id'] ?? ''),
                'section_id' => (string)($arch['section_id'] ?? ''),
                'section_title' => (string)($arch['section_title'] ?? ''),
                'title' => (string)($arch['title'] ?? ''),
                'original_name' => (string)($arch['original_name'] ?? ''),
                'size' => (int)($arch['size'] ?? 0),
                'reason' => (string)($arch['reason'] ?? 'deleted'),
                'archived_at' => (string)($arch['archived_at'] ?? ''),
                'kind' => (string)($arch['kind'] ?? 'file'),
                'original_url' => (string)($arch['original_url'] ?? ''),
            ];
        }
    }
    usort($pageArchive, function ($a, $b) {
        return strcmp($b['archived_at'], $a['archived_at']);
    });

    return [
        'page' => $scan['page'],
        'title' => $pageTitleOverride !== '' ? $pageTitleOverride : $scan['title'],
        'orig_title' => $scan['title'],
        'title_modified' => ($pageTitleOverride !== '' && $pageTitleOverride !== $scan['title']),
        'style' => $scan['style'],
        'updated_at' => (string)($pageCfg['updated_at'] ?? ''),
        'group_order' => $groupOrder,
        'section_order' => $sectionOrder,
        'groups' => $orderedGroups,
        'sections' => $allSections,
        'hidden_html' => $hiddenHtmlItems,
        'hidden_sections' => $hiddenSections,
        'archive' => $pageArchive,
    ];
}

/**
 * Дозволені розширення документів для завантаження.
 */
function vsp_docs_allowed_extensions()
{
    return [
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'rtf', 'txt', 'odt', 'ods', 'odp',
        'zip', 'rar', '7z',
        'jpg', 'jpeg', 'png', 'webp',
    ];
}

/**
 * Формує охайну українську назву документа з імені завантаженого файлу
 * (прибирає розширення, замінює підкреслення на пробіли, прибирає технічні суфікси "_1" або "(1)").
 */
function vsp_docs_suggest_title($originalName)
{
    $base = pathinfo((string)$originalName, PATHINFO_FILENAME);
    // Прибираємо дублікатні суфікси виду "_1", "_2", " (1)"
    $base = preg_replace('/(?:_\d+|\s*\(\d+\))$/u', '', $base);
    $base = str_replace('_', ' ', $base);
    $base = vsp_docs_clean_text($base);
    return $base !== '' ? $base : 'Документ';
}

/**
 * Перевіряє безпечність URL-посилання (дозволяє http/https або локальні відносні шляхи).
 */
function vsp_docs_validate_url($url)
{
    $url = trim((string)$url);
    if ($url === '' || strlen($url) > 2048) {
        return null;
    }
    if (preg_match('/^\s*(javascript|data|vbscript|file):/i', $url)) {
        return null;
    }
    if (preg_match('#^https?://#i', $url)) {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        return $url;
    }
    if (strpos($url, '/') === 0 || strpos($url, './') === 0) {
        if (strpos($url, '..') !== false) {
            return null;
        }
        return $url;
    }
    return null;
}

/**
 * Перевіряє та зберігає завантажений файл документа в /documents/uploads/<page-slug>/.
 */
function vsp_docs_save_uploaded_file($fileInfo, $page)
{
    if (!is_array($fileInfo) || !isset($fileInfo['error'])) {
        throw new RuntimeException('Файл не передано.');
    }

    $err = (int)$fileInfo['error'];
    if ($err !== UPLOAD_ERR_OK) {
        $errMap = [
            UPLOAD_ERR_INI_SIZE => 'Файл перевищує обмеження сервера (upload_max_filesize).',
            UPLOAD_ERR_FORM_SIZE => 'Файл завеликий.',
            UPLOAD_ERR_PARTIAL => 'Файл завантажився неповністю. Спробуйте ще раз.',
            UPLOAD_ERR_NO_FILE => 'Файл не вибрано.',
            UPLOAD_ERR_NO_TMP_DIR => 'На сервері відсутня тимчасова папка для завантажень.',
            UPLOAD_ERR_CANT_WRITE => 'Немає прав на запис файлу на сервері.',
        ];
        throw new RuntimeException($errMap[$err] ?? ('Помилка завантаження файлу (код ' . $err . ').'));
    }

    $tmpPath = (string)($fileInfo['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        throw new RuntimeException('Недійсний завантажений файл.');
    }

    $size = (int)($fileInfo['size'] ?? 0);
    if ($size <= 0) {
        throw new RuntimeException('Файл порожній.');
    }

    $cfg = vsp_load_config();
    $maxMb = max(15, (int)($cfg['max_doc_upload_mb'] ?? 50));
    $serverMax = vsp_ini_bytes((string)ini_get('upload_max_filesize'));
    $limitBytes = $maxMb * 1024 * 1024;
    if ($serverMax > 0 && $serverMax < $limitBytes) {
        $limitBytes = $serverMax;
    }
    if ($size > $limitBytes) {
        $mbShow = round($limitBytes / (1024 * 1024), 1);
        throw new RuntimeException("Файл перевищує дозволений ліміт ({$mbShow} МБ). Для великих файлів скористайтесь посиланням на Google Диск.");
    }

    $origName = (string)($fileInfo['name'] ?? 'document.pdf');
    $ext = strtolower((string)pathinfo($origName, PATHINFO_EXTENSION));
    if (!in_array($ext, vsp_docs_allowed_extensions(), true)) {
        throw new RuntimeException('Непідтримуваний тип файлу (.' . $ext . '). Дозволено: PDF, Word, Excel, PowerPoint, ZIP, JPG, PNG.');
    }

    // Базова перевірка заголовка / MIME для безпеки
    $head = (string)@file_get_contents($tmpPath, false, null, 0, 1024);
    if (stripos($head, '<?php') !== false || stripos($head, '<?=') !== false) {
        throw new RuntimeException('Файл відхилено з міркувань безпеки.');
    }

    if ($ext === 'pdf') {
        if (strpos($head, '%PDF-') === false) {
            throw new RuntimeException('Файл не є коректним PDF-документом.');
        }
    } elseif (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
        $imgInfo = @getimagesize($tmpPath);
        if ($imgInfo === false) {
            throw new RuntimeException('Файл не є коректним зображенням.');
        }
    }

    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = (string)@finfo_file($finfo, $tmpPath);
            @finfo_close($finfo);
            $blockedMimes = [
                'text/x-php',
                'application/x-httpd-php',
                'application/x-php',
                'text/html',
                'application/javascript',
                'text/javascript',
                'application/x-executable',
                'application/x-dosexec',
                'application/x-sh',
            ];
            if (in_array(strtolower($mime), $blockedMimes, true)) {
                throw new RuntimeException('Тип вмісту файлу заборонено з міркувань безпеки (' . $mime . ').');
            }
        }
    }

    vsp_docs_ensure_directories();
    $paths = vsp_docs_paths();
    $pageSlug = preg_replace('/\.html$/', '', $page);
    $pageSlug = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $pageSlug);
    if ($pageSlug === '') {
        $pageSlug = 'general';
    }

    $targetDir = $paths['uploads_dir'] . DIRECTORY_SEPARATOR . $pageSlug;
    if (!is_dir($targetDir)) {
        if (!@mkdir($targetDir, 0755, true)) {
            throw new RuntimeException('Не вдалося створити папку для завантажень сторінки.');
        }
    }

    $baseTitle = vsp_docs_suggest_title($origName);
    $asciiSlug = vsp_transliterate($baseTitle);
    $asciiSlug = preg_replace('/[^a-z0-9\-]+/', '-', strtolower($asciiSlug));
    $asciiSlug = trim((string)$asciiSlug, '-');
    if ($asciiSlug === '') {
        $asciiSlug = 'document';
    }
    if (strlen($asciiSlug) > 72) {
        $asciiSlug = rtrim(substr($asciiSlug, 0, 72), '-');
    }

    $stamp = date('Ymd_His') . '_' . bin2hex(random_bytes(2));
    $fileName = $asciiSlug . '_' . $stamp . '.' . $ext;
    $destPath = $targetDir . DIRECTORY_SEPARATOR . $fileName;

    if (!@move_uploaded_file($tmpPath, $destPath)) {
        throw new RuntimeException('Не вдалося зберегти завантажений файл на сервері.');
    }

    @chmod($destPath, 0644);

    return [
        'url' => $paths['uploads_url'] . '/' . $pageSlug . '/' . $fileName,
        'original_name' => basename($origName),
        'size' => $size,
        'ext' => $ext,
        'suggested_title' => $baseTitle,
        'version' => time(),
    ];
}

/**
 * Повертає реальний шлях на диску для URL із /documents/uploads/... (або null якщо це не наш завантажений файл).
 */
function vsp_docs_resolve_upload_path($url)
{
    $url = trim((string)$url);
    $cleanUrl = preg_replace('/[?#].*$/', '', $url);
    if (strpos($cleanUrl, '/documents/uploads/') !== 0) {
        return null;
    }

    $paths = vsp_docs_paths();
    $uploadsReal = realpath($paths['uploads_dir']);
    if ($uploadsReal === false) {
        return null;
    }

    $rel = substr($cleanUrl, strlen('/documents/uploads/'));
    $rel = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $rel);
    $candidate = $uploadsReal . DIRECTORY_SEPARATOR . $rel;
    $real = realpath($candidate);
    if ($real === false || !is_file($real)) {
        return null;
    }
    if (strpos($real, $uploadsReal . DIRECTORY_SEPARATOR) !== 0) {
        return null;
    }
    return $real;
}

/**
 * Безпечно переміщує завантажений файл (або запис) до приватного архіву data/docs-archive/.
 */
function vsp_docs_archive_entry(&$store, $entry)
{
    vsp_docs_ensure_directories();
    $paths = vsp_docs_paths();

    $archiveFileName = '';
    $url = (string)($entry['original_url'] ?? '');
    $diskPath = vsp_docs_resolve_upload_path($url);

    if ($diskPath !== null) {
        $baseName = basename($diskPath);
        $archiveFileName = date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '_' . $baseName;
        $dest = $paths['archive_dir'] . DIRECTORY_SEPARATOR . $archiveFileName;
        if (!@rename($diskPath, $dest)) {
            if (@copy($diskPath, $dest)) {
                @unlink($diskPath);
            } else {
                $archiveFileName = '';
            }
        }
    }

    $record = [
        'id' => 'arch_' . time() . '_' . bin2hex(random_bytes(3)),
        'page' => (string)($entry['page'] ?? ''),
        'section_id' => (string)($entry['section_id'] ?? ''),
        'section_title' => (string)($entry['section_title'] ?? ''),
        'title' => (string)($entry['title'] ?? ''),
        'kind' => (string)($entry['kind'] ?? 'file'),
        'icon' => (string)($entry['icon'] ?? 'file'),
        'original_url' => $url,
        'original_name' => (string)($entry['original_name'] ?? basename((string)preg_replace('/[?#].*$/', '', $url))),
        'size' => (int)($entry['size'] ?? 0),
        'archive_file' => $archiveFileName,
        'reason' => (string)($entry['reason'] ?? 'deleted'),
        'archived_at' => date('c'),
    ];

    if (!isset($store['archive']) || !is_array($store['archive'])) {
        $store['archive'] = [];
    }
    $store['archive'][] = $record;
    return $record;
}

/**
 * Відновлює запис з архіву назад у секцію сторінки.
 */
function vsp_docs_restore_archive_entry(&$store, $archiveId)
{
    $archive = isset($store['archive']) && is_array($store['archive']) ? $store['archive'] : [];
    $foundIdx = null;
    foreach ($archive as $idx => $rec) {
        if (is_array($rec) && ($rec['id'] ?? '') === $archiveId) {
            $foundIdx = $idx;
            break;
        }
    }
    if ($foundIdx === null) {
        throw new RuntimeException('Архівний запис не знайдено.');
    }

    $rec = $archive[$foundIdx];
    $page = (string)($rec['page'] ?? '');
    if (vsp_docs_validate_page($page) === null) {
        throw new RuntimeException('Сторінку для відновлення не знайдено.');
    }

    $paths = vsp_docs_paths();
    $restoredUrl = (string)($rec['original_url'] ?? '');

    if (!empty($rec['archive_file'])) {
        $archRealDir = realpath($paths['archive_dir']);
        $archPath = $archRealDir !== false
            ? realpath($archRealDir . DIRECTORY_SEPARATOR . basename((string)$rec['archive_file']))
            : false;

        if ($archPath === false || !is_file($archPath) || strpos($archPath, $archRealDir . DIRECTORY_SEPARATOR) !== 0) {
            throw new RuntimeException('Фізичний файл в архіві не знайдено.');
        }

        $pageSlug = preg_replace('/\.html$/', '', $page);
        $pageSlug = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $pageSlug);
        $targetDir = $paths['uploads_dir'] . DIRECTORY_SEPARATOR . $pageSlug;
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0755, true);
        }

        $origFile = basename((string)preg_replace('/[?#].*$/', '', $restoredUrl));
        if ($origFile === '' || !preg_match('/^[a-zA-Z0-9._\-]+$/', $origFile)) {
            $origFile = 'restored_' . time() . '.pdf';
        }
        $destPath = $targetDir . DIRECTORY_SEPARATOR . $origFile;
        if (is_file($destPath)) {
            $ext = pathinfo($origFile, PATHINFO_EXTENSION);
            $nameOnly = pathinfo($origFile, PATHINFO_FILENAME);
            $origFile = $nameOnly . '_restored_' . time() . ($ext !== '' ? ('.' . $ext) : '');
            $destPath = $targetDir . DIRECTORY_SEPARATOR . $origFile;
        }

        if (!@rename($archPath, $destPath)) {
            if (!@copy($archPath, $destPath)) {
                throw new RuntimeException('Не вдалося перенести файл з архіву.');
            }
            @unlink($archPath);
        }
        $restoredUrl = $paths['uploads_url'] . '/' . $pageSlug . '/' . $origFile;
    }

    $newItem = [
        'id' => 'doc_' . time() . '_' . bin2hex(random_bytes(3)),
        'title' => (string)($rec['title'] ?? 'Відновлений документ'),
        'href' => $restoredUrl,
        'kind' => (string)($rec['kind'] ?? 'file'),
        'icon' => (string)($rec['icon'] ?? 'file'),
        'original_name' => (string)($rec['original_name'] ?? ''),
        'size' => (int)($rec['size'] ?? 0),
        'created_at' => date('c'),
        'version' => time(),
    ];

    if (!isset($store['pages'][$page]) || !is_array($store['pages'][$page])) {
        $store['pages'][$page] = ['updated_at' => date('c'), 'sections' => [], 'custom_sections' => []];
    }

    $secId = (string)($rec['section_id'] ?? 'sec_0');
    $placed = false;

    // Спробуємо повернути у власну секцію, якщо вона існує
    if (strpos($secId, 'csec_') === 0 && !empty($store['pages'][$page]['custom_sections'])) {
        foreach ($store['pages'][$page]['custom_sections'] as &$cs) {
            if (($cs['id'] ?? '') === $secId) {
                if (!isset($cs['items']) || !is_array($cs['items'])) {
                    $cs['items'] = [];
                }
                array_unshift($cs['items'], $newItem);
                $placed = true;
                break;
            }
        }
        unset($cs);
    }

    // Інакше повертаємо у відповідну HTML-секцію (якщо є) або створюємо власну секцію
    if (!$placed) {
        $scan = vsp_docs_scan_page_html($page);
        $validSecIds = [];
        if ($scan !== null) {
            foreach ($scan['sections'] as $s) {
                $validSecIds[] = $s['id'];
            }
        }
        if (in_array($secId, $validSecIds, true)) {
            $targetSecId = $secId;
        } elseif (count($validSecIds) > 0) {
            $targetSecId = $validSecIds[0];
        } else {
            // Сторінка без HTML-секцій — додаємо в першу власну або створюємо
            if (empty($store['pages'][$page]['custom_sections'])) {
                $store['pages'][$page]['custom_sections'][] = [
                    'id' => 'csec_' . time() . '_' . bin2hex(random_bytes(2)),
                    'title' => (string)($rec['section_title'] ?: 'Документація'),
                    'position' => 'top',
                    'items' => [],
                ];
            }
            array_unshift($store['pages'][$page]['custom_sections'][0]['items'], $newItem);
            $placed = true;
        }

        if (!$placed) {
            if (!isset($store['pages'][$page]['sections'][$targetSecId])) {
                $store['pages'][$page]['sections'][$targetSecId] = ['order' => [], 'overrides' => [], 'added' => []];
            }
            array_unshift($store['pages'][$page]['sections'][$targetSecId]['added'], $newItem);
            if (!empty($store['pages'][$page]['sections'][$targetSecId]['order'])) {
                array_unshift($store['pages'][$page]['sections'][$targetSecId]['order'], 'd:' . $newItem['id']);
            }
        }
    }

    array_splice($store['archive'], $foundIdx, 1);
    $store['pages'][$page]['updated_at'] = date('c');
    vsp_docs_touch_recent($store, $page);

    return $newItem;
}

/**
 * Безповоротно видаляє запис і файл із приватного архіву.
 */
function vsp_docs_purge_archive_entry(&$store, $archiveId)
{
    $archive = isset($store['archive']) && is_array($store['archive']) ? $store['archive'] : [];
    $foundIdx = null;
    foreach ($archive as $idx => $rec) {
        if (is_array($rec) && ($rec['id'] ?? '') === $archiveId) {
            $foundIdx = $idx;
            break;
        }
    }
    if ($foundIdx === null) {
        throw new RuntimeException('Архівний запис не знайдено.');
    }

    $rec = $archive[$foundIdx];
    if (!empty($rec['archive_file'])) {
        $paths = vsp_docs_paths();
        $archRealDir = realpath($paths['archive_dir']);
        if ($archRealDir !== false) {
            $archPath = realpath($archRealDir . DIRECTORY_SEPARATOR . basename((string)$rec['archive_file']));
            if ($archPath !== false && is_file($archPath) && strpos($archPath, $archRealDir . DIRECTORY_SEPARATOR) === 0) {
                @unlink($archPath);
            }
        }
    }

    array_splice($store['archive'], $foundIdx, 1);
}

/**
 * Гарантує наявність ініціалізованого запису сторінки у сховищі.
 */
function vsp_docs_ensure_page_entry(&$store, $page)
{
    if (!isset($store['pages'][$page]) || !is_array($store['pages'][$page])) {
        $store['pages'][$page] = [
            'updated_at' => date('c'),
            'sections' => [],
            'custom_sections' => [],
        ];
    }
    if (!isset($store['pages'][$page]['sections']) || !is_array($store['pages'][$page]['sections'])) {
        $store['pages'][$page]['sections'] = [];
    }
    if (!isset($store['pages'][$page]['custom_sections']) || !is_array($store['pages'][$page]['custom_sections'])) {
        $store['pages'][$page]['custom_sections'] = [];
    }
}

/**
 * Гарантує наявність запису HTML-секції в сторінки.
 */
function vsp_docs_ensure_html_section(&$store, $page, $secId)
{
    vsp_docs_ensure_page_entry($store, $page);
    if (!isset($store['pages'][$page]['sections'][$secId]) || !is_array($store['pages'][$page]['sections'][$secId])) {
        $store['pages'][$page]['sections'][$secId] = [
            'order' => [],
            'overrides' => [],
            'added' => [],
        ];
    }
    $s = &$store['pages'][$page]['sections'][$secId];
    if (!isset($s['order']) || !is_array($s['order'])) {
        $s['order'] = [];
    }
    if (!isset($s['overrides']) || !is_array($s['overrides'])) {
        $s['overrides'] = [];
    }
    if (!isset($s['added']) || !is_array($s['added'])) {
        $s['added'] = [];
    }
}

/**
 * Формує актуальний масив порядку для HTML-секції, якщо він ще не заданий.
 */
function vsp_docs_current_order_for_section($page, $secId, $store)
{
    $merged = vsp_docs_get_merged_page($page, $store);
    if ($merged === null) {
        return [];
    }
    foreach ($merged['sections'] as $sec) {
        if ($sec['id'] === $secId) {
            $keys = [];
            foreach ($sec['items'] as $it) {
                $keys[] = $it['key'];
            }
            return $keys;
        }
    }
    return [];
}
