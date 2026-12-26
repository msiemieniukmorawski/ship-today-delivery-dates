<?php
/**
 * "No more shipping today": the shop closes the current ship day with one click and can open it again.
 *
 * The option holds one date, not a flag, so it expires by itself at midnight in the shop timezone. It is apart from the
 * settings, so saving them does not remove it. STDD_Schedule treats the date like an excluded one.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class STDD_Close_Today
{
    /** Y-m-d of the closed day. */
    const OPTION = 'stdd_closed_date';

    /** admin-post.php action, also the nonce action. */
    const ACTION = 'stdd_close_today';

    const NONCE = 'stdd_close_nonce';

    /** Transient (per user): a button from an out of date page was refused, the message has not been shown yet. */
    const STALE = 'stdd_close_stale_';

    /** The form for the button on the settings screen, which is inside the WooCommerce form. */
    const FORM_ID = 'stdd-close-today';

    /** @var STDD_Plugin */
    private $plugin;

    public function __construct(STDD_Plugin $plugin)
    {
        $this->plugin = $plugin;

        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
        add_action('admin_notices', [$this, 'orders_list_notice']);
    }

    /** Today in the shop timezone. */
    private function today()
    {
        return $this->plugin->schedule()->now()->format('Y-m-d');
    }

    public function is_closed()
    {
        return get_option(self::OPTION) === $this->today();
    }

    /** Whether today is a ship day in the main schedule or for some shipping method. */
    public function can_close()
    {
        foreach (array_merge([null], $this->plugin->methods_with_schedule()) as $method) {
            $schedule = $this->plugin->schedule($method);
            if ($schedule->is_shipping_day($schedule->now())) {
                return true;
            }
        }

        return false;
    }

    /** Does nothing when today is already closed or is not a ship day. */
    public function close()
    {
        if ($this->is_closed() || !$this->can_close()) {
            return;
        }

        $today = $this->today();
        update_option(self::OPTION, $today);

        /**
         * Shipping was closed for today.
         *
         * @param string $today Y-m-d in the shop timezone.
         */
        do_action('stdd_shipping_closed', $today);
    }

    public function reopen()
    {
        if (!$this->is_closed()) {
            return;
        }

        $today = $this->today();
        delete_option(self::OPTION);

        /**
         * A day closed with the button was opened again.
         *
         * @param string $today Y-m-d in the shop timezone.
         */
        do_action('stdd_shipping_reopened', $today);
    }

    public function handle()
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        if ('POST' !== $method) {
            wp_die(esc_html__('Sorry, you are not allowed to do this.', 'ship-today-delivery-dates'), '', ['response' => 405]);
        }
        check_admin_referer(self::ACTION, self::NONCE);
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Sorry, you are not allowed to do this.', 'ship-today-delivery-dates'), '', ['response' => 403]);
        }

        $do   = isset($_POST['stdd_do']) ? sanitize_key(wp_unslash($_POST['stdd_do'])) : '';
        $date = isset($_POST['stdd_date']) ? sanitize_text_field(wp_unslash($_POST['stdd_date'])) : '';
        // The button was about the day it was shown on: a page left open over midnight must not touch the new day.
        if ($date !== $this->today()) {
            set_transient(self::STALE . get_current_user_id(), 1, 5 * MINUTE_IN_SECONDS);
        } elseif ('close' === $do) {
            $this->close();
        } elseif ('reopen' === $do) {
            $this->reopen();
        }

        wp_safe_redirect(wp_get_referer() ?: STDD_Plugin::settings_url());
        exit;
    }

    /** Above the orders list, HPOS and the legacy posts table. */
    public function orders_list_notice()
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        // The HPOS order edit screen has the same screen ID as the list, with "action" in the address.
        // phpcs:ignore WordPress.Security.NonceVerification -- only tells the list from the edit screen.
        if (!$screen || !in_array($screen->id, ['woocommerce_page_wc-orders', 'edit-shop_order'], true) || isset($_GET['action'])) {
            return;
        }
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        $this->stale_message('<div class="notice notice-error"><p>', '</p></div>');
        if (!$this->is_closed() && !$this->can_close()) {
            return;
        }

        printf('<div class="notice %s"><form method="post" action="%s">', $this->is_closed() ? 'notice-warning' : 'notice-info', esc_url(admin_url('admin-post.php')));
        $this->print_hidden_fields();
        $this->print_state('');
        echo '</form></div>';
    }

    /** Next to the upcoming dates in the settings. */
    public function settings_panel()
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        // Also when the new day is not a ship day and there is no button.
        $this->stale_message('<p class="notice notice-error inline">', '</p>');
        if (!$this->is_closed() && !$this->can_close()) {
            return;
        }

        $this->print_state(self::FORM_ID);
        add_action('admin_footer', [$this, 'print_footer_form']);
    }

    public function print_footer_form()
    {
        printf('<form method="post" id="%s" action="%s">', esc_attr(self::FORM_ID), esc_url(admin_url('admin-post.php')));
        $this->print_hidden_fields();
        echo '</form>';
    }

    /** Once, after a refused button. */
    private function stale_message($before, $after)
    {
        $key = self::STALE . get_current_user_id();
        if (!get_transient($key)) {
            return;
        }
        delete_transient($key);

        echo wp_kses_post($before) . esc_html__('This page was out of date, so nothing was changed. Click the button again.', 'ship-today-delivery-dates') . wp_kses_post($after);
    }

    private function print_hidden_fields()
    {
        printf('<input type="hidden" name="action" value="%s" />', esc_attr(self::ACTION));
        printf('<input type="hidden" name="stdd_date" value="%s" />', esc_attr($this->today()));
        wp_nonce_field(self::ACTION, self::NONCE);
    }

    /** The button, and once closed also the state and the orders already placed for today. */
    private function print_state($form_id)
    {
        $closed = $this->is_closed();

        if ($closed) {
            $today = $this->today();
            // The same count as the order limit.
            $count = STDD_Schedule::order_count($today);

            echo '<p><strong>' . esc_html__('Shipping is closed for today.', 'ship-today-delivery-dates') . '</strong> ';
            /* translators: %d: number of orders */
            echo esc_html(sprintf(_n('%d order is set to ship today and stays unchanged.', '%d orders are set to ship today and stay unchanged.', $count, 'ship-today-delivery-dates'), $count));
            $url = $this->orders_url($today);
            if ('' !== $url) {
                echo ' <a href="' . esc_url($url) . '">' . esc_html__('Show orders for today', 'ship-today-delivery-dates') . '</a>';
            }
            echo '</p>';
        }

        printf(
            '<p><button type="submit" class="button" name="stdd_do" value="%s"%s>%s</button></p>',
            $closed ? 'reopen' : 'close',
            '' === $form_id ? '' : ' form="' . esc_attr($form_id) . '"',
            $closed ? esc_html__('Reopen today', 'ship-today-delivery-dates') : esc_html__('No more shipping today', 'ship-today-delivery-dates')
        );
    }

    /** Orders list filtered to a ship date, '' when the list has no ship date filter (column off or module never on). */
    private function orders_url($ymd)
    {
        $o = $this->plugin->get_options();
        if (empty($o['checkout_list_column']) || (empty($o['checkout_enabled']) && empty($o['checkout_dates_when_disabled']))) {
            return '';
        }

        $hpos = class_exists('\Automattic\WooCommerce\Utilities\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

        return add_query_arg(
            [STDD_Checkout::FILTER_PARAM => $ymd],
            admin_url($hpos ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order')
        );
    }
}
