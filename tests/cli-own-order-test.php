<?php
/**
 * The customer's own unpaid order and the order limit, and new tiles after a refused date.
 *
 * Run: wp eval-file wp-content/plugins/ship-today-delivery-dates/tests/cli-own-order-test.php
 * Settings are replaced for this process only; the orders and the product it creates are deleted.
 */

if (!defined('ABSPATH')) {
    exit;
}

$fail  = 0;
$check = function ($label, $got, $want) use (&$fail) {
    $ok    = $got === $want;
    $fail += $ok ? 0 : 1;
    printf("%s  %-62s %s%s\n", $ok ? 'OK  ' : 'FAIL', $label, wp_json_encode($got), $ok ? '' : '  (expected: ' . wp_json_encode($want) . ')');
};

$tz = new DateTimeZone('Europe/Warsaw');
// Monday 2027-03-01, Mon-Fri until 14:00, limit 2
$options = [
    'delivery_days'       => [1, 2, 3, 4, 5],
    'cutoff_times'        => array_fill(1, 5, '14:00'),
    'cutoff_offsets'      => [],
    'country_code'        => 'PL',
    'checkout_enabled'    => true,
    'checkout_max_orders' => 2,
];
add_filter('pre_option_stdd_options', function () use (&$options) {
    return $options;
});
add_filter('pre_option_stdd_method_schedules', function () {
    return [];
});
add_filter('pre_option_timezone_string', function () {
    return 'Europe/Warsaw';
});
add_filter('stdd_now', function () use ($tz) {
    return new DateTimeImmutable('2027-03-01 09:00', $tz);
}, 99);
add_filter('pre_wp_mail', '__return_false');

$plugin = STDD_Plugin::instance();
$cache  = new ReflectionProperty($plugin, 'schedule');
$cache->setAccessible(true);
$limit = function ($max) use (&$options, $cache, $plugin) {
    $options['checkout_max_orders'] = $max;
    $cache->setValue($plugin, null);
    STDD_Schedule::reset_order_counts();
};
$limit(2);

$checkout = new STDD_Checkout($plugin);
$blocks   = new STDD_Checkout_Blocks($plugin, $checkout);

$product = new WC_Product_Simple();
$product->set_name('stdd test');
$product->set_regular_price('10');
$product->save();

wc_load_cart();
$session = WC()->session;
WC()->session = new WC_Session_Handler();
WC()->cart->empty_cart();
$item = WC()->cart->add_to_cart($product->get_id(), 1);
WC()->cart->calculate_totals();
add_filter('woocommerce_cart_needs_shipping', '__return_true');

$orders = [];
$place  = function ($status, $hash = '') use (&$orders) {
    $order = wc_create_order(['status' => 'checkout-draft']);
    $order->update_meta_data(STDD_Checkout::META_SHIP, '2027-03-01');
    $order->set_cart_hash($hash);
    $order->save();
    $order->update_status($status);
    $orders[] = $order;

    return $order;
};

// The classic validation of an order for 2027-03-01: '' when accepted, else the error code and its notice data
$classic = function () use ($checkout) {
    $_POST  = [STDD_Checkout::RENDERED => '1', STDD_Checkout::FIELD => '2027-03-01'];
    $errors = new WP_Error();
    STDD_Schedule::reset_order_counts();
    $checkout->validate([], $errors);
    $checkout->release_locks();
    $_POST = [];

    return $errors->has_errors() ? $errors->get_error_data() : '';
};
// The Store API validation of the order it is about to save
$store = function (WC_Order $order) use ($blocks, $checkout) {
    STDD_Schedule::reset_order_counts();
    try {
        $blocks->validate_and_save($order, ['extensions' => ['stdd' => ['rendered' => true, 'ship_date' => '2027-03-01']]]);
        $result = '';
    } catch (Exception $e) {
        $result = $e->getErrorCode();
    }
    $checkout->release_locks();
    if (method_exists($checkout, 'saving_order')) {
        $checkout->saving_order(0);
    }

    return $result;
};
$tile = function () use ($blocks) {
    STDD_Schedule::reset_order_counts();
    $first = $blocks->script_data()['tiles'][0];

    return $first['value'];
};

try {
    $place('processing');
    $own = $place('pending', WC()->cart->get_cart_hash());
    WC()->session->set('order_awaiting_payment', $own->get_id());

    $check('same cart: the classic checkout may pay the own order again', $classic(), '');
    $check('same cart: the day stays on the customer\'s tiles', $tile(), '2027-03-01');
    $check('same cart: the Store API saves the own order again', $store($own), '');

    $draft = wc_create_order(['status' => 'checkout-draft']);
    $orders[] = $draft;
    $check('Store API creates a new order instead: refused', $store($draft), 'stdd_slot_unavailable');

    WC()->cart->set_quantity($item, 2);
    WC()->cart->calculate_totals();
    $check('changed cart: the classic checkout would make a 3rd order', $classic(), ['stdd-unavailable' => '1']);
    $check('changed cart: the day is not offered', $tile(), '2027-03-02');

    $own->update_status('failed');
    $check('a failed order takes no place: the day is free', $classic(), '');
    $place('processing');
    $check('failed own order, day filled by others: refused', $classic(), ['stdd-unavailable' => '1']);

    // Early in a request (init of an admin-ajax call) orders cannot be loaded yet
    $wrong = [];
    add_action('doing_it_wrong_run', $spy = function ($function) use (&$wrong) {
        $wrong[] = $function;
    });
    add_filter('doing_it_wrong_trigger_error', '__return_false');
    $registered = $GLOBALS['wp_actions']['woocommerce_after_register_post_type'];
    unset($GLOBALS['wp_actions']['woocommerce_after_register_post_type']);
    $checkout->ignore_own_order();
    $GLOBALS['wp_actions']['woocommerce_after_register_post_type'] = $registered;
    $check('before the order types exist: no wc_get_order()', in_array('wc_get_order', $wrong, true), false);

    // The editor preview is not computed on init, only for the block editor
    $computed = 0;
    add_filter('stdd_slots', $count = function ($slots) use (&$computed) {
        $computed++;

        return $slots;
    });
    $screen = $GLOBALS['current_screen'] ?? null;
    $GLOBALS['current_screen'] = new class {
        public function in_admin()
        {
            return true;
        }
    };
    $blocks->register_block();
    $GLOBALS['current_screen'] = $screen;
    $check('admin request, init: no slots computed', $computed, 0);
    if (method_exists($blocks, 'add_editor_data')) {
        $blocks->add_editor_data();
    }
    $inline = implode('', (array) wp_scripts()->get_data('stdd-ship-date-editor', 'before'));
    $check('block editor: the preview data is there', [$computed > 0, false !== strpos($inline, 'window.stddShipDateEditor')], [true, true]);
    remove_filter('stdd_slots', $count);
    remove_action('doing_it_wrong_run', $spy);
    remove_filter('doing_it_wrong_trigger_error', '__return_false');

    // Without a limit: new tiles only when asked for after a refused date
    $limit(0);
    $options['excluded_dates'] = '01-03-2027';
    $limit(0);
    $data = function ($post_data) use ($checkout) {
        $_POST     = ['post_data' => $post_data];
        $fragments = $checkout->checkout_fragments([]);
        $_POST     = [];
        preg_match('#<script[^>]*>(.*)</script>#s', $fragments['#stdd-checkout-data'] ?? '', $m);

        return isset($m[1]) ? json_decode(trim($m[1]), true) : null;
    };
    $check('no limit, excluded date: refused with the mark', $classic(), ['stdd-unavailable' => '1']);
    $check('no limit, ordinary update: no tiles sent', $data('stdd_ship_date=2027-03-01'), null);
    $new = $data('stdd_ship_date=2027-03-01&stdd_refresh=1');
    $check('no limit, asked: tiles without the date', [$new['tiles'][0]['value'], $new['gone'] ?? '', isset($new['unavailable']), isset($new['refresh'])], ['2027-03-02', '2027-03-01', true, false]);
    $asked = new ReflectionProperty($blocks, 'fresh_tiles');
    $asked->setAccessible(true);
    $check('no limit, block: nothing without the request', $blocks->cart_data(), []);
    $asked->setValue($blocks, true);
    $check('no limit, block: tiles on request', $blocks->cart_data()['tiles'][0]['value'] ?? '', '2027-03-02');

    $check('uninstall removes the stale button transients', false !== strpos((string) file_get_contents(dirname(__DIR__) . '/uninstall.php'), '_transient_stdd_close_stale_'), true);
} finally {
    foreach ($orders as $order) {
        $order->delete(true);
    }
    WC()->cart->empty_cart();
    WC()->session = $session;
    $product->delete(true);
    STDD_Schedule::ignore_order(0);
}

echo $fail ? "\n{$fail} failed\n" : "\nAll cases OK\n";

if ($fail && defined('WP_CLI') && WP_CLI) {
    WP_CLI::halt(1);
}
