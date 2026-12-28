<?php
/**
 * Slot engine: next shipments, cutoffs and delivery dates.
 *
 * Plain DateTimeImmutable logic in the shop timezone, no HTML.
 *
 * - ship day: a selected weekday that is not a holiday, or an extra shipping date; never an excluded date or today
 *   closed with the button (STDD_Close_Today),
 * - cutoff: the time set for that weekday, moved N days back (0 = same day),
 * - delivery: the Nth delivery day after shipping, skipping no-delivery days and holidays (0 = no date),
 * - full day: with an order limit set, a ship day that already has that many orders gets no slot (full_slots() lists them
 *   for the checkout tiles that show them as unavailable).
 *
 * A method schedule is the same options with overridden days, cutoffs, offsets and optionally delivery days,
 * see STDD_Plugin::schedule($method). Holidays, excluded dates, extra shipping dates and no-delivery days are shared.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class STDD_Schedule
{
    /** How many days ahead to look for slots. */
    const HORIZON_DAYS = 60;

    /** With no slot in the usual window (a long break), how far ahead to look for the first one. */
    const MAX_SEARCH_DAYS = 366;

    /** Cutoff of an extra shipping date entered without a time. */
    const EXTRA_DEFAULT_TIME = '12:00';

    /** A longer excluded range is most likely a typo, so it is ignored. */
    const MAX_RANGE_DAYS = 366;

    /** @var array */
    private $options;

    /** @var DateTimeZone */
    private $tz;

    /** @var array<string,string>|null Holidays: Y-m-d => name. */
    private $holidays = null;

    /** @var array<string,bool>|null */
    private $excluded = null;

    /** @var array<string,string>|null Extra shipping dates: Y-m-d => cutoff H:i. */
    private $extra = null;

    /** @var string|null Shipping method instance ID ("flat_rate:3"), null = global. Last argument of the filters. */
    private $method;

    /** @var array{from:string,counts:array<string,int>}|null Orders per ship date from a day on. One count for all schedules. */
    private static $order_counts = null;

    /** @var int Order left out of the counts: the one the customer is paying for again. */
    private static $ignored_order = 0;

    public function __construct(array $options, ?DateTimeZone $tz = null, ?string $method = null)
    {
        $this->options = $options;
        $this->tz      = $tz ?: wp_timezone();
        $this->method  = $method;
    }

    public function method(): ?string
    {
        return $this->method;
    }

    /**
     * Weekday name in the form the sentence needs (ISO-8601: 1 = Monday).
     * Each form is a separate string because Polish declension and the "w"/"we" preposition depend on the day.
     *
     * @param string $form 'name' (Monday), 'until' (after "until"), 'on' (on Monday), 'short' (Mon).
     */
    public static function day_label(int $weekday, string $form): string
    {
        switch ($form) {
            case 'until':
                $days = [
                    1 => _x('Monday', 'weekday after "until", e.g. "until Monday 20:00" (Polish: genitive)', 'ship-today-delivery-dates'),
                    2 => _x('Tuesday', 'weekday after "until", e.g. "until Monday 20:00" (Polish: genitive)', 'ship-today-delivery-dates'),
                    3 => _x('Wednesday', 'weekday after "until", e.g. "until Monday 20:00" (Polish: genitive)', 'ship-today-delivery-dates'),
                    4 => _x('Thursday', 'weekday after "until", e.g. "until Monday 20:00" (Polish: genitive)', 'ship-today-delivery-dates'),
                    5 => _x('Friday', 'weekday after "until", e.g. "until Monday 20:00" (Polish: genitive)', 'ship-today-delivery-dates'),
                    6 => _x('Saturday', 'weekday after "until", e.g. "until Monday 20:00" (Polish: genitive)', 'ship-today-delivery-dates'),
                    7 => _x('Sunday', 'weekday after "until", e.g. "until Monday 20:00" (Polish: genitive)', 'ship-today-delivery-dates'),
                ];
                break;
            case 'on':
                $days = [
                    1 => _x('on Monday', 'weekday with preposition, e.g. "we will ship on Monday"', 'ship-today-delivery-dates'),
                    2 => _x('on Tuesday', 'weekday with preposition, e.g. "we will ship on Monday"', 'ship-today-delivery-dates'),
                    3 => _x('on Wednesday', 'weekday with preposition, e.g. "we will ship on Monday"', 'ship-today-delivery-dates'),
                    4 => _x('on Thursday', 'weekday with preposition, e.g. "we will ship on Monday"', 'ship-today-delivery-dates'),
                    5 => _x('on Friday', 'weekday with preposition, e.g. "we will ship on Monday"', 'ship-today-delivery-dates'),
                    6 => _x('on Saturday', 'weekday with preposition, e.g. "we will ship on Monday"', 'ship-today-delivery-dates'),
                    7 => _x('on Sunday', 'weekday with preposition, e.g. "we will ship on Monday"', 'ship-today-delivery-dates'),
                ];
                break;
            case 'short':
                $days = [
                    1 => _x('Mon', 'short weekday name, e.g. on checkout tiles "Mon 09.11"', 'ship-today-delivery-dates'),
                    2 => _x('Tue', 'short weekday name, e.g. on checkout tiles "Mon 09.11"', 'ship-today-delivery-dates'),
                    3 => _x('Wed', 'short weekday name, e.g. on checkout tiles "Mon 09.11"', 'ship-today-delivery-dates'),
                    4 => _x('Thu', 'short weekday name, e.g. on checkout tiles "Mon 09.11"', 'ship-today-delivery-dates'),
                    5 => _x('Fri', 'short weekday name, e.g. on checkout tiles "Mon 09.11"', 'ship-today-delivery-dates'),
                    6 => _x('Sat', 'short weekday name, e.g. on checkout tiles "Mon 09.11"', 'ship-today-delivery-dates'),
                    7 => _x('Sun', 'short weekday name, e.g. on checkout tiles "Mon 09.11"', 'ship-today-delivery-dates'),
                ];
                break;
            default:
                $days = [
                    1 => _x('Monday', 'weekday name inside a sentence, e.g. "Ship date: Monday, 09.11.2026" (Polish: lowercase nominative)', 'ship-today-delivery-dates'),
                    2 => _x('Tuesday', 'weekday name inside a sentence, e.g. "Ship date: Monday, 09.11.2026" (Polish: lowercase nominative)', 'ship-today-delivery-dates'),
                    3 => _x('Wednesday', 'weekday name inside a sentence, e.g. "Ship date: Monday, 09.11.2026" (Polish: lowercase nominative)', 'ship-today-delivery-dates'),
                    4 => _x('Thursday', 'weekday name inside a sentence, e.g. "Ship date: Monday, 09.11.2026" (Polish: lowercase nominative)', 'ship-today-delivery-dates'),
                    5 => _x('Friday', 'weekday name inside a sentence, e.g. "Ship date: Monday, 09.11.2026" (Polish: lowercase nominative)', 'ship-today-delivery-dates'),
                    6 => _x('Saturday', 'weekday name inside a sentence, e.g. "Ship date: Monday, 09.11.2026" (Polish: lowercase nominative)', 'ship-today-delivery-dates'),
                    7 => _x('Sunday', 'weekday name inside a sentence, e.g. "Ship date: Monday, 09.11.2026" (Polish: lowercase nominative)', 'ship-today-delivery-dates'),
                ];
        }

        return $days[$weekday] ?? '';
    }

    /**
     * Relative day words, shared by render_text() and notice.js (through frontend_config()).
     */
    public static function words(): array
    {
        return [
            'today'    => _x('today', 'relative day, e.g. "we will ship today"', 'ship-today-delivery-dates'),
            'tomorrow' => _x('tomorrow', 'relative day, e.g. "we will ship tomorrow"', 'ship-today-delivery-dates'),
            /* translators: {cutoff_when} for today/tomorrow. %1$s: "today" or "tomorrow", %2$s: time, e.g. "today until 14:00" */
            'relative' => __('%1$s until %2$s', 'ship-today-delivery-dates'),
            /* translators: {cutoff_when} for later days. %1$s: weekday (until form), %2$s: time, e.g. "until Sunday 20:00" */
            'until'    => __('until %1$s %2$s', 'ship-today-delivery-dates'),
            /* translators: weekday with its date, for a day a week or more ahead. %1$s: weekday in the form the sentence needs, e.g. "on Monday", %2$s: date, e.g. "01.03" */
            'dated'    => _x('%1$s, %2$s', 'weekday with date', 'ship-today-delivery-dates'),
        ];
    }

    public function timezone(): DateTimeZone
    {
        return $this->tz;
    }

    /**
     * "Now" in the shop timezone. The filter lets test mode replace it.
     */
    public function now(): DateTimeImmutable
    {
        $now = apply_filters('stdd_now', new DateTimeImmutable('now', $this->tz));

        return $now instanceof DateTimeImmutable ? $now->setTimezone($this->tz) : new DateTimeImmutable('now', $this->tz);
    }

    public function date(string $ymd): DateTimeImmutable
    {
        return new DateTimeImmutable($ymd . ' 00:00:00', $this->tz);
    }

    /* ---------------------------------------------------------
     * Ship days
     * --------------------------------------------------------- */

    public function is_shipping_weekday(DateTimeImmutable $day): bool
    {
        return in_array((int) $day->format('N'), array_map('intval', (array) ($this->options['delivery_days'] ?? [])), true);
    }

    /**
     * A holiday not ignored in settings and not turned into an extra shipping date, or a manually excluded date.
     */
    public function is_blocked(string $ymd): bool
    {
        return $this->is_excluded_date($ymd) || ($this->is_blocked_holiday($ymd) && !$this->is_extra_date($ymd));
    }

    private function is_blocked_holiday(string $ymd): bool
    {
        return $this->is_holiday($ymd) && !in_array($ymd, (array) ($this->options['excluded_holiday_dates'] ?? []), true);
    }

    /**
     * A ship day if it were not manually excluded. Orders can still sit on an excluded date
     * (placed before the exclusion, or moved there in the order admin), so the orders list filter keeps it.
     */
    public function could_ship(DateTimeImmutable $day): bool
    {
        $ymd = $day->format('Y-m-d');

        return $this->is_extra_date($ymd) || ($this->is_shipping_weekday($day) && !$this->is_blocked_holiday($ymd));
    }

    public function is_shipping_day(DateTimeImmutable $day): bool
    {
        $ymd    = $day->format('Y-m-d');
        $result = !$this->is_excluded_date($ymd) && $this->could_ship($day);

        return (bool) apply_filters('stdd_is_shipping_day', $result, $ymd, $this->method);
    }

    /**
     * Cutoff for a ship day.
     */
    public function cutoff_for(DateTimeImmutable $ship_day): DateTimeImmutable
    {
        $weekday = (int) $ship_day->format('N');
        $ymd     = $ship_day->format('Y-m-d');
        $extra   = $this->is_extra_date($ymd);
        // An extra shipping date has its own cutoff on the same day, also when its weekday is a regular ship day.
        $default = $extra ? $this->extra[$ymd] : $this->cutoff_time($weekday);
        $time    = (string) apply_filters('stdd_cutoff_time', $default, $weekday, $ymd, $this->method);

        if (!preg_match('/^(\d{2}):(\d{2})$/', $time, $m)) {
            $time = '14:00';
            $m    = [null, '14', '00'];
        }

        $offset = $extra ? 0 : $this->cutoff_offset($weekday);

        return $ship_day->setTime(0, 0)->modify('-' . $offset . ' days')->setTime((int) $m[1], (int) $m[2]);
    }

    public function cutoff_time(int $weekday): string
    {
        $times = (array) ($this->options['cutoff_times'] ?? []);

        if (isset($times[$weekday]) && preg_match('/^\d{2}:\d{2}$/', $times[$weekday])) {
            return $times[$weekday];
        }

        return $this->options['cutoff_time'] ?? '14:00';
    }

    public function cutoff_offset(int $weekday): int
    {
        $offsets = (array) ($this->options['cutoff_offsets'] ?? []);

        return max(0, min(6, (int) ($offsets[$weekday] ?? 0)));
    }

    /* ---------------------------------------------------------
     * Delivery
     * --------------------------------------------------------- */

    /**
     * Delivery day: not a no-delivery day and not a public holiday
     * (ignoring a holiday only affects shipping, couriers still do not run).
     */
    public function is_delivery_day(DateTimeImmutable $day): bool
    {
        $no_delivery = array_map('intval', (array) ($this->options['no_delivery_days'] ?? [7]));

        return !in_array((int) $day->format('N'), $no_delivery, true) && !$this->is_holiday($day->format('Y-m-d'));
    }

    public function delivery_for(DateTimeImmutable $ship_day): ?DateTimeImmutable
    {
        $days = (int) ($this->options['delivery_offset'] ?? 0);

        if ($days <= 0) {
            return null;
        }

        $day = $ship_day->setTime(0, 0);

        for ($guard = 0; $days > 0 && $guard < 60; $guard++) {
            $day = $day->modify('+1 day');
            if ($this->is_delivery_day($day)) {
                $days--;
            }
        }

        return $day;
    }

    /* ---------------------------------------------------------
     * Slots
     * --------------------------------------------------------- */

    /**
     * Next slots whose cutoff has not passed.
     *
     * With none within STDD_Plugin::FRONTEND_DAYS (a long break) the search goes on up to MAX_SEARCH_DAYS, and the
     * result covers FRONTEND_DAYS from the first slot found. That does not depend on $horizon_days, so the tiles and the
     * widget (42 days) offer the same dates as the server validation (60 days).
     *
     * @return array<int,array{cutoff:DateTimeImmutable,ship:DateTimeImmutable,delivery:?DateTimeImmutable}>
     */
    public function slots(int $count = 1, ?DateTimeImmutable $now = null, int $horizon_days = self::HORIZON_DAYS): array
    {
        $now   = $now ? $now->setTimezone($this->tz) : $this->now();
        $today = $now->setTime(0, 0);
        $slots = [];

        $window = STDD_Plugin::FRONTEND_DAYS;
        $search = $horizon_days >= $window ? self::MAX_SEARCH_DAYS : $horizon_days;
        $end    = $horizon_days;

        for ($i = 0; $i <= ($slots ? $end : $search) && count($slots) < $count; $i++) {
            $day = $today->modify('+' . $i . ' days');

            if (!$this->is_shipping_day($day)) {
                continue;
            }

            $cutoff = $this->cutoff_for($day);

            if ($cutoff <= $now || $this->is_full($day->format('Y-m-d'))) {
                continue;
            }

            if (!$slots && $i > $window) {
                $end = max($horizon_days, min(self::MAX_SEARCH_DAYS, $i + $window));
            }

            $slots[] = [
                'cutoff'   => $cutoff,
                'ship'     => $day,
                'delivery' => $this->delivery_for($day),
            ];
        }

        return apply_filters('stdd_slots', $slots, $count, $now, $this->method);
    }

    /**
     * Ship dates (Y-m-d) in a day range, regardless of the cutoff.
     */
    public function shipping_dates(?DateTimeImmutable $from = null, int $days = self::HORIZON_DAYS): array
    {
        $from  = ($from ?: $this->now())->setTime(0, 0);
        $dates = [];

        for ($i = 0; $i <= $days; $i++) {
            $day = $from->modify('+' . $i . ' days');
            if ($this->is_shipping_day($day)) {
                $dates[] = $day->format('Y-m-d');
            }
        }

        return $dates;
    }

    /**
     * Slot labels for text tokens. Relative words are added by JS and render_text().
     */
    public function slot_labels(array $slot): array
    {
        $cutoff   = $slot['cutoff'];
        $ship     = $slot['ship'];
        $delivery = $slot['delivery'];

        // Only when there is something to say, so the page data stays as it was without the threshold.
        $places = $this->places_left_text($ship->format('Y-m-d'));

        return ('' === $places ? [] : ['places_left' => $places]) + [
            'cutoff'        => $cutoff->getTimestamp(),
            'cutoff_ymd'    => $cutoff->format('Y-m-d'),
            'cutoff_time'   => $cutoff->format('H:i'),
            'cutoff_day'    => self::day_label((int) $cutoff->format('N'), 'until'),
            'cutoff_date'   => $cutoff->format('d.m'),
            'ship_ymd'      => $ship->format('Y-m-d'),
            'ship_day'      => self::day_label((int) $ship->format('N'), 'on'),
            'ship_date'     => $ship->format('d.m'),
            'delivery_ymd'  => $delivery ? $delivery->format('Y-m-d') : '',
            'delivery_day'  => $delivery ? self::day_label((int) $delivery->format('N'), 'on') : '',
            'delivery_date' => $delivery ? $delivery->format('d.m') : '',
        ];
    }

    /**
     * Replaces slot tokens in a text. {countdown} stays as a marker for JS.
     * A weekday a week or more ahead gets its date ("on Monday, 01.03"), unless the date token is there already.
     * The same rule as renderText() in notice.js. $next_to is a text shown beside this one, its date tokens count too.
     * Optional \$labels['ship_short'] and ['delivery_short'] provide {ship_short} and {delivery_short} (checkout tiles).
     */
    public function render_text(string $text, array $labels, ?DateTimeImmutable $now = null, string $next_to = ''): string
    {
        $now      = $now ?: $this->now();
        $today    = $now->format('Y-m-d');
        $tomorrow = $now->modify('+1 day')->format('Y-m-d');

        $words    = self::words();

        $when = function ($ymd, $default) use ($today, $tomorrow, $words) {
            if ($ymd === $today) {
                return $words['today'];
            }
            return $ymd === $tomorrow ? $words['tomorrow'] : $default;
        };

        // Calendar days, so counted as Y-m-d without the shop timezone: a DST change must not shorten a week.
        $week_ahead = gmdate('Y-m-d', strtotime($today . ' 00:00:00 UTC') + 7 * DAY_IN_SECONDS);
        $shown      = $text . $next_to;
        $weekday    = function ($kind) use ($labels, $words, $week_ahead, $shown) {
            $day = $labels[$kind . '_day'];

            if ('' === $day || $labels[$kind . '_ymd'] < $week_ahead
                || false !== strpos($shown, '{' . $kind . '_date}') || false !== strpos($shown, '{' . $kind . '_short}')) {
                return $day;
            }
            return sprintf($words['dated'], $day, $labels[$kind . '_date']);
        };

        $cutoff_day   = $weekday('cutoff');
        $ship_day     = $weekday('ship');
        $delivery_day = $weekday('delivery');

        $cutoff_when = $labels['cutoff_ymd'] === $today || $labels['cutoff_ymd'] === $tomorrow
            ? sprintf($words['relative'], $when($labels['cutoff_ymd'], ''), $labels['cutoff_time'])
            : sprintf($words['until'], $cutoff_day, $labels['cutoff_time']);

        $replace = [
            '{cutoff_when}'   => $cutoff_when,
            '{cutoff_day}'    => $cutoff_day,
            '{cutoff_time}'   => $labels['cutoff_time'],
            '{cutoff_date}'   => $labels['cutoff_date'],
            '{ship_when}'     => $when($labels['ship_ymd'], $ship_day),
            '{ship_day}'      => $ship_day,
            '{ship_date}'     => $labels['ship_date'],
            '{delivery_when}' => $labels['delivery_ymd'] ? $when($labels['delivery_ymd'], $delivery_day) : '',
            '{delivery_day}'  => $delivery_day,
            '{delivery_date}' => $labels['delivery_date'],
            '{places_left}'   => $labels['places_left'] ?? '',
        ];
        // Short forms from the checkout tiles, only when the caller passes them (the widget doesn't)
        foreach (['ship_short', 'delivery_short'] as $key) {
            if (isset($labels[$key])) {
                $replace['{' . $key . '}'] = (string) $labels[$key];
            }
        }

        return strtr($text, $replace);
    }

    /* ---------------------------------------------------------
     * Order limit per ship day
     * --------------------------------------------------------- */

    /**
     * Limit of orders per ship day, 0 = none. Only the checkout module stores ship dates, so without it there is no limit.
     */
    public function max_orders(): int
    {
        return empty($this->options['checkout_enabled']) ? 0 : max(0, (int) ($this->options['checkout_max_orders'] ?? 0));
    }

    /**
     * Whether a ship day has reached the order limit. All shipping methods share one count.
     */
    public function is_full(string $ymd): bool
    {
        $max = $this->max_orders();

        if ($max <= 0) {
            return false;
        }

        $count = self::order_count($ymd);

        return (bool) apply_filters('stdd_is_full_day', $count >= $max, $ymd, $count, $max, $this->method);
    }

    /** From how many free places on the customer is told about them, 0 = never (also without a limit). */
    public function places_threshold(): int
    {
        return $this->max_orders() > 0 ? max(0, (int) ($this->options['checkout_places_threshold'] ?? 0)) : 0;
    }

    /** The number to show for this many free places, null when nothing is shown. */
    public static function visible_places(int $left, int $threshold): ?int
    {
        return $left > 0 && $left <= $threshold ? $left : null;
    }

    /** "3 places left" for a ship day, '' when nothing is shown. The same count as is_full(). */
    public function places_left_text(string $ymd): string
    {
        $threshold = $this->places_threshold();
        $left      = $threshold > 0 ? self::visible_places($this->max_orders() - self::order_count($ymd), $threshold) : null;

        /* translators: %d: free places on a ship day before it reaches the order limit */
        return null === $left ? '' : sprintf(_n('%d place left', '%d places left', $left, 'ship-today-delivery-dates'), $left);
    }

    /**
     * Full ship days before a given date whose cutoff has not passed, as slots. Empty unless the shop shows full days.
     *
     * @return array<int,array{cutoff:DateTimeImmutable,ship:DateTimeImmutable,delivery:?DateTimeImmutable}>
     */
    public function full_slots(string $before, ?DateTimeImmutable $now = null): array
    {
        if (empty($this->options['checkout_show_full']) || $this->max_orders() <= 0) {
            return [];
        }

        $now   = $now ? $now->setTimezone($this->tz) : $this->now();
        $today = $now->setTime(0, 0);
        $slots = [];

        for ($i = 0, $day = $today; $i <= self::MAX_SEARCH_DAYS && $day->format('Y-m-d') < $before; $day = $today->modify('+' . (++$i) . ' days')) {
            if (!$this->is_shipping_day($day)) {
                continue;
            }
            $cutoff = $this->cutoff_for($day);
            if ($cutoff > $now && $this->is_full($day->format('Y-m-d'))) {
                $slots[] = ['cutoff' => $cutoff, 'ship' => $day, 'delivery' => $this->delivery_for($day)];
            }
        }

        return $slots;
    }

    /**
     * Order statuses (without the "wc-" prefix) that do not take a place in the day's limit.
     */
    public static function uncounted_statuses(): array
    {
        // The filter may return slugs with the prefix; the status change hooks and the count query compare one form.
        return array_map([self::class, 'status_slug'], (array) apply_filters('stdd_uncounted_order_statuses', ['cancelled', 'refunded', 'failed', 'checkout-draft']));
    }

    /** Order status without the "wc-" prefix. */
    public static function status_slug($status): string
    {
        return (string) preg_replace('/^wc-/', '', (string) $status);
    }

    /**
     * Orders with a ship date. One grouped query per request covers every day from the first one asked for.
     */
    public static function order_count(string $ymd): int
    {
        if (null === self::$order_counts || $ymd < self::$order_counts['from']) {
            self::$order_counts = ['from' => $ymd, 'counts' => self::load_order_counts($ymd)];
        }

        return self::$order_counts['counts'][$ymd] ?? 0;
    }

    /** After an order was saved or changed status in this request. */
    public static function reset_order_counts(): void
    {
        self::$order_counts = null;
    }

    /**
     * Leaves one order out of the counts, so a customer paying again for an unpaid order does not block their own date.
     */
    public static function ignore_order(int $order_id): void
    {
        if ($order_id !== self::$ignored_order) {
            self::$ignored_order = $order_id;
            self::$order_counts  = null;
        }
    }

    private static function load_order_counts(string $from): array
    {
        global $wpdb;

        $skip = ['trash', 'auto-draft'];
        foreach (self::uncounted_statuses() as $status) {
            $skip[] = 'wc-' . $status;
        }
        $in   = implode(',', array_fill(0, count($skip), '%s'));
        $hpos = class_exists('\Automattic\WooCommerce\Utilities\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- one grouped count for many days (CRUD would be a query per day), $in holds only %s placeholders, kept for the request.
        if ($hpos) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT m.meta_value AS ship, COUNT(DISTINCT o.id) AS orders FROM %i o INNER JOIN %i m ON m.order_id = o.id
                WHERE o.type = 'shop_order' AND m.meta_key = %s AND m.meta_value >= %s AND o.id <> %d AND o.status NOT IN ($in) GROUP BY m.meta_value",
                array_merge([$wpdb->prefix . 'wc_orders', $wpdb->prefix . 'wc_orders_meta', STDD_Checkout::META_SHIP, $from, self::$ignored_order], $skip)
            ));
        } else {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT m.meta_value AS ship, COUNT(DISTINCT p.ID) AS orders FROM %i p INNER JOIN %i m ON m.post_id = p.ID
                WHERE p.post_type = 'shop_order' AND m.meta_key = %s AND m.meta_value >= %s AND p.ID <> %d AND p.post_status NOT IN ($in) GROUP BY m.meta_value",
                array_merge([$wpdb->posts, $wpdb->postmeta, STDD_Checkout::META_SHIP, $from, self::$ignored_order], $skip)
            ));
        }
        // phpcs:enable

        $counts = [];
        foreach ((array) $rows as $row) {
            $counts[(string) $row->ship] = (int) $row->orders;
        }

        return $counts;
    }

    /* ---------------------------------------------------------
     * Holidays and excluded dates
     * --------------------------------------------------------- */

    public function is_holiday(string $ymd): bool
    {
        $this->load_holidays();

        return isset($this->holidays[$ymd]);
    }

    public function holiday_name(string $ymd): string
    {
        $this->load_holidays();

        return $this->holidays[$ymd] ?? '';
    }

    public function is_excluded_date(string $ymd): bool
    {
        if (null === $this->excluded) {
            $this->excluded = self::parse_excluded_dates((string) ($this->options['excluded_dates'] ?? ''));
        }

        return isset($this->excluded[$ymd]) || $this->is_closed_today($ymd);
    }

    /** In the "Excluded dates" setting, not only closed with the button. */
    public function is_listed_excluded_date(string $ymd): bool
    {
        return $this->is_excluded_date($ymd) && isset($this->excluded[$ymd]);
    }

    /** The "No more shipping today" button. The stored date counts only while it is today. */
    public function is_closed_today(string $ymd): bool
    {
        return $ymd === ($this->options['closed_date'] ?? '') && $ymd === $this->now()->format('Y-m-d');
    }

    public function is_extra_date(string $ymd): bool
    {
        if (null === $this->extra) {
            $this->extra = self::parse_extra_dates((string) ($this->options['extra_ship_dates'] ?? ''));
        }

        return isset($this->extra[$ymd]);
    }

    /**
     * "dd-mm-yyyy" or a range "dd-mm-yyyy - dd-mm-yyyy" (hyphen, en or em dash or two dots, both ends included,
     * any order), one per line or comma-separated. An entry with a date that does not exist is skipped as a whole.
     *
     * @param string[] $skipped Receives the skipped entries.
     * @return array<string,bool> Keys are Y-m-d.
     */
    public static function parse_excluded_dates(string $raw, array &$skipped = []): array
    {
        // UTC: only calendar days are counted, a DST change must not shorten a range.
        $utc   = new DateTimeZone('UTC');
        $dates = [];

        foreach (self::split_list($raw) as $item) {
            $ends  = preg_match('/^(\d{1,2}-\d{1,2}-\d{4})\s*(?:-|–|—|\.\.)\s*(\d{1,2}-\d{1,2}-\d{4})$/u', $item, $m) ? [$m[1], $m[2]] : [$item, $item];
            $first = self::parse_day($ends[0]);
            $last  = self::parse_day($ends[1]);

            if (null === $first || null === $last) {
                $skipped[] = $item;
                continue;
            }
            $from = new DateTime($first, $utc);
            $to   = new DateTime($last, $utc);
            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }
            if ($from->diff($to)->days >= self::MAX_RANGE_DAYS) {
                $skipped[] = $item;
                continue;
            }
            for (; $from <= $to; $from->modify('+1 day')) {
                $dates[$from->format('Y-m-d')] = true;
            }
        }

        return $dates;
    }

    /**
     * "dd-mm-yyyy HH:MM", one per line or comma-separated; without a time the cutoff is EXTRA_DEFAULT_TIME.
     * Invalid entries are skipped.
     *
     * @param string[] $skipped Receives the skipped entries.
     * @return array<string,string> Y-m-d => cutoff H:i.
     */
    public static function parse_extra_dates(string $raw, array &$skipped = []): array
    {
        $dates = [];

        foreach (self::split_list($raw) as $item) {
            $ymd  = preg_match('/^(\S+)(?:\s+(\d{1,2}):(\d{2}))?$/', $item, $m) ? self::parse_day($m[1]) : null;
            $time = self::EXTRA_DEFAULT_TIME;

            if (null !== $ymd && isset($m[2])) {
                $time = sprintf('%02d:%02d', $m[2], $m[3]);
                if ((int) $m[2] > 23 || (int) $m[3] > 59) {
                    $ymd = null;
                }
            }
            if (null === $ymd) {
                $skipped[] = $item;
                continue;
            }
            $dates[$ymd] = $time;
        }

        return $dates;
    }

    /** "dd-mm-yyyy" to Y-m-d, null for anything else, also a date that does not exist. */
    private static function parse_day(string $day): ?string
    {
        if (!preg_match('/^(\d{1,2})-(\d{1,2})-(\d{4})$/', $day, $m) || !checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    }

    /** @return string[] Trimmed entries of a textarea list. */
    private static function split_list(string $raw): array
    {
        return array_filter(array_map('trim', (array) preg_split('/[\r\n,]+/', $raw)));
    }

    private function load_holidays(): void
    {
        if (null !== $this->holidays) {
            return;
        }

        global $wpdb;

        $this->holidays = [];
        $table          = $wpdb->prefix . STDD_Plugin::TABLE_NAME;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own holiday table, no WP API, kept in $this->holidays for the request.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT holiday_date, holiday_name FROM %i WHERE country_code = %s', $table, $this->options['country_code'] ?? 'PL'));

        foreach ((array) $rows as $row) {
            $this->holidays[$row->holiday_date] = (string) $row->holiday_name;
        }
    }
}
