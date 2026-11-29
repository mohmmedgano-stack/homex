<?php
/**
 * HOMEX API — single entry point: /api/?r=<route>
 * Storage: SQLite + uploads kept OUTSIDE the web root (survives every deploy).
 */
declare(strict_types=1);
require __DIR__ . '/lib.php';

$r = $_GET['r'] ?? '';
$m = $_SERVER['REQUEST_METHOD'];
try { monitor_begin("$m $r"); } catch (Throwable $e) { error_log('[homex] monitor: ' . $e->getMessage()); }
// Anything saved may change what visitors see (products, prices, stock, banners, settings): drop the ready-made copies
if ($m === 'POST' && !in_array($r, ['visit', 'log-client', 'return-lookup'], true)) {
    register_shutdown_function(function () {
        if ((int)(http_response_code() ?: 200) < 400) pagecache_clear();
    });
}

try {
    if ($m === 'GET' && in_array($r, ['catalog', 'settings', 'me'], true)) daily_backup();
    try { activity_begin("$m $r"); } catch (ApiError $e) { throw $e; } catch (Throwable $e) { error_log("[homex] activity: " . $e->getMessage()); }
    switch ("$m $r") {
        /* ---------- public ---------- */
        case 'GET settings':   $d = public_settings(); pagecache_json('settings', $d); ok($d); break;
        case 'GET catalog':    $d = catalog(); pagecache_json('catalog', $d); ok($d); break;
        case 'POST order':     rate_limit('order', 30, 3600); ok(create_order(body())); break;
        case 'GET img':        serve_image($_GET['f'] ?? ''); break;
        case 'GET dealers':    ok(dealers_public()); break;
        case 'GET review-form': ok(review_form((string)($_GET['code'] ?? ''), (string)($_GET['t'] ?? ''))); break;
        case 'POST review':    rate_limit('review', 10, 3600); ok(review_submit(body())); break;
        case 'GET reviews':    ok(product_reviews((int)($_GET['product'] ?? 0))); break;
        case 'GET order-view': ok(order_view((string)($_GET['code'] ?? ''), (string)($_GET['t'] ?? ''))); break;
        case 'POST paymob-callback': ok(paymob_callback()); break;
        case 'GET paymob-return': paymob_return(); break;
        case 'GET kashier-return': kashier_return(); break;
        case 'POST kashier-webhook': ok(kashier_webhook()); break;
        case 'GET fawry-return': fawry_return(); break;
        case 'POST fawry-callback': ok(fawry_callback()); break;
        case 'POST coupon-check': rate_limit('coupon', 30, 600); ok(coupon_check(body())); break;
        case 'POST cart-save':  rate_limit('cart', 150, 3600); ok(cart_save(body())); break;
        case 'POST dealer-click': rate_limit('dealer', 60, 3600); ok(dealer_click(body())); break;
        case 'POST return-lookup': ok(returns_lookup(body())); break;
        case 'POST registry':      rate_limit('registry', 6, 3600); ok(registry_create(body())); break;
        case 'GET registry':       ok(registry_get($_GET)); break;
        case 'POST registry/update': ok(registry_update(body())); break;
        case 'POST return-request': ok(returns_submit()); break;
        case 'POST visit':         ok(visit_record(body())); break;
        case 'POST log-client':    ok(client_log(body())); break;
        case 'GET ping':           ok(monitor_ping()); break;

        /* ---------- auth ---------- */
        case 'GET me':         ok(me()); break;
        case 'POST setup':     rate_limit('setup', 5, 3600); ok(setup_first_admin(body())); break;
        case 'POST login':     ok(login(body())); break;
        case 'POST logout':    logout(); ok(true); break;
        case 'POST password':  rate_limit('password', 10, 3600); ok(change_own_password(body())); break;

        /* ---------- barcode station (/codes/) — its own login ---------- */
        case 'GET station/me':          ok(station_me()); break;
        case 'POST station/login':      ok(station_login(body())); break;
        case 'POST station/logout':     station_logout(); ok(true); break;
        case 'GET station/data':        ok(station_data()); break;
        case 'GET station/codes':       station_need(); ok(station_codes($_GET)); break;
        case 'GET station/lookup':      station_need(); ok(code_lookup((string)($_GET['code'] ?? ''))); break;
        case 'POST station/trader':     ok(station_save_trader(body())); break;
        case 'POST station/trader-delete': ok(station_delete_trader((int)(body()['id'] ?? 0))); break;
        case 'POST station/generate':   ok(station_generate(body())); break;
        case 'GET station/random-number': ok(station_random_number((int)($_GET['digits'] ?? 5))); break;
        case 'POST station/reprint':    ok(station_reprint(body())); break;
        case 'POST station/product':    ok(station_save_product(body())); break;
        case 'POST station/stock':      ok(station_stock(body())); break;
        case 'POST station/upload':     station_need(); ok(upload_image('img')); break;
        case 'GET admin/station':       need_station_admin(); ok(station_status()); break;
        case 'POST admin/station':      ok(station_set_auth(body())); break;
        case 'GET admin/code-lookup':   need(); ok(code_lookup((string)($_GET['code'] ?? ''))); break;

        /* ---------- admin: products & categories ---------- */
        case 'GET admin/products':     need(); ok(admin_products()); break;
        case 'POST admin/product':     need(); ok(save_product(body())); break;
        case 'POST admin/product-delete': need(); ok(delete_row('products', (int)(body()['id'] ?? 0))); break;
        case 'POST admin/upload':      need(); ok(upload_image('img')); break;
        case 'GET admin/categories':   need(); ok(categories(true)); break;
        case 'POST admin/category':    need(); ok(save_category(body())); break;
        case 'POST admin/categories-order': need(); ok(reorder_categories(body())); break;
        case 'POST admin/category-delete': need(); ok(delete_category((string)(body()['id'] ?? ''))); break;

        case 'GET admin/reviews':      need(); ok(reviews_admin($_GET)); break;
        case 'POST admin/review':      need(); ok(review_moderate(body())); break;
        case 'GET admin/coupons':      need(); ok(coupons_admin()); break;
        case 'POST admin/coupon':      need('owner'); ok(save_coupon(body())); break;
        case 'POST admin/coupon-delete': need('owner'); ok(delete_coupon((int)(body()['id'] ?? 0))); break;
        case 'GET admin/carts':        need(); ok(carts_admin($_GET)); break;
        case 'GET admin/visitors':     need(); ok(admin_visitors($_GET)); break;
        case 'GET admin/return-photo': need(); returns_photo((string)($_GET['f'] ?? '')); break;
        case 'GET admin/health':       need_station_admin(); ok(admin_health($_GET)); break;
        case 'POST admin/cart':        need(); ok(cart_update(body())); break;
        case 'GET admin/orders-pulse': need(); ok(orders_pulse()); break;
        case 'GET admin/returns':      need(); ok(admin_returns($_GET)); break;
        case 'GET admin/registries':   need(); ok(admin_registries()); break;
        case 'POST admin/return':      need(); ok(admin_return_update(body())); break;
        case 'POST admin/wa-test':     need('owner'); ok(wa_test()); break;
        case 'POST admin/email-test':  need('owner'); ok(test_email(body())); break;
        case 'POST admin/capi-test':   need('owner'); ok(capi_test(body())); break;
        case 'POST admin/wa-cloud-test': need('owner'); ok(test_wa_cloud(body())); break;
        case 'GET admin/backups':      need('owner'); ok(list_backups()); break;
        case 'POST admin/backup-now':  need('owner'); $n = make_backup('manual'); log_activity(current_admin(), 'backup.create', 'عمل نسخة احتياطية يدوي ' . $n, 'backup'); ok(list_backups()); break;
        case 'GET admin/backup-download': need('owner'); download_backup((string)($_GET['f'] ?? '')); break;
        case 'GET admin/images-download': need('owner'); download_images(); break;
        case 'POST admin/backup-restore': need('owner'); ok(restore_backup()); break;
        case 'GET admin/activity':     need('owner'); ok(activity_list($_GET)); break;

        /* ---------- admin: cashier & inventory ---------- */
        case 'POST admin/pos-sale':     need(); ok(pos_sale(body())); break;
        case 'GET admin/pos-day':       need(); ok(pos_day($_GET)); break;
        case 'GET admin/pos-receipt':   need(); ok(pos_receipt((string)($_GET['code'] ?? ''))); break;
        case 'GET admin/pos-search':   need(); ok(pos_search($_GET)); break;
        case 'POST admin/auto-skus':   need(); ok(auto_skus(body())); break;
        case 'POST admin/pos-return':   need(); ok(pos_void(body())); break;
        case 'POST admin/stock-adjust': need(); ok(stock_adjust(body())); break;
        case 'GET admin/stock-moves':   need(); ok(stock_moves_list($_GET)); break;

        /* ---------- admin: site pages ---------- */
        case 'GET admin/pages':        need(); ok(site_pages(true, public_settings()['store_name'])); break;
        case 'POST admin/page':        need(); ok(save_page(body())); break;
        case 'POST admin/page-delete': need(); ok(delete_page((string)(body()['slug'] ?? ''))); break;
        case 'POST admin/pages-order': need(); ok(reorder_pages(body())); break;

        /* ---------- admin: home slider ---------- */
        case 'GET admin/banners':      need(); ok(banners(true)); break;
        case 'POST admin/banner':      need(); ok(save_banner(body())); break;
        case 'POST admin/banner-delete': need(); ok(delete_banner((int)(body()['id'] ?? 0))); break;
        case 'POST admin/banners-order': need(); ok(reorder_banners(body())); break;

        /* ---------- admin: dealers ---------- */
        case 'GET admin/dealers':      need(); ok(dealers_admin()); break;
        case 'POST admin/dealer':      need(); ok(save_dealer(body())); break;
        case 'POST admin/dealer-delete': need(); ok(delete_dealer((int)(body()['id'] ?? 0))); break;

        /* ---------- admin: orders ---------- */
        case 'GET admin/orders':       need(); ok(admin_orders($_GET)); break;
        case 'POST admin/order-status': need(); ok(set_order_status(body())); break;
        case 'POST admin/order-tracking': need(); ok(set_tracking(body())); break;
        case 'POST admin/bosta-create': need(); ok(bosta_create(body())); break;
        case 'GET admin/bosta-districts': need(); ok(bosta_districts($_GET)); break;
        case 'POST admin/bosta-test':  need('owner'); ok(bosta_test()); break;
        case 'POST admin/order-delete': need('owner'); ok(delete_order(body())); break;
        case 'GET admin/orders-export': need(); export_orders($_GET); break;

        /* ---------- admin: accounting ---------- */
        case 'GET admin/summary':      need(); ok(summary($_GET['from'] ?? null, $_GET['to'] ?? null)); break;
        case 'GET admin/expenses':     need(); ok(expenses($_GET['from'] ?? null, $_GET['to'] ?? null)); break;
        case 'POST admin/expense':     need(); ok(save_expense(body())); break;
        case 'POST admin/expense-delete': need(); ok(delete_row('expenses', (int)(body()['id'] ?? 0))); break;

        /* ---------- admin: settings & users (owner only) ---------- */
        case 'GET admin/settings':     need(); ok(all_settings()); break;
        case 'POST admin/settings':    need('owner'); ok(save_settings(body())); break;
        case 'GET admin/admins':       need('owner'); ok(list_admins()); break;
        case 'POST admin/admin':       need('owner'); ok(save_admin(body())); break;
        case 'POST admin/admin-delete': need('owner'); ok(delete_admin((int)(body()['id'] ?? 0))); break;

        default: fail('مسار غير معروف', 404);
    }
} catch (ApiError $e) {
    if (preg_match('/paymob|kashier|fawry/', $r)) app_log('warning', 'payment', $e->getMessage(), ['route' => "$m $r"]);
    fail($e->getMessage(), $e->getCode() ?: 400);
} catch (Throwable $e) {
    error_log('[homex] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    app_log(preg_match('/paymob|kashier|fawry/', $r) ? 'critical' : 'error', preg_match('/paymob|kashier|fawry/', $r) ? 'payment' : 'server',
        $e->getMessage(), ['route' => "$m $r", 'file' => basename($e->getFile()) . ':' . $e->getLine()]);
    fail('حصل خطأ في السيرفر، جرّب تاني', 500);
}
