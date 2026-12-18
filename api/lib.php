<?php
declare(strict_types=1);
require_once __DIR__ . '/returns.php';
require_once __DIR__ . '/visits.php';
require_once __DIR__ . '/monitor.php';
require_once __DIR__ . '/pagecache.php';
require_once __DIR__ . '/registry.php';

// Store timestamps in UTC (SQLite datetime('now')); show and group them in Egypt time.
date_default_timezone_set('Africa/Cairo');

class ApiError extends Exception {}

/* ============================================================
   Bootstrap: storage dir, DB, session
   ============================================================ */

/** Data dir lives next to public_html so deploys never touch it. */
function data_dir(): string {
    static $dir = null;
    if ($dir) return $dir;
    $candidates = [
        getenv('HOMEX_DATA') ?: null,
        dirname(__DIR__, 2) . '/homex_data',   // ~/domains/home-x.online/homex_data
        dirname(__DIR__) . '/../homex_data',
        __DIR__ . '/../_data',                  // fallback inside webroot (denied by .htaccess)
    ];
    foreach (array_filter($candidates) as $c) {
        if ((is_dir($c) || @mkdir($c, 0755, true)) && is_writable($c)) {
            @mkdir("$c/uploads", 0755, true);
            if (!file_exists("$c/.htaccess")) @file_put_contents("$c/.htaccess", "Require all denied\n");
            return $dir = realpath($c);
        }
    }
    throw new ApiError('مجلد البيانات مش قابل للكتابة على السيرفر', 500);
}

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = new PDO('sqlite:' . data_dir() . '/homex.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    // busy_timeout: when many visitors write at once (visits, metrics) they wait their turn instead of failing
    $pdo->exec('PRAGMA busy_timeout = 5000; PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL; PRAGMA synchronous = NORMAL;');
    migrate($pdo);
    return $pdo;
}

function migrate(PDO $db): void {
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS admins (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        username TEXT NOT NULL UNIQUE COLLATE NOCASE,
        pass_hash TEXT NOT NULL,
        role TEXT NOT NULL DEFAULT 'staff',
        active INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        last_login TEXT
    );
    CREATE TABLE IF NOT EXISTS categories (
        id TEXT PRIMARY KEY,
        name TEXT NOT NULL,
        sort INTEGER NOT NULL DEFAULT 0
    );
    CREATE TABLE IF NOT EXISTS products (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        category_id TEXT,
        brand TEXT NOT NULL DEFAULT '',
        price REAL NOT NULL DEFAULT 0,
        original_price REAL,
        cost REAL NOT NULL DEFAULT 0,
        stock INTEGER NOT NULL DEFAULT 0,
        image TEXT NOT NULL DEFAULT '',
        gallery TEXT NOT NULL DEFAULT '[]',
        description TEXT NOT NULL DEFAULT '',
        features TEXT NOT NULL DEFAULT '[]',
        specs TEXT NOT NULL DEFAULT '[]',
        warranty TEXT NOT NULL DEFAULT '',
        wattage TEXT NOT NULL DEFAULT '',
        capacity TEXT NOT NULL DEFAULT '',
        is_featured INTEGER NOT NULL DEFAULT 0,
        is_new INTEGER NOT NULL DEFAULT 0,
        active INTEGER NOT NULL DEFAULT 1,
        rating REAL NOT NULL DEFAULT 0,
        reviews_count INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now'))
    );
    CREATE TABLE IF NOT EXISTS orders (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        code TEXT NOT NULL UNIQUE,
        customer_name TEXT NOT NULL,
        phone TEXT NOT NULL,
        alt_phone TEXT NOT NULL DEFAULT '',
        city TEXT NOT NULL DEFAULT '',
        address TEXT NOT NULL DEFAULT '',
        notes TEXT NOT NULL DEFAULT '',
        payment_method TEXT NOT NULL DEFAULT 'cod',
        subtotal REAL NOT NULL,
        shipping_fee REAL NOT NULL DEFAULT 0,
        discount REAL NOT NULL DEFAULT 0,
        total REAL NOT NULL,
        cost_total REAL NOT NULL DEFAULT 0,
        status TEXT NOT NULL DEFAULT 'pending',
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now'))
    );
    CREATE TABLE IF NOT EXISTS order_items (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        order_id INTEGER NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
        product_id INTEGER,
        name TEXT NOT NULL,
        image TEXT NOT NULL DEFAULT '',
        price REAL NOT NULL,
        cost REAL NOT NULL DEFAULT 0,
        qty INTEGER NOT NULL
    );
    CREATE TABLE IF NOT EXISTS expenses (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        date TEXT NOT NULL,
        category TEXT NOT NULL,
        amount REAL NOT NULL,
        note TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    );
    CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS dealers (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        governorate TEXT NOT NULL,
        area TEXT NOT NULL DEFAULT '',
        address TEXT NOT NULL DEFAULT '',
        phone TEXT NOT NULL DEFAULT '',
        whatsapp TEXT NOT NULL DEFAULT '',
        map_url TEXT NOT NULL DEFAULT '',
        logo TEXT NOT NULL DEFAULT '',
        categories TEXT NOT NULL DEFAULT '[]',
        hours TEXT NOT NULL DEFAULT '',
        featured INTEGER NOT NULL DEFAULT 0,
        active INTEGER NOT NULL DEFAULT 1,
        calls INTEGER NOT NULL DEFAULT 0,
        whatsapps INTEGER NOT NULL DEFAULT 0,
        maps INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    );
    CREATE INDEX IF NOT EXISTS idx_dealers_gov ON dealers(governorate);
    CREATE TABLE IF NOT EXISTS login_attempts (ip TEXT NOT NULL, at INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS rate_hits (k TEXT NOT NULL, at INTEGER NOT NULL);
    CREATE INDEX IF NOT EXISTS idx_rate_hits ON rate_hits(k, at);
    CREATE TABLE IF NOT EXISTS order_attempts (ip TEXT NOT NULL, phone TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL);
    CREATE INDEX IF NOT EXISTS idx_orders_created ON orders(created_at);
    CREATE INDEX IF NOT EXISTS idx_expenses_date ON expenses(date);
    CREATE TABLE IF NOT EXISTS coupons (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        code TEXT NOT NULL UNIQUE,
        type TEXT NOT NULL DEFAULT 'percent',
        value REAL NOT NULL DEFAULT 0,
        max_discount REAL NOT NULL DEFAULT 0,
        min_total REAL NOT NULL DEFAULT 0,
        max_uses INTEGER NOT NULL DEFAULT 0,
        per_phone INTEGER NOT NULL DEFAULT 1,
        starts_at TEXT NOT NULL DEFAULT '',
        ends_at TEXT NOT NULL DEFAULT '',
        owner TEXT NOT NULL DEFAULT '',
        commission REAL NOT NULL DEFAULT 0,
        active INTEGER NOT NULL DEFAULT 1,
        note TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    );
    CREATE TABLE IF NOT EXISTS carts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        token TEXT NOT NULL UNIQUE,
        name TEXT NOT NULL DEFAULT '',
        phone TEXT NOT NULL DEFAULT '',
        city TEXT NOT NULL DEFAULT '',
        items TEXT NOT NULL DEFAULT '[]',
        total REAL NOT NULL DEFAULT 0,
        status TEXT NOT NULL DEFAULT 'open',
        order_code TEXT NOT NULL DEFAULT '',
        note TEXT NOT NULL DEFAULT '',
        handled_by TEXT NOT NULL DEFAULT '',
        ip TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now'))
    );
    CREATE INDEX IF NOT EXISTS idx_carts_status ON carts(status, updated_at);
    CREATE INDEX IF NOT EXISTS idx_carts_phone ON carts(phone);
    CREATE TABLE IF NOT EXISTS reviews (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        product_id INTEGER NOT NULL,
        order_id INTEGER NOT NULL DEFAULT 0,
        name TEXT NOT NULL,
        city TEXT NOT NULL DEFAULT '',
        rating INTEGER NOT NULL,
        comment TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'pending',
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    );
    CREATE INDEX IF NOT EXISTS idx_reviews_product ON reviews(product_id, status);
    CREATE TABLE IF NOT EXISTS stock_moves (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        product_id INTEGER NOT NULL,
        product_name TEXT NOT NULL DEFAULT '',
        change INTEGER NOT NULL,
        stock_after INTEGER NOT NULL DEFAULT 0,
        reason TEXT NOT NULL,
        note TEXT NOT NULL DEFAULT '',
        ref TEXT NOT NULL DEFAULT '',
        admin_name TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS idx_moves_product ON stock_moves(product_id, id);
    CREATE TABLE IF NOT EXISTS activity (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        admin_id INTEGER NOT NULL,
        admin_name TEXT NOT NULL,
        action TEXT NOT NULL,
        summary TEXT NOT NULL,
        entity TEXT NOT NULL DEFAULT '',
        entity_id TEXT NOT NULL DEFAULT '',
        ip TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
    );
    CREATE INDEX IF NOT EXISTS idx_activity_admin ON activity(admin_id, id);
    CREATE INDEX IF NOT EXISTS idx_activity_entity ON activity(entity, entity_id);
    CREATE TABLE IF NOT EXISTS pages (
        slug TEXT PRIMARY KEY,
        title TEXT NOT NULL,
        content TEXT NOT NULL DEFAULT '',
        in_footer INTEGER NOT NULL DEFAULT 1,
        builtin INTEGER NOT NULL DEFAULT 0,
        sort INTEGER NOT NULL DEFAULT 0
    );
    CREATE TABLE IF NOT EXISTS banners (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        image TEXT NOT NULL,
        image_mobile TEXT NOT NULL DEFAULT '',
        title TEXT NOT NULL DEFAULT '',
        link TEXT NOT NULL DEFAULT '',
        sort INTEGER NOT NULL DEFAULT 0,
        active INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    );
    SQL);

    $cols = array_column($db->query('PRAGMA table_info(orders)')->fetchAll(), 'name');
    if (!in_array('payment_status', $cols, true)) $db->exec("ALTER TABLE orders ADD COLUMN payment_status TEXT NOT NULL DEFAULT 'unpaid'");
    if (!in_array('payment_ref', $cols, true)) $db->exec("ALTER TABLE orders ADD COLUMN payment_ref TEXT NOT NULL DEFAULT ''");
    if (!in_array('email', $cols, true)) $db->exec("ALTER TABLE orders ADD COLUMN email TEXT NOT NULL DEFAULT ''");
    if (!in_array('token', $cols, true)) $db->exec("ALTER TABLE orders ADD COLUMN token TEXT NOT NULL DEFAULT ''");
    if (!in_array('client_meta', $cols, true)) $db->exec("ALTER TABLE orders ADD COLUMN client_meta TEXT NOT NULL DEFAULT ''");
    if (!in_array('coupon_code', $cols, true)) $db->exec("ALTER TABLE orders ADD COLUMN coupon_code TEXT NOT NULL DEFAULT ''");
    if (!in_array('courier', $cols, true)) $db->exec("ALTER TABLE orders ADD COLUMN courier TEXT NOT NULL DEFAULT ''");
    if (!in_array('tracking', $cols, true)) $db->exec("ALTER TABLE orders ADD COLUMN tracking TEXT NOT NULL DEFAULT ''");
    if (!in_array('source', $cols, true)) $db->exec("ALTER TABLE orders ADD COLUMN source TEXT NOT NULL DEFAULT 'web'");
    if (!in_array('channel', $cols, true)) $db->exec("ALTER TABLE orders ADD COLUMN channel TEXT NOT NULL DEFAULT ''");
    if (!in_array('discount', $cols, true)) $db->exec("ALTER TABLE orders ADD COLUMN discount REAL NOT NULL DEFAULT 0");
    if (!in_array('created_by', $cols, true)) $db->exec("ALTER TABLE orders ADD COLUMN created_by TEXT NOT NULL DEFAULT ''");
    $pcols = array_column($db->query('PRAGMA table_info(products)')->fetchAll(), 'name');
    if (!in_array('sku', $pcols, true)) $db->exec("ALTER TABLE products ADD COLUMN sku TEXT NOT NULL DEFAULT ''");
    if (!in_array('slug', $pcols, true)) $db->exec("ALTER TABLE products ADD COLUMN slug TEXT NOT NULL DEFAULT ''");
    foreach ($db->query("SELECT id FROM products WHERE slug = '' OR slug IS NULL")->fetchAll(PDO::FETCH_COLUMN) as $pid) {
        $db->prepare('UPDATE products SET slug = ? WHERE id = ?')->execute([random_product_code(), (int)$pid]);
    }
    if (!in_array('created_by', $pcols, true)) $db->exec("ALTER TABLE products ADD COLUMN created_by TEXT NOT NULL DEFAULT ''");
    if (!in_array('updated_by', $pcols, true)) $db->exec("ALTER TABLE products ADD COLUMN updated_by TEXT NOT NULL DEFAULT ''");
    $ecols = array_column($db->query('PRAGMA table_info(expenses)')->fetchAll(), 'name');
    if (!in_array('created_by', $ecols, true)) $db->exec("ALTER TABLE expenses ADD COLUMN created_by TEXT NOT NULL DEFAULT ''");
    $ccols = array_column($db->query('PRAGMA table_info(categories)')->fetchAll(), 'name');
    if (!in_array('image', $ccols, true)) $db->exec("ALTER TABLE categories ADD COLUMN image TEXT NOT NULL DEFAULT ''");
    if (!in_array('model_no', $pcols, true)) $db->exec("ALTER TABLE products ADD COLUMN model_no TEXT NOT NULL DEFAULT ''");
    // choices the customer picks on the product page (color, size, capacity…) — see product_options_clean()
    if (!in_array('options', $pcols, true)) $db->exec("ALTER TABLE products ADD COLUMN options TEXT NOT NULL DEFAULT '[]'");
    // Barcode station (/codes/): its own login, traders with a letter prefix, and every code it printed
    $db->exec(<<<SQL2
    CREATE TABLE IF NOT EXISTS station_auth (
        id INTEGER PRIMARY KEY CHECK (id = 1),
        username TEXT NOT NULL,
        pass_hash TEXT NOT NULL,
        ver TEXT NOT NULL,
        updated_at TEXT NOT NULL DEFAULT '',
        updated_by TEXT NOT NULL DEFAULT ''
    );
    CREATE TABLE IF NOT EXISTS code_traders (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        prefix TEXT NOT NULL UNIQUE COLLATE NOCASE,
        phone TEXT NOT NULL DEFAULT '',
        note TEXT NOT NULL DEFAULT '',
        active INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL DEFAULT ''
    );
    CREATE TABLE IF NOT EXISTS item_codes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        code TEXT NOT NULL UNIQUE COLLATE NOCASE,
        base TEXT NOT NULL COLLATE NOCASE,
        product_id INTEGER NOT NULL,
        trader_id INTEGER,
        version TEXT NOT NULL DEFAULT '',
        model TEXT NOT NULL DEFAULT '',
        serial INTEGER NOT NULL DEFAULT 0,
        price REAL,
        printed INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT '',
        created_by TEXT NOT NULL DEFAULT ''
    );
    CREATE INDEX IF NOT EXISTS idx_item_codes_base ON item_codes(base);
    CREATE INDEX IF NOT EXISTS idx_item_codes_product ON item_codes(product_id);
    SQL2);

    // Footer pages: seed the 5 standard ones once, carrying over any text already saved in settings
    if (!(int)$db->query('SELECT COUNT(*) FROM pages')->fetchColumn()) {
        $old = $db->query("SELECT key, value FROM settings WHERE key LIKE 'page_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
        $st = $db->prepare('INSERT INTO pages (slug, title, content, in_footer, builtin, sort) VALUES (?, ?, ?, 1, 1, ?)');
        foreach (BUILTIN_PAGES as $i => [$slug, $title]) $st->execute([$slug, $title, trim((string)($old["page_$slug"] ?? '')), $i]);
    }

    if (!(int)$db->query('SELECT COUNT(*) FROM categories')->fetchColumn()) {
        $seed = [
            ['kettles', 'كاتيل وغلايات'], ['irons', 'مكاوي'], ['choppers', 'كبة ومفارم'],
            ['blenders', 'خلاطات ومحضرات'], ['cooking', 'قلايات وطهي'], ['others', 'أجهزة تانية'],
        ];
        $st = $db->prepare('INSERT INTO categories (id, name, sort) VALUES (?, ?, ?)');
        foreach ($seed as $i => [$id, $name]) $st->execute([$id, $name, $i]);
    }
    returns_migrate($db);
    registry_migrate($db);
    visits_migrate($db);
    monitor_migrate($db);
    // one-time import of the 2026 price list (does nothing once done)
}

function session_boot(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('homex_admin');
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 24 * 14,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/* ============================================================
   HTTP helpers
   ============================================================ */

function ok($data): void {
    if (!empty($GLOBALS['activity_ctx'])) {
        $ctx = $GLOBALS['activity_ctx'];
        $GLOBALS['activity_ctx'] = null;
        try { activity_after($ctx, $data); } catch (Throwable $e) { error_log('[homex] activity: ' . $e->getMessage()); }
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $msg, int $code = 400): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

/** JSON body. State-changing requests must carry our header (blocks cross-site form posts). */
function body(): array {
    if (($_SERVER['HTTP_X_HOMEX'] ?? '') !== '1') throw new ApiError('طلب غير صالح', 403);
    static $cached = null;
    if ($cached !== null) return $cached;
    $raw = file_get_contents('php://input', false, null, 0, 600_001) ?: '';
    if (strlen($raw) > 600_000) throw new ApiError('الطلب كبير أوي', 413);
    $data = json_decode($raw, true, 32);
    return $cached = (is_array($data) ? $data : []);
}

/** At most $max of this action per visitor address per $window seconds (429 with a clear message otherwise). */
function rate_limit(string $action, int $max, int $window): void {
    $db = db();
    $ip = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
    $k = $action . '|' . substr(hash('sha256', $ip . '|' . visit_salt()), 0, 20);
    $now = time();
    if (random_int(1, 50) === 1) $db->prepare('DELETE FROM rate_hits WHERE at < ?')->execute([$now - 86400]);
    $st = $db->prepare('SELECT COUNT(*) FROM rate_hits WHERE k = ? AND at > ?');
    $st->execute([$k, $now - $window]);
    $n = (int)$st->fetchColumn();
    $st->closeCursor();
    if ($n >= $max) {
        app_log('warning', 'server', 'كتير أوي من نفس الجهاز: ' . $action, ['limit' => "$max / {$window}s"]);
        throw new ApiError('محاولات كتير ورا بعض، استنى شوية وجرّب تاني', 429);
    }
    $db->prepare('INSERT INTO rate_hits (k, at) VALUES (?, ?)')->execute([$k, $now]);
}

function str($v, int $max = 2000): string { return mb_substr(trim((string)($v ?? '')), 0, $max); }
function num($v): float { return is_numeric($v) ? round((float)$v, 2) : 0.0; }

function get_setting(string $k, $default = '') {
    $st = db()->prepare('SELECT value FROM settings WHERE key = ?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? $default : $v;
}

/* ============================================================
   Auth
   ============================================================ */

function current_admin(): ?array {
    session_boot();
    if (empty($_SESSION['aid'])) return null;
    $st = db()->prepare('SELECT id, name, username, role, active FROM admins WHERE id = ?');
    $st->execute([$_SESSION['aid']]);
    $a = $st->fetch();
    if (!$a || !$a['active']) { $_SESSION = []; return null; }
    return $a;
}

function need(string $role = ''): array {
    $a = current_admin();
    if (!$a) throw new ApiError('لازم تسجل دخول الأول', 401);
    if ($role === 'owner' && $a['role'] !== 'owner') throw new ApiError('الصلاحية دي للمالك بس', 403);
    return $a;
}

function me(): array {
    $hasAdmins = (int)db()->query('SELECT COUNT(*) FROM admins')->fetchColumn() > 0;
    return ['admin' => current_admin(), 'needsSetup' => !$hasAdmins];
}

function validate_password(string $p): void {
    if (mb_strlen($p) < 8) throw new ApiError('الباسورد لازم يكون 8 حروف أو أرقام على الأقل');
}

function setup_first_admin(array $b): array {
    if ((int)db()->query('SELECT COUNT(*) FROM admins')->fetchColumn() > 0) throw new ApiError('الحساب الرئيسي معمول بالفعل', 403);
    $name = str($b['name'] ?? '', 80);
    $user = str($b['username'] ?? '', 40);
    $pass = (string)($b['password'] ?? '');
    if ($name === '' || $user === '') throw new ApiError('اكتب الاسم واسم المستخدم');
    validate_password($pass);
    db()->prepare('INSERT INTO admins (name, username, pass_hash, role) VALUES (?, ?, ?, "owner")')
        ->execute([$name, $user, password_hash($pass, PASSWORD_DEFAULT)]);
    return login(['username' => $user, 'password' => $pass]);
}

function login(array $b): array {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0';
    $db = db();
    $db->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([time() - 900]);
    $st = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?');
    $st->execute([$ip]);
    if ((int)$st->fetchColumn() >= 8) throw new ApiError('محاولات كتير غلط. استنى 15 دقيقة وجرّب تاني', 429);

    $st = $db->prepare('SELECT * FROM admins WHERE username = ?');
    $st->execute([str($b['username'] ?? '', 40)]);
    $a = $st->fetch();
    if (!$a || !$a['active'] || !password_verify((string)($b['password'] ?? ''), $a['pass_hash'])) {
        $db->prepare('INSERT INTO login_attempts (ip, at) VALUES (?, ?)')->execute([$ip, time()]);
        usleep(400000);
        throw new ApiError('اسم المستخدم أو الباسورد غلط', 401);
    }
    if (password_needs_rehash($a['pass_hash'], PASSWORD_DEFAULT)) {
        $db->prepare('UPDATE admins SET pass_hash = ? WHERE id = ?')->execute([password_hash((string)$b['password'], PASSWORD_DEFAULT), $a['id']]);
    }
    session_boot();
    session_regenerate_id(true);
    $_SESSION['aid'] = (int)$a['id'];
    $db->prepare("UPDATE admins SET last_login = datetime('now') WHERE id = ?")->execute([$a['id']]);
    return me();
}

function logout(): void {
    session_boot();
    $_SESSION = [];
    session_destroy();
}

function change_own_password(array $b): array {
    $a = need();
    $st = db()->prepare('SELECT pass_hash FROM admins WHERE id = ?');
    $st->execute([$a['id']]);
    if (!password_verify((string)($b['current'] ?? ''), (string)$st->fetchColumn())) throw new ApiError('الباسورد الحالي غلط');
    validate_password((string)($b['next'] ?? ''));
    db()->prepare('UPDATE admins SET pass_hash = ? WHERE id = ?')->execute([password_hash((string)$b['next'], PASSWORD_DEFAULT), $a['id']]);
    return ['changed' => true];
}

function list_admins(): array {
    $rows = db()->query('SELECT id, name, username, role, active, created_at, last_login FROM admins ORDER BY id')->fetchAll();
    foreach ($rows as &$x) { $x['created_at'] = utc_to_cairo((string)$x['created_at']); $x['last_login'] = $x['last_login'] ? utc_to_cairo((string)$x['last_login']) : null; }
    return $rows;
}

function save_admin(array $b): array {
    $me = need('owner');
    $id = (int)($b['id'] ?? 0);
    $name = str($b['name'] ?? '', 80);
    $user = str($b['username'] ?? '', 40);
    $role = ($b['role'] ?? 'staff') === 'owner' ? 'owner' : 'staff';
    $active = !empty($b['active']) ? 1 : 0;
    $pass = (string)($b['password'] ?? '');
    if ($name === '' || $user === '') throw new ApiError('اكتب الاسم واسم المستخدم');
    if ($id === $me['id'] && (!$active || $role !== 'owner')) throw new ApiError('مينفعش توقف حسابك أو تشيل صلاحية المالك منه');
    try {
        if ($id) {
            db()->prepare('UPDATE admins SET name = ?, username = ?, role = ?, active = ? WHERE id = ?')->execute([$name, $user, $role, $active, $id]);
            if ($pass !== '') {
                validate_password($pass);
                db()->prepare('UPDATE admins SET pass_hash = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $id]);
            }
        } else {
            validate_password($pass);
            db()->prepare('INSERT INTO admins (name, username, pass_hash, role, active) VALUES (?, ?, ?, ?, ?)')
                ->execute([$name, $user, password_hash($pass, PASSWORD_DEFAULT), $role, $active]);
        }
    } catch (PDOException $e) {
        if (str_contains($e->getMessage(), 'UNIQUE')) throw new ApiError('اسم المستخدم ده مستخدم قبل كده');
        throw $e;
    }
    return list_admins();
}

function delete_admin(int $id): array {
    $me = need('owner');
    if ($id === $me['id']) throw new ApiError('مينفعش تمسح حسابك');
    db()->prepare('DELETE FROM admins WHERE id = ?')->execute([$id]);
    return list_admins();
}

/* ============================================================
   Settings
   ============================================================ */

const PUBLIC_SETTINGS = [
    'store_name' => 'HOMEX',
    'logo' => '',
    'top_bar_text' => 'شحن لكل محافظات مصر',
    'phone' => '', 'whatsapp' => '', 'email' => '', 'address' => '',
    'facebook' => '', 'instagram' => '', 'tiktok' => '',
    'shipping_fee' => '60', 'free_shipping_over' => '0',
    'pay_cod' => '1', 'pay_vodafone' => '', 'pay_instapay' => '',
    'hero_title' => '', 'hero_subtitle' => '', 'footer_pages_title' => 'خدمة العملاء', 'reviews_auto' => '0',
    'brand_banner_desktop' => '1', 'brand_banner_mobile' => '1', 'brand_title' => '', 'brand_subtitle' => '',
    // Policy pages (empty = the default text below)
    'page_about' => '', 'page_shipping' => '', 'page_returns' => '', 'page_privacy' => '', 'page_terms' => '',
    // Tracking
    'meta_pixel_id' => '', 'tiktok_pixel_id' => '', 'ga4_id' => '',
    'google_verification' => '', // Google Search Console HTML-tag code
];

/** Starting text for the policy pages. The brand edits them from the dashboard. */
const BUILTIN_PAGES = [
    ['about', 'من نحن'], ['shipping', 'سياسة الشحن والتوصيل'], ['returns', 'سياسة الاسترجاع والاستبدال'],
    ['privacy', 'سياسة الخصوصية'], ['terms', 'الشروط والأحكام'],
];

const DEFAULT_PAGES = [
    'page_about' => "{store} براند مصري للأجهزة المنزلية: كاتيل، مكاوي، كبة ومفارم، خلاطات، وأجهزة المطبخ.\n\nكل أجهزتنا عليها ضمان، ولينا مراكز صيانة معتمدة في محافظات مصر، وبنشحن لكل المحافظات.\n\nكمان تقدر تشتري منتجاتنا من التجار المعتمدين القريبين منك.",
    'page_shipping' => "بنشحن لكل محافظات مصر مع شركات شحن معتمدة.\n\nمدة التوصيل: من 2 لـ 5 أيام عمل حسب المحافظة، من وقت تأكيد الطلب.\n\nمصاريف الشحن بتظهر لك في صفحة الطلب قبل ما تأكد، ومفيش أي مصاريف تانية بعد كده.\n\nبعد ما تطلب، فريقنا هيكلمك يأكد الطلب والعنوان قبل الشحن.",
    'page_returns' => "تقدر ترجّع أو تستبدل المنتج خلال 14 يوم من استلامه، بشرط يكون بحالته الأصلية وفي كرتونته ومعاه كل ملحقاته.\n\nلو في المنتج عيب صناعة، بنستبدله أو نصلحه في مراكز الصيانة المعتمدة حسب شروط الضمان المكتوبة على المنتج.\n\nلطلب استرجاع أو استبدال كلمنا على رقم خدمة العملاء أو الواتساب ومعاك رقم الطلب.\n\nالفلوس بترجع بنفس طريقة الدفع خلال 14 يوم عمل من استلام المنتج المرتجع. لو دفعت بالكارت، الفلوس بترجع على نفس الكارت.",
    'page_privacy' => "بنجمع البيانات اللي محتاجينها لتوصيل طلبك بس: الاسم، رقم الموبايل، المحافظة، والعنوان.\n\nبنستخدم البيانات دي لتأكيد الطلب وشحنه والتواصل معاك بخصوصه، ومش بنبيعها أو نشاركها مع أي حد غير شركة الشحن اللي هتوصّل طلبك.\n\nلو دفعت بالكارت، بيانات الكارت بتتكتب مباشرة في صفحة شركة الدفع المعتمدة، وإحنا مش بنشوفها ولا بنخزّنها.\n\nممكن نستخدم أدوات قياس زي بيكسل فيسبوك وجوجل أناليتكس عشان نحسّن الإعلانات وتجربة الموقع.",
    'page_terms' => "الأسعار على الموقع بالجنيه المصري.\n\nالطلب بيتأكد بعد ما فريقنا يكلمك ويراجع البيانات. لو منتج خلص من المخزن بعد طلبك، هنبلغك ونلغي الطلب أو نقترح بديل، ولو كنت دافع بالكارت الفلوس بترجعلك كاملة.\n\nالضمان بيغطي عيوب الصناعة حسب مدة الضمان المكتوبة على كل منتج، ومش بيغطي سوء الاستخدام أو الكسر.\n\nبطلبك من الموقع انت موافق على سياسة الشحن وسياسة الاسترجاع وسياسة الخصوصية.",
];

/** Card-payment keys for each gateway. Never sent to the storefront; secrets are masked in the dashboard. */
const PAYMENT_SETTINGS = [
    'pay_card_provider' => '',   // '' (off) | paymob | kashier | fawry
    'pay_card_test' => '1',      // Kashier / Fawry test (sandbox) mode
    'paymob_public_key' => '', 'paymob_secret_key' => '', 'paymob_integration_id' => '', 'paymob_hmac' => '',
    'kashier_mid' => '', 'kashier_api_key' => '',
    'notify_email' => '',        // where new-order alerts go (dashboard only)
    'wa_notify_phone' => '', 'wa_notify_apikey' => '',   // WhatsApp alert for new orders (CallMeBot)
    // Customer messages after ordering
    'customer_email_on' => '1',
    'smtp_host' => '', 'smtp_port' => '465', 'smtp_user' => '', 'smtp_pass' => '',
    'meta_capi_token' => '', 'meta_test_code' => '',
    'bosta_api_key' => '', 'bosta_allow_open' => '1', 'bosta_staging' => '0',
    'wa_cloud_on' => '0', 'wa_cloud_phone_id' => '', 'wa_cloud_token' => '', 'wa_cloud_template' => 'order_confirmation', 'wa_cloud_lang' => 'ar',
    'fawry_merchant_code' => '', 'fawry_secure_key' => '',
];
const SECRET_SETTINGS = ['paymob_secret_key', 'paymob_hmac', 'kashier_api_key', 'fawry_secure_key', 'wa_notify_apikey', 'smtp_pass', 'wa_cloud_token', 'meta_capi_token', 'bosta_api_key'];

function payment_settings(): array {
    $out = PAYMENT_SETTINGS;
    $st = db()->query("SELECT key, value FROM settings WHERE key IN ('" . implode("','", array_keys(PAYMENT_SETTINGS)) . "')");
    foreach ($st as $row) $out[$row['key']] = $row['value'];
    return $out;
}

/** Which gateways have every key filled in. */
function gateway_ready(string $g, ?array $p = null): bool {
    $p ??= payment_settings();
    return match ($g) {
        'paymob' => $p['paymob_public_key'] !== '' && $p['paymob_secret_key'] !== '' && ctype_digit($p['paymob_integration_id']) && $p['paymob_hmac'] !== '',
        'kashier' => $p['kashier_mid'] !== '' && $p['kashier_api_key'] !== '',
        'fawry' => $p['fawry_merchant_code'] !== '' && $p['fawry_secure_key'] !== '',
        default => false,
    };
}

/** Card payment shows at checkout only when a gateway is chosen AND its keys are filled in. */
function card_ready(): bool {
    $p = payment_settings();
    return gateway_ready($p['pay_card_provider'], $p);
}

function public_settings(): array {
    $out = PUBLIC_SETTINGS;
    foreach (db()->query('SELECT key, value FROM settings') as $row) {
        if (array_key_exists($row['key'], $out)) $out[$row['key']] = $row['value'];
    }
    // The old default mentioned cash on delivery; the brand doesn't advertise it outside checkout
    if ($out['top_bar_text'] === 'توصيل لكل المحافظات والدفع عند الاستلام') $out['top_bar_text'] = PUBLIC_SETTINGS['top_bar_text'];
    $out['pay_card'] = card_ready() ? '1' : '0';
    foreach (DEFAULT_PAGES as $k => $text) {
        if (trim($out[$k]) === '') $out[$k] = str_replace('{store}', $out['store_name'] ?: 'HOMEX', $text);
    }
    $out['pages'] = site_pages(false, $out['store_name']);
    return $out;
}

/* ---------- Site pages (footer «خدمة العملاء») ---------- */

function site_pages(bool $admin = false, string $store = 'HOMEX'): array {
    $rows = db()->query('SELECT * FROM pages ORDER BY sort, title')->fetchAll();
    $out = [];
    foreach ($rows as $p) {
        $content = $p['content'];
        if (!$admin && trim($content) === '' && isset(DEFAULT_PAGES['page_' . $p['slug']])) {
            $content = str_replace('{store}', $store ?: 'HOMEX', DEFAULT_PAGES['page_' . $p['slug']]);
        }
        $item = ['slug' => $p['slug'], 'title' => $p['title'], 'content' => $content, 'inFooter' => (bool)$p['in_footer'], 'builtin' => (bool)$p['builtin']];
        if ($admin) $item['defaultContent'] = isset(DEFAULT_PAGES['page_' . $p['slug']]) ? str_replace('{store}', $store ?: 'HOMEX', DEFAULT_PAGES['page_' . $p['slug']]) : '';
        $out[] = $item;
    }
    return $out;
}

function save_page(array $b): array {
    $title = str($b['title'] ?? '', 80);
    if ($title === '') throw new ApiError('اكتب عنوان الصفحة');
    $content = str($b['content'] ?? '', 30000);
    $slug = strtolower(str($b['slug'] ?? '', 40));
    $exists = false;
    if ($slug !== '') {
        $st = db()->prepare('SELECT 1 FROM pages WHERE slug = ?');
        $st->execute([$slug]);
        $exists = (bool)$st->fetchColumn();
    }
    $inFooter = !array_key_exists('inFooter', $b) || !empty($b['inFooter']) ? 1 : 0;
    if ($exists) {
        db()->prepare('UPDATE pages SET title = ?, content = ?, in_footer = ? WHERE slug = ?')->execute([$title, $content, $inFooter, $slug]);
    } else {
        if ($slug === '' ) $slug = 'page-' . substr(bin2hex(random_bytes(3)), 0, 5);
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $slug)) throw new ApiError('رابط الصفحة لازم يكون حروف إنجليزي صغيرة وأرقام وشَرطة بس');
        $sort = (int)db()->query('SELECT COALESCE(MAX(sort), -1) + 1 FROM pages')->fetchColumn();
        db()->prepare('INSERT INTO pages (slug, title, content, in_footer, builtin, sort) VALUES (?, ?, ?, ?, 0, ?)')->execute([$slug, $title, $content, $inFooter, $sort]);
    }
    return site_pages(true, public_settings()['store_name']);
}

function delete_page(string $slug): array {
    $st = db()->prepare('SELECT builtin FROM pages WHERE slug = ?');
    $st->execute([$slug]);
    $b = $st->fetchColumn();
    if ($b === false) throw new ApiError('الصفحة مش موجودة', 404);
    if ((int)$b) throw new ApiError('الصفحة دي أساسية (شركات الدفع بتطلبها)، تقدر تخفيها من الفوتر بس متتمسحش');
    db()->prepare('DELETE FROM pages WHERE slug = ?')->execute([$slug]);
    return site_pages(true, public_settings()['store_name']);
}

function reorder_pages(array $b): array {
    $st = db()->prepare('UPDATE pages SET sort = ? WHERE slug = ?');
    foreach (array_values(is_array($b['slugs'] ?? null) ? $b['slugs'] : []) as $i => $slug) $st->execute([$i, str((string)$slug, 40)]);
    return site_pages(true, public_settings()['store_name']);
}

function all_settings(): array {
    $out = public_settings();
    foreach (payment_settings() as $k => $v) {
        $out[$k] = in_array($k, SECRET_SETTINGS, true) && $v !== '' ? '••••••' . mb_substr($v, -4) : $v;
    }
    $base = site_base();
    foreach (['paymob', 'kashier', 'fawry'] as $g) $out["{$g}_ready"] = gateway_ready($g) ? '1' : '0';
    $out['paymob_callback_url'] = "$base/api/?r=paymob-callback";
    $out['kashier_webhook_url'] = "$base/api/?r=kashier-webhook";
    $out['fawry_callback_url'] = "$base/api/?r=fawry-callback";
    return $out;
}

function save_settings(array $b): array {
    $st = db()->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
    foreach (PUBLIC_SETTINGS as $k => $_) {
        if (!array_key_exists($k, $b)) continue;
        $v = str($b[$k], str_starts_with($k, 'page_') ? 20000 : 500);
        if (in_array($k, ['meta_pixel_id', 'tiktok_pixel_id', 'ga4_id'], true) && $v !== '' && !preg_match('/^[A-Za-z0-9\-]{4,40}$/', $v)) throw new ApiError('رقم البيكسل/التتبع فيه حروف مش مسموحة');
        if ($k === 'google_verification' && $v !== '') {
            // accept the whole <meta …> tag Google gives, keep only the code
            if (preg_match('/content=["\']([^"\']+)/', $v, $m)) $v = $m[1];
            if (!preg_match('/^[A-Za-z0-9_\-]{10,100}$/', $v)) throw new ApiError('كود جوجل مش مظبوط — انسخ الـ meta tag اللي جوجل بيديهولك زي ما هو');
        }
        $st->execute([$k, $v]);
    }
    foreach (PAYMENT_SETTINGS as $k => $_) {
        if (!array_key_exists($k, $b)) continue;
        $v = trim((string)$b[$k]);
        // A masked secret coming back unchanged means "keep the saved one"
        if (in_array($k, SECRET_SETTINGS, true) && str_starts_with($v, '••••')) continue;
        if ($k === 'notify_email' && $v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) throw new ApiError('إيميل الإشعارات مش صحيح');
        if ($k === 'wa_notify_phone' && $v !== '') {
            $v = wa_intl($v);
            if (!preg_match('/^\d{10,15}$/', $v)) throw new ApiError('رقم واتساب الإشعارات مش صحيح');
        }
        if ($k === 'paymob_integration_id' && $v !== '' && !ctype_digit($v)) throw new ApiError('رقم الـ Integration ID في Paymob لازم يكون أرقام بس');
        if ($k === 'pay_card_provider' && !in_array($v, ['', 'paymob', 'kashier', 'fawry'], true)) $v = '';
        $st->execute([$k, mb_substr($v, 0, 1000)]);
    }
    return all_settings();
}

/* ============================================================
   Images (stored outside webroot, streamed by PHP)
   ============================================================ */

function upload_image(string $field): array {
    if (($_SERVER['HTTP_X_HOMEX'] ?? '') !== '1') throw new ApiError('طلب غير صالح', 403);
    if (empty($_FILES[$field]) || $_FILES[$field]['error'] !== UPLOAD_ERR_OK) throw new ApiError('الصورة متاخدتش، جرّب تاني');
    $f = $_FILES[$field];
    if ($f['size'] > 8 * 1024 * 1024) throw new ApiError('الصورة أكبر من 8 ميجا');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$mime] ?? null;
    if (!$ext) throw new ApiError('نوع الصورة مش مدعوم. استخدم JPG أو PNG أو WEBP');
    $name = date('Ymd') . '-' . bin2hex(random_bytes(6));

    // Downscale big photos to 1400px wide when GD is available
    $saved = false;
    if (function_exists('imagecreatefromstring') && $ext !== 'gif') {
        $src = @imagecreatefromstring(file_get_contents($f['tmp_name']));
        if ($src) {
            $w = imagesx($src); $h = imagesy($src);
            $max = ($_POST['kind'] ?? '') === 'banner' ? 2400 : 1400;
            if ($w > $max) {
                $nh = (int)round($h * $max / $w);
                $dst = imagecreatetruecolor($max, $nh);
                imagealphablending($dst, false); imagesavealpha($dst, true);
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $max, $nh, $w, $h);
                $src = $dst;
            }
            $path = data_dir() . "/uploads/$name.$ext";
            $saved = match ($ext) {
                'png' => imagepng($src, $path, 7),
                'webp' => imagewebp($src, $path, 82),
                default => imagejpeg($src, $path, 84),
            };
        }
    }
    if (!$saved && !move_uploaded_file($f['tmp_name'], data_dir() . "/uploads/$name.$ext")) throw new ApiError('مقدرتش أحفظ الصورة');
    return ['url' => "/api/?r=img&f=$name.$ext"];
}

function image_thumb(string $path, string $f): string {
    $dir = data_dir() . '/uploads/s';
    $thumb = "$dir/$f";
    if (is_file($thumb)) return $thumb;
    if (!function_exists('imagecreatefromstring') || str_ends_with($f, '.gif')) return $path;
    $src = @imagecreatefromstring((string)file_get_contents($path));
    if (!$src) return $path;
    $w = imagesx($src); $h = imagesy($src); $max = 560;
    if ($w <= $max && $h <= $max) return $path;
    $r = min($max / $w, $max / $h);
    $nw = max(1, (int)round($w * $r)); $nh = max(1, (int)round($h * $r));
    $dst = imagecreatetruecolor($nw, $nh);
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $ok = match (pathinfo($f, PATHINFO_EXTENSION)) {
        'png' => imagepng($dst, $thumb, 7),
        'webp' => imagewebp($dst, $thumb, 80),
        default => imagejpeg($dst, $thumb, 80),
    };
    return $ok ? $thumb : $path;
}

function serve_image(string $f): void {
    if (!preg_match('/^[0-9]{8}-[a-f0-9]{12}\.(jpg|png|webp|gif)$/', $f)) { http_response_code(404); exit; }
    $path = data_dir() . "/uploads/$f";
    if (!is_file($path)) { http_response_code(404); exit; }
    // ?s=1 → small copy (max 560px) for cards and lists, made once and cached on disk
    if (!empty($_GET['s'])) $path = image_thumb($path, $f);
    $types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
    header('Content-Type: ' . $types[pathinfo($f, PATHINFO_EXTENSION)]);
    header('Cache-Control: public, max-age=31536000, immutable');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

/* ============================================================
   Catalog
   ============================================================ */

function categories(bool $withCounts = false): array {
    $sql = $withCounts
        ? 'SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id) AS count FROM categories c ORDER BY sort, name'
        : 'SELECT * FROM categories ORDER BY sort, name';
    return db()->query($sql)->fetchAll();
}

function product_out(array $p, bool $admin = false): array {
    $out = [
        'id' => (string)$p['id'],
        'name' => $p['name'],
        'category' => $p['category_id'],
        'brand' => $p['brand'],
        'price' => (float)$p['price'],
        'originalPrice' => $p['original_price'] !== null ? (float)$p['original_price'] : null,
        'stock' => (int)$p['stock'],
        'image' => $p['image'],
        'gallery' => json_decode($p['gallery'], true) ?: [],
        'description' => $p['description'],
        'features' => json_decode($p['features'], true) ?: [],
        'specs' => json_decode($p['specs'], true) ?: [],
        'warranty' => $p['warranty'],
        'wattage' => $p['wattage'],
        'capacity' => $p['capacity'],
        'isFeatured' => (bool)$p['is_featured'],
        'isNewArrival' => (bool)$p['is_new'],
        'rating' => (float)$p['rating'],
        'reviewsCount' => (int)$p['reviews_count'],
        'createdAt' => $p['created_at'],
        'slug' => $p['slug'] ?? '',
        'options' => json_decode((string)($p['options'] ?? '[]'), true) ?: [],
        'code' => $p['sku'] ?? '',
    ];
    if ($admin) { $out['cost'] = (float)$p['cost']; $out['active'] = (bool)$p['active']; $out['sku'] = $p['sku'] ?? ''; $out['modelNo'] = $p['model_no'] ?? ''; }
    // Who added / last edited — visible to the owner only
    if ($admin && (current_admin()['role'] ?? '') === 'owner') {
        $out['createdBy'] = $p['created_by'] ?? '';
        $out['updatedBy'] = $p['updated_by'] ?? '';
        $out['updatedAt'] = $p['updated_at'] ?? '';
    }
    return $out;
}

function catalog(): array {
    $rows = db()->query('SELECT * FROM products WHERE active = 1 ORDER BY is_featured DESC, id DESC')->fetchAll();
    return ['categories' => categories(), 'products' => array_map('product_out', $rows), 'banners' => banners(false)];
}

/* ---------- Home slider banners ---------- */

function banner_out(array $b): array {
    return [
        'id' => (int)$b['id'], 'image' => $b['image'], 'imageMobile' => $b['image_mobile'],
        'title' => $b['title'], 'link' => $b['link'], 'sort' => (int)$b['sort'], 'active' => (bool)$b['active'],
    ];
}

function banners(bool $all): array {
    $sql = 'SELECT * FROM banners ' . ($all ? '' : 'WHERE active = 1 ') . 'ORDER BY sort, id';
    return array_map('banner_out', db()->query($sql)->fetchAll());
}

function banner_image(string $v): string {
    $v = str($v, 300);
    if ($v !== '' && !preg_match('~^(/api/\?r=img&f=[\w.-]+|https://[^\s"\'<>]+)$~', $v)) throw new ApiError('رابط الصورة مش صحيح');
    return $v;
}

function save_banner(array $b): array {
    $image = banner_image((string)($b['image'] ?? ''));
    if ($image === '') throw new ApiError('ارفع صورة البانر للكمبيوتر');
    $mobile = banner_image((string)($b['imageMobile'] ?? ''));
    $link = str($b['link'] ?? '', 300);
    // allowed: product:<id> · category:<id> · /path · https://...
    if ($link !== '' && !preg_match('~^(product:\d+|category:[\w-]+|/[^\s"\'<>]*|https://[^\s"\'<>]+)$~', $link)) throw new ApiError('رابط البانر مش صحيح');
    $vals = [$image, $mobile, str($b['title'] ?? '', 120), $link, !array_key_exists('active', $b) || !empty($b['active']) ? 1 : 0];
    $id = (int)($b['id'] ?? 0);
    if ($id) {
        db()->prepare('UPDATE banners SET image=?, image_mobile=?, title=?, link=?, active=? WHERE id=?')->execute([...$vals, $id]);
    } else {
        $sort = (int)db()->query('SELECT COALESCE(MAX(sort), -1) + 1 FROM banners')->fetchColumn();
        db()->prepare('INSERT INTO banners (image, image_mobile, title, link, active, sort) VALUES (?,?,?,?,?,?)')->execute([...$vals, $sort]);
    }
    return banners(true);
}

function reorder_banners(array $b): array {
    $st = db()->prepare('UPDATE banners SET sort = ? WHERE id = ?');
    foreach (array_values(is_array($b['ids'] ?? null) ? $b['ids'] : []) as $i => $id) $st->execute([$i, (int)$id]);
    return banners(true);
}

function delete_banner(int $id): array {
    db()->prepare('DELETE FROM banners WHERE id = ?')->execute([$id]);
    return banners(true);
}

function admin_products(): array {
    $rows = db()->query('SELECT * FROM products ORDER BY id DESC')->fetchAll();
    return array_map(fn($p) => product_out($p, true), $rows);
}

function clean_list($v, int $max = 30): array {
    if (!is_array($v)) return [];
    return array_values(array_slice(array_filter(array_map(fn($x) => str($x, 300), $v), fn($x) => $x !== ''), 0, $max));
}

/**
 * Product options: [{name:"اللون", type:"color"|"choice", values:[{label, hex?, price (added to the base price), image?}]}]
 * Up to 4 groups × 20 values. Empty names/labels are dropped.
 */
function product_options_clean($v): array {
    $out = [];
    foreach (array_slice(is_array($v) ? $v : [], 0, 4) as $g) {
        $name = str($g['name'] ?? '', 40);
        if ($name === '') continue;
        $type = ($g['type'] ?? '') === 'color' ? 'color' : 'choice';
        $vals = []; $seen = [];
        foreach (array_slice((array)($g['values'] ?? []), 0, 20) as $x) {
            $label = str($x['label'] ?? '', 60);
            if ($label === '' || isset($seen[$label])) continue;
            $seen[$label] = 1;
            $val = ['label' => $label, 'price' => round(num($x['price'] ?? 0), 2)];
            $hex = (string)($x['hex'] ?? '');
            if ($type === 'color' && preg_match('/^#[0-9a-fA-F]{6}$/', $hex)) $val['hex'] = strtolower($hex);
            $img = str($x['image'] ?? '', 500);
            if ($img !== '') $val['image'] = $img;
            $vals[] = $val;
        }
        if ($vals) $out[] = ['name' => $name, 'type' => $type, 'values' => $vals];
    }
    return $out;
}

/** Checks the customer's picks against the product's options → [extra price, "اللون: أحمر، السعة: 2 لتر", image or ''] */
function product_options_pick(array $p, $sel): array {
    $groups = json_decode((string)($p['options'] ?? '[]'), true) ?: [];
    if (!$groups) return [0.0, '', ''];
    $sel = is_array($sel) ? $sel : [];
    $add = 0.0; $parts = []; $img = '';
    foreach ($groups as $g) {
        $want = (string)($sel[$g['name']] ?? '');
        $hit = null;
        foreach ($g['values'] as $v) if ($v['label'] === $want) { $hit = $v; break; }
        if (!$hit) throw new ApiError("اختار {$g['name']} لـ «{$p['name']}»");
        $add += (float)($hit['price'] ?? 0);
        $parts[] = "{$g['name']}: {$hit['label']}";
        if ($img === '' && !empty($hit['image'])) $img = $hit['image'];
    }
    return [$add, implode('، ', $parts), $img];
}

function save_product(array $b): array {
    $name = str($b['name'] ?? '', 200);
    if ($name === '') throw new ApiError('اكتب اسم المنتج');
    $price = num($b['price'] ?? 0);
    if ($price <= 0) throw new ApiError('اكتب سعر البيع');
    $orig = isset($b['originalPrice']) && $b['originalPrice'] !== '' && $b['originalPrice'] !== null ? num($b['originalPrice']) : null;
    if ($orig !== null && $orig <= $price) $orig = null; // only keep a real "before" price

    $specs = [];
    foreach ((array)($b['specs'] ?? []) as $s) {
        $l = str($s['label'] ?? '', 80); $v = str($s['value'] ?? '', 200);
        if ($l !== '' && $v !== '') $specs[] = ['label' => $l, 'value' => $v];
    }
    $gallery = clean_list($b['gallery'] ?? [], 12);
    $image = str($b['image'] ?? '', 500) ?: ($gallery[0] ?? '');

    $vals = [
        $name, str($b['category'] ?? '', 40) ?: null, str($b['brand'] ?? '', 80),
        $price, $orig, num($b['cost'] ?? 0), max(0, (int)($b['stock'] ?? 0)),
        $image, json_encode($gallery, JSON_UNESCAPED_UNICODE), str($b['description'] ?? '', 5000),
        json_encode(clean_list($b['features'] ?? []), JSON_UNESCAPED_UNICODE), json_encode($specs, JSON_UNESCAPED_UNICODE),
        str($b['warranty'] ?? '', 120), str($b['wattage'] ?? '', 40), str($b['capacity'] ?? '', 40),
        !empty($b['isFeatured']) ? 1 : 0, !empty($b['isNewArrival']) ? 1 : 0,
        array_key_exists('active', $b) ? (!empty($b['active']) ? 1 : 0) : 1,
        min(5, max(0, num($b['rating'] ?? 0))), max(0, (int)($b['reviewsCount'] ?? 0)),
    ];
    $id = (int)($b['id'] ?? 0);
    $by = actor_name();
    $vals[] = $by;
    if ($id) {
        $vals[] = $id;
        $oldStock = (int)(act_row('SELECT stock FROM products WHERE id = ?', [$id])['stock'] ?? 0);
        db()->prepare("UPDATE products SET name=?, category_id=?, brand=?, price=?, original_price=?, cost=?, stock=?, image=?, gallery=?, description=?, features=?, specs=?, warranty=?, wattage=?, capacity=?, is_featured=?, is_new=?, active=?, rating=?, reviews_count=?, updated_by=?, updated_at=datetime('now') WHERE id=?")->execute($vals);
        $newStock = (int)($b['stock'] ?? 0);
        if ($newStock !== $oldStock) stock_move($id, $name, $newStock - $oldStock, $newStock, 'edit', 'تعديل من شاشة المنتج');
    } else {
        $vals[] = $by;
        db()->prepare('INSERT INTO products (name, category_id, brand, price, original_price, cost, stock, image, gallery, description, features, specs, warranty, wattage, capacity, is_featured, is_new, active, rating, reviews_count, created_by, updated_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute($vals);
        $id = (int)db()->lastInsertId();
        if ((int)($b['stock'] ?? 0) > 0) stock_move($id, $name, (int)$b['stock'], (int)$b['stock'], 'opening', 'رصيد أول المدة');
    }
    rating_refresh($id);   // stars always come from real approved reviews
    // English link name typed in the dashboard, or a random code when left empty: /product/12-<slug>
    $slug = array_key_exists('slug', $b) ? trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower(str((string)$b['slug'], 80))), '-') : (string)(act_row('SELECT slug FROM products WHERE id = ?', [$id])['slug'] ?? '');
    if ($slug === '') $slug = random_product_code();
    db()->prepare('UPDATE products SET slug = ? WHERE id = ?')->execute([$slug, $id]);
    if (array_key_exists('options', $b)) {
        $opts = product_options_clean($b['options']);
        foreach ($opts as $g) foreach ($g['values'] as $v) {
            if ($price + $v['price'] <= 0) throw new ApiError("سعر «{$g['name']}: {$v['label']}» بيخلي المنتج بسعر صفر أو أقل");
        }
        db()->prepare('UPDATE products SET options = ? WHERE id = ?')->execute([json_encode($opts, JSON_UNESCAPED_UNICODE), $id]);
    }
    if (array_key_exists('modelNo', $b)) {
        db()->prepare('UPDATE products SET model_no = ? WHERE id = ?')->execute([code_part((string)$b['modelNo'], 20, true), $id]);
    }
    if (array_key_exists('sku', $b)) {
        $sku = str((string)$b['sku'], 60);
        if ($sku !== '' && act_row('SELECT id FROM products WHERE sku = ? AND id <> ?', [$sku, $id])) throw new ApiError("الباركود/الكود «{$sku}» متسجل على منتج تاني");
        db()->prepare('UPDATE products SET sku = ? WHERE id = ?')->execute([$sku, $id]);
    }
    return admin_products();
}

function delete_row(string $table, int $id): bool {
    if (!in_array($table, ['products', 'expenses'], true)) throw new ApiError('غير مسموح', 403);
    db()->prepare("DELETE FROM $table WHERE id = ?")->execute([$id]);
    return true;
}

function save_category(array $b): array {
    $name = str($b['name'] ?? '', 80);
    if ($name === '') throw new ApiError('اكتب اسم القسم');
    $id = str($b['id'] ?? '', 40);
    $sort = (int)($b['sort'] ?? 0);
    $image = str($b['image'] ?? '', 300);
    if ($image !== '' && !preg_match('~^(/api/\?r=img&f=[\w.-]+|https://[^\s"\'<>]+)$~', $image)) throw new ApiError('رابط الصورة مش صحيح');
    $st = db()->prepare('SELECT 1 FROM categories WHERE id = ?');
    $st->execute([$id]);
    if ($id !== '' && $st->fetchColumn()) {
        db()->prepare('UPDATE categories SET name = ?, sort = ?, image = ? WHERE id = ?')->execute([$name, $sort, $image, $id]);
    } else {
        $id = 'c' . substr(bin2hex(random_bytes(4)), 0, 7);
        db()->prepare('INSERT INTO categories (id, name, sort, image) VALUES (?, ?, ?, ?)')->execute([$id, $name, $sort, $image]);
    }
    return categories(true);
}

function reorder_categories(array $b): array {
    $ids = is_array($b['ids'] ?? null) ? $b['ids'] : [];
    $st = db()->prepare('UPDATE categories SET sort = ? WHERE id = ?');
    foreach (array_values($ids) as $i => $id) $st->execute([$i, str((string)$id, 40)]);
    return categories(true);
}

function delete_category(string $id): array {
    $st = db()->prepare('SELECT COUNT(*) FROM products WHERE category_id = ?');
    $st->execute([$id]);
    if ((int)$st->fetchColumn() > 0) throw new ApiError('القسم ده فيه منتجات. انقلها لقسم تاني الأول');
    db()->prepare('DELETE FROM categories WHERE id = ?')->execute([$id]);
    return categories(true);
}

/* ============================================================
   Orders — prices & cost always taken from the DB, never the browser
   ============================================================ */

const GOVERNORATES = [
    'القاهرة', 'الجيزة', 'الإسكندرية', 'القليوبية', 'الشرقية', 'الدقهلية', 'الغربية', 'المنوفية',
    'البحيرة', 'كفر الشيخ', 'دمياط', 'بورسعيد', 'الإسماعيلية', 'السويس', 'الفيوم', 'بني سويف',
    'المنيا', 'أسيوط', 'سوهاج', 'قنا', 'الأقصر', 'أسوان', 'البحر الأحمر', 'الوادي الجديد',
    'مطروح', 'شمال سيناء', 'جنوب سيناء',
];

/** Normalises an Egyptian mobile number to 01XXXXXXXXX, or null if it isn't one. */
function egypt_mobile(string $v): ?string {
    $v = strtr($v, ['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    $v = preg_replace('/[^0-9]/', '', $v);
    if (str_starts_with($v, '20') && strlen($v) === 12) $v = '0' . substr($v, 2);
    return preg_match('/^01[0125][0-9]{8}$/', $v) ? $v : null;
}

const ORDER_STATUSES = ['awaiting_payment', 'pending', 'confirmed', 'shipped', 'delivered', 'cancelled', 'returned'];

function create_order(array $b): array {
    order_guard($b);
    $c = (array)($b['customer'] ?? []);
    $name = preg_replace('/\s+/u', ' ', str($c['name'] ?? '', 100));
    $phone = egypt_mobile((string)($c['phone'] ?? ''));
    $alt = trim((string)($c['altPhone'] ?? '')) === '' ? '' : egypt_mobile((string)$c['altPhone']);
    $address = str($c['address'] ?? '', 500);
    $city = str($c['city'] ?? '', 60);
    $email = strtolower(str($c['email'] ?? '', 120));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new ApiError('الإيميل مكتوب غلط');
    $words = array_filter(explode(' ', $name), fn($w) => mb_strlen($w) >= 2);
    if (count($words) < 2) throw new ApiError('اكتب اسمك واسم والدك');
    if ($phone === null) throw new ApiError('رقم الموبايل لازم يكون رقم مصري صحيح من 11 رقم');
    if ($alt === null) throw new ApiError('رقم الموبايل الإضافي مش صحيح');
    // a gift for a bride's list: optionally delivered to her saved address (the buyer never sees it)
    $registry = null; $giftNote = '';
    if (trim((string)($b['registry'] ?? '')) !== '') {
        $registry = registry_row((string)$b['registry']);
        if (!$registry) throw new ApiError('قايمة الهدايا دي مبقتش متاحة، شيلها من السلة وكمّل عادي');
        if (!empty($b['toRegistry'])) {
            $city = $registry['city']; $address = $registry['address']; $alt = $registry['phone'];
            $giftNote = "🎁 هدية لقايمة «{$registry['title']}» ({$registry['code']}) — توصيل لعنوان العروسة {$registry['bride_name']}";
        } else {
            $giftNote = "🎁 هدية لقايمة «{$registry['title']}» ({$registry['code']}) — توصيل لعنوان المشتري";
        }
    }
    if (!in_array($city, GOVERNORATES, true)) throw new ApiError('اختار المحافظة');
    if (mb_strlen($address) < 10) throw new ApiError('اكتب العنوان بالتفصيل');

    $items = (array)($b['items'] ?? []);
    if (!$items || count($items) > 50) throw new ApiError('السلة فاضية');

    $db = db();
    $db->beginTransaction();
    try {
        $sub = 0; $cost = 0; $lines = [];
        $get = $db->prepare('SELECT * FROM products WHERE id = ? AND active = 1');
        $want = [];   // total pieces per product (two colors of one product share its stock)
        foreach ($items as $it) {
            $qty = max(1, min(99, (int)($it['quantity'] ?? 1)));
            $get->execute([(int)($it['productId'] ?? 0)]);
            $p = $get->fetch();
            if (!$p) throw new ApiError('في منتج في السلة مبقاش متاح، حدّث الصفحة');
            $want[$p['id']] = ($want[$p['id']] ?? 0) + $qty;
            if ((int)$p['stock'] < $want[$p['id']]) throw new ApiError("الكمية المتاحة من «{$p['name']}» هي {$p['stock']} بس");
            [$add, $picked, $img] = product_options_pick($p, $it['options'] ?? []);
            $p['price'] = (float)$p['price'] + $add;
            if ($picked !== '') $p['name'] .= ' — ' . $picked;
            if ($img !== '') $p['image'] = $img;
            $p['stock_left'] = (int)$p['stock'] - $want[$p['id']];
            $sub += $p['price'] * $qty;
            $cost += $p['cost'] * $qty;
            $lines[] = [$p, $qty];
        }
        $fee = (float)get_setting('shipping_fee', '60');
        $freeOver = (float)get_setting('free_shipping_over', '0');
        if ($freeOver > 0 && $sub >= $freeOver) $fee = 0;
        $couponCode = ''; $discount = 0.0;
        if (trim((string)($b['couponCode'] ?? '')) !== '') {
            $cp = coupon_apply((string)$b['couponCode'], $sub, $phone);   // throws with a clear message if it can't be used
            $couponCode = $cp['code']; $discount = $cp['discount'];
            if ($cp['freeShipping']) $fee = 0;
        }
        $grossSub = $sub;
        $sub = $grossSub - $discount;   // stored after discount so profit reports stay right
        $total = $sub + $fee;

        $pm = (string)($b['paymentMethod'] ?? 'cod');
        if (!in_array($pm, ['cod', 'vodafone', 'instapay', 'card'], true)) $pm = 'cod';
        if ($pm === 'card' && !card_ready()) throw new ApiError('الدفع بالفيزا مش متاح دلوقتي، اختار طريقة دفع تانية');
        if ($pm === 'cod' && get_setting('pay_cod', '1') === '0') throw new ApiError('اختار طريقة دفع تانية');
        $code = 'HX' . date('ymd') . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
        $token = bin2hex(random_bytes(8));
        $clientMeta = json_encode([
            'ip' => (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? ''), 'ua' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 400),
            'fbp' => mb_substr((string)($_COOKIE['_fbp'] ?? ''), 0, 100), 'fbc' => mb_substr((string)($_COOKIE['_fbc'] ?? ''), 0, 200),
            'url' => mb_substr((string)($_SERVER['HTTP_REFERER'] ?? ''), 0, 300),
        ]);
        $db->prepare('INSERT INTO orders (code, customer_name, phone, alt_phone, city, address, notes, payment_method, subtotal, shipping_fee, total, cost_total, status, email, token, client_meta, coupon_code, discount) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$code, $name, $phone, $alt, $city, $address, trim($giftNote . ($giftNote !== '' ? "\n" : '') . str($c['notes'] ?? '', 500)), $pm, $sub, $fee, $total, $cost, $pm === 'card' ? 'awaiting_payment' : 'pending', $email, $token, $clientMeta, $couponCode, $discount]);
        $oid = (int)$db->lastInsertId();
        if ($registry) $db->prepare('UPDATE orders SET registry_id = ? WHERE id = ?')->execute([$registry['id'], $oid]);
        $ins = $db->prepare('INSERT INTO order_items (order_id, product_id, name, image, price, cost, qty) VALUES (?,?,?,?,?,?,?)');
        $dec = $db->prepare('UPDATE products SET stock = stock - ? WHERE id = ?');
        foreach ($lines as [$p, $qty]) {
            $ins->execute([$oid, $p['id'], $p['name'], $p['image'], $p['price'], $p['cost'], $qty]);
            $dec->execute([$qty, $p['id']]);
            stock_move((int)$p['id'], $p['name'], -$qty, $p['stock_left'], 'web_order', '', $code, 'عميل الموقع');
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    order_guard_record($phone);
    try {
        db()->prepare("UPDATE carts SET status = 'ordered', order_code = ?, updated_at = datetime('now') WHERE status IN ('open', 'contacted') AND (phone = ? OR token = ?)")
            ->execute([$code, $phone, str((string)($b['cartToken'] ?? ''), 40)]);
    } catch (Throwable $e) { error_log('[homex carts] ' . $e->getMessage()); }
    $res = ['code' => $code, 'token' => $token, 'subtotal' => $sub, 'shippingFee' => $fee, 'total' => $total, 'discount' => $discount, 'coupon' => $couponCode];
    if ($pm !== 'card') { notify_new_order($code); notify_customer($code); }
    if ($pm === 'card') {
        try {
            $args = [$oid, $code, $name, $phone, $city, $address, $lines, $fee, $total];
            $res['payUrl'] = match (payment_settings()['pay_card_provider']) {
                'paymob' => paymob_start(...$args),
                'kashier' => kashier_start(...$args),
                'fawry' => fawry_start(...$args),
            };
        } catch (Throwable $e) {
            error_log('[homex card] ' . $e->getMessage());
            set_order_status(['id' => $oid, 'status' => 'cancelled']); // gives the stock back
            throw new ApiError('حصلت مشكلة في بوابة الدفع. جرّب تاني أو اختار الدفع عند الاستلام');
        }
    }
    return $res;
}

function admin_orders(array $q): array {
    $where = []; $args = [];
    if (!empty($q['status']) && in_array($q['status'], ORDER_STATUSES, true)) { $where[] = 'status = ?'; $args[] = $q['status']; }
    if (!empty($q['q'])) { $where[] = '(code LIKE ? OR customer_name LIKE ? OR phone LIKE ?)'; $like = '%' . $q['q'] . '%'; array_push($args, $like, $like, $like); }
    if (($q['source'] ?? '') === 'pos') $where[] = "source = 'pos'";
    elseif (($q['source'] ?? '') === 'web') $where[] = "source != 'pos'";
    $sql = 'SELECT * FROM orders' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT 500';
    $st = db()->prepare($sql);
    $st->execute($args);
    $orders = $st->fetchAll();
    if ($orders) {
        $ids = implode(',', array_map(fn($o) => (int)$o['id'], $orders));
        $items = [];
        foreach (db()->query("SELECT * FROM order_items WHERE order_id IN ($ids)") as $it) $items[$it['order_id']][] = $it;
        foreach ($orders as &$o) { $o['items'] = $items[$o['id']] ?? []; $o['created_at'] = utc_to_cairo($o['created_at']); $o['updated_at'] = utc_to_cairo($o['updated_at'] ?? ''); $o['trackingUrl'] = tracking_url($o['courier'] ?? '', $o['tracking'] ?? ''); unset($o['client_meta']); }
    }
    $counts = [];
    foreach (db()->query('SELECT status, COUNT(*) n FROM orders GROUP BY status') as $r) $counts[$r['status']] = (int)$r['n'];
    return ['orders' => $orders, 'counts' => $counts];
}

function set_order_status(array $b): array {
    $id = (int)($b['id'] ?? 0);
    $status = (string)($b['status'] ?? '');
    if (!in_array($status, ORDER_STATUSES, true)) throw new ApiError('حالة غير معروفة');
    $db = db();
    $st = $db->prepare('SELECT status FROM orders WHERE id = ?');
    $st->execute([$id]);
    $old = $st->fetchColumn();
    if ($old === false) throw new ApiError('الطلب مش موجود', 404);

    // Return stock when an order is cancelled/returned, take it again if reopened
    $wasOut = !in_array($old, ['cancelled', 'returned'], true);
    $nowOut = !in_array($status, ['cancelled', 'returned'], true);
    $db->beginTransaction();
    if ($wasOut !== $nowOut) {
        $sign = $nowOut ? '-' : '+';
        $db->prepare("UPDATE products SET stock = MAX(0, stock $sign (SELECT COALESCE(SUM(qty),0) FROM order_items WHERE order_id = ? AND product_id = products.id)) WHERE id IN (SELECT product_id FROM order_items WHERE order_id = ?)")->execute([$id, $id]);
        $oc = (string)(act_row('SELECT code FROM orders WHERE id = ?', [$id])['code'] ?? '');
        foreach ($db->query('SELECT oi.product_id, oi.name, SUM(oi.qty) q, p.stock FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ' . $id . ' GROUP BY oi.product_id') as $m) {
            $reason = $nowOut ? 'reopen' : ($status === 'returned' ? 'return' : 'cancel');
            stock_move((int)$m['product_id'], (string)$m['name'], ($nowOut ? -1 : 1) * (int)$m['q'], (int)$m['stock'], $reason, '', $oc);
        }
    }
    $db->prepare("UPDATE orders SET status = ?, updated_at = datetime('now') WHERE id = ?")->execute([$status, $id]);
    $db->commit();
    return ['id' => $id, 'status' => $status];
}

/* ============================================================
   Accounting
   ============================================================ */

function date_range(?string $from, ?string $to): array {
    $re = '/^\d{4}-\d{2}-\d{2}$/';
    $from = ($from && preg_match($re, $from)) ? $from : date('Y-m-01');
    $to = ($to && preg_match($re, $to)) ? $to : date('Y-m-d');
    return [$from, $to];
}

function expenses(?string $from, ?string $to): array {
    [$from, $to] = date_range($from, $to);
    $st = db()->prepare('SELECT * FROM expenses WHERE date BETWEEN ? AND ? ORDER BY date DESC, id DESC');
    $st->execute([$from, $to]);
    $rows = $st->fetchAll();
    if ((current_admin()['role'] ?? '') !== 'owner') foreach ($rows as &$x) unset($x['created_by']);
    return $rows;
}

function save_expense(array $b): array {
    $amount = num($b['amount'] ?? 0);
    if ($amount <= 0) throw new ApiError('اكتب المبلغ');
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($b['date'] ?? '')) ? $b['date'] : date('Y-m-d');
    $cat = str($b['category'] ?? '', 60) ?: 'أخرى';
    $id = (int)($b['id'] ?? 0);
    if ($id) db()->prepare('UPDATE expenses SET date=?, category=?, amount=?, note=? WHERE id=?')->execute([$date, $cat, $amount, str($b['note'] ?? '', 300), $id]);
    else db()->prepare('INSERT INTO expenses (date, category, amount, note, created_by) VALUES (?,?,?,?,?)')->execute([$date, $cat, $amount, str($b['note'] ?? '', 300), current_admin()['name'] ?? '']);
    return ['saved' => true];
}

function summary(?string $from, ?string $to): array {
    [$from, $to] = date_range($from, $to);
    $db = db();
    $range = "date(created_at, '" . tz_mod() . "') BETWEEN ? AND ?";

    $st = $db->prepare("SELECT status, COUNT(*) n, COALESCE(SUM(total),0) total, COALESCE(SUM(subtotal),0) sub, COALESCE(SUM(cost_total),0) cost, COALESCE(SUM(shipping_fee),0) ship FROM orders WHERE $range GROUP BY status");
    $st->execute([$from, $to]);
    $by = [];
    foreach ($st as $r) $by[$r['status']] = $r;

    $delivered = $by['delivered'] ?? ['n' => 0, 'total' => 0, 'sub' => 0, 'cost' => 0, 'ship' => 0];
    $pipeline = 0; $pipelineCount = 0;
    foreach (['pending', 'confirmed', 'shipped'] as $s) { $pipeline += (float)($by[$s]['total'] ?? 0); $pipelineCount += (int)($by[$s]['n'] ?? 0); }

    $st = $db->prepare('SELECT category, SUM(amount) amount FROM expenses WHERE date BETWEEN ? AND ? GROUP BY category ORDER BY amount DESC');
    $st->execute([$from, $to]);
    $expByCat = $st->fetchAll();
    $expTotal = array_sum(array_map(fn($e) => (float)$e['amount'], $expByCat));

    $revenue = (float)$delivered['sub'];         // product sales
    $cogs = (float)$delivered['cost'];           // cost of goods sold
    $shipping = (float)$delivered['ship'];       // shipping collected from customers
    $gross = $revenue - $cogs;
    $net = $gross + $shipping - $expTotal;

    // Daily series for the chart
    $st = $db->prepare("SELECT date(created_at, '" . tz_mod() . "') d, COUNT(*) n, SUM(CASE WHEN status='delivered' THEN subtotal ELSE 0 END) rev, SUM(CASE WHEN status='delivered' THEN subtotal - cost_total ELSE 0 END) profit FROM orders WHERE $range GROUP BY d ORDER BY d");
    $st->execute([$from, $to]);
    $days = $st->fetchAll();

    $st = $db->prepare("SELECT oi.name, SUM(oi.qty) qty, SUM(oi.price*oi.qty) revenue, SUM((oi.price-oi.cost)*oi.qty) profit FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.status = 'delivered' AND date(o.created_at, '" . tz_mod() . "') BETWEEN ? AND ? GROUP BY oi.product_id, oi.name ORDER BY qty DESC LIMIT 8");
    $st->execute([$from, $to]);
    $top = $st->fetchAll();

    $stock = $db->query('SELECT COALESCE(SUM(cost*stock),0) cost, COALESCE(SUM(price*stock),0) value, SUM(CASE WHEN stock<=5 AND active=1 THEN 1 ELSE 0 END) low FROM products')->fetch();
    $allOrders = array_sum(array_map(fn($r) => (int)$r['n'], $by));

    return [
        'from' => $from, 'to' => $to,
        'orders' => ['total' => $allOrders, 'byStatus' => array_map(fn($r) => (int)$r['n'], $by), 'pipelineValue' => $pipeline, 'pipelineCount' => $pipelineCount],
        'revenue' => $revenue, 'cogs' => $cogs, 'shipping' => $shipping,
        'grossProfit' => $gross, 'expenses' => $expTotal, 'netProfit' => $net,
        'margin' => $revenue > 0 ? round($gross / $revenue * 100, 1) : 0,
        'avgOrder' => (int)$delivered['n'] > 0 ? round((float)$delivered['total'] / (int)$delivered['n'], 2) : 0,
        'deliveredCount' => (int)$delivered['n'],
        'expensesByCategory' => $expByCat,
        'days' => $days, 'topProducts' => $top,
        'stock' => ['cost' => (float)$stock['cost'], 'value' => (float)$stock['value'], 'low' => (int)$stock['low']],
    ];
}


/* ============================================================
   Authorised dealers (shops that stock HOMEX near the customer)
   ============================================================ */

function dealer_out(array $d, bool $admin = false): array {
    $o = [
        'id' => (int)$d['id'], 'name' => $d['name'], 'governorate' => $d['governorate'], 'area' => $d['area'],
        'address' => $d['address'], 'phone' => $d['phone'], 'whatsapp' => $d['whatsapp'], 'mapUrl' => $d['map_url'],
        'logo' => $d['logo'], 'categories' => json_decode($d['categories'], true) ?: [], 'hours' => $d['hours'],
        'featured' => (bool)$d['featured'],
    ];
    if ($admin) $o += ['active' => (bool)$d['active'], 'calls' => (int)$d['calls'], 'whatsapps' => (int)$d['whatsapps'], 'maps' => (int)$d['maps'], 'createdAt' => $d['created_at']];
    return $o;
}

function dealers_public(): array {
    $rows = db()->query('SELECT * FROM dealers WHERE active = 1 ORDER BY featured DESC, governorate, name')->fetchAll();
    return array_map('dealer_out', $rows);
}

function dealers_admin(): array {
    $rows = db()->query('SELECT * FROM dealers ORDER BY governorate, name')->fetchAll();
    return array_map(fn($d) => dealer_out($d, true), $rows);
}

function save_dealer(array $b): array {
    $name = str($b['name'] ?? '', 120);
    $gov = str($b['governorate'] ?? '', 60);
    if ($name === '') throw new ApiError('اكتب اسم التاجر أو المحل');
    if (!in_array($gov, GOVERNORATES, true)) throw new ApiError('اختار المحافظة');
    $phone = trim((string)($b['phone'] ?? ''));
    $wa = trim((string)($b['whatsapp'] ?? ''));
    if ($phone === '' && $wa === '') throw new ApiError('اكتب رقم تليفون أو واتساب للتاجر');
    $map = str($b['mapUrl'] ?? '', 500);
    if ($map !== '' && !preg_match('#^https://#i', $map)) throw new ApiError('لينك الخريطة لازم يبدأ بـ https://');
    $cats = clean_list($b['categories'] ?? [], 50);
    $vals = [
        $name, $gov, str($b['area'] ?? '', 80), str($b['address'] ?? '', 300),
        preg_replace('/[^0-9+]/', '', $phone), preg_replace('/[^0-9+]/', '', $wa), $map,
        str($b['logo'] ?? '', 500), json_encode($cats, JSON_UNESCAPED_UNICODE), str($b['hours'] ?? '', 120),
        !empty($b['featured']) ? 1 : 0, array_key_exists('active', $b) ? (!empty($b['active']) ? 1 : 0) : 1,
    ];
    $id = (int)($b['id'] ?? 0);
    if ($id) {
        $vals[] = $id;
        db()->prepare('UPDATE dealers SET name=?, governorate=?, area=?, address=?, phone=?, whatsapp=?, map_url=?, logo=?, categories=?, hours=?, featured=?, active=? WHERE id=?')->execute($vals);
    } else {
        db()->prepare('INSERT INTO dealers (name, governorate, area, address, phone, whatsapp, map_url, logo, categories, hours, featured, active) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute($vals);
    }
    return dealers_admin();
}

function delete_dealer(int $id): array {
    db()->prepare('DELETE FROM dealers WHERE id = ?')->execute([$id]);
    return dealers_admin();
}

/** Counts a customer tapping call / WhatsApp / map on a dealer card — proof of value for the dealer. */
function dealer_click(array $b): bool {
    $col = ['call' => 'calls', 'whatsapp' => 'whatsapps', 'map' => 'maps'][$b['kind'] ?? ''] ?? null;
    if (!$col) return false;
    db()->prepare("UPDATE dealers SET $col = $col + 1 WHERE id = ? AND active = 1")->execute([(int)($b['id'] ?? 0)]);
    return true;
}


/* ============================================================
   Card payments — Paymob (Egypt) Intention API + Unified Checkout
   ============================================================ */

function site_base(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $host = preg_replace('/[^a-z0-9.\-:]/i', '', (string)($_SERVER['HTTP_HOST'] ?? 'home-x.online'));
    return ($https ? 'https' : 'http') . "://$host";
}

function http_json(string $method, string $url, array $headers, ?array $body = null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers),
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $data = json_decode((string)$raw, true);
    if ($raw === false || $code >= 400 || !is_array($data)) throw new RuntimeException("HTTP $code $err " . mb_substr((string)$raw, 0, 300));
    return $data;
}

/** Creates a Paymob payment intention for the order and returns the hosted checkout URL. */
function paymob_start(int $oid, string $code, string $name, string $phone, string $city, string $address, array $lines, float $fee, float $total): string {
    $p = payment_settings();
    $cents = fn(float $v) => (int)round($v * 100);
    $items = [];
    foreach ($lines as [$prod, $qty]) {
        $items[] = ['name' => mb_substr($prod['name'], 0, 50), 'amount' => $cents((float)$prod['price']), 'description' => mb_substr($prod['name'], 0, 255), 'quantity' => $qty];
    }
    if ($fee > 0) $items[] = ['name' => 'الشحن', 'amount' => $cents($fee), 'description' => 'مصاريف الشحن', 'quantity' => 1];
    $parts = explode(' ', $name);
    $first = array_shift($parts);
    $base = site_base();
    $email = filter_var(get_setting('email', ''), FILTER_VALIDATE_EMAIL) ?: 'orders@' . preg_replace('/:\d+$/', '', parse_url($base, PHP_URL_HOST) ?: 'home-x.online');

    $res = http_json('POST', 'https://accept.paymob.com/v1/intention/', ['Authorization: Token ' . $p['paymob_secret_key']], [
        'amount' => $cents($total),
        'currency' => 'EGP',
        'payment_methods' => [(int)$p['paymob_integration_id']],
        'items' => $items,
        'billing_data' => [
            'first_name' => $first, 'last_name' => implode(' ', $parts) ?: $first, 'phone_number' => '+2' . $phone, 'email' => $email,
            'street' => mb_substr($address, 0, 200), 'building' => 'NA', 'floor' => 'NA', 'apartment' => 'NA',
            'city' => $city, 'state' => $city, 'country' => 'EG',
        ],
        'special_reference' => $code,
        'notification_url' => "$base/api/?r=paymob-callback",
        'redirection_url' => "$base/api/?r=paymob-return",
    ]);
    $secret = (string)($res['client_secret'] ?? '');
    if ($secret === '') throw new RuntimeException('no client_secret in Paymob response');
    $ref = (string)($res['intention_order_id'] ?? $res['id'] ?? '');
    db()->prepare('UPDATE orders SET payment_ref = ? WHERE id = ?')->execute([$ref, $oid]);
    return 'https://accept.paymob.com/unifiedcheckout/?publicKey=' . rawurlencode($p['paymob_public_key']) . '&clientSecret=' . rawurlencode($secret);
}

/** Paymob's documented HMAC-SHA512 over the transaction fields, in this exact order. */
function paymob_hmac_valid(array $f, string $given): bool {
    $keys = ['amount_cents', 'created_at', 'currency', 'error_occured', 'has_parent_transaction', 'id', 'integration_id',
        'is_3d_secure', 'is_auth', 'is_capture', 'is_refunded', 'is_standalone_payment', 'is_voided', 'order', 'owner',
        'pending', 'source_data.pan', 'source_data.sub_type', 'source_data.type', 'success'];
    $str = '';
    foreach ($keys as $k) {
        $v = $f[$k] ?? '';
        $str .= is_bool($v) ? ($v ? 'true' : 'false') : (string)$v;
    }
    $secret = payment_settings()['paymob_hmac'];
    return $secret !== '' && $given !== '' && hash_equals(hash_hmac('sha512', $str, $secret), strtolower($given));
}

/** Marks a card order paid (→ new order to confirm) or failed (→ cancelled, stock back). Safe to call twice. */
function card_settle(string $code, string $gatewayOrder, bool $success, int $amountCents, string $txn): ?string {
    $st = db()->prepare("SELECT * FROM orders WHERE payment_method = 'card' AND (code = ? OR (payment_ref <> '' AND payment_ref = ?))");
    $st->execute([$code, $gatewayOrder]);
    $o = $st->fetch();
    if (!$o) return null;
    if ($o['payment_status'] === 'paid') return $o['code'];
    if ($success && $amountCents === (int)round($o['total'] * 100)) {
        db()->prepare("UPDATE orders SET payment_status = 'paid', payment_ref = ?, status = 'pending', updated_at = datetime('now') WHERE id = ?")->execute(["txn:$txn", $o['id']]);
        notify_new_order($o['code']);
        notify_customer($o['code']);
    } elseif ($o['status'] === 'awaiting_payment') {
        db()->prepare("UPDATE orders SET payment_status = 'failed' WHERE id = ?")->execute([$o['id']]);
        set_order_status(['id' => (int)$o['id'], 'status' => 'cancelled']);
    }
    return $o['code'];
}

/** Server-to-server notification (POST JSON, hmac in the query string). */
function paymob_callback(): array {
    $body = json_decode(file_get_contents('php://input') ?: '', true);
    $obj = $body['obj'] ?? null;
    if (($body['type'] ?? '') !== 'TRANSACTION' || !is_array($obj)) return ['ignored' => true];
    $f = [];
    foreach ($obj as $k => $v) if (!is_array($v)) $f[$k] = $v;
    $f['order'] = $obj['order']['id'] ?? '';
    foreach (['pan', 'sub_type', 'type'] as $k) $f["source_data.$k"] = $obj['source_data'][$k] ?? '';
    if (!paymob_hmac_valid($f, (string)($_GET['hmac'] ?? ''))) throw new ApiError('invalid signature', 403);
    $code = card_settle((string)($obj['order']['merchant_order_id'] ?? ''), (string)$f['order'], $obj['success'] === true && $obj['pending'] !== true, (int)$obj['amount_cents'], (string)$obj['id']);
    return ['received' => true, 'order' => $code];
}

/** The customer's browser coming back from the payment page (GET, same fields + hmac). */
function paymob_return(): void {
    // Read the raw query: PHP would turn "source_data.pan" into "source_data_pan"
    $f = [];
    foreach (explode('&', (string)($_SERVER['QUERY_STRING'] ?? '')) as $pair) {
        if ($pair === '') continue;
        [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
        $f[urldecode($k)] = urldecode($v);
    }
    $ok = paymob_hmac_valid($f, (string)($f['hmac'] ?? ''));
    $code = $ok ? card_settle((string)($f['merchant_order_id'] ?? ''), (string)($f['order'] ?? ''), ($f['success'] ?? '') === 'true' && ($f['pending'] ?? '') !== 'true', (int)($f['amount_cents'] ?? 0), (string)($f['id'] ?? '')) : null;
    back_to_store($ok && ($f['success'] ?? '') === 'true', $code);
}


/** GET request returning decoded JSON (or the raw string when not JSON). */
function http_get_json(string $url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($raw === false || $code >= 400) throw new RuntimeException("HTTP $code");
    $d = json_decode((string)$raw, true);
    return $d ?? $raw;
}

/** Raw query string as an ordered map (keeps dots in names, unlike $_GET). */
function raw_query(): array {
    $f = [];
    foreach (explode('&', (string)($_SERVER['QUERY_STRING'] ?? '')) as $pair) {
        if ($pair === '') continue;
        [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
        $f[urldecode($k)] = urldecode($v);
    }
    return $f;
}

/** Sends the customer back to the store; "success" only if OUR database says the order is paid. */
function back_to_store(bool $paid, ?string $code): void {
    $really = false;
    if ($code) {
        $st = db()->prepare("SELECT payment_status FROM orders WHERE code = ?");
        $st->execute([$code]);
        $really = $st->fetchColumn() === 'paid';
    }
    if ($really && $code) {
        $o = order_with_items($code);
        header('Location: ' . order_link($o, false) . '&pay=success', true, 302);
        exit;
    }
    header('Location: /?pay=' . ($really ? 'success' : 'failed') . ($code ? '&order=' . rawurlencode($code) : ''), true, 302);
    exit;
}

/* ---------------- Kashier (Hosted Payment Page) ---------------- */

function kashier_amount(float $v): string { return number_format($v, 2, '.', ''); }

function kashier_start(int $oid, string $code, string $name, string $phone, string $city, string $address, array $lines, float $fee, float $total): string {
    $p = payment_settings();
    $amount = kashier_amount($total);
    $path = "/?payment={$p['kashier_mid']}.$code.$amount.EGP";
    $hash = hash_hmac('sha256', $path, $p['kashier_api_key']);
    $base = site_base();
    db()->prepare('UPDATE orders SET payment_ref = ? WHERE id = ?')->execute([$code, $oid]);
    return 'https://checkout.kashier.io/?' . http_build_query([
        'merchantId' => $p['kashier_mid'], 'orderId' => $code, 'amount' => $amount, 'currency' => 'EGP', 'hash' => $hash,
        'mode' => $p['pay_card_test'] === '1' ? 'test' : 'live',
        'merchantRedirect' => "$base/api/?r=kashier-return", 'serverWebhook' => "$base/api/?r=kashier-webhook",
        'redirectMethod' => 'get', 'allowedMethods' => 'card,wallet', 'display' => 'ar', 'failureRedirect' => 'true',
    ]);
}

/** Kashier signs the redirect: HMAC-SHA256 of the query (without signature & mode) with the API key. */
function kashier_return(): void {
    $f = raw_query();
    $sig = (string)($f['signature'] ?? '');
    $parts = [];
    foreach ($f as $k => $v) if ($k !== 'signature' && $k !== 'mode' && $k !== 'r') $parts[] = "$k=$v";
    $ok = $sig !== '' && hash_equals(hash_hmac('sha256', implode('&', $parts), payment_settings()['kashier_api_key']), strtolower($sig));
    $paid = $ok && strtoupper((string)($f['paymentStatus'] ?? '')) === 'SUCCESS';
    $code = $ok ? card_settle((string)($f['merchantOrderId'] ?? ''), '', $paid, (int)round(((float)($f['amount'] ?? 0)) * 100), (string)($f['transactionId'] ?? '')) : null;
    back_to_store($paid, $code);
}

/** Server webhook: header x-kashier-signature = HMAC-SHA256 of data[signatureKeys] (sorted) with the API key. */
function kashier_webhook(): array {
    $body = json_decode(file_get_contents('php://input') ?: '', true);
    $d = $body['data'] ?? null;
    if (!is_array($d)) return ['ignored' => true];
    $keys = (array)($d['signatureKeys'] ?? []);
    sort($keys);
    $parts = [];
    foreach ($keys as $k) $parts[] = $k . '=' . rawurlencode(is_scalar($d[$k] ?? '') ? (string)($d[$k] ?? '') : json_encode($d[$k]));
    $given = strtolower((string)($_SERVER['HTTP_X_KASHIER_SIGNATURE'] ?? ''));
    if ($given === '' || !hash_equals(hash_hmac('sha256', implode('&', $parts), payment_settings()['kashier_api_key']), $given)) throw new ApiError('invalid signature', 403);
    if (($body['event'] ?? '') !== 'pay') return ['ignored' => true];
    $paid = strtoupper((string)($d['status'] ?? '')) === 'SUCCESS';
    $code = card_settle((string)($d['merchantOrderId'] ?? ''), '', $paid, (int)round(((float)($d['amount'] ?? 0)) * 100), (string)($d['transactionId'] ?? ''));
    return ['received' => true, 'order' => $code];
}

/* ---------------- Fawry (FawryPay Express Checkout link) ---------------- */

function fawry_host(): string {
    return payment_settings()['pay_card_test'] === '1' ? 'https://atfawry.fawrystaging.com' : 'https://atfawry.com';
}

function fawry_start(int $oid, string $code, string $name, string $phone, string $city, string $address, array $lines, float $fee, float $total): string {
    $p = payment_settings();
    $base = site_base();
    $return = "$base/api/?r=fawry-return";
    $money = fn(float $v) => number_format($v, 2, '.', '');
    $items = [];
    foreach ($lines as [$prod, $qty]) $items[] = ['itemId' => 'P' . $prod['id'], 'description' => mb_substr($prod['name'], 0, 100), 'price' => $money((float)$prod['price']), 'quantity' => $qty];
    if ($fee > 0) $items[] = ['itemId' => 'SHIPPING', 'description' => 'مصاريف الشحن', 'price' => $money($fee), 'quantity' => 1];
    usort($items, fn($a, $b) => strcmp($a['itemId'], $b['itemId']));
    $sig = $p['fawry_merchant_code'] . $code . '' . $return;
    foreach ($items as $it) $sig .= $it['itemId'] . $it['quantity'] . $it['price'];
    $sig = hash('sha256', $sig . $p['fawry_secure_key']);
    $email = filter_var(get_setting('email', ''), FILTER_VALIDATE_EMAIL) ?: 'orders@' . (parse_url($base, PHP_URL_HOST) ?: 'home-x.online');

    $ch = curl_init(fawry_host() . '/fawrypay-api/api/payments/init');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'merchantCode' => $p['fawry_merchant_code'], 'merchantRefNum' => $code,
            'customerMobile' => $phone, 'customerEmail' => $email, 'customerName' => $name, 'customerProfileId' => '',
            'language' => 'ar-eg', 'chargeItems' => $items, 'returnUrl' => $return, 'authCaptureModePayment' => false,
            'signature' => $sig,
        ], JSON_UNESCAPED_UNICODE),
    ]);
    $raw = (string)curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $url = trim($raw, " \"\n\r\t");
    if ($http >= 400 || !preg_match('#^https://#', $url)) throw new RuntimeException("Fawry init failed ($http) " . mb_substr($raw, 0, 300));
    db()->prepare('UPDATE orders SET payment_ref = ? WHERE id = ?')->execute([$code, $oid]);
    return $url;
}

/** Never trust what comes back in the browser: ask Fawry directly for the order's status. */
function fawry_check(string $code): array {
    $p = payment_settings();
    $sig = hash('sha256', $p['fawry_merchant_code'] . $code . $p['fawry_secure_key']);
    $d = http_get_json(fawry_host() . '/ECommerceWeb/Fawry/payments/status/v2?' . http_build_query(['merchantCode' => $p['fawry_merchant_code'], 'merchantRefNumber' => $code, 'signature' => $sig]));
    if (!is_array($d)) throw new RuntimeException('bad Fawry status response');
    return $d;
}

function fawry_apply(string $code): array {
    $d = fawry_check($code);
    $status = strtoupper((string)($d['orderStatus'] ?? ''));
    if (in_array($status, ['NEW', 'UNPAID', ''], true)) return ['code' => $code, 'paid' => false, 'final' => false];
    $paid = $status === 'PAID';
    $settled = card_settle($code, '', $paid, (int)round(((float)($d['paymentAmount'] ?? $d['orderAmount'] ?? 0)) * 100), (string)($d['fawryRefNumber'] ?? ''));
    return ['code' => $settled, 'paid' => $paid, 'final' => true];
}

function fawry_return(): void {
    $code = (string)(raw_query()['merchantRefNumber'] ?? '');
    try {
        $r = $code !== '' ? fawry_apply($code) : ['code' => null, 'paid' => false];
    } catch (Throwable $e) {
        error_log('[homex fawry] ' . $e->getMessage());
        $r = ['code' => $code, 'paid' => false];
    }
    back_to_store($r['paid'], $r['code']);
}

function fawry_callback(): array {
    $body = json_decode(file_get_contents('php://input') ?: '', true);
    $code = (string)($body['merchantRefNumber'] ?? '');
    if ($code === '') return ['ignored' => true];
    return fawry_apply($code);
}


/* ============================================================
   New-order email + export for the shipping company
   ============================================================ */

function order_with_items(string $code): ?array {
    $st = db()->prepare('SELECT * FROM orders WHERE code = ?');
    $st->execute([$code]);
    $o = $st->fetch();
    if (!$o) return null;
    $st = db()->prepare('SELECT * FROM order_items WHERE order_id = ?');
    $st->execute([$o['id']]);
    $o['items'] = $st->fetchAll();
    return $o;
}

/** Emails the store owner about a new order. Never blocks or breaks the order if mail fails. */
function wa_intl(string $n): string {
    $d = preg_replace('/\D/', '', $n);
    if (str_starts_with($d, '00')) $d = substr($d, 2);
    elseif (str_starts_with($d, '0')) $d = '2' . $d;   // Egyptian 01xxxxxxxxx
    return $d;
}

/** Sends a WhatsApp message to the owner's number through CallMeBot. Returns '' on success, or the error. */
function wa_send(string $text): string {
    $p = payment_settings();
    $phone = wa_intl($p['wa_notify_phone']); $key = trim($p['wa_notify_apikey']);
    if ($phone === '' || $key === '') return 'رقم الواتساب أو كود التفعيل مش متسجلين';
    $url = 'https://api.callmebot.com/whatsapp.php?' . http_build_query(['phone' => '+' . $phone, 'text' => $text, 'apikey' => $key]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_USERAGENT => 'homex-store']);
    $res = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($err !== '') return 'مقدرناش نوصل لخدمة الواتساب: ' . $err;
    if ($code >= 400 || stripos($res, 'APIKey is invalid') !== false || stripos($res, 'error') !== false && stripos($res, 'queued') === false) {
        return 'خدمة الواتساب رفضت الرسالة — اتأكد من الرقم وكود التفعيل';
    }
    return '';
}

function wa_test(): array {
    $err = wa_send('✅ تجربة إشعارات ' . (get_setting('store_name', 'HOMEX') ?: 'HOMEX') . ': لما ييجي طلب جديد هتوصلك رسالة زي دي.');
    if ($err !== '') throw new ApiError($err);
    return ['sent' => true];
}

function notify_new_order(string $code): void {
    try {
        $o = order_with_items($code);
        if (!$o) return;
        $p = payment_settings();
        $to = $p['notify_email'];
        $wa = $p['wa_notify_phone'] !== '' && $p['wa_notify_apikey'] !== '';
        if ($to === '' && !$wa) return;
        $store = get_setting('store_name', 'HOMEX') ?: 'HOMEX';
        $pay = ['cod' => 'الدفع عند الاستلام', 'card' => 'فيزا (مدفوع)', 'vodafone' => 'فودافون كاش', 'instapay' => 'إنستاباي'][$o['payment_method']] ?? $o['payment_method'];
        $lines = array_map(fn($i) => "- {$i['name']} × {$i['qty']} = " . number_format($i['price'] * $i['qty']) . ' ج.م', $o['items']);
        $base = site_base();
        $body = "طلب جديد {$o['code']}\n\n"
            . "العميل: {$o['customer_name']}\nالموبايل: {$o['phone']}" . ($o['alt_phone'] ? " / {$o['alt_phone']}" : '') . "\n"
            . "المحافظة: {$o['city']}\nالعنوان: {$o['address']}\n" . ($o['notes'] ? "ملاحظات: {$o['notes']}\n" : '')
            . "\nالمنتجات:\n" . implode("\n", $lines) . "\n\n"
            . 'الشحن: ' . number_format((float)$o['shipping_fee']) . " ج.م\nالإجمالي: " . number_format((float)$o['total']) . " ج.م\nالدفع: $pay\n\n"
            . "افتح الطلب: $base/admin/#orders\n";
        $waText = "🛒 *طلب جديد {$o['code']}* — $store\n\n" . $body;

        // Send after the customer already got their answer, so a slow mail/WhatsApp service never delays checkout
        $ocode = $o['code'] . ' - ' . number_format((float)$o['total']) . ' ج.م';
        register_shutdown_function(function () use ($to, $ocode, $body, $wa, $waText) {
            if (function_exists('litespeed_finish_request')) @litespeed_finish_request();
            elseif (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
            try {
                if ($to !== '') { $e = send_mail($to, "طلب جديد $ocode", '<div dir="rtl" style="font-family:Tahoma,Arial,sans-serif;font-size:15px;line-height:1.8;text-align:right">' . nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')) . '</div>', $body); if ($e !== '') error_log('[homex mail owner] ' . $e); }
                if ($wa) { $e = wa_send($waText); if ($e !== '') error_log('[homex wa] ' . $e); }
            } catch (Throwable $e) {
                error_log('[homex notify] ' . $e->getMessage());
            }
        });
    } catch (Throwable $e) {
        error_log('[homex notify] ' . $e->getMessage());
    }
}

/** Newest order id + how many are waiting for confirmation — the dashboard polls this for the new-order alert. */
function orders_pulse(): array {
    // Unpaid card checkouts don't count until the payment succeeds
    $real = "status != 'awaiting_payment' AND source != 'pos'";
    $last = db()->query("SELECT id, code, customer_name, total, city FROM orders WHERE status = 'pending' AND source != 'pos' ORDER BY updated_at DESC, id DESC LIMIT 1")->fetch() ?: null;
    $count = (int)db()->query("SELECT COUNT(*) FROM orders WHERE $real")->fetchColumn();
    $pending = (int)db()->query("SELECT COUNT(*) FROM orders WHERE status = 'pending'")->fetchColumn();
    $carts = (int)db()->query("SELECT COUNT(*) FROM carts WHERE status = 'open' AND updated_at < datetime('now', '-30 minutes')")->fetchColumn();
    $returns = (int)db()->query("SELECT COUNT(*) FROM return_requests WHERE status = 'pending'")->fetchColumn();
    $me = current_admin();
    $health = is_main_account($me ?: null) ? (int)db()->query("SELECT COUNT(*) FROM alerts WHERE state = 'firing'")->fetchColumn() : 0;
    return ['count' => $count, 'pending' => $pending, 'carts' => $carts, 'returns' => $returns, 'health' => $health, 'last' => $last ? ['id' => (int)$last['id'], 'code' => $last['code'], 'name' => $last['customer_name'], 'total' => (float)$last['total'], 'city' => $last['city']] : null];
}

/** CSV (opens in Excel with Arabic) of orders, filtered like the orders page. */
function export_orders(array $q): void {
    $where = []; $args = [];
    if (!empty($q['status']) && in_array($q['status'], ORDER_STATUSES, true)) { $where[] = 'status = ?'; $args[] = $q['status']; }
    else $where[] = "status <> 'awaiting_payment'";
    $st = db()->prepare('SELECT * FROM orders' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT 5000');
    $st->execute($args);
    $orders = $st->fetchAll();
    $items = [];
    if ($orders) {
        $ids = implode(',', array_map(fn($o) => (int)$o['id'], $orders));
        foreach (db()->query("SELECT * FROM order_items WHERE order_id IN ($ids)") as $it) $items[$it['order_id']][] = $it;
    }
    $statusAr = ['awaiting_payment' => 'مستني الدفع', 'pending' => 'جديد', 'confirmed' => 'متأكد', 'shipped' => 'مع الشحن', 'delivered' => 'اتسلّم', 'cancelled' => 'ملغي', 'returned' => 'مرتجع'];
    $payAr = ['cod' => 'عند الاستلام', 'card' => 'فيزا', 'vodafone' => 'فودافون كاش', 'instapay' => 'إنستاباي'];

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="homex-orders-' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel reads Arabic
    fputcsv($out, ['رقم الطلب', 'التاريخ', 'الحالة', 'اسم العميل', 'الموبايل', 'موبايل إضافي', 'المحافظة', 'العنوان', 'المنتجات', 'عدد القطع', 'قيمة المنتجات', 'الشحن', 'الإجمالي', 'المطلوب تحصيله', 'طريقة الدفع', 'ملاحظات']);
    foreach ($orders as $o) {
        $its = $items[$o['id']] ?? [];
        $collect = $o['payment_method'] === 'cod' ? (float)$o['total'] : 0; // what the courier collects
        fputcsv($out, [
            $o['code'], utc_to_cairo($o['created_at']), $statusAr[$o['status']] ?? $o['status'], $o['customer_name'], $o['phone'], $o['alt_phone'],
            $o['city'], $o['address'], implode(' + ', array_map(fn($i) => "{$i['name']} ×{$i['qty']}", $its)),
            array_sum(array_map(fn($i) => (int)$i['qty'], $its)), $o['subtotal'], $o['shipping_fee'], $o['total'], $collect,
            $payAr[$o['payment_method']] ?? $o['payment_method'], $o['notes'],
        ]);
    }
    fclose($out);
    exit;
}


/* ============================================================
   Activity log — who did what in the dashboard (owner-only view)
   ============================================================ */

const ACTIVITY_STATUS = [
    'awaiting_payment' => 'مستني الدفع', 'pending' => 'جديد', 'confirmed' => 'اتأكد', 'shipped' => 'اتشحن',
    'delivered' => 'اتسلّم', 'cancelled' => 'اتلغى', 'returned' => 'مرتجع',
];

const ACTIVITY_SETTING_LABELS = [
    'store_name' => 'اسم المتجر', 'logo' => 'اللوجو', 'top_bar_text' => 'شريط الإعلان', 'phone' => 'التليفون', 'whatsapp' => 'الواتساب',
    'email' => 'الإيميل', 'address' => 'العنوان', 'facebook' => 'فيسبوك', 'instagram' => 'إنستجرام', 'tiktok' => 'تيك توك',
    'shipping_fee' => 'مصاريف الشحن', 'free_shipping_over' => 'الشحن المجاني', 'pay_cod' => 'الدفع عند الاستلام',
    'hero_title' => 'عنوان الأقسام', 'hero_subtitle' => 'جملة الأقسام', 'brand_title' => 'عنوان بانر HOMEX', 'brand_subtitle' => 'جملة بانر HOMEX',
    'brand_banner_desktop' => 'بانر HOMEX على الكمبيوتر', 'brand_banner_mobile' => 'بانر HOMEX على الموبايل', 'footer_pages_title' => 'عنوان عمود الفوتر',
    'meta_pixel_id' => 'بيكسل فيسبوك', 'tiktok_pixel_id' => 'بيكسل تيك توك', 'ga4_id' => 'جوجل أناليتكس', 'google_verification' => 'تحقق جوجل',
    'pay_card_provider' => 'شركة الدفع بالكارت', 'pay_card_test' => 'وضع التجربة للدفع', 'notify_email' => 'إيميل تنبيه الطلبات',
];

function log_activity(?array $a, string $action, string $summary, string $entity = '', string $eid = ''): void {
    if (!$a) return;
    $at = (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d H:i:s');
    db()->prepare('INSERT INTO activity (admin_id, admin_name, action, summary, entity, entity_id, ip, created_at) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([(int)$a['id'], (string)$a['name'], $action, mb_substr($summary, 0, 600), $entity, $eid, (string)($_SERVER['REMOTE_ADDR'] ?? ''), $at]);
}

function act_row(string $sql, array $args) {
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st->fetch() ?: null;
}

/** Called by the router before an admin action runs: remembers who is acting and what the record looked like before. */
function activity_begin(string $route): void {
    $logged = ['POST login', 'POST logout', 'POST password'];
    if (!str_contains($route, ' admin/') && !in_array($route, $logged, true)) return;
    if (str_starts_with($route, 'GET ') && $route !== 'GET admin/orders-export') return;
    if (in_array($route, ['POST admin/upload'], true)) return;

    $a = current_admin();
    $b = str_starts_with($route, 'POST ') ? body() : $_GET;
    $before = null;
    switch ($route) {
        case 'POST admin/product':
        case 'POST admin/product-delete':
            $before = act_row('SELECT * FROM products WHERE id = ?', [(int)($b['id'] ?? 0)]); break;
        case 'POST admin/category':
        case 'POST admin/category-delete':
            $before = act_row('SELECT * FROM categories WHERE id = ?', [(string)($b['id'] ?? '')]); break;
        case 'POST admin/dealer':
        case 'POST admin/dealer-delete':
            $before = act_row('SELECT * FROM dealers WHERE id = ?', [(int)($b['id'] ?? 0)]); break;
        case 'POST admin/order-status':
            $before = act_row('SELECT id, code, status, customer_name FROM orders WHERE id = ?', [(int)($b['id'] ?? 0)]); break;
        case 'POST admin/expense':
        case 'POST admin/expense-delete':
            $before = act_row('SELECT * FROM expenses WHERE id = ?', [(int)($b['id'] ?? 0)]); break;
        case 'POST admin/admin':
        case 'POST admin/admin-delete':
            $before = act_row('SELECT id, name, username, role, active FROM admins WHERE id = ?', [(int)($b['id'] ?? 0)]); break;
        case 'POST admin/banner':
        case 'POST admin/banner-delete':
            $before = act_row('SELECT * FROM banners WHERE id = ?', [(int)($b['id'] ?? 0)]); break;
        case 'POST admin/page':
        case 'POST admin/page-delete':
            $before = act_row('SELECT * FROM pages WHERE slug = ?', [(string)($b['slug'] ?? '')]); break;
        case 'POST admin/settings':
            $before = all_settings(); break;
        case 'GET admin/orders-export':
            log_activity($a, 'orders.export', 'صدّر الطلبات Excel' . (!empty($b['status']) ? ' (' . (ACTIVITY_STATUS[$b['status']] ?? $b['status']) . ')' : ''), 'order');
            return;
    }
    $GLOBALS['activity_ctx'] = ['route' => $route, 'admin' => $a, 'body' => $b, 'before' => $before];
}

function fmt_money($v): string { return number_format((float)$v, 0, '.', ',') . ' ج.م'; }

function activity_after(array $ctx, $result): void {
    $r = $ctx['route']; $b = $ctx['body']; $old = $ctx['before'];
    $a = $ctx['admin'] ?: current_admin();
    $name = fn($v) => '«' . mb_substr(trim((string)$v), 0, 80) . '»';
    switch ($r) {
        case 'POST login': log_activity(current_admin(), 'auth.login', 'سجّل دخول'); return;
        case 'POST logout': log_activity($a, 'auth.logout', 'سجّل خروج'); return;
        case 'POST password': log_activity($a, 'auth.password', 'غيّر الباسورد بتاعه'); return;

        case 'POST admin/product':
            if ($old) {
                $ch = [];
                $pairs = ['price' => ['السعر', 'price', true], 'cost' => ['التكلفة', 'cost', true], 'stock' => ['المخزن', 'stock', false]];
                foreach ($pairs as $col => [$lbl, $key, $money]) {
                    $nv = $col === 'stock' ? (int)($b[$key] ?? 0) : num($b[$key] ?? 0);
                    if ((float)$old[$col] != (float)$nv) $ch[] = $lbl . ' ' . ($money ? fmt_money($old[$col]) : (int)$old[$col]) . ' ← ' . ($money ? fmt_money($nv) : $nv);
                }
                if (trim((string)$old['name']) !== str($b['name'] ?? '', 200)) $ch[] = 'الاسم كان ' . $name($old['name']);
                if ((string)$old['category_id'] !== (string)($b['category'] ?? '')) $ch[] = 'نقله لقسم تاني';
                $act = array_key_exists('active', $b) ? (!empty($b['active']) ? 1 : 0) : 1;
                if ((int)$old['active'] !== $act) $ch[] = $act ? 'أظهره في المتجر' : 'خفاه من المتجر';
                if ((int)$old['is_featured'] !== (!empty($b['isFeatured']) ? 1 : 0)) $ch[] = !empty($b['isFeatured']) ? 'حطه في البانر' : 'شاله من البانر';
                log_activity($a, 'product.update', 'عدّل المنتج ' . $name($b['name'] ?? '') . ($ch ? ' — ' . implode('، ', $ch) : ''), 'product', (string)$old['id']);
            } else {
                $nid = (string)db()->query('SELECT MAX(id) FROM products')->fetchColumn();
                log_activity($a, 'product.create', 'ضاف منتج جديد ' . $name($b['name'] ?? '') . ' بسعر ' . fmt_money($b['price'] ?? 0) . '، مخزن ' . (int)($b['stock'] ?? 0), 'product', $nid);
            }
            return;
        case 'POST admin/product-delete':
            if ($old) log_activity($a, 'product.delete', 'مسح المنتج ' . $name($old['name']), 'product', (string)$old['id']);
            return;

        case 'POST admin/category':
            log_activity($a, $old ? 'category.update' : 'category.create', $old
                ? 'عدّل القسم ' . $name($b['name'] ?? '') . (trim((string)$old['name']) !== trim((string)($b['name'] ?? '')) ? ' (كان ' . $name($old['name']) . ')' : '') . (((string)$old['image']) !== (string)($b['image'] ?? '') ? ' وغيّر صورته' : '')
                : 'ضاف قسم جديد ' . $name($b['name'] ?? ''), 'category', (string)($b['id'] ?? ''));
            return;
        case 'POST admin/category-delete':
            if ($old) log_activity($a, 'category.delete', 'مسح القسم ' . $name($old['name']), 'category', (string)$old['id']);
            return;
        case 'POST admin/categories-order': log_activity($a, 'category.order', 'غيّر ترتيب الأقسام', 'category'); return;

        case 'POST admin/dealer':
            log_activity($a, $old ? 'dealer.update' : 'dealer.create', ($old ? 'عدّل بيانات التاجر ' : 'ضاف تاجر جديد ') . $name($b['name'] ?? '') . ' — ' . str($b['governorate'] ?? '', 40), 'dealer', (string)($old['id'] ?? ''));
            return;
        case 'POST admin/dealer-delete':
            if ($old) log_activity($a, 'dealer.delete', 'مسح التاجر ' . $name($old['name']), 'dealer', (string)$old['id']);
            return;

        case 'POST admin/order-status':
            if ($old) {
                $to = (string)($b['status'] ?? '');
                log_activity($a, 'order.status', 'غيّر حالة الطلب ' . $old['code'] . ' (' . $old['customer_name'] . ') من «' . (ACTIVITY_STATUS[$old['status']] ?? $old['status']) . '» لـ «' . (ACTIVITY_STATUS[$to] ?? $to) . '»', 'order', (string)$old['id']);
            }
            return;

        case 'POST admin/expense':
            log_activity($a, $old ? 'expense.update' : 'expense.create', ($old ? 'عدّل مصروف ' : 'سجّل مصروف ') . $name(str($b['category'] ?? '', 60) ?: 'أخرى') . ' بمبلغ ' . fmt_money($b['amount'] ?? 0) . ($old && (float)$old['amount'] != num($b['amount'] ?? 0) ? ' (كان ' . fmt_money($old['amount']) . ')' : ''), 'expense', (string)($old['id'] ?? ''));
            return;
        case 'POST admin/expense-delete':
            if ($old) log_activity($a, 'expense.delete', 'مسح مصروف ' . $name($old['category']) . ' بمبلغ ' . fmt_money($old['amount']) . ' بتاريخ ' . $old['date'], 'expense', (string)$old['id']);
            return;

        case 'POST admin/settings':
            $after = all_settings(); $ch = [];
            foreach ($b as $k => $_) {
                if (!is_string($k) || !array_key_exists($k, $after) || !is_array($old) || ($old[$k] ?? null) === $after[$k]) continue;
                if (str_starts_with($k, 'page_') || str_ends_with($k, '_ready')) continue;
                $ch[] = ACTIVITY_SETTING_LABELS[$k] ?? (in_array($k, SECRET_SETTINGS, true) ? 'مفاتيح شركة الدفع' : $k);
            }
            $ch = array_values(array_unique($ch));
            if ($ch) log_activity($a, 'settings.update', 'عدّل إعدادات المتجر: ' . implode('، ', array_slice($ch, 0, 8)) . (count($ch) > 8 ? ' و' . (count($ch) - 8) . ' تانيين' : ''), 'settings');
            return;

        case 'POST admin/admin':
            $role = (($b['role'] ?? 'staff') === 'owner') ? 'مالك' : 'موظف';
            if ($old) {
                $ch = [];
                if ($old['role'] !== ((($b['role'] ?? 'staff') === 'owner') ? 'owner' : 'staff')) $ch[] = 'الصلاحية بقت ' . $role;
                if ((int)$old['active'] !== (!empty($b['active']) ? 1 : 0)) $ch[] = !empty($b['active']) ? 'فعّل الحساب' : 'وقّف الحساب';
                if ((string)($b['password'] ?? '') !== '') $ch[] = 'غيّر الباسورد';
                log_activity($a, 'user.update', 'عدّل حساب ' . $name($b['name'] ?? '') . ($ch ? ' — ' . implode('، ', $ch) : ''), 'user', (string)$old['id']);
            } else {
                log_activity($a, 'user.create', 'عمل حساب جديد ' . $name($b['name'] ?? '') . ' (' . $role . ')', 'user');
            }
            return;
        case 'POST admin/admin-delete':
            if ($old) log_activity($a, 'user.delete', 'مسح حساب ' . $name($old['name']), 'user', (string)$old['id']);
            return;

        case 'POST admin/banner':
            $label = trim((string)($b['title'] ?? '')) !== '' ? $name($b['title']) : '';
            if ($old && count($b) && array_key_exists('active', $b) && (int)$old['active'] !== (!empty($b['active']) ? 1 : 0) && $old['image'] === ($b['image'] ?? '')) {
                log_activity($a, 'banner.update', (!empty($b['active']) ? 'أظهر البانر ' : 'خفى البانر ') . $label, 'banner', (string)$old['id']);
            } else {
                log_activity($a, $old ? 'banner.update' : 'banner.create', ($old ? 'عدّل البانر ' : 'ضاف بانر جديد ') . $label, 'banner', (string)($old['id'] ?? ''));
            }
            return;
        case 'POST admin/banner-delete':
            if ($old) log_activity($a, 'banner.delete', 'مسح البانر ' . ($old['title'] !== '' ? $name($old['title']) : ''), 'banner', (string)$old['id']);
            return;
        case 'POST admin/banners-order': log_activity($a, 'banner.order', 'غيّر ترتيب البانرات', 'banner'); return;

        case 'POST admin/page':
            if ($old && (int)$old['in_footer'] !== (!array_key_exists('inFooter', $b) || !empty($b['inFooter']) ? 1 : 0) && $old['content'] === str($b['content'] ?? '', 30000)) {
                log_activity($a, 'page.update', (!empty($b['inFooter']) ? 'أظهر صفحة ' : 'خفى صفحة ') . $name($b['title'] ?? '') . ' في الفوتر', 'page', (string)$old['slug']);
            } else {
                log_activity($a, $old ? 'page.update' : 'page.create', ($old ? 'عدّل صفحة ' : 'ضاف صفحة جديدة ') . $name($b['title'] ?? ''), 'page', (string)($old['slug'] ?? ($b['slug'] ?? '')));
            }
            return;
        case 'POST admin/page-delete':
            if ($old) log_activity($a, 'page.delete', 'مسح صفحة ' . $name($old['title']), 'page', (string)$old['slug']);
            return;
        case 'POST admin/pages-order': log_activity($a, 'page.order', 'غيّر ترتيب صفحات الفوتر', 'page'); return;
    }
}

function activity_list(array $q): array {
    $where = []; $args = [];
    if (!empty($q['admin'])) { $where[] = 'admin_id = ?'; $args[] = (int)$q['admin']; }
    if (!empty($q['entity'])) { $where[] = 'entity = ?'; $args[] = str($q['entity'], 20); }
    if (isset($q['entity_id']) && $q['entity_id'] !== '') { $where[] = 'entity_id = ?'; $args[] = str($q['entity_id'], 40); }
    if (!empty($q['before'])) { $where[] = 'id < ?'; $args[] = (int)$q['before']; }
    if (!empty($q['q'])) { $where[] = 'summary LIKE ?'; $args[] = '%' . str($q['q'], 80) . '%'; }
    $limit = min(100, max(10, (int)($q['limit'] ?? 50)));
    $st = db()->prepare('SELECT id, admin_id, admin_name, action, summary, entity, entity_id, created_at FROM activity' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY id DESC LIMIT $limit");
    $st->execute($args);
    $rows = $st->fetchAll();
    $counts = db()->query("SELECT admin_id, COUNT(*) AS n, MAX(created_at) AS last FROM activity GROUP BY admin_id")->fetchAll();
    return ['items' => $rows, 'more' => count($rows) === $limit, 'perAdmin' => $counts];
}


/* ============================================================
   Customer side: order page link, confirmation email (SMTP), WhatsApp (Cloud API)
   ============================================================ */

function order_token(array $o): string {
    if (($o['token'] ?? '') !== '') return $o['token'];
    if (empty($o['id'])) return 'test';
    $t = bin2hex(random_bytes(8));
    db()->prepare('UPDATE orders SET token = ? WHERE id = ?')->execute([$t, $o['id']]);
    return $t;
}

function order_link(array $o, bool $absolute = true): string {
    return ($absolute ? site_base() : '') . '/o/' . rawurlencode($o['code']) . '?t=' . order_token($o);
}

/** Public order page data — needs the secret token from the confirmation link. */
/** A gift sent to a bride's address: the buyer sees that it goes to her, never the address or her phone */
function gift_safe(array $o): array {
    $toBride = !empty($o['registry_id']) && str_contains((string)$o['notes'], 'توصيل لعنوان العروسة');
    return $toBride ? ['address' => 'عنوان العروسة (محفوظ عندنا)', 'city' => 'محافظة العروسة', 'alt' => '']
                    : ['address' => (string)$o['address'], 'city' => (string)$o['city'], 'alt' => (string)($o['alt_phone'] ?? '')];
}

function order_view(string $code, string $t): array {
    $o = order_with_items(str($code, 30));
    if (!$o || $t === '' || !hash_equals(order_token($o), $t)) throw new ApiError('الطلب مش موجود', 404);
    return [
        'code' => $o['code'], 'status' => $o['status'], 'createdAt' => utc_to_cairo($o['created_at']),
        'name' => $o['customer_name'], 'phone' => $o['phone'], 'altPhone' => gift_safe($o)['alt'], 'email' => $o['email'] ?? '',
        'city' => gift_safe($o)['city'], 'address' => gift_safe($o)['address'], 'notes' => $o['notes'],
        'paymentMethod' => $o['payment_method'], 'paid' => ($o['payment_status'] ?? '') === 'paid',
        'subtotal' => (float)$o['subtotal'] + (float)($o['discount'] ?? 0), 'discount' => (float)($o['discount'] ?? 0), 'coupon' => $o['coupon_code'] ?? '',
        'courier' => $o['courier'] ?? '', 'tracking' => $o['tracking'] ?? '', 'trackingUrl' => tracking_url($o['courier'] ?? '', $o['tracking'] ?? ''),
        'shippingFee' => (float)$o['shipping_fee'], 'total' => (float)$o['total'],
        'reviewUrl' => $o['status'] === 'delivered' ? review_link($o) : '',
        'items' => array_map(fn($i) => ['name' => $i['name'], 'image' => $i['image'], 'price' => (float)$i['price'], 'qty' => (int)$i['qty']], $o['items']),
    ];
}

/* ---------- email ---------- */

function abs_url(string $u): string {
    if ($u === '') return '';
    if (str_starts_with($u, 'http')) return $u;
    return site_base() . $u;
}

function mail_from(): array {
    $p = payment_settings();
    $host = parse_url(site_base(), PHP_URL_HOST) ?: 'home-x.online';
    $addr = $p['smtp_user'] !== '' && filter_var($p['smtp_user'], FILTER_VALIDATE_EMAIL) ? $p['smtp_user'] : "no-reply@$host";
    return [$addr, get_setting('store_name', 'HOMEX') ?: 'HOMEX'];
}

/** Sends an email through the store's mailbox (SMTP) when it's set up, otherwise PHP mail(). Returns '' or the error. */
function send_mail(string $to, string $subject, string $html, string $text, string $replyTo = ''): string {
    $p = payment_settings();
    [$fromAddr, $fromName] = mail_from();
    $b = 'b' . bin2hex(random_bytes(8));
    $enc = fn($s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
    $headers = [
        'From: ' . $enc($fromName) . " <$fromAddr>",
        'MIME-Version: 1.0',
        "Content-Type: multipart/alternative; boundary=\"$b\"",
    ];
    if ($replyTo !== '') $headers[] = "Reply-To: $replyTo";
    $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
        . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$b--\r\n";

    if ($p['smtp_host'] !== '' && $p['smtp_user'] !== '' && $p['smtp_pass'] !== '') {
        return smtp_send($p['smtp_host'], (int)($p['smtp_port'] ?: 465), $p['smtp_user'], $p['smtp_pass'], $fromAddr, $to,
            array_merge(["To: $to", 'Subject: ' . $enc($subject), 'Date: ' . date('r'), 'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . (explode('@', $fromAddr)[1] ?? 'home-x.online') . '>'], $headers), $body);
    }
    if (!function_exists('mail')) return 'خدمة الإيميل مش متاحة على السيرفر';
    return @mail($to, $enc($subject), $body, implode("\r\n", $headers)) ? '' : 'السيرفر رفض يبعت الإيميل';
}

function smtp_send(string $host, int $port, string $user, string $pass, string $from, string $to, array $headers, string $body): string {
    $ssl = $port === 465;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $fp = @stream_socket_client(($ssl ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return "مقدرناش نتصل بسيرفر الإيميل ($errstr)";
    stream_set_timeout($fp, 15);
    $read = function () use ($fp) { $out = ''; while (($l = fgets($fp, 515)) !== false) { $out .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $out; };
    $cmd = function (string $c, array $ok) use ($fp, $read) { fwrite($fp, $c . "\r\n"); $r = $read(); if (!in_array((int)substr($r, 0, 3), $ok, true)) throw new RuntimeException(trim($r)); return $r; };
    try {
        $r = $read(); if ((int)substr($r, 0, 3) !== 220) throw new RuntimeException(trim($r));
        $me = parse_url(site_base(), PHP_URL_HOST) ?: 'localhost';
        $cmd("EHLO $me", [250]);
        if (!$ssl) {
            $cmd('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('TLS failed');
            $cmd("EHLO $me", [250]);
        }
        $cmd('AUTH LOGIN', [334]);
        $cmd(base64_encode($user), [334]);
        try { $cmd(base64_encode($pass), [235]); } catch (RuntimeException $e) { throw new RuntimeException('AUTH: الإيميل أو الباسورد بتاع صندوق البريد غلط'); }
        $cmd("MAIL FROM:<$from>", [250]);
        $cmd("RCPT TO:<$to>", [250, 251]);
        $cmd('DATA', [354]);
        $data = implode("\r\n", $headers) . "\r\n\r\n" . preg_replace('/^\./m', '..', $body);
        $cmd($data . "\r\n.", [250]);
        $cmd('QUIT', [221]);
        fclose($fp);
        return '';
    } catch (Throwable $e) {
        @fclose($fp);
        $m = $e->getMessage();
        return str_starts_with($m, 'AUTH:') ? substr($m, 6) : 'سيرفر الإيميل رفض الرسالة: ' . mb_substr($m, 0, 120);
    }
}

function money_ar($v): string { return number_format((float)$v, 0, '.', ',') . ' ج.م'; }

function order_email_html(array $o): array {
    $store = get_setting('store_name', 'HOMEX') ?: 'HOMEX';
    $logo = get_setting('logo', '') ?: '/logo.png';
    $link = order_link($o);
    $pay = ['cod' => 'الدفع عند الاستلام', 'card' => 'فيزا / ماستركارد' . (($o['payment_status'] ?? '') === 'paid' ? ' (مدفوع)' : '')][$o['payment_method']] ?? $o['payment_method'];
    $first = explode(' ', trim($o['customer_name']))[0] ?? '';
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $rows = '';
    foreach ($o['items'] as $i) {
        $img = $i['image'] !== '' ? abs_url($i['image'] . (str_starts_with($i['image'], '/api/?r=img') ? '&s=1' : '')) : '';
        $rows .= '<tr><td style="padding:12px 0;border-bottom:1px solid #eceef1;width:64px">'
            . ($img ? '<img src="' . $h($img) . '" width="56" height="56" style="border-radius:8px;object-fit:cover;display:block;border:1px solid #eceef1" alt="">' : '')
            . '</td><td style="padding:12px 12px;border-bottom:1px solid #eceef1;font-size:15px;color:#1c1f24"><b>' . $h($i['name']) . '</b><br><span style="color:#6b7280;font-size:13px">الكمية: ' . (int)$i['qty'] . '</span></td>'
            . '<td style="padding:12px 0;border-bottom:1px solid #eceef1;font-size:15px;color:#1c1f24;white-space:nowrap;text-align:left"><b>' . money_ar($i['price'] * $i['qty']) . '</b></td></tr>';
    }
    $paidLine = ($o['payment_status'] ?? '') === 'paid'
        ? '<tr><td style="color:#0e9f6e;padding:4px 0">اتدفع</td><td style="color:#0e9f6e;text-align:left;padding:4px 0">' . money_ar($o['total']) . '</td></tr>'
        : '<tr><td style="color:#6b7280;padding:4px 0">هتدفع عند الاستلام</td><td style="color:#6b7280;text-align:left;padding:4px 0">' . money_ar($o['total']) . '</td></tr>';
    $contact = array_filter([get_setting('phone', ''), get_setting('whatsapp', '') ? 'واتساب ' . get_setting('whatsapp', '') : '']);
    $html = '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
        . '<body style="margin:0;background:#f3f4f6;font-family:Tahoma,Arial,sans-serif;direction:rtl;text-align:right">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f6;padding:24px 12px"><tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:14px;overflow:hidden">'
        . '<tr><td style="background:#1c1f24;padding:22px 28px"><table width="100%" role="presentation"><tr><td><img src="' . $h(abs_url($logo)) . '" height="34" alt="' . $h($store) . '" style="display:block;height:34px"></td>'
        . '<td style="text-align:left;color:#9ca3af;font-size:13px">طلب رقم<br><b style="color:#fff;font-size:15px">' . $h($o['code']) . '</b></td></tr></table></td></tr>'
        . '<tr><td style="padding:28px">'
        . '<h1 style="margin:0 0 8px;font-size:22px;color:#1c1f24">شكراً يا ' . $h($first) . '، طلبك وصلنا ✅</h1>'
        . '<p style="margin:0 0 20px;color:#4b5563;font-size:15px;line-height:1.8">بنجهّز طلبك دلوقتي، وفريقنا هيكلمك على <b dir="ltr">' . $h($o['phone']) . '</b> يأكد معاك قبل الشحن.</p>'
        . '<a href="' . $h($link) . '" style="display:inline-block;background:#f47a20;color:#fff;text-decoration:none;font-weight:bold;padding:13px 26px;border-radius:10px;font-size:15px">عرض الطلب</a>'
        . '<h2 style="margin:30px 0 4px;font-size:17px;color:#1c1f24">ملخص الطلب</h2>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $rows . '</table>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:12px;font-size:15px;color:#1c1f24">'
        . '<tr><td style="color:#6b7280;padding:4px 0">المنتجات</td><td style="text-align:left;padding:4px 0">' . money_ar((float)$o['subtotal'] + (float)($o['discount'] ?? 0)) . '</td></tr>'
        . ((float)($o['discount'] ?? 0) > 0 ? '<tr><td style="color:#0e9f6e;padding:4px 0">خصم' . (($o['coupon_code'] ?? '') !== '' ? ' (' . $h($o['coupon_code']) . ')' : '') . '</td><td style="color:#0e9f6e;text-align:left;padding:4px 0">- ' . money_ar($o['discount']) . '</td></tr>' : '')
        . '<tr><td style="color:#6b7280;padding:4px 0">الشحن</td><td style="text-align:left;padding:4px 0">' . money_ar($o['shipping_fee']) . '</td></tr>'
        . '<tr><td style="padding:10px 0;border-top:1px solid #eceef1;font-size:17px"><b>الإجمالي</b></td><td style="padding:10px 0;border-top:1px solid #eceef1;text-align:left;font-size:19px"><b>' . money_ar($o['total']) . '</b></td></tr>'
        . $paidLine . '</table>'
        . '<h2 style="margin:28px 0 10px;font-size:17px;color:#1c1f24">بيانات التوصيل</h2>'
        . '<p style="margin:0;color:#374151;font-size:15px;line-height:1.9">' . $h($o['customer_name']) . '<br>' . $h(gift_safe($o)['address']) . '<br>' . $h(gift_safe($o)['city']) . '، مصر<br><span dir="ltr">' . $h($o['phone']) . '</span></p>'
        . '<h2 style="margin:22px 0 6px;font-size:17px;color:#1c1f24">طريقة الدفع</h2><p style="margin:0;color:#374151;font-size:15px">' . $h($pay) . '</p>'
        . '</td></tr>'
        . '<tr><td style="background:#f9fafb;padding:18px 28px;color:#6b7280;font-size:13px;line-height:1.8;border-top:1px solid #eceef1">'
        . 'عندك سؤال عن طلبك؟ رد على الإيميل ده' . ($contact ? ' أو كلمنا: <span dir="ltr">' . $h(implode(' · ', $contact)) . '</span>' : '') . '<br>'
        . '<a href="' . $h(site_base()) . '" style="color:#c4580a">' . $h($store) . '</a></td></tr>'
        . '</table></td></tr></table></body></html>';
    $text = "شكراً يا {$first}، طلبك {$o['code']} وصلنا.\n\n" . implode("\n", array_map(fn($i) => "- {$i['name']} × {$i['qty']}", $o['items']))
        . "\n\nالإجمالي: " . money_ar($o['total']) . "\nالدفع: $pay\nالعنوان: " . gift_safe($o)['address'] . '، ' . gift_safe($o)['city'] . "\n\nتابع طلبك: $link\n";
    return [$html, $text];
}

/* ---------- WhatsApp Business (Cloud API) ---------- */

function wa_cloud_send(string $toPhone, array $params, ?array $cfg = null): string {
    $p = $cfg ?? payment_settings();
    if ($p['wa_cloud_phone_id'] === '' || $p['wa_cloud_token'] === '') return 'بيانات واتساب بيزنس ناقصة';
    $to = wa_intl($toPhone);
    $payload = [
        'messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template',
        'template' => [
            'name' => $p['wa_cloud_template'] ?: 'order_confirmation',
            'language' => ['code' => $p['wa_cloud_lang'] ?: 'ar'],
            'components' => [['type' => 'body', 'parameters' => array_map(fn($v) => ['type' => 'text', 'text' => mb_substr((string)$v, 0, 300)], $params)]],
        ],
    ];
    $ch = curl_init('https://graph.facebook.com/v21.0/' . rawurlencode($p['wa_cloud_phone_id']) . '/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $p['wa_cloud_token'], 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
    $res = json_decode((string)curl_exec($ch), true);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($err !== '') return 'مقدرناش نوصل لواتساب: ' . $err;
    if ($code >= 400 || !empty($res['error'])) return 'واتساب رفض الرسالة: ' . mb_substr((string)($res['error']['error_data']['details'] ?? $res['error']['message'] ?? "HTTP $code"), 0, 200);
    return '';
}

function wa_order_params(array $o): array {
    $first = explode(' ', trim($o['customer_name']))[0] ?? '';
    return [$first, $o['code'], money_ar($o['total']), order_link($o)];
}

/** Confirmation to the customer (email + WhatsApp). Runs after the response is sent; failures are only logged. */
function notify_customer(string $code): void {
    register_shutdown_function(function () use ($code) {
        if (function_exists('litespeed_finish_request')) @litespeed_finish_request();
        elseif (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        try {
            $o = order_with_items($code);
            if (!$o) return;
            $p = payment_settings();
            if (($o['email'] ?? '') !== '' && $p['customer_email_on'] !== '0') {
                [$html, $text] = order_email_html($o);
                $e = send_mail($o['email'], 'تم استلام طلبك ' . $o['code'] . ' — ' . (get_setting('store_name', 'HOMEX') ?: 'HOMEX'), $html, $text, $p['notify_email'] ?: get_setting('email', ''));
                if ($e !== '') error_log("[homex mail] {$o['code']}: $e");
            }
            if ($p['wa_cloud_on'] === '1') {
                $e = wa_cloud_send($o['phone'], wa_order_params($o));
                if ($e !== '') error_log("[homex wa-cloud] {$o['code']}: $e");
            }
            $e = meta_capi_purchase($o);
            if ($e !== '') error_log("[homex capi] {$o['code']}: $e");
        } catch (Throwable $e) {
            error_log('[homex notify-customer] ' . $e->getMessage());
        }
    });
}

/* ---------- dashboard test buttons ---------- */

function test_email(array $b): array {
    $to = strtolower(str($b['to'] ?? '', 120));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new ApiError('اكتب إيميل صحيح للتجربة');
    $demo = ['code' => 'HX-TEST', 'token' => 'test', 'customer_name' => 'عميل تجربة', 'phone' => '01000000000', 'city' => 'القاهرة', 'address' => 'عنوان تجربة',
        'payment_method' => 'cod', 'payment_status' => 'unpaid', 'subtotal' => 1250, 'shipping_fee' => 60, 'total' => 1310,
        'items' => [['name' => 'غلاية كهربائية (تجربة)', 'image' => '', 'price' => 1250, 'qty' => 1]], 'id' => 0];
    [$html, $text] = order_email_html($demo);
    $e = send_mail($to, 'تجربة إيميل تأكيد الطلب — ' . (get_setting('store_name', 'HOMEX') ?: 'HOMEX'), $html, $text);
    if ($e !== '') throw new ApiError($e);
    return ['sent' => true];
}

function test_wa_cloud(array $b): array {
    $to = (string)($b['to'] ?? '');
    if (!preg_match('/^\d{10,15}$/', wa_intl($to))) throw new ApiError('اكتب رقم موبايل صحيح للتجربة');
    $e = wa_cloud_send($to, ['عميل', 'HX-TEST', money_ar(1310), site_base()]);
    if ($e !== '') throw new ApiError($e);
    return ['sent' => true];
}


/* ============================================================
   Inventory & point of sale (sales made outside the website)
   ============================================================ */

const STOCK_REASONS = [
    'opening' => 'رصيد أول المدة', 'edit' => 'تعديل من شاشة المنتج', 'web_order' => 'طلب من الموقع', 'pos_sale' => 'بيع من الكاشير',
    'cancel' => 'إلغاء طلب', 'return' => 'مرتجع', 'delete' => 'مسح طلب', 'reopen' => 'إعادة فتح طلب', 'restock' => 'استلام بضاعة', 'damaged' => 'تالف / هالك',
    'out' => 'صرف (هدية/عينة/استخدام)', 'count' => 'تسوية جرد',
];
const POS_PAYMENTS = ['cash' => 'كاش', 'card' => 'فيزا / ماكينة', 'wallet' => 'محفظة (فودافون كاش...)', 'instapay' => 'إنستاباي', 'credit' => 'آجل'];
const POS_CHANNELS = ['shop' => 'المحل / المعرض', 'dealer' => 'تاجر جملة', 'facebook' => 'فيسبوك / إنستجرام', 'whatsapp' => 'واتساب', 'phone' => 'تليفون', 'other' => 'أخرى'];

function cairo_now(): string { return (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d H:i:s'); }

function stock_move(int $pid, string $name, int $change, int $after, string $reason, string $note = '', string $ref = '', ?string $by = null): void {
    if ($change === 0) return;
    db()->prepare('INSERT INTO stock_moves (product_id, product_name, change, stock_after, reason, note, ref, admin_name, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$pid, $name, $change, max(0, $after), $reason, mb_substr($note, 0, 200), $ref, $by ?? actor_name(), cairo_now()]);
}

/** Cashier sale: deducts stock right away and books the sale as a delivered (paid) order, so it shows in the accounts. */
function pos_sale(array $b): array {
    $items = (array)($b['items'] ?? []);
    if (!$items) throw new ApiError('ضيف منتجات للفاتورة الأول');
    if (count($items) > 100) throw new ApiError('الفاتورة فيها منتجات كتير');
    $pay = (string)($b['paymentMethod'] ?? 'cash');
    if (!isset(POS_PAYMENTS[$pay])) $pay = 'cash';
    $channel = (string)($b['channel'] ?? 'shop');
    if (!isset(POS_CHANNELS[$channel])) $channel = 'shop';
    $name = str($b['customerName'] ?? '', 100) ?: 'عميل ' . POS_CHANNELS[$channel];
    $phone = preg_replace('/\D/', '', (string)($b['customerPhone'] ?? ''));
    $phone = mb_substr($phone, 0, 15);
    $note = str($b['note'] ?? '', 300);
    $discount = max(0, num($b['discount'] ?? 0));
    $by = current_admin()['name'] ?? '';

    $db = db();
    $db->beginTransaction();
    try {
        $sub = 0; $cost = 0; $lines = [];
        $get = $db->prepare('SELECT * FROM products WHERE id = ?');
        $merged = [];
        foreach ($items as $it) {
            $pid = (int)($it['productId'] ?? 0);
            $qty = (int)($it['qty'] ?? 0);
            if ($qty < 1 || $qty > 9999) throw new ApiError('الكمية لازم تكون رقم صحيح');
            $price = isset($it['price']) ? num($it['price']) : null;
            if ($price !== null && $price < 0) throw new ApiError('السعر مش صحيح');
            if (isset($merged[$pid])) { $merged[$pid]['qty'] += $qty; continue; }
            $merged[$pid] = ['qty' => $qty, 'price' => $price];
        }
        foreach ($merged as $pid => $m) {
            $get->execute([$pid]);
            $p = $get->fetch();
            if (!$p) throw new ApiError('في منتج في الفاتورة مش موجود، حدّث الصفحة');
            if ((int)$p['stock'] < $m['qty']) throw new ApiError("المخزن فيه {$p['stock']} بس من «{$p['name']}»");
            $price = $m['price'] ?? (float)$p['price'];
            $sub += $price * $m['qty'];
            $cost += (float)$p['cost'] * $m['qty'];
            $lines[] = [$p, $m['qty'], $price];
        }
        if ($discount > $sub) throw new ApiError('الخصم أكبر من قيمة الفاتورة');
        $total = $sub - $discount;
        $code = 'POS' . date('ymd') . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
        $now = gmdate('Y-m-d H:i:s');   // orders are stored in UTC like web orders
        // subtotal is stored after discount so profit reports stay right
        $db->prepare("INSERT INTO orders (code, customer_name, phone, alt_phone, city, address, notes, payment_method, subtotal, shipping_fee, total, cost_total, status, email, token, source, channel, discount, created_by, payment_status, created_at, updated_at)
                      VALUES (?,?,?,?,?,?,?,?,?,0,?,?,'delivered','',?, 'pos', ?, ?, ?, ?, ?, ?)")
            ->execute([$code, $name, $phone, '', '', '', $note, $pay, $total, $total, $cost, bin2hex(random_bytes(8)), $channel, $discount, $by, $pay === 'credit' ? 'unpaid' : 'paid', $now, $now]);
        $oid = (int)$db->lastInsertId();
        $ins = $db->prepare('INSERT INTO order_items (order_id, product_id, name, image, price, cost, qty) VALUES (?,?,?,?,?,?,?)');
        $dec = $db->prepare('UPDATE products SET stock = stock - ? WHERE id = ?');
        foreach ($lines as [$p, $qty, $price]) {
            $ins->execute([$oid, $p['id'], $p['name'], $p['image'], $price, $p['cost'], $qty]);
            $dec->execute([$qty, $p['id']]);
            stock_move((int)$p['id'], $p['name'], -$qty, (int)$p['stock'] - $qty, 'pos_sale', '', $code, $by);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    log_activity(current_admin(), 'pos.sale', 'باع من الكاشير فاتورة ' . $code . ' بـ ' . fmt_money($total) . ' (' . POS_PAYMENTS[$pay] . ' — ' . POS_CHANNELS[$channel] . ') — ' . implode('، ', array_map(fn($l) => $l[0]['name'] . ' × ' . $l[1], $lines)), 'order', (string)$oid);
    return pos_receipt($code);
}

function utc_to_cairo(string $utc): string {
    if ($utc === '') return '';
    try { return (new DateTime($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Africa/Cairo'))->format('Y-m-d H:i'); }
    catch (Throwable $e) { return $utc; }
}

function pos_receipt(string $code): array {
    $o = order_with_items($code);
    if (!$o) throw new ApiError('الفاتورة مش موجودة', 404);
    return [
        'id' => (int)$o['id'], 'code' => $o['code'], 'createdAt' => utc_to_cairo($o['created_at']), 'cashier' => $o['created_by'] ?? '',
        'customerName' => $o['customer_name'], 'customerPhone' => $o['phone'], 'note' => $o['notes'],
        'paymentMethod' => $o['payment_method'], 'paymentLabel' => POS_PAYMENTS[$o['payment_method']] ?? $o['payment_method'],
        'channel' => $o['channel'] ?? '', 'channelLabel' => POS_CHANNELS[$o['channel'] ?? ''] ?? '',
        'discount' => (float)($o['discount'] ?? 0), 'subtotal' => (float)$o['subtotal'] + (float)($o['discount'] ?? 0), 'total' => (float)$o['total'],
        'status' => $o['status'],
        'items' => array_map(fn($i) => ['name' => $i['name'], 'qty' => (int)$i['qty'], 'price' => (float)$i['price']], $o['items']),
    ];
}

/** Cashier screen footer: today's (or a given day's) sales from the cashier. */
function pos_day(array $q): array {
    $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($q['date'] ?? '')) ? $q['date'] : substr(cairo_now(), 0, 10);
    $tz = new DateTimeZone('Africa/Cairo');
    $from = (new DateTime("$day 00:00:00", $tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $to = (new DateTime("$day 23:59:59", $tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $st = db()->prepare("SELECT id, code, customer_name, payment_method, channel, total, status, created_by, created_at FROM orders WHERE source = 'pos' AND created_at BETWEEN ? AND ? ORDER BY id DESC");
    $st->execute([$from, $to]);
    $rows = $st->fetchAll();
    foreach ($rows as &$row) $row['created_at'] = utc_to_cairo($row['created_at']);
    unset($row);
    $by = []; $total = 0; $count = 0;
    foreach ($rows as $r) {
        if (in_array($r['status'], ['cancelled', 'returned'], true)) continue;
        $by[$r['payment_method']] = ($by[$r['payment_method']] ?? 0) + (float)$r['total'];
        $total += (float)$r['total']; $count++;
    }
    return ['date' => $day, 'count' => $count, 'total' => $total, 'byPayment' => $by, 'sales' => $rows, 'payments' => POS_PAYMENTS, 'channels' => POS_CHANNELS];
}

function pos_void(array $b): array {
    $o = act_row("SELECT id, code, status FROM orders WHERE id = ? AND source = 'pos'", [(int)($b['id'] ?? 0)]);
    if (!$o) throw new ApiError('الفاتورة مش موجودة', 404);
    if (in_array($o['status'], ['cancelled', 'returned'], true)) throw new ApiError('الفاتورة دي اترجعت قبل كده');
    set_order_status(['id' => (int)$o['id'], 'status' => 'returned']);
    log_activity(current_admin(), 'pos.return', 'رجّع فاتورة الكاشير ' . $o['code'] . ' والكمية رجعت المخزن', 'order', (string)$o['id']);
    return pos_day([]);
}

/** Manual stock changes: goods received, damaged, given out, or a stock-count correction. */
function stock_adjust(array $b): array {
    $p = act_row('SELECT id, name, stock FROM products WHERE id = ?', [(int)($b['productId'] ?? 0)]);
    if (!$p) throw new ApiError('المنتج مش موجود', 404);
    $mode = (string)($b['mode'] ?? '');
    $qty = (int)($b['qty'] ?? -1);
    if ($qty < 0 || $qty > 100000) throw new ApiError('اكتب كمية صحيحة');
    $note = str($b['note'] ?? '', 200);
    $old = (int)$p['stock'];
    switch ($mode) {
        case 'restock': if ($qty < 1) throw new ApiError('اكتب الكمية اللي وصلت'); $new = $old + $qty; break;
        case 'damaged':
        case 'out':
            if ($qty < 1) throw new ApiError('اكتب الكمية');
            if ($qty > $old) throw new ApiError("المخزن فيه $old بس");
            $new = $old - $qty; break;
        case 'count': $new = $qty; break;
        default: throw new ApiError('نوع الحركة مش معروف');
    }
    if ($new === $old) return ['stock' => $old];
    db()->prepare("UPDATE products SET stock = ?, updated_at = datetime('now') WHERE id = ?")->execute([$new, $p['id']]);
    stock_move((int)$p['id'], $p['name'], $new - $old, $new, $mode, $note);
    log_activity(current_admin(), 'stock.' . $mode, STOCK_REASONS[$mode] . ' — «' . $p['name'] . '» ' . ($new > $old ? '+' : '') . ($new - $old) . " (المخزن $old ← $new)" . ($note ? " — $note" : ''), 'product', (string)$p['id']);
    return ['stock' => $new];
}

function stock_moves_list(array $q): array {
    $where = []; $args = [];
    if (!empty($q['product'])) { $where[] = 'product_id = ?'; $args[] = (int)$q['product']; }
    if (!empty($q['before'])) { $where[] = 'id < ?'; $args[] = (int)$q['before']; }
    $st = db()->prepare('SELECT * FROM stock_moves' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT 80');
    $st->execute($args);
    return ['moves' => $st->fetchAll(), 'reasons' => STOCK_REASONS];
}


/** Find cashier invoices by number, customer name or phone (any date) — for reprinting. */
function pos_search(array $q): array {
    $t = str($q['q'] ?? '', 60);
    $sql = "SELECT id, code, customer_name, phone, payment_method, channel, total, status, created_by, created_at FROM orders WHERE source = 'pos'";
    $args = [];
    if ($t !== '') { $sql .= ' AND (code LIKE ? OR customer_name LIKE ? OR phone LIKE ?)'; $like = "%$t%"; $args = [$like, $like, $like]; }
    $st = db()->prepare($sql . ' ORDER BY id DESC LIMIT 40');
    $st->execute($args);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) $r['created_at'] = utc_to_cairo($r['created_at']);
    return ['sales' => $rows, 'payments' => POS_PAYMENTS, 'channels' => POS_CHANNELS];
}

/** Gives products without a barcode an in-store EAN-13 (prefix 2 = for internal use), so labels can be printed. */
function auto_skus(array $b): array {
    $ids = array_map('intval', (array)($b['ids'] ?? []));
    $st = db()->prepare("UPDATE products SET sku = ? WHERE id = ? AND sku = ''");
    foreach ($ids as $id) {
        $base = '20' . str_pad((string)$id, 10, '0', STR_PAD_LEFT);   // 12 digits
        $sum = 0;
        for ($i = 0; $i < 12; $i++) $sum += (int)$base[$i] * ($i % 2 ? 3 : 1);
        $code = $base . ((10 - $sum % 10) % 10);
        if (act_row('SELECT id FROM products WHERE sku = ? AND id <> ?', [$code, $id])) continue;
        $st->execute([$code, $id]);
    }
    return admin_products();
}


/** Permanently removes an order (owner only). Items still counted as sold go back to stock first. */
function delete_order(array $b): array {
    $o = act_row('SELECT * FROM orders WHERE id = ?', [(int)($b['id'] ?? 0)]);
    if (!$o) throw new ApiError('الطلب مش موجود', 404);
    $db = db();
    $db->beginTransaction();
    try {
        if (!in_array($o['status'], ['cancelled', 'returned'], true)) {
            $items = $db->prepare('SELECT oi.product_id, oi.name, SUM(oi.qty) q FROM order_items oi WHERE oi.order_id = ? GROUP BY oi.product_id');
            $items->execute([$o['id']]);
            $up = $db->prepare('UPDATE products SET stock = stock + ? WHERE id = ?');
            foreach ($items->fetchAll() as $m) {
                $up->execute([(int)$m['q'], (int)$m['product_id']]);
                $after = (int)(act_row('SELECT stock FROM products WHERE id = ?', [(int)$m['product_id']])['stock'] ?? 0);
                if ($m['product_id']) stock_move((int)$m['product_id'], (string)$m['name'], (int)$m['q'], $after, 'delete', '', $o['code']);
            }
        }
        $db->prepare('DELETE FROM order_items WHERE order_id = ?')->execute([$o['id']]);
        $db->prepare('DELETE FROM orders WHERE id = ?')->execute([$o['id']]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    log_activity(current_admin(), 'order.delete', 'مسح الطلب ' . $o['code'] . ' (' . $o['customer_name'] . ' — ' . fmt_money($o['total']) . ')' . (!in_array($o['status'], ['cancelled', 'returned'], true) ? ' والكمية رجعت المخزن' : ''), 'order', (string)$o['id']);
    return ['deleted' => (int)$o['id']];
}


/** SQLite modifier that shifts a UTC timestamp to Egypt time, e.g. '+120 minutes' (follows summer time). */
function tz_mod(): string {
    $m = intdiv((new DateTime('now', new DateTimeZone('Africa/Cairo')))->getOffset(), 60);
    return ($m >= 0 ? '+' : '') . $m . ' minutes';
}


/**
 * Stops bots and pranksters from flooding fake orders (each order reserves stock):
 * hidden honeypot field, max 4 orders / 10 min and 12 / day per IP, max 3 / day per phone.
 */
function order_guard(array $b): void {
    if (trim((string)($b['website'] ?? '')) !== '') throw new ApiError('حصل خطأ، جرّب تاني', 400);   // honeypot: real people never fill it
    $db = db();
    $ip = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
    $now = time();
    $db->prepare('DELETE FROM order_attempts WHERE at < ?')->execute([$now - 86400]);
    $q = fn(string $sql, array $a) => (function () use ($db, $sql, $a) { $st = $db->prepare($sql); $st->execute($a); return (int)$st->fetchColumn(); })();
    try { $phone = preg_replace('/\D/', '', egypt_mobile((string)($b['customer']['phone'] ?? ''))); } catch (Throwable $e) { $phone = ''; }
    if ($q('SELECT COUNT(*) FROM order_attempts WHERE ip = ? AND at > ?', [$ip, $now - 600]) >= 4
        || $q('SELECT COUNT(*) FROM order_attempts WHERE ip = ? AND at > ?', [$ip, $now - 86400]) >= 12
        || ($phone !== '' && $q('SELECT COUNT(*) FROM order_attempts WHERE phone = ? AND at > ?', [$phone, $now - 86400]) >= 3)) {
        throw new ApiError('عملت طلبات كتير في وقت قصير. لو محتاج تطلب تاني كلمنا على الواتساب.', 429);
    }
}

/** Counted only for orders that went through, so a customer fixing typos is never blocked. */
function order_guard_record(string $phone): void {
    db()->prepare('INSERT INTO order_attempts (ip, phone, at) VALUES (?, ?, ?)')
        ->execute([(string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? ''), preg_replace('/\D/', '', $phone), time()]);
}


/* ============================================================
   Product pages for crawlers & link previews (WhatsApp/Facebook don't run JS)
   ============================================================ */

function product_url(array $p): string {
    return site_base() . '/product/' . (int)$p['id'] . (($p['slug'] ?? '') !== '' ? '-' . $p['slug'] : '');
}

/** index.html with the product's title, description, image, canonical and schema.org Product data baked in. */
function render_product_html(int $id): void {
    $html = (string)@file_get_contents(dirname(__DIR__) . '/index.html');
    $p = act_row('SELECT * FROM products WHERE id = ? AND active = 1', [$id]);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    if (!$p || $html === '') { http_response_code($p ? 200 : 404); echo $html; return; }
    $store = get_setting('store_name', 'HOMEX') ?: 'HOMEX';
    $base = site_base();
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $url = product_url($p);
    $code = (string)($p['sku'] ?? '');
    $brand = $p['brand'] ?: $store;
    $price = (float)$p['price'];
    $inStock = (int)$p['stock'] > 0;
    $gallery = array_values(array_unique(array_filter(array_map('abs_url', array_merge([(string)$p['image']], json_decode((string)$p['gallery'], true) ?: [])))));
    $img = $gallery[0] ?? $base . '/og.png';
    $specs = json_decode((string)$p['specs'], true) ?: [];
    $features = json_decode((string)$p['features'], true) ?: [];
    $options = json_decode((string)($p['options'] ?? '[]'), true) ?: [];
    $cat = $p['category_id'] ? act_row('SELECT id, name FROM categories WHERE id = ?', [$p['category_id']]) : null;
    // price range when options change the price
    $lo = $hi = $price;
    foreach ($options as $g) {
        $adds = array_map(fn($v) => (float)($v['price'] ?? 0), $g['values']);
        if ($adds) { $lo += min($adds); $hi += max($adds); }
    }

    $descText = trim(preg_replace('/\s+/u', ' ', (string)$p['description']));
    $metaDesc = $p['name'] . ($code !== '' ? " موديل {$code}" : '') . ' بسعر ' . number_format($price) . ' ج.م من ' . $store . '. ' . ($descText !== '' ? $descText . ' ' : '') . 'شحن لكل محافظات مصر والدفع عند الاستلام.';
    $metaDesc = mb_substr($metaDesc, 0, 160);
    $title = $p['name'] . ($code !== '' ? " ({$code})" : '') . ' بسعر ' . number_format($price) . ' ج.م | ' . $store;
    $reviews = act_row("SELECT COUNT(*) n, AVG(rating) a FROM reviews WHERE product_id = ? AND status = 'approved'", [$id]) ?: ['n' => 0, 'a' => null];

    $offer = ['@type' => 'Offer', 'url' => $url, 'priceCurrency' => 'EGP', 'price' => (string)$price,
        'availability' => $inStock ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
        'itemCondition' => 'https://schema.org/NewCondition', 'seller' => ['@type' => 'Organization', 'name' => $store, 'url' => $base . '/'],
        'areaServed' => ['@type' => 'Country', 'name' => 'Egypt']];
    if ($hi > $lo) $offer = ['@type' => 'AggregateOffer', 'url' => $url, 'priceCurrency' => 'EGP', 'lowPrice' => (string)$lo, 'highPrice' => (string)$hi,
        'offerCount' => array_product(array_map(fn($g) => count($g['values']), $options)), 'availability' => $offer['availability'], 'seller' => $offer['seller']];
    $ld = ['@context' => 'https://schema.org', '@type' => 'Product', '@id' => $url . '#product', 'name' => $p['name'], 'url' => $url, 'image' => $gallery ?: [$img],
        'description' => $descText !== '' ? $descText : $p['name'], 'brand' => ['@type' => 'Brand', 'name' => $brand], 'offers' => $offer,
        'sku' => $code !== '' ? $code : 'HX' . $p['id']];
    if ($code !== '') { $ld['mpn'] = $code; $ld['model'] = $code; }
    if ($cat) $ld['category'] = $cat['name'];
    $props = [];
    foreach ($specs as $sp) $props[] = ['@type' => 'PropertyValue', 'name' => $sp['label'], 'value' => $sp['value']];
    foreach ($options as $g) $props[] = ['@type' => 'PropertyValue', 'name' => $g['name'], 'value' => implode('، ', array_column($g['values'], 'label'))];
    if ($props) $ld['additionalProperty'] = $props;
    if ((int)$reviews['n'] > 0) $ld['aggregateRating'] = ['@type' => 'AggregateRating', 'ratingValue' => round((float)$reviews['a'], 1), 'reviewCount' => (int)$reviews['n']];
    $crumbs = [['الرئيسية', $base . '/']];
    if ($cat) $crumbs[] = [$cat['name'], $base . '/?c=' . rawurlencode((string)$cat['id'])];
    $crumbs[] = [$p['name'], $url];
    $bc = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => array_map(fn($c, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $c[0], 'item' => $c[1]], $crumbs, array_keys($crumbs))];
    $j = fn($x) => str_replace('</', '<\/', json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $meta = '<title>' . $h($title) . '</title>'
        . '<meta name="description" content="' . $h($metaDesc) . '" />'
        . '<meta property="og:type" content="product" /><meta property="og:title" content="' . $h($p['name']) . '" />'
        . '<meta property="og:description" content="' . $h($metaDesc) . '" /><meta property="og:url" content="' . $h($url) . '" />'
        . '<meta property="og:image" content="' . $h($img) . '" /><meta property="product:price:amount" content="' . $price . '" />'
        . '<meta property="product:price:currency" content="EGP" /><meta property="product:availability" content="' . ($inStock ? 'in stock' : 'out of stock') . '" />'
        . '<meta property="product:brand" content="' . $h($brand) . '" />' . ($code !== '' ? '<meta property="product:retailer_item_id" content="' . $h($code) . '" />' : '')
        . '<link rel="canonical" href="' . $h($url) . '" />'
        . '<script type="application/ld+json">' . $j($ld) . '</script>'
        . '<script type="application/ld+json">' . $j($bc) . '</script>';

    // The same facts as plain HTML inside #root, for search engines and AI assistants that don't run JavaScript.
    // The app replaces it as soon as it starts.
    $rows = [['الماركة', $brand]];
    if ($code !== '') $rows[] = ['الموديل', $code];
    if ($cat) $rows[] = ['القسم', $cat['name']];
    $rows[] = ['السعر', number_format($price) . ' ج.م' . ($hi > $lo ? ' إلى ' . number_format($hi) . ' ج.م حسب الاختيار' : '')];
    $rows[] = ['التوفر', $inStock ? 'متوفر' : 'غير متوفر حالياً'];
    if ($p['warranty'] !== '') $rows[] = ['الضمان', $p['warranty']];
    if ($p['capacity'] !== '' ) $rows[] = ['السعة / المقاس', $p['capacity']];
    if ($p['wattage'] !== '') $rows[] = ['القدرة', $p['wattage']];
    foreach ($specs as $sp) if (!in_array($sp['label'], array_column($rows, 0), true)) $rows[] = [$sp['label'], $sp['value']];
    foreach ($options as $g) $rows[] = [$g['name'], implode('، ', array_column($g['values'], 'label'))];
    $body = '<main dir="rtl" class="seo-prerender">'
        . '<nav aria-label="مسار الصفحة">' . implode(' / ', array_map(fn($c) => '<a href="' . $h($c[1]) . '">' . $h($c[0]) . '</a>', $crumbs)) . '</nav>'
        . '<article><h1>' . $h($p['name']) . '</h1>'
        . '<img src="' . $h($img) . '" alt="' . $h($p['name']) . '" width="500" height="500" style="max-width:100%;height:auto" />'
        . '<p>' . $h($p['name']) . ($code !== '' ? ' موديل ' . $h($code) : '') . ' من ' . $h($brand) . ' متاح على ' . $h($store) . ' بسعر ' . number_format($price) . ' جنيه مصري، مع شحن لكل محافظات مصر.</p>'
        . ($descText !== '' ? '<h2>عن المنتج</h2><p>' . nl2br($h((string)$p['description'])) . '</p>' : '')
        . ($features ? '<h2>المميزات</h2><ul>' . implode('', array_map(fn($f) => '<li>' . $h($f) . '</li>', $features)) . '</ul>' : '')
        . '<h2>المواصفات</h2><table><tbody>' . implode('', array_map(fn($r) => '<tr><th scope="row">' . $h($r[0]) . '</th><td>' . $h($r[1]) . '</td></tr>', $rows)) . '</tbody></table>'
        . '</article></main>';

    $html = preg_replace('~<title>.*?</title>|<meta (name="description"|property="og:(title|description|type|url|image(:width|:height)?)")[^>]*>|<link rel="canonical"[^>]*>~su', '', $html);
    $html = str_replace('</head>', $meta . "\n</head>", $html);
    $html = preg_replace('~<div id="root">\s*</div>~', '<div id="root">' . str_replace(['\\', '$'], ['\\\\', '\\$'], $body) . '</div>', $html, 1);
    echo $html;
}

/**
 * Home page for search engines: the brand clearly named (HOMEX / هوم إكس, Egypt), its categories and every product
 * with price and link as plain HTML inside #root (the app replaces it on start), plus Organization, WebSite
 * (with site search) and ItemList data. Helps Google tell this HOMEX apart from other companies with the same name.
 */
function render_home_html(): void {
    $html = (string)@file_get_contents(dirname(__DIR__) . '/index.html');
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    if ($html === '') { http_response_code(500); return; }
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $b = site_base();
    $store = get_setting('store_name', 'HOMEX') ?: 'HOMEX';
    $cats = db()->query('SELECT id, name FROM categories ORDER BY sort, name')->fetchAll();
    $products = db()->query('SELECT * FROM products WHERE active = 1 ORDER BY is_featured DESC, id DESC LIMIT 60')->fetchAll();
    $same = array_values(array_filter(array_map(fn($k) => trim((string)get_setting($k, '')), ['facebook', 'instagram', 'tiktok']), fn($u) => preg_match('~^https?://~', $u)));
    $org = ['@type' => 'Organization', '@id' => $b . '/#org', 'name' => $store,
        'alternateName' => ['هوم إكس', 'هوم اكس', 'HOMEX Egypt', 'هوم إكس مصر', 'Home X', 'HOMEX Home Appliances'],
        'url' => $b . '/', 'logo' => $b . '/logo.png', 'description' => 'HOMEX (هوم إكس) براند أجهزة منزلية مصري: شاشات، خلاطات ومحضرات طعام، كبة، كاتيل، مكاوي وأجهزة مطبخ، بيبيع أونلاين لكل محافظات مصر.',
        'areaServed' => ['@type' => 'Country', 'name' => 'Egypt'], 'brand' => ['@type' => 'Brand', 'name' => 'HOMEX']];
    if ($same) $org['sameAs'] = $same;
    $email = trim((string)get_setting('email', '')); $phone = trim((string)get_setting('whatsapp', '') ?: get_setting('phone', ''));
    if ($email !== '' || $phone !== '') $org['contactPoint'] = array_filter(['@type' => 'ContactPoint', 'contactType' => 'customer service', 'areaServed' => 'EG', 'availableLanguage' => 'ar', 'email' => $email ?: null, 'telephone' => $phone ?: null]);
    $site = ['@type' => 'WebSite', '@id' => $b . '/#website', 'name' => $store, 'alternateName' => 'هوم إكس', 'url' => $b . '/', 'inLanguage' => 'ar-EG', 'publisher' => ['@id' => $b . '/#org'],
        'potentialAction' => ['@type' => 'SearchAction', 'target' => ['@type' => 'EntryPoint', 'urlTemplate' => $b . '/?q={search_term_string}'], 'query-input' => 'required name=search_term_string']];
    $list = ['@type' => 'ItemList', 'name' => 'منتجات HOMEX', 'itemListElement' => array_map(fn($p, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'url' => product_url($p), 'name' => $p['name']], $products, array_keys($products))];
    $ld = str_replace('</', '<\/', json_encode(['@context' => 'https://schema.org', '@graph' => [$org, $site, $list]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $by = [];
    foreach ($products as $p) $by[$p['category_id']][] = $p;
    $body = '<main dir="rtl" class="seo-prerender">'
        . '<h1>HOMEX هوم إكس — أجهزة منزلية بضمان حقيقي في مصر</h1>'
        . '<p>HOMEX (هوم إكس) براند أجهزة منزلية مصري. على home-x.online تقدر تطلب شاشات وخلاطات ومحضرات طعام وكبة وكاتيل ومكاوي وأجهزة مطبخ، مع شحن لكل محافظات مصر والدفع عند الاستلام.</p>';
    foreach ($cats as $c) {
        if (empty($by[$c['id']])) continue;
        $body .= '<section><h2>' . $h($c['name']) . '</h2><ul>';
        foreach ($by[$c['id']] as $p) $body .= '<li><a href="' . $h(product_url($p)) . '">' . $h($p['name']) . '</a>' . (($p['sku'] ?? '') !== '' ? ' — موديل ' . $h($p['sku']) : '') . ' — ' . number_format((float)$p['price']) . ' ج.م</li>';
        $body .= '</ul></section>';
    }
    $body .= '<p><a href="' . $h($b) . '/p/about">من نحن</a> · <a href="' . $h($b) . '/p/shipping">الشحن</a> · <a href="' . $h($b) . '/p/returns">الاسترجاع والاستبدال</a></p></main>';

    $verify = trim((string)get_setting('google_verification', ''));
    $head = ($verify !== '' ? '<meta name="google-site-verification" content="' . $h($verify) . '" />' : '')
        . '<script type="application/ld+json">' . $ld . '</script>';
    // replace the static Organization/WebSite block with the full one
    $html = preg_replace('~<script type="application/ld\+json">.*?</script>~s', '', $html, 1);
    $html = str_replace('</head>', $head . "\n</head>", $html);
    $html = preg_replace('~<div id="root">\s*</div>~', '<div id="root">' . str_replace(['\\', '$'], ['\\\\', '\\$'], $body) . '</div>', $html, 1);
    echo $html;
}

/** /llms.txt — a plain summary of the store and every product with price and link, for AI assistants. */
function llms_txt(): void {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    $store = get_setting('store_name', 'HOMEX') ?: 'HOMEX';
    $b = site_base();
    $cats = db()->query('SELECT id, name FROM categories ORDER BY sort, name')->fetchAll(PDO::FETCH_KEY_PAIR);
    $out = "# {$store} (هوم إكس)\n\n> متجر أونلاين مصري للأجهزة المنزلية بماركة {$store}: شاشات، خلاطات ومحضرات طعام، كبة ومفارم، مكاوي، كاتيل وأجهزة مطبخ. شحن لكل محافظات مصر والدفع عند الاستلام أو أونلاين. الأسعار بالجنيه المصري.\n\n";
    $out .= "- الموقع: {$b}/\n- سياسة الشحن: {$b}/p/shipping\n- الاسترجاع والاستبدال: {$b}/p/returns\n\n## المنتجات\n\n";
    $by = [];
    foreach (db()->query('SELECT * FROM products WHERE active = 1 ORDER BY category_id, price DESC')->fetchAll() as $p) $by[$cats[$p['category_id']] ?? 'منتجات تانية'][] = $p;
    foreach ($by as $cname => $list) {
        $out .= "### {$cname}\n\n";
        foreach ($list as $p) {
            $code = ($p['sku'] ?? '') !== '' ? " — موديل {$p['sku']}" : '';
            $stock = (int)$p['stock'] > 0 ? 'متوفر' : 'غير متوفر حالياً';
            $out .= "- [{$p['name']}](" . product_url($p) . "){$code}: " . number_format((float)$p['price']) . " ج.م، {$stock}\n";
        }
        $out .= "\n";
    }
    echo $out;
}

/** /p/slug → index.html with that page's own title, description and canonical (not the home page's). */
function render_page_html(string $slug): void {
    $html = (string)@file_get_contents(dirname(__DIR__) . '/index.html');
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    $pg = preg_match('~^[a-z0-9-]+$~', $slug) ? act_row('SELECT slug, title, content FROM pages WHERE slug = ?', [$slug]) : null;
    if (!$pg || $html === '') { http_response_code($pg ? 200 : 404); echo $html; return; }
    $store = get_setting('store_name', 'HOMEX') ?: 'HOMEX';
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $url = site_base() . '/p/' . $pg['slug'];
    $desc = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$pg['content'])));
    $desc = mb_substr($desc !== '' ? $desc : $pg['title'] . ' — ' . $store, 0, 160);
    $title = $pg['title'] . ' | ' . $store;
    $meta = '<title>' . $h($title) . '</title>'
        . '<meta name="description" content="' . $h($desc) . '" />'
        . '<meta property="og:type" content="website" /><meta property="og:title" content="' . $h($title) . '" />'
        . '<meta property="og:description" content="' . $h($desc) . '" /><meta property="og:url" content="' . $h($url) . '" />'
        . '<meta property="og:image" content="' . $h(site_base() . '/og.png') . '" />'
        . '<link rel="canonical" href="' . $h($url) . '" />';
    $html = preg_replace('~<title>.*?</title>|<meta (name="description"|property="og:(title|description|type|url|image(:width|:height)?)")[^>]*>|<link rel="canonical"[^>]*>~su', '', $html);
    echo str_replace('</head>', $meta . "\n</head>", $html);
}

/** Random link code for products saved without an English name, e.g. "hx-k7m2q9". */
function random_product_code(): string {
    $abc = 'abcdefghjkmnpqrstuvwxyz23456789';
    $c = 'hx-';
    for ($i = 0; $i < 6; $i++) $c .= $abc[random_int(0, strlen($abc) - 1)];
    return $c;
}

function sitemap_xml(): void {
    header('Content-Type: application/xml; charset=utf-8');
    $b = site_base();
    $urls = [[$b . '/', '1.0']];
    foreach (db()->query("SELECT id, slug, updated_at FROM products WHERE active = 1 ORDER BY id DESC") as $p) $urls[] = [product_url($p), '0.8', substr((string)$p['updated_at'], 0, 10)];
    foreach (db()->query("SELECT slug FROM pages WHERE in_footer = 1") as $pg) $urls[] = [$b . '/p/' . $pg['slug'], '0.3'];
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach ($urls as $u) echo '  <url><loc>' . htmlspecialchars($u[0], ENT_XML1) . '</loc>' . (!empty($u[2]) ? "<lastmod>{$u[2]}</lastmod>" : '') . "<priority>{$u[1]}</priority></url>\n";
    echo "</urlset>\n";
}


function product_reviews(int $pid): array {
    $st = db()->prepare("SELECT id, name, city, rating, comment, created_at FROM reviews WHERE product_id = ? AND status = 'approved' ORDER BY id DESC LIMIT 50");
    $st->execute([$pid]);
    $items = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'city' => $r['city'], 'rating' => (int)$r['rating'], 'comment' => $r['comment'], 'createdAt' => utc_to_cairo($r['created_at'])], $st->fetchAll());
    $agg = act_row("SELECT COUNT(*) n, AVG(rating) a FROM reviews WHERE product_id = ? AND status = 'approved'", [$pid]);
    return ['items' => $items, 'count' => (int)($agg['n'] ?? 0), 'avg' => round((float)($agg['a'] ?? 0), 1)];
}


/* ============================================================
   Meta: product catalog feed + Conversions API (server-side Purchase)
   ============================================================ */

/** CSV feed for Meta Commerce Manager (Catalog → Data sources → scheduled feed). Also accepted by Google Merchant Center. */
function catalog_feed(): void {
    header('Content-Type: text/csv; charset=utf-8');
    header('Cache-Control: public, max-age=900');
    $store = get_setting('store_name', 'HOMEX') ?: 'HOMEX';
    $cats = db()->query('SELECT id, name FROM categories')->fetchAll(PDO::FETCH_KEY_PAIR);
    $out = fopen('php://output', 'w');
    fputcsv($out, ['id', 'title', 'description', 'availability', 'condition', 'price', 'sale_price', 'link', 'image_link', 'additional_image_link', 'brand', 'product_type', 'quantity_to_sell_on_facebook', 'google_product_category']);
    foreach (db()->query('SELECT * FROM products WHERE active = 1 ORDER BY id') as $p) {
        $orig = (float)$p['original_price']; $price = (float)$p['price'];
        $hasSale = $orig > $price;
        $gallery = array_values(array_filter(array_map('abs_url', (array)json_decode((string)$p['gallery'], true))));
        $desc = trim(preg_replace('/\s+/u', ' ', (string)$p['description'])) ?: $p['name'] . ' — ' . $store . '، ضمان حقيقي وشحن لكل محافظات مصر';
        fputcsv($out, [
            (string)$p['id'], mb_substr($p['name'], 0, 150), mb_substr($desc, 0, 5000),
            (int)$p['stock'] > 0 ? 'in stock' : 'out of stock', 'new',
            number_format($hasSale ? $orig : $price, 2, '.', '') . ' EGP', $hasSale ? number_format($price, 2, '.', '') . ' EGP' : '',
            product_url($p), abs_url((string)$p['image']), implode(',', array_slice(array_diff($gallery, [abs_url((string)$p['image'])]), 0, 10)),
            $p['brand'] ?: $store, $cats[$p['category_id']] ?? '', max(0, (int)$p['stock']), 'Home & Garden > Kitchen & Dining > Kitchen Appliances',
        ]);
    }
    fclose($out);
}

function sha(string $v): string { return hash('sha256', mb_strtolower(trim($v))); }

/** Server-side Purchase (deduplicated with the browser pixel by event_id = order code). Returns '' or the error. */
function meta_capi_purchase(array $o, ?string $testCode = null): string {
    $pixel = get_setting('meta_pixel_id', '');
    $p = payment_settings();
    if ($pixel === '' || $p['meta_capi_token'] === '') return '';
    $cm = json_decode((string)($o['client_meta'] ?? ''), true) ?: [];
    $names = preg_split('/\s+/u', trim((string)$o['customer_name']));
    $phone = wa_intl((string)$o['phone']);
    $user = array_filter([
        'ph' => [sha($phone)], 'fn' => [sha($names[0] ?? '')], 'ln' => [sha(end($names) ?: '')],
        'ct' => [sha(preg_replace('/\s+/u', '', (string)$o['city']))], 'country' => [sha('eg')],
        'external_id' => [sha($phone)], 'em' => ($o['email'] ?? '') !== '' ? [sha($o['email'])] : null,
        'client_ip_address' => $cm['ip'] ?? null, 'client_user_agent' => $cm['ua'] ?? null,
        'fbp' => ($cm['fbp'] ?? '') ?: null, 'fbc' => ($cm['fbc'] ?? '') ?: null,
    ]);
    $event = [
        'event_name' => 'Purchase', 'event_time' => time(), 'event_id' => $o['code'], 'action_source' => 'website',
        'event_source_url' => ($cm['url'] ?? '') ?: site_base() . '/', 'user_data' => $user,
        'custom_data' => [
            'currency' => 'EGP', 'value' => round((float)$o['total'], 2), 'order_id' => $o['code'], 'content_type' => 'product',
            'content_ids' => array_values(array_map(fn($i) => (string)$i['product_id'], $o['items'])),
            'contents' => array_values(array_map(fn($i) => ['id' => (string)$i['product_id'], 'quantity' => (int)$i['qty'], 'item_price' => (float)$i['price']], $o['items'])),
            'num_items' => array_sum(array_map(fn($i) => (int)$i['qty'], $o['items'])),
        ],
    ];
    $body = ['data' => [$event]];
    $tc = $testCode ?? $p['meta_test_code'];
    if ($tc !== '') $body['test_event_code'] = $tc;
    $ch = curl_init('https://graph.facebook.com/v21.0/' . rawurlencode($pixel) . '/events?access_token=' . rawurlencode($p['meta_capi_token']));
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE)]);
    $res = json_decode((string)curl_exec($ch), true);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($err !== '') return 'مقدرناش نوصل لفيسبوك: ' . $err;
    if ($code >= 400 || !empty($res['error'])) return 'فيسبوك رفض الحدث: ' . mb_substr((string)($res['error']['error_user_msg'] ?? $res['error']['message'] ?? "HTTP $code"), 0, 200);
    return '';
}

/** Dashboard button: sends a test Purchase that shows up in Events Manager → Test events. */
function capi_test(array $b): array {
    $code = str($b['testCode'] ?? '', 40);
    if ($code === '') throw new ApiError('اكتب Test event code من Events Manager');
    if (get_setting('meta_pixel_id', '') === '' || payment_settings()['meta_capi_token'] === '') throw new ApiError('اكتب رقم البيكسل والـ Access token واحفظ الأول');
    $first = act_row('SELECT id, name, price FROM products WHERE active = 1 ORDER BY id LIMIT 1', []);
    $demo = ['code' => 'TEST-' . time(), 'customer_name' => 'Test Customer', 'phone' => '01000000000', 'city' => 'Cairo', 'email' => '', 'total' => (float)($first['price'] ?? 100),
        'client_meta' => json_encode(['ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'ua' => $_SERVER['HTTP_USER_AGENT'] ?? '']),
        'items' => [['product_id' => (int)($first['id'] ?? 1), 'qty' => 1, 'price' => (float)($first['price'] ?? 100)]]];
    $e = meta_capi_purchase($demo, $code);
    if ($e !== '') throw new ApiError($e);
    return ['sent' => true];
}


/* ============================================================
   Backups: one automatic copy of the database per day (kept 14 days) + manual download
   ============================================================ */

function backup_dir(): string {
    $d = data_dir() . '/backups';
    if (!is_dir($d)) @mkdir($d, 0700, true);
    if (!is_file("$d/.htaccess")) @file_put_contents("$d/.htaccess", "Require all denied\n");
    return $d;
}

/** Consistent snapshot of the live database (safe while the site is being used). */
function make_backup(string $tag = 'auto'): string {
    $dir = backup_dir();
    $name = 'homex-' . date('Y-m-d-His') . ($tag === 'auto' ? '' : '-' . $tag) . '.sqlite';
    $path = "$dir/$name";
    db()->exec('VACUUM INTO ' . db()->quote($path));
    @chmod($path, 0600);
    // keep the newest 14 automatic copies + the newest 10 manual ones
    $all = glob("$dir/homex-*.sqlite") ?: [];
    rsort($all);
    $auto = array_values(array_filter($all, fn($f) => !preg_match('/-(manual|before-restore)\.sqlite$/', $f)));
    $manual = array_values(array_filter($all, fn($f) => preg_match('/-(manual|before-restore)\.sqlite$/', $f)));
    foreach (array_slice($auto, 14) as $old) @unlink($old);
    foreach (array_slice($manual, 10) as $old) @unlink($old);
    return $name;
}

/** Called on normal traffic: makes today's copy once (no cron needed). */
function daily_backup(): void {
    try {
        $flag = data_dir() . '/last_backup.txt';
        $today = date('Y-m-d');
        if (is_file($flag) && trim((string)file_get_contents($flag)) === $today) return;
        $lock = fopen(data_dir() . '/backup.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return;
        if (!(is_file($flag) && trim((string)file_get_contents($flag)) === $today)) {
            file_put_contents($flag, $today);
            make_backup('auto');
        }
        flock($lock, LOCK_UN);
    } catch (Throwable $e) {
        error_log('[homex backup] ' . $e->getMessage());
    }
}

function list_backups(): array {
    $out = [];
    foreach (glob(backup_dir() . '/homex-*.sqlite') ?: [] as $f) {
        $out[] = ['file' => basename($f), 'size' => filesize($f), 'at' => date('Y-m-d H:i', filemtime($f)), 'manual' => (bool)preg_match('/-(manual|before-restore)\.sqlite$/', $f)];
    }
    usort($out, fn($a, $b) => strcmp($b['file'], $a['file']));
    $uploads = glob(data_dir() . '/uploads/*') ?: [];
    return ['backups' => $out, 'images' => count(array_filter($uploads, 'is_file')), 'imagesSize' => array_sum(array_map(fn($f) => is_file($f) ? filesize($f) : 0, $uploads))];
}

function download_backup(string $file): void {
    if (!preg_match('/^homex-[0-9-]+(-manual|-before-restore)?\.sqlite$/', $file) || !is_file(backup_dir() . "/$file")) throw new ApiError('النسخة مش موجودة', 404);
    log_activity(current_admin(), 'backup.download', 'نزّل نسخة احتياطية ' . $file, 'backup');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('Content-Length: ' . filesize(backup_dir() . "/$file"));
    readfile(backup_dir() . "/$file");
    exit;
}

/** All product/banner images as one zip (they are not inside the database file). */
function download_images(): void {
    if (!class_exists('ZipArchive')) throw new ApiError('السيرفر مش بيدعم ملفات zip');
    $tmp = tempnam(sys_get_temp_dir(), 'hximg');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    foreach (glob(data_dir() . '/uploads/*') ?: [] as $f) if (is_file($f)) $zip->addFile($f, 'uploads/' . basename($f));
    $zip->close();
    log_activity(current_admin(), 'backup.images', 'نزّل كل صور الموقع (zip)', 'backup');
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="homex-images-' . date('Y-m-d') . '.zip"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

/** Owner uploads a backup file to roll the store back. The current data is saved first, so this can be undone. */
function restore_backup(): array {
    if (($_SERVER['HTTP_X_HOMEX'] ?? '') !== '1') throw new ApiError('طلب غير صالح', 403);
    $f = $_FILES['file'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new ApiError('ارفع ملف النسخة الاحتياطية');
    $head = (string)file_get_contents($f['tmp_name'], false, null, 0, 16);
    if ($head !== "SQLite format 3\0") throw new ApiError('الملف ده مش نسخة احتياطية من الموقع');
    $test = new PDO('sqlite:' . $f['tmp_name']);
    $tables = $test->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['products', 'orders', 'admins', 'settings'] as $t) if (!in_array($t, $tables, true)) throw new ApiError('الملف ده مش نسخة احتياطية من HOMEX');
    $test = null;
    $saved = make_backup('before-restore');
    $who = current_admin();
    $live = data_dir() . '/homex.sqlite';
    $pdo = db();
    $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    if (!copy($f['tmp_name'], $live . '.restoring')) throw new ApiError('مقدرناش نحفظ الملف على السيرفر');
    @unlink($live . '-wal'); @unlink($live . '-shm');
    rename($live . '.restoring', $live);
    log_activity($who, 'backup.restore', 'رجّع الموقع لنسخة احتياطية مرفوعة (النسخة اللي كانت قبلها اتحفظت باسم ' . $saved . ')', 'backup');
    return ['restored' => true, 'savedAs' => $saved];
}


/* ============================================================
   Abandoned checkouts: customer typed name + phone but didn't place the order
   ============================================================ */

function cart_save(array $b): array {
    $token = (string)($b['token'] ?? '');
    if (!preg_match('/^[a-z0-9]{16,40}$/', $token)) throw new ApiError('bad token', 400);
    try { $phone = egypt_mobile((string)($b['phone'] ?? '')); } catch (Throwable $e) { return ['saved' => false]; }
    $ip = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
    $n = act_row("SELECT COUNT(*) n FROM carts WHERE ip = ? AND created_at > datetime('now', '-1 hour')", [$ip]);
    if ((int)($n['n'] ?? 0) > 20) return ['saved' => false];
    $items = []; $total = 0;
    $get = db()->prepare('SELECT id, name, price, image FROM products WHERE id = ? AND active = 1');
    foreach (array_slice((array)($b['items'] ?? []), 0, 30) as $it) {
        $get->execute([(int)($it['productId'] ?? 0)]);
        $p = $get->fetch();
        $q = max(1, min(99, (int)($it['quantity'] ?? 1)));
        if (!$p) continue;
        $items[] = ['id' => (int)$p['id'], 'name' => $p['name'], 'price' => (float)$p['price'], 'qty' => $q, 'image' => $p['image']];
        $total += (float)$p['price'] * $q;
    }
    if (!$items) return ['saved' => false];
    $name = preg_replace('/\s+/u', ' ', str($b['name'] ?? '', 100));
    $city = str($b['city'] ?? '', 60);
    $json = json_encode($items, JSON_UNESCAPED_UNICODE);
    $ex = act_row('SELECT id, status FROM carts WHERE token = ?', [$token]);
    if ($ex) {
        if ($ex['status'] === 'ordered') {   // same browser, new shopping trip
            db()->prepare("UPDATE carts SET name=?, phone=?, city=?, items=?, total=?, status='open', order_code='', note='', handled_by='', created_at=datetime('now'), updated_at=datetime('now') WHERE id=?")->execute([$name, $phone, $city, $json, $total, $ex['id']]);
        } else {
            db()->prepare("UPDATE carts SET name=?, phone=?, city=?, items=?, total=?, updated_at=datetime('now') WHERE id=?")->execute([$name, $phone, $city, $json, $total, $ex['id']]);
        }
    } else {
        db()->prepare('INSERT INTO carts (token, name, phone, city, items, total, ip) VALUES (?,?,?,?,?,?,?)')->execute([$token, $name, $phone, $city, $json, $total, $ip]);
    }
    return ['saved' => true];
}

/** Dashboard list. «open» only shows carts left for 30+ minutes (the customer may still be typing). */
function carts_admin(array $q): array {
    $status = (string)($q['status'] ?? 'open');
    if (!in_array($status, ['open', 'contacted', 'ordered', 'dismissed'], true)) $status = 'open';
    $extra = $status === 'open' ? " AND updated_at < datetime('now', '-30 minutes')" : '';
    $st = db()->prepare("SELECT * FROM carts WHERE status = ?$extra ORDER BY updated_at DESC LIMIT 200");
    $st->execute([$status]);
    $rows = array_map(function ($c) {
        return ['id' => (int)$c['id'], 'name' => $c['name'], 'phone' => $c['phone'], 'city' => $c['city'], 'items' => json_decode($c['items'], true) ?: [],
            'total' => (float)$c['total'], 'status' => $c['status'], 'orderCode' => $c['order_code'], 'note' => $c['note'], 'handledBy' => $c['handled_by'],
            'createdAt' => utc_to_cairo($c['created_at']), 'updatedAt' => utc_to_cairo($c['updated_at'])];
    }, $st->fetchAll());
    $counts = [];
    foreach (db()->query("SELECT status, COUNT(*) n, SUM(total) v FROM carts WHERE status != 'open' OR updated_at < datetime('now', '-30 minutes') GROUP BY status") as $r) $counts[$r['status']] = ['n' => (int)$r['n'], 'value' => (float)$r['v']];
    // recovered = we contacted them, then they ordered
    $rec = act_row("SELECT COUNT(*) n, COALESCE(SUM(o.total),0) v FROM carts c JOIN orders o ON o.code = c.order_code WHERE c.status = 'ordered' AND c.handled_by != ''", []);
    return ['carts' => $rows, 'counts' => $counts, 'recovered' => ['n' => (int)($rec['n'] ?? 0), 'value' => (float)($rec['v'] ?? 0)]];
}

function cart_update(array $b): array {
    $c = act_row('SELECT * FROM carts WHERE id = ?', [(int)($b['id'] ?? 0)]);
    if (!$c) throw new ApiError('السلة مش موجودة', 404);
    $status = (string)($b['status'] ?? $c['status']);
    if (!in_array($status, ['open', 'contacted', 'dismissed'], true)) throw new ApiError('حالة مش صحيحة');
    $note = array_key_exists('note', $b) ? str($b['note'], 300) : $c['note'];
    $by = current_admin()['name'] ?? '';
    db()->prepare("UPDATE carts SET status = ?, note = ?, handled_by = CASE WHEN ? = 'contacted' THEN ? ELSE handled_by END WHERE id = ?")->execute([$status, $note, $status, $by, $c['id']]);
    $label = ['contacted' => 'اتواصل مع', 'dismissed' => 'قفل', 'open' => 'رجّع للمتابعة'][$status];
    log_activity(current_admin(), 'cart.' . $status, $label . ' سلة متروكة — ' . $c['name'] . ' (' . $c['phone'] . ') بـ ' . fmt_money($c['total']) . ($note !== '' && $note !== $c['note'] ? " — $note" : ''), 'cart', (string)$c['id']);
    return carts_admin(['status' => (string)($b['view'] ?? 'open')]);
}


/* ============================================================
   Coupons (e.g. one code per influencer, with sales report and commission)
   ============================================================ */

function coupon_norm(string $c): string { return strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', $c)); }

/** Checks a code against the cart and returns the discount, or throws a message the customer understands. */
function coupon_apply(string $code, float $sub, string $phone = ''): array {
    $code = coupon_norm($code);
    $c = $code !== '' ? act_row('SELECT * FROM coupons WHERE code = ?', [$code]) : null;
    if (!$c || !(int)$c['active']) throw new ApiError('كود الخصم ده مش صحيح');
    $today = date('Y-m-d');
    if ($c['starts_at'] !== '' && $today < $c['starts_at']) throw new ApiError('كود الخصم ده لسه مبدأش');
    if ($c['ends_at'] !== '' && $today > $c['ends_at']) throw new ApiError('كود الخصم ده خلص');
    if ((float)$c['min_total'] > 0 && $sub < (float)$c['min_total']) throw new ApiError('الكود ده محتاج مشتريات بـ ' . money_ar($c['min_total']) . ' على الأقل');
    $live = "status NOT IN ('cancelled', 'awaiting_payment')";
    if ((int)$c['max_uses'] > 0) {
        $used = (int)(act_row("SELECT COUNT(*) n FROM orders WHERE coupon_code = ? AND $live", [$code])['n'] ?? 0);
        if ($used >= (int)$c['max_uses']) throw new ApiError('كود الخصم ده خلص عدد مرات استخدامه');
    }
    if ((int)$c['per_phone'] > 0 && $phone !== '') {
        $mine = (int)(act_row("SELECT COUNT(*) n FROM orders WHERE coupon_code = ? AND phone = ? AND $live", [$code, $phone])['n'] ?? 0);
        if ($mine >= (int)$c['per_phone']) throw new ApiError('إنت استخدمت الكود ده قبل كده');
    }
    $disc = 0.0; $free = false;
    if ($c['type'] === 'percent') {
        $disc = round($sub * min(100, (float)$c['value']) / 100);
        if ((float)$c['max_discount'] > 0) $disc = min($disc, (float)$c['max_discount']);
    } elseif ($c['type'] === 'fixed') {
        $disc = min($sub, (float)$c['value']);
    } else {
        $free = true;
    }
    $label = $c['type'] === 'percent' ? 'خصم ' . rtrim(rtrim(number_format((float)$c['value'], 1), '0'), '.') . '%' : ($c['type'] === 'fixed' ? 'خصم ' . money_ar($c['value']) : 'شحن مجاني');
    return ['code' => $code, 'discount' => (float)$disc, 'freeShipping' => $free, 'label' => $label];
}

/** Public: the checkout asks before submitting so the customer sees the new total. */
function coupon_check(array $b): array {
    $sub = 0;
    $get = db()->prepare('SELECT price FROM products WHERE id = ? AND active = 1');
    foreach (array_slice((array)($b['items'] ?? []), 0, 50) as $it) {
        $get->execute([(int)($it['productId'] ?? 0)]);
        $p = $get->fetchColumn();
        if ($p !== false) $sub += (float)$p * max(1, min(99, (int)($it['quantity'] ?? 1)));
    }
    $phone = '';
    try { if (!empty($b['phone'])) $phone = egypt_mobile((string)$b['phone']); } catch (Throwable $e) {}
    return coupon_apply((string)($b['code'] ?? ''), $sub, $phone);
}

function coupons_admin(): array {
    $rows = db()->query('SELECT * FROM coupons ORDER BY active DESC, id DESC')->fetchAll();
    $stats = [];
    foreach (db()->query("SELECT coupon_code, COUNT(*) n, SUM(CASE WHEN status='delivered' THEN 1 ELSE 0 END) dn, SUM(CASE WHEN status='delivered' THEN subtotal ELSE 0 END) rev, SUM(CASE WHEN status NOT IN ('cancelled','awaiting_payment') THEN discount ELSE 0 END) disc, SUM(CASE WHEN status IN ('cancelled','returned') THEN 1 ELSE 0 END) bad FROM orders WHERE coupon_code != '' GROUP BY coupon_code") as $r) $stats[$r['coupon_code']] = $r;
    return array_map(function ($c) use ($stats) {
        $st = $stats[$c['code']] ?? ['n' => 0, 'dn' => 0, 'rev' => 0, 'disc' => 0, 'bad' => 0];
        return [
            'id' => (int)$c['id'], 'code' => $c['code'], 'type' => $c['type'], 'value' => (float)$c['value'], 'maxDiscount' => (float)$c['max_discount'],
            'minTotal' => (float)$c['min_total'], 'maxUses' => (int)$c['max_uses'], 'perPhone' => (int)$c['per_phone'], 'startsAt' => $c['starts_at'], 'endsAt' => $c['ends_at'],
            'owner' => $c['owner'], 'commission' => (float)$c['commission'], 'active' => (bool)$c['active'], 'note' => $c['note'],
            'orders' => (int)$st['n'], 'delivered' => (int)$st['dn'], 'revenue' => (float)$st['rev'], 'discountGiven' => (float)$st['disc'], 'cancelled' => (int)$st['bad'],
            'commissionDue' => round((float)$st['rev'] * (float)$c['commission'] / 100),
        ];
    }, $rows);
}

function save_coupon(array $b): array {
    $code = coupon_norm((string)($b['code'] ?? ''));
    if (strlen($code) < 3 || strlen($code) > 30) throw new ApiError('الكود لازم يكون من 3 لـ 30 حرف إنجليزي أو أرقام');
    $type = in_array($b['type'] ?? '', ['percent', 'fixed', 'free_shipping'], true) ? $b['type'] : 'percent';
    $value = max(0, num($b['value'] ?? 0));
    if ($type === 'percent' && ($value <= 0 || $value > 90)) throw new ApiError('نسبة الخصم لازم تكون بين 1 و 90%');
    if ($type === 'fixed' && $value <= 0) throw new ApiError('اكتب قيمة الخصم');
    $d = fn($k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($b[$k] ?? '')) ? $b[$k] : '';
    $vals = [$code, $type, $value, max(0, num($b['maxDiscount'] ?? 0)), max(0, num($b['minTotal'] ?? 0)), max(0, (int)($b['maxUses'] ?? 0)), max(0, (int)($b['perPhone'] ?? 1)),
        $d('startsAt'), $d('endsAt'), str($b['owner'] ?? '', 80), min(100, max(0, num($b['commission'] ?? 0))), !array_key_exists('active', $b) || !empty($b['active']) ? 1 : 0, str($b['note'] ?? '', 300)];
    $id = (int)($b['id'] ?? 0);
    $dup = act_row('SELECT id FROM coupons WHERE code = ? AND id <> ?', [$code, $id]);
    if ($dup) throw new ApiError("الكود {$code} موجود قبل كده");
    if ($id) {
        $vals[] = $id;
        db()->prepare('UPDATE coupons SET code=?, type=?, value=?, max_discount=?, min_total=?, max_uses=?, per_phone=?, starts_at=?, ends_at=?, owner=?, commission=?, active=?, note=? WHERE id=?')->execute($vals);
    } else {
        db()->prepare('INSERT INTO coupons (code, type, value, max_discount, min_total, max_uses, per_phone, starts_at, ends_at, owner, commission, active, note) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute($vals);
    }
    log_activity(current_admin(), $id ? 'coupon.update' : 'coupon.create', ($id ? 'عدّل كوبون ' : 'عمل كوبون ') . $code . ($vals[9] !== '' ? ' (' . $vals[9] . ')' : ''), 'coupon');
    return coupons_admin();
}

function delete_coupon(int $id): array {
    $c = act_row('SELECT code FROM coupons WHERE id = ?', [$id]);
    if (!$c) throw new ApiError('الكوبون مش موجود', 404);
    if (act_row('SELECT 1 x FROM orders WHERE coupon_code = ? LIMIT 1', [$c['code']])) throw new ApiError('الكوبون ده اتستخدم في طلبات، وقّفه بدل ما تمسحه عشان تفضل أرقامه موجودة');
    db()->prepare('DELETE FROM coupons WHERE id = ?')->execute([$id]);
    log_activity(current_admin(), 'coupon.delete', 'مسح كوبون ' . $c['code'], 'coupon');
    return coupons_admin();
}


/* ============================================================
   Shipping companies: tracking number on every order + Bosta API (create the shipment in one click)
   ============================================================ */

const COURIERS = [
    'bosta' => ['name' => 'بوسطة', 'url' => 'https://bosta.co/tracking-shipments?shipment-number=%s'],
    'jt' => ['name' => 'J&T Express', 'url' => 'https://www.jtexpress-eg.com/trajectoryQuery?waybillNo=%s'],
    'aramex' => ['name' => 'أرامكس', 'url' => 'https://www.aramex.com/eg/ar/track/results?ShipmentNumber=%s'],
    'mylerz' => ['name' => 'مايلرز', 'url' => 'https://mylerz.com/trackShipment?id=%s'],
    'egypt_post' => ['name' => 'البريد المصري', 'url' => ''],
    'own' => ['name' => 'مندوب الشركة', 'url' => ''],
    'other' => ['name' => 'شركة شحن', 'url' => ''],
];

function tracking_url(string $courier, string $no): string {
    if ($no === '' || !isset(COURIERS[$courier]) || COURIERS[$courier]['url'] === '') return '';
    return sprintf(COURIERS[$courier]['url'], rawurlencode($no));
}

/** Manual: pick the courier and type the waybill number (any company). */
function set_tracking(array $b): array {
    $o = act_row('SELECT id, code, status FROM orders WHERE id = ?', [(int)($b['id'] ?? 0)]);
    if (!$o) throw new ApiError('الطلب مش موجود', 404);
    $courier = (string)($b['courier'] ?? '');
    if ($courier !== '' && !isset(COURIERS[$courier])) throw new ApiError('شركة الشحن مش معروفة');
    $no = preg_replace('/[^A-Za-z0-9-]/', '', (string)($b['tracking'] ?? ''));
    db()->prepare("UPDATE orders SET courier = ?, tracking = ?, updated_at = datetime('now') WHERE id = ?")->execute([$courier, mb_substr($no, 0, 40), $o['id']]);
    log_activity(current_admin(), 'order.tracking', 'سجّل بوليصة ' . (COURIERS[$courier]['name'] ?? '') . ' ' . $no . ' للطلب ' . $o['code'], 'order', (string)$o['id']);
    if (!empty($b['markShipped']) && in_array($o['status'], ['pending', 'confirmed'], true)) set_order_status(['id' => (int)$o['id'], 'status' => 'shipped']);
    return ['courier' => $courier, 'tracking' => $no, 'trackingUrl' => tracking_url($courier, $no)];
}

function bosta_req(string $method, string $path, ?array $data = null): array {
    $p = payment_settings();
    if ($p['bosta_api_key'] === '') throw new ApiError('اكتب API key بتاع بوسطة في الإعدادات الأول');
    $base = $p['bosta_staging'] === '1' ? 'https://stg-app.bosta.co' : 'https://app.bosta.co';
    $ch = curl_init("$base/api/v2/$path");
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => ['Authorization: ' . $p['bosta_api_key'], 'Content-Type: application/json', 'Accept: application/json']]);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data, JSON_UNESCAPED_UNICODE));
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($err !== '') throw new ApiError('مقدرناش نوصل لبوسطة: ' . $err);
    $res = json_decode($raw, true) ?: [];
    if ($code === 401 || $code === 403) throw new ApiError('بوسطة رفضت الـ API key — اتأكد منه');
    if ($code >= 400 || (isset($res['success']) && !$res['success'])) throw new ApiError('بوسطة: ' . mb_substr((string)($res['message'] ?? $res['error'] ?? "HTTP $code"), 0, 250));
    return $res;
}

function ar_norm(string $s): string {
    return str_replace(['أ', 'إ', 'آ', 'ة', 'ى', ' ', 'ال'], ['ا', 'ا', 'ا', 'ه', 'ي', '', ''], trim($s));
}

/** Our governorate (Arabic) → Bosta city id, using Bosta's own city list (cached for a day). */
function bosta_city(string $gov): string {
    $cache = data_dir() . '/bosta_cities.json';
    $list = is_file($cache) && filemtime($cache) > time() - 86400 ? json_decode((string)file_get_contents($cache), true) : null;
    if (!$list) {
        $res = bosta_req('GET', 'cities');
        $list = $res['data']['list'] ?? $res['data'] ?? [];
        @file_put_contents($cache, json_encode($list, JSON_UNESCAPED_UNICODE));
    }
    $want = ar_norm($gov);
    $alias = ['القاهره' => 'Cairo', 'الجيزه' => 'Giza', 'الاسكندريه' => 'Alexandria', 'القليوبيه' => 'Qalyubia', 'الدقهليه' => 'Dakahlia', 'الشرقيه' => 'Sharqia', 'الغربيه' => 'Gharbia', 'المنوفيه' => 'Monufia', 'البحيره' => 'Beheira', 'كفرالشيخ' => 'Kafr Alsheikh', 'دمياط' => 'Damietta', 'بورسعيد' => 'Port Said', 'الاسماعيليه' => 'Ismailia', 'السويس' => 'Suez', 'الفيوم' => 'Fayoum', 'بنيسويف' => 'Bani Suif', 'المنيا' => 'Menya', 'اسيوط' => 'Assuit', 'سوهاج' => 'Sohag', 'قنا' => 'Qena', 'الاقصر' => 'Luxor', 'اسوان' => 'Aswan', 'البحرالاحمر' => 'Red Sea', 'الوادي الجديد' => 'New Valley', 'الواديالجديد' => 'New Valley', 'مطروح' => 'Matrouh', 'شمالسيناء' => 'North Coast', 'جنوبسيناء' => 'South Sinai'];
    foreach ((array)$list as $c) {
        if (ar_norm((string)($c['nameAr'] ?? '')) === $want) return (string)($c['_id'] ?? $c['code'] ?? '');
    }
    $en = strtolower($alias[str_replace(' ', '', $want)] ?? $alias[$want] ?? '');
    foreach ((array)$list as $c) {
        if ($en !== '' && str_contains(strtolower((string)($c['name'] ?? '')), strtolower(explode(' ', $en)[0]))) return (string)($c['_id'] ?? $c['code'] ?? '');
    }
    throw new ApiError("مش لاقيين محافظة «{$gov}» في قايمة بوسطة — اكتب البوليصة يدوي");
}

/** One click: creates the shipment on Bosta with the order's data and saves the tracking number. */
function bosta_create(array $b): array {
    $o = act_row('SELECT * FROM orders WHERE id = ?', [(int)($b['id'] ?? 0)]);
    if (!$o) throw new ApiError('الطلب مش موجود', 404);
    if (($o['tracking'] ?? '') !== '') throw new ApiError('الطلب ده ليه بوليصة بالفعل: ' . $o['tracking']);
    if (in_array($o['status'], ['cancelled', 'returned', 'awaiting_payment'], true)) throw new ApiError('مينفعش تشحن طلب حالته دي');
    $district = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($b['districtId'] ?? ''));
    if ($district === '') throw new ApiError('اختار المنطقة من قايمة بوسطة');
    $items = db()->prepare('SELECT name, qty FROM order_items WHERE order_id = ?');
    $items->execute([$o['id']]);
    $items = $items->fetchAll();
    $names = preg_split('/\s+/u', trim($o['customer_name']));
    $paid = ($o['payment_status'] ?? '') === 'paid';
    $p = payment_settings();
    $payload = [
        'type' => 10,   // SEND
        'specs' => ['packageType' => 'Parcel', 'size' => 'MEDIUM', 'packageDetails' => [
            'itemsCount' => array_sum(array_map(fn($i) => (int)$i['qty'], $items)),
            'description' => mb_substr(implode(' + ', array_map(fn($i) => $i['name'] . ' ×' . $i['qty'], $items)), 0, 250),
        ]],
        'cod' => $paid ? 0 : round((float)$o['total']),
        'allowToOpenPackage' => $p['bosta_allow_open'] === '1',
        'businessReference' => $o['code'],
        'notes' => mb_substr((string)$o['notes'], 0, 250),
        'receiver' => ['firstName' => $names[0] ?? $o['customer_name'], 'lastName' => count($names) > 1 ? implode(' ', array_slice($names, 1)) : '-', 'phone' => $o['phone'],
            'secondPhone' => $o['alt_phone'] ?: null, 'email' => ($o['email'] ?? '') ?: null],
        'dropOffAddress' => ['city' => bosta_city($o['city']), 'districtId' => $district, 'firstLine' => mb_substr($o['address'], 0, 250)],
    ];
    $payload['receiver'] = array_filter($payload['receiver']);
    $res = bosta_req('POST', 'deliveries?apiVersion=1', $payload);
    $no = (string)($res['data']['trackingNumber'] ?? $res['trackingNumber'] ?? '');
    if ($no === '') throw new ApiError('بوسطة عملت الشحنة بس مرجعتش رقم بوليصة — شوفها في حسابك على بوسطة');
    db()->prepare("UPDATE orders SET courier = 'bosta', tracking = ?, updated_at = datetime('now') WHERE id = ?")->execute([$no, $o['id']]);
    log_activity(current_admin(), 'order.bosta', 'عمل شحنة بوسطة ' . $no . ' للطلب ' . $o['code'] . ($paid ? '' : ' (تحصيل ' . fmt_money($o['total']) . ')'), 'order', (string)$o['id']);
    if (in_array($o['status'], ['pending', 'confirmed'], true)) set_order_status(['id' => (int)$o['id'], 'status' => 'shipped']);
    return ['courier' => 'bosta', 'tracking' => $no, 'trackingUrl' => tracking_url('bosta', $no)];
}

/** Checks the key without creating anything: an empty shipment is rejected for a missing field only when the key is valid. */
function bosta_test(): array {
    try {
        bosta_req('POST', 'deliveries?apiVersion=1', []);
    } catch (ApiError $e) {
        if (str_contains($e->getMessage(), 'API key') || str_contains($e->getMessage(), 'رفضت')) throw $e;
        if (str_contains($e->getMessage(), 'is required')) return ['ok' => true];
        throw $e;
    }
    return ['ok' => true];
}

/** Bosta areas (districts) of the order's governorate, with a best guess from the address text. */
function bosta_districts(array $q): array {
    $o = act_row('SELECT city, address FROM orders WHERE id = ?', [(int)($q['id'] ?? 0)]);
    if (!$o) throw new ApiError('الطلب مش موجود', 404);
    $cityId = bosta_city($o['city']);
    $res = bosta_req('GET', 'cities/' . rawurlencode($cityId) . '/districts');
    $list = [];
    foreach ((array)($res['data'] ?? []) as $d) {
        if (empty($d['districtId']) || (isset($d['dropOffAvailability']) && !$d['dropOffAvailability'])) continue;
        $ar = (string)($d['districtOtherName'] ?? ''); $zoneAr = (string)($d['zoneOtherName'] ?? '');
        $list[] = ['id' => $d['districtId'], 'name' => $ar !== '' ? $ar . ($zoneAr !== '' && $zoneAr !== $ar ? " — $zoneAr" : '') : (string)$d['districtName'], 'ar' => $ar, 'zoneAr' => $zoneAr];
    }
    // guess: the longest district/zone name that appears in the customer's address
    $addr = ar_norm($o['address']); $guess = ''; $best = 0;
    foreach ($list as $d) foreach ([$d['ar'], $d['zoneAr']] as $n) {
        $nn = ar_norm($n);
        if (mb_strlen($nn) >= 3 && mb_strlen($nn) > $best && mb_strpos($addr, $nn) !== false) { $best = mb_strlen($nn); $guess = $d['id']; }
    }
    usort($list, fn($a, $b) => strcmp($a['name'], $b['name']));
    return ['districts' => array_map(fn($d) => ['id' => $d['id'], 'name' => $d['name']], $list), 'guess' => $guess, 'city' => $o['city']];
}


/* ============================================================
   Reviews from real buyers: link per delivered order → stars + comment → owner approves → product page
   ============================================================ */

function review_link(array $o): string { return site_base() . '/r/' . rawurlencode($o['code']) . '?t=' . order_token($o); }

function rating_refresh(int $pid): void {
    $a = act_row("SELECT COUNT(*) n, COALESCE(AVG(rating), 0) a FROM reviews WHERE product_id = ? AND status = 'approved'", [$pid]);
    db()->prepare('UPDATE products SET rating = ?, reviews_count = ? WHERE id = ?')->execute([round((float)$a['a'], 1), (int)$a['n'], $pid]);
}

/** What the customer sees on the review page: the products of their delivered order. */
function review_form(string $code, string $t): array {
    $o = order_with_items(str($code, 30));
    if (!$o || $t === '' || !hash_equals(order_token($o), $t)) throw new ApiError('اللينك ده مش صحيح', 404);
    if ($o['status'] !== 'delivered') throw new ApiError('تقدر تقيّم بعد ما الطلب يوصلك');
    $done = db()->prepare('SELECT product_id, rating, comment FROM reviews WHERE order_id = ?');
    $done->execute([$o['id']]);
    $done = array_column($done->fetchAll(), null, 'product_id');
    $seen = []; $items = [];
    foreach ($o['items'] as $i) {
        if (isset($seen[$i['product_id']])) continue;
        $seen[$i['product_id']] = true;
        $d = $done[$i['product_id']] ?? null;
        $items[] = ['productId' => (int)$i['product_id'], 'name' => $i['name'], 'image' => $i['image'], 'rated' => (bool)$d, 'rating' => $d ? (int)$d['rating'] : 0, 'comment' => $d['comment'] ?? ''];
    }
    return ['code' => $o['code'], 'name' => explode(' ', trim($o['customer_name']))[0] ?? '', 'city' => $o['city'], 'items' => $items];
}

function review_submit(array $b): array {
    $o = order_with_items(str((string)($b['code'] ?? ''), 30));
    if (!$o || !hash_equals(order_token($o), (string)($b['t'] ?? ''))) throw new ApiError('اللينك ده مش صحيح', 404);
    if ($o['status'] !== 'delivered') throw new ApiError('تقدر تقيّم بعد ما الطلب يوصلك');
    $pids = array_map(fn($i) => (int)$i['product_id'], $o['items']);
    $name = preg_replace('/\s+/u', ' ', str($b['name'] ?? '', 40)) ?: (explode(' ', trim($o['customer_name']))[0] ?? 'عميل');
    $autoApprove = get_setting('reviews_auto', '0') === '1';
    $n = 0;
    foreach (array_slice((array)($b['reviews'] ?? []), 0, 50) as $rv) {
        $pid = (int)($rv['productId'] ?? 0);
        $rating = (int)($rv['rating'] ?? 0);
        if (!in_array($pid, $pids, true) || $rating < 1 || $rating > 5) continue;
        if (act_row('SELECT id FROM reviews WHERE order_id = ? AND product_id = ?', [$o['id'], $pid])) continue;
        $status = $autoApprove && $rating >= 4 ? 'approved' : 'pending';
        db()->prepare('INSERT INTO reviews (product_id, order_id, name, city, rating, comment, status) VALUES (?,?,?,?,?,?,?)')
            ->execute([$pid, $o['id'], $name, str($o['city'], 40), $rating, str($rv['comment'] ?? '', 1000), $status]);
        if ($status === 'approved') rating_refresh($pid);
        $n++;
    }
    if (!$n) throw new ApiError('اختار عدد النجوم لمنتج واحد على الأقل');
    return ['saved' => $n];
}

function reviews_admin(array $q): array {
    $status = in_array($q['status'] ?? '', ['pending', 'approved', 'hidden'], true) ? $q['status'] : 'pending';
    $st = db()->prepare("SELECT r.*, p.name product, p.image, o.code order_code FROM reviews r LEFT JOIN products p ON p.id = r.product_id LEFT JOIN orders o ON o.id = r.order_id WHERE r.status = ? ORDER BY r.id DESC LIMIT 200");
    $st->execute([$status]);
    $rows = array_map(fn($r) => ['id' => (int)$r['id'], 'productId' => (int)$r['product_id'], 'product' => $r['product'] ?? '—', 'image' => $r['image'] ?? '', 'orderCode' => $r['order_code'] ?? '',
        'name' => $r['name'], 'city' => $r['city'], 'rating' => (int)$r['rating'], 'comment' => $r['comment'], 'status' => $r['status'], 'createdAt' => utc_to_cairo($r['created_at'])], $st->fetchAll());
    $counts = db()->query('SELECT status, COUNT(*) n FROM reviews GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    $avg = act_row("SELECT COALESCE(AVG(rating),0) a, COUNT(*) n FROM reviews WHERE status = 'approved'", []);
    return ['reviews' => $rows, 'counts' => $counts, 'avg' => round((float)$avg['a'], 1), 'auto' => get_setting('reviews_auto', '0') === '1'];
}

function review_moderate(array $b): array {
    $r = act_row('SELECT r.*, p.name product FROM reviews r LEFT JOIN products p ON p.id = r.product_id WHERE r.id = ?', [(int)($b['id'] ?? 0)]);
    if (!$r) throw new ApiError('التقييم مش موجود', 404);
    $status = (string)($b['status'] ?? '');
    if ($status === 'delete') {
        db()->prepare('DELETE FROM reviews WHERE id = ?')->execute([$r['id']]);
    } else {
        if (!in_array($status, ['approved', 'hidden', 'pending'], true)) throw new ApiError('حالة مش صحيحة');
        db()->prepare('UPDATE reviews SET status = ? WHERE id = ?')->execute([$status, $r['id']]);
    }
    rating_refresh((int)$r['product_id']);
    log_activity(current_admin(), 'review.' . $status, ['approved' => 'نشر', 'hidden' => 'خفى', 'pending' => 'رجّع للمراجعة', 'delete' => 'مسح'][$status] . ' تقييم ' . $r['rating'] . '★ من ' . $r['name'] . ' على «' . ($r['product'] ?? '') . '»', 'review', (string)$r['id']);
    return reviews_admin(['status' => (string)($b['view'] ?? 'pending')]);
}


/* ============================================================
   Barcode station — /codes/ (outside the store and the dashboard)
   Own username/password, set by the owner. Prints QR labels whose code is
   <trader letters><version>-<model>[-serial], tied to products and stock.
   ============================================================ */

/** Name written on products, stock moves and the activity log for whoever is acting. */
function actor_name(): string {
    $a = current_admin();
    if ($a) return (string)$a['name'];
    $s = station_user();
    return $s ? (string)$s['name'] : '';
}

/** Upper-case letters/digits only — safe inside a code and for scanners. */
function code_part(string $v, int $max, bool $dash = false): string {
    $v = strtr($v, ['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    $v = (string)preg_replace($dash ? '/[^A-Z0-9-]/' : '/[^A-Z0-9]/', '', strtoupper($v));
    if ($dash) $v = trim((string)preg_replace('/-+/', '-', $v), '-');
    return substr($v, 0, $max);
}

function station_auth_row(): ?array {
    return act_row('SELECT * FROM station_auth WHERE id = 1', []);
}

function station_user(): ?array {
    session_boot();
    if (empty($_SESSION['station'])) return null;
    $r = station_auth_row();
    // Changing the username/password signs every open station out
    if (!$r || !hash_equals($r['ver'], (string)$_SESSION['station'])) { unset($_SESSION['station']); return null; }
    return ['id' => 0, 'name' => 'محطة الباركود (' . $r['username'] . ')', 'role' => 'station', 'username' => $r['username']];
}

function station_need(): array {
    $u = station_user();
    if (!$u) throw new ApiError('لازم تسجل دخول المحطة الأول', 401);
    return $u;
}

function station_me(): array {
    $u = station_user();
    return ['user' => $u ? $u['username'] : null, 'configured' => station_auth_row() !== null];
}

function station_login(array $b): array {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0';
    $db = db();
    $db->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([time() - 900]);
    $st = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?');
    $st->execute([$ip]);
    if ((int)$st->fetchColumn() >= 8) throw new ApiError('محاولات كتير غلط. استنى 15 دقيقة وجرّب تاني', 429);
    $r = station_auth_row();
    if (!$r) throw new ApiError('المحطة لسه متقفلة. ادخل لوحة التحكم بحساب homex ← إعدادات المتجر ← محطة الباركود وحدد اسم المستخدم والباسورد', 403);
    $user = str($b['username'] ?? '', 40);
    if (mb_strtolower($user) !== mb_strtolower($r['username']) || !password_verify((string)($b['password'] ?? ''), $r['pass_hash'])) {
        $db->prepare('INSERT INTO login_attempts (ip, at) VALUES (?, ?)')->execute([$ip, time()]);
        usleep(400000);
        throw new ApiError('اسم المستخدم أو الباسورد غلط', 401);
    }
    session_boot();
    session_regenerate_id(true);
    $_SESSION['station'] = $r['ver'];
    log_activity(station_user(), 'station.login', 'دخل محطة الباركود', 'station', '');
    return station_me();
}

function station_logout(): void {
    session_boot();
    unset($_SESSION['station']);
}

function station_write_auth(string $user, string $pass, string $by): void {
    if (!preg_match('/^[A-Za-z0-9._-]{3,40}$/', $user)) throw new ApiError('اسم المستخدم: من 3 لـ 40 حرف إنجليزي أو أرقام (مسموح . _ -)');
    validate_password($pass);
    db()->prepare('INSERT INTO station_auth (id, username, pass_hash, ver, updated_at, updated_by) VALUES (1, ?, ?, ?, ?, ?)
        ON CONFLICT(id) DO UPDATE SET username = excluded.username, pass_hash = excluded.pass_hash, ver = excluded.ver, updated_at = excluded.updated_at, updated_by = excluded.updated_by')
        ->execute([$user, password_hash($pass, PASSWORD_DEFAULT), bin2hex(random_bytes(8)), cairo_now(), $by]);
}

/** Owner, from the dashboard: see / set the station login. */
function station_status(): array {
    $r = station_auth_row();
    return ['configured' => (bool)$r, 'username' => $r['username'] ?? '', 'updatedAt' => $r['updated_at'] ?? '', 'updatedBy' => $r['updated_by'] ?? '', 'path' => '/codes/'];
}

/** The station's login is managed only from the main owner account «homex». */
/** The store owner's own login: the station tab and «صحة الموقع» are for it only. */
const MAIN_ACCOUNTS = ['homex', 'homex01'];
function is_main_account(?array $a): bool {
    return $a !== null && ($a['role'] ?? '') === 'owner' && in_array(mb_strtolower((string)$a['username']), MAIN_ACCOUNTS, true);
}

function need_station_admin(): array {
    $a = need('owner');
    if (!is_main_account($a)) throw new ApiError('الصلاحية دي لحساب homex بس', 403);
    return $a;
}

function station_set_auth(array $b): array {
    $a = need_station_admin();
    station_write_auth(str($b['username'] ?? '', 40), (string)($b['password'] ?? ''), (string)$a['name']);
    log_activity($a, 'station.auth', 'غيّر اسم مستخدم/باسورد محطة الباركود', 'station', '');
    return station_status();
}

function trader_out(array $t): array {
    return ['id' => (int)$t['id'], 'name' => $t['name'], 'prefix' => $t['prefix'], 'phone' => $t['phone'], 'note' => $t['note'], 'active' => (bool)$t['active'], 'codes' => (int)($t['codes'] ?? 0)];
}

function station_traders(): array {
    $rows = db()->query('SELECT t.*, (SELECT COUNT(*) FROM item_codes c WHERE c.trader_id = t.id) AS codes FROM code_traders t ORDER BY t.active DESC, t.name')->fetchAll();
    return array_map('trader_out', $rows);
}

function station_save_trader(array $b): array {
    $u = station_need();
    $name = str($b['name'] ?? '', 80);
    if ($name === '') throw new ApiError('اكتب اسم التاجر');
    $prefix = code_part((string)($b['prefix'] ?? ''), 2);
    if (!preg_match('/^[A-Z]{1,2}$/', $prefix)) throw new ApiError('حرف التاجر: حرف أو حرفين إنجليزي (A-Z)');
    $id = (int)($b['id'] ?? 0);
    if (act_row('SELECT id FROM code_traders WHERE prefix = ? AND id <> ?', [$prefix, $id])) throw new ApiError("الحرف «{$prefix}» متاخد لتاجر تاني");
    if ($id && ($old = act_row('SELECT prefix FROM code_traders WHERE id = ?', [$id])) && strcasecmp($old['prefix'], $prefix) !== 0
        && act_row('SELECT id FROM item_codes WHERE trader_id = ? LIMIT 1', [$id])) {
        throw new ApiError('التاجر ده اتطبعله أكواد بحرف «' . $old['prefix'] . '». مينفعش تغيّر حرفه عشان الأكواد القديمة متبوظش');
    }
    $vals = [$name, $prefix, str($b['phone'] ?? '', 30), str($b['note'] ?? '', 300), !array_key_exists('active', $b) || !empty($b['active']) ? 1 : 0];
    if ($id) db()->prepare('UPDATE code_traders SET name=?, prefix=?, phone=?, note=?, active=? WHERE id=?')->execute([...$vals, $id]);
    else db()->prepare('INSERT INTO code_traders (name, prefix, phone, note, active, created_at) VALUES (?,?,?,?,?,?)')->execute([...$vals, cairo_now()]);
    log_activity($u, 'station.trader', ($id ? 'عدّل التاجر ' : 'ضاف التاجر ') . "«{$name}» بحرف {$prefix}", 'trader', (string)($id ?: db()->lastInsertId()));
    return station_traders();
}

function station_delete_trader(int $id): array {
    $u = station_need();
    $t = act_row('SELECT * FROM code_traders WHERE id = ?', [$id]);
    if (!$t) throw new ApiError('التاجر مش موجود', 404);
    if (act_row('SELECT id FROM item_codes WHERE trader_id = ? LIMIT 1', [$id])) {
        db()->prepare('UPDATE code_traders SET active = 0 WHERE id = ?')->execute([$id]);   // keep it: old labels point to it
    } else {
        db()->prepare('DELETE FROM code_traders WHERE id = ?')->execute([$id]);
    }
    log_activity($u, 'station.trader', 'شال التاجر «' . $t['name'] . '»', 'trader', (string)$id);
    return station_traders();
}

function station_products(): array {
    $rows = db()->query('SELECT p.*, (SELECT COUNT(*) FROM item_codes c WHERE c.product_id = p.id) AS codes FROM products p ORDER BY p.id DESC')->fetchAll();
    return array_map(fn($p) => [
        'id' => (string)$p['id'], 'name' => $p['name'], 'category' => $p['category_id'], 'price' => (float)$p['price'], 'cost' => (float)$p['cost'],
        'stock' => (int)$p['stock'], 'image' => $p['image'], 'active' => (bool)$p['active'], 'sku' => $p['sku'] ?? '', 'modelNo' => $p['model_no'] ?? '',
        'brand' => $p['brand'], 'codes' => (int)$p['codes'],
    ], $rows);
}

function code_out(array $c): array {
    return ['id' => (int)$c['id'], 'code' => $c['code'], 'productId' => (string)$c['product_id'], 'product' => $c['product'] ?? '', 'trader' => $c['trader'] ?? '', 'prefix' => $c['prefix'] ?? '',
        'version' => $c['version'], 'model' => $c['model'], 'serial' => (int)$c['serial'], 'price' => $c['price'] !== null ? (float)$c['price'] : null,
        'printed' => (int)$c['printed'], 'createdAt' => $c['created_at'], 'createdBy' => $c['created_by']];
}

function station_codes(array $q): array {
    $sql = 'SELECT c.*, p.name AS product, t.name AS trader, t.prefix FROM item_codes c LEFT JOIN products p ON p.id = c.product_id LEFT JOIN code_traders t ON t.id = c.trader_id';
    $where = []; $args = [];
    $t = str($q['q'] ?? '', 60);
    if ($t !== '') { $where[] = '(c.code LIKE ? OR p.name LIKE ? OR t.name LIKE ?)'; $like = "%$t%"; array_push($args, $like, $like, $like); }
    if (!empty($q['product'])) { $where[] = 'c.product_id = ?'; $args[] = (int)$q['product']; }
    $st = db()->prepare($sql . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY c.id DESC LIMIT 150');
    $st->execute($args);
    return array_map('code_out', $st->fetchAll());
}

function station_data(): array {
    station_need();
    return ['products' => station_products(), 'categories' => categories(), 'traders' => station_traders(), 'codes' => station_codes([]), 'year' => date('y')];
}

/**
 * Makes the codes for one print job and remembers them.
 * Code = <trader letters><model number>          e.g. AM51201
 *     or <trader letters><version>-<model>          e.g. AM26-1520 (when a year/version is given)
 * with per-piece serials: AM51201-001, -002 …
 * Optionally adds the quantity to stock (goods received from that trader).
 */
function station_generate(array $b): array {
    $u = station_need();
    $p = act_row('SELECT * FROM products WHERE id = ?', [(int)($b['productId'] ?? 0)]);
    if (!$p) throw new ApiError('اختار المنتج', 404);
    $made = !empty($b['made']);   // our own manufactured goods: <year letter><MM><D><model>-HOMEX, e.g. A011HX-H1500-HOMEX
    $t = $made ? ['id' => null, 'prefix' => '', 'name' => 'تصنيع HOMEX'] : act_row('SELECT * FROM code_traders WHERE id = ?', [(int)($b['traderId'] ?? 0)]);
    if (!$t) throw new ApiError('اختار التاجر');
    $version = code_part((string)($b['version'] ?? ''), 4);   // optional
    $mfg = '';
    if ($made) {
        $d = DateTime::createFromFormat('!Y-m-d', (string)($b['date'] ?? ''));
        if (!$d) throw new ApiError('اختار تاريخ الصناعة');
        $y = (int)$d->format('Y');
        if ($y < 2026 || $y > 2052) throw new ApiError('سنة الصناعة لازم تكون من 2026 لـ 2052');
        $mfg = ($y === 2026 ? 'Z' : chr(65 + $y - 2027)) . $d->format('m') . (int)$d->format('d');
        $version = $mfg;
    }
    $model = code_part((string)($b['model'] ?? ''), 20, true);
    if ($model === '') throw new ApiError('اكتب رقم الموديل أو اضغط «رقم عشوائي»');
    $other = act_row('SELECT name FROM products WHERE model_no = ? AND id <> ? UNION ALL SELECT p.name FROM item_codes c JOIN products p ON p.id = c.product_id WHERE c.model = ? AND c.product_id <> ? LIMIT 1', [$model, $p['id'], $model, $p['id']]);
    if ($other) throw new ApiError("رقم الموديل {$model} متسجل لـ «{$other['name']}». اختار رقم تاني");
    $qty = (int)($b['qty'] ?? 0);
    if ($qty < 1 || $qty > 500) throw new ApiError('عدد الاستيكرات من 1 لـ 500');
    $price = isset($b['price']) && $b['price'] !== '' && $b['price'] !== null ? max(0, num($b['price'])) : null;
    $serial = !empty($b['serial']);
    $base = $made ? $mfg . $model . '-HOMEX' : $t['prefix'] . ($version !== '' ? $version . '-' . $model : $model);

    // The same code must never point at two different products
    $clash = act_row('SELECT c.product_id, p.name FROM item_codes c LEFT JOIN products p ON p.id = c.product_id WHERE c.base = ? AND c.product_id <> ? LIMIT 1', [$base, $p['id']]);
    if ($clash) throw new ApiError("الكود {$base} متسجل قبل كده على «{$clash['name']}». غيّر رقم الموديل");
    if (act_row('SELECT id FROM products WHERE sku = ? AND id <> ?', [$base, $p['id']])) throw new ApiError("الكود {$base} هو باركود منتج تاني");

    $db = db();
    $now = cairo_now();
    $codes = [];
    $db->beginTransaction();
    try {
        if ($serial) {
            $start = (int)$db->query('SELECT COALESCE(MAX(serial), 0) FROM item_codes WHERE base = ' . $db->quote($base))->fetchColumn();
            $ins = $db->prepare('INSERT INTO item_codes (code, base, product_id, trader_id, version, model, serial, price, printed, created_at, created_by) VALUES (?,?,?,?,?,?,?,?,1,?,?)');
            for ($i = 1; $i <= $qty; $i++) {
                $n = $start + $i;
                $code = $base . '-' . str_pad((string)$n, 3, '0', STR_PAD_LEFT);
                $ins->execute([$code, $base, $p['id'], $t['id'], $version, $model, $n, $price, $now, $u['name']]);
                $codes[] = $code;
            }
        } else {
            $db->prepare('INSERT INTO item_codes (code, base, product_id, trader_id, version, model, serial, price, printed, created_at, created_by) VALUES (?,?,?,?,?,?,0,?,?,?,?)
                ON CONFLICT(code) DO UPDATE SET printed = printed + excluded.printed, price = excluded.price')
                ->execute([$base, $base, $p['id'], $t['id'], $version, $model, $price, $qty, $now, $u['name']]);
            $codes = array_fill(0, $qty, $base);
        }
        if (!empty($b['saveModel']) && $model !== code_part((string)$p['model_no'], 20, true)) {
            $db->prepare('UPDATE products SET model_no = ? WHERE id = ?')->execute([$model, $p['id']]);
        }
        $stock = (int)$p['stock'];
        if (!empty($b['addStock'])) {
            $stock += $qty;
            $db->prepare("UPDATE products SET stock = ?, updated_at = datetime('now') WHERE id = ?")->execute([$stock, $p['id']]);
            stock_move((int)$p['id'], $p['name'], $qty, $stock, 'restock', ($made ? 'إنتاج HOMEX' : 'وارد من التاجر ' . $t['name']) . ' — كود ' . $base, $base, $u['name']);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    log_activity($u, 'station.print', "طبع {$qty} استيكر لـ «{$p['name']}» بالكود {$base}" . (!empty($b['addStock']) ? " وزوّد المخزن +{$qty} (بقى {$stock})" : ''), 'product', (string)$p['id']);
    return ['codes' => $codes, 'base' => $base, 'stock' => $stock, 'products' => station_products(), 'history' => station_codes([])];
}

/** A model number nobody uses yet (not on a product, not in a printed code). */
function station_random_number(int $digits): array {
    station_need();
    $digits = max(4, min(8, $digits ?: 5));
    $lo = 10 ** ($digits - 1); $hi = 10 ** $digits - 1;
    for ($i = 0; $i < 200; $i++) {
        $n = (string)random_int($lo, $hi);
        if (!act_row('SELECT 1 FROM products WHERE model_no = ? LIMIT 1', [$n]) && !act_row('SELECT 1 FROM item_codes WHERE model = ? LIMIT 1', [$n])) return ['number' => $n];
    }
    throw new ApiError('مش لاقي رقم فاضي، جرّب عدد أرقام أكبر');
}

/** Reprint labels already made (same codes, nothing added to stock). */
function station_reprint(array $b): array {
    station_need();
    $c = act_row('SELECT c.*, p.name AS product FROM item_codes c LEFT JOIN products p ON p.id = c.product_id WHERE c.id = ?', [(int)($b['id'] ?? 0)]);
    if (!$c) throw new ApiError('الكود مش موجود', 404);
    db()->prepare('UPDATE item_codes SET printed = printed + 1 WHERE id = ?')->execute([$c['id']]);
    return code_out($c);
}

/** Add or edit a product from the station: same table as the store, so it shows on the website when «active». */
function station_save_product(array $b): array {
    $u = station_need();
    $id = (int)($b['id'] ?? 0);
    $mn = code_part((string)($b['modelNo'] ?? ''), 20, true);
    if ($mn !== '' && ($other = act_row('SELECT name FROM products WHERE model_no = ? AND id <> ? UNION ALL SELECT p.name FROM item_codes c JOIN products p ON p.id = c.product_id WHERE c.model = ? AND c.product_id <> ? LIMIT 1', [$mn, $id, $mn, $id]))) {
        throw new ApiError("رقم الموديل {$mn} متسجل لـ «{$other['name']}». اختار رقم تاني");
    }
    $data = [];
    if ($id) {
        $row = act_row('SELECT * FROM products WHERE id = ?', [$id]);
        if (!$row) throw new ApiError('المنتج مش موجود', 404);
        $data = product_out($row, true);   // keep everything the station doesn't edit (gallery, specs, description …)
        $data['id'] = $id;
    }
    foreach (['name', 'category', 'price', 'cost', 'image', 'brand', 'modelNo', 'description'] as $k) {
        if (array_key_exists($k, $b)) $data[$k] = $b[$k];
    }
    if (array_key_exists('active', $b)) $data['active'] = !empty($b['active']);
    if (!$id) {
        $data['stock'] = max(0, (int)($b['stock'] ?? 0));
        if (!empty($data['image'])) $data['gallery'] = [$data['image']];
    } elseif (!empty($b['image']) && !in_array($b['image'], (array)($data['gallery'] ?? []), true)) {
        $data['gallery'] = array_values(array_merge([$b['image']], (array)($data['gallery'] ?? [])));
    }
    unset($data['sku']);   // never touched from here
    save_product($data);
    $pid = $id ?: (int)db()->query('SELECT MAX(id) FROM products')->fetchColumn();
    log_activity($u, $id ? 'product.update' : 'product.create', ($id ? 'عدّل المنتج ' : 'ضاف منتج جديد ') . '«' . str($data['name'] ?? '', 80) . '» من محطة الباركود' . (!$id ? ' — المخزن ' . (int)$data['stock'] . (!empty($data['active']) || !array_key_exists('active', $data) ? ' — ظاهر على الموقع' : ' — مخفي من الموقع') : ''), 'product', (string)$pid);
    return station_products();
}

/** Stock from the station: received / counted / taken out. */
function station_stock(array $b): array {
    $u = station_need();
    $p = act_row('SELECT id, name, stock FROM products WHERE id = ?', [(int)($b['productId'] ?? 0)]);
    if (!$p) throw new ApiError('المنتج مش موجود', 404);
    $mode = (string)($b['mode'] ?? '');
    $qty = (int)($b['qty'] ?? -1);
    if ($qty < 0 || $qty > 100000) throw new ApiError('اكتب كمية صحيحة');
    $note = str($b['note'] ?? '', 200);
    $old = (int)$p['stock'];
    switch ($mode) {
        case 'restock': if ($qty < 1) throw new ApiError('اكتب الكمية اللي وصلت'); $new = $old + $qty; break;
        case 'out':
        case 'damaged':
            if ($qty < 1) throw new ApiError('اكتب الكمية');
            if ($qty > $old) throw new ApiError("المخزن فيه $old بس");
            $new = $old - $qty; break;
        case 'count': $new = $qty; break;
        default: throw new ApiError('نوع الحركة مش معروف');
    }
    if ($new !== $old) {
        db()->prepare("UPDATE products SET stock = ?, updated_at = datetime('now') WHERE id = ?")->execute([$new, $p['id']]);
        stock_move((int)$p['id'], $p['name'], $new - $old, $new, $mode, $note, '', $u['name']);
        log_activity($u, 'stock.' . $mode, STOCK_REASONS[$mode] . ' — «' . $p['name'] . '» ' . ($new > $old ? '+' : '') . ($new - $old) . " (المخزن $old ← $new) من محطة الباركود" . ($note ? " — $note" : ''), 'product', (string)$p['id']);
    }
    return station_products();
}

/** Scanner lookup: a printed QR code (or a product barcode) → the product. Used by the cashier and the station. */
function code_lookup(string $code): array {
    $code = trim($code);
    if ($code === '') throw new ApiError('امسح الكود', 400);
    $hit = act_row('SELECT c.*, p.name AS product, t.name AS trader, t.prefix FROM item_codes c LEFT JOIN products p ON p.id = c.product_id LEFT JOIN code_traders t ON t.id = c.trader_id WHERE c.code = ? OR c.base = ? ORDER BY c.id DESC LIMIT 1', [$code, $code]);
    if ($hit) return code_out($hit);
    $p = act_row('SELECT id, name FROM products WHERE sku = ? OR model_no = ? LIMIT 1', [$code, code_part($code, 20)]);
    if ($p) return ['id' => 0, 'code' => $code, 'productId' => (string)$p['id'], 'product' => $p['name'], 'trader' => '', 'prefix' => '', 'version' => '', 'model' => '', 'serial' => 0, 'price' => null, 'printed' => 0, 'createdAt' => '', 'createdBy' => ''];
    throw new ApiError('مفيش منتج بالكود ده', 404);
}
