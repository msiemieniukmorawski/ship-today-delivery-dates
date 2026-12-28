<?php
/**
 * "Places left" and full days shown as unavailable.
 *
 * Run: wp eval-file wp-content/plugins/ship-today-delivery-dates/tests/cli-places-test.php
 * Needs PL holidays for 2027 and the pl_PL locale. Settings are replaced for this process only; the orders it creates are
 * deleted and the token option is restored.
 */

if (!defined('ABSPATH')) {
    exit;
}

$fail  = 0;
$check = function ($label, $got, $want) use (&$fail) {
    $ok    = $got === $want;
    $fail += $ok ? 0 : 1;
    printf("%s  %-52s %s%s\n", $ok ? 'OK  ' : 'FAIL', $label, wp_json_encode($got, JSON_UNESCAPED_UNICODE), $ok ? '' : '  (expected: ' . wp_json_encode($want, JSON_UNESCAPED_UNICODE) . ')');
};

$tz = new DateTimeZone('Europe/Warsaw');
// Monday 2027-03-01. Mon-Fri until 14:00, limit 3.
$options = [
    'delivery_days'        => [1, 2, 3, 4, 5],
    'cutoff_times'         => array_fill(1, 5, '14:00'),
    'cutoff_offsets'       => [],
    'country_code'         => 'PL',
    'checkout_enabled'     => true,
    'checkout_max_orders'  => 3,
    'checkout_count'       => 2,
    'visibility_mode'      => 'always',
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
$clock = '2027-03-01 09:00';
add_filter('stdd_now', function () use (&$clock, $tz) {
    return new DateTimeImmutable($clock, $tz);
}, 99);
add_filter('pre_wp_mail', '__return_false');

$plugin = STDD_Plugin::instance();
$cache  = new ReflectionProperty($plugin, 'schedule');
$cache->setAccessible(true);
$set = function (array $changes) use (&$options, $cache, $plugin) {
    $options = $changes + $options;
    $cache->setValue($plugin, null);
    STDD_Schedule::reset_order_counts();
};
$set([]);
// The plugin has these hooks already when the shop itself has the module and a limit: drop them, or each would run twice.
foreach ($GLOBALS['wp_filter'] as $hook => $registered) {
    foreach ($registered->callbacks as $priority => $callbacks) {
        foreach ($callbacks as $callback) {
            if (is_array($callback['function']) && $callback['function'][0] instanceof STDD_Checkout) {
                remove_filter($hook, $callback['function'], $priority);
            }
        }
    }
}
$checkout = new STDD_Checkout($plugin); // registers the order limit hooks
$before   = get_option(STDD_Plugin::PLACES_TOKEN_KEY, null);
delete_option(STDD_Plugin::PLACES_TOKEN_KEY);

$purges = 0;
add_action('stdd_purge_cache', function () use (&$purges) {
    $purges++;
});

$orders = [];
// A draft takes its place when it gets a counted status, as in the block checkout.
$place = function ($ymd) use (&$orders) {
    $order = wc_create_order(['status' => 'checkout-draft']);
    $order->update_meta_data(STDD_Checkout::META_SHIP, $ymd);
    $order->save();
    $order->update_status('processing');
    $orders[] = $order;

    return $order;
};
$remove = function () use (&$orders) {
    foreach ($orders as $order) {
        $order->delete(true);
    }
    $orders = [];
    STDD_Schedule::reset_order_counts();
};
$schedule = function () use ($plugin) {
    return $plugin->schedule();
};
$text = function ($ymd = '2027-03-01') use ($schedule) {
    return $schedule()->places_left_text($ymd);
};
$tiles = function () use ($checkout, $schedule) {
    return STDD_Checkout::visible_tiles($checkout->tiles($schedule(), $schedule()->slots(40)), 2);
};
$brief = function (array $list) {
    return array_map(function ($tile) {
        return substr($tile['value'], 5) . (empty($tile['full']) ? '' : ' full');
    }, $list);
};
$html = function (array $tile) use ($checkout) {
    $method = new ReflectionMethod($checkout, 'tile_html');
    $method->setAccessible(true);

    return $method->invoke($checkout, $tile, true);
};

try {
    // Defaults: nothing new in the data or the markup.
    $place('2027-03-01');
    $place('2027-03-01');
    STDD_Schedule::reset_order_counts();
    $first = $tiles()[0];
    $check('defaults: no extra keys on a tile', [isset($first['status']), isset($first['full'])], [false, false]);
    $check('defaults: no extra markup', [false !== strpos($html($first), 'stdd-tile__status'), 0 === strpos($html($first), '<label class="stdd-tile"><input')], [false, true]);
    $check('defaults: no page data for the token', array_key_exists('places_left', $schedule()->slot_labels($schedule()->slots(1)[0])), false);

    // Threshold, with 1 place left (2 of 3)
    foreach (['threshold 0' => [0, ''], 'threshold above the free places' => [2, 'Zostało 1 miejsce'], 'threshold equal' => [1, 'Zostało 1 miejsce']] as $label => [$threshold, $want]) {
        $set(['checkout_places_threshold' => $threshold]);
        $check($label, $text(), $want);
    }
    $set(['checkout_places_threshold' => 1]);
    $check('threshold below the free places (3 free)', $text('2027-03-02'), '');
    $set(['checkout_places_threshold' => 3]);
    $check('threshold equal to the limit: always', $text('2027-03-02'), 'Zostały 3 miejsca');
    $set(['checkout_places_threshold' => 99]);
    $check('threshold above the limit: always', $text('2027-03-02'), 'Zostały 3 miejsca');
    $set(['checkout_max_orders' => 0]);
    $check('no limit: nothing', [$schedule()->places_threshold(), $text()], [0, '']);
    $set(['checkout_max_orders' => 3, 'checkout_places_threshold' => 2]);
    $check('tile shows the number', [$tiles()[0]['status'] ?? '', false !== strpos($tiles()[0]['aria'], 'Zostało 1 miejsce')], ['Zostało 1 miejsce', true]);
    $check('tile with 3 free has no line', isset($tiles()[1]['status']), false);
    $set(['checkout_tile_sub' => '{ship_short}: {places_left}']);
    $check('custom tile text with the token: no second line', [isset($tiles()[0]['status']), false !== strpos($tiles()[0]['sub'], 'Zostało 1 miejsce')], [false, true]);
    $check('custom tile text: screen readers get the number too', false !== strpos($tiles()[0]['aria'], 'Zostało 1 miejsce'), true);
    $set(['checkout_tile_sub' => null]);
    $check('the number is said once in the label', substr_count($tiles()[0]['aria'], 'Zostało 1 miejsce'), 1);

    // Plural forms
    $remove();
    $forms = [];
    foreach ([1, 2, 5, 12, 22, 25] as $n) {
        $set(['checkout_max_orders' => $n, 'checkout_places_threshold' => $n]);
        $forms[] = $text();
    }
    $check('Polish forms', $forms, ['Zostało 1 miejsce', 'Zostały 2 miejsca', 'Zostało 5 miejsc', 'Zostało 12 miejsc', 'Zostały 22 miejsca', 'Zostało 25 miejsc']);
    $mo = new MO();
    $mo->import_from_file(dirname(__DIR__) . '/languages/ship-today-delivery-dates-de_DE.mo');
    $german = array_map(function ($n) use ($mo) {
        return sprintf($mo->translate_plural('%d place left', '%d places left', $n), $n);
    }, [1, 2, 5]);
    $check('German forms', $german, ['Noch 1 Platz frei', 'Noch 2 Plätze frei', 'Noch 5 Plätze frei']);

    // Full days: Mon 03-01 and Fri 03-05 are full.
    $set(['checkout_max_orders' => 2, 'checkout_places_threshold' => 0]);
    foreach (['2027-03-01', '2027-03-01', '2027-03-05', '2027-03-05'] as $ymd) {
        $place($ymd);
    }
    STDD_Schedule::reset_order_counts();
    $check('full day without the checkbox: gone', $brief($tiles()), ['03-02', '03-03']);
    $set(['checkout_show_full' => true]);
    $check('with the checkbox: in place, 2 free kept', $brief($tiles()), ['03-01 full', '03-02', '03-03']);
    $full = $tiles()[0];
    $check('full tile says so', [$full['status'], false !== strpos($full['aria'], 'Brak miejsc')], ['Brak miejsc', true]);
    $markup = $html($full);
    $check('full tile is disabled and never checked', [false !== strpos($markup, ' disabled '), false !== strpos($markup, ' checked'), false !== strpos($markup, 'stdd-tile--full')], [true, false, true]);
    // The printed field: wp_kses() must not drop the attribute.
    ob_start();
    $checkout->print_field();
    preg_match('/<input[^>]*value="2027-03-01"[^>]*>/', (string) ob_get_clean(), $printed);
    $check('printed field keeps the full day disabled', (bool) preg_match('/\\sdisabled/', $printed[0] ?? ''), true);
    $check('server rejects the full day', null === $checkout->find_slot('2027-03-01', null, ''), true);
    $check('widget dates skip the full day', $schedule()->slots(1)[0]['ship']->format('Y-m-d'), '2027-03-02');
    $clock = '2027-03-01 13:59';
    $check('full day just before its cutoff', $brief($tiles())[0], '03-01 full');
    $clock = '2027-03-01 14:00';
    $check('full day at its cutoff: gone', $brief($tiles()), ['03-02', '03-03']);
    $clock = '2027-03-04 09:00';
    $check('full day between free ones', $brief($tiles()), ['03-04', '03-05 full', '03-08']);
    $clock = '2027-03-01 09:00';
    $remove();

    // Current tiles for an open checkout after a rejected order
    $set(['checkout_show_full' => false]);
    $place('2027-03-01');
    $place('2027-03-01');
    STDD_Schedule::reset_order_counts();
    $data = function (array $post) use ($checkout) {
        $_POST = $post;
        $fragments = $checkout->checkout_fragments([]);
        $_POST = [];
        preg_match('#<script[^>]*>(.*)</script>#s', $fragments['#stdd-checkout-data'] ?? '', $m);

        return isset($m[1]) ? json_decode(trim($m[1]), true) : null;
    };
    $new = $data(['post_data' => 'stdd_ship_date=2027-03-01']);
    $check('classic: new tiles without the full day', [$brief($new['tiles'])[0], $new['gone'] ?? '', false !== strpos($new['unavailable'] ?? '', '{slot}')], ['03-02', '2027-03-01', true]);
    $check('classic: a free selected day is not reported', isset($data(['post_data' => 'stdd_ship_date=2027-03-02'])['gone']), false);
    ob_start();
    $checkout->print_field();
    $check('classic: the field carries the data element', false !== strpos((string) ob_get_clean(), 'id="stdd-checkout-data"'), true);
    $blocks = new STDD_Checkout_Blocks($plugin, $checkout);
    $script = $blocks->script_data();
    $check('block: the page asks for new tiles', [$script['refresh'] ?? false, false !== strpos($script['unavailable'] ?? '', '{slot}')], [true, true]);
    $check('block: an ordinary cart response has no tiles', $blocks->cart_data(), []);
    $asked = new ReflectionProperty($blocks, 'fresh_tiles');
    $asked->setAccessible(true);
    $asked->setValue($blocks, true);
    $fresh = $blocks->cart_data();
    $check('block: the asked response has them', [array_keys($fresh), $brief($fresh['tiles'])[0]], [['tiles', 'rows'], '03-02']);
    $set(['checkout_max_orders' => 0]);
    $asked->setValue($blocks, false);
    ob_start();
    $checkout->print_field();
    $check('no limit: nothing added to the page', [false !== strpos((string) ob_get_clean(), 'stdd-checkout-data'), $data([]), isset($blocks->script_data()['refresh']), $blocks->cart_data()], [false, null, false, []]);
    $set(['checkout_max_orders' => 2, 'checkout_show_full' => true]);
    $remove();

    // A declined payment leaves the customer's order unpaid: their own tiles don't count it, other customers' do
    $session = WC()->session;
    WC()->session = new WC_Session_Handler();
    $set(['checkout_max_orders' => 2, 'checkout_places_threshold' => 2]);
    $own = $place('2027-03-01');
    $own->update_status('pending');
    $place('2027-03-01');
    $mine = function () use ($blocks, $brief) {
        STDD_Schedule::ignore_order(0);
        STDD_Schedule::reset_order_counts();

        return $brief($blocks->script_data()['tiles'])[0];
    };
    $check('block: another customer sees the day as full', $mine(), '03-01 full');
    WC()->session->set('order_awaiting_payment', $own->get_id());
    $asked->setValue($blocks, true);
    $check('block: the own unpaid order leaves the place', [$mine(), $blocks->cart_data()['tiles'][0]['status'] ?? ''], ['03-01', 'Zostało 1 miejsce']);
    WC()->session = $session;
    STDD_Schedule::ignore_order(0);
    $remove();

    // Method hours without a limit: the data has nothing that would make the script refresh after a rejected order
    $keys = new ReflectionMethod($plugin, 'existing_method_keys');
    $keys->setAccessible(true);
    $method = $keys->invoke($plugin)[0] ?? 'flat_rate:1';
    add_filter('pre_option_stdd_method_schedules', $hours = function () use ($method) {
        return [$method => ['enabled' => 1, 'delivery_days' => [2, 4], 'cutoff_times' => [2 => '14:00', 4 => '14:00'], 'cutoff_offsets' => []]];
    }, 20);
    $set(['checkout_max_orders' => 0]);
    $new = $data([]);
    $field = function () use ($checkout) {
        ob_start();
        $checkout->print_field();
        preg_match('#data-stdd-checkout="([^"]*)"#', (string) ob_get_clean(), $m);

        return json_decode(html_entity_decode($m[1] ?? '', ENT_QUOTES), true);
    };
    $check('no limit, method hours: no refresh message', [is_array($new), isset($new['unavailable']), isset($field()['unavailable'])], [true, false, false]);
    $set(['checkout_max_orders' => 3]);
    $check('limit: the printed field asks for the refresh', isset($field()['unavailable']), true);
    $set(['checkout_max_orders' => 0]);
    remove_filter('pre_option_stdd_method_schedules', $hours, 20);
    $set(['checkout_max_orders' => 3]);

    // The message under the tiles and the one from the server name the same day: the ship date, also when the large tile
    // text is the delivery date
    foreach (['default tile texts' => [], 'custom tile and message texts' => ['checkout_tile_main' => '{delivery_date}', 'checkout_msg_unavailable' => 'Full: {slot}']] as $name => $custom) {
        $plain = $options;
        $set($custom + ['delivery_offset' => 1, 'checkout_primary' => 'delivery']);
        $tile = $tiles()[0];
        $msg  = $checkout->message('checkout_msg_unavailable');
        $check($name . ': same day in both messages', [$tile['value'], $tile['label'] === $tile['ship'], str_replace('{slot}', $tile['ship'], $msg) === $checkout->unavailable_message($tile['value'])], ['2027-03-01', false, true]);
        $options = $plain;
        $set([]);
    }

    // The widget token, PHP side of the cases shared with tests/js-places-test.js
    foreach (json_decode((string) file_get_contents(__DIR__ . '/fixtures/places-token.json'), true) as $row) {
        $labels = ['ship_ymd' => '2027-03-01', 'ship_day' => 'w poniedziałek', 'ship_date' => '01.03', 'cutoff_ymd' => '2027-03-01', 'cutoff_day' => '', 'cutoff_time' => '14:00', 'cutoff_date' => '01.03', 'delivery_ymd' => '', 'delivery_day' => '', 'delivery_date' => ''];
        if ($row['places']) {
            $labels['places_left'] = $row['places'];
        }
        $check('widget PHP: ' . $row['label'], $schedule()->render_text($row['text'], $labels), $row['expected']);
    }

    // Cache purge: limit 3, the number shown from 2.
    $set(['checkout_max_orders' => 3, 'checkout_places_threshold' => 2, 'checkout_show_full' => false]);
    $count = function (callable $step) use (&$purges) {
        $purges = 0;
        $step();

        return $purges;
    };
    $one = function () use ($place) {
        $place('2027-03-01');
    };
    $run = function () use ($count, $one, &$orders) {
        return [$count($one), $count($one), $count($one), $count(function () use (&$orders) {
            $orders[0]->update_status('cancelled');
        })];
    };
    $check('token unused: only full and freed', $run(), [0, 0, 1, 1]);
    $remove();
    $widget = do_shortcode('[stdd_notice text="{ship_date} {places_left}"]');
    $check('rendering the token marks it as used', (bool) get_option(STDD_Plugin::PLACES_TOKEN_KEY), true);
    $check('widget without a number: empty token', false !== strpos($widget, '>01.03 </div>'), true);
    $check('token used: each change of the number', $run(), [1, 1, 1, 1]);
    $remove();
    $set(['checkout_places_threshold' => 1]);
    $check('number hidden before and after: no purge', $run(), [0, 1, 1, 1]);
    $remove();
    $set(['checkout_places_threshold' => 0]);
    $check('threshold 0: as before', $run(), [0, 0, 1, 1]);
    $remove();
    $set(['checkout_places_threshold' => 2]);
    $place('2027-03-01');
    $widget = do_shortcode('[stdd_notice text="{ship_date} {places_left}"]');
    $check('widget shows the number', false !== strpos($widget, '>01.03 Zostały 2 miejsca</div>'), true);
    $plugin->on_options_updated($options, $options);
    $check('saving the settings forgets the mark', get_option(STDD_Plugin::PLACES_TOKEN_KEY, 'none'), 'none');
    $remove();
    do_shortcode('[stdd_notice]');
    $check('a widget without the token sets no mark', get_option(STDD_Plugin::PLACES_TOKEN_KEY, 'none'), 'none');

    $check('uninstall removes the mark', false !== strpos((string) file_get_contents(dirname(__DIR__) . '/uninstall.php'), "'stdd_places_token'"), true);
} finally {
    $remove();
    delete_option(STDD_Plugin::PLACES_TOKEN_KEY);
    if (null !== $before) {
        update_option(STDD_Plugin::PLACES_TOKEN_KEY, $before);
    }
}

echo $fail ? "\n{$fail} failed\n" : "\nAll cases OK\n";

if ($fail && defined('WP_CLI') && WP_CLI) {
    WP_CLI::halt(1);
}
