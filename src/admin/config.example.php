<?php
/**
 * Шаблон конфігурації міні-адмінки новин (ВСП НФК ЗВО ПДУ).
 *
 * Скопіюйте цей файл як config.php у ту саму папку та задайте власний логін і хеш пароля.
 * ВАЖЛИВО: файл config.php НЕ додається в Git і НЕ перезаписується при деплої.
 *
 * Згенерувати новий хеш пароля можна прямо в адмінці (Налаштування -> Змінити пароль)
 * або командою в терміналі:
 *   php -r "echo password_hash('ВашНадійнийПароль', PASSWORD_BCRYPT);"
 */

return [
    // Логін адміністратора новин (окремий від cPanel!)
    'admin_user' => 'admin',

    // Bcrypt-хеш пароля (за замовчуванням у прикладі — порожній; задається в config.php)
    'admin_password_hash' => '',

    // Час неактивності сесії в секундах (2 години)
    'session_lifetime' => 7200,

    // Захист від підбору пароля
    'max_login_attempts' => 5,
    'lockout_seconds' => 900, // 15 хвилин

    // Параметри обробки зображень (через PHP GD)
    'max_image_width' => 1920,
    'max_image_height' => 2400,
    'jpeg_quality' => 86,
    'thumb_width' => 820,
    'thumb_quality' => 82,
    'max_upload_mb' => 15,
    'max_images_per_news' => 20,
    'max_megapixels' => 40,

    // Кількість збережених історичних бекапів news.json у data/backups/
    'max_backups' => 15,

    // Назва сайту (використовується у заголовках і Open Graph)
    'site_name' => 'Новоушицький фаховий коледж',
    'site_url' => 'https://ntpu.org.ua',
];
