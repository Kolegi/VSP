<?php
/**
 * Міні-адмінка новин ВСП «Новоушицький фаховий коледж ЗВО «ПДУ».
 * Сумісна з PHP 7.4+ та PHP 8.x.
 */

define('VSP_ADMIN_INIT', true);
define('VSP_ADMIN_DIR', __DIR__);
require_once dirname(__DIR__) . '/includes/news-helpers.php';

vsp_ensure_directories();
vsp_start_session();

$cfg = vsp_load_config();
$csrf = vsp_csrf_token();
$isAuth = vsp_is_authenticated();
$adminUser = $isAuth ? (string)($_SESSION['vsp_user'] ?? $cfg['admin_user']) : '';
$today = date('Y-m-d');
$todayDisplay = date('d.m.Y');

// Заголовки безпеки
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
?>
<!doctype html>
<html lang="uk">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="robots" content="noindex, nofollow" />
  <title>Панель новин — <?php echo htmlspecialchars((string)$cfg['site_name'], ENT_QUOTES, 'UTF-8'); ?></title>
  <link rel="icon" type="image/png" sizes="32x32" href="/image/favicon/favicon-32x32.png" />
  <link rel="stylesheet" href="./assets/admin.css?v=15" />
</head>
<body class="min-h-screen bg-surface-100 text-ink-900">

  <!-- ==================== ЕКРАН ВХОДУ ==================== -->
  <div id="login-view" class="<?php echo $isAuth ? 'hidden' : 'flex'; ?> min-h-screen items-center justify-center p-4">
    <div class="w-full max-w-md rounded-2xl bg-white p-8 shadow-sm border border-surface-200">
      <div class="flex flex-col items-center text-center mb-8">
        <div class="w-16 h-16 rounded-2xl bg-brand-50 flex items-center justify-center mb-4 border border-brand-100">
          <img src="/image/svg/logo.svg" alt="Логотип коледжу" class="w-11 h-11 object-contain" onerror="this.style.display='none'" />
        </div>
        <h1 class="text-2xl font-bold text-ink-900">Панель новин</h1>
        <p class="text-sm text-ink-400 mt-1">ВСП «Новоушицький фаховий коледж ЗВО «ПДУ»</p>
      </div>

      <div id="login-error" class="hidden mb-4 rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700"></div>

      <form id="login-form" class="space-y-4">
        <div>
          <label for="login-username" class="block text-sm font-medium text-ink-700 mb-1.5">Логін</label>
          <input
            type="text"
            id="login-username"
            name="username"
            autocomplete="username"
            required
            placeholder="admin"
            class="w-full rounded-xl border border-gray-300 bg-white px-4 py-2.5 text-sm text-ink-900 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20"
          />
        </div>
        <div>
          <label for="login-password" class="block text-sm font-medium text-ink-700 mb-1.5">Пароль</label>
          <div class="relative">
            <input
              type="password"
              id="login-password"
              name="password"
              autocomplete="current-password"
              required
              placeholder="Введіть пароль"
              class="w-full rounded-xl border border-gray-300 bg-white px-4 py-2.5 pr-11 text-sm text-ink-900 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20"
            />
            <button
              type="button"
              id="toggle-login-pass"
              class="absolute right-3 top-1/2 -translate-y-1/2 text-ink-400 hover:text-ink-700 p-1"
              title="Показати / приховати пароль"
            >
              <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
              </svg>
            </button>
          </div>
        </div>
        <button
          type="submit"
          id="login-submit"
          class="w-full rounded-xl bg-brand-600 px-4 py-3 text-sm font-semibold text-white hover:bg-brand-700 transition focus:outline-none focus:ring-2 focus:ring-brand-600/40 disabled:opacity-60"
        >
          Увійти в панель
        </button>
      </form>

      <div class="mt-6 pt-5 border-t border-surface-200 flex items-center justify-between text-xs text-ink-400">
        <a href="/news.html" class="hover:text-brand-600 transition">← Повернутися на сайт</a>
        <span>Окремий доступ редактора</span>
      </div>
    </div>
  </div>

  <!-- ==================== ОСНОВНА ПАНЕЛЬ ==================== -->
  <div id="app-view" class="<?php echo $isAuth ? 'block' : 'hidden'; ?> min-h-screen flex flex-col">

    <!-- Верхня навігація -->
    <header class="sticky top-0 z-30 bg-white/95 backdrop-blur border-b border-surface-200">
      <div class="max-w-6xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-4">
        <div class="flex items-center gap-3 min-w-0">
          <img src="/image/svg/logo.svg" alt="Лого" class="w-9 h-9 object-contain shrink-0" onerror="this.style.display='none'" />
          <div class="min-w-0">
            <div class="text-sm sm:text-base font-bold text-ink-900 truncate">Панель керування</div>
            <div class="text-xs text-ink-400 hidden sm:block truncate">ВСП НФК ЗВО ПДУ</div>
          </div>
        </div>

        <!-- Вкладки -->
        <nav class="hidden md:flex items-center gap-1 bg-surface-100 p-1 rounded-xl">
          <button type="button" data-tab="news" class="nav-tab px-4 py-1.5 rounded-lg text-sm font-medium transition bg-white text-ink-900 shadow-sm">
            Новини <span id="tab-news-count" class="ml-1 text-xs px-1.5 py-0.5 rounded-full bg-brand-50 text-brand-700">0</span>
          </button>
          <button type="button" data-tab="docs" class="nav-tab px-4 py-1.5 rounded-lg text-sm font-medium text-ink-500 hover:text-ink-900 transition">
            Документи <span id="tab-docs-count" class="ml-1 text-xs px-1.5 py-0.5 rounded-full bg-surface-200 text-ink-600 hidden">0</span>
          </button>
          <button type="button" data-tab="guide" class="nav-tab px-4 py-1.5 rounded-lg text-sm font-medium text-ink-500 hover:text-ink-900 transition">
            Інструкція
          </button>
          <button type="button" data-tab="settings" class="nav-tab px-4 py-1.5 rounded-lg text-sm font-medium text-ink-500 hover:text-ink-900 transition">
            Налаштування
          </button>
        </nav>

        <!-- Дії -->
        <div class="flex items-center gap-2 sm:gap-3">
          <a
            href="/news.html"
            target="_blank"
            class="hidden sm:inline-flex items-center gap-1 rounded-xl border border-surface-200 bg-white px-3 py-2 text-sm text-ink-700 hover:bg-surface-100 transition"
            title="Відкрити сторінку новин на сайті"
          >
            <span>Сайт</span>
            <svg class="w-3.5 h-3.5 text-ink-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
            </svg>
          </a>

          <button
            type="button"
            id="btn-logout"
            class="rounded-xl border border-surface-200 bg-white px-3 py-2 text-sm text-ink-500 hover:text-red-600 hover:border-red-200 transition"
            title="Вийти з адмінки"
          >
            Вийти
          </button>
        </div>
      </div>

      <!-- Мобільні вкладки -->
      <div class="md:hidden border-t border-surface-200 px-4 py-2 flex items-center gap-2 overflow-x-auto bg-white">
        <button type="button" data-tab="news" class="nav-tab-mobile px-3.5 py-1.5 rounded-lg text-xs font-medium bg-brand-50 text-brand-700">
          Новини
        </button>
        <button type="button" data-tab="docs" class="nav-tab-mobile px-3.5 py-1.5 rounded-lg text-xs font-medium text-ink-500">
          Документи
        </button>
        <button type="button" data-tab="guide" class="nav-tab-mobile px-3.5 py-1.5 rounded-lg text-xs font-medium text-ink-500">
          Інструкція
        </button>
        <button type="button" data-tab="settings" class="nav-tab-mobile px-3.5 py-1.5 rounded-lg text-xs font-medium text-ink-500">
          Налаштування
        </button>
        <a href="/news.html" target="_blank" class="ml-auto text-xs text-brand-600 font-medium whitespace-nowrap">
          На сайт ↗
        </a>
      </div>
    </header>

    <!-- Контент -->
    <main class="flex-1 max-w-6xl w-full mx-auto px-4 sm:px-6 py-6 sm:py-8">

      <!-- ============ ВКЛАДКА 1: НОВИНИ ============ -->
      <section id="tab-panel-news" class="space-y-6">

        <!-- Статистика -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
          <div class="rounded-2xl bg-white p-4 sm:p-5 border border-surface-200">
            <div class="text-xs font-medium text-ink-400">Новин у панелі</div>
            <div id="stat-total" class="text-2xl font-bold text-ink-900 mt-1">0</div>
          </div>
          <div class="rounded-2xl bg-white p-4 sm:p-5 border border-surface-200">
            <div class="text-xs font-medium text-ink-400">Опубліковано</div>
            <div id="stat-published" class="text-2xl font-bold text-brand-600 mt-1">0</div>
          </div>
          <div class="rounded-2xl bg-white p-4 sm:p-5 border border-surface-200">
            <div class="text-xs font-medium text-ink-400">Чернеток</div>
            <div id="stat-drafts" class="text-2xl font-bold text-amber-600 mt-1">0</div>
          </div>
          <div class="rounded-2xl bg-white p-4 sm:p-5 border border-surface-200">
            <div class="text-xs font-medium text-ink-400">Завантажено фото</div>
            <div id="stat-images" class="text-2xl font-bold text-ink-900 mt-1">0</div>
          </div>
        </div>

        <!-- Пошук і фільтри -->
        <div class="flex flex-col sm:flex-row gap-3 items-stretch sm:items-center justify-between">
          <div class="relative flex-1 max-w-md">
            <svg class="w-4 h-4 text-ink-400 absolute left-3.5 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35m1.85-5.15a7 7 0 11-14 0 7 7 0 0114 0z" />
            </svg>
            <input
              type="text"
              id="search-news"
              placeholder="Пошук за назвою, текстом, датою або папкою..."
              class="w-full rounded-xl border border-surface-200 bg-white pl-10 pr-4 py-2.5 text-sm focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20"
            />
          </div>

          <div class="flex items-center gap-2.5 flex-wrap self-start sm:self-auto">
            <div class="flex items-center gap-1.5 bg-white p-1 rounded-xl border border-surface-200">
              <button type="button" data-filter="all" class="filter-btn px-3 py-1.5 rounded-lg text-xs font-medium bg-ink-900 text-white">Усі</button>
              <button type="button" data-filter="published" class="filter-btn px-3 py-1.5 rounded-lg text-xs font-medium text-ink-500 hover:text-ink-900">Опубліковані</button>
              <button type="button" data-filter="draft" class="filter-btn px-3 py-1.5 rounded-lg text-xs font-medium text-ink-500 hover:text-ink-900">Чернетки</button>
            </div>

            <button
              type="button"
              id="btn-new-news"
              class="inline-flex items-center gap-1.5 rounded-xl bg-brand-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-brand-700 transition shadow-sm"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 4v16m8-8H4" />
              </svg>
              <span>Додати новину</span>
            </button>
          </div>
        </div>

        <!-- Список новин -->
        <div id="news-list" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 sm:gap-5"></div>

        <!-- Порожній стан -->
        <div id="news-empty" class="hidden rounded-2xl bg-white border border-dashed border-gray-300 p-10 sm:p-14 text-center">
          <div class="w-14 h-14 mx-auto rounded-2xl bg-brand-50 text-brand-600 flex items-center justify-center mb-4">
            <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
            </svg>
          </div>
          <h3 class="text-lg font-semibold text-ink-900">Ще немає новин у новій панелі</h3>
          <p class="text-sm text-ink-400 max-w-md mx-auto mt-1.5">
            Натисніть кнопку нижче, щоб завантажити першу новину. Усі попередні архівні новини на сайті залишаються на місці й автоматично показуються після нових.
          </p>
          <button
            type="button"
            id="btn-empty-add"
            class="mt-5 inline-flex items-center gap-2 rounded-xl bg-brand-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-brand-700 transition"
          >
            + Додати першу новину
          </button>
        </div>
      </section>

      <!-- ============ ВКЛАДКА 1.5: ДОКУМЕНТИ СТОРІНОК ============ -->
      <section id="tab-panel-docs" class="hidden">
        <div class="grid grid-cols-1 sm:grid-cols-[240px_minmax(0,1fr)] lg:grid-cols-[310px_minmax(0,1fr)] gap-4 sm:gap-5 items-start">

          <!-- Ліва колонка: вибір сторінки -->
          <aside class="rounded-2xl bg-white border border-surface-200 overflow-hidden sm:sticky sm:top-20">
            <div class="p-3.5 sm:p-4 border-b border-surface-200 space-y-2.5">
              <div class="flex items-center justify-between gap-2">
                <h2 class="text-sm font-bold text-ink-900">Сторінки сайту</h2>
                <span id="docs-total-pages" class="text-xs text-ink-400">0 стор.</span>
              </div>
              <div class="relative">
                <svg class="w-4 h-4 text-ink-400 absolute left-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35m1.85-5.15a7 7 0 11-14 0 7 7 0 0114 0z" />
                </svg>
                <input
                  type="text"
                  id="docs-page-search"
                  placeholder="Пошук за назвою або URL..."
                  class="w-full rounded-xl border border-surface-200 bg-surface-50 pl-9 pr-3 py-2 text-sm focus:bg-white focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20"
                />
              </div>
            </div>

            <!-- Нещодавно редаговані -->
            <div id="docs-recent-wrap" class="hidden p-3 border-b border-surface-200 bg-brand-50/40">
              <div class="text-[11px] font-semibold uppercase tracking-wide text-brand-700 mb-2 px-1">Нещодавно редаговані</div>
              <div id="docs-recent-list" class="space-y-1"></div>
            </div>

            <!-- Список усіх сторінок -->
            <div id="docs-pages-list" class="max-h-[42vh] sm:max-h-[calc(100vh-14rem)] overflow-y-auto divide-y divide-surface-100 p-2 space-y-0.5">
              <div class="p-6 text-center text-sm text-ink-400">Завантаження списку сторінок...</div>
            </div>
          </aside>

          <!-- Права колонка: редактор документів обраної сторінки -->
          <div class="min-w-0">
            <!-- Порожній стан до вибору сторінки -->
            <div id="docs-empty-selection" class="rounded-2xl bg-white border border-surface-200 p-10 text-center">
              <div class="w-14 h-14 mx-auto rounded-2xl bg-brand-50 text-brand-600 flex items-center justify-center mb-4">
                <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                </svg>
              </div>
              <h3 class="text-lg font-semibold text-ink-900">Оберіть сторінку ліворуч</h3>
              <p class="text-sm text-ink-400 max-w-md mx-auto mt-1.5">
                Ви можете додати один або одразу кілька файлів, замінити старий документ, змінити порядок або створити новий підрозділ на будь-якій сторінці сайту.
              </p>
            </div>

            <!-- Робоча область обраної сторінки -->
            <div id="docs-workspace" class="hidden space-y-4">
              <!-- Шапка сторінки -->
              <div class="rounded-2xl bg-white border border-surface-200 p-4 sm:p-5 flex flex-col gap-3">
                <div class="flex items-start justify-between gap-3">
                  <div class="min-w-0 flex-1 space-y-1.5">
                    <div class="flex items-center gap-2 flex-wrap">
                      <h2 id="docs-page-title" class="text-lg font-bold text-ink-900 break-words leading-snug">—</h2>
                      <span id="docs-page-style-badge" class="text-[11px] font-medium px-2 py-0.5 rounded-full bg-surface-100 text-ink-500 shrink-0"></span>
                    </div>
                    <div class="flex items-center gap-x-3 gap-y-1 text-xs text-ink-400 flex-wrap">
                      <span id="docs-page-file" class="font-mono break-all"></span>
                      <a id="docs-page-open-link" href="#" target="_blank" class="text-brand-600 hover:underline font-medium shrink-0 whitespace-nowrap">
                        Відкрити сторінку на сайті ↗
                      </a>
                    </div>
                  </div>
                  <div class="flex items-center gap-0.5 shrink-0">
                    <button
                      type="button"
                      id="btn-docs-rename-page"
                      title="Змінити заголовок сторінки"
                      aria-label="Змінити заголовок сторінки"
                      class="inline-flex items-center justify-center w-7 h-7 rounded-lg text-ink-400 hover:bg-surface-200 hover:text-brand-600 transition"
                    >
                      <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                      </svg>
                    </button>
                    <button
                      type="button"
                      id="btn-docs-reset-page-title"
                      title="Скинути заголовок до оригіналу"
                      aria-label="Скинути заголовок до оригіналу"
                      class="hidden items-center justify-center w-7 h-7 rounded-lg text-blue-600 hover:bg-blue-50 transition"
                    >
                      <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                      </svg>
                    </button>
                  </div>
                </div>
                <div class="flex items-center gap-2 flex-wrap pt-3 border-t border-surface-100">
                  <button
                    type="button"
                    id="btn-docs-new-section"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-surface-200 bg-white px-3 py-1.5 text-xs font-medium text-ink-700 hover:bg-surface-100 transition whitespace-nowrap"
                  >
                    <span>+ Новий розділ</span>
                  </button>
                  <button
                    type="button"
                    id="btn-docs-collapse-all"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-surface-200 bg-white px-3 py-1.5 text-xs font-medium text-ink-700 hover:bg-surface-100 transition whitespace-nowrap"
                  >
                    <span>Згорнути всі</span>
                  </button>
                  <button
                    type="button"
                    id="btn-docs-toggle-archive"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-surface-200 bg-white px-3 py-1.5 text-xs font-medium text-ink-700 hover:bg-surface-100 transition whitespace-nowrap"
                  >
                    <span>Архів / Приховані</span>
                    <span id="docs-archive-badge" class="px-1.5 py-0.5 rounded-full text-[11px] bg-surface-200 text-ink-700">0</span>
                  </button>
                </div>
                <!-- Швидкий пошук документів на відкритій сторінці -->
                <div class="relative pt-3 border-t border-surface-100">
                  <svg class="w-4 h-4 text-ink-400 absolute left-3 top-[calc(50%+6px)] -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35m1.85-5.15a7 7 0 11-14 0 7 7 0 0114 0z" />
                  </svg>
                  <input
                    type="text"
                    id="docs-item-search"
                    placeholder="Знайти файл або підрозділ на цій сторінці..."
                    class="w-full rounded-xl border border-surface-200 bg-surface-50 pl-9 pr-3 py-2 text-sm focus:bg-white focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20"
                  />
                </div>
              </div>

              <!-- Панель архіву та прихованих документів -->
              <div id="docs-archive-panel" class="hidden rounded-2xl bg-amber-50/70 border border-amber-200 p-5 space-y-4">
                <div class="flex items-center justify-between gap-2">
                  <div>
                    <h3 class="text-sm font-bold text-ink-900">Приховані документи та архів замін</h3>
                    <p class="text-xs text-ink-500">Усі приховані пункти та замінені/видалені завантажені файли можна повернути на сторінку в 1 клік.</p>
                  </div>
                  <button type="button" id="btn-docs-close-archive" class="text-xs text-ink-500 hover:text-ink-900 px-2 py-1">Закрити ✕</button>
                </div>
                <div id="docs-archive-content" class="space-y-3"></div>
              </div>

              <!-- Секції документів -->
              <div id="docs-sections-container" class="space-y-4"></div>
            </div>
          </div>
        </div>
      </section>

      <!-- ============ ВКЛАДКА 2: ІНСТРУКЦІЯ ============ -->
      <section id="tab-panel-guide" class="hidden space-y-5 max-w-4xl">
        <div class="rounded-2xl bg-white p-6 sm:p-8 border border-surface-200">
          <h2 class="text-xl font-bold text-ink-900">Інструкція для редактора новин</h2>
          <p class="text-sm text-ink-500 mt-1">
            Коротка пам'ятка для щоденної публікації новин на сайті коледжу без роботи з кодом та хостингом.
          </p>

          <div class="mt-6 space-y-6">
            <div class="rounded-xl bg-surface-50 p-5 border border-surface-200">
              <div class="flex items-center gap-2.5 mb-2">
                <span class="w-7 h-7 rounded-lg bg-brand-600 text-white text-xs font-bold flex items-center justify-center">1</span>
                <h3 class="font-semibold text-ink-900">Новина-картинка за 15 секунд (як зазвичай)</h3>
              </div>
              <ol class="list-decimal pl-5 space-y-1.5 text-sm text-ink-700">
                <li>Натисніть зелену кнопку <strong>«+ Додати новину»</strong> у правому верхньому куті.</li>
                <li>Перетягніть 1 або кілька фото у поле завантаження (або натисніть на нього, щоб обрати файли з комп'ютера чи телефону).</li>
                <li>За бажанням впишіть коротку назву події (наприклад, <em>«День студента»</em>) — система сама створить правильну папку на сервері без пробілів.</li>
                <li>Натисніть <strong>«Опублікувати новину»</strong> — фото автоматично стиснуться, і новина миттєво з'явиться першою на головній сторінці та в розділі «Новини».</li>
              </ol>
            </div>

            <div class="rounded-xl bg-surface-50 p-5 border border-surface-200">
              <div class="flex items-center gap-2.5 mb-2">
                <span class="w-7 h-7 rounded-lg bg-brand-600 text-white text-xs font-bold flex items-center justify-center">2</span>
                <h3 class="font-semibold text-ink-900">Кілька картинок та вибір обкладинки</h3>
              </div>
              <ul class="list-disc pl-5 space-y-1.5 text-sm text-ink-700">
                <li>Перше фото в списку має зелену мітку <strong>«Обкладинка»</strong> — саме воно показується у загальній стрічці новин.</li>
                <li>Щоб змінити порядок фото, просто <strong>перетягніть картку фото мишкою</strong> або скористайтесь стрілками <strong>◀ / ▶</strong> чи кнопкою <strong>★</strong> («Зробити обкладинкою»).</li>
                <li>На сайті відвідувачі зможуть натиснути на будь-яке фото й зручно гортати галерею на весь екран.</li>
              </ul>
            </div>

            <div class="rounded-xl bg-surface-50 p-5 border border-surface-200">
              <div class="flex items-center gap-2.5 mb-2">
                <span class="w-7 h-7 rounded-lg bg-brand-600 text-white text-xs font-bold flex items-center justify-center">3</span>
                <h3 class="font-semibold text-ink-900">Повноцінна стаття (конструктор блоків: текст + фото)</h3>
              </div>
              <ul class="list-disc pl-5 space-y-1.5 text-sm text-ink-700">
                <li>Угорі форми перемкніть режим на <strong>«Повноцінна стаття (конструктор)»</strong>.</li>
                <li>Введіть заголовок статті й додавайте блоки в будь-якому порядку: <strong>+ Текст</strong>, <strong>+ Фото</strong> (з необов'язковим підписом), <strong>+ Галерея</strong> (кілька фото сіткою).</li>
                <li>Можна чергувати <em>Текст → Фото → Текст → Галерея</em> і переставляти блоки кнопками <strong>↑ / ↓</strong>.</li>
                <li>Обкладинка для стрічки вибирається автоматично з першого фото статті (або можна завантажити окрему обкладинку).</li>
              </ul>
            </div>

            <div class="rounded-xl bg-surface-50 p-5 border border-surface-200">
              <div class="flex items-center gap-2.5 mb-2">
                <span class="w-7 h-7 rounded-lg bg-brand-600 text-white text-xs font-bold flex items-center justify-center">4</span>
                <h3 class="font-semibold text-ink-900">Чернетки, редагування та безпека</h3>
              </div>
              <ul class="list-disc pl-5 space-y-1.5 text-sm text-ink-700">
                <li>Якщо новину ще треба узгодити — збережіть її зі статусом <strong>«Чернетка»</strong>. Вона не відображатиметься відвідувачам, але ви зможете відкрити її через кнопку «Переглянути».</li>
                <li>У будь-яку новину з панелі можна зайти й додати/видалити фото або поправити текст через кнопку <strong>«Редагувати»</strong>.</li>
                <li>Після завершення роботи на спільному комп'ютері завжди натискайте <strong>«Вийти»</strong>.</li>
              </ul>
            </div>
          </div>
        </div>
      </section>

      <!-- ============ ВКЛАДКА 3: НАЛАШТУВАННЯ ============ -->
      <section id="tab-panel-settings" class="hidden space-y-5 max-w-4xl">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
          <!-- Стан системи -->
          <div class="rounded-2xl bg-white p-6 border border-surface-200 space-y-4">
            <h2 class="text-lg font-bold text-ink-900">Стан системи</h2>
            <dl class="space-y-2.5 text-sm">
              <div class="flex justify-between py-1.5 border-b border-surface-100">
                <dt class="text-ink-400">Поточний користувач</dt>
                <dd id="sys-user" class="font-medium text-ink-900"><?php echo htmlspecialchars($adminUser, ENT_QUOTES, 'UTF-8'); ?></dd>
              </div>
              <div class="flex justify-between py-1.5 border-b border-surface-100">
                <dt class="text-ink-400">Версія PHP</dt>
                <dd id="sys-php" class="font-medium text-ink-900">—</dd>
              </div>
              <div class="flex justify-between py-1.5 border-b border-surface-100">
                <dt class="text-ink-400">Автостиснення фото (GD)</dt>
                <dd id="sys-gd" class="font-medium">—</dd>
              </div>
              <div class="flex justify-between py-1.5 border-b border-surface-100">
                <dt class="text-ink-400">Обсяг завантажених фото</dt>
                <dd id="sys-size" class="font-medium text-ink-900">—</dd>
              </div>
              <div class="flex justify-between py-1.5">
                <dt class="text-ink-400">Автобекап списку новин</dt>
                <dd id="sys-backup" class="font-medium text-ink-900">—</dd>
              </div>
            </dl>

            <div class="pt-2">
              <a
                href="./api.php?action=download_backup"
                class="inline-flex items-center gap-2 rounded-xl border border-surface-200 bg-surface-50 px-4 py-2.5 text-sm font-medium text-ink-700 hover:bg-surface-200/70 transition"
              >
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                </svg>
                <span>Завантажити резервну копію (JSON)</span>
              </a>
            </div>
          </div>

          <!-- Зміна пароля -->
          <div class="rounded-2xl bg-white p-6 border border-surface-200">
            <h2 class="text-lg font-bold text-ink-900">Зміна пароля адмінки</h2>
            <p class="text-xs text-ink-400 mt-1 mb-4">
              Окремий пароль для панелі новин (не впливає на вхід у Hostiq cPanel).
            </p>
            <form id="password-form" class="space-y-3.5">
              <div>
                <label class="block text-xs font-medium text-ink-700 mb-1">Поточний пароль *</label>
                <input type="password" name="current_password" required class="w-full rounded-xl border border-gray-300 px-3.5 py-2 text-sm focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20" />
              </div>
              <div>
                <label class="block text-xs font-medium text-ink-700 mb-1">Новий логін (залиште порожнім, щоб не змінювати)</label>
                <input type="text" name="new_username" placeholder="Наприклад: editor" class="w-full rounded-xl border border-gray-300 px-3.5 py-2 text-sm focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20" />
              </div>
              <div>
                <label class="block text-xs font-medium text-ink-700 mb-1">Новий пароль (мінімум 8 символів) *</label>
                <input type="password" name="new_password" minlength="8" required class="w-full rounded-xl border border-gray-300 px-3.5 py-2 text-sm focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20" />
              </div>
              <div>
                <label class="block text-xs font-medium text-ink-700 mb-1">Повторіть новий пароль *</label>
                <input type="password" name="confirm_password" minlength="8" required class="w-full rounded-xl border border-gray-300 px-3.5 py-2 text-sm focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20" />
              </div>
              <button type="submit" class="w-full rounded-xl bg-ink-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-ink-700 transition">
                Оновити пароль
              </button>
            </form>
          </div>
        </div>
      </section>
    </main>
  </div>

  <!-- ==================== МОДАЛКА: ДОДАТИ / РЕДАГУВАТИ НОВИНУ ==================== -->
  <div id="editor-modal" class="hidden fixed inset-0 z-50 overflow-y-auto bg-black/50 backdrop-blur-sm p-3 sm:p-6">
    <div class="min-h-full flex items-start justify-center py-2 sm:py-6">
      <div class="w-full max-w-3xl rounded-2xl bg-white shadow-xl border border-surface-200 overflow-hidden">
        <!-- Заголовок модалки -->
        <div class="flex items-center justify-between px-5 sm:px-6 py-4 border-b border-surface-200 bg-surface-50">
          <div>
            <h2 id="modal-title" class="text-lg font-bold text-ink-900">Нова новина</h2>
            <p id="modal-subtitle" class="text-xs text-ink-400">Завантажте фото — заголовок і текст додаються за бажанням</p>
          </div>
          <button type="button" id="modal-close" class="p-2 rounded-lg text-ink-400 hover:bg-surface-200 hover:text-ink-900 transition" title="Закрити (Esc)">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
            </svg>
          </button>
        </div>

        <!-- Форма -->
        <form id="news-form" class="p-5 sm:p-6 space-y-5">
          <input type="hidden" id="edit-id" value="" />

          <!-- Перемикач режимів: Швидка новина vs Конструктор статті -->
          <div class="grid grid-cols-2 gap-2 p-1.5 rounded-2xl bg-surface-100 border border-surface-200">
            <button
              type="button"
              data-mode="photos"
              class="mode-btn flex flex-col sm:flex-row items-center justify-center gap-1.5 px-3 py-2.5 rounded-xl text-xs sm:text-sm font-semibold transition bg-white text-ink-900 shadow-sm"
            >
              <span>Швидка новина (фото)</span>
            </button>
            <button
              type="button"
              data-mode="article"
              class="mode-btn flex flex-col sm:flex-row items-center justify-center gap-1.5 px-3 py-2.5 rounded-xl text-xs sm:text-sm font-semibold transition text-ink-500 hover:text-ink-900"
            >
              <span>Повноцінна стаття (конструктор)</span>
            </button>
          </div>

          <!-- ==================== РЕЖИМ 1: ШВИДКА НОВИНА (ФОТО) ==================== -->
          <div id="mode-photos-panel" class="space-y-5">
            <div>
              <div class="flex items-center justify-between mb-2">
                <label class="text-sm font-semibold text-ink-900">
                  Фотографії новини <span class="text-red-500">*</span>
                </label>
                <span class="text-xs text-ink-400">Перше фото = обкладинка у стрічці</span>
              </div>

              <div
                id="dropzone"
                class="rounded-2xl border-2 border-dashed border-gray-300 bg-surface-50 p-6 text-center cursor-pointer hover:border-brand-600 hover:bg-brand-50/40 transition"
              >
                <input type="file" id="file-input" accept="image/jpeg,image/png,image/webp,image/gif" multiple class="hidden" />
                <svg class="w-9 h-9 mx-auto text-brand-600 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" />
                </svg>
                <p class="text-sm font-medium text-ink-900">Перетягніть фото сюди або <span class="text-brand-600 underline">оберіть файли</span></p>
                <p class="text-xs text-ink-400 mt-1">JPG, PNG, WebP · до 20 фото · автоматичне стиснення та створення прев'ю</p>
              </div>

              <div id="photos-grid" class="hidden mt-4 grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-3"></div>
            </div>
          </div>

          <!-- ==================== РЕЖИМ 2: КОНСТРУКТОР СТАТТІ ==================== -->
          <div id="mode-article-panel" class="hidden space-y-5">
            <!-- Заголовок статті -->
            <div>
              <label for="news-title" class="block text-sm font-semibold text-ink-900 mb-1.5">
                Заголовок новини
              </label>
              <input
                type="text"
                id="news-title"
                placeholder="Наприклад: Атестація викладачів коледжу 2026"
                class="w-full rounded-xl border border-gray-300 px-4 py-2.5 text-sm text-ink-900 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20"
              />
            </div>

            <!-- Обкладинка у стрічці -->
            <div class="rounded-xl bg-surface-50 border border-surface-200 p-3.5 flex flex-wrap items-center justify-between gap-3">
              <div class="flex items-center gap-3 min-w-0">
                <div id="cover-preview-box" class="w-16 h-11 rounded-lg bg-surface-200 overflow-hidden shrink-0 flex items-center justify-center text-[11px] text-ink-400">
                  Авто
                </div>
                <div class="min-w-0">
                  <div class="text-xs font-semibold text-ink-900">Обкладинка у стрічці новин</div>
                  <div id="cover-status-text" class="text-[11px] text-ink-400 truncate">Автоматично — перше фото зі статті</div>
                </div>
              </div>
              <div class="flex items-center gap-2">
                <input type="file" id="cover-file-input" accept="image/jpeg,image/png,image/webp,image/gif" class="hidden" />
                <button type="button" id="btn-pick-cover" class="px-3 py-1.5 rounded-lg border border-surface-200 bg-white text-xs font-medium text-ink-700 hover:bg-surface-100 transition">
                  Обрати окрему
                </button>
                <button type="button" id="btn-reset-cover" class="hidden px-2.5 py-1.5 rounded-lg text-xs text-ink-500 hover:text-red-600 transition">
                  Скинути
                </button>
              </div>
            </div>

            <!-- Список блоків статті -->
            <div>
              <div class="flex items-center justify-between mb-2.5">
                <label class="text-sm font-semibold text-ink-900">Вміст статті (блоки)</label>
                <span class="text-xs text-ink-400">Чергуйте текст, фото та галереї в будь-якому порядку</span>
              </div>

              <div id="blocks-container" class="space-y-3"></div>

              <!-- Панель додавання блоків -->
              <div class="mt-3 p-3 rounded-2xl border border-dashed border-gray-300 bg-surface-50 flex flex-wrap items-center justify-center gap-2">
                <span class="text-xs text-ink-400 mr-1">Додати блок:</span>
                <button type="button" data-add-block="text" class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-white border border-surface-200 text-xs font-semibold text-ink-900 hover:border-brand-600 hover:text-brand-700 transition shadow-sm">
                  <span>+ Текст</span>
                </button>
                <button type="button" data-add-block="image" class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-white border border-surface-200 text-xs font-semibold text-ink-900 hover:border-brand-600 hover:text-brand-700 transition shadow-sm">
                  <span>+ Фото</span>
                </button>
                <button type="button" data-add-block="gallery" class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-white border border-surface-200 text-xs font-semibold text-ink-900 hover:border-brand-600 hover:text-brand-700 transition shadow-sm">
                  <span>+ Галерея (кілька фото)</span>
                </button>
              </div>
            </div>

            <!-- Короткий опис -->
            <div>
              <label for="news-excerpt" class="block text-xs font-semibold text-ink-700 mb-1.5">
                Короткий опис у стрічці <span class="font-normal text-ink-400">(необов'язково — сформується автоматично з тексту)</span>
              </label>
              <textarea
                id="news-excerpt"
                rows="2"
                placeholder="Короткий анонс для картки на головній сторінці..."
                class="w-full rounded-xl border border-gray-300 px-3.5 py-2 text-sm focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20"
              ></textarea>
            </div>
          </div>

          <!-- Спільні параметри: Дата, папка, статус -->
          <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 pt-2 border-t border-surface-100">
            <div>
              <label for="news-date-display" class="block text-xs font-semibold text-ink-700 mb-1.5">Дата публікації (ДД.ММ.РРРР)</label>
              <div class="relative">
                <input
                  type="date"
                  id="news-date"
                  value="<?php echo htmlspecialchars($today, ENT_QUOTES, 'UTF-8'); ?>"
                  tabindex="-1"
                  aria-hidden="true"
                  class="absolute inset-0 w-full h-full opacity-0 pointer-events-none"
                />
                <input
                  type="text"
                  id="news-date-display"
                  value="<?php echo htmlspecialchars($todayDisplay, ENT_QUOTES, 'UTF-8'); ?>"
                  inputmode="numeric"
                  maxlength="10"
                  placeholder="ДД.ММ.РРРР"
                  autocomplete="off"
                  required
                  class="relative w-full rounded-xl border border-gray-300 bg-white pl-3.5 pr-10 py-2 text-sm text-ink-900 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20"
                />
                <button
                  type="button"
                  id="btn-news-date-picker"
                  title="Обрати дату в календарі"
                  aria-label="Обрати дату в календарі"
                  class="absolute inset-y-0 right-0 flex items-center px-3 text-ink-400 hover:text-brand-600 transition"
                >
                  <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                  </svg>
                </button>
              </div>
            </div>

            <div id="folder-name-wrap">
              <label for="news-folder" class="block text-xs font-semibold text-ink-700 mb-1.5">Коротка назва події (для папки)</label>
              <input
                type="text"
                id="news-folder"
                placeholder="Напр.: День студента"
                class="w-full rounded-xl border border-gray-300 px-3.5 py-2 text-sm focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20"
              />
              <p id="slug-preview" class="text-[11px] text-ink-400 mt-1 truncate">Папка: /image/news/...</p>
            </div>

            <div>
              <label for="news-status" class="block text-xs font-semibold text-ink-700 mb-1.5">Статус публікації</label>
              <select
                id="news-status"
                class="w-full rounded-xl border border-gray-300 bg-white px-3.5 py-2 text-sm focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20"
              >
                <option value="published">Опублікувати одразу</option>
                <option value="draft">Зберегти як чернетку</option>
              </select>
            </div>
          </div>

          <!-- Помилка у формі -->
          <div id="form-error" class="hidden rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700"></div>

          <!-- Кнопки форми -->
          <div class="flex flex-col-reverse sm:flex-row items-stretch sm:items-center justify-end gap-2.5 pt-2 border-t border-surface-200">
            <button
              type="button"
              id="btn-cancel-form"
              class="rounded-xl border border-surface-200 bg-white px-5 py-2.5 text-sm font-medium text-ink-700 hover:bg-surface-100 transition"
            >
              Скасувати
            </button>
            <button
              type="submit"
              id="btn-submit-form"
              class="inline-flex items-center justify-center gap-2 rounded-xl bg-brand-600 px-6 py-2.5 text-sm font-semibold text-white hover:bg-brand-700 transition disabled:opacity-60"
            >
              <span id="btn-submit-text">Опублікувати новину</span>
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- ==================== МОДАЛКА ПІДТВЕРДЖЕННЯ ВИДАЛЕННЯ ==================== -->
  <div id="delete-modal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
    <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl border border-surface-200">
      <h3 class="text-lg font-bold text-ink-900">Видалити новину?</h3>
      <p id="delete-modal-text" class="text-sm text-ink-500 mt-2">
        Новину та завантажені фото в її папці буде видалено.
      </p>
      <div class="mt-6 flex items-center justify-end gap-2.5">
        <button type="button" id="delete-cancel" class="rounded-xl border border-surface-200 px-4 py-2 text-sm font-medium text-ink-700 hover:bg-surface-100">
          Скасувати
        </button>
        <button type="button" id="delete-confirm" class="rounded-xl bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-60">
          Так, видалити
        </button>
      </div>
    </div>
  </div>

  <!-- ==================== МОДАЛКИ КЕРУВАННЯ ДОКУМЕНТАМИ ==================== -->

  <!-- Модалка пакетного/одиночного завантаження файлів -->
  <div id="docs-upload-modal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4 overflow-y-auto">
    <div class="w-full max-w-2xl rounded-2xl bg-white shadow-xl border border-surface-200 overflow-hidden my-auto">
      <div class="px-6 py-4 border-b border-surface-200 flex items-center justify-between">
        <div>
          <h3 class="text-base font-bold text-ink-900">Завантажити документ(и)</h3>
          <p id="docs-upload-target-label" class="text-xs text-ink-400 mt-0.5"></p>
        </div>
        <button type="button" data-close-modal="docs-upload-modal" class="p-1.5 rounded-lg text-ink-400 hover:bg-surface-100 hover:text-ink-900">✕</button>
      </div>
      <form id="docs-upload-form" class="p-6 space-y-4">
        <div
          id="docs-upload-dropzone"
          class="rounded-xl border-2 border-dashed border-gray-300 bg-surface-50 hover:border-brand-500 hover:bg-brand-50/40 transition p-6 text-center cursor-pointer"
        >
          <input type="file" id="docs-upload-input" multiple class="hidden" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.rtf,.txt,.odt,.ods,.odp,.zip,.rar,.7z,.jpg,.jpeg,.png,.webp" />
          <p class="text-sm font-medium text-ink-900">Перетягніть сюди 1 або кілька файлів, або натисніть для вибору</p>
          <p id="docs-upload-hint" class="text-xs text-ink-400 mt-1">PDF, Word, Excel, PowerPoint, ZIP, JPG, PNG</p>
        </div>

        <div id="docs-upload-queue" class="space-y-2 max-h-64 overflow-y-auto"></div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
          <div>
            <label for="docs-upload-position" class="block text-xs font-semibold text-ink-700 mb-1">Куди додати у списку</label>
            <select id="docs-upload-position" class="w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm">
              <option value="top">Зверху (новіші першими)</option>
              <option value="bottom">У кінець списку</option>
            </select>
          </div>
          <div>
            <label for="docs-upload-icon" class="block text-xs font-semibold text-ink-700 mb-1">Іконка картки</label>
            <select id="docs-upload-icon" class="w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm">
              <option value="file">Документ (стандартна)</option>
              <option value="web">Веб-посилання (глобус)</option>
            </select>
          </div>
        </div>

        <div id="docs-upload-error" class="hidden rounded-xl bg-red-50 border border-red-200 px-4 py-2.5 text-sm text-red-700"></div>

        <div class="flex items-center justify-end gap-2.5 pt-3 border-t border-surface-200">
          <button type="button" data-close-modal="docs-upload-modal" class="rounded-xl border border-surface-200 px-4 py-2 text-sm font-medium text-ink-700 hover:bg-surface-100">Скасувати</button>
          <button type="submit" id="docs-upload-submit" class="rounded-xl bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60">Завантажити</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Модалка додавання посилання (Google Диск / зовнішній ресурс) -->
  <div id="docs-link-modal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
    <div class="w-full max-w-lg rounded-2xl bg-white shadow-xl border border-surface-200 overflow-hidden">
      <div class="px-6 py-4 border-b border-surface-200 flex items-center justify-between">
        <div>
          <h3 class="text-base font-bold text-ink-900">Додати посилання</h3>
          <p id="docs-link-target-label" class="text-xs text-ink-400 mt-0.5"></p>
        </div>
        <button type="button" data-close-modal="docs-link-modal" class="p-1.5 rounded-lg text-ink-400 hover:bg-surface-100">✕</button>
      </div>
      <form id="docs-link-form" class="p-6 space-y-4">
        <div>
          <label for="docs-link-title" class="block text-xs font-semibold text-ink-700 mb-1">Назва на сторінці</label>
          <input type="text" id="docs-link-title" required placeholder="Напр.: Колективний договір на 2026-2030 рр." class="w-full rounded-xl border border-gray-300 px-3.5 py-2 text-sm" />
        </div>
        <div>
          <label for="docs-link-url" class="block text-xs font-semibold text-ink-700 mb-1">Посилання (URL)</label>
          <input type="text" id="docs-link-url" required placeholder="https://drive.google.com/..." class="w-full rounded-xl border border-gray-300 px-3.5 py-2 text-sm" />
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label for="docs-link-position" class="block text-xs font-semibold text-ink-700 mb-1">Позиція</label>
            <select id="docs-link-position" class="w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm">
              <option value="top">Зверху списку</option>
              <option value="bottom">У кінець списку</option>
            </select>
          </div>
          <div>
            <label for="docs-link-icon" class="block text-xs font-semibold text-ink-700 mb-1">Іконка картки</label>
            <select id="docs-link-icon" class="w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm">
              <option value="web">Веб-посилання (глобус)</option>
              <option value="file">Документ</option>
            </select>
          </div>
        </div>
        <div id="docs-link-error" class="hidden rounded-xl bg-red-50 border border-red-200 px-4 py-2.5 text-sm text-red-700"></div>
        <div class="flex items-center justify-end gap-2.5 pt-3 border-t border-surface-200">
          <button type="button" data-close-modal="docs-link-modal" class="rounded-xl border border-surface-200 px-4 py-2 text-sm font-medium text-ink-700 hover:bg-surface-100">Скасувати</button>
          <button type="submit" id="docs-link-submit" class="rounded-xl bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60">Додати</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Модалка редагування назви / посилання -->
  <div id="docs-edit-modal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
    <div class="w-full max-w-lg rounded-2xl bg-white shadow-xl border border-surface-200 overflow-hidden">
      <div class="px-6 py-4 border-b border-surface-200 flex items-center justify-between">
        <h3 class="text-base font-bold text-ink-900">Редагувати документ</h3>
        <button type="button" data-close-modal="docs-edit-modal" class="p-1.5 rounded-lg text-ink-400 hover:bg-surface-100">✕</button>
      </div>
      <form id="docs-edit-form" class="p-6 space-y-4">
        <div>
          <label for="docs-edit-title" class="block text-xs font-semibold text-ink-700 mb-1">Назва на сторінці</label>
          <input type="text" id="docs-edit-title" required class="w-full rounded-xl border border-gray-300 px-3.5 py-2 text-sm" />
        </div>
        <div id="docs-edit-url-wrap">
          <label for="docs-edit-url" class="block text-xs font-semibold text-ink-700 mb-1">Посилання (URL)</label>
          <input type="text" id="docs-edit-url" class="w-full rounded-xl border border-gray-300 px-3.5 py-2 text-sm" />
          <p class="text-[11px] text-ink-400 mt-1">Можна вказати посилання на Google Диск або зовнішній сайт (попередній завантажений файл збережеться в архіві).</p>
        </div>
        <div>
          <label for="docs-edit-icon" class="block text-xs font-semibold text-ink-700 mb-1">Іконка картки</label>
          <select id="docs-edit-icon" class="w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm">
            <option value="file">Документ</option>
            <option value="web">Веб-посилання</option>
          </select>
        </div>
        <div id="docs-edit-error" class="hidden rounded-xl bg-red-50 border border-red-200 px-4 py-2.5 text-sm text-red-700"></div>
        <div class="flex items-center justify-end gap-2.5 pt-3 border-t border-surface-200">
          <button type="button" data-close-modal="docs-edit-modal" class="rounded-xl border border-surface-200 px-4 py-2 text-sm font-medium text-ink-700 hover:bg-surface-100">Скасувати</button>
          <button type="submit" id="docs-edit-submit" class="rounded-xl bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60">Зберегти</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Модалка заміни файлу -->
  <div id="docs-replace-modal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
    <div class="w-full max-w-lg rounded-2xl bg-white shadow-xl border border-surface-200 overflow-hidden">
      <div class="px-6 py-4 border-b border-surface-200 flex items-center justify-between">
        <h3 class="text-base font-bold text-ink-900">Замінити файл документа</h3>
        <button type="button" data-close-modal="docs-replace-modal" class="p-1.5 rounded-lg text-ink-400 hover:bg-surface-100">✕</button>
      </div>
      <form id="docs-replace-form" class="p-6 space-y-4">
        <div class="rounded-xl bg-brand-50 border border-brand-100 p-3 text-xs text-brand-800">
          Безпечний режим: попередній файл не видаляється назавжди — оригінал на хостингу залишається недоторканим, а попередні завантаження переміщуються в «Архів».
        </div>
        <div>
          <label for="docs-replace-file" class="block text-xs font-semibold text-ink-700 mb-1">Новий файл</label>
          <input type="file" id="docs-replace-file" required accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.rtf,.txt,.odt,.ods,.odp,.zip,.rar,.7z,.jpg,.jpeg,.png,.webp" class="w-full text-sm file:mr-3 file:rounded-xl file:border-0 file:bg-brand-50 file:px-3.5 file:py-2 file:text-xs file:font-semibold file:text-brand-700 hover:file:bg-brand-100" />
        </div>
        <div>
          <label for="docs-replace-title" class="block text-xs font-semibold text-ink-700 mb-1">Назва на сторінці (залиште або оновіть)</label>
          <input type="text" id="docs-replace-title" required class="w-full rounded-xl border border-gray-300 px-3.5 py-2 text-sm" />
        </div>
        <div id="docs-replace-error" class="hidden rounded-xl bg-red-50 border border-red-200 px-4 py-2.5 text-sm text-red-700"></div>
        <div class="flex items-center justify-end gap-2.5 pt-3 border-t border-surface-200">
          <button type="button" data-close-modal="docs-replace-modal" class="rounded-xl border border-surface-200 px-4 py-2 text-sm font-medium text-ink-700 hover:bg-surface-100">Скасувати</button>
          <button type="submit" id="docs-replace-submit" class="rounded-xl bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60">Замінити файл</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Модалка створення / редагування розділу або підрозділу -->
  <div id="docs-section-modal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
    <div class="w-full max-w-md rounded-2xl bg-white shadow-xl border border-surface-200 overflow-hidden">
      <div class="px-6 py-4 border-b border-surface-200 flex items-center justify-between">
        <div>
          <h3 id="docs-section-modal-title" class="text-base font-bold text-ink-900">Новий розділ</h3>
          <p id="docs-section-modal-subtitle" class="hidden text-xs text-ink-400 mt-0.5"></p>
        </div>
        <button type="button" data-close-modal="docs-section-modal" class="p-1.5 rounded-lg text-ink-400 hover:bg-surface-100">✕</button>
      </div>
      <form id="docs-section-form" class="p-6 space-y-4">
        <div>
          <label for="docs-section-title" class="block text-xs font-semibold text-ink-700 mb-1">Назва</label>
          <input type="text" id="docs-section-title" required placeholder="Напр.: Документація або Атестація 2026-2027 н.р." class="w-full rounded-xl border border-gray-300 px-3.5 py-2 text-sm" />
        </div>
        <div id="docs-section-position-wrap">
          <label for="docs-section-position" class="block text-xs font-semibold text-ink-700 mb-1">Початкове розташування на сторінці</label>
          <select id="docs-section-position" class="w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm">
            <option value="top">Зверху сторінки</option>
            <option value="bottom">Знизу сторінки</option>
          </select>
          <p class="text-[11px] text-ink-400 mt-1">Далі розділ можна вільно переміщати стрілками ▲ / ▼.</p>
        </div>
        <div id="docs-section-error" class="hidden rounded-xl bg-red-50 border border-red-200 px-4 py-2.5 text-sm text-red-700"></div>
        <div class="flex items-center justify-end gap-2.5 pt-3 border-t border-surface-200">
          <button type="button" data-close-modal="docs-section-modal" class="rounded-xl border border-surface-200 px-4 py-2 text-sm font-medium text-ink-700 hover:bg-surface-100">Скасувати</button>
          <button type="submit" id="docs-section-submit" class="rounded-xl bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60">Зберегти</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Модалка перенесення документа в інший розділ/підрозділ -->
  <div id="docs-move-modal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
    <div class="w-full max-w-md rounded-2xl bg-white shadow-xl border border-surface-200 overflow-hidden">
      <div class="px-6 py-4 border-b border-surface-200 flex items-center justify-between">
        <div>
          <h3 class="text-base font-bold text-ink-900">Перемістити документ</h3>
          <p id="docs-move-item-title" class="text-xs text-ink-400 mt-0.5 truncate max-w-xs"></p>
        </div>
        <button type="button" data-close-modal="docs-move-modal" class="p-1.5 rounded-lg text-ink-400 hover:bg-surface-100">✕</button>
      </div>
      <form id="docs-move-form" class="p-6 space-y-4">
        <div>
          <label for="docs-move-target" class="block text-xs font-semibold text-ink-700 mb-1">Оберіть цільовий розділ або підрозділ</label>
          <select id="docs-move-target" required class="w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm"></select>
        </div>
        <div id="docs-move-error" class="hidden rounded-xl bg-red-50 border border-red-200 px-4 py-2.5 text-sm text-red-700"></div>
        <div class="flex items-center justify-end gap-2.5 pt-3 border-t border-surface-200">
          <button type="button" data-close-modal="docs-move-modal" class="rounded-xl border border-surface-200 px-4 py-2 text-sm font-medium text-ink-700 hover:bg-surface-100">Скасувати</button>
          <button type="submit" id="docs-move-submit" class="rounded-xl bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60">Перемістити</button>
        </div>
      </form>
    </div>
  </div>

  <!-- ==================== СПОВІЩЕННЯ (TOAST) ==================== -->
  <div id="toast-container" class="fixed bottom-4 right-4 z-50 flex flex-col gap-2 max-w-sm w-[calc(100%-2rem)]"></div>

  <script>
    window.VSP_BOOT = {
      csrf: <?php echo json_encode($csrf, JSON_HEX_TAG | JSON_HEX_AMP); ?>,
      authenticated: <?php echo $isAuth ? 'true' : 'false'; ?>,
      user: <?php echo json_encode($adminUser, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>,
      today: <?php echo json_encode($today, JSON_HEX_TAG | JSON_HEX_AMP); ?>
    };
  </script>
  <script src="./assets/rich-editor.js?v=1"></script>
  <script src="./assets/admin.js?v=11"></script>
  <script src="./assets/admin-docs.js?v=13"></script>
</body>
</html>
