<?php
declare(strict_types=1);

/**
 * Promaker Stock — configuration.
 *
 * Copy this file to `config.php` and fill it in.
 * Preferred location: ONE LEVEL ABOVE the web root (next to the `app/` folder).
 * If the host does not allow that, put it inside `app/` (which is not web-accessible
 * when the subdomain's document root is `public/`).
 */
return [
    'db' => [
        'host'    => 'localhost',
        'port'    => 3306,
        'name'    => 'promaker_stock',
        'user'    => 'CHANGE_ME',
        'pass'    => 'CHANGE_ME',
    ],

    // App password hash. Generate it in install.php (or: php -r "echo password_hash('...', PASSWORD_DEFAULT);")
    'app_password_hash' => '',

    // Random secret, at least 32 chars. install.php suggests one.
    'app_secret' => '',

    // Public base URL, no trailing slash. NFC tags hold {base_url}/t/{n}.
    'base_url' => 'https://stock.promaker.co.il',

    // Send the device cookie only over HTTPS. Keep true in production.
    'cookie_secure' => true,

    'timezone' => 'Asia/Jerusalem',

    // WooCommerce REST API — READ-ONLY key. The app never writes to the store. (stage 4)
    'woo' => [
        'url'    => 'https://promaker.co.il',
        'key'    => '',
        'secret' => '',
    ],

    // Web Push VAPID keys (stage 5)
    'vapid' => [
        'subject' => 'mailto:CHANGE_ME@promaker.co.il',
        'public'  => '',
        'private' => '',
    ],

    // Non-public folders (PDF uploads, backups). Defaults: {project}/storage/...
    'storage_dir' => null,

    'debug' => false,
];
