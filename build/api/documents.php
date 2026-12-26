<?php
/**
 * Публічний endpoint для динамічної синхронізації документів на HTML-сторінках сайту.
 * Повертає лише публічні зміни для вказаної сторінки (без архіву й службових шляхів).
 * Сумісно з PHP 7.4+ та PHP 8.x.
 */

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

$page = isset($_GET['page']) ? trim((string)$_GET['page']) : '';
if (!preg_match('/^[a-zA-Z0-9_\-]+\.html$/', $page)) {
    echo json_encode(['ok' => true, 'modified' => false], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$dataFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'documents.json';
if (!is_file($dataFile)) {
    echo json_encode(['ok' => true, 'modified' => false], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$raw = @file_get_contents($dataFile);
$decoded = json_decode((string)$raw, true);

if (!is_array($decoded) || empty($decoded['pages'][$page]) || !is_array($decoded['pages'][$page])) {
    echo json_encode(['ok' => true, 'modified' => false], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$pageCfg = $decoded['pages'][$page];
$publicSections = [];

if (!empty($pageCfg['sections']) && is_array($pageCfg['sections'])) {
    foreach ($pageCfg['sections'] as $secId => $sec) {
        if (!is_array($sec)) {
            continue;
        }
        $overrides = [];
        if (!empty($sec['overrides']) && is_array($sec['overrides'])) {
            foreach ($sec['overrides'] as $k => $ov) {
                if (!is_array($ov)) {
                    continue;
                }
                $entry = [];
                if (isset($ov['title'])) {
                    $entry['title'] = (string)$ov['title'];
                }
                if (isset($ov['href'])) {
                    $entry['href'] = (string)$ov['href'];
                }
                if (isset($ov['icon'])) {
                    $entry['icon'] = (string)$ov['icon'];
                }
                if (!empty($ov['hidden'])) {
                    $entry['hidden'] = true;
                }
                if (!empty($ov['version'])) {
                    $entry['version'] = (int)$ov['version'];
                }
                if (!empty($entry)) {
                    $overrides[$k] = $entry;
                }
            }
        }

        $added = [];
        if (!empty($sec['added']) && is_array($sec['added'])) {
            foreach ($sec['added'] as $it) {
                if (!is_array($it) || empty($it['id'])) {
                    continue;
                }
                $added[] = [
                    'id' => (string)$it['id'],
                    'title' => (string)($it['title'] ?? ''),
                    'href' => (string)($it['href'] ?? ''),
                    'icon' => (string)($it['icon'] ?? 'file'),
                    'version' => (int)($it['version'] ?? 0),
                ];
            }
        }

        $order = isset($sec['order']) && is_array($sec['order']) ? array_values($sec['order']) : [];
        $secTitle = isset($sec['title']) ? trim((string)$sec['title']) : '';
        $secHidden = !empty($sec['hidden']);

        if (!empty($overrides) || !empty($added) || !empty($order) || $secTitle !== '' || $secHidden) {
            $pubSec = [
                'order' => $order,
                'overrides' => $overrides,
                'added' => $added,
            ];
            if ($secTitle !== '') {
                $pubSec['title'] = $secTitle;
            }
            if ($secHidden) {
                $pubSec['hidden'] = true;
            }
            $publicSections[$secId] = $pubSec;
        }
    }
}

$publicCustom = [];
if (!empty($pageCfg['custom_sections']) && is_array($pageCfg['custom_sections'])) {
    foreach ($pageCfg['custom_sections'] as $cs) {
        if (!is_array($cs) || empty($cs['id'])) {
            continue;
        }
        $items = [];
        if (!empty($cs['items']) && is_array($cs['items'])) {
            foreach ($cs['items'] as $it) {
                if (!is_array($it) || empty($it['id'])) {
                    continue;
                }
                $items[] = [
                    'id' => (string)$it['id'],
                    'title' => (string)($it['title'] ?? ''),
                    'href' => (string)($it['href'] ?? ''),
                    'icon' => (string)($it['icon'] ?? 'file'),
                    'version' => (int)($it['version'] ?? 0),
                ];
            }
        }
        $publicCustom[] = [
            'id' => (string)$cs['id'],
            'title' => (string)($cs['title'] ?? 'Документація'),
            'position' => ((string)($cs['position'] ?? 'top') === 'bottom') ? 'bottom' : 'top',
            'heading_style' => ((string)($cs['heading_style'] ?? 'main') === 'sub') ? 'sub' : 'main',
            'parent_group_id' => (string)($cs['parent_group_id'] ?? ''),
            'items' => $items,
        ];
    }
}

$sectionOrder = isset($pageCfg['section_order']) && is_array($pageCfg['section_order'])
    ? array_values($pageCfg['section_order'])
    : [];
$groupOrder = isset($pageCfg['group_order']) && is_array($pageCfg['group_order'])
    ? array_values($pageCfg['group_order'])
    : [];
$pageTitle = isset($pageCfg['page_title']) ? trim((string)$pageCfg['page_title']) : '';
$publicGroupOverrides = [];
if (!empty($pageCfg['group_overrides']) && is_array($pageCfg['group_overrides'])) {
    foreach ($pageCfg['group_overrides'] as $gid => $gov) {
        if (!is_array($gov)) {
            continue;
        }
        $entry = [];
        if (isset($gov['title']) && trim((string)$gov['title']) !== '') {
            $entry['title'] = trim((string)$gov['title']);
        }
        if (!empty($gov['hidden'])) {
            $entry['hidden'] = true;
        }
        if (!empty($entry)) {
            $publicGroupOverrides[$gid] = $entry;
        }
    }
}

if (empty($publicSections) && empty($publicCustom) && empty($sectionOrder) && empty($groupOrder) && $pageTitle === '' && empty($publicGroupOverrides)) {
    echo json_encode(['ok' => true, 'modified' => false], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

echo json_encode([
    'ok' => true,
    'modified' => true,
    'page_title' => $pageTitle,
    'group_overrides' => $publicGroupOverrides,
    'group_order' => $groupOrder,
    'section_order' => $sectionOrder,
    'sections' => $publicSections,
    'custom_sections' => $publicCustom,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
