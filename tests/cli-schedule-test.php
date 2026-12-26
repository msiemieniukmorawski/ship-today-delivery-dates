<?php
/**
 * Case table for the slot engine.
 *
 * Run: wp eval-file wp-content/plugins/ship-today-delivery-dates/tests/cli-schedule-test.php
 * Needs PL holidays for 2026-2027 and the pl_PL locale: templates and expected texts are Polish because they check the pl_PL translation.
 * Does not change saved settings, configurations go straight to STDD_Schedule. The order limit cases create a few orders and delete them.
 */

if (!defined('ABSPATH')) {
    exit;
}

$tz = new DateTimeZone('Europe/Warsaw');

// Ship Mon and Wed, orders until 20:00 the day before, delivery on the next delivery day.
$two_days = [
    'delivery_days'    => [1, 3],
    'cutoff_times'     => [1 => '20:00', 3 => '20:00'],
    'cutoff_offsets'   => [1 => 1, 3 => 1],
    'delivery_offset'  => 1,
    'no_delivery_days' => [7],
    'country_code'     => 'PL',
];

// Single cutoff: Mon-Fri until 14:00 the same day, no delivery date.
$legacy = [
    'delivery_days'  => [1, 2, 3, 4, 5],
    'cutoff_times'   => [1 => '14:00', 2 => '14:00', 3 => '14:00', 4 => '14:00', 5 => '14:00'],
    'cutoff_offsets' => [],
    'country_code'   => 'PL',
];

// [label, config, now, expected: cutoff, ship, delivery]
$cases = [
    ['Sunday before 20:00 (DST change day)', $two_days, '2026-10-25 19:59', '2026-10-25 20:00', '2026-10-26', '2026-10-27'],
    ['Sunday exactly 20:00', $two_days, '2026-10-25 20:00', '2026-10-27 20:00', '2026-10-28', '2026-10-29'],
    ['Tuesday after 20:00, Nov 1 is a Sunday', $two_days, '2026-10-27 20:01', '2026-11-01 20:00', '2026-11-02', '2026-11-03'],
    ['Wednesday Nov 11 is a holiday', $two_days, '2026-11-08 21:00', '2026-11-15 20:00', '2026-11-16', '2026-11-17'],
    ['ship Dec 23, delivery after Christmas', $two_days, '2026-12-22 19:00', '2026-12-22 20:00', '2026-12-23', '2026-12-28'],
    ['turn of the year', $two_days, '2026-12-29 21:00', '2027-01-03 20:00', '2027-01-04', '2027-01-05'],
    ['Jan 6 2027 is a holiday', $two_days, '2027-01-04 10:00', '2027-01-10 20:00', '2027-01-11', '2027-01-12'],
    ['excluded date Oct 28', $two_days + ['excluded_dates' => '28-10-2026'], '2026-10-25 20:00', '2026-11-01 20:00', '2026-11-02', '2026-11-03'],
    ['ignored holiday Nov 11', $two_days + ['excluded_holiday_dates' => ['2026-11-11']], '2026-11-08 21:00', '2026-11-10 20:00', '2026-11-11', '2026-11-12'],
    ['Single cutoff: Friday before 14:00', $legacy, '2026-10-16 13:00', '2026-10-16 14:00', '2026-10-16', ''],
    ['Single cutoff: Friday at 14:00', $legacy, '2026-10-16 14:00', '2026-10-19 14:00', '2026-10-19', ''],
    ['Single cutoff: Saturday', $legacy, '2026-10-17 10:00', '2026-10-19 14:00', '2026-10-19', ''],
    ['Single cutoff: Nov 11 is a holiday', $legacy, '2026-11-10 15:00', '2026-11-12 14:00', '2026-11-12', ''],
];

// [label, now, text, expected] on the $two_days config
$texts = [
    ['today', '2026-10-25 15:00', 'Zamów {cutoff_when}, dostarczymy {delivery_when}.', 'Zamów dziś do 20:00, dostarczymy we wtorek.'],
    ['tomorrow', '2026-10-24 12:00', 'Zamów {cutoff_when}, dostarczymy {delivery_when}.', 'Zamów jutro do 20:00, dostarczymy we wtorek.'],
    ['weekday', '2026-10-21 21:00', 'Zamów {cutoff_when}, dostarczymy {delivery_when}.', 'Zamów do niedzieli 20:00, dostarczymy we wtorek.'],
    ['popup', '2026-10-21 21:00', 'Zamów do {cutoff_day} {cutoff_time}, a dostaniesz ją {delivery_day}.', 'Zamów do niedzieli 20:00, a dostaniesz ją we wtorek.'],
    ['ship tomorrow', '2026-10-27 10:00', 'Wyślemy {ship_when} ({ship_date}), dostawa {delivery_day} {delivery_date}.', 'Wyślemy jutro (28.10), dostawa w czwartek 29.10.'],
];

$fail = 0;

foreach ($cases as [$label, $options, $now, $cutoff, $ship, $delivery]) {
    $schedule = new STDD_Schedule($options, $tz);
    $slot     = $schedule->slots(1, new DateTimeImmutable($now, $tz))[0] ?? null;
    $got      = $slot ? [$slot['cutoff']->format('Y-m-d H:i'), $slot['ship']->format('Y-m-d'), $slot['delivery'] ? $slot['delivery']->format('Y-m-d') : ''] : ['-', '-', '-'];
    $ok       = $got === [$cutoff, $ship, $delivery];
    $fail    += $ok ? 0 : 1;

    printf("%s  %-42s now %s, cutoff %s, ship %s, delivery %s%s\n", $ok ? 'OK  ' : 'FAIL', $label, $now, $got[0], $got[1], $got[2] ?: '-', $ok ? '' : "  (expected: {$cutoff}, {$ship}, {$delivery})");
}

// Tile tokens: {ship_short} and {delivery_short} only when passed in the labels (unchanged in the widget)
$texts[] = ['tile: short forms', '2026-10-25 15:00', '{delivery_short} | wysyłka {ship_short} | {ship_when}', 'wt 27.10 | wysyłka pn 26.10 | jutro', ['ship_short' => 'pn 26.10', 'delivery_short' => 'wt 27.10']];
$texts[] = ['widget: no short forms', '2026-10-25 15:00', 'Wyślemy {ship_when} {ship_short}', 'Wyślemy jutro {ship_short}', []];

foreach ($texts as $row) {
    [$label, $now, $text, $expected] = $row;
    $extra = $row[4] ?? [];
    $schedule = new STDD_Schedule($two_days, $tz);
    $now      = new DateTimeImmutable($now, $tz);
    $slot     = $schedule->slots(1, $now)[0];
    $got      = $schedule->render_text($text, $extra + $schedule->slot_labels($slot), $now);
    $ok       = $got === $expected;
    $fail    += $ok ? 0 : 1;

    printf("%s  text: %-14s %s%s\n", $ok ? 'OK  ' : 'FAIL', $label, $got, $ok ? '' : "  (expected: {$expected})");
}

// Method schedules. Engine: the same options with overridden days and hours (see STDD_Plugin::method_overrides).
// [label, options, now, expected: cutoff, ship, delivery]
$method_cases = [
    ['method: until 15:00 instead of 14:00', array_merge($legacy, ['cutoff_times' => array_fill(1, 5, '15:00')]), '2026-10-16 14:30', '2026-10-16 15:00', '2026-10-16', ''],
    ['method: no shipping on Friday', array_merge($legacy, ['delivery_days' => [1, 2, 3, 4]]), '2026-10-16 10:00', '2026-10-19 14:00', '2026-10-19', ''],
    ['method: 2 delivery days', array_merge($two_days, ['delivery_offset' => 2]), '2026-10-25 19:59', '2026-10-25 20:00', '2026-10-26', '2026-10-28'],
];
foreach ($method_cases as [$label, $options, $now, $cutoff, $ship, $delivery]) {
    $schedule = new STDD_Schedule($options, $tz, 'flat_rate:901');
    $slot     = $schedule->slots(1, new DateTimeImmutable($now, $tz))[0] ?? null;
    $got      = $slot ? [$slot['cutoff']->format('Y-m-d H:i'), $slot['ship']->format('Y-m-d'), $slot['delivery'] ? $slot['delivery']->format('Y-m-d') : ''] : ['-', '-', '-'];
    $ok       = $got === [$cutoff, $ship, $delivery];
    $fail    += $ok ? 0 : 1;
    printf("%s  %-42s now %s, cutoff %s, ship %s, delivery %s%s\n", $ok ? 'OK  ' : 'FAIL', $label, $now, $got[0], $got[1], $got[2] ?: '-', $ok ? '' : "  (expected: {$cutoff}, {$ship}, {$delivery})");
}

// Excluded ranges and extra shipping dates. $legacy ships Mon-Fri until 14:00, holidays from the table.
// [label, options, now, expected: cutoff, ship]
$range = function ($raw) use ($legacy) {
    return $legacy + ['excluded_dates' => $raw];
};
$extra = function ($raw, $excluded = '') use ($legacy) {
    return $legacy + ['extra_ship_dates' => $raw, 'excluded_dates' => $excluded];
};
$date_cases = [
    ['range: both ends excluded', $range('19-10-2026 - 21-10-2026'), '2026-10-19 09:00', '2026-10-22 14:00', '2026-10-22'],
    ['range: reversed order', $range('21-10-2026 - 19-10-2026'), '2026-10-19 09:00', '2026-10-22 14:00', '2026-10-22'],
    ['range: en dash', $range("19-10-2026 – 21-10-2026"), '2026-10-19 09:00', '2026-10-22 14:00', '2026-10-22'],
    ['range: two dots, then a single date', $range('19-10-2026..21-10-2026, 22-10-2026'), '2026-10-19 09:00', '2026-10-23 14:00', '2026-10-23'],
    ['range: across the new year', $range('24-12-2026 - 05-01-2027'), '2026-12-23 15:00', '2027-01-07 14:00', '2027-01-07'],
    ['range: over 366 days is ignored', $range('19-10-2026 - 21-10-2027'), '2026-10-19 09:00', '2026-10-19 14:00', '2026-10-19'],
    ['extra: Saturday', $extra('17-10-2026 11:00'), '2026-10-16 15:00', '2026-10-17 11:00', '2026-10-17'],
    ['extra: its cutoff passed', $extra('17-10-2026 11:00'), '2026-10-17 11:00', '2026-10-19 14:00', '2026-10-19'],
    ['extra: holiday Nov 11', $extra('11-11-2026 09:30'), '2026-11-10 15:00', '2026-11-11 09:30', '2026-11-11'],
    ['extra: also excluded', $extra('17-10-2026 11:00', '17-10-2026'), '2026-10-16 15:00', '2026-10-19 14:00', '2026-10-19'],
    ['extra: inside an excluded range', $extra('17-10-2026 11:00', '16-10-2026 - 18-10-2026'), '2026-10-16 09:00', '2026-10-19 14:00', '2026-10-19'],
    ['extra: no time = 12:00', $extra('17-10-2026'), '2026-10-16 15:00', '2026-10-17 12:00', '2026-10-17'],
    ['extra: invalid entries skipped', $extra("31-02-2027 10:00\n17-10-2026 25:00, soon\n18-10-2026 10:00"), '2026-10-16 15:00', '2026-10-18 10:00', '2026-10-18'],
];
$date_cases[] = ['range: em dash', $range("19-10-2026 \u{2014} 21-10-2026"), '2026-10-19 09:00', '2026-10-22 14:00', '2026-10-22'];
$date_cases[] = ['missing date: single is skipped', $range('31-09-2026'), '2026-10-01 09:00', '2026-10-01 14:00', '2026-10-01'];
$date_cases[] = ['missing date: 31-02 does not move', $range('31-02-2027, 99-99-2027'), '2027-03-03 09:00', '2027-03-03 14:00', '2027-03-03'];
$date_cases[] = ['missing date: whole range skipped', $range('19-10-2026 - 31-11-2026'), '2026-10-19 09:00', '2026-10-19 14:00', '2026-10-19'];
$date_cases[] = ['break: first slot after 77 days', $range('19-10-2026 - 31-12-2026'), '2026-10-19 09:00', '2027-01-04 14:00', '2027-01-04'];
$date_cases[] = ['break: day 366 is still found', $range('19-10-2026 - 18-10-2027, 19-10-2027'), '2026-10-19 09:00', '2027-10-20 14:00', '2027-10-20'];
$date_cases[] = ['break: day 367 is too far', $range('19-10-2026 - 18-10-2027, 19-10-2027 - 20-10-2027'), '2026-10-19 09:00', '-', '-'];
$date_cases[] = ['break: extra day beyond the window', ['delivery_days' => [], 'extra_ship_dates' => '05-04-2027', 'country_code' => 'PL'], '2026-10-19 09:00', '2027-04-05 12:00', '2027-04-05'];
$date_cases[] = ['no ship weekday at all', ['delivery_days' => [], 'country_code' => 'PL'], '2026-10-19 09:00', '-', '-'];
foreach ($date_cases as [$label, $options, $now, $cutoff, $ship]) {
    $slot  = (new STDD_Schedule($options, $tz))->slots(1, new DateTimeImmutable($now, $tz))[0] ?? null;
    $got   = $slot ? [$slot['cutoff']->format('Y-m-d H:i'), $slot['ship']->format('Y-m-d')] : ['-', '-'];
    $ok    = $got === [$cutoff, $ship];
    $fail += $ok ? 0 : 1;
    printf("%s  %-42s now %s, cutoff %s, ship %s%s\n", $ok ? 'OK  ' : 'FAIL', $label, $now, $got[0], $got[1], $ok ? '' : "  (expected: {$cutoff}, {$ship})");
}
// After a long break: the page data (42 days) and the validation (60 days) offer the same dates.
foreach (['first slot on day 45' => '19-10-2026 - 02-12-2026', 'first slot on day 77' => '19-10-2026 - 31-12-2026'] as $label => $break) {
    $at    = new DateTimeImmutable('2026-10-19 09:00', $tz);
    $ships = function ($horizon) use ($range, $break, $tz, $at) {
        return array_map(function ($slot) {
            return $slot['ship']->format('Y-m-d');
        }, (new STDD_Schedule($range($break), $tz))->slots(40, $at, $horizon));
    };
    $page = $ships(STDD_Plugin::FRONTEND_DAYS);
    $ok   = $page && $page === $ships(STDD_Schedule::HORIZON_DAYS) && (new DateTimeImmutable(end($page), $tz))->diff(new DateTimeImmutable($page[0], $tz))->days <= STDD_Plugin::FRONTEND_DAYS;
    $fail += $ok ? 0 : 1;
    printf("%s  break: %-34s %d dates, %s to %s\n", $ok ? 'OK  ' : 'FAIL', $label, count($page), $page[0] ?? '-', $page ? end($page) : '-');
}
$skipped = [];
STDD_Schedule::parse_excluded_dates('31-04-2027, 01-05-2027, 01-05-27', $skipped);
STDD_Schedule::parse_extra_dates("27-12-2026, 10:00\n9-1-2027 9:5", $skipped);
$ok    = $skipped === ['31-04-2027', '01-05-27', '10:00', '9-1-2027 9:5'];
$fail += $ok ? 0 : 1;
printf("%s  skipped entries: %s\n", $ok ? 'OK  ' : 'FAIL', implode(' | ', $skipped));

// A weekday a week or more ahead gets its date. $legacy ships Mon-Fri until 14:00; delivery the next day.
$dated = $legacy + ['delivery_offset' => 1];
// [label, excluded dates, now, text, expected]
$dated_cases = [
    ['6 days ahead: weekday only', '20-10-2026 - 23-10-2026', '2026-10-20 09:00', 'Wyślemy {ship_when}.', 'Wyślemy w poniedziałek.'],
    ['7 days ahead: with date', '19-10-2026 - 23-10-2026', '2026-10-19 09:00', 'Wyślemy {ship_when}.', 'Wyślemy w poniedziałek, 26.10.'],
    ['7 days ahead: cutoff too', '19-10-2026 - 23-10-2026', '2026-10-19 09:00', 'Zamów {cutoff_when}.', 'Zamów do poniedziałku, 26.10 14:00.'],
    ['delivery 7, ship 6 days ahead', '20-10-2026 - 23-10-2026', '2026-10-20 09:00', '{ship_day} / {delivery_when}', 'w poniedziałek / we wtorek, 27.10'],
    ['after a long break', '19-10-2026 - 31-12-2026', '2026-10-19 09:00', '{ship_when} / {cutoff_day}', 'w poniedziałek, 04.01 / poniedziałku, 04.01'],
    ['date token there: not twice', '19-10-2026 - 31-12-2026', '2026-10-19 09:00', '{ship_when} ({ship_date}), {delivery_day}', 'w poniedziałek (04.01), we wtorek, 05.01'],
    ['short token counts as a date', '19-10-2026 - 31-12-2026', '2026-10-19 09:00', '{delivery_day} {delivery_short}', 'we wtorek {delivery_short}'],
];
foreach ($dated_cases as [$label, $excluded, $now, $text, $expected]) {
    $schedule = new STDD_Schedule($dated + ['excluded_dates' => $excluded], $tz);
    $at       = new DateTimeImmutable($now, $tz);
    $got      = $schedule->render_text($text, $schedule->slot_labels($schedule->slots(1, $at)[0]), $at);
    $ok       = $got === $expected;
    $fail    += $ok ? 0 : 1;
    printf("%s  dated: %-32s %s%s\n", $ok ? 'OK  ' : 'FAIL', $label, $got, $ok ? '' : "  (expected: {$expected})");
}

$schedule = new STDD_Schedule($dated + ['excluded_dates' => '19-10-2026 - 31-12-2026'], $tz);
$at       = new DateTimeImmutable('2026-10-19 09:00', $tz);
$got      = $schedule->render_text('{ship_when}', $schedule->slot_labels($schedule->slots(1, $at)[0]), $at, '{ship_short}');
$ok       = 'w poniedziałek' === $got;
$fail    += $ok ? 0 : 1;
printf("%s  dated: %-32s %s\n", $ok ? 'OK  ' : 'FAIL', 'date on the other tile line', $got);

$holiday_extra = new STDD_Schedule($extra('11-11-2026'), $tz);
$nov11         = $holiday_extra->date('2026-11-11');
$flags         = [$holiday_extra->is_blocked('2026-11-11'), $holiday_extra->could_ship($nov11), $holiday_extra->is_delivery_day($nov11)];
$ok            = $flags === [false, true, false];
$fail         += $ok ? 0 : 1;
printf("%s  extra: holiday not blocked, still no delivery\n", $ok ? 'OK  ' : 'FAIL');

// Plugin: schedule($method) picks the method schedule only for an enabled entry of an existing method (no settings saved:
// the option comes through pre_option, the method list through reflection). Filters get the method ID as the last argument.
$plugin  = STDD_Plugin::instance();
$methods = new ReflectionProperty($plugin, 'shipping_methods');
$cache   = new ReflectionProperty($plugin, 'schedule');
$methods->setAccessible(true);
$cache->setAccessible(true);
$methods_before = $methods->getValue($plugin);
$methods->setValue($plugin, ['flat_rate:901' => 'Test - courier', 'flat_rate:902' => 'Test - locker']);
$cache->setValue($plugin, null);
$fixture = function () {
    return [
        'flat_rate:901' => ['enabled' => true, 'delivery_days' => [1, 2, 3, 4], 'cutoff_times' => array_fill(1, 7, '13:00'), 'cutoff_offsets' => [], 'delivery_offset' => ''],
        'flat_rate:902' => ['enabled' => false, 'delivery_days' => [1], 'cutoff_times' => array_fill(1, 7, '09:00'), 'cutoff_offsets' => [], 'delivery_offset' => ''],
        'flat_rate:999' => ['enabled' => true, 'delivery_days' => [1], 'cutoff_times' => array_fill(1, 7, '09:00'), 'cutoff_offsets' => [], 'delivery_offset' => ''],
    ];
};
add_filter('pre_option_' . STDD_Plugin::METHOD_KEY, $fixture);
$seen = [];
$spy  = function ($slots, $count, $now, $method = 'no argument') use (&$seen) {
    $seen[] = $method;
    return $slots;
};
add_filter('stdd_slots', $spy, 10, 4);

$at     = new DateTimeImmutable('2026-10-15 10:00', $tz); // Thursday
$global = $plugin->schedule()->slots(1, $at)[0]['cutoff']->format('Y-m-d H:i');
// [label, method, expected cutoff (null = like global)]
$plugin_cases = [
    ['no method = global', null, null],
    ['entry on: until 13:00', 'flat_rate:901', '2026-10-15 13:00'],
    ['entry off = global', 'flat_rate:902', null],
    ['method removed in WC = global', 'flat_rate:999', null],
    ['no entry = global', 'free_shipping:77', null],
    ['bad key = global', 'garbage', null],
];
foreach ($plugin_cases as [$label, $method, $expected]) {
    $got  = $plugin->schedule($method)->slots(1, $at)[0]['cutoff']->format('Y-m-d H:i');
    $ok   = $got === ($expected ?? $global);
    $fail += $ok ? 0 : 1;
    printf("%s  method: %-34s %s%s\n", $ok ? 'OK  ' : 'FAIL', $label, $got, $ok ? '' : '  (expected: ' . ($expected ?? $global) . ')');
}
$ok    = in_array('flat_rate:901', $seen, true) && in_array(null, $seen, true) && in_array('free_shipping:77', $seen, true);
$fail += $ok ? 0 : 1;
printf("%s  method: slots filter gets the method ID  %s\n", $ok ? 'OK  ' : 'FAIL', implode(', ', array_map('var_export', array_unique($seen, SORT_REGULAR), array_fill(0, count(array_unique($seen, SORT_REGULAR)), true))));

remove_filter('stdd_slots', $spy, 10);
remove_filter('pre_option_' . STDD_Plugin::METHOD_KEY, $fixture);
$methods->setValue($plugin, $methods_before);
$cache->setValue($plugin, null);

// API with a bad date: false/null instead of an exception. [label, call, expected]
$api = [
    ['is_shipping_day("garbage")', function () { return stdd_is_shipping_day('garbage'); }, false],
    ['is_shipping_day("2026-02-31")', function () { return stdd_is_shipping_day('2026-02-31'); }, false],
    ['is_blocked_date("garbage")', function () { return stdd_is_blocked_date('garbage'); }, false],
    ['is_blocked_date(null)', function () { return stdd_is_blocked_date(null); }, false],
    ['delivery_for_ship_date("2026-1015")', function () { return stdd_delivery_for_ship_date('2026-1015'); }, null],
    ['normalize_ymd("20261015")', function () { return stdd_normalize_ymd('20261015'); }, '2026-10-15'],
    ['normalize_ymd("2026-10-15")', function () { return stdd_normalize_ymd('2026-10-15'); }, '2026-10-15'],
];

foreach ($api as [$label, $call, $expected]) {
    try {
        $got = $call();
        $ok  = $got === $expected;
    } catch (Throwable $e) {
        $got = get_class($e) . ': ' . $e->getMessage();
        $ok  = false;
    }
    $fail += $ok ? 0 : 1;

    printf("%s  api: %-36s %s\n", $ok ? 'OK  ' : 'FAIL', $label, var_export($got, true));
}

// OpenHolidays response to holidays (same shape as the real API: DE 2026, RS 2026)
$api_rows = [
    ['startDate' => '2026-01-01', 'endDate' => '2026-01-01', 'nationwide' => true, 'name' => [['language' => 'DE', 'text' => 'Neujahr']]],
    ['startDate' => '2026-08-15', 'endDate' => '2026-08-15', 'nationwide' => false, 'subdivisions' => [['code' => 'DE-SL'], ['code' => 'DE-BY']], 'name' => [['language' => 'DE', 'text' => 'Mariä Himmelfahrt']]],
    ['startDate' => '2026-08-08', 'endDate' => '2026-08-08', 'nationwide' => false, 'subdivisions' => [['code' => 'DE-BY-AU']], 'name' => [['language' => 'DE', 'text' => 'Friedensfest']]],
    ['startDate' => '2026-12-31', 'endDate' => '2027-01-02', 'nationwide' => true, 'name' => [['language' => 'DE', 'text' => 'Multi-day']]],
    ['startDate' => 'garbage', 'nationwide' => true],
];
// [label, region, expected dates]
$holiday_cases = [
    ['no region: nationwide only, multi-day clipped to the year', '', ['2026-01-01', '2026-12-31']],
    ['region DE-BY: plus DE-BY holiday', 'DE-BY', ['2026-01-01', '2026-08-15', '2026-12-31']],
    ['region DE-BY-AU: plus DE-BY (parent) and DE-BY-AU', 'DE-BY-AU', ['2026-01-01', '2026-08-08', '2026-08-15', '2026-12-31']],
    ['region DE-BE: no holidays of other states', 'DE-BE', ['2026-01-01', '2026-12-31']],
];
foreach ($holiday_cases as [$label, $sub, $expected]) {
    $got  = array_keys(STDD_Plugin::holidays_from_api($api_rows, 'DE', $sub, '2026-01-01', '2026-12-31'));
    $ok   = $got === $expected;
    $fail += $ok ? 0 : 1;
    printf("%s  holidays: %-58s %s%s\n", $ok ? 'OK  ' : 'FAIL', $label, implode(',', $got), $ok ? '' : '  (expected: ' . implode(',', $expected) . ')');
}
$got  = array_keys(STDD_Plugin::holidays_from_api($api_rows, 'DE', '', '2027-01-01', '2027-12-31'));
$ok   = $got === ['2027-01-01', '2027-01-02'];
$fail += $ok ? 0 : 1;
printf("%s  holidays: %-58s %s\n", $ok ? 'OK  ' : 'FAIL', 'multi-day into the next year', implode(',', $got));

// [code, country, expected]
foreach ([['DE-BY', 'DE', true], ['DE-BY-AU', 'DE', true], ['CH-AG-BA-BA', 'CH', true], ['PL-BY', 'DE', false], ['DE', 'DE', false], ['de-by', 'DE', false], ['DE-BY;x', 'DE', false]] as [$code, $country, $expected]) {
    $got  = STDD_Plugin::valid_subdivision($code, $country);
    $ok   = $got === $expected;
    $fail += $ok ? 0 : 1;
    printf("%s  region: %-14s (%s) %s\n", $ok ? 'OK  ' : 'FAIL', $code, $country, var_export($got, true));
}

// Order limit per ship day: real orders with a ship date, removed at the end. Monday 2027-03-01, limit 2.
$limit    = array_merge($legacy, ['checkout_enabled' => true, 'checkout_max_orders' => 2]);
$monday   = new DateTimeImmutable('2027-03-01 10:00', $tz);
$orders   = [];
$first    = function (array $options) use ($tz, $monday) {
    STDD_Schedule::reset_order_counts();
    $slot = (new STDD_Schedule($options, $tz))->slots(1, $monday)[0] ?? null;
    return $slot ? $slot['ship']->format('Y-m-d') : '-';
};
$place    = function ($status) use (&$orders) {
    $order = wc_create_order(['status' => $status]);
    $order->update_meta_data(STDD_Checkout::META_SHIP, '2027-03-01');
    $order->save();
    $orders[] = $order;
    return $order;
};
// [label, step, options, expected first ship date]
$limit_cases = [
    ['no orders', null, $limit, '2027-03-01'],
    ['1 of 2 orders', function () use ($place) { $place('processing'); }, $limit, '2027-03-01'],
    ['2 of 2 orders: day is full', function () use ($place) { $place('pending'); }, $limit, '2027-03-02'],
    ['limit 3', null, array_merge($limit, ['checkout_max_orders' => 3]), '2027-03-01'],
    ['limit 0 = none', null, array_merge($limit, ['checkout_max_orders' => 0]), '2027-03-01'],
    ['module off = no limit', null, array_merge($limit, ['checkout_enabled' => false]), '2027-03-01'],
    ['draft order not counted', function () use ($place) { $place('checkout-draft'); }, array_merge($limit, ['checkout_max_orders' => 3]), '2027-03-01'],
    ['customer paying again for own order', function () use (&$orders) { STDD_Schedule::ignore_order($orders[1]->get_id()); }, $limit, '2027-03-01'],
    ['other customer: still full', function () { STDD_Schedule::ignore_order(0); }, $limit, '2027-03-02'],
    ['cancelled order frees a place', function () use (&$orders) { $orders[0]->update_status('cancelled'); }, $limit, '2027-03-01'],
];
try {
    foreach ($limit_cases as [$label, $step, $options, $expected]) {
        if ($step) {
            $step();
        }
        $got   = $first($options);
        $ok    = $got === $expected;
        $fail += $ok ? 0 : 1;
        printf("%s  limit: %-38s ship %s%s\n", $ok ? 'OK  ' : 'FAIL', $label, $got, $ok ? '' : "  (expected: {$expected})");
    }
} finally {
    foreach ($orders as $order) {
        $order->delete(true);
    }
    STDD_Schedule::ignore_order(0);
    STDD_Schedule::reset_order_counts();
}

// Orders list filter: the nearest real ship date, 5 dates before it and 5 after it. An excluded date stays in and counts
// as one of them, a holiday does not. Tuesday 2026-10-27, ship Mon and Wed, Wed Oct 28 excluded, Wed Nov 11 is a holiday.
$excluded_dates  = '28-10-2026';
$options_fixture = function () use (&$excluded_dates) {
    return ['delivery_days' => [1, 3], 'excluded_dates' => $excluded_dates, 'country_code' => 'PL'];
};
$no_methods      = function () {
    return [];
};
$tuesday         = function () use ($tz) {
    return new DateTimeImmutable('2026-10-27 10:00', $tz);
};
add_filter('pre_option_' . STDD_Plugin::OPTION_KEY, $options_fixture);
add_filter('pre_option_' . STDD_Plugin::METHOD_KEY, $no_methods);
add_filter('stdd_now', $tuesday, 99);
$cache->setValue($plugin, null);

$checkout      = (new ReflectionClass('STDD_Checkout'))->newInstanceWithoutConstructor();
$checkout_prop = new ReflectionProperty($checkout, 'plugin');
$checkout_prop->setAccessible(true);
$checkout_prop->setValue($checkout, $plugin);

$list     = $checkout->filter_dates();
$expected = ['2026-10-14', '2026-10-19', '2026-10-21', '2026-10-26', '2026-10-28', '2026-11-02', '2026-11-04', '2026-11-09', '2026-11-16', '2026-11-18', '2026-11-23'];
$excluded = $plugin->schedule()->date('2026-10-28');
// [label, got, expected]
$filter_cases = [
    ['dates around the nearest Nov 2', implode(',', $list['dates']), implode(',', $expected)],
    ['nearest skips the excluded Oct 28', $list['nearest'], '2026-11-02'],
    ['excluded date is not a ship day', var_export($plugin->schedule()->is_shipping_day($excluded), true), 'false'],
    ['excluded date could ship', var_export($plugin->schedule()->could_ship($excluded), true), 'true'],
];

// The same Tuesday without an excluded date: Oct 28 is the nearest one.
$excluded_dates = '';
$cache->setValue($plugin, null);
$list           = $checkout->filter_dates();
$expected       = ['2026-10-12', '2026-10-14', '2026-10-19', '2026-10-21', '2026-10-26', '2026-10-28', '2026-11-02', '2026-11-04', '2026-11-09', '2026-11-16', '2026-11-18'];
$filter_cases[] = ['no excluded date: dates', implode(',', $list['dates']), implode(',', $expected)];
$filter_cases[] = ['no excluded date: nearest', $list['nearest'], '2026-10-28'];
// A break of 150 days: the first ship day after it is still the nearest one (Mon 2027-03-29 is Easter Monday).
$excluded_dates = '27-10-2026 - 25-03-2027';
$cache->setValue($plugin, null);
$list           = $checkout->filter_dates();
$filter_cases[] = ['150 day break: nearest', $list['nearest'], '2027-03-31'];
$filter_cases[] = ['150 day break: on the list', var_export(in_array('2027-04-07', $list['dates'], true), true), 'true'];
foreach ($filter_cases as [$label, $got, $want]) {
    $ok    = $got === $want;
    $fail += $ok ? 0 : 1;
    printf("%s  filter: %-32s %s%s\n", $ok ? 'OK  ' : 'FAIL', $label, $got, $ok ? '' : "  (expected: {$want})");
}

remove_filter('pre_option_' . STDD_Plugin::OPTION_KEY, $options_fixture);
remove_filter('pre_option_' . STDD_Plugin::METHOD_KEY, $no_methods);
remove_filter('stdd_now', $tuesday, 99);
$cache->setValue($plugin, null);

echo $fail ? "\n{$fail} failed\n" : "\nAll cases OK\n";

if ($fail && defined('WP_CLI') && WP_CLI) {
    WP_CLI::halt(1);
}
