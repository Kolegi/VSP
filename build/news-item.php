<?php
/**
 * Універсальна сторінка перегляду новини (замінює створення сотень .html файлів).
 * Підтримує:
 *  - швидкі новини-картинки (images);
 *  - повноцінні блочні статті (blocks: text / image з підписом / gallery).
 * Сумісна з PHP 7.4+ та PHP 8.x.
 */

define('VSP_ADMIN_INIT', true);
require_once __DIR__ . '/includes/news-helpers.php';

// Запускаємо сесію ЛИШЕ для адміністратора (перегляд чернеток або наявна cookie адмінки),
// щоб звичайні відвідувачі не створювали сесійних файлів на сервері
$previewRequested = !empty($_GET['preview']);
$hasAdminCookie = !empty($_COOKIE['VSP_NEWS_ADM']);
if ($previewRequested || $hasAdminCookie) {
    vsp_start_session();
}

$cfg = vsp_load_config();
$store = vsp_read_news_store();
$items = $store['items'];

$id = isset($_GET['id']) ? trim((string)$_GET['id']) : '';
$previewMode = $previewRequested && vsp_is_authenticated();
$adminBackUrl = ($previewMode && !empty($_SESSION['vsp_admin_url']))
    ? (string)$_SESSION['vsp_admin_url']
    : '/admin/';

$news = null;
if ($id !== '') {
    foreach ($items as $item) {
        if ((string)($item['slug'] ?? ($item['id'] ?? '')) === $id) {
            if (($item['status'] ?? 'published') === 'published' || $previewMode) {
                $news = $item;
            }
            break;
        }
    }
}

$isDraftPreview = $news !== null && (($news['status'] ?? 'published') === 'draft');

if ($news === null) {
    http_response_code(404);
}

$siteName = (string)($cfg['site_name'] ?? 'Новоушицький фаховий коледж');
$siteUrl = rtrim((string)($cfg['site_url'] ?? 'https://ntpu.org.ua'), '/');

$title = ($news !== null && !empty($news['title'])) ? (string)$news['title'] : 'Новини';
$pageTitle = ($news !== null && !empty($news['title'])) ? ($title . ' — ' . $siteName) : ('Новини — ' . $siteName);
$description = ($news !== null && !empty($news['excerpt'])) ? (string)$news['excerpt'] : $siteName;
$images = ($news !== null && is_array($news['images'] ?? null)) ? $news['images'] : [];
$blocks = ($news !== null && is_array($news['blocks'] ?? null)) ? $news['blocks'] : [];
$hasBlocks = count($blocks) > 0;
$contentHtml = ($news !== null && !empty($news['content_html'])) ? (string)$news['content_html'] : '';
$formattedDate = ($news !== null && !empty($news['date'])) ? vsp_format_date_uk((string)$news['date']) : '';
$isEditorialArticle = ($news !== null) && ($hasBlocks || !empty($news['title']) || $contentHtml !== '');

// Збираємо єдиний список фото для повноекранного лайтбоксу (з підписами)
$lightboxItems = [];
if ($hasBlocks) {
    foreach ($blocks as $bIdx => $block) {
        $bType = (string)($block['type'] ?? '');
        if ($bType === 'image' && !empty($block['url'])) {
            $blocks[$bIdx]['_lb_index'] = count($lightboxItems);
            $lightboxItems[] = [
                'url' => (string)$block['url'],
                'caption' => (string)($block['caption'] ?? ''),
            ];
        } elseif ($bType === 'gallery' && !empty($block['images']) && is_array($block['images'])) {
            $galCaption = (string)($block['caption'] ?? '');
            foreach ($block['images'] as $gIdx => $gImg) {
                if (!empty($gImg['url'])) {
                    $blocks[$bIdx]['images'][$gIdx]['_lb_index'] = count($lightboxItems);
                    $lightboxItems[] = [
                        'url' => (string)$gImg['url'],
                        'caption' => $galCaption,
                    ];
                }
            }
        }
    }
} else {
    foreach ($images as $iIdx => $img) {
        if (!empty($img['url'])) {
            $images[$iIdx]['_lb_index'] = count($lightboxItems);
            $lightboxItems[] = [
                'url' => (string)$img['url'],
                'caption' => '',
            ];
        }
    }
}

$totalPhotosCount = count($lightboxItems);

// Open Graph обкладинка
$ogImage = $siteUrl . '/image/svg/logo.svg';
$coverUrlForOg = '';
if ($news !== null && !empty($news['cover']['url'])) {
    $coverUrlForOg = (string)$news['cover']['url'];
} elseif (!empty($lightboxItems[0]['url'])) {
    $coverUrlForOg = (string)$lightboxItems[0]['url'];
}
if ($coverUrlForOg !== '') {
    $ogImage = (strpos($coverUrlForOg, 'http') === 0) ? $coverUrlForOg : ($siteUrl . $coverUrlForOg);
}
$ogUrl = $siteUrl . '/news-item.php?id=' . rawurlencode($id);
?>
<!doctype html>
<html lang="uk">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?></title>

    <meta name="description" content="<?php echo htmlspecialchars($description, ENT_QUOTES, 'UTF-8'); ?>" />
    <meta name="keywords" content="Новини, Новоушицький коледж, ВСП НФК ЗВО ПДУ" />
    <meta name="author" content="<?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?>" />
    <?php if ($isDraftPreview): ?>
    <meta name="robots" content="noindex, nofollow" />
    <?php endif; ?>

    <meta property="og:title" content="<?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?>" />
    <meta property="og:description" content="<?php echo htmlspecialchars($description, ENT_QUOTES, 'UTF-8'); ?>" />
    <meta property="og:type" content="article" />
    <meta property="og:url" content="<?php echo htmlspecialchars($ogUrl, ENT_QUOTES, 'UTF-8'); ?>" />
    <meta property="og:image" content="<?php echo htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8'); ?>" />

    <link rel="icon" type="image/png" sizes="32x32" href="/image/favicon/favicon-32x32.png" />
    <link rel="stylesheet" href="/style.css" />
  </head>

  <body>
    <div id="header-container"></div>

    <?php if ($isDraftPreview): ?>
    <div style="background:#FEF3C7;border-bottom:1px solid #F59E0B;color:#92400E;padding:10px 16px;text-align:center;font-size:14px;">
      <strong>Режим попереднього перегляду (Чернетка):</strong> цю новину бачите лише ви як адміністратор.
      <a href="<?php echo htmlspecialchars($adminBackUrl, ENT_QUOTES, 'UTF-8'); ?>" style="margin-left:10px;text-decoration:underline;font-weight:600;">Повернутися в адмінку</a>
    </div>
    <?php endif; ?>

    <div class="breadcrumbs">
      <div class="wrapper">
        <div class="flex items-center gap-2">
          <a href="/" class="text-xs text-grey-03 hover:text-main">Головна</a>
          <p class="text-xs text-grey-03">/</p>
          <a href="/news.html" class="text-xs text-grey-03 hover:text-main">Новини</a>
          <?php if ($news !== null && !empty($news['title'])): ?>
          <p class="text-xs text-grey-03">/</p>
          <span class="text-xs text-grey-05"><?php echo htmlspecialchars((string)$news['title'], ENT_QUOTES, 'UTF-8'); ?></span>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="title-page">
      <div class="wrapper flex flex-col gap-6" style="padding-bottom: 64px;">

        <?php if ($news === null): ?>
          <div style="padding: 48px 0; text-align: center;">
            <h1 class="text-4xl text-grey-02" style="margin-bottom: 12px;">Новину не знайдено</h1>
            <p class="text-base text-grey-04" style="margin-bottom: 24px;">
              Можливо, новину було переміщено або видалено.
            </p>
            <a
              href="/news.html"
              class="inline-flex items-center justify-center rounded-[30px] bg-[#079F5D] text-white px-8 py-3 text-sm"
            >
              ← Повернутися до всіх новин
            </a>
          </div>
        <?php else: ?>

          <!-- Головний заголовок та дата (завжди від лівого краю .wrapper, як на всіх сторінках сайту) -->
          <div class="vsp-article-header">
            <?php if (!empty($news['title'])): ?>
              <h1 class="vsp-article-title">
                <?php echo htmlspecialchars((string)$news['title'], ENT_QUOTES, 'UTF-8'); ?>
              </h1>
            <?php else: ?>
              <h1 class="text-6xl text-grey-02">Новини</h1>
            <?php endif; ?>

            <?php if ($formattedDate !== ''): ?>
              <div class="flex items-center gap-3 text-sm text-grey-05">
                <span><?php echo htmlspecialchars($formattedDate, ENT_QUOTES, 'UTF-8'); ?></span>
                <?php if ($totalPhotosCount > 1): ?>
                  <span>·</span>
                  <span><?php echo $totalPhotosCount; ?> фото (натисніть для збільшення)</span>
                <?php endif; ?>
              </div>
            <?php endif; ?>
          </div>

          <?php if ($hasBlocks): ?>
            <!-- ===== БЛОЧНА СТАТТЯ (ТЕКСТ + ФОТО + ГАЛЕРЕЇ В БУДЬ-ЯКОМУ ПОРЯДКУ) ===== -->
            <div class="vsp-article-flow">
              <?php foreach ($blocks as $block): ?>
                <?php $bType = (string)($block['type'] ?? ''); ?>

                <?php if ($bType === 'text' && !empty($block['html'])): ?>
                  <div class="vsp-article-body">
                    <?php echo $block['html']; ?>
                  </div>

                <?php elseif ($bType === 'image' && !empty($block['url'])): ?>
                  <?php
                    $imgUrl = htmlspecialchars((string)$block['url'], ENT_QUOTES, 'UTF-8');
                    $imgAlt = htmlspecialchars((string)($block['alt'] ?? $title), ENT_QUOTES, 'UTF-8');
                    $caption = trim((string)($block['caption'] ?? ''));
                    $lbIdx = (int)($block['_lb_index'] ?? 0);
                  ?>
                  <figure class="vsp-figure">
                    <button
                      type="button"
                      data-lightbox-index="<?php echo $lbIdx; ?>"
                      class="block w-full text-left cursor-zoom-in border-0 bg-transparent p-0"
                      title="Натисніть, щоб відкрити на весь екран"
                    >
                      <img
                        src="<?php echo $imgUrl; ?>"
                        alt="<?php echo $imgAlt; ?>"
                        <?php echo $lbIdx > 0 ? 'loading="lazy"' : ''; ?>
                        class="transition hover:scale-[1.01]"
                      />
                    </button>
                    <?php if ($caption !== ''): ?>
                      <figcaption class="vsp-figcaption"><?php echo htmlspecialchars($caption, ENT_QUOTES, 'UTF-8'); ?></figcaption>
                    <?php endif; ?>
                  </figure>

                <?php elseif ($bType === 'gallery' && !empty($block['images']) && is_array($block['images'])): ?>
                  <?php
                    $gImgs = $block['images'];
                    $gCount = count($gImgs);
                    $colsClass = ($gCount === 2 || $gCount === 4) ? 'vsp-gallery-cols-2' : 'vsp-gallery-cols-3';
                    $galCaption = trim((string)($block['caption'] ?? ''));
                  ?>
                  <figure class="m-0">
                    <div class="vsp-gallery-grid <?php echo $colsClass; ?>">
                      <?php foreach ($gImgs as $gImg): ?>
                        <?php
                          $thumbSrc = htmlspecialchars((string)($gImg['thumb'] ?? ($gImg['url'] ?? '')), ENT_QUOTES, 'UTF-8');
                          $gAlt = htmlspecialchars((string)($gImg['alt'] ?? $title), ENT_QUOTES, 'UTF-8');
                          $lbIdx = (int)($gImg['_lb_index'] ?? 0);
                        ?>
                        <button
                          type="button"
                          data-lightbox-index="<?php echo $lbIdx; ?>"
                          class="vsp-gallery-tile"
                          title="Натисніть, щоб відкрити на весь екран"
                        >
                          <img src="<?php echo $thumbSrc; ?>" alt="<?php echo $gAlt; ?>" loading="lazy" />
                        </button>
                      <?php endforeach; ?>
                    </div>
                    <?php if ($galCaption !== ''): ?>
                      <figcaption class="vsp-figcaption"><?php echo htmlspecialchars($galCaption, ENT_QUOTES, 'UTF-8'); ?></figcaption>
                    <?php endif; ?>
                  </figure>
                <?php endif; ?>
              <?php endforeach; ?>
            </div>

          <?php else: ?>
            <!-- ===== ШВИДКА НОВИНА-КАРТИНКА (АБО ПОПЕРЕДНІЙ ФОРМАТ) ===== -->
            <?php if ($contentHtml !== ''): ?>
              <div class="vsp-article-body">
                <?php echo $contentHtml; ?>
              </div>
            <?php endif; ?>

            <?php if (count($images) > 0): ?>
              <div id="vsp-news-gallery" class="flex flex-col gap-8" style="margin-top: 8px;">
                <?php foreach ($images as $idx => $img): ?>
                  <?php
                    $imgUrl = htmlspecialchars((string)($img['url'] ?? ''), ENT_QUOTES, 'UTF-8');
                    $imgAlt = htmlspecialchars((string)($img['alt'] ?? $title), ENT_QUOTES, 'UTF-8');
                    $lbIdx = (int)($img['_lb_index'] ?? $idx);
                  ?>
                  <figure class="vsp-figure">
                    <button
                      type="button"
                      data-lightbox-index="<?php echo $lbIdx; ?>"
                      class="block w-full text-left cursor-zoom-in border-0 bg-transparent p-0"
                      title="Натисніть, щоб відкрити на весь екран"
                    >
                      <img
                        src="<?php echo $imgUrl; ?>"
                        alt="<?php echo $imgAlt; ?>"
                        <?php echo $idx > 0 ? 'loading="lazy"' : ''; ?>
                        class="transition hover:scale-[1.01]"
                      />
                    </button>
                  </figure>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          <?php endif; ?>

          <!-- Кнопка повернення до списку новин (без розділювальної лінії) -->
          <div class="<?php echo $isEditorialArticle ? 'vsp-reading-col' : ''; ?>" style="margin-top: 24px;">
            <a
              href="/news.html"
              class="inline-flex h-[48px] px-[28px] items-center justify-center rounded-[30px] text-grey-02 bg-[#F5F3F0] hover:bg-[#E7E4E0] transition"
            >
              ← Усі новини коледжу
            </a>
          </div>

        <?php endif; ?>
      </div>
    </div>

    <!-- Повноекранний лайтбокс із перемиканням фото та підписами -->
    <div id="vsp-lightbox" class="vsp-lightbox" role="dialog" aria-modal="true" aria-label="Перегляд фото">
      <div id="vsp-lb-counter" class="vsp-lb-counter"></div>
      <button type="button" id="vsp-lb-close" class="vsp-lb-btn vsp-lb-close" aria-label="Закрити">✕</button>
      <button type="button" id="vsp-lb-prev" class="vsp-lb-btn vsp-lb-prev" aria-label="Попереднє фото">‹</button>
      <img id="vsp-lb-img" src="" alt="Новина" />
      <div id="vsp-lb-caption" class="vsp-lb-caption" style="display:none;"></div>
      <button type="button" id="vsp-lb-next" class="vsp-lb-btn vsp-lb-next" aria-label="Наступне фото">›</button>
    </div>

    <div id="footer-container"></div>

    <script src="/js/componets.js"></script>
    <script>
      (function () {
        var items = <?php echo json_encode($lightboxItems, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;
        if (!items || items.length === 0) return;

        var lb = document.getElementById("vsp-lightbox");
        var lbImg = document.getElementById("vsp-lb-img");
        var lbCaption = document.getElementById("vsp-lb-caption");
        var lbClose = document.getElementById("vsp-lb-close");
        var lbPrev = document.getElementById("vsp-lb-prev");
        var lbNext = document.getElementById("vsp-lb-next");
        var lbCounter = document.getElementById("vsp-lb-counter");
        var currentIndex = 0;

        function renderLightbox() {
          var current = items[currentIndex];
          lbImg.src = current.url;
          if (current.caption) {
            lbCaption.textContent = current.caption;
            lbCaption.style.display = "block";
          } else {
            lbCaption.style.display = "none";
          }
          var multi = items.length > 1;
          lbPrev.style.display = multi ? "flex" : "none";
          lbNext.style.display = multi ? "flex" : "none";
          lbCounter.style.display = multi ? "block" : "none";
          if (multi) {
            lbCounter.textContent = (currentIndex + 1) + " / " + items.length;
          }
        }

        function openLightbox(idx) {
          currentIndex = Math.max(0, Math.min(items.length - 1, idx));
          renderLightbox();
          lb.classList.add("is-open");
          document.body.style.overflow = "hidden";
        }

        function closeLightbox() {
          lb.classList.remove("is-open");
          document.body.style.overflow = "";
        }

        function step(delta) {
          currentIndex = (currentIndex + delta + items.length) % items.length;
          renderLightbox();
        }

        document.querySelectorAll("[data-lightbox-index]").forEach(function (btn) {
          btn.addEventListener("click", function () {
            openLightbox(parseInt(btn.getAttribute("data-lightbox-index"), 10) || 0);
          });
        });

        lbClose.addEventListener("click", closeLightbox);
        lbPrev.addEventListener("click", function (e) { e.stopPropagation(); step(-1); });
        lbNext.addEventListener("click", function (e) { e.stopPropagation(); step(1); });
        lb.addEventListener("click", function (e) {
          if (e.target === lb) closeLightbox();
        });

        document.addEventListener("keydown", function (e) {
          if (!lb.classList.contains("is-open")) return;
          if (e.key === "Escape") closeLightbox();
          if (e.key === "ArrowLeft" && items.length > 1) step(-1);
          if (e.key === "ArrowRight" && items.length > 1) step(1);
        });
      })();
    </script>
  </body>
</html>
