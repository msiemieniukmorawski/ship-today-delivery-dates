<?php
/**
 * The "No more shipping today" button.
 *
 * Run: wp eval-file wp-content/plugins/ship-today-delivery-dates/tests/cli-close-today-test.php
 * Needs PL holidays for 2026 and a WooCommerce shipping method (env:seed). Settings are replaced for this process only,
 * the closed date option is restored and the test order is deleted.
 */

if (!defined('ABSPATH')) {
    exit;
}

$fail  = 0;
$check = function ($label, $got, $want) use (&$fail) {
    $ok    = $got === $want;
    $fail += $ok ? 0 : 1;
    printf("%s  %-52s %s%s\n", $ok ? 'OK  ' : 'FAIL', $label, wp_json_encode($got), $ok ? '' : '  (expected: ' . wp_json_encode($want) . ')');
};

$plugin = STDD_Plugin::instance();
$prop   = function ($name) use ($plugin) {
    $property = new ReflectionProperty($plugin, $name);
    $property->setAccessible(true);

    return $property;
};
$reset  = function () use ($prop, $plugin) {
    $prop('schedule')->setValue($plugin, null);
};

// Mon-Fri until 14:00, the same day.
$options = [
    'delivery_days'        => [1, 2, 3, 4, 5],
    'cutoff_times'         => array_fill(1, 5, '14:00'),
    'cutoff_offsets'       => [],
    'country_code'         => 'PL',
    'checkout_enabled'     => true,
    'checkout_list_column' => true,
    'visibility_mode'      => 'always',
];
$methods = [];
add_filter('pre_option_stdd_options', function () use (&$options) {
    return $options;
});
add_filter('pre_option_stdd_method_schedules', function () use (&$methods) {
    return $methods;
});
add_filter('pre_option_timezone_string', function () {
    return 'Europe/Warsaw';
});
$clock = '';
add_filter('stdd_now', function () use (&$clock) {
    return new DateTimeImmutable($clock, new DateTimeZone('Europe/Warsaw'));
}, 99);
$at = function ($now) use (&$clock, $reset) {
    $clock = $now;
    $reset();
};

$events = [];
foreach (['stdd_shipping_closed', 'stdd_shipping_reopened', 'stdd_purge_cache'] as $hook) {
    add_action($hook, function ($day = '') use (&$events, $hook) {
        $events[] = trim($hook . ' ' . $day);
    });
}

$button   = $prop('close_today')->getValue($plugin);
$checkout = new STDD_Checkout($plugin);
$before   = get_option(STDD_Close_Today::OPTION, null);
delete_option(STDD_Close_Today::OPTION);
$orders = [];

// Ship date and cutoff of the nearest slot.
$next = function ($method = null) use ($plugin) {
    $slot = $plugin->schedule($method)->slots(1)[0] ?? null;

    return $slot ? $slot['ship']->format('Y-m-d') . ' until ' . $slot['cutoff']->format('d.m H:i') : '-';
};

try {
    // Monday
    $at('2026-10-19 10:00');
    $check('open: today is the first date', $next(), '2026-10-19 until 19.10 14:00');
    $check('open: button offered', [$button->can_close(), $button->is_closed()], [true, false]);
    $events = [];
    $button->close();
    $button->close();
    $check('closed: the option holds the date', get_option(STDD_Close_Today::OPTION), '2026-10-19');
    $check('closed twice: one hook, one purge', $events, ['stdd_purge_cache', 'stdd_shipping_closed 2026-10-19']);
    $check('closed: next date', $next(), '2026-10-20 until 20.10 14:00');
    $check('closed: like an excluded date', [$plugin->schedule()->is_excluded_date('2026-10-19'), stdd_is_blocked_date('2026-10-19')], [true, true]);
    $check('closed: server validation rejects today', null === $checkout->find_slot('2026-10-19', null, ''), true);
    $widget = html_entity_decode(do_shortcode('[stdd_notice]'), ENT_QUOTES);
    $check('closed: widget data without today', [false !== strpos($widget, '"ship_ymd":"2026-10-20"'), strpos($widget, '"ship_ymd":"2026-10-19"')], [true, false]);
    $filter = $checkout->filter_dates();
    $check('closed: orders filter keeps today, not nearest', [in_array('2026-10-19', $filter['dates'], true), $filter['nearest']], [true, '2026-10-20']);

    // Block checkout tiles
    $blocks = new ReflectionProperty($plugin, 'checkout_blocks');
    $blocks->setAccessible(true);
    $tiles = array_column($blocks->getValue($plugin) ? $blocks->getValue($plugin)->script_data()['tiles'] : (new STDD_Checkout_Blocks($plugin, $checkout))->script_data()['tiles'], 'value');
    $check('closed: block checkout tiles without today', [$tiles[0] ?? '', in_array('2026-10-19', $tiles, true)], ['2026-10-20', false]);

    // The notice above the orders list, HPOS and posts screens
    require_once ABSPATH . 'wp-admin/includes/admin.php';
    wp_set_current_user((int) get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0]);
    foreach (['woocommerce_page_wc-orders' => 'HPOS', 'edit-shop_order' => 'posts'] as $screen => $label) {
        set_current_screen($screen);
        ob_start();
        $button->orders_list_notice();
        $check("closed: notice on the {$label} orders list", false !== strpos((string) ob_get_clean(), 'value="reopen"'), true);
    }

    $order = wc_create_order();
    $order->update_meta_data(STDD_Checkout::META_SHIP, '2026-10-19');
    $order->set_status('processing');
    $order->save();
    $orders[] = $order->get_id();
    STDD_Schedule::reset_order_counts();
    ob_start();
    $button->settings_panel();
    $panel = ob_get_clean();
    $check('closed: panel counts the order, links the list', [false !== strpos($panel, '1 '), false !== strpos($panel, 'stdd_ship_filter=2026-10-19'), false !== strpos($panel, 'value="reopen"')], [true, true, true]);
    $check('closed: the order keeps its date', wc_get_order($order->get_id())->get_meta(STDD_Checkout::META_SHIP), '2026-10-19');

    $events = [];
    $button->reopen();
    $button->reopen();
    $check('reopened: today is back', $next(), '2026-10-19 until 19.10 14:00');
    $check('reopened twice: one hook, one purge', $events, ['stdd_purge_cache', 'stdd_shipping_reopened 2026-10-19']);
    $check('reopened: no option left', get_option(STDD_Close_Today::OPTION, 'none'), 'none');

    // Midnight in the shop timezone
    $button->close();
    $at('2026-10-19 23:59:59');
    $check('23:59:59: still closed', $button->is_closed(), true);
    $at('2026-10-20 00:00:00');
    $check('00:00: expired by itself', [$button->is_closed(), $next()], [false, '2026-10-20 until 20.10 14:00']);
    $check('00:00: yesterday is not marked any more', $plugin->schedule()->is_excluded_date('2026-10-19'), false);
    // 22:30 UTC on the 20th is already the 21st in Warsaw.
    $clock = '2026-10-20 22:30:00 UTC';
    add_filter('stdd_now', $utc = function () {
        return new DateTimeImmutable('2026-10-20 22:30:00', new DateTimeZone('UTC'));
    }, 100);
    $reset();
    $button->close();
    $check('the date is taken in the shop timezone', get_option(STDD_Close_Today::OPTION), '2026-10-21');
    remove_filter('stdd_now', $utc, 100);
    delete_option(STDD_Close_Today::OPTION);

    // A later ship day whose cutoff is today stays.
    $options = ['delivery_days' => [2], 'cutoff_times' => [2 => '20:00'], 'cutoff_offsets' => [2 => 1]] + $options;
    $at('2026-10-19 10:00');
    $check('not a ship day: no button', $button->can_close(), false);
    $button->close();
    $check('not a ship day: nothing is stored', get_option(STDD_Close_Today::OPTION, 'none'), 'none');
    $options['delivery_days']  = [1, 2];
    $options['cutoff_times']   = [1 => '14:00', 2 => '20:00'];
    $reset();
    $button->close();
    $check('cutoff today, shipping tomorrow: unchanged', $next(), '2026-10-20 until 19.10 20:00');
    delete_option(STDD_Close_Today::OPTION);

    // Saturday as an extra shipping date
    $options = ['delivery_days' => [1, 2, 3, 4, 5], 'cutoff_times' => array_fill(1, 5, '14:00'), 'cutoff_offsets' => [], 'extra_ship_dates' => '17-10-2026 12:00'] + $options;
    $at('2026-10-17 09:00');
    $check('extra day: open', $next(), '2026-10-17 until 17.10 12:00');
    $button->close();
    $check('extra day: closed wins', $next(), '2026-10-19 until 19.10 14:00');
    delete_option(STDD_Close_Today::OPTION);

    // A method that ships on Saturdays, the main schedule does not.
    $options['extra_ship_dates'] = '';
    $key = array_keys($plugin->shipping_methods())[0];
    $methods = [$key => ['enabled' => 1, 'delivery_days' => [6], 'cutoff_times' => [6 => '12:00'], 'cutoff_offsets' => []]];
    $at('2026-10-17 09:00');
    $check('method only: button offered', [$plugin->schedule()->is_shipping_day($plugin->schedule()->now()), $button->can_close()], [false, true]);
    $check('method: open', $next($key), '2026-10-17 until 17.10 12:00');
    $button->close();
    $check('method: closed too', $next($key), '2026-10-24 until 24.10 12:00');
    delete_option(STDD_Close_Today::OPTION);
    $methods = [];

    // The request handler
    $at('2026-10-19 10:00');
    $stop = function ($message) {
        throw new RuntimeException($message);
    };
    // Before the WP-CLI filter, which only warns about redirects.
    add_filter('wp_redirect', $stop, 0);
    add_filter('wp_die_handler', function () {
        return function ($message, $title = '', $args = []) {
            throw new RuntimeException('die ' . (is_array($args) ? ($args['response'] ?? '') : ''));
        };
    }, 999);
    $send = function ($method, $nonce = true, $do = 'close', $date = '2026-10-19') use ($button) {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_POST    = ['stdd_do' => $do] + (null === $date ? [] : ['stdd_date' => $date]);
        $_REQUEST = $nonce ? ['stdd_close_nonce' => wp_create_nonce('stdd_close_today'), '_wp_http_referer' => '/wp-admin/admin.php?page=wc-orders'] : [];
        try {
            $button->handle();
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return 'no response';
    };
    $check('GET is refused', [trim($send('GET')), get_option(STDD_Close_Today::OPTION, 'none')], ['die 405', 'none']);
    $check('no nonce is refused', [0 === strpos($send('POST', false), 'die'), get_option(STDD_Close_Today::OPTION, 'none')], [true, 'none']);
    $user = get_current_user_id();
    wp_set_current_user(0);
    $check('no capability is refused', [trim($send('POST')), get_option(STDD_Close_Today::OPTION, 'none')], ['die 403', 'none']);
    wp_set_current_user($user);
    $location = $send('POST');
    $check('POST closes and returns to the page', [false !== strpos($location, 'page=wc-orders'), get_option(STDD_Close_Today::OPTION)], [true, '2026-10-19']);

    // A page from another day, or without a readable date, changes nothing and says so once.
    $screen = function () use ($button) {
        set_current_screen('woocommerce_page_wc-orders');
        ob_start();
        $button->orders_list_notice();

        return (string) ob_get_clean();
    };
    $stale = 'notice-error';
    delete_option(STDD_Close_Today::OPTION);
    $check('the form carries its date', false !== strpos($screen(), 'name="stdd_date" value="2026-10-19"'), true);
    foreach (['yesterday' => '2026-10-18', 'no date' => null, 'other format' => '19-10-2026', 'junk' => 'today'] as $label => $date) {
        $send('POST', true, 'close', $date);
        $check("close with {$label}: nothing changes", get_option(STDD_Close_Today::OPTION, 'none'), 'none');
        $check("close with {$label}: message once", [false !== strpos($screen(), $stale), false !== strpos($screen(), $stale)], [true, false]);
    }
    $send('POST');
    $send('POST', true, 'reopen', '2026-10-18');
    $check('reopen with yesterday: stays closed', get_option(STDD_Close_Today::OPTION), '2026-10-19');
    ob_start();
    $button->settings_panel();
    $panel = (string) ob_get_clean();
    ob_start();
    $button->settings_panel();
    $check('message once in the settings too', [false !== strpos($panel, $stale), false !== strpos((string) ob_get_clean(), $stale)], [true, false]);
    $send('POST', true, 'reopen');
    $check('reopen with today works', get_option(STDD_Close_Today::OPTION, 'none'), 'none');
    // The new day has no shipping, so no button, but the message still shows.
    $at('2026-10-18 09:00');
    $send('POST', true, 'close', '2026-10-17');
    $shown = $screen();
    $check('no button that day: message still shown', [false !== strpos($shown, $stale), false === strpos($shown, 'stdd_do')], [true, true]);

    // Orders list filter label
    $at('2026-10-19 10:00');
    $label = function () use ($checkout) {
        ob_start();
        $checkout->list_filter_dropdown('shop_order', 'top');
        preg_match('/<option value="2026-10-19"[^>]*>([^<]*)</', (string) ob_get_clean(), $m);

        return $m[1] ?? '';
    };
    $closed_text   = sprintf(__('%s (closed today)', 'ship-today-delivery-dates'), '');
    $excluded_text = sprintf(__('%s (excluded date)', 'ship-today-delivery-dates'), '');
    $marks         = function ($text) use ($closed_text, $excluded_text) {
        return [false !== strpos($text, $closed_text), false !== strpos($text, $excluded_text)];
    };
    $button->close();
    $reset();
    $check('filter: closed with the button', $marks($label()), [true, false]);
    $options['excluded_dates'] = '19-10-2026';
    $reset();
    $check('filter: also in excluded dates', $marks($label()), [false, true]);
    delete_option(STDD_Close_Today::OPTION);
    $reset();
    $check('filter: excluded only', $marks($label()), [false, true]);
    $options['excluded_dates'] = '';

    $check('uninstall removes the option', false !== strpos((string) file_get_contents(dirname(__DIR__) . '/uninstall.php'), "'stdd_closed_date'"), true);
} finally {
    delete_option(STDD_Close_Today::OPTION);
    if (null !== $before) {
        update_option(STDD_Close_Today::OPTION, $before);
    }
    foreach ($orders as $id) {
        $order = wc_get_order($id);
        if ($order) {
            $order->delete(true);
        }
    }
    STDD_Schedule::reset_order_counts();
}

echo $fail ? "\n{$fail} failed\n" : "\nAll cases OK\n";

if ($fail && defined('WP_CLI') && WP_CLI) {
    WP_CLI::halt(1);
}
