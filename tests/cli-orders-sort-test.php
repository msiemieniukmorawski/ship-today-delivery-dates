<?php
/**
 * Sorting of the orders list by ship date (HPOS list table and the legacy posts list).
 *
 * Run: wp eval-file wp-content/plugins/ship-today-delivery-dates/tests/cli-orders-sort-test.php [posts]
 * Creates a few orders with dates far ahead and deletes them. Without arguments it uses the active order storage, with
 * "posts" the legacy posts storage, for this process only. Saved settings are not changed.
 */

if (!defined('ABSPATH')) {
    exit;
}

$legacy = in_array('posts', $args ?? [], true);
if ($legacy) {
    add_filter('pre_option_woocommerce_custom_orders_table_enabled', function () {
        return 'no';
    }, 99);
}

$fail  = 0;
$check = function ($label, $got, $want) use (&$fail) {
    $ok    = $got === $want;
    $fail += $ok ? 0 : 1;
    printf("%s  %-44s %s%s\n", $ok ? 'OK  ' : 'FAIL', $label, wp_json_encode($got), $ok ? '' : '  (expected: ' . wp_json_encode($want) . ')');
};

$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) $admins[0]);
add_filter('pre_wp_mail', '__return_false');

// The list hooks exist only with the module on: register them for this process if it is off.
if (!has_filter('woocommerce_order_list_table_prepare_items_query_args')) {
    add_filter('option_stdd_options', $on = function ($o) {
        return ['checkout_enabled' => true, 'checkout_list_column' => true] + (array) $o;
    });
    add_filter('default_option_stdd_options', $on);
    new STDD_Checkout(STDD_Plugin::instance());
}

$orders = [];
$make   = function ($ship, $status = 'processing') use (&$orders) {
    $order = wc_create_order();
    $order->set_billing_first_name('Stddsorttest');
    // One creation time for all, so only the plugin can order the ties.
    $order->set_date_created('2026-01-01 12:00:00');
    if ('' !== $ship) {
        $order->update_meta_data(STDD_Checkout::META_SHIP, $ship);
    }
    $order->set_status($status);
    $order->save();
    $orders[] = $order->get_id();

    return $order->get_id();
};

try {
    echo 'storage: ' . (\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'HPOS' : 'posts') . "\n";

    $b    = $make('2031-03-05');
    $none = $make('');
    $a    = $make('2031-03-03');
    $c    = $make('2031-03-07', 'completed');
    $b2   = $make('2031-03-05');
    $b3   = $make('2031-03-05');

    $asc  = [$a, $b, $b2, $b3, $c];
    $desc = [$c, $b3, $b2, $b, $a];

    if ($legacy) {
        set_current_screen('edit-shop_order');
        $list = function (array $get, $per_page = 50) use (&$orders) {
            $_GET  = $get;
            $query = new WP_Query(apply_filters('request', $get + [
                'post_type'      => 'shop_order',
                'post_status'    => array_keys(wc_get_order_statuses()),
                'post__in'       => $orders,
                'posts_per_page' => $per_page,
                'fields'         => 'ids',
            ]));

            return array_map('intval', $query->posts);
        };
    } else {
        require_once ABSPATH . 'wp-admin/includes/admin.php';
        require_once WC()->plugin_path() . '/includes/admin/wc-admin-functions.php';
        set_current_screen(wc_get_page_screen_id('shop-order'));
        $table = wc_get_container()->get(\Automattic\WooCommerce\Internal\Admin\Orders\ListTable::class);
        $table->setup(['order_type' => 'shop_order']);
        $list = function (array $get, $per_page = 50) use ($table) {
            $limit = function () use ($per_page) {
                return $per_page;
            };
            add_filter('edit_shop_order_per_page', $limit);
            $_GET     = $get + ['s' => 'Stddsorttest'];
            $_REQUEST = $_GET;
            $table->prepare_items();
            remove_filter('edit_shop_order_per_page', $limit);

            return array_map(function ($order) {
                return $order->get_id();
            }, array_values($table->items));
        };
    }

    $sort = ['orderby' => 'stdd_ship'];
    $check('asc (undated order hidden)', $list($sort + ['order' => 'asc']), $asc);
    $check('desc', $list($sort + ['order' => 'desc']), $desc);
    $check('upper case ASC', $list($sort + ['order' => 'ASC']), $asc);
    $check('no order: asc', $list($sort), $asc);
    $check('junk order: asc', $list($sort + ['order' => 'sideways']), $asc);
    $check('array order: asc', $list($sort + ['order' => ['desc']]), $asc);

    foreach (['asc' => $asc, 'desc' => $desc] as $direction => $want) {
        $get   = $sort + ['order' => $direction];
        $pages = [];
        foreach ([1, 2, 3] as $page) {
            $pages = array_merge($pages, $list($get + ['paged' => $page], 2));
        }
        $check("{$direction} over 3 pages", $pages, $want);
    }

    $day = ['stdd_ship_filter' => '2031-03-05', 'order' => 'asc'];
    $check('with the date filter', $list($sort + $day), [$b, $b2, $b3]);
    $status = $legacy ? ['post_status' => 'wc-completed'] : ['status' => 'wc-completed'];
    $check('with a status', $list($sort + $status + ['order' => 'desc']), [$c]);

    $by_id = $asc;
    $by_id[] = $none;
    sort($by_id);
    $check('another column keeps its order', $list(['orderby' => 'ID', 'order' => 'asc']), $by_id);
} finally {
    foreach ($orders as $id) {
        $order = wc_get_order($id);
        if ($order) {
            $order->delete(true);
        }
    }
}

echo $fail ? "\n{$fail} failed\n" : "\nAll cases OK\n";

if ($fail && defined('WP_CLI') && WP_CLI) {
    WP_CLI::halt(1);
}
