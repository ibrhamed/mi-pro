<?php
declare(strict_types=1);

/**
 * MI PRO - Application Configuration Example
 * انسخ هذا الملف إلى config.php وعدّل بيانات قاعدة البيانات حسب بيئتك.
 */

return [
    'app' => [
        'name'     => 'MI PRO',
        'subtitle' => 'نظام مقايسات أوامر عمل التوزيع — العقد الموحد',
        'timezone' => 'Asia/Riyadh',
        'base_url' => '', // اتركه فارغاً للاكتشاف التلقائي، أو حدد المسار مثل /mi-pro/public
    ],
    'db' => [
        'host'    => getenv('MIPRO_DB_HOST') ?: '127.0.0.1',
        'port'    => (int)(getenv('MIPRO_DB_PORT') ?: 3306),
        'name'    => getenv('MIPRO_DB_NAME') ?: 'mi_pro',
        'user'    => getenv('MIPRO_DB_USER') ?: 'root',
        'pass'    => getenv('MIPRO_DB_PASS') !== false ? (string)getenv('MIPRO_DB_PASS') : '',
        'charset' => 'utf8mb4',
    ],
];
