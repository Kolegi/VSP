<?php
/**
 * Публічний endpoint для підвантаження свіжих новин у стрічку (pagination.js).
 * Повертає ЛИШЕ опубліковані новини (чернетки приховані) і забороняє кешування.
 * Сумісно з PHP 7.4+ та PHP 8.x.
 */

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

$dataFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'news.json';

if (!is_file($dataFile)) {
    echo json_encode(['ok' => true, 'items' => []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$raw = @file_get_contents($dataFile);
$decoded = json_decode((string)$raw, true);

if (!is_array($decoded) || !isset($decoded['items']) || !is_array($decoded['items'])) {
    echo json_encode(['ok' => true, 'items' => []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$publicItems = [];
foreach ($decoded['items'] as $item) {
    if (!is_array($item)) {
        continue;
    }
    if (($item['status'] ?? 'published') !== 'published') {
        continue;
    }

    $slug = (string)($item['slug'] ?? ($item['id'] ?? ''));
    if ($slug === '') {
        continue;
    }

    $images = is_array($item['images'] ?? null) ? $item['images'] : [];
    $coverObj = (!empty($item['cover']) && is_array($item['cover']))
        ? $item['cover']
        : (isset($images[0]) && is_array($images[0]) ? $images[0] : null);

    $coverUrl = '/image/news-1.png';
    if ($coverObj !== null) {
        $candidate = !empty($coverObj['thumb']) ? (string)$coverObj['thumb'] : (string)($coverObj['url'] ?? '');
        if ($candidate !== '') {
            $coverUrl = $candidate;
        }
    }

    $title = (string)($item['title'] ?? '');
    $excerpt = (string)($item['excerpt'] ?? '');

    $publicItems[] = [
        'id' => $slug,
        'mode' => (string)($item['mode'] ?? 'photos'),
        'link' => '/news-item.php?id=' . rawurlencode($slug),
        'image' => $coverUrl,
        'img_descr' => $title !== '' ? $title : 'Новина',
        'title' => $title,
        'content' => $excerpt,
        'date' => (string)($item['date'] ?? ''),
        'images_count' => count($images),
        'is_dynamic' => true,
    ];
}

echo json_encode([
    'ok' => true,
    'items' => $publicItems,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
