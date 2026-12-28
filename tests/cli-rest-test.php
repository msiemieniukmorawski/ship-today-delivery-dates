<?php
/**
 * Ship date in the WooCommerce REST API and webhooks.
 *
 * Run: wp eval-file wp-content/plugins/ship-today-delivery-dates/tests/cli-rest-test.php
 * Creates a few orders with dates far ahead and two webhooks, calls the API inside WordPress (nothing is sent out) and
 * deletes them. Uses the active order storage; with the "posts" argument the legacy posts storage, for this process only.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (in_array('posts', $args ?? [], true)) {
    add_filter('pre_option_woocommerce_custom_orders_table_enabled', function () {
        return 'no';
    }, 99);
}

$fail  = 0;
$check = function ($label, $got, $want) use (&$fail) {
    $ok    = $got === $want;
    $fail += $ok ? 0 : 1;
    printf("%s  %-52s %s%s\n", $ok ? 'OK  ' : 'FAIL', $label, wp_json_encode($got), $ok ? '' : '  (expected: ' . wp_json_encode($want) . ')');
};

$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) $admins[0]);
add_filter('pre_wp_mail', '__return_false');

$api = function ($method, $route, array $params = []) {
    $request = new WP_REST_Request($method, $route);
    'GET' === $method ? $request->set_query_params($params) : $request->set_body_params($params);
    // rest_post_dispatch trims the response to _fields, as for a request over HTTP.
    $response = apply_filters('rest_post_dispatch', rest_do_request($request), rest_get_server(), $request);

    return ['status' => $response->get_status(), 'data' => json_decode(wp_json_encode($response->get_data()), true), 'headers' => $response->get_headers()];
};

$orders   = [];
$webhooks = [];
$make     = function ($ship, $delivery = '', $status = 'processing') use (&$orders) {
    $order = wc_create_order();
    if ('' !== $ship) {
        $order->update_meta_data(STDD_Checkout::META_SHIP, $ship);
        $order->update_meta_data(STDD_Checkout::META_DELIVERY, $delivery);
    }
    $order->set_status($status);
    $order->save();
    $orders[] = $order->get_id();

    return $order->get_id();
};

try {
    echo 'storage: ' . (\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'HPOS' : 'posts') . "\n";

    $b     = $make('2031-03-05', '2031-03-06');
    $none  = $make('');
    $a     = $make('2031-03-03');
    $c     = $make('2031-03-07', '2031-03-10', 'completed');
    $b2    = $make('2031-03-05', '2031-03-06');
    $dates = function (array $row) {
        return [$row['stdd_ship_date'] ?? null, $row['stdd_delivery_date'] ?? null];
    };
    $ids   = function (array $response) {
        return array_column((array) $response['data'], 'id');
    };

    foreach (['v3', 'v2'] as $v) {
        $route = "/wc/{$v}/orders";

        // 1. Fields
        $one = $api('GET', "{$route}/{$b}");
        $check("{$v} single: both dates", $dates($one['data']), ['2031-03-05', '2031-03-06']);
        $one = $api('GET', "{$route}/{$none}");
        $check("{$v} single: no date is null", [array_key_exists('stdd_ship_date', $one['data']), $dates($one['data'])], [true, [null, null]]);
        $check("{$v} single: no delivery is null", $dates($api('GET', "{$route}/{$a}")['data']), ['2031-03-03', null]);
        $list = $api('GET', $route, ['include' => [$b, $none]]);
        $rows = array_column($list['data'], null, 'id');
        $check("{$v} list: fields", [$dates($rows[$b]), $dates($rows[$none])], [['2031-03-05', '2031-03-06'], [null, null]]);
        $check("{$v} _fields: only the asked one", $api('GET', "{$route}/{$b}", ['_fields' => 'stdd_ship_date'])['data'], ['stdd_ship_date' => '2031-03-05']);
        $check("{$v} _fields: left out", array_keys($api('GET', "{$route}/{$b}", ['_fields' => 'id,status'])['data']), ['id', 'status']);
        $schema = call_user_func(rest_get_server()->get_route_options($route)['schema'])['properties'];
        $check("{$v} schema", [$schema['stdd_ship_date']['type'], $schema['stdd_ship_date']['format'], $schema['stdd_delivery_date']['readonly']], [['string', 'null'], 'date', true]);

        // 2. Read only
        $write = $api('PUT', "{$route}/{$b}", ['stdd_ship_date' => '2031-12-31', 'stdd_delivery_date' => 'garbage']);
        $check("{$v} write: ignored without an error", [$write['status'], $dates($write['data']), wc_get_order($b)->get_meta(STDD_Checkout::META_SHIP)], [200, ['2031-03-05', '2031-03-06'], '2031-03-05']);

        // 3. Filters and pagination
        $check("{$v} exact date", $ids($api('GET', $route, ['stdd_ship_date' => '2031-03-05', 'orderby' => 'id', 'order' => 'asc'])), [$b, $b2]);
        $check("{$v} range, both ends included", $ids($api('GET', $route, ['stdd_ship_date_from' => '2031-03-03', 'stdd_ship_date_to' => '2031-03-05', 'orderby' => 'id', 'order' => 'asc'])), [$b, $a, $b2]);
        $check("{$v} only from", $ids($api('GET', $route, ['stdd_ship_date_from' => '2031-03-06'])), [$c]);
        $check("{$v} only to, from 2031", $ids($api('GET', $route, ['stdd_ship_date_from' => '2031-01-01', 'stdd_ship_date_to' => '2031-03-03'])), [$a]);
        $check("{$v} with status", $ids($api('GET', $route, ['stdd_ship_date_from' => '2031-01-01', 'status' => 'completed'])), [$c]);
        $page = $api('GET', $route, ['stdd_ship_date_from' => '2031-01-01', 'per_page' => 3, 'page' => 2, 'orderby' => 'stdd_ship_date', 'order' => 'asc']);
        $check("{$v} page 2: rows and totals", [$ids($page), (int) $page['headers']['X-WP-Total'], (int) $page['headers']['X-WP-TotalPages']], [[$c], 4, 2]);
        foreach (['2031-13-01', '2031-02-30', '20310305', 'tomorrow', ''] as $bad) {
            foreach (['stdd_ship_date', 'stdd_ship_date_from', 'stdd_ship_date_to'] as $param) {
                $got = $api('GET', $route, [$param => $bad]);
                if (400 !== $got['status']) {
                    $check("{$v} {$param}={$bad}", $got['status'], 400);
                }
            }
        }
        $check("{$v} bad date is 400", $api('GET', $route, ['stdd_ship_date' => '2031-02-30'])['status'], 400);

        // 4. Sorting, orders without a date last
        $mine = ['include' => [$a, $b, $b2, $c, $none], 'orderby' => 'stdd_ship_date'];
        $check("{$v} sort asc", $ids($api('GET', $route, $mine + ['order' => 'asc'])), [$a, $b, $b2, $c, $none]);
        $check("{$v} sort desc", $ids($api('GET', $route, $mine + ['order' => 'desc'])), [$c, $b2, $b, $a, $none]);
        $check("{$v} sort: total keeps undated", (int) $api('GET', $route, $mine)['headers']['X-WP-Total'], 5);
    }

    // 5. Webhooks: WooCommerce queues them to the end of the request, the test runs the queue without Action Scheduler.
    $sent    = [];
    $capture = function ($pre, $args, $url) use (&$sent) {
        if (0 !== strpos($url, 'https://example.com/stdd-test')) {
            return $pre;
        }
        $sent[] = [$args['headers']['X-WC-Webhook-Topic'], json_decode($args['body'], true)];

        return ['response' => ['code' => 200, 'message' => 'OK'], 'body' => '', 'headers' => [], 'cookies' => []];
    };
    add_filter('pre_http_request', $capture, 10, 3);
    add_filter('woocommerce_webhook_deliver_async', '__return_false', 99);
    foreach (['order.created', 'order.updated'] as $topic) {
        $webhook = new WC_Webhook();
        $webhook->set_name('stdd test ' . $topic);
        $webhook->set_topic($topic);
        $webhook->set_delivery_url('https://example.com/stdd-test');
        $webhook->set_status('active');
        $webhook->set_user_id((int) $admins[0]);
        $webhook->set_api_version('wp_api_v3');
        $webhook->set_pending_delivery(false);
        $webhook->save();
        $webhook->enqueue();
        $webhooks[] = $webhook;
    }

    $new = $make('2031-04-01', '2031-04-02');
    wc_webhook_execute_queue();
    $created = array_values(array_filter($sent, function ($row) use ($new) {
        return 'order.created' === $row[0] && $row[1]['id'] === $new;
    }));
    $check('webhook order.created has the dates', $created ? $dates($created[0][1]) : null, ['2031-04-01', '2031-04-02']);

    // A date changed later, as the order edit screen does: meta and save().
    $order = wc_get_order($a);
    $order->update_meta_data(STDD_Checkout::META_SHIP, '2031-04-08');
    $order->save();
    wc_webhook_execute_queue();
    $updated = array_values(array_filter($sent, function ($row) use ($a) {
        return 'order.updated' === $row[0] && $row[1]['id'] === $a;
    }));
    $check('webhook order.updated after a date change', $updated ? $dates($updated[0][1]) : null, ['2031-04-08', null]);
} finally {
    foreach ($webhooks as $webhook) {
        $webhook->delete(true);
    }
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
