# Технічна документація сайту ВСП «НФК ЗВО «ПДУ» (ntpu.org.ua)

Документ описує архітектуру сайту, міні-адмінки новин, збірку та порядок безпечного деплою на хостинг **Hostiq (cPanel)**.

---

## 1. Технологічний стек

- **Фронтенд:** статичний HTML + Tailwind CSS v3 + SCSS + Gulp 5 (`src/` → `build/`).
- **Бекенд новин (міні-адмінка):** чистий **PHP 7.4+ / 8.x** без сторонніх фреймворків і без бази даних MySQL.
- **Зберігання нових новин:** JSON-файл `data/news.json` (з автоматичним бекапом `data/news.backup.json` перед кожним збереженням). Підтримуються два режими: `mode: "photos"` (швидкі новини-картинки) та `mode: "article"` (блочний конструктор `blocks`: `text`, `image` з підписом, `gallery`, плюс опційна `cover`).
- **Обробка зображень:** вбудоване розширення **PHP GD** (автостиснення до 1920px, прогресивний JPEG, автоповорот за EXIF, генерація прев'ю 820px).
- **Хостинг:** Hostiq (cPanel, PHP 7.4, GD увімкнено, деплой через `.cpanel.yml`).

---

## 2. Структура ключових файлів

```text
├── src/
│   ├── admin/                      # Міні-адмінка новин (папку можна вільно перейменувати, напр. у nfc-panel/)
│   │   ├── index.php               # Інтерфейс панелі керування (Tailwind CSS)
│   │   ├── api.php                 # JSON API (login, logout, list, create, update, delete, change_password)
│   │   ├── config.example.php      # Шаблон конфігурації (зберігається в Git)
│   │   ├── .htaccess               # Захист config.php від прямого доступу
│   │   └── assets/
│   │       ├── admin.input.css     # Вихідний Tailwind CSS адмінки
│   │       ├── rich-editor.js      # Окремий модуль текстового редактора (window.VspRichEditor)
│   │       └── admin.js            # Клієнтська логіка адмінки та конструктора блоків
│   ├── includes/                   # Спільне PHP-ядро (незалежне від назви папки адмінки)
│   │   ├── news-helpers.php        # Сесії, CSRF, flock, ротація бекапів, GD-захист пам'яті, HTML-санітайзер
│   │   └── .htaccess               # Повна заборона прямого HTTP-доступу
│   ├── api/
│   │   └── news.php                # Публічний JSON endpoint (повертає лише published-новини, no-cache)
│   ├── news-item.php               # Універсальна сторінка новини (/news-item.php?id=SLUG) + лайтбокс + Open Graph
│   ├── js/
│   │   └── pagination.js           # Архівні 713 новин + автопідвантаження свіжих новин із /api/news.php
│   ├── index.html                  # Головна сторінка
│   ├── news.html                   # Сторінка всіх новин
│   └── news/                       # 439 архівних HTML-сторінок (залишені для зворотної сумісності)
├── build/                          # Зібраний сайт (копіюється в ~/public_html через .cpanel.yml)
│   ├── data/                       # (НЕ в Git!) news.json, news.lock, backups/ (15 копій), login_attempts.json
│   ├── image/news/                 # (НЕ в Git!) Папки з оптимізованими фото новин + захисний .htaccess
│   └── admin/config.php            # (НЕ в Git!) Робочий конфіг із bcrypt-хешем пароля
├── docs/                           # Актуальна документація проєкту
├── tests/                          # Локальні автотести (run-all.php — НЕ копіюються в build/)
├── AGENTS.md                       # Правила проєкту для AI-агента (PHP 7.4, верстка, безпека, збірка)
├── tailwind.config.js              # Tailwind конфіг основного сайту
├── tailwind.admin.config.js        # Окремий Tailwind конфіг адмінки
├── gulpfile.js                     # Збірка проєкту (npx gulp build)
└── .cpanel.yml                     # Автокопіювання build/* у ~/public_html/
```

---

## 3. Як працює сумісність зі старими новинами та `.cpanel.yml`

1. **Зворотна сумісність:** усі 713 старих новин у `src/js/pagination.js` та 439 HTML-файлів у `src/news/` **не змінюються**. При відкритті головної сторінки чи `news.html` скрипт `pagination.js` робить запит до `/api/news.php` і підставляє нові новини з адмінки **на початок списку**.
2. **Безпечний деплой через `.cpanel.yml`:**
   - Команда `/bin/cp -rf build/* ~/public_html/` перезаписує лише ті файли, які присутні в папці `build/` у Git.
   - Оскільки `build/admin/config.php`, `build/data/` і `build/image/news/` додані в `.gitignore` і не копіюються в Git, **майбутні оновлення дизайну через Git ніколи не затруть новини, фото чи пароль адмінки на сервері**.

---

## 4. Механізми безпеки

- **Окремий обліковий запис:** логін і пароль адмінки незалежні від cPanel.
- **Хешування пароля:** `password_hash(..., PASSWORD_BCRYPT)` + `password_verify()`.
- **Захист від brute-force:** після 5 невдалих спроб входу IP блокується на 15 хвилин (`data/login_attempts.json`).
- **Сесії та CSRF:** `HttpOnly`, `SameSite=Lax`, `Secure` (на HTTPS), автовихід через 2 години неактивності, обов'язкова перевірка CSRF-токена на кожну дію `POST`.
- **Захист завантажень:**
  - перевірка MIME через `getimagesize()` і `finfo`;
  - повне перекодування всіх зображень через GD (знищує будь-які вбудовані скрипти);
  - `image/news/.htaccess` вимикає PHP-рушій і блокує виконання скриптів у папці картинок;
  - `data/.htaccess`, `includes/.htaccess` і `admin/.htaccess` закривають прямий доступ до службових файлів.
- **Захист від XSS:** HTML-текст статей проходить строгу санітизацію білим списком тегів (`DOMDocument`) на сервері.

---

## 5. Локальний запуск і розробка

### Перезбірка стилів та файлів
```bash
npx gulp build
```
Ця команда збирає основний CSS/HTML/JS, мініфікує Tailwind CSS для адмінки (`build/admin/assets/admin.css`) і копіює PHP-файли в `build/`, **не видаляючи** локальні `build/data/`, `build/image/news/` та `build/admin/config.php`.

### Запуск локального PHP-сервера (Windows)
У тестовій папці створено `start-local.bat`, який запускає вбудований сервер PHP із модулями `gd`, `fileinfo`, `mbstring`, `exif`:
- Сайт: `http://localhost:8000/`
- Стрічка новин: `http://localhost:8000/news.html`
- Адмінка: `http://localhost:8000/admin/`

### Автоматична перевірка (тести)
При запущеному локальному сервері на `http://localhost:8000` запустіть комплексну перевірку:
```bash
php -c php-local.ini tests/run-all.php
```
Детальніше див. у `tests/README.md`. Папка `tests/` не копіюється в `build/`.

---

## 6. Покроковий деплой на Hostiq (коли будете готові переносити на живий сайт)

1. **Зробіть бекап у cPanel** (Файли → Резервні копії / Backup).
2. **Задеплойте оновлений код** через Git (або скопіюйте нові файли з `build/` у `public_html/`):
   - `news-item.php`
   - `includes/`
   - `api/news.php`
   - `js/pagination.js`
   - `admin/` *(за бажанням папку `admin` можна перейменувати, наприклад у `nfc-panel` — усі шляхи всередині відносні, а `news-item.php` не залежить від назви цієї папки!)*
3. **Створіть `config.php` на сервері:**
   - У cPanel File Manager відкрийте `public_html/admin/` (або `nfc-panel/`).
   - Скопіюйте `config.example.php` → `config.php`.
   - Задайте свій логін (`admin_user`) та bcrypt-хеш пароля (`admin_password_hash`). Згенерувати хеш можна локально командою:
     ```bash
     php -r "echo password_hash('ВашНадійнийПароль', PASSWORD_BCRYPT);"
     ```
4. **Перевірте права доступу:** папки `public_html/data/` та `public_html/image/news/` повинні мати права `755` (створюються автоматично при першому відкритті адмінки).
5. **Перевірте роботу:** увійдіть в адмінку, додайте тестову новину-чернетку, переконайтесь, що фото стискається й відкривається, потім видаліть тест.

---

## 7. Скидання пароля та відновлення бекапу

- **Якщо забули пароль адмінки:** відкрийте `public_html/admin/config.php` у cPanel File Manager і вставте новий bcrypt-хеш у поле `admin_password_hash`.
- **Якщо випадково видалили новину:** у папці `public_html/data/backups/` автоматично зберігаються останні 15 датованих копій (`news_YYYY-MM-DD_HH-ii-ss.json`), а остання копія також дублюється в `news.backup.json` (і можна завантажувати бекапи вручну в «Налаштування» адмінки). Скопіюйте потрібний запис назад у `news.json`.

---

## 8. Сезонне новорічно-різдвяне оформлення

Зимовий декор (гірлянда, підвісні інтерактивні іграшки, 3D-сніжинки, кучугури знизу та кнопка-сніжинка) реалізовано ізольовано і без сторонніх бібліотек:

- **Скрипт і налаштування:** `src/js/winter-decor.js`
- **Стилі:** `src/scss/_winter.scss` (підключено в `src/scss/style.scss`)
- **Підключення на публічних сторінках:** `src/js/componets.js` (адмінка `/admin/` не використовує `componets.js`, тому лишається чистою)

### Як налаштувати дати або вимкнути декор вручну
На початку файлу `src/js/winter-decor.js` є об'єкт `WINTER_CONFIG`:
- `enabled: true` — головний вимикач (поставте `false`, щоб повністю вимкнути декор).
- `autoDate: true` — автоматичний календар: показується лише з **`startMonth: 12, startDay: 1`** (1 грудня) по **`endMonth: 1, endDay: 20`** (20 січня), після чого вимикається самостійно.
- `desktopFlakes` / `mobileFlakes` — кількість сніжинок, `maxDriftDesktop` / `maxDriftMobile` — максимальна висота снігу знизу у пікселях.

Після змін у `src/js/winter-decor.js` або `src/scss/_winter.scss` виконайте перезбірку:
```bash
node ./node_modules/gulp/bin/gulp.js build
```
та відправте оновлення в Git (`git push`) і в cPanel (`Update from Remote` → `Deploy HEAD Commit`).

---

## 9. Керування документами сторінок (вкладка «Документи»)

Система дозволяє додавати, замінювати, перейменовувати, переставляти й приховувати документи на будь-якій HTML-сторінці сайту без редагування самих HTML-файлів (щоб деплой через `.cpanel.yml` ніколи не перезатирав правки адміністратора):

- **PHP-ядро:** `src/includes/docs-helpers.php` (сканування HTML-секцій через `DOMDocument`/`DOMXPath`, атомарний запис `data/documents.json` з `flock` і ротацією бекапів у `data/backups/`, білий список розширень і перевірка MIME/заголовків файлів, приватний архів `data/docs-archive/`).
- **Адмін-API:** `src/admin/docs-api.php` (захищене сесією та CSRF; дії `pages`, `page`, `upload`, `add_link`, `update_item`, `replace_file`, `move_item`, `hide_item`, `restore_html_item`, `reset_html_item`, `restore_archive`, `purge_archive`, `reorder`, `reorder_sections`, `reorder_groups`, `create_section`, `update_section`, `delete_section`, `update_html_section`, `update_html_group`, `update_page_title`).
- **Публічний API і фронтенд:** `src/api/documents.php` (`no-cache`, повертає активні правки, перевизначення заголовків `page_title` / `group_overrides` і порядок для запитаної сторінки) + `src/js/docs-sync.js` (автоматично підвантажується через `src/js/componets.js` на всіх сторінках сайту і рендерить картки/посилання/підрозділи 1-в-1 у рідному дизайні).
- **Сховище файлів:** `/documents/uploads/<сторінка>/` (додано в `.gitignore` та захищено від видалення в `gulpfile.js` і від виконання PHP через `.htaccess`).
- **Автотест:** `php -c php-local.ini tests/test-docs.php` (35 перевірок безпеки та повного життєвого циклу файлів, розділів і заголовків).
