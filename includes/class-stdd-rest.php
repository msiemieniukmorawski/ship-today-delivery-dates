<?php
/**
 * Ship and delivery date in the WooCommerce REST API (wc/v2 and wc/v3 orders), which also builds the webhook payloads.
 *
 * Read only. Works without the checkout module: orders keep their dates after it is turned off. Nothing here is public,
 * the fields and parameters sit behind the WooCommerce authorization of the orders endpoints.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class STDD_Rest
{
    /** Response field, also the exact date parameter and the orderby value. */
    const SHIP     = 'stdd_ship_date';
    const DELIVERY = 'stdd_delivery_date';

    const FROM = 'stdd_ship_date_from';
    const TO   = 'stdd_ship_date_to';

    /** Query var carrying the sort direction to the SQL filters. */
    const SORT_VAR = 'stdd_ship_order';

    public function __construct()
    {
        add_action('rest_api_init', [$this, 'register_fields']);
        add_filter('woocommerce_rest_prepare_shop_order_object', [$this, 'add_fields'], 10, 3);
        add_filter('rest_shop_order_collection_params', [$this, 'collection_params']);
        add_filter('woocommerce_rest_orders_prepare_object_query', [$this, 'query_args'], 10, 2);
        // Sorting: HPOS and the legacy posts table
        add_filter('woocommerce_orders_table_query_clauses', [$this, 'sort_orders_table'], 10, 3);
        add_filter('posts_clauses', [$this, 'sort_posts'], 10, 2);
    }

    /**
     * Schema only. The values come from add_fields(): a get_callback gets the response data, which has no order ID
     * when _fields leaves it out.
     */
    public function register_fields()
    {
        $descriptions = [
            self::SHIP     => __('Ship date of the order, null if it has none.', 'ship-today-delivery-dates'),
            self::DELIVERY => __('Planned delivery date of the order, null if it has none.', 'ship-today-delivery-dates'),
        ];
        foreach ($descriptions as $field => $description) {
            register_rest_field('shop_order', $field, [
                'schema' => [
                    'description' => $description,
                    'type'        => ['string', 'null'],
                    'format'      => 'date',
                    'context'     => ['view', 'edit'],
                    'readonly'    => true,
                ],
            ]);
        }
    }

    public function add_fields($response, $order, $request)
    {
        if (!$order instanceof WC_Order) {
            return $response;
        }

        $data   = $response->get_data();
        $fields = wp_parse_list($request['_fields'] ?? []);
        foreach ([self::SHIP => STDD_Checkout::META_SHIP, self::DELIVERY => STDD_Checkout::META_DELIVERY] as $field => $meta) {
            if (!$fields || rest_is_field_included($field, $fields)) {
                $data[$field] = stdd_normalize_ymd($order->get_meta($meta));
            }
        }
        $response->set_data($data);

        return $response;
    }

    public function collection_params($params)
    {
        $descriptions = [
            self::SHIP => __('Limit result set to orders with this ship date (YYYY-MM-DD).', 'ship-today-delivery-dates'),
            self::FROM => __('Limit result set to orders shipping on this date or later (YYYY-MM-DD).', 'ship-today-delivery-dates'),
            self::TO   => __('Limit result set to orders shipping on this date or earlier (YYYY-MM-DD).', 'ship-today-delivery-dates'),
        ];
        foreach ($descriptions as $name => $description) {
            $params[$name] = [
                'description'       => $description,
                'type'              => 'string',
                'format'            => 'date',
                'validate_callback' => [$this, 'validate_date'],
            ];
        }

        if (isset($params['orderby']['enum'])) {
            $params['orderby']['enum'][] = self::SHIP;
        }

        return $params;
    }

    public function validate_date($value, $request, $param)
    {
        // stdd_normalize_ymd() also takes Ymd, the API takes one format.
        if (is_string($value) && stdd_normalize_ymd($value) === $value) {
            return true;
        }

        /* translators: %s: name of the request parameter */
        return new WP_Error('rest_invalid_param', sprintf(__('%s must be a date in the YYYY-MM-DD format.', 'ship-today-delivery-dates'), $param));
    }

    public function query_args($args, $request)
    {
        $dates = [];
        foreach ([self::SHIP => '=', self::FROM => '>=', self::TO => '<='] as $param => $compare) {
            if (null !== $request[$param]) {
                $dates[] = ['key' => STDD_Checkout::META_SHIP, 'value' => (string) $request[$param], 'compare' => $compare];
            }
        }

        if ($dates) {
            // Nested, so a relation set by other code stays inside its own group.
            $args['meta_query'] = empty($args['meta_query']) ? $dates : array_merge([$args['meta_query']], $dates); // phpcs:ignore WordPress.DB.SlowDBQuery -- authorized REST requests only.
        }

        if (self::SHIP === $request['orderby']) {
            $args[self::SORT_VAR] = 'desc' === strtolower((string) $request['order']) ? 'DESC' : 'ASC';
            // The query itself does not know this value, the SQL filters replace the clause.
            $args['orderby'] = 'date';
        }

        return $args;
    }

    public function sort_orders_table($clauses, $query, $args)
    {
        global $wpdb;

        if (!empty($args[self::SORT_VAR])) {
            $clauses['orderby'] = $this->order_by($wpdb->prefix . 'wc_orders_meta', 'order_id', $wpdb->prefix . 'wc_orders.id', $args[self::SORT_VAR]);
        }

        return $clauses;
    }

    public function sort_posts($clauses, $query)
    {
        global $wpdb;

        if ($query->get(self::SORT_VAR)) {
            $clauses['orderby'] = $this->order_by($wpdb->postmeta, 'post_id', $wpdb->posts . '.ID', $query->get(self::SORT_VAR));
        }

        return $clauses;
    }

    /**
     * Orders without a ship date stay in the result, after the dated ones in both directions. A subquery, not a join:
     * it cannot drop or double an order. The ID keeps the pages stable among orders of one day.
     */
    private function order_by($meta_table, $meta_order_column, $order_id_column, $direction)
    {
        global $wpdb;

        $direction = 'DESC' === $direction ? 'DESC' : 'ASC';
        $date      = $wpdb->prepare(
            '(SELECT MAX(stdd_m.meta_value) FROM %i stdd_m WHERE stdd_m.%i = ',
            $meta_table,
            $meta_order_column
        ) . $order_id_column . $wpdb->prepare(' AND stdd_m.meta_key = %s)', STDD_Checkout::META_SHIP);

        return "COALESCE({$date}, '') = '' ASC, {$date} {$direction}, {$order_id_column} {$direction}";
    }
}
