<?php
/**
 * "Ship date choice at checkout" module.
 *
 * Tiles with the next slots, validation when the order is placed, storage in the order (HPOS), and display in the order review,
 * emails, order admin and the orders list.
 *
 * Hooks are registered only with the module on. Exception: showing dates of existing orders (emails, read-only admin, list)
 * with the checkout_dates_when_disabled toggle. Each part of the display has its own toggle, see STDD_Plugin::TOGGLES.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class STDD_Checkout
{
    const FIELD        = 'stdd_ship_date';
    const RENDERED     = 'stdd_rendered';
    const META_SHIP    = '_stdd_ship_date';
    const META_DELIVERY = '_stdd_delivery_date';
    const META_CUTOFF  = '_stdd_cutoff';
    const COLUMN       = 'stdd_ship';
    const FILTER_PARAM = 'stdd_ship_filter';

    /** Orders list filter: ship dates before and after the nearest one. */
    const FILTER_BEFORE = 5;
    const FILTER_AFTER  = 5;

    /**
     * Seconds a checkout waits for the others that are placing an order for the same ship day. A day is locked only from
     * the availability check until the order is saved, without the payment, but a queue of 30 simultaneous checkouts took
     * up to 15 s to clear, so 10 s turned customers away from a day that was not full. Longer than that would leave the
     * customer staring at a spinner, and the wait is not CPU time, so it does not count towards max_execution_time.
     */
    const LOCK_TIMEOUT = 25;

    /** Hidden input checkout.js adds after a date was refused: send the tiles even when they don't normally change. */
    const REFRESH = 'stdd_refresh';

    /** @var int Order the Store API is about to save, see saving_order(). */
    private $saving_order = 0;

    /** @var bool Whether the last lock_day() call failed (timeout or database error), not a full day. */
    private $lock_failed = false;

    /** Markup of the classic checkout field, for wp_kses() when printing. */
    const ALLOWED_HTML = [
        'fieldset' => ['class' => true, 'id' => true, 'data-stdd-checkout' => true, 'style' => true],
        'legend'   => ['class' => true],
        'abbr'     => ['class' => true, 'title' => true],
        'div'      => ['class' => true],
        'label'    => ['class' => true],
        'input'    => ['type' => true, 'class' => true, 'name' => true, 'value' => true, 'data-cutoff' => true, 'aria-label' => true, 'checked' => true, 'disabled' => true],
        'span'     => ['class' => true],
        'p'        => ['class' => true, 'role' => true, 'aria-live' => true, 'hidden' => true],
    ];

    /** Attributes of the #stdd-checkout-data script tag. */
    const DATA_ATTRS = ['type' => 'application/json', 'id' => 'stdd-checkout-data', 'class' => 'stdd-checkout__data'];

    /** @var STDD_Plugin */
    private $plugin;

    /** @var bool Date change field in the order admin (module on and toggle on). */
    private $admin_edit = false;

    /** @var array<string,string> Named database locks held by this request, by ship date. */
    private $locks = [];

    /** @var array<int,bool> Orders with a ship date that are being deleted. */
    private $deleting = [];

    public function __construct(STDD_Plugin $plugin)
    {
        $this->plugin = $plugin;
        $o = $plugin->get_options();

        add_shortcode('stdd_checkout', [$this, 'shortcode']);

        $enabled = !empty($o['checkout_enabled']);
        if ($enabled || !empty($o['checkout_dates_when_disabled'])) {
            $this->register_display_hooks($o);
        }

        if (!$enabled) {
            return;
        }

        if ('after_order_notes' === $o['checkout_position']) {
            add_action('woocommerce_after_order_notes', [$this, 'print_field']);
        } elseif ('before_order_review' === $o['checkout_position']) {
            add_action('woocommerce_checkout_before_order_review', [$this, 'print_field']);
        }
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
        if (!empty($o['checkout_review_row'])) {
            add_action('woocommerce_review_order_after_shipping', [$this, 'review_row']);
        }
        add_action('woocommerce_after_checkout_validation', [$this, 'validate'], 10, 2);
        add_action('woocommerce_checkout_create_order', [$this, 'save_to_order'], 10, 2);
        // update_checkout sends the slots of the newly selected method, JS rebuilds the tiles
        add_filter('woocommerce_update_order_review_fragments', [$this, 'checkout_fragments']);

        if (!empty($o['checkout_admin_edit'])) {
            $this->admin_edit = true;
            add_action('woocommerce_process_shop_order_meta', [$this, 'admin_order_save'], 20, 2);
        }

        if ($plugin->schedule()->max_orders() > 0) {
            // The order is saved and counted from here on, so its day is unlocked before the payment gateway runs.
            // Classic checkout: right after the order is saved. Block checkout: after the draft has moved to pending.
            add_action('woocommerce_checkout_order_created', [$this, 'release_after_save'], 1);
            add_action('woocommerce_store_api_checkout_order_processed', [$this, 'release_after_save'], 1);
            // Classic checkout creates the order as pending; the block checkout moves its draft to pending (status change).
            add_action('woocommerce_checkout_order_processed', [$this, 'limit_order_placed'], 20, 3);
            add_action('woocommerce_order_status_changed', [$this, 'limit_status_changed'], 20, 4);
            // Trash, restore and delete are not status changes. HPOS fires the WooCommerce actions, the legacy list the post ones.
            foreach (['woocommerce_trash_order', 'woocommerce_untrash_order', 'trashed_post', 'untrashed_post'] as $hook) {
                add_action($hook, [$this, 'limit_order_trashed']);
            }
            add_action('woocommerce_before_delete_order', [$this, 'limit_before_delete']);
            add_action('before_delete_post', [$this, 'limit_before_delete']);
            add_action('woocommerce_delete_order', [$this, 'limit_order_deleted']);
            add_action('deleted_post', [$this, 'limit_order_deleted']);
        }
    }

    /* ---------------------------------------------------------
     * Order limit per ship day
     * --------------------------------------------------------- */

    /**
     * The order the customer is paying for again keeps its place in the limit, so it must not block its own date. Only an
     * order that will really be saved again is left out: after a cart change WooCommerce creates a new one and the old
     * one stays unpaid, holding its place.
     */
    public function ignore_own_order()
    {
        STDD_Schedule::ignore_order($this->saving_order ?: $this->resumable_order_id());
    }

    /** The Store API passes the very order it saves (reused or new), so there is nothing to guess. */
    public function saving_order($order_id)
    {
        $this->saving_order = (int) $order_id;
    }

    /** The unpaid order of this session that the classic checkout would resume with this cart, or 0. */
    private function resumable_order_id()
    {
        // Orders cannot be loaded before their types are registered (wc_get_order() logs it as wrong usage)
        if (!did_action('woocommerce_after_register_post_type') || !function_exists('WC') || !WC()->session || !WC()->cart) {
            return 0;
        }

        $order_id = absint(WC()->session->get('order_awaiting_payment'));
        $order    = $order_id ? wc_get_order($order_id) : null;

        // The same test as WC_Checkout::create_order()
        return $order && $order->has_status(['pending', 'failed']) && $order->has_cart_hash(WC()->cart->get_cart_hash()) ? $order_id : 0;
    }

    /**
     * With an order limit, checkouts for one ship day run one at a time: the availability check and the saved order
     * are separate steps, so simultaneous orders would all get the last free place. The lock is held until the order is
     * saved in a counted status, see release_after_save(), and not through the payment: a slow gateway would keep the
     * other checkouts waiting until they time out. Requests that end without an order release it on shutdown.
     *
     * @return bool False when the lock could not be taken, see lock_failed().
     */
    public function lock_day($ymd)
    {
        global $wpdb;

        $this->lock_failed = false;

        if (isset($this->locks[$ymd]) || $this->plugin->schedule()->max_orders() <= 0) {
            return true;
        }

        // Lock names are shared by the whole database server and limited to 64 characters.
        $name = 'stdd_' . md5(DB_NAME . $wpdb->prefix) . '_' . $ymd;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- named lock, no table data.
        $result = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, self::LOCK_TIMEOUT));

        if ('1' !== (string) $result) {
            $this->lock_failed = true;

            // NULL is an error (e.g. a cluster without named locks), 0 only a timeout. The order is rejected either way,
            // so the shop owner needs a trace of the error.
            if (null === $result && function_exists('wc_get_logger')) {
                wc_get_logger()->error(
                    sprintf('GET_LOCK returned NULL for ship day %s, the order was rejected. Database error: %s', $ymd, $wpdb->last_error ?: 'none'),
                    ['source' => 'ship-today-delivery-dates']
                );
            }

            return false;
        }

        if (!$this->locks) {
            add_action('shutdown', [$this, 'release_locks']);
        }
        $this->locks[$ymd] = $name;

        // Orders placed while this request was waiting.
        STDD_Schedule::reset_order_counts();

        return true;
    }

    /**
     * The saved order takes its place in the count, so the next checkout can check the day. An order in a status that
     * is not counted (a failed order paid again, a custom status) keeps the lock until the request ends.
     */
    /**
     * Whether the last lock_day() call failed because of the wait or a database error, not because the day is full.
     */
    public function lock_failed()
    {
        return $this->lock_failed;
    }

    /**
     * Message for a checkout that did not get the day lock: the shop is busy, the customer only has to try again.
     */
    public function busy_message()
    {
        return __('The shop is busy right now. Please place your order again.', 'ship-today-delivery-dates');
    }

    public function release_after_save($order)
    {
        if ($order instanceof WC_Order && !in_array(STDD_Schedule::status_slug($order->get_status()), STDD_Schedule::uncounted_statuses(), true)) {
            $this->release_locks();
        }
    }

    public function release_locks()
    {
        global $wpdb;

        foreach ($this->locks as $name) {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- named lock, no table data.
        }
        $this->locks = [];
    }

    public function limit_order_placed($order_id, $posted, $order)
    {
        if ($order instanceof WC_Order) {
            $this->limit_purge($order, true);
        }
    }

    public function limit_status_changed($order_id, $from, $to, $order)
    {
        $uncounted = STDD_Schedule::uncounted_statuses();
        $was       = !in_array(STDD_Schedule::status_slug($from), $uncounted, true);
        $is        = !in_array(STDD_Schedule::status_slug($to), $uncounted, true);

        if ($was !== $is && $order instanceof WC_Order) {
            $this->limit_purge($order, $is);
        }
    }

    /** Whether the order has a ship date, so it takes (or took) a place in a day's limit. */
    private function holds_place($order_id)
    {
        $order = wc_get_order($order_id);

        return $order instanceof WC_Order && '' !== (string) $order->get_meta(self::META_SHIP);
    }

    /**
     * Trashed or restored order: its day may have a free place again or be full again.
     */
    public function limit_order_trashed($order_id)
    {
        if ($this->holds_place($order_id)) {
            STDD_Schedule::reset_order_counts();
            $this->plugin->purge_cache();
        }
    }

    /** The ship date can only be read before the delete, the purge has to wait until the order is gone. */
    public function limit_before_delete($order_id)
    {
        if ($this->holds_place($order_id)) {
            $this->deleting[(int) $order_id] = true;
        }
    }

    public function limit_order_deleted($order_id)
    {
        if (isset($this->deleting[(int) $order_id])) {
            unset($this->deleting[(int) $order_id]);
            STDD_Schedule::reset_order_counts();
            $this->plugin->purge_cache();
        }
    }

    /**
     * Cached pages hold the widget's dates, so the cache is purged when a day has just filled up or has a free place again,
     * and when a number of free places the widget shows has changed.
     */
    private function limit_purge(WC_Order $order, $added)
    {
        $ship = (string) $order->get_meta(self::META_SHIP);
        $max  = $this->plugin->schedule()->max_orders();

        if ('' === $ship || $max <= 0) {
            return;
        }

        STDD_Schedule::ignore_order(0);
        STDD_Schedule::reset_order_counts();

        $count     = STDD_Schedule::order_count($ship);
        $threshold = $this->plugin->schedule()->places_threshold();
        // Set once a page with {places_left} has been rendered, see STDD_Plugin::frontend_config().
        $shown     = $threshold > 0 && get_option(STDD_Plugin::PLACES_TOKEN_KEY)
            && STDD_Schedule::visible_places($max - $count, $threshold) !== STDD_Schedule::visible_places($max - $count + ($added ? 1 : -1), $threshold);

        if ($count === ($added ? $max : $max - 1) || $shown) {
            $this->plugin->purge_cache();
        }
    }

    /**
     * Display of dates stored in orders: thank-you page, emails, My Account, order admin, orders list.
     */
    private function register_display_hooks(array $o)
    {
        if (!empty($o['checkout_order_rows'])) {
            add_filter('woocommerce_get_order_item_totals', [$this, 'order_item_totals'], 20, 2);
        }

        add_action('woocommerce_admin_order_data_after_shipping_address', [$this, 'admin_order_box']);

        if (empty($o['checkout_list_column'])) {
            return;
        }

        // Orders list: HPOS and the legacy posts table
        add_filter('manage_woocommerce_page_wc-orders_columns', [$this, 'list_columns'], 20);
        add_action('manage_woocommerce_page_wc-orders_custom_column', [$this, 'list_column_content'], 20, 2);
        add_filter('manage_woocommerce_page_wc-orders_sortable_columns', [$this, 'list_sortable_columns']);
        add_filter('woocommerce_order_list_table_prepare_items_query_args', [$this, 'list_query_args']);
        add_action('woocommerce_order_list_table_restrict_manage_orders', [$this, 'list_filter_dropdown'], 20, 2);
        add_filter('manage_edit-shop_order_columns', [$this, 'list_columns'], 20);
        add_action('manage_shop_order_posts_custom_column', [$this, 'list_column_content'], 20, 2);
        add_filter('manage_edit-shop_order_sortable_columns', [$this, 'list_sortable_columns']);
        add_filter('request', [$this, 'legacy_list_request']);
        add_action('restrict_manage_posts', [$this, 'legacy_filter_dropdown'], 20);
    }

    /* ---------------------------------------------------------
     * Checkout field
     * --------------------------------------------------------- */

    public function shortcode()
    {
        if (empty($this->plugin->get_options()['checkout_enabled']) || !function_exists('WC')) {
            return '';
        }

        $field = $this->field();

        return $field['html'] . (null !== $field['data'] ? wp_get_inline_script_tag($field['data'], self::DATA_ATTRS) : '') . $field['close'];
    }

    public function print_field()
    {
        $field = $this->field();

        echo wp_kses($field['html'], self::ALLOWED_HTML);
        if (null !== $field['data']) {
            wp_print_inline_script_tag($field['data'], self::DATA_ATTRS);
        }
        if ('' !== $field['close']) {
            echo '</fieldset>';
        }
    }

    /**
     * Tiles with the next slots and data for JS, which adds the next slots when a cutoff passes.
     * html: the field up to the data element, data: JSON for #stdd-checkout-data or null, close: the closing tag.
     *
     * @return array{html:string,data:?string,close:string}
     */
    private function field()
    {
        $this->ignore_own_order();

        $o        = $this->plugin->get_options();
        $method   = $this->current_method();
        $schedule = $this->plugin->schedule($method);
        $now      = $schedule->now();
        $all      = $schedule->slots(40, $now, STDD_Plugin::FRONTEND_DAYS);
        $count    = max(1, (int) $o['checkout_count']);
        // Data element for JS (refreshed by update_checkout), only when some method has its own hours.
        // Without method schedules and without an order limit the field HTML stays the same.
        $per_method = (bool) $this->plugin->methods_with_schedule();
        $live       = $this->live_tiles();

        // Validation requires a date only if the field was in the form (the shortcode can be missing or outside the form)
        $marker = '<input type="hidden" name="' . esc_attr(self::RENDERED) . '" value="1" />';

        if (!$all && !$per_method) {
            return [
                'html'  => '<p class="stdd-checkout__empty">' . esc_html__('No delivery dates available. Please contact us.', 'ship-today-delivery-dates') . '</p>' . $marker,
                'data'  => null,
                'close' => '',
            ];
        }

        $selected = $this->posted_ship_date();
        $values   = array_map(function ($slot) {
            return $slot['ship']->format('Y-m-d');
        }, $all);
        if (!in_array($selected, array_slice($values, 0, $count), true)) {
            $selected = !empty($o['checkout_preselect']) && $values ? $values[0] : '';
        }

        $tiles = $this->tiles($schedule, $all, $now);

        $config = [
            'count'     => $count,
            'tiles'     => $tiles,
            'nowOffset' => $this->plugin->now_offset() * 1000,
            'closed'    => $this->switched_message(),
        ];
        // With a limit days fill up, so checkout.js refreshes the tiles after any rejected order
        if ($schedule->max_orders() > 0) {
            $config['refresh']     = true;
            $config['unavailable'] = $this->message('checkout_msg_unavailable');
        }

        $style = '' !== $o['checkout_accent'] ? ' style="--stdd-accent:' . esc_attr($o['checkout_accent']) . '"' : '';

        $html  = '<fieldset class="stdd-checkout" id="stdd-checkout" data-stdd-checkout="' . esc_attr(wp_json_encode($config)) . '"' . $style . '>';
        $html .= '<legend class="stdd-checkout__legend">' . esc_html($o['checkout_label']) . ' <abbr class="required" title="' . esc_attr__('required', 'ship-today-delivery-dates') . '">*</abbr></legend>';
        $html .= '<div class="stdd-checkout__tiles">';
        foreach (self::visible_tiles($tiles, $count) as $tile) {
            $html .= $this->tile_html($tile, $tile['value'] === $selected);
        }
        $html .= '</div>';
        $html .= '<p class="stdd-checkout__notice" role="status" aria-live="polite"' . ($all ? ' hidden>' : '>' . esc_html__('No delivery dates available. Please contact us.', 'ship-today-delivery-dates')) . '</p>';
        $html .= $marker;

        return [
            'html'  => $html,
            'data'  => $live ? $this->data_json($method, $tiles, $count) : null,
            'close' => '</fieldset>',
        ];
    }

    /**
     * Whether the tiles can change under an open checkout: another method has other hours, or a day can fill up.
     */
    private function live_tiles()
    {
        return $this->plugin->methods_with_schedule() || $this->plugin->schedule()->max_orders() > 0;
    }

    /**
     * Slots for a method as JSON in #stdd-checkout-data. The update_checkout fragment replaces this element,
     * checkout.js compares the method and the tiles and rebuilds them, keeping the selection if the date is still free.
     */
    private function data_element($method, array $tiles, $count, $refused = false)
    {
        return wp_get_inline_script_tag($this->data_json($method, $tiles, $count, $refused), self::DATA_ATTRS);
    }

    private function data_json($method, array $tiles, $count, $refused = false)
    {
        $data = [
            'method'    => (string) $method,
            'count'     => $count,
            'tiles'     => $tiles,
            'nowOffset' => $this->plugin->now_offset() * 1000,
            'closed'    => $this->switched_message(),
            'moved'     => $this->message('checkout_msg_method'),
            'empty'     => __('No delivery dates available. Please contact us.', 'ship-today-delivery-dates'),
        ];

        $limit = $this->plugin->schedule()->max_orders() > 0;
        if ($limit) {
            $data['refresh'] = true;
        }
        if ($refused) {
            $data['forced'] = true;
        }
        if ($limit || $refused) {
            $data['unavailable'] = $this->message('checkout_msg_unavailable');
            // The selected day is gone (full, excluded, closed): the script must not blame the shipping method for it.
            $posted = $this->posted_ship_date();
            if ('' !== $posted && ($refused ? !$this->find_slot($posted, null, $method) : $this->plugin->schedule($method)->is_full($posted))) {
                $data['gone'] = $posted;
            }
        }

        return (string) wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP);
    }

    public function checkout_fragments($fragments)
    {
        // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verifies the checkout nonce.
        parse_str(isset($_POST['post_data']) ? sanitize_text_field(wp_unslash($_POST['post_data'])) : '', $posted);
        $refused = !empty($posted[self::REFRESH]);

        if (!$refused && !$this->live_tiles()) {
            return $fragments;
        }

        $this->ignore_own_order();

        $method   = $this->current_method();
        $schedule = $this->plugin->schedule($method);
        $now      = $schedule->now();
        $tiles    = $this->tiles($schedule, $schedule->slots(40, $now, STDD_Plugin::FRONTEND_DAYS), $now);
        $fragments['#stdd-checkout-data'] = $this->data_element($method, $tiles, max(1, (int) $this->plugin->get_options()['checkout_count']), $refused);

        return $fragments;
    }

    /**
     * Shipping method selected in the cart or checkout (first package): "method_id:instance_id" or null.
     * Taken from the package rate, because rate IDs from plugins are not always "method:instance".
     */
    public function current_method()
    {
        if (!function_exists('WC') || !WC()->session) {
            return null;
        }

        $chosen  = (array) WC()->session->get('chosen_shipping_methods', []);
        $rate_id = (string) ($chosen[0] ?? '');
        if ('' === $rate_id) {
            return null;
        }

        foreach ((array) WC()->shipping()->get_packages() as $package) {
            $rate = $package['rates'][$rate_id] ?? null;
            if ($rate instanceof WC_Shipping_Rate) {
                return $rate->get_method_id() . ':' . $rate->get_instance_id();
            }
        }

        return STDD_Plugin::valid_method_key($rate_id) ? $rate_id : null;
    }

    /** Shipping method of an order (first shipping item) or null. */
    private function order_method(WC_Order $order)
    {
        foreach ($order->get_shipping_methods() as $item) {
            return $item->get_method_id() . ':' . $item->get_instance_id();
        }

        return null;
    }

    /**
     * Default tile texts as token templates (from translations), by "large text" setting and whether the slot has a delivery date.
     * The panel shows the same templates, so rendered they match the default tile exactly.
     */
    public static function default_tile_texts($primary, $has_delivery)
    {
        if ($has_delivery && 'delivery' === $primary) {
            /* translators: checkout tile, second line. %s: short weekday and date, e.g. "Mon 09.11" */
            return ['main' => '{delivery_short}', 'sub' => sprintf(_x('ship %s', 'checkout tile', 'ship-today-delivery-dates'), '{ship_short}')];
        }

        return [
            'main' => '{ship_short}',
            'sub'  => $has_delivery
                /* translators: checkout tile, order review and orders list. %s: short weekday and date, e.g. "Tue 10.11" */
                ? sprintf(_x('delivery %s', 'short date line', 'ship-today-delivery-dates'), '{delivery_short}')
                : _x('ship', 'checkout tile without a delivery date', 'ship-today-delivery-dates'),
        ];
    }

    /**
     * Tiles of the free slots, and of the full days before the last of them when the shop shows those, by date.
     * The page gets them all, visible_tiles() and the scripts cut the list to the number of free tiles shown.
     */
    public function tiles(STDD_Schedule $schedule, array $slots, ?DateTimeImmutable $now = null)
    {
        $tiles = array_map([$this, 'tile_data'], $slots);
        if ($slots) {
            foreach ($schedule->full_slots(end($slots)['ship']->format('Y-m-d'), $now) as $slot) {
                $tiles[] = $this->tile_data($slot, true);
            }
            usort($tiles, function ($a, $b) {
                return strcmp($a['value'], $b['value']);
            });
        }

        return $tiles;
    }

    /** The first $count free tiles and the full ones up to the last of them. */
    public static function visible_tiles(array $tiles, $count)
    {
        $free = array_values(array_filter($tiles, function ($tile) {
            return empty($tile['full']);
        }));
        $free = array_slice($free, 0, $count);
        if (!$free) {
            return [];
        }
        $last = end($free)['value'];

        return array_values(array_filter($tiles, function ($tile) use ($last) {
            return strcmp($tile['value'], $last) <= 0;
        }));
    }

    public function tile_data(array $slot, $full = false)
    {
        $o        = $this->plugin->get_options();
        $schedule = $this->plugin->schedule();
        $ship     = $slot['ship'];
        $delivery = $slot['delivery'];
        $name     = function (DateTimeImmutable $d) {
            return STDD_Schedule::day_label((int) $d->format('N'), 'name') . ' ' . $d->format('d.m');
        };

        // Custom tile texts (tokens as in the widget plus {ship_short}, {delivery_short}) or defaults.
        // "today/tomorrow" in {*_when} is computed by PHP at render time: the checkout page is not cached.
        $labels   = $schedule->slot_labels($slot) + [
            'ship_short'     => $this->date_short($ship),
            'delivery_short' => $delivery ? $this->date_short($delivery) : '',
        ];
        $defaults = self::default_tile_texts($o['checkout_primary'], (bool) $delivery);
        $main_tpl = '' !== (string) $o['checkout_tile_main'] ? $this->plugin->t('checkout_tile_main', $o['checkout_tile_main']) : $defaults['main'];
        // Second line: null = default, '' = hidden
        $sub_tpl  = null === $o['checkout_tile_sub'] ? $defaults['sub'] : (string) $o['checkout_tile_sub'];
        if ('' !== $sub_tpl && null !== $o['checkout_tile_sub']) {
            $sub_tpl = $this->plugin->t('checkout_tile_sub', $sub_tpl);
        }

        // Both lines of a tile are read together, so a date token in one keeps the other from repeating it.
        $main = trim($schedule->render_text($main_tpl, $labels, null, $sub_tpl));
        $sub  = '' === $sub_tpl ? '' : trim($schedule->render_text($sub_tpl, $labels, null, $main_tpl));

        /* translators: checkout tile for screen readers. %s: weekday and date, e.g. "Monday 09.11" */
        $aria = sprintf(__('Ship %s', 'ship-today-delivery-dates'), $name($ship));
        if ($delivery) {
            /* translators: checkout tile for screen readers, after the ship date. %s: weekday and date */
            $aria .= ', ' . sprintf(__('delivery %s', 'ship-today-delivery-dates'), $name($delivery));
        }
        /* translators: checkout tile for screen readers. %1$s: weekday (until form), %2$s: time, e.g. "orders until Sunday 20:00" */
        $aria .= ', ' . sprintf(__('orders until %1$s %2$s', 'ship-today-delivery-dates'), STDD_Schedule::day_label((int) $slot['cutoff']->format('N'), 'until'), $slot['cutoff']->format('H:i'));

        // The extra line, unless a custom tile text already says how many places are left.
        $places = $full ? __('Fully booked', 'ship-today-delivery-dates') : ($labels['places_left'] ?? '');
        $status = $full || false === strpos($main_tpl . $sub_tpl, '{places_left}') ? $places : '';
        // The label replaces the tile text for screen readers, so it says it also when a custom text does.
        if ('' !== $places) {
            $aria .= ', ' . $places;
        }

        return ($full ? ['full' => true] : []) + ('' === $status ? [] : ['status' => $status]) + [
            'value'  => $ship->format('Y-m-d'),
            // For the "not available" message: it is about shipping, so its {slot} is the ship date, like on the server.
            // The large tile text in 'label' can be the delivery date.
            'ship'   => $labels['ship_short'],
            'cutoff' => $slot['cutoff']->getTimestamp(),
            'main'   => $main,
            'sub'    => $sub,
            'aria'   => $aria,
            // Slot in messages ({slot}, {next_slot}): the default large text, regardless of custom tile texts
            'label'  => $schedule->render_text($defaults['main'], $labels),
        ];
    }

    private function tile_html(array $tile, $checked)
    {
        $full = !empty($tile['full']);

        return sprintf(
            '<label class="stdd-tile%8$s"><input type="radio" class="stdd-tile__input" name="%1$s" value="%2$s" data-cutoff="%3$d" aria-label="%4$s"%5$s /><span class="stdd-tile__main">%6$s</span>%7$s</label>',
            esc_attr(self::FIELD),
            esc_attr($tile['value']),
            (int) $tile['cutoff'],
            esc_attr($tile['aria']),
            $full ? ' disabled' : ($checked ? ' checked' : ''),
            esc_html($tile['main']),
            ('' !== $tile['sub'] ? '<span class="stdd-tile__sub">' . esc_html($tile['sub']) . '</span>' : '')
                . (isset($tile['status']) ? '<span class="stdd-tile__status">' . esc_html($tile['status']) . '</span>' : ''),
            $full ? ' stdd-tile--full' : ''
        );
    }

    public function enqueue_assets()
    {
        // The block checkout has its own field
        if (!function_exists('is_checkout') || !is_checkout() || is_order_received_page() || has_block('woocommerce/checkout')) {
            return;
        }

        wp_enqueue_style('stdd-checkout', plugins_url('assets/css/checkout.css', STDD_FILE), [], STDD_VERSION);
        wp_enqueue_script('stdd-checkout', plugins_url('assets/js/checkout.js', STDD_FILE), ['jquery'], STDD_VERSION, true);
    }

    /**
     * Date from the form: $_POST when placing the order, post_data when refreshing the review.
     */
    private function posted_ship_date()
    {
        // phpcs:disable WordPress.Security.NonceVerification -- WooCommerce verifies the checkout nonce.
        $value = '';

        if (isset($_POST[self::FIELD])) {
            $value = sanitize_text_field(wp_unslash($_POST[self::FIELD]));
        } elseif (isset($_POST['post_data'])) {
            // Our key and its Y-m-d value are never percent-encoded, so sanitizing the whole string keeps them intact.
            parse_str(sanitize_text_field(wp_unslash($_POST['post_data'])), $data);
            $value = $data[self::FIELD] ?? '';
        }
        // phpcs:enable

        // stdd_ship_date[]=x arrives as an array: no date.
        if (!is_scalar($value)) {
            return '';
        }

        // A real calendar date only: STDD_Schedule::date() throws on one like 2026-13-45.
        return (string) stdd_normalize_ymd(sanitize_text_field((string) $value));
    }

    /**
     * Slot for a ship date, as long as its cutoff has not passed.
     */
    public function find_slot($ship_ymd, ?DateTimeImmutable $now = null, $method = null)
    {
        // By default the method selected at checkout (validation, saving, review row)
        $method = null === $method ? $this->current_method() : $method;

        $this->ignore_own_order();

        foreach ($this->plugin->schedule($method)->slots(40, $now) as $slot) {
            if ($slot['ship']->format('Y-m-d') === $ship_ymd) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * Row in the order review table, refreshed with it by update_checkout.
     */
    public function review_row()
    {
        $o   = $this->plugin->get_options();
        $ymd = $this->posted_ship_date();

        if ('' === $ymd && !empty($o['checkout_preselect'])) {
            $first = $this->plugin->schedule($this->current_method())->slots(1);
            $ymd   = $first ? $first[0]['ship']->format('Y-m-d') : '';
        }

        $slot = '' !== $ymd ? $this->find_slot($ymd) : null;
        if (!$slot) {
            return;
        }

        $text = implode('<br>', array_map('esc_html', array_filter($this->review_lines($slot))));

        printf(
            '<tr class="stdd-review"><th>%s</th><td data-title="%s">%s</td></tr>',
            esc_html($o['checkout_label']),
            esc_attr($o['checkout_label']),
            wp_kses($text, ['br' => []])
        );
    }

    /**
     * Order summary row lines: [ship, delivery or '']. Shared by the classic and block checkout.
     */
    public function review_lines(array $slot)
    {
        return [
            /* translators: order review row. %s: short weekday and date, e.g. "Mon 09.11" */
            sprintf(_x('Ship %s', 'order review row', 'ship-today-delivery-dates'), $this->date_short($slot['ship'])),
            $slot['delivery'] ? $this->delivery_short($slot['delivery']) : '',
        ];
    }

    /**
     * Whether all selected shipping methods are local pickup (no date needed then).
     */
    public function only_local_pickup()
    {
        $ids = function_exists('wc_get_chosen_shipping_method_ids') ? wc_get_chosen_shipping_method_ids() : [];
        if (!$ids) {
            return false;
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce filter.
        $pickup = (array) apply_filters('woocommerce_local_pickup_methods', ['legacy_local_pickup', 'local_pickup', 'pickup_location']);

        return !array_diff($ids, $pickup);
    }

    public function validate($data, $errors)
    {
        // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verifies the checkout nonce.
        if (empty($_POST[self::RENDERED]) || !WC()->cart || !WC()->cart->needs_shipping() || $this->only_local_pickup()) {
            return;
        }

        $ymd = $this->posted_ship_date();

        if ('' === $ymd) {
            $errors->add(self::FIELD, $this->choose_message(true));
            return;
        }

        // The lock taken here is held until the order is saved, so the place found now cannot go to another order.
        if (!$this->lock_day($ymd)) {
            $errors->add(self::FIELD, esc_html($this->busy_message()));
        } elseif (!$this->find_slot($ymd)) {
            // Printed as data-stdd-unavailable on the notice: checkout.js then fetches the tiles again
            $errors->add(self::FIELD, esc_html($this->unavailable_message($ymd)), ['stdd-unavailable' => '1']);
        }
    }

    /**
     * "Choose delivery date." message, shared by the classic and block checkout.
     */
    public function choose_message($html = false)
    {
        $o     = $this->plugin->get_options();
        $label = $o['checkout_label'];
        // Polish lowercases the field label. Translating this as "no" keeps it as entered (e.g. German nouns).
        $lower = 'yes' === _x('yes', 'Lowercase the field label inside "Choose %s."? Translate as "no" to keep it as entered.', 'ship-today-delivery-dates')
            ? (function_exists('mb_strtolower') ? mb_strtolower($label) : strtolower($label))
            : $label;

        // Custom message from settings: {field} = field label (bold in HTML, like the default)
        if ('' !== (string) $o['checkout_msg_choose']) {
            $text = $this->plugin->t('checkout_msg_choose', $o['checkout_msg_choose']);
            return $html
                ? str_replace('{field}', '<strong>' . esc_html($lower) . '</strong>', esc_html($text))
                : str_replace('{field}', $lower, $text);
        }

        if ($html) {
            /* translators: checkout error. %s: field label, e.g. "delivery date" */
            return sprintf(esc_html__('Choose %s.', 'ship-today-delivery-dates'), '<strong>' . esc_html($lower) . '</strong>');
        }

        /* translators: checkout error. %s: field label, e.g. "delivery date" */
        return sprintf(__('Choose %s.', 'ship-today-delivery-dates'), $lower);
    }

    /**
     * Default checkout messages with tokens instead of %s (panel placeholders, value for an empty setting).
     */
    public static function default_messages()
    {
        return [
            /* translators: checkout error. %s: field label, e.g. "delivery date" */
            'checkout_msg_choose'      => str_replace('%s', '{field}', __('Choose %s.', 'ship-today-delivery-dates')),
            /* translators: %s: shipping date, e.g. "pn 26.10" */
            'checkout_msg_closed'      => str_replace('%s', '{slot}', __('Orders for shipping on %s are no longer accepted. Please choose another date.', 'ship-today-delivery-dates')),
            /* translators: %s: shipping date, e.g. "pn 26.10" */
            'checkout_msg_unavailable' => str_replace('%s', '{slot}', __('Shipping on %s is not available. Please choose another date.', 'ship-today-delivery-dates')),
            /* translators: checkout notice when the selected date closes on an open page. %1$s: closed date, %2$s: newly selected date */
            'checkout_msg_switched'    => str_replace(['%1$s', '%2$s'], ['{slot}', '{next_slot}'], __('The %1$s date has just closed, we selected %2$s.', 'ship-today-delivery-dates')),
            'checkout_msg_method'      => __('The {slot} date is not available for this shipping method, we selected {next_slot}.', 'ship-today-delivery-dates'),
        ];
    }

    /** Text from settings or the default, with tokens. */
    public function message($key)
    {
        $o = $this->plugin->get_options();

        return '' !== (string) $o[$key] ? $this->plugin->t($key, $o[$key]) : self::default_messages()[$key];
    }

    /**
     * JS message when the selected slot closes on an open page. JS fills {slot} and {next_slot} from tile.label.
     */
    public function switched_message()
    {
        return $this->message('checkout_msg_switched');
    }

    /**
     * Message for a ship date outside the current slots (cutoff passed or not a ship day).
     */
    public function unavailable_message($ymd)
    {
        $schedule = $this->plugin->schedule($this->current_method());
        $date     = $schedule->date($ymd);
        $closed   = $schedule->is_shipping_day($date) && $schedule->cutoff_for($date) <= $schedule->now();

        return str_replace('{slot}', $this->date_short($date), $this->message($closed ? 'checkout_msg_closed' : 'checkout_msg_unavailable'));
    }

    public function save_to_order($order, $data)
    {
        $ymd = $this->posted_ship_date();
        // Already locked by validate(). Taken here for a date posted without the validated field.
        $slot = '' !== $ymd && $this->lock_day($ymd) ? $this->find_slot($ymd) : null;

        if (!$slot) {
            return;
        }

        $order->update_meta_data(self::META_SHIP, $slot['ship']->format('Y-m-d'));
        $order->update_meta_data(self::META_DELIVERY, $slot['delivery'] ? $slot['delivery']->format('Y-m-d') : '');
        $order->update_meta_data(self::META_CUTOFF, $slot['cutoff']->getTimestamp());
    }

    /* ---------------------------------------------------------
     * After the order is placed
     * --------------------------------------------------------- */

    /**
     * Thank-you page, emails (customer and admin), My Account.
     */
    public function order_item_totals($rows, $order)
    {
        if (!$order instanceof WC_Order) {
            return $rows;
        }

        $ship = $order->get_meta(self::META_SHIP);
        if (!$ship) {
            return $rows;
        }

        $o        = $this->plugin->get_options();
        $schedule = $this->plugin->schedule();
        // Labels from settings, empty = translated default
        $label    = function ($key, $default) use ($o) {
            return '' !== (string) $o[$key] ? $this->plugin->t($key, $o[$key]) : $default;
        };
        $add      = ['stdd_ship' => ['label' => $label('checkout_row_ship_label', __('Ship date:', 'ship-today-delivery-dates')), 'value' => $this->date_long($schedule->date($ship))]];

        $delivery = $order->get_meta(self::META_DELIVERY);
        if ($delivery) {
            $add['stdd_delivery'] = ['label' => $label('checkout_row_delivery_label', __('Planned delivery:', 'ship-today-delivery-dates')), 'value' => $this->date_long($schedule->date($delivery))];
        }

        $result = [];
        $added  = false;
        foreach ($rows as $key => $row) {
            if (!$added && 'order_total' === $key) {
                $result += $add;
                $added   = true;
            }
            $result[$key] = $row;
            if (!$added && 'shipping' === $key) {
                $result += $add;
                $added   = true;
            }
        }

        return $added ? $result : $rows + $add;
    }

    public function admin_order_box($order)
    {
        if (!$order instanceof WC_Order) {
            return;
        }

        $schedule = $this->plugin->schedule();
        $ship     = $order->get_meta(self::META_SHIP);
        $delivery = $order->get_meta(self::META_DELIVERY);
        $edit     = $this->admin_edit && ($order->is_editable() || current_user_can('edit_shop_orders'));

        // No dates and no change field (read-only): nothing to show
        if (!$ship && !$edit) {
            return;
        }

        echo '<div class="stdd-admin-box" style="clear:both;padding-top:8px">';
        echo '<h3>' . esc_html__('Shipping date', 'ship-today-delivery-dates') . '</h3>';

        if ($ship) {
            echo '<p><strong>' . esc_html__('Ship:', 'ship-today-delivery-dates') . '</strong> ' . esc_html($this->date_long($schedule->date($ship)));
            if ($delivery) {
                echo '<br><strong>' . esc_html__('Delivery:', 'ship-today-delivery-dates') . '</strong> ' . esc_html($this->date_long($schedule->date($delivery)));
            }
            echo '</p>';
        }

        if ($edit) {
            printf(
                '<p><label for="stdd_admin_ship_date">%s</label><br><input type="date" id="stdd_admin_ship_date" name="stdd_admin_ship_date" value="%s" /></p>',
                esc_html__('Change ship date:', 'ship-today-delivery-dates'),
                esc_attr($ship)
            );
            wp_nonce_field('stdd_admin_ship_date', 'stdd_admin_nonce');
        }

        echo '</div>';
    }

    public function admin_order_save($order_id, $order = null)
    {
        if (
            !isset($_POST['stdd_admin_nonce'], $_POST['stdd_admin_ship_date']) ||
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['stdd_admin_nonce'])), 'stdd_admin_ship_date') ||
            !current_user_can('edit_shop_orders')
        ) {
            return;
        }

        $order = $order instanceof WC_Order ? $order : wc_get_order($order_id);
        if (!$order) {
            return;
        }

        $new = sanitize_text_field(wp_unslash($_POST['stdd_admin_ship_date']));
        $old = (string) $order->get_meta(self::META_SHIP);

        if ($new === $old) {
            return;
        }

        if ('' !== $new && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $new, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
            if (class_exists('WC_Admin_Meta_Boxes')) {
                /* translators: %s: date entered in the order edit screen */
                WC_Admin_Meta_Boxes::add_error(sprintf(__('Invalid ship date "%s". The ship date was not changed.', 'ship-today-delivery-dates'), $new));
            }
            return;
        }

        $user = wp_get_current_user()->display_name;

        if ('' === $new) {
            $order->delete_meta_data(self::META_SHIP);
            $order->delete_meta_data(self::META_DELIVERY);
            $order->delete_meta_data(self::META_CUTOFF);
            /* translators: order note. %1$s: removed ship date (Y-m-d), %2$s: user name */
            $order->add_order_note(sprintf(__('Ship date %1$s removed (%2$s).', 'ship-today-delivery-dates'), $old, $user));
        } else {
            // Delivery by the order's shipping method (a method can have its own delivery days)
            $schedule = $this->plugin->schedule($this->order_method($order));
            $delivery = $schedule->delivery_for($schedule->date($new));
            $order->update_meta_data(self::META_SHIP, $new);
            $order->update_meta_data(self::META_DELIVERY, $delivery ? $delivery->format('Y-m-d') : '');
            $order->delete_meta_data(self::META_CUTOFF);
            /* translators: order note. %1$s: previous ship date (Y-m-d) or "none", %2$s: new ship date, %3$s: user name */
            $order->add_order_note(sprintf(__('Ship date changed from %1$s to %2$s (%3$s).', 'ship-today-delivery-dates'), $old ?: _x('none', 'no previous ship date', 'ship-today-delivery-dates'), $new, $user));
        }

        $order->save();

        // The admin can go over the limit or free a place: cached widget dates may have changed.
        if ($this->plugin->schedule()->max_orders() > 0) {
            STDD_Schedule::reset_order_counts();
            $this->plugin->purge_cache();
        }
    }

    /* ---------------------------------------------------------
     * Orders list
     * --------------------------------------------------------- */

    public function list_columns($columns)
    {
        $result = [];
        foreach ($columns as $key => $label) {
            $result[$key] = $label;
            if ('order_date' === $key) {
                $result[self::COLUMN] = _x('Shipping', 'column with the ship date', 'ship-today-delivery-dates');
            }
        }
        if (!isset($result[self::COLUMN])) {
            $result[self::COLUMN] = _x('Shipping', 'column with the ship date', 'ship-today-delivery-dates');
        }

        return $result;
    }

    public function list_column_content($column, $order)
    {
        if (self::COLUMN !== $column) {
            return;
        }

        $order = $order instanceof WC_Order ? $order : wc_get_order($order);
        if (!$order) {
            return;
        }

        $schedule = $this->plugin->schedule();
        $ship     = $order->get_meta(self::META_SHIP);

        if (!$ship) {
            return;
        }

        echo esc_html($this->date_short($schedule->date($ship)));
        $delivery = $order->get_meta(self::META_DELIVERY);
        if ($delivery) {
            echo '<br><small>' . esc_html($this->delivery_short($schedule->date($delivery))) . '</small>';
        }
    }

    public function list_sortable_columns($columns)
    {
        $columns[self::COLUMN] = self::COLUMN;
        return $columns;
    }

    /**
     * Sort direction of the ship date column from the address: desc, anything else is asc.
     */
    private function sort_direction($order)
    {
        return is_string($order) && 'desc' === strtolower($order) ? 'DESC' : 'ASC';
    }

    /**
     * HPOS: sorting by ship date (named meta_query clause) and filter by day.
     */
    public function list_query_args($args)
    {
        // phpcs:disable WordPress.Security.NonceVerification -- admin list params, read-only.
        $orderby = isset($_GET['orderby']) ? sanitize_key(wp_unslash($_GET['orderby'])) : '';
        // phpcs:enable
        $filter  = $this->filter_param();

        $meta_query = isset($args['meta_query']) && is_array($args['meta_query']) ? $args['meta_query'] : [];

        if (self::COLUMN === $orderby) {
            $meta_query[self::COLUMN] = ['key' => self::META_SHIP, 'compare' => 'EXISTS'];
            // WooCommerce does not know this column as sortable and has already set DESC, so both are set here.
            // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- compared with fixed values.
            $direction        = $this->sort_direction($_GET['order'] ?? '');
            $args['order']    = $direction;
            // The ID keeps the pages stable among orders of one day.
            $args['orderby']  = [self::COLUMN => $direction, 'ID' => $direction];
        }

        if ('' !== $filter) {
            $meta_query[] = ['key' => self::META_SHIP, 'value' => $filter, 'compare' => '='];
        }

        if ($meta_query) {
            $args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery -- orders list filter, admin only.
        }

        return $args;
    }

    /**
     * Date from the list filter, '' when missing or not a real calendar date (STDD_Schedule::date() throws on 2026-13-45).
     */
    private function filter_param()
    {
        // phpcs:ignore WordPress.Security.NonceVerification -- admin list param, read-only.
        $value = isset($_GET[self::FILTER_PARAM]) ? sanitize_text_field(wp_unslash($_GET[self::FILTER_PARAM])) : '';

        return (string) stdd_normalize_ymd($value);
    }

    public function list_filter_dropdown($order_type = 'shop_order', $which = 'top')
    {
        if ('shop_order' !== $order_type || 'top' !== $which) {
            return;
        }

        $this->print_filter_dropdown();
    }

    public function legacy_filter_dropdown($post_type)
    {
        if ('shop_order' === $post_type) {
            $this->print_filter_dropdown();
        }
    }

    /**
     * Ship dates for the orders list filter: the nearest real ship day from today on, FILTER_BEFORE dates before it and
     * FILTER_AFTER after it. Covers the global schedule and the method schedules. Manually excluded dates stay in and
     * count as entries, see STDD_Schedule::could_ship(), but "nearest" is a real ship day, so it is never an excluded date.
     * Without a real ship day in the next MAX_SEARCH_DAYS the list goes around today and has no "nearest".
     *
     * @return array{dates:string[],nearest:string}
     */
    public function filter_dates()
    {
        $schedules = [$this->plugin->schedule()];
        foreach ($this->plugin->methods_with_schedule() as $method) {
            $schedules[] = $this->plugin->schedule($method);
        }

        $could_ship = function (DateTimeImmutable $day) use ($schedules) {
            foreach ($schedules as $schedule) {
                if ($schedule->could_ship($day)) {
                    return true;
                }
            }
            return false;
        };

        $ships = function (DateTimeImmutable $day) use ($schedules) {
            foreach ($schedules as $schedule) {
                if ($schedule->is_shipping_day($day)) {
                    return true;
                }
            }
            return false;
        };

        $today   = $schedules[0]->now()->setTime(0, 0);
        $anchor  = $today;
        $later   = [];
        $before  = [];
        $nearest = '';

        // As far as slots() looks, so orders placed for the first day after a long break are on the list.
        for ($i = 0; $i <= STDD_Schedule::MAX_SEARCH_DAYS; $i++) {
            $day = $today->modify('+' . $i . ' days');
            if ($ships($day)) {
                $anchor  = $day;
                $nearest = $day->format('Y-m-d');
                break;
            }
        }

        // $later starts with the anchor day: the nearest date (also one that ships only through the stdd_is_shipping_day filter).
        for ($i = 0; $i <= 120 && count($later) <= self::FILTER_AFTER; $i++) {
            $day = $anchor->modify('+' . $i . ' days');
            if ($could_ship($day) || $day->format('Y-m-d') === $nearest) {
                $later[] = $day->format('Y-m-d');
            }
        }
        for ($i = 1; $i <= 120 && count($before) < self::FILTER_BEFORE; $i++) {
            $day = $anchor->modify('-' . $i . ' days');
            if ($could_ship($day)) {
                $before[] = $day->format('Y-m-d');
            }
        }

        return ['dates' => array_merge(array_reverse($before), $later), 'nearest' => $nearest];
    }

    private function print_filter_dropdown()
    {
        $schedule = $this->plugin->schedule();
        $current  = $this->filter_param();
        $list     = $this->filter_dates();
        $dates    = $list['dates'];

        // A date from outside the list (older link, bookmark) stays selectable.
        if ('' !== $current && !in_array($current, $dates, true)) {
            $dates[] = $current;
            sort($dates);
        }

        echo '<select name="' . esc_attr(self::FILTER_PARAM) . '"><option value="">' . esc_html__('Shipping: all', 'ship-today-delivery-dates') . '</option>';
        foreach ($dates as $ymd) {
            /* translators: orders list filter. %s: short weekday and date, e.g. "Mon 09.11.2026" */
            $label = sprintf(__('Shipping: %s', 'ship-today-delivery-dates'), $this->date_short($schedule->date($ymd)) . '.' . substr($ymd, 0, 4));
            if ($ymd === $list['nearest']) {
                /* translators: orders list filter, the nearest ship date. %s: option text, e.g. "Shipping: Mon 09.11.2026" */
                $label = sprintf(__('%s (nearest)', 'ship-today-delivery-dates'), $label);
            }
            if ($schedule->is_listed_excluded_date($ymd)) {
                /* translators: orders list filter, a date from the "Excluded dates" setting. %s: option text, e.g. "Shipping: Mon 09.11.2026" */
                $label = sprintf(__('%s (excluded date)', 'ship-today-delivery-dates'), $label);
            } elseif ($schedule->is_closed_today($ymd)) {
                /* translators: orders list filter, today closed with the "No more shipping today" button. %s: option text, e.g. "Shipping: Mon 09.11.2026" */
                $label = sprintf(__('%s (closed today)', 'ship-today-delivery-dates'), $label);
            }
            printf('<option value="%s"%s>%s</option>', esc_attr($ymd), selected($current, $ymd, false), esc_html($label));
        }
        echo '</select>';
    }

    /**
     * Legacy posts table (shops without HPOS).
     */
    public function legacy_list_request($vars)
    {
        if (!is_admin() || ($vars['post_type'] ?? '') !== 'shop_order') {
            return $vars;
        }

        if (($vars['orderby'] ?? '') === self::COLUMN) {
            $vars['meta_key'] = self::META_SHIP; // phpcs:ignore WordPress.DB.SlowDBQuery
            $direction        = $this->sort_direction($vars['order'] ?? '');
            $vars['order']    = $direction;
            $vars['orderby']  = ['meta_value' => $direction, 'ID' => $direction];
        }

        $filter = $this->filter_param();
        if ('' !== $filter) {
            $vars['meta_query'][] = ['key' => self::META_SHIP, 'value' => $filter]; // phpcs:ignore WordPress.DB.SlowDBQuery
        }

        return $vars;
    }

    /* ---------------------------------------------------------
     * Date formatting
     * --------------------------------------------------------- */

    private function date_short(DateTimeImmutable $d)
    {
        return STDD_Schedule::day_label((int) $d->format('N'), 'short') . ' ' . $d->format('d.m');
    }

    private function date_long(DateTimeImmutable $d)
    {
        return STDD_Schedule::day_label((int) $d->format('N'), 'name') . ', ' . $d->format('d.m.Y');
    }

    /** Delivery line: tile, order review, orders list. */
    private function delivery_short(DateTimeImmutable $d)
    {
        /* translators: checkout tile, order review and orders list. %s: short weekday and date, e.g. "Tue 10.11" */
        return sprintf(_x('delivery %s', 'short date line', 'ship-today-delivery-dates'), $this->date_short($d));
    }
}
