<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * مسح جهاز من الداتابيز نهائيًا: الجهاز + رقم زجاجته (لو مفيش جهاز تاني عليه)
 * + كل الروابط بتاعته (رفوف، توافقات، حجوزات). وبيتسجّل إنه اتمسح في settings
 * عشان كتالوج الأسماء ما يرجّعهوش تاني لا من الملف ولا من نسخة الـ SQL.
 *
 * @return array{brand:string,model_name:string,glasses:int[]}|null
 */
function purgeDeviceModel(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM device_models WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $dev = $st->fetch(PDO::FETCH_ASSOC);
    if (!$dev) {
        return null;
    }

    // أرقام الزجاج اللي الجهاز ده كان عليها
    $glasses = [];
    try {
        $g = $pdo->prepare('SELECT glass_no FROM device_glass_map WHERE device_id = ?');
        $g->execute([$id]);
        $glasses = array_map('intval', $g->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        $glasses = [];
    }

    foreach ([
        'DELETE FROM device_glass_map WHERE device_id = ?',
        'DELETE FROM screen_compatibility WHERE model_id = ?',
        'DELETE FROM screen_reservations WHERE model_id = ?',
        'DELETE FROM device_models WHERE id = ?',
    ] as $sql) {
        try {
            $pdo->prepare($sql)->execute([$id]);
        } catch (Throwable $e) {
            // جدول مش موجود في النسخة دي — بنكمّل
        }
    }

    // رقم الزجاجة: بيتشال لو مبقى عليه ولا جهاز
    $removedGlasses = [];
    foreach ($glasses as $no) {
        try {
            $c = $pdo->prepare('SELECT COUNT(*) FROM device_glass_map WHERE glass_no = ?');
            $c->execute([$no]);
            if ((int)$c->fetchColumn() > 0) {
                continue;
            }
            $pdo->prepare('DELETE FROM screen_glass_links WHERE glass_no = ?')->execute([$no]);
            $pdo->prepare('DELETE FROM screen_glasses WHERE glass_no = ?')->execute([$no]);
            $removedGlasses[] = $no;
        } catch (Throwable $e) {
            // الرقم هيفضل موجود من غير أجهزة
        }
    }

    // علامة المسح: الكتالوج مش هيزرع الاسم ده تاني
    $key = 'device_purged:' . mb_strtolower(trim((string)$dev['brand']) . '|' . trim((string)$dev['model_name']), 'UTF-8');
    try {
        $del = $pdo->prepare('DELETE FROM settings WHERE setting_key = ?');
        $del->execute([$key]);
        $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)')
            ->execute([$key, date('c')]);
        if (class_exists('Database', false)) {
            Database::forgetPurgedCache();
        }
    } catch (Throwable $e) {
        // مفيش settings: المسح اتعمل، بس الكتالوج ممكن يرجّعه
    }

    // الصورة المخزّنة بتتشال معاه
    try {
        if (function_exists('deviceImageLocalPath') && !empty($dev['image_slug'])) {
            $f = deviceImageLocalPath((string)$dev['image_slug']);
            if ($f !== null && is_file($f)) {
                @unlink($f);
            }
        }
    } catch (Throwable $e) {
        // مش مشكلة
    }

    return ['brand' => (string)$dev['brand'], 'model_name' => (string)$dev['model_name'], 'glasses' => $removedGlasses];
}

class Database
{
    private static ?PDO $pdo = null;

    public static function getConnection(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $driver = DB_DRIVER;

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        if ($driver === 'sqlite') {
            $sqlitePath = getenv('ASLY_SQLITE_PATH') ?: (sys_get_temp_dir() . '/asly_store_preview.sqlite');
            $isNew = !file_exists($sqlitePath) || filesize($sqlitePath) === 0;
            self::$pdo = new PDO('sqlite:' . $sqlitePath, null, null, $options);
            self::$pdo->exec('PRAGMA foreign_keys = ON;');
            if ($isNew) {
                self::initializeSqliteSchema(self::$pdo);
            } else {
                self::ensureProductColumnsSqlite(self::$pdo);
                self::ensureScreensSqlite(self::$pdo);
                self::ensureGlassColumns(self::$pdo);
                self::renameSupplierGlassLabels(self::$pdo);
                self::migrateScreensColumns(self::$pdo);
                self::rebuildLegacyProtectors(self::$pdo);
            }
            self::seedScreenCatalog(self::$pdo);
            self::migrateLegacyProtectors(self::$pdo);
            self::importScreensSeed(self::$pdo);
            self::resetGroupsOnce(self::$pdo);
            self::ensureDeviceNames(self::$pdo);
            return self::$pdo;
        }

        $dsnWithDb = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            DB_HOST,
            DB_PORT,
            DB_NAME,
            DB_CHARSET
        );

        try {
            self::$pdo = new PDO($dsnWithDb, DB_USER, DB_PASS, $options);
            self::$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
            $check = self::$pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
            if (!$check) {
                self::importMysqlDump(self::$pdo);
                self::migrateScreensColumns(self::$pdo);
                self::importScreensSeed(self::$pdo);
                self::markZeusLinks(self::$pdo);
            } else {
                self::ensureProductColumnsMysql(self::$pdo);
                self::ensureScreensMysql(self::$pdo);
                self::ensureGlassColumns(self::$pdo);
                self::renameSupplierGlassLabels(self::$pdo);
                self::migrateScreensColumns(self::$pdo);
                self::rebuildLegacyProtectors(self::$pdo);
            }
            self::seedScreenCatalog(self::$pdo);
            self::migrateLegacyProtectors(self::$pdo);
            self::importScreensSeed(self::$pdo);
            self::resetGroupsOnce(self::$pdo);
            self::ensureDeviceNames(self::$pdo);
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), '1049') !== false || stripos($e->getMessage(), 'Unknown database') !== false) {
                $dsnServer = sprintf('mysql:host=%s;port=%s;charset=%s', DB_HOST, DB_PORT, DB_CHARSET);
                $rootPdo = new PDO($dsnServer, DB_USER, DB_PASS, $options);
                $safeDb = preg_replace('/[^a-zA-Z0-9_]/', '', DB_NAME);
                $rootPdo->exec("CREATE DATABASE IF NOT EXISTS `{$safeDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                self::$pdo = new PDO($dsnWithDb, DB_USER, DB_PASS, $options);
                self::$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
                self::importMysqlDump(self::$pdo);
            } else {
                throw $e;
            }
        }

        return self::$pdo;
    }

    private static function ensureProductColumnsMysql(PDO $pdo): void
    {
        $cols = [];
        foreach ($pdo->query("SHOW COLUMNS FROM `products`")->fetchAll() as $c) {
            $cols[$c['Field']] = true;
        }
        $alterations = [
            'screen_type'          => "ALTER TABLE `products` ADD COLUMN `screen_type` VARCHAR(40) DEFAULT NULL AFTER `brand`",
            'width_mm'             => "ALTER TABLE `products` ADD COLUMN `width_mm` DECIMAL(6,2) DEFAULT NULL AFTER `screen_type`",
            'height_mm'            => "ALTER TABLE `products` ADD COLUMN `height_mm` DECIMAL(6,2) DEFAULT NULL AFTER `width_mm`",
            'name_en'              => "ALTER TABLE `products` ADD COLUMN `name_en` VARCHAR(200) DEFAULT NULL AFTER `name`",
            'specs_en'             => "ALTER TABLE `products` ADD COLUMN `specs_en` TEXT DEFAULT NULL AFTER `specs`",
            'description_en'       => "ALTER TABLE `products` ADD COLUMN `description_en` TEXT DEFAULT NULL AFTER `description`",
            'secondary_image_path' => "ALTER TABLE `products` ADD COLUMN `secondary_image_path` VARCHAR(255) DEFAULT NULL AFTER `image_path`",
        ];
        foreach ($alterations as $col => $sql) {
            if (!isset($cols[$col])) {
                $pdo->exec($sql);
            }
        }
    }

    private static function ensureScreensMysql(PDO $pdo): void
    {
        $needed = [
            "CREATE TABLE IF NOT EXISTS `screen_glasses` (
              `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `glass_no` INT UNSIGNED NOT NULL,
              `label` VARCHAR(120) DEFAULT NULL,
              `shelf_code` VARCHAR(40) DEFAULT NULL,
              `drawer_label` VARCHAR(80) DEFAULT NULL,
              `width_mm` DECIMAL(6,2) DEFAULT NULL,
              `height_mm` DECIMAL(6,2) DEFAULT NULL,
              `diag_inch` DECIMAL(4,2) DEFAULT NULL,
              `notes` VARCHAR(200) DEFAULT NULL,
              `is_active` TINYINT(1) NOT NULL DEFAULT 1,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_glass_no` (`glass_no`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `screen_glass_links` (
              `screen_id` INT UNSIGNED NOT NULL,
              `glass_no` INT UNSIGNED NOT NULL,
              `source` VARCHAR(20) NOT NULL DEFAULT 'manual',
              PRIMARY KEY (`screen_id`, `glass_no`),
              KEY `idx_glass_link_no` (`glass_no`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `device_glass_map` (
              `device_id` INT UNSIGNED NOT NULL,
              `glass_no` INT UNSIGNED NOT NULL,
              `source` VARCHAR(20) NOT NULL DEFAULT 'manual',
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`device_id`, `glass_no`),
              KEY `idx_glass_map_no` (`glass_no`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `screen_types` (
              `slug` VARCHAR(40) NOT NULL,
              `name_ar` VARCHAR(80) NOT NULL,
              `name_en` VARCHAR(80) NOT NULL,
              `sort_order` INT NOT NULL DEFAULT 0,
              `notes` VARCHAR(200) DEFAULT NULL,
              `is_active` TINYINT(1) NOT NULL DEFAULT 1,
              PRIMARY KEY (`slug`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `screen_type_prices` (
              `type_slug` VARCHAR(40) NOT NULL,
              `size_tier` TINYINT NOT NULL DEFAULT 1,
              `sell_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `cost_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `min_sell_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              PRIMARY KEY (`type_slug`, `size_tier`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `device_models` (
              `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `brand` VARCHAR(60) NOT NULL,
              `model_name` VARCHAR(120) NOT NULL,
              `model_name_ar` VARCHAR(120) DEFAULT NULL,
              `search_key` VARCHAR(220) NOT NULL DEFAULT '',
              `screen_inch` DECIMAL(4,2) DEFAULT NULL,
              `width_mm` DECIMAL(6,2) DEFAULT NULL,
              `height_mm` DECIMAL(6,2) DEFAULT NULL,
              `device_kind` VARCHAR(20) NOT NULL DEFAULT 'phone',
              `is_active` TINYINT(1) NOT NULL DEFAULT 1,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_device_model` (`brand`, `model_name`),
              KEY `idx_device_search` (`search_key`),
              KEY `idx_device_size` (`width_mm`, `height_mm`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `shelves` (
              `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `shelf_code` VARCHAR(20) NOT NULL,
              `label` VARCHAR(120) DEFAULT NULL,
              `sort_order` INT NOT NULL DEFAULT 0,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_shelf_code` (`shelf_code`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `screen_protectors` (
              `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `barcode` VARCHAR(100) NOT NULL,
              `code_type` VARCHAR(20) NOT NULL DEFAULT 'qr',
              `product_id` INT UNSIGNED DEFAULT NULL,
              `type_slug` VARCHAR(40) NOT NULL DEFAULT 'clear',
              `width_mm` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
              `height_mm` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
              `diag_inch` DECIMAL(4,2) DEFAULT NULL,
              `size_tier` TINYINT NOT NULL DEFAULT 1,
              `shelf_code` VARCHAR(20) DEFAULT NULL,
              `drawer_label` VARCHAR(40) DEFAULT NULL,
              `purchase_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `sell_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `min_sell_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `quantity` INT NOT NULL DEFAULT 0,
              `low_stock_threshold` INT NOT NULL DEFAULT 3,
              `notes` TEXT DEFAULT NULL,
              `is_active` TINYINT(1) NOT NULL DEFAULT 1,
              `created_by` INT UNSIGNED DEFAULT NULL,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_screen_barcode` (`barcode`),
              KEY `idx_screen_shelf` (`shelf_code`),
              KEY `idx_screen_qty` (`quantity`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `screen_compatibility` (
              `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `screen_id` INT UNSIGNED NOT NULL,
              `model_id` INT UNSIGNED NOT NULL,
              `link_type` VARCHAR(20) NOT NULL DEFAULT 'manual',
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_screen_model` (`screen_id`, `model_id`),
              KEY `idx_compat_model` (`model_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `screen_movements` (
              `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `screen_id` INT UNSIGNED NOT NULL,
              `movement_type` VARCHAR(20) NOT NULL DEFAULT 'adjust',
              `qty_before` INT NOT NULL DEFAULT 0,
              `qty_after` INT NOT NULL DEFAULT 0,
              `note` VARCHAR(200) DEFAULT NULL,
              `user_name` VARCHAR(120) DEFAULT NULL,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_screen_move` (`screen_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
        foreach ($needed as $sql) {
            $pdo->exec($sql);
        }
        $hasShelves = (int)$pdo->query("SELECT COUNT(*) FROM `shelves`")->fetchColumn();
        if ($hasShelves === 0) {
            $pdo->exec("INSERT IGNORE INTO `shelves` (`shelf_code`, `label`, `sort_order`) VALUES ('A','رف A',1),('B','رف B',2),('C','رف C',3),('D','رف D',4)");
        }
    }

    private static function ensureProductColumnsSqlite(PDO $pdo): void
    {
        $cols = [];
        foreach ($pdo->query("PRAGMA table_info(products)")->fetchAll() as $c) {
            $cols[$c['name']] = true;
        }
        $alterations = [
            'screen_type'          => "ALTER TABLE products ADD COLUMN screen_type TEXT DEFAULT NULL",
            'width_mm'             => "ALTER TABLE products ADD COLUMN width_mm REAL DEFAULT NULL",
            'height_mm'            => "ALTER TABLE products ADD COLUMN height_mm REAL DEFAULT NULL",
            'name_en'              => "ALTER TABLE products ADD COLUMN name_en TEXT DEFAULT NULL",
            'specs_en'             => "ALTER TABLE products ADD COLUMN specs_en TEXT DEFAULT NULL",
            'description_en'       => "ALTER TABLE products ADD COLUMN description_en TEXT DEFAULT NULL",
            'secondary_image_path' => "ALTER TABLE products ADD COLUMN secondary_image_path TEXT DEFAULT NULL",
        ];
        foreach ($alterations as $col => $sql) {
            if (!isset($cols[$col])) {
                $pdo->exec($sql);
            }
        }
    }

    private static function ensureScreensSqlite(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS screen_glasses (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                glass_no INTEGER NOT NULL UNIQUE,
                label TEXT DEFAULT NULL,
                shelf_code TEXT DEFAULT NULL,
                drawer_label TEXT DEFAULT NULL,
                total_qty INTEGER NOT NULL DEFAULT 0,
                width_mm REAL DEFAULT NULL,
                height_mm REAL DEFAULT NULL,
                diag_inch REAL DEFAULT NULL,
                notes TEXT DEFAULT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
            CREATE TABLE IF NOT EXISTS screen_glass_links (
                screen_id INTEGER NOT NULL,
                glass_no INTEGER NOT NULL,
                source TEXT NOT NULL DEFAULT 'manual',
                PRIMARY KEY (screen_id, glass_no)
            );
            CREATE TABLE IF NOT EXISTS device_glass_map (
                device_id INTEGER NOT NULL,
                glass_no INTEGER NOT NULL,
                source TEXT NOT NULL DEFAULT 'manual',
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                PRIMARY KEY (device_id, glass_no)
            );
            CREATE TABLE IF NOT EXISTS screen_types (
                slug TEXT PRIMARY KEY,
                name_ar TEXT NOT NULL,
                name_en TEXT NOT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                notes TEXT DEFAULT NULL,
                is_active INTEGER NOT NULL DEFAULT 1
            );
            CREATE TABLE IF NOT EXISTS screen_type_prices (
                type_slug TEXT NOT NULL,
                size_tier INTEGER NOT NULL DEFAULT 1,
                sell_price REAL NOT NULL DEFAULT 0,
                cost_price REAL NOT NULL DEFAULT 0,
                min_sell_price REAL NOT NULL DEFAULT 0,
                PRIMARY KEY (type_slug, size_tier)
            );
            CREATE TABLE IF NOT EXISTS device_models (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                brand TEXT NOT NULL,
                model_name TEXT NOT NULL,
                model_name_ar TEXT DEFAULT NULL,
                search_key TEXT NOT NULL DEFAULT '',
                screen_inch REAL DEFAULT NULL,
                width_mm REAL DEFAULT NULL,
                height_mm REAL DEFAULT NULL,
                device_kind TEXT NOT NULL DEFAULT 'phone',
                image_url TEXT DEFAULT NULL,
                image_slug TEXT DEFAULT NULL,
                image_alt TEXT DEFAULT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                UNIQUE (brand, model_name)
            );
            CREATE TABLE IF NOT EXISTS shelves (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                shelf_code TEXT NOT NULL UNIQUE,
                label TEXT DEFAULT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
            CREATE TABLE IF NOT EXISTS screen_protectors (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                barcode TEXT NOT NULL UNIQUE,
                code_type TEXT NOT NULL DEFAULT 'qr',
                product_id INTEGER DEFAULT NULL,
                type_slug TEXT NOT NULL DEFAULT 'clear',
                width_mm REAL NOT NULL DEFAULT 0,
                height_mm REAL NOT NULL DEFAULT 0,
                diag_inch REAL DEFAULT NULL,
                size_tier INTEGER NOT NULL DEFAULT 1,
                shelf_code TEXT DEFAULT NULL,
                drawer_label TEXT DEFAULT NULL,
                purchase_price REAL NOT NULL DEFAULT 0,
                sell_price REAL NOT NULL DEFAULT 0,
                min_sell_price REAL NOT NULL DEFAULT 0,
                quantity INTEGER NOT NULL DEFAULT 0,
                low_stock_threshold INTEGER NOT NULL DEFAULT 3,
                notes TEXT DEFAULT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_by INTEGER DEFAULT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
            CREATE TABLE IF NOT EXISTS screen_compatibility (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                screen_id INTEGER NOT NULL,
                model_id INTEGER NOT NULL,
                link_type TEXT NOT NULL DEFAULT 'manual',
                UNIQUE (screen_id, model_id)
            );
            CREATE TABLE IF NOT EXISTS screen_movements (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                screen_id INTEGER NOT NULL,
                movement_type TEXT NOT NULL DEFAULT 'adjust',
                qty_before INTEGER NOT NULL DEFAULT 0,
                qty_after INTEGER NOT NULL DEFAULT 0,
                note TEXT DEFAULT NULL,
                user_name TEXT DEFAULT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
        ");
    }

    /** brings an older install up to the current screens schema */
    private static function migrateScreensColumns(PDO $pdo): void
    {
        $specs = [
            'device_models' => [
                'screen_inch' => ['sqlite' => 'REAL DEFAULT NULL', 'mysql' => 'DECIMAL(4,2) DEFAULT NULL'],
                'width_mm'    => ['sqlite' => 'REAL DEFAULT NULL', 'mysql' => 'DECIMAL(6,2) DEFAULT NULL'],
                'height_mm'   => ['sqlite' => 'REAL DEFAULT NULL', 'mysql' => 'DECIMAL(6,2) DEFAULT NULL'],
                'device_kind' => ['sqlite' => "TEXT NOT NULL DEFAULT 'phone'", 'mysql' => "VARCHAR(20) NOT NULL DEFAULT 'phone'"],
            ],
            'screen_protectors' => [
                'type_slug'   => ['sqlite' => "TEXT NOT NULL DEFAULT 'clear'", 'mysql' => "VARCHAR(40) NOT NULL DEFAULT 'clear'"],
                'width_mm'    => ['sqlite' => 'REAL NOT NULL DEFAULT 0', 'mysql' => 'DECIMAL(6,2) NOT NULL DEFAULT 0.00'],
                'height_mm'   => ['sqlite' => 'REAL NOT NULL DEFAULT 0', 'mysql' => 'DECIMAL(6,2) NOT NULL DEFAULT 0.00'],
                'diag_inch'   => ['sqlite' => 'REAL DEFAULT NULL', 'mysql' => 'DECIMAL(4,2) DEFAULT NULL'],
                'size_tier'   => ['sqlite' => 'INTEGER NOT NULL DEFAULT 1', 'mysql' => 'TINYINT NOT NULL DEFAULT 1'],
            ],
            'screen_compatibility' => [
                'link_type' => ['sqlite' => "TEXT NOT NULL DEFAULT 'manual'", 'mysql' => "VARCHAR(20) NOT NULL DEFAULT 'manual'"],
            ],
        ];
        foreach ($specs as $table => $columns) {
            try {
                if (DB_DRIVER === 'sqlite') {
                    $have = [];
                    foreach ($pdo->query("PRAGMA table_info({$table})")->fetchAll() as $c) {
                        $have[$c['name']] = true;
                    }
                } else {
                    $have = [];
                    foreach ($pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll() as $c) {
                        $have[$c['Field']] = true;
                    }
                }
                foreach ($columns as $col => $def) {
                    if (isset($have[$col])) {
                        continue;
                    }
                    $pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $col . ' ' . $def[DB_DRIVER === 'sqlite' ? 'sqlite' : 'mysql']);
                }
            } catch (Throwable $e) {
                // table not there yet or no permission: the schema creation step handles it
            }
        }
    }

    /** older installs carry NOT NULL legacy columns (name/quality) that block the new inserts */
    /** يضيف أعمدة الرف/الدرج لجدول الأرقام على النسخ القديمة */
    private static function ensureGlassColumns(PDO $pdo): void
    {
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        try {
            if ($isSqlite) {
                $cols = [];
                foreach ($pdo->query('PRAGMA table_info(screen_glasses)')->fetchAll() as $c) {
                    $cols[$c['name']] = true;
                }
                if (!$cols) {
                    return;
                }
                if (!isset($cols['shelf_code'])) {
                    $pdo->exec("ALTER TABLE screen_glasses ADD COLUMN shelf_code TEXT DEFAULT NULL");
                }
                if (!isset($cols['drawer_label'])) {
                    $pdo->exec("ALTER TABLE screen_glasses ADD COLUMN drawer_label TEXT DEFAULT NULL");
                }
                if (!isset($cols['total_qty'])) {
                    $pdo->exec("ALTER TABLE screen_glasses ADD COLUMN total_qty INTEGER NOT NULL DEFAULT 0");
                }
                $devCols = [];
                foreach ($pdo->query('PRAGMA table_info(device_models)')->fetchAll() as $c) {
                    $devCols[$c['name']] = true;
                }
                if ($devCols && !isset($devCols['image_url'])) {
                    $pdo->exec("ALTER TABLE device_models ADD COLUMN image_url TEXT DEFAULT NULL");
                }
                if ($devCols && !isset($devCols['image_slug'])) {
                    $pdo->exec("ALTER TABLE device_models ADD COLUMN image_slug TEXT DEFAULT NULL");
                }
                if ($devCols && !isset($devCols['image_alt'])) {
                    $pdo->exec("ALTER TABLE device_models ADD COLUMN image_alt TEXT DEFAULT NULL");
                }
            } else {
                $cols = [];
                foreach ($pdo->query('SHOW COLUMNS FROM `screen_glasses`')->fetchAll() as $c) {
                    $cols[$c['Field']] = true;
                }
                if (!$cols) {
                    return;
                }
                if (!isset($cols['shelf_code'])) {
                    $pdo->exec("ALTER TABLE `screen_glasses` ADD COLUMN `shelf_code` VARCHAR(40) DEFAULT NULL AFTER `label`");
                }
                if (!isset($cols['drawer_label'])) {
                    $pdo->exec("ALTER TABLE `screen_glasses` ADD COLUMN `drawer_label` VARCHAR(80) DEFAULT NULL AFTER `shelf_code`");
                }
                if (!isset($cols['total_qty'])) {
                    $pdo->exec("ALTER TABLE `screen_glasses` ADD COLUMN `total_qty` INT NOT NULL DEFAULT 0 AFTER `drawer_label`");
                }
                $devCols = [];
                foreach ($pdo->query('SHOW COLUMNS FROM `device_models`')->fetchAll() as $c) {
                    $devCols[$c['Field']] = true;
                }
                if ($devCols && !isset($devCols['image_url'])) {
                    $pdo->exec("ALTER TABLE `device_models` ADD COLUMN `image_url` VARCHAR(255) DEFAULT NULL");
                }
                if ($devCols && !isset($devCols['image_slug'])) {
                    $pdo->exec("ALTER TABLE `device_models` ADD COLUMN `image_slug` VARCHAR(160) DEFAULT NULL");
                }
                if ($devCols && !isset($devCols['image_alt'])) {
                    $pdo->exec("ALTER TABLE `device_models` ADD COLUMN `image_alt` VARCHAR(160) DEFAULT NULL");
                }
            }
        } catch (Throwable $e) {
            // الجدول لسه مش موجود: هيتعمل بالأعمدة الجديدة من DDL
        }
    }

    /**
     * أسماء أرقام الزجاج كانت جاية من شيت المورد: «ZEUS A15 (6.52-inch)»، «Supplier group A11».
     * دي أسماء موردين مش أجهزة، فبتتغير لاسم الجهاز الحقيقي اللي على الرقم.
     * الاسم القديم بيفضل في notes كمرجع، ومبيتمسحش أي اسم الأدمن كتبه بإيده.
     */
    private static function renameSupplierGlassLabels(PDO $pdo): void
    {
        try {
            $rows = $pdo->query("SELECT glass_no, label, notes FROM screen_glasses WHERE label LIKE 'ZEUS%' OR label LIKE 'Supplier group%' OR label LIKE 'ASLY%'")->fetchAll();
        } catch (Throwable $e) {
            return;
        }
        if (!$rows) {
            return;
        }
        $devStmt = $pdo->prepare('SELECT d.brand, d.model_name FROM device_glass_map m INNER JOIN device_models d ON d.id = m.device_id WHERE m.glass_no = ? ORDER BY d.brand ASC, d.model_name ASC');
        $upd = $pdo->prepare('UPDATE screen_glasses SET label = ?, notes = ? WHERE glass_no = ?');
        foreach ($rows as $row) {
            $no = (int)$row['glass_no'];
            $devStmt->execute([$no]);
            $names = [];
            foreach ($devStmt->fetchAll() as $d) {
                $names[] = trim((string)$d['brand'] . ' ' . (string)$d['model_name']);
            }
            if (!$names) {
                $newLabel = 'رقم ' . $no . ' — فاضي';
            } elseif (count($names) === 1) {
                $newLabel = $names[0];
            } else {
                $head = implode(' · ', array_slice($names, 0, 3));
                $rest = count($names) - 3;
                $newLabel = $rest > 0 ? $head . ' +' . $rest : $head;
            }
            $note = trim((string)($row['notes'] ?? ''));
            if (!str_starts_with($note, 'اسم المورد')) {
                $note = trim('اسم المورد: ' . (string)$row['label'] . ($note !== '' ? ' — ' . $note : ''));
            }
            try {
                $upd->execute([mb_substr($newLabel, 0, 120), mb_substr($note, 0, 200), $no]);
            } catch (Throwable $e) {
                // صف واحد مش مشكلة
            }
        }
    }

    private static function rebuildLegacyProtectors(PDO $pdo): void
    {
        try {
            if (DB_DRIVER === 'sqlite') {
                $cols = [];
                foreach ($pdo->query('PRAGMA table_info(screen_protectors)')->fetchAll() as $c) {
                    $cols[$c['name']] = true;
                }
                if (!isset($cols['name'])) {
                    return;
                }
                $pdo->exec('
                    CREATE TABLE screen_protectors_mig (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        barcode TEXT NOT NULL UNIQUE,
                        code_type TEXT NOT NULL DEFAULT \'qr\',
                        product_id INTEGER DEFAULT NULL,
                        type_slug TEXT NOT NULL DEFAULT \'clear\',
                        width_mm REAL NOT NULL DEFAULT 0,
                        height_mm REAL NOT NULL DEFAULT 0,
                        diag_inch REAL DEFAULT NULL,
                        size_tier INTEGER NOT NULL DEFAULT 1,
                        shelf_code TEXT DEFAULT NULL,
                        drawer_label TEXT DEFAULT NULL,
                        purchase_price REAL NOT NULL DEFAULT 0,
                        sell_price REAL NOT NULL DEFAULT 0,
                        min_sell_price REAL NOT NULL DEFAULT 0,
                        quantity INTEGER NOT NULL DEFAULT 0,
                        low_stock_threshold INTEGER NOT NULL DEFAULT 3,
                        notes TEXT DEFAULT NULL,
                        is_active INTEGER NOT NULL DEFAULT 1,
                        created_by INTEGER DEFAULT NULL,
                        created_at TEXT DEFAULT NULL,
                        updated_at TEXT DEFAULT NULL,
                        name TEXT DEFAULT NULL,
                        name_en TEXT DEFAULT NULL,
                        quality TEXT DEFAULT NULL
                    )
                ');
                $pdo->exec('
                    INSERT INTO screen_protectors_mig
                        (id, barcode, code_type, product_id, type_slug, width_mm, height_mm, diag_inch, size_tier,
                         shelf_code, drawer_label, purchase_price, sell_price, min_sell_price, quantity,
                         low_stock_threshold, notes, is_active, created_by, created_at, updated_at, name, name_en, quality)
                    SELECT id, barcode, code_type, product_id, COALESCE(type_slug, \'clear\'), COALESCE(width_mm, 0),
                           COALESCE(height_mm, 0), diag_inch, COALESCE(size_tier, 1), shelf_code, drawer_label,
                           purchase_price, sell_price, min_sell_price, quantity, low_stock_threshold, notes,
                           is_active, created_by, created_at, updated_at, name, name_en, quality
                    FROM screen_protectors
                ');
                $pdo->exec('DROP TABLE screen_protectors');
                $pdo->exec('ALTER TABLE screen_protectors_mig RENAME TO screen_protectors');
                return;
            }
            // mysql: just relax the legacy NOT NULL columns
            $pdo->exec('ALTER TABLE `screen_protectors` MODIFY `name` VARCHAR(200) NULL DEFAULT NULL');
            $pdo->exec('ALTER TABLE `screen_protectors` MODIFY `name_en` VARCHAR(200) NULL DEFAULT NULL');
            $pdo->exec('ALTER TABLE `screen_protectors` MODIFY `quality` VARCHAR(40) NULL DEFAULT NULL');
        } catch (Throwable $e) {
            // nothing to migrate
        }
    }

    /** folds protectors created before the size-based catalog into the new rows, keeping their stock */
    private static function migrateLegacyProtectors(PDO $pdo): void
    {
        try {
            $legacy = $pdo->query('SELECT * FROM screen_protectors WHERE width_mm IS NULL OR width_mm <= 0')->fetchAll();
        } catch (Throwable $e) {
            return;
        }
        if (!$legacy) {
            return;
        }
        $validTypes = [];
        try {
            foreach ($pdo->query('SELECT slug FROM screen_types')->fetchAll() as $row) {
                $validTypes[$row['slug']] = true;
            }
        } catch (Throwable $e) {
            return;
        }
        $avgStmt = $pdo->prepare('
            SELECT AVG(m.width_mm) AS w, AVG(m.height_mm) AS h, COUNT(*) AS total
            FROM screen_compatibility c
            INNER JOIN device_models m ON m.id = c.model_id
            WHERE c.screen_id = ? AND m.width_mm IS NOT NULL
        ');
        $findStmt = $pdo->prepare('
            SELECT id FROM screen_protectors
            WHERE is_active = 1 AND width_mm > 0 AND type_slug = ? AND width_mm BETWEEN ? AND ? AND height_mm BETWEEN ? AND ?
            ORDER BY ABS(width_mm - ?) + ABS(height_mm - ?) ASC LIMIT 1
        ');
        $qtyStmt = $pdo->prepare('SELECT quantity FROM screen_protectors WHERE id = ?');
        $off = $pdo->prepare('UPDATE screen_protectors SET is_active = 0, updated_at = ? WHERE id = ?');
        $merge = $pdo->prepare('UPDATE screen_protectors SET quantity = ?, shelf_code = COALESCE(shelf_code, ?), drawer_label = COALESCE(drawer_label, ?), updated_at = ? WHERE id = ?');
        $resize = $pdo->prepare('UPDATE screen_protectors SET width_mm = ?, height_mm = ?, diag_inch = ?, size_tier = ?, updated_at = ? WHERE id = ?');
        $now = date('Y-m-d H:i:s');
        foreach ($legacy as $row) {
            $type = (string)($row['type_slug'] ?? '');
            if (!isset($validTypes[$type])) {
                $type = isset($validTypes['9h']) ? '9h' : array_key_first($validTypes);
            }
            $avgStmt->execute([(int)$row['id']]);
            $avg = $avgStmt->fetch() ?: null;
            $width = $avg && $avg['w'] !== null ? round((float)$avg['w'], 2) : 0.0;
            $height = $avg && $avg['h'] !== null ? round((float)$avg['h'], 2) : 0.0;
            if ($width <= 0 || $height <= 0) {
                $off->execute([$now, (int)$row['id']]);
                continue;
            }
            $diag = round(sqrt($width ** 2 + $height ** 2) / 25.4, 2);
            $tier = 0;
            $findStmt->execute([$type, $width - 1, $width + 1, $height - 1.5, $height + 1.5, $width, $height]);
            $targetId = (int)$findStmt->fetchColumn();
            if ($targetId > 0) {
                $qtyStmt->execute([$targetId]);
                $targetQty = (int)$qtyStmt->fetchColumn();
                $merge->execute([$targetQty + (int)$row['quantity'], $row['shelf_code'] ?? null, $row['drawer_label'] ?? null, $now, $targetId]);
                $off->execute([$now, (int)$row['id']]);
            } else {
                $resize->execute([$width, $height, $diag, $tier, $now, (int)$row['id']]);
            }
        }
    }

    /** retires the old 8-type / size-tier catalog: only HD, Banda and Privacy stay on sale */
    private static function markZeusLinks(PDO $pdo): void
    {
        try {
            $pdo->exec("UPDATE screen_compatibility SET link_type = 'zeus' WHERE link_type = 'manual' AND screen_id IN (SELECT id FROM screen_protectors WHERE barcode LIKE 'ZS-%')");
        } catch (Throwable $e) {
            // pre-ZEUS install: nothing to label
        }
    }

    /**
     * زرع الكتالوج بيحصل مرة واحدة بس في عمر المتجر.
     * بعد كده الداتا بيز هي المصدر الوحيد: لو المستخدم مسح المنتجات أو الاسكرينات
     * من اللوحة، الصفحة لازم تفضل فاضية ومفيش حاجة ترجّعها لوحدها.
     */
    private static function seedScreenCatalog(PDO $pdo): void
    {
        try {
            $pdo->query("SELECT COUNT(*) FROM `device_models`")->fetchColumn();
        } catch (Throwable $e) {
            return;
        }
        $sqlFile = self::storeDataFile();
        if (!is_file($sqlFile)) {
            return;
        }
        // الماركر اتسجل خالص؟ يبقى الكتالوج سبق استورد في المتجر ده وخلاص
        try {
            $landed = (int)$pdo->query("SELECT COUNT(*) FROM settings WHERE setting_key = 'screens_catalog_seeded' AND setting_value <> ''")->fetchColumn();
            if ($landed > 0) {
                return;
            }
        } catch (Throwable $e) {
            return; // مفيش جدول settings: مش هنقدر نعرف، والأمان إننا منزرعش
        }
        // الجداول اللي فيها بيانات بتتساب زي ما هي، واللي فاضية بس هي اللي بتتزرع
        try {
            $catalogTables = ['screen_types', 'screen_type_prices', 'device_models', 'screen_protectors', 'screen_compatibility', 'products'];
            $allFilled = true;
            foreach ($catalogTables as $table) {
                if ((int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn() === 0) {
                    $allFilled = false;
                    break;
                }
            }
            if ($allFilled) {
                self::markZeusLinks($pdo);
                self::markCatalogSeeded($pdo);
                return;
            }
        } catch (Throwable $e) {
            return;
        }
        // أول مرة في المتجر ده: نستورد الكتالوج اللي جاي مع النسخة
        self::replayCatalogStatements($pdo, $sqlFile);
        self::markZeusLinks($pdo);
        self::markCatalogSeeded($pdo);
    }

    /**
     * تصفير المجموعات مرة واحدة: الأسماء كلها بتفضل موجودة، ومفيش أي مجموعة ولا توافق جاهز.
     * الأدمن هو اللي يعمل المجموعات. النسخة القديمة بتتحفظ في settings قبل المسح.
     * بعد التصفير: أي جهاز ملوش مجموعة بيقف لوحده في بلوك «أجهزة ملهاش توافقات»,
     * وأول ما تحطّله رف وعدد بيبقى مجموعة لوحده برقم.
     */
    private static function resetGroupsOnce(PDO $pdo): void
    {
        try {
            if ((int)$pdo->query("SELECT COUNT(*) FROM settings WHERE setting_key = 'groups_reset_v1'")->fetchColumn() > 0) {
                return;
            }
        } catch (Throwable $e) {
            return; // مفيش جدول settings: مش هنلمس حاجة
        }
        try {
            // ١) نسخة احتياطية من الأرقام القديمة قبل المسح
            $backup = ['glasses' => [], 'devices' => []];
            foreach ($pdo->query('SELECT glass_no, label, shelf_code, drawer_label FROM screen_glasses ORDER BY glass_no ASC') as $g) {
                $backup['glasses'][] = $g;
            }
            foreach ($pdo->query('SELECT device_id, glass_no FROM device_glass_map') as $m) {
                $backup['devices'][] = $m;
            }
            $json = json_encode($backup, JSON_UNESCAPED_UNICODE) ?: '{}';
            $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute(['groups_backup_v1']);
            $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)')
                ->execute(['groups_backup_v1', mb_substr($json, 0, 60000)]);

            // ٢) مسح المجموعات والتوافقات — الأسماء بس هي اللي بتفضل
            $pdo->exec('DELETE FROM device_glass_map');
            $pdo->exec('DELETE FROM screen_glass_links');
            $pdo->exec('DELETE FROM screen_compatibility');
            $pdo->exec('DELETE FROM screen_protectors');
            $pdo->exec('DELETE FROM screen_glasses');

            $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)')->execute(['groups_reset_v1', '1']);
        } catch (Throwable $e) {
            error_log('groups reset: ' . $e->getMessage());
        }
    }

    /**
     * الأجهزة اللي الأدمن مسحها نهائيًا من اللوحة.
     * المفتاح بيتخزن في settings بالشكل `device_purged:<brand>|<model>`،
     * فالكتالوج ما يرجّعهاش تاني لا من ملف الأسماء ولا من نسخة الـ SQL.
     *
     * @return array<string,string>
     */
    /** @var array<int,array<string,string>> كاش لكل اتصال — بيتفضّى أول ما يتغيّر أي مسح */
    private static array $purgedCache = [];

    public static function purgedDevices(PDO $pdo): array
    {
        $k = spl_object_id($pdo);
        if (isset(self::$purgedCache[$k])) {
            return self::$purgedCache[$k];
        }
        $out = [];
        try {
            foreach ($pdo->query("SELECT setting_key FROM settings WHERE setting_key LIKE 'device_purged:%'")->fetchAll(PDO::FETCH_COLUMN) as $key) {
                $out[substr((string)$key, strlen('device_purged:'))] = '1';
            }
        } catch (Throwable $e) {
            $out = []; // مفيش جدول settings
        }
        return self::$purgedCache[$k] = $out;
    }

    /** بعد أي مسح/إرجاع: الكاش لازم يتقرأ من الداتابيز تاني */
    public static function forgetPurgedCache(): void
    {
        self::$purgedCache = [];
    }

    /** هل الجهاز ده اتمسح نهائيًا؟ */
    public static function isDevicePurged(PDO $pdo, string $brand, string $model): bool
    {
        $key = mb_strtolower(trim($brand) . '|' . trim($model), 'UTF-8');
        return isset(self::purgedDevices($pdo)[$key]);
    }

    /**
     * تنفيذ علامات المسح: أي جهاز الأدمن قال «امسحه» بيتشال هو وكل روابطه،
     * حتى لو رجع تاني من ملف الأسماء أو من نسخة الـ SQL.
     */
    public static function purgeDeletedDevices(PDO $pdo): int
    {
        self::forgetPurgedCache();
        $purged = self::purgedDevices($pdo);
        if (empty($purged)) {
            return 0;
        }
        $removed = 0;
        foreach (array_keys($purged) as $key) {
            $pos = strpos($key, '|');
            if ($pos === false) {
                continue;
            }
            $brand = substr($key, 0, $pos);
            $model = substr($key, $pos + 1);
            try {
                $st = $pdo->prepare('SELECT id FROM device_models WHERE LOWER(brand) = ? AND LOWER(model_name) = ?');
                $st->execute([$brand, $model]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    purgeDeviceModel($pdo, (int)$id);
                    $removed++;
                }
            } catch (Throwable $e) {
                // جدول مش موجود أو سطر مش سليم — بنكمّل الباقي
            }
        }
        return $removed;
    }

    private static function markCatalogSeeded(PDO $pdo): void
    {
        try {
            $pdo->exec("DELETE FROM settings WHERE setting_key = 'screens_catalog_seeded'");
            $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('screens_catalog_seeded', '3')");
        } catch (Throwable $e) {
            // marker is only an optimisation
        }
    }

    /**
     * كتالوج أسماء الأجهزة: بيتزرع من database/names/device_names.tsv،
     * وبيشتغل على المتجر الموجود كمان (مش بس التثبيت الجديد)، عشان الأدمن
     * يلاقي كل أسماء الموبايلات جاهزة بالمـاركة. بيزوّد اللي ناقص بس.
     */
    public static function ensureDeviceNames(PDO $pdo): void
    {
        $file = APP_ROOT . '/database/names/device_names.tsv';
        if (!is_file($file)) {
            return;
        }
        try {
            $pdo->query('SELECT COUNT(*) FROM `device_models`')->fetchColumn();
        } catch (Throwable $e) {
            return;
        }
        // إصدار الكتالوج: لو الماركر موجود، مفيش لازمة نعيد كل مرة
        $version = (string)@filesize($file) . '-' . (string)@filemtime($file);
        try {
            $row = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'device_names_version' LIMIT 1");
            $row->execute();
            if ((string)$row->fetchColumn() === $version) {
                return;
            }
        } catch (Throwable $e) {
            // مفيش جدول settings: نكمل، الإدخال نفسه آمن (INSERT OR IGNORE)
        }

        $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $batch = [];
        $purged = self::purgedDevices($pdo);
        $flush = function (array $batch) use ($pdo, $sqlite, $purged): void {
            if (empty($batch)) {
                return;
            }
            if (!empty($purged)) {
                $batch = array_values(array_filter($batch, function (array $pair) use ($purged): bool {
                    $key = mb_strtolower(trim($pair[0]) . '|' . trim($pair[1]), 'UTF-8');
                    return !isset($purged[$key]);
                }));
                if (empty($batch)) {
                    return;
                }
            }
            $values = implode(',', array_fill(0, count($batch), '(?,?,?)'));
            $lead = $sqlite ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
            $stmt = $pdo->prepare("$lead INTO device_models (brand, model_name, search_key) VALUES $values");
            $flat = [];
            foreach ($batch as $pair) {
                $flat[] = $pair[0];
                $flat[] = $pair[1];
                $flat[] = mb_strtolower($pair[0] . ' ' . $pair[1], 'UTF-8');
            }
            try {
                $stmt->execute($flat);
            } catch (Throwable $e) {
                error_log('device names seed: ' . $e->getMessage());
            }
        };
        // الصور من كتالوج المشروع: brand|model -> slug
        $images = [];
        $imageAlts = [];
        $catFile = APP_ROOT . '/database/names/phone_catalog.json';
        if (is_file($catFile)) {
            $cat = json_decode((string)file_get_contents($catFile), true);
            if (is_array($cat)) {
                foreach ($cat as $brand => $models) {
                    if (!is_array($models)) {
                        continue;
                    }
                    foreach ($models as $model => $info) {
                        $slug = is_array($info) ? (string)($info['slug'] ?? '') : '';
                        if ($slug !== '') {
                            $key = mb_strtolower($brand, 'UTF-8') . '|' . mb_strtolower((string)$model, 'UTF-8');
                            $images[$key] = $slug;
                            $alt = is_array($info) ? (string)($info['alt'] ?? '') : '';
                            if ($alt !== '' && $alt !== $slug) {
                                $imageAlts[$key] = $alt;
                            }
                        }
                    }
                }
            }
        }
        foreach ($lines as $line) {
            if ($line !== '' && $line[0] === '#') {
                continue;
            }
            $parts = explode("\t", $line);
            if (count($parts) < 2) {
                continue;
            }
            $brand = trim($parts[0]);
            $name = trim($parts[1]);
            if ($brand === '' || $name === '') {
                continue;
            }
            $batch[] = [$brand, $name];
            if (count($batch) >= 300) {
                $flush($batch);
                $batch = [];
            }
        }
        $flush($batch);

        // ٢) تثبيت الصور على الأسماء اللي اتزرعت (مرة واحدة كل إصدار كتالوج)
        if ($images) {
            $hasImg = false;
            try {
                $pdo->query('SELECT image_slug FROM device_models LIMIT 1');
                $hasImg = true;
            } catch (Throwable $e) {
                $hasImg = false;
            }
            if ($hasImg) {
                // السكيمة كمان لازم تكون فيها العمود اللي بيسجّل اللينك البديل
                try {
                    $pdo->query('SELECT image_alt FROM device_models LIMIT 1');
                } catch (Throwable $e) {
                    try {
                        $pdo->exec("ALTER TABLE device_models ADD COLUMN image_alt VARCHAR(191) DEFAULT NULL");
                    } catch (Throwable $e2) {
                        // عمود موجود أو الداتابيز مش بتقبل — بنكمل بالصورة الأساسية بس
                    }
                }
                $hasAlt = false;
                try {
                    $pdo->query('SELECT image_alt FROM device_models LIMIT 1');
                    $hasAlt = true;
                } catch (Throwable $e) {
                    $hasAlt = false;
                }
                $upd = $hasAlt
                    ? $pdo->prepare('UPDATE device_models SET image_slug = ?, image_url = ?, image_alt = ? WHERE id = ?')
                    : $pdo->prepare('UPDATE device_models SET image_slug = ?, image_url = ? WHERE id = ?');
                // بنقرأ الكل — مش الفاضي بس — عشان اللينكات القديمة الغلط تتصلّح (كانت فيها أقواس)
                $selSql = $hasAlt
                    ? 'SELECT id, brand, model_name, image_slug, image_url, image_alt FROM device_models'
                    : 'SELECT id, brand, model_name, image_slug, image_url FROM device_models';
                $sel = $pdo->prepare($selSql);
                $sel->execute();
                $pending = $sel->fetchAll();
                foreach ($pending as $row) {
                    $key = mb_strtolower((string)$row['brand'], 'UTF-8') . '|' . mb_strtolower((string)$row['model_name'], 'UTF-8');
                    if (!isset($images[$key])) {
                        continue;
                    }
                    $slug = $images[$key];
                    $alt = $imageAlts[$key] ?? null;
                    $curUrl = (string)($row['image_url'] ?? '');
                    // صورة نزّلتها بنفسك جوه المشروع؟ منلمسهاش
                    if ($curUrl !== '' && !preg_match('#^https?://#i', $curUrl)) {
                        continue;
                    }
                    // لينك صورة حطّه الأدمن بنفسه (دريڤ/جوجل)؟ منكتبش عليه أبدًا
                    if ($curUrl !== '' && stripos($curUrl, 'gsmarena.com') === false) {
                        continue;
                    }
                    $curSlug = (string)($row['image_slug'] ?? '');
                    if ($curSlug === $slug && $curUrl !== '') {
                        continue; // محدّثة خلاص
                    }
                    try {
                        if ($hasAlt) {
                            $upd->execute([$slug, 'https://fdn2.gsmarena.com/vv/bigpic/' . $slug . '.jpg', $alt, (int)$row['id']]);
                        } else {
                            $upd->execute([$slug, 'https://fdn2.gsmarena.com/vv/bigpic/' . $slug . '.jpg', (int)$row['id']]);
                        }
                    } catch (Throwable $e) {
                        break;
                    }
                }
            }
        }

        try {
            $pdo->exec("DELETE FROM settings WHERE setting_key = 'device_names_version'");
            $ins = $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('device_names_version', ?)");
            $ins->execute([$version]);
        } catch (Throwable $e) {
            // الماركر تحسين بس
        }
        // لو الكتالوج رجّع جهاز الأدمن مسحه، بيتشال تاني على طول
        self::purgeDeletedDevices($pdo);
    }

    /** يقرأ ملف البيانات ويشغل جمل الكتالوج بس (منتجات/اسكرينات/موديلات/توافقات) */
    private static function replayCatalogStatements(PDO $pdo, string $sqlFile): void
    {
        $raw = (string)file_get_contents($sqlFile);
        // التعليقات سطر بسطر: سطر SQL جوه تعليق مش جملة
        $raw = preg_replace('/^\s*(?:--|#).*$/m', '', $raw) ?? $raw;
        // نفس القاعدة: الجدول اللي فيه بيانات مبيتمسش
        $empty = [];
        foreach (['screen_types', 'screen_type_prices', 'device_models', 'screen_protectors', 'screen_compatibility', 'products', 'screen_glasses', 'screen_glass_links', 'device_glass_map'] as $t) {
            try {
                $empty[$t] = (int)$pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn() === 0;
            } catch (Throwable $e) {
                $empty[$t] = false;
            }
        }
        $statements = preg_split('/;\s*/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $wanted = [
            'INSERT IGNORE INTO `screen_types`',
            'INSERT IGNORE INTO `screen_type_prices`',
            'INSERT IGNORE INTO `device_models`',
            'INSERT IGNORE INTO `screen_protectors`',
            'INSERT IGNORE INTO `screen_compatibility`',
            'INSERT OR IGNORE INTO `screen_compatibility`',
            'INSERT IGNORE INTO `products`',
            'INSERT IGNORE INTO `screen_glasses`',
            'INSERT IGNORE INTO `screen_glass_links`',
            'INSERT IGNORE INTO `device_glass_map`',
            'UPDATE `screen_protectors`',
            'UPDATE `products`',
            'SET SQL_MODE',
        ];
        foreach ($statements as $stmt) {
            $stmt = trim($stmt);
            if ($stmt === '') {
                continue;
            }
            $ok = false;
            foreach ($wanted as $prefix) {
                if (strpos($stmt, $prefix) === 0) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                continue;
            }
            // على أي جدول بتشتغل الجملة دي؟ لو فيه بيانات، سيبها
            if (preg_match('/^(?:INSERT\s+(?:IGNORE\s+)?INTO|INSERT\s+OR\s+IGNORE\s+INTO|UPDATE)\s+`?([a-z_]+)`?/i', $stmt, $tm)) {
                $target = strtolower($tm[1]);
                if (isset($empty[$target]) && !$empty[$target]) {
                    continue;
                }
            }
            if (DB_DRIVER === 'sqlite') {
                $stmt = self::mysqlToSqlite($stmt);
                if ($stmt === '') {
                    continue;
                }
            }
            try {
                $pdo->exec($stmt);
            } catch (Throwable $e) {
                if (DB_DRIVER !== 'sqlite' && stripos($e->getMessage(), 'Duplicate') === false) {
                    error_log('catalog seed: ' . $e->getMessage());
                }
            }
        }
        // آخر خطوة: الأجهزة اللي الأدمن مسحها متفضلش موجودة حتى لو كانت جوه النسخة
        self::purgeDeletedDevices($pdo);
    }

    public static function importMysqlDump(PDO $pdo): void
    {
        $sqlFile = APP_ROOT . '/database/asly_store.sql';
        if (!is_file($sqlFile)) {
            return;
        }
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = (string)file_get_contents($sqlFile);
        $lines = preg_split('/\r\n|\r|\n/', $sql) ?: [];
        $cleanLines = [];
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '' || strpos($trimmed, '--') === 0) {
                continue;
            }
            $cleanLines[] = $line;
        }
        $cleanSql = implode("\n", $cleanLines);
        // split on the ';' that ends a statement, not on one inside a quoted value
        $statements = preg_split('/;\s*(?=\n|$)/', $cleanSql) ?: [];
        foreach ($statements as $stmt) {
            $stmt = trim($stmt);
            if ($stmt === '' || stripos($stmt, 'CREATE DATABASE') === 0 || stripos($stmt, 'USE ') === 0) {
                continue;
            }
            if ($isSqlite) {
                // the dump is MySQL dialect: skip session settings and speak sqlite for the rest
                if (preg_match('/^(SET|LOCK|UNLOCK|START TRANSACTION|COMMIT|ALTER TABLE .* (DISABLE|ENABLE) KEYS)/i', $stmt)) {
                    continue;
                }
                $stmt = self::mysqlToSqlite($stmt);
                if ($stmt === '') {
                    continue;
                }
            }
            $pdo->exec($stmt);
        }
    }

    private static function storeDataFile(): string
    {
        $data = APP_ROOT . '/database/asly_store_data.sql';
        if (is_file($data)) {
            return $data;
        }
        // older packages carried data inside asly_store.sql
        return APP_ROOT . '/database/asly_store.sql';
    }


    /** import database/asly_store_data.sql (catalog, glass numbers and their phones) — safe to run twice */
    public static function importScreensSeed(PDO $pdo): void
    {
        $file = self::storeDataFile();
        if (!is_file($file)) {
            return;
        }
        try {
            $done = $pdo->query("SELECT COUNT(*) FROM settings WHERE setting_key = 'screens_seed' AND setting_value LIKE 'v3%'")->fetchColumn();
            if ((int)$done > 0) {
                return;
            }
        } catch (Throwable $e) {
            // no settings table yet
        }
        // الدادا بيز هي المصدر: أي جدول المستخدم مسحه بيفضل فاضي، مش بيترجع من الملف
        $guarded = [
            'users', 'settings', 'shelves', 'contact_channels', 'products',
            'screen_types', 'screen_type_prices', 'screen_protectors', 'screen_compatibility',
            'screen_glasses', 'screen_glass_links', 'device_glass_map', 'device_models',
        ];
        $empty = [];
        foreach ($guarded as $table) {
            try {
                $empty[$table] = (int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn() === 0;
            } catch (Throwable $e) {
                $empty[$table] = false;
            }
        }
        // كل الجداول فيها بيانات؟ مفيش حاجة تتعمل
        if (!in_array(true, $empty, true)) {
            self::markDataImported($pdo);
            return;
        }
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $lines = preg_split('/\r\n|\r|\n/', (string)file_get_contents($file)) ?: [];
        $clean = [];
        foreach ($lines as $line) {
            $t = ltrim($line);
            if ($t === '' || strpos($t, '--') === 0) {
                continue;
            }
            $clean[] = $line;
        }
        $touched = [];
        foreach (preg_split('/;\s*(?=\n|$)/', implode("\n", $clean)) ?: [] as $stmt) {
            $stmt = trim($stmt);
            if ($stmt === '') {
                continue;
            }
            if (!preg_match('/^(?:INSERT\s+(?:IGNORE\s+)?INTO|INSERT\s+OR\s+IGNORE\s+INTO|UPDATE)\s+`?([a-z_]+)`?/i', $stmt, $m)) {
                continue;
            }
            $table = strtolower($m[1]);
            if (!isset($empty[$table]) || !$empty[$table]) {
                continue; // الجدول فيه بيانات: سيبها زي ما هي
            }
            if ($isSqlite) {
                if (preg_match('/^(SET|LOCK|UNLOCK|START TRANSACTION|COMMIT)/i', $stmt)) {
                    continue;
                }
                $stmt = self::mysqlToSqlite($stmt);
                if ($stmt === '') {
                    continue;
                }
            }
            try {
                $pdo->exec($stmt);
                $touched[$table] = true;
            } catch (PDOException $e) {
                if (stripos($e->getMessage(), 'already exists') === false && stripos($e->getMessage(), 'Duplicate') === false) {
                    error_log('store data: ' . $e->getMessage());
                }
            }
        }
        self::markDataImported($pdo, $touched);
    }

    private static function markDataImported(PDO $pdo, array $touched = []): void
    {
        try {
            $pdo->exec("DELETE FROM settings WHERE setting_key = 'screens_seed'");
            $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('screens_seed', ?)")
                ->execute(['v3 ' . ($touched ? implode(',', array_keys($touched)) : 'noop') . ' ' . date('Y-m-d')]);
        } catch (Throwable $e) {
            // marker only
        }
    }

    /** rewrites one MySQL statement so sqlite (used by the local preview) can run the shipped dump */
    private static function mysqlToSqlite(string $stmt): string
    {
        $stmt = preg_replace('/^INSERT\s+(?:IGNORE|LOW_PRIORITY\s+IGNORE)?\s*INTO/i', 'INSERT OR IGNORE INTO', $stmt);
        // "INSERT OR IGNORE INTO t (cols)\nSELECT …" — sqlite wants the column list closed on the same line
        if (stripos($stmt, 'INSERT') === 0) {
            $stmt = preg_replace('/\)\s*\n\s*(SELECT\b)/i', ') $1', $stmt);
        }
        $stmt = preg_replace('/\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+.*$/is', '', $stmt);
        $stmt = str_replace('`', '', $stmt);
        if (stripos(ltrim($stmt), 'CREATE TABLE') === 0) {
            $stmt = self::mysqlCreateToSqlite($stmt);
            if ($stmt === '') {
                return '';
            }
        }
        return rtrim(trim($stmt), ';');
    }

    /** converts a MySQL CREATE TABLE into its sqlite equivalent */
    private static function mysqlCreateToSqlite(string $stmt): string
    {
        $stmt = preg_replace('/\)\s*ENGINE\s*=?\s*\w+.*$/is', ')', $stmt);
        $stmt = preg_replace('/\bUNSIGNED\b/i', '', $stmt);
        $stmt = preg_replace('/\bTINYINT\(\d+\)/i', 'INTEGER', $stmt);
        $stmt = preg_replace('/\b(?:BIG|MEDIUM|SMALL)?INT(?:\(\d+\))?/i', 'INTEGER', $stmt);
        $stmt = preg_replace('/\b(?:VAR)?CHAR\(\d+\)/i', 'TEXT', $stmt);
        $stmt = preg_replace('/\b(?:LONGTEXT|MEDIUMTEXT|TINYTEXT|TEXT)\b/i', 'TEXT', $stmt);
        $stmt = preg_replace('/\b(?:DECIMAL|DOUBLE|FLOAT)\([\d,\s]+\)/i', 'REAL', $stmt);
        $stmt = preg_replace('/\b(?:ENUM|SET)\s*\([^)]*\)/i', 'TEXT', $stmt);
        $stmt = preg_replace('/\bDEFAULT\s+CURRENT_TIMESTAMP(?:\(\))?/i', "DEFAULT CURRENT_TIMESTAMP", $stmt);
        $stmt = preg_replace('/\bON\s+UPDATE\s+CURRENT_TIMESTAMP(?:\(\))?/i', '', $stmt);
        $stmt = preg_replace('/\bAUTO_INCREMENT\b/i', 'AUTOINCREMENT', $stmt);
        $stmt = preg_replace('/\bCHARACTER\s+SET\s+\w+/i', '', $stmt);
        $stmt = preg_replace('/\bCOLLATE\s+\w+/i', '', $stmt);
        $stmt = preg_replace("/\\bCOMMENT\\s+'(?:[^'\\\\]|\\\\.)*'/i", '', $stmt);
        // inline indexes are not valid inside sqlite's column list: lift them out as CREATE INDEX
        $stmt = preg_replace('/,\s*(?:UNIQUE\s+)?(?:KEY|INDEX)\s+\w+\s*\([^)]*\)/i', '', $stmt);
        $stmt = preg_replace('/,\s*CONSTRAINT\s+\w+\s+FOREIGN\s+KEY\s*\([^)]*\)\s*REFERENCES\s+\w+\s*\([^)]*\)(?:\s+ON\s+(?:DELETE|UPDATE)\s+\w+)*/i', '', $stmt);
        $stmt = preg_replace('/,\s*(?:FULLTEXT|SPATIAL)\s+(?:KEY|INDEX)\s+\w+\s*\([^)]*\)/i', '', $stmt);
        // trailing commas left behind by the removals
        $stmt = preg_replace('/,\s*\)/', ')', $stmt);
        // AUTOINCREMENT only works on INTEGER PRIMARY KEY (sqlite rule)
        if (stripos($stmt, 'AUTOINCREMENT') !== false) {
            $stmt = preg_replace('/^(\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?\w+\s*\(\s*)(\w+)\s+INTEGER\s+NOT\s+NULL\s+AUTOINCREMENT/i', '$1$2 INTEGER PRIMARY KEY AUTOINCREMENT', $stmt);
            if (stripos($stmt, 'PRIMARY KEY') === false) {
                $stmt = preg_replace('/\bAUTOINCREMENT\b/i', '', $stmt);
            }
        }
        return trim($stmt);
    }

    private static function initializeSqliteSchema(PDO $pdo): void
    {
        self::ensureScreensSqlite($pdo);
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                full_name TEXT NOT NULL,
                username TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT 'staff',
                phone TEXT DEFAULT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
            CREATE TABLE IF NOT EXISTS settings (
                setting_key TEXT PRIMARY KEY,
                setting_value TEXT DEFAULT NULL
            );
            CREATE TABLE IF NOT EXISTS contact_channels (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                channel_type TEXT NOT NULL DEFAULT 'phone',
                label TEXT NOT NULL,
                value TEXT NOT NULL,
                url TEXT DEFAULT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
            CREATE TABLE IF NOT EXISTS products (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                barcode TEXT NOT NULL UNIQUE,
                code_type TEXT NOT NULL DEFAULT 'qr',
                name TEXT NOT NULL,
                name_en TEXT DEFAULT NULL,
                category TEXT NOT NULL DEFAULT 'laptops',
                condition_status TEXT NOT NULL DEFAULT 'new',
                brand TEXT DEFAULT NULL,
                screen_type TEXT DEFAULT NULL,
                width_mm REAL DEFAULT NULL,
                height_mm REAL DEFAULT NULL,
                specs TEXT DEFAULT NULL,
                specs_en TEXT DEFAULT NULL,
                description TEXT DEFAULT NULL,
                description_en TEXT DEFAULT NULL,
                image_path TEXT DEFAULT NULL,
                secondary_image_path TEXT DEFAULT NULL,
                purchase_price REAL NOT NULL DEFAULT 0,
                sell_price REAL NOT NULL DEFAULT 0,
                min_sell_price REAL NOT NULL DEFAULT 0,
                quantity INTEGER NOT NULL DEFAULT 1,
                low_stock_threshold INTEGER NOT NULL DEFAULT 2,
                warranty_default TEXT DEFAULT 'ضمان الفحص والتجربة - أصلي تك ستور',
                show_on_landing INTEGER NOT NULL DEFAULT 1,
                is_featured INTEGER NOT NULL DEFAULT 0,
                created_by INTEGER DEFAULT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
            CREATE TABLE IF NOT EXISTS invoices (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                invoice_number TEXT NOT NULL UNIQUE,
                public_token TEXT NOT NULL UNIQUE,
                customer_name TEXT NOT NULL DEFAULT 'عميل نقدي',
                customer_phone TEXT DEFAULT NULL,
                total_amount REAL NOT NULL DEFAULT 0,
                total_cost REAL NOT NULL DEFAULT 0,
                total_profit REAL NOT NULL DEFAULT 0,
                payment_method TEXT NOT NULL DEFAULT 'cash',
                notes TEXT DEFAULT NULL,
                sold_by INTEGER NOT NULL,
                sold_by_name TEXT NOT NULL,
                sale_date TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
            CREATE TABLE IF NOT EXISTS invoice_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                invoice_id INTEGER NOT NULL,
                product_id INTEGER DEFAULT NULL,
                product_name TEXT NOT NULL,
                product_barcode TEXT DEFAULT NULL,
                serial_imei TEXT DEFAULT NULL,
                warranty_text TEXT DEFAULT NULL,
                quantity INTEGER NOT NULL DEFAULT 1,
                unit_purchase_price REAL NOT NULL DEFAULT 0,
                unit_list_price REAL NOT NULL DEFAULT 0,
                unit_min_price REAL NOT NULL DEFAULT 0,
                unit_sold_price REAL NOT NULL DEFAULT 0,
                subtotal REAL NOT NULL DEFAULT 0,
                item_profit REAL NOT NULL DEFAULT 0,
                FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE
            );
            CREATE TABLE IF NOT EXISTS maintenance_tickets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ticket_code TEXT NOT NULL UNIQUE,
                qr_token TEXT NOT NULL UNIQUE,
                customer_name TEXT NOT NULL,
                customer_phone TEXT NOT NULL,
                customer_alt_phone TEXT DEFAULT NULL,
                customer_email TEXT DEFAULT NULL,
                customer_details TEXT DEFAULT NULL,
                device_type TEXT NOT NULL DEFAULT 'mobile',
                device_model TEXT NOT NULL,
                serial_imei TEXT DEFAULT NULL,
                device_specs TEXT DEFAULT NULL,
                device_passcode TEXT DEFAULT NULL,
                physical_condition TEXT DEFAULT NULL,
                problem_description TEXT NOT NULL,
                estimated_cost REAL NOT NULL DEFAULT 0,
                parts_cost REAL NOT NULL DEFAULT 0,
                deposit_paid REAL NOT NULL DEFAULT 0,
                current_stage TEXT NOT NULL DEFAULT 'received',
                unread_customer_notes INTEGER NOT NULL DEFAULT 0,
                received_by INTEGER DEFAULT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
            CREATE TABLE IF NOT EXISTS maintenance_notes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ticket_id INTEGER NOT NULL,
                stage_key TEXT NOT NULL,
                sender_type TEXT NOT NULL DEFAULT 'admin',
                sender_name TEXT NOT NULL,
                note_text TEXT NOT NULL,
                is_stage_change INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                FOREIGN KEY (ticket_id) REFERENCES maintenance_tickets(id) ON DELETE CASCADE
            );
            CREATE TABLE IF NOT EXISTS maintenance_revenues (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ticket_code_ref TEXT NOT NULL,
                device_category TEXT NOT NULL DEFAULT 'mobile',
                amount_paid REAL NOT NULL DEFAULT 0,
                parts_cost REAL NOT NULL DEFAULT 0,
                net_profit REAL NOT NULL DEFAULT 0,
                payment_method TEXT NOT NULL DEFAULT 'cash',
                delivered_by INTEGER DEFAULT NULL,
                delivered_by_name TEXT DEFAULT NULL,
                revenue_date TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
            CREATE TABLE IF NOT EXISTS email_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ticket_id INTEGER DEFAULT NULL,
                recipient_email TEXT NOT NULL,
                subject TEXT NOT NULL,
                stage_key TEXT DEFAULT NULL,
                status TEXT NOT NULL DEFAULT 'logged',
                body_preview TEXT DEFAULT NULL,
                error_message TEXT DEFAULT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
            CREATE TABLE IF NOT EXISTS device_models (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                brand TEXT NOT NULL,
                model_name TEXT NOT NULL,
                model_name_ar TEXT DEFAULT NULL,
                search_key TEXT NOT NULL DEFAULT '',
                image_url TEXT DEFAULT NULL,
                image_slug TEXT DEFAULT NULL,
                image_alt TEXT DEFAULT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                UNIQUE (brand, model_name)
            );
            CREATE TABLE IF NOT EXISTS shelves (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                shelf_code TEXT NOT NULL UNIQUE,
                label TEXT DEFAULT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
            CREATE TABLE IF NOT EXISTS screen_protectors (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                barcode TEXT NOT NULL UNIQUE,
                code_type TEXT NOT NULL DEFAULT 'qr',
                product_id INTEGER DEFAULT NULL,
                name TEXT NOT NULL,
                name_en TEXT DEFAULT NULL,
                quality TEXT DEFAULT 'standard',
                shelf_code TEXT DEFAULT NULL,
                drawer_label TEXT DEFAULT NULL,
                purchase_price REAL NOT NULL DEFAULT 0,
                sell_price REAL NOT NULL DEFAULT 0,
                min_sell_price REAL NOT NULL DEFAULT 0,
                quantity INTEGER NOT NULL DEFAULT 0,
                low_stock_threshold INTEGER NOT NULL DEFAULT 3,
                notes TEXT DEFAULT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_by INTEGER DEFAULT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
            CREATE TABLE IF NOT EXISTS screen_compatibility (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                screen_id INTEGER NOT NULL,
                model_id INTEGER NOT NULL,
                link_type TEXT NOT NULL DEFAULT 'manual',
                UNIQUE (screen_id, model_id)
            );
            CREATE TABLE IF NOT EXISTS screen_movements (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                screen_id INTEGER NOT NULL,
                movement_type TEXT NOT NULL DEFAULT 'adjust',
                qty_before INTEGER NOT NULL DEFAULT 0,
                qty_after INTEGER NOT NULL DEFAULT 0,
                note TEXT DEFAULT NULL,
                user_name TEXT DEFAULT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
        ");

        $sqlFile = self::storeDataFile();
        if (is_file($sqlFile)) {
            $sql = (string)file_get_contents($sqlFile);
            $statements = preg_split('/;\s*/', $sql) ?: [];
            foreach ($statements as $stmt) {
                $stmt = trim($stmt);
                if (stripos($stmt, 'INSERT IGNORE INTO') === 0) {
                    $sqliteStmt = preg_replace('/^INSERT\s+IGNORE\s+INTO/i', 'INSERT OR IGNORE INTO', $stmt);
                    if ($sqliteStmt) {
                        $pdo->exec($sqliteStmt);
                    }
                } elseif (stripos($stmt, 'INSERT INTO') === 0) {
                    $sqliteStmt = preg_replace('/^INSERT\s+INTO/i', 'INSERT OR IGNORE INTO', $stmt);
                    if ($sqliteStmt) {
                        $pdo->exec($sqliteStmt);
                    }
                }
            }
        }
    }
}
