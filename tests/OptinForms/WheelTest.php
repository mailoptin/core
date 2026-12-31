<?php

namespace MailOptin\Tests\Core\OptinForms;

use MailOptin\Core\Admin\Customizer\OptinForm\OptinFormFactory;
use MailOptin\Core\OptinForms\TwoStep;
use MailOptin\Core\OptinForms\Wheel\Spins;
use MailOptin\Core\OptinForms\Wheel\Wheel;
use MailOptin\Core\Repositories\OptinCampaignsRepository as Repository;
use MailOptin\Core\Repositories\OptinThemesRepository;
use WP_UnitTestCase;

/**
 * Spin to win: the slices as saved, the odds line, the draw, the spin and its record, one spin per address,
 * the prize email, and what reaches the page.
 */
class WheelTest extends WP_UnitTestCase
{
    protected $made = [];

    public function set_up()
    {
        parent::set_up();
        if ( ! defined('MAILOPTIN_VERSION_NUMBER')) define('MAILOPTIN_VERSION_NUMBER', 'tests');
        global $wpdb;
        $wpdb->optin_campaignmeta = $wpdb->prefix . \MailOptin\Core\Core::optin_campaign_meta_table_name;
        Spins::maybe_install();
        Repository::flush_saved_customizer_data_cache();
        reset_phpmailer_instance();
    }

    public function tear_down()
    {
        foreach ($this->made as $id) Repository::delete_optin_campaign($id);
        Repository::flush_saved_customizer_data_cache();
        parent::tear_down();
    }

    protected function campaign($settings = [], $class = 'WheelSplit', $type = 'lightbox')
    {
        $id           = Repository::add_optin_campaign('W' . wp_generate_password(9, false), 'Wheel ' . wp_generate_password(6, false), $class, $type);
        $this->made[] = $id;

        $all      = Repository::get_settings();
        $all[$id] = array_merge($all[$id] ?? [], ['activate_optin' => true], $settings);
        Repository::updateSettings($all);
        Repository::flush_saved_customizer_data_cache();

        return $id;
    }

    protected function slices($list)
    {
        $out = [];
        foreach ($list as $i => $s) $out[] = array_merge(['id' => 's' . ($i + 1), 'label' => 'Prize ' . ($i + 1), 'type' => 'code', 'code' => 'CODE' . ($i + 1), 'chance' => 0, 'color' => '#2f6b4f', 'ink' => '#ffffff'], $s);

        return wp_json_encode($out);
    }

    public function test_slices_are_cleaned_when_saved()
    {
        $clean = json_decode(Wheel::sanitize_slices(wp_json_encode([
            ['id' => 'a', 'label' => '<b>Ten</b> off', 'type' => 'code', 'code' => ' TEN<script> ', 'chance' => 140, 'color' => 'red', 'ink' => '#fff', 'evil' => 'x'],
            ['id' => 'a', 'label' => 'Guide', 'type' => 'link', 'url' => 'javascript:alert(1)', 'chance' => -5],
            ['label' => 'Odd', 'type' => 'jackpot', 'chance' => 10],
        ])), true);

        $this->assertCount(3, $clean);
        $this->assertSame('Ten off', $clean[0]['label'], 'Text only.');
        $this->assertSame('TEN', $clean[0]['code']);
        $this->assertSame(100, $clean[0]['chance'], 'Chances are 0 to 100.');
        $this->assertSame(0, $clean[1]['chance']);
        $this->assertSame('#2f6b4f', $clean[0]['color'], 'Only hex colours.');
        $this->assertArrayNotHasKey('evil', $clean[0]);
        $this->assertNotSame($clean[0]['id'], $clean[1]['id'], 'Slice ids stay unique.');
        $this->assertSame('', $clean[1]['url'], 'Only web addresses.');
        $this->assertSame('none', $clean[2]['type'], 'An unknown prize is no prize.');

        $this->assertCount(6, json_decode(Wheel::sanitize_slices('[{"label":"Only one"}]'), true), 'Fewer than two slices: the default wheel.');
        $this->assertCount(Wheel::MAX_SLICES, json_decode(Wheel::sanitize_slices(wp_json_encode(array_fill(0, 20, ['label' => 'x', 'type' => 'none']))), true));
    }

    public function test_the_odds_line_is_worked_out_from_the_chances()
    {
        $s = function ($win, $lose) { return [['type' => 'code', 'code' => 'TEN', 'chance' => $win], ['type' => 'none', 'chance' => $lose]]; };

        $this->assertSame('9 in 10 spins win a prize.', Wheel::odds_line($s(90, 10)));
        $this->assertSame('1 in 10 spins wins a prize.', Wheel::odds_line($s(10, 90)));
        $this->assertSame('Every spin wins a prize.', Wheel::odds_line($s(50, 0)));
        $this->assertSame('5% of spins win a prize.', Wheel::odds_line($s(5, 95)));
        $this->assertSame('', Wheel::odds_line($s(0, 100)), 'Nothing to win: no line.');
    }

    public function test_the_draw_follows_the_chances()
    {
        $slices = json_decode(Wheel::sanitize_slices($this->slices([['chance' => 25], ['chance' => 75], ['chance' => 0, 'type' => 'none'], ['type' => 'coupon', 'coupon' => 999999, 'chance' => 100]])), true);

        $counts = [0, 0, 0, 0];
        for ($i = 0; $i < 4000; $i++) $counts[Wheel::draw($slices)]++;

        $this->assertSame(0, $counts[2], 'A chance of 0 never comes up.');
        $this->assertSame(0, $counts[3], 'A prize the site can\'t give (no such coupon) never comes up.');
        $this->assertGreaterThan(850, $counts[0]);
        $this->assertLessThan(1150, $counts[0], 'About a quarter.');

        $this->assertNull(Wheel::draw(json_decode(Wheel::sanitize_slices($this->slices([['chance' => 0], ['chance' => 0]])), true)), 'Nothing can come up.');
    }

    public function test_a_spin_is_drawn_recorded_emailed_and_once_per_address()
    {
        $id = $this->campaign(['wheel_slices' => $this->slices([['label' => '10% off', 'code' => 'SPIN10', 'chance' => 100], ['type' => 'none', 'chance' => 0]])]);

        $first = Wheel::spin($id, 'Ann@Example.com');

        $this->assertFalse($first['already']);
        $this->assertSame(0, $first['slice']);
        $this->assertSame('SPIN10', $first['code']);
        $this->assertTrue($first['emailed']);

        $mail = tests_retrieve_phpmailer_instance()->get_sent();
        $this->assertSame('ann@example.com', strtolower($mail->to[0][0]));
        $this->assertStringContainsString('SPIN10', $mail->body);

        $spin = Spins::find($id, 'ann@example.com');
        $this->assertSame('s1', $spin->slice_id);
        $this->assertNotSame('ann@example.com', $spin->email_hash, 'Only a hash of the address is kept.');

        // The same address again: no second draw, and the prize isn't shown to whoever typed it.
        $again = Wheel::spin($id, 'ann@example.com');
        $this->assertTrue($again['already']);
        $this->assertArrayNotHasKey('code', $again);
        $this->assertSame(1, Spins::counts($id)['spins']);

        // One spin per address off: they can spin again.
        $all                         = Repository::get_settings();
        $all[$id]['wheel_once']      = false;
        Repository::updateSettings($all);
        Repository::flush_saved_customizer_data_cache();
        $this->assertFalse(Wheel::spin($id, 'ann@example.com')['already']);
        $this->assertSame(2, Spins::counts($id)['spins']);
    }

    public function test_only_the_browser_that_spun_can_fill_the_cart()
    {
        unset($_COOKIE[Wheel::CART_COOKIE]);
        $token = bin2hex(random_bytes(16));

        $this->assertFalse(Wheel::from_spinner($token), 'A browser that never spun.');

        Wheel::remember_spinner($token);
        $this->assertTrue(Wheel::from_spinner($token));
        $this->assertFalse(Wheel::from_spinner(bin2hex(random_bytes(16))), 'Someone else\'s win.');
        $this->assertFalse(Wheel::from_spinner(''));

        $_COOKIE[Wheel::CART_COOKIE] = $token;
        $this->assertFalse(Wheel::from_spinner($token), 'The token itself is not the cookie.');

        unset($_COOKIE[Wheel::CART_COOKIE]);
    }

    public function test_over_https_the_cart_cookie_is_locked_to_this_host()
    {
        $_SERVER['HTTPS'] = 'on';
        $token            = bin2hex(random_bytes(16));

        try {
            $this->assertSame('__Host-mo_wheel_cart', Wheel::cart_cookie_name());

            Wheel::remember_spinner($token);
            $this->assertArrayHasKey('__Host-mo_wheel_cart', $_COOKIE);
            $this->assertTrue(Wheel::from_spinner($token));

            // The plain name, as a subdomain or a page on HTTP could set it, isn't accepted over HTTPS.
            unset($_COOKIE['__Host-mo_wheel_cart']);
            $_COOKIE[Wheel::CART_COOKIE] = hash_hmac('sha256', 'mo-wheel-cart|' . $token, wp_salt('nonce'));
            $this->assertFalse(Wheel::from_spinner($token));
        } finally {
            unset($_SERVER['HTTPS'], $_COOKIE['__Host-mo_wheel_cart'], $_COOKIE[Wheel::CART_COOKIE]);
        }

        $this->assertSame('mo_wheel_cart', Wheel::cart_cookie_name(), 'Plain HTTP keeps the plain name.');
    }

    public function test_no_prize_and_a_link_prize()
    {
        $lose = $this->campaign(['wheel_slices' => $this->slices([['type' => 'none', 'chance' => 100], ['chance' => 0]])]);
        $r    = Wheel::spin($lose, 'bo@example.com');
        $this->assertSame('none', $r['type']);
        $this->assertArrayNotHasKey('code', $r);
        $this->assertSame(0, Spins::counts($lose)['won']);
        $this->assertEmpty(tests_retrieve_phpmailer_instance()->get_sent(), 'No prize, no prize email.');

        $link = $this->campaign(['wheel_slices' => $this->slices([['type' => 'link', 'title' => 'The workbook', 'url' => 'https://example.org/book.pdf', 'button' => 'Download', 'chance' => 100], ['chance' => 0]])]);
        $r    = Wheel::spin($link, 'cy@example.com');
        $this->assertSame('link', $r['type']);
        $this->assertSame('https://example.org/book.pdf', $r['url']);
        $this->assertSame('The workbook', $r['title']);
    }

    public function test_the_prize_rides_on_a_successful_subscription_only()
    {
        $wheel = $this->campaign(['wheel_slices' => $this->slices([['chance' => 100], ['chance' => 0]])]);
        $plain = Repository::add_optin_campaign('W' . wp_generate_password(9, false), 'Plain', 'BareMetal', 'lightbox');
        $this->made[] = $plain;
        $w = Wheel::get_instance();

        $this->assertArrayHasKey('wheel', $w->respond(['success' => true], $wheel, ['email' => 'd@example.com']));
        $this->assertArrayNotHasKey('wheel', $w->respond(['success' => false, 'message' => 'x'], $wheel, ['email' => 'e@example.com']), 'No spin when the subscription failed.');
        $this->assertArrayNotHasKey('wheel', $w->respond(['success' => true], $plain, ['email' => 'f@example.com']), 'Only wheels.');
        $this->assertSame(1, Spins::counts($wheel)['spins']);
    }

    public function test_a_switched_off_or_draft_wheel_gives_no_prize()
    {
        $off   = $this->campaign(['wheel_slices' => $this->slices([['chance' => 100]]), 'activate_optin' => false]);
        $draft = $this->campaign(['wheel_slices' => $this->slices([['chance' => 100]])]);
        $all   = Repository::get_settings();
        unset($all[$draft]['activate_optin']);
        Repository::updateSettings($all);
        Repository::flush_saved_customizer_data_cache();
        $w = Wheel::get_instance();

        $this->assertArrayNotHasKey('wheel', $w->respond(['success' => true], $off, ['email' => 'g@example.com']));
        $this->assertArrayNotHasKey('wheel', $w->respond(['success' => true], $draft, ['email' => 'h@example.com']));
        $this->assertSame(0, Spins::counts($off)['spins']);
        $this->assertSame(0, Spins::counts($draft)['spins']);
    }

    /**
     * The cap is keyed on the connecting address: forwarding headers, which a visitor can set to anything,
     * never make a new visitor, whether or not the server gives a REMOTE_ADDR.
     */
    public function test_a_made_up_forwarding_header_does_not_reset_the_spin_cap()
    {
        $cap = function () { return 2; };
        add_filter('mailoptin_wheel_spins_per_ip_per_hour', $cap);

        foreach (['203.0.113.41', null] as $remote) {
            $id = $this->campaign(['wheel_slices' => $this->slices([['chance' => 100], ['chance' => 0]])]);
            if ($remote) $_SERVER['REMOTE_ADDR'] = $remote;
            else unset($_SERVER['REMOTE_ADDR']);

            $results = [];
            for ($i = 0; $i < 4; $i++) {
                $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.' . ($i + 1);
                $_SERVER['HTTP_CLIENT_IP']       = '192.0.2.' . ($i + 1);
                $results[]                       = Wheel::spin($id, "cap$i@example.com");
            }

            $this->assertFalse($results[1]['already']);
            $this->assertTrue($results[2]['already'], 'A new forwarded-for address is the same visitor.');
            $this->assertTrue($results[3]['already']);
            $this->assertSame(2, Spins::counts($id)['won'], 'Two prizes, not four.');
        }

        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CLIENT_IP'], $_SERVER['REMOTE_ADDR']);
        remove_filter('mailoptin_wheel_spins_per_ip_per_hour', $cap);
    }

    public function test_the_spin_cap_follows_the_rate_limit_address_filter()
    {
        $id   = $this->campaign(['wheel_slices' => $this->slices([['chance' => 100], ['chance' => 0]])]);
        $cap  = function () { return 1; };
        $real = function () { return '198.51.100.77'; };
        add_filter('mailoptin_wheel_spins_per_ip_per_hour', $cap);
        add_filter('mo_confirmation_rate_limit_ip', $real);

        // Behind a proxy that changes REMOTE_ADDR, the site's own filter says who the visitor is.
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
        $first                  = Wheel::spin($id, 'px1@example.com');
        $_SERVER['REMOTE_ADDR'] = '10.0.0.2';
        $second                 = Wheel::spin($id, 'px2@example.com');

        unset($_SERVER['REMOTE_ADDR']);
        remove_filter('mo_confirmation_rate_limit_ip', $real);
        remove_filter('mailoptin_wheel_spins_per_ip_per_hour', $cap);

        $this->assertFalse($first['already']);
        $this->assertTrue($second['already']);
    }

    /**
     * The [mo-optin-form] shortcode shows in-post and sidebar campaigns whether or not they are activated, so
     * an inline wheel embedded that way gives its prize; a pop-up wheel only shows, and gives one, when live.
     */
    public function test_an_inactive_inline_wheel_embedded_by_shortcode_gives_its_prize()
    {
        $slices = $this->slices([['code' => 'INLINE10', 'chance' => 100], ['chance' => 0]]);
        $popup  = $this->campaign(['wheel_slices' => $slices, 'activate_optin' => false], 'WheelSplit', 'lightbox');
        $inline = $this->campaign(['wheel_slices' => $slices, 'activate_optin' => false], 'WheelInline', 'inpost');
        $w      = Wheel::get_instance();

        $this->assertFalse(Repository::is_activated($inline));
        $this->assertStringContainsString('data-slices="2"', do_shortcode('[mo-optin-form id="' . $inline . '"]'), 'The shortcode shows it.');

        $this->assertArrayNotHasKey('wheel', $w->respond(['success' => true], $popup, ['email' => 'pop@example.com']));
        $this->assertSame(0, Spins::counts($popup)['spins']);

        $r = $w->respond(['success' => true], $inline, ['email' => 'inline@example.com']);
        $this->assertSame('INLINE10', $r['wheel']['code'] ?? null);
        $this->assertSame(1, Spins::counts($inline)['won']);

        $this->assertFalse(Repository::is_shown_to_visitors($popup));
        $this->assertTrue(Repository::is_shown_to_visitors($inline));
        foreach (['bar', 'slidein'] as $type) {
            $this->assertFalse(Repository::is_shown_to_visitors($this->campaign(['activate_optin' => false], 'WheelSplit', $type)), $type);
        }
        $this->assertTrue(Repository::is_shown_to_visitors($this->campaign(['activate_optin' => false], 'BareMetal', 'sidebar')));
        $this->assertFalse(Repository::is_shown_to_visitors(0), 'No campaign.');
    }

    public function test_what_reaches_the_page()
    {
        $id = $this->campaign(['wheel_slices' => $this->slices([['label' => '<script>x</script> [mo-optin-form id=1]', 'chance' => 50], ['type' => 'none', 'label' => 'No luck', 'chance' => 50]])]);

        $form = OptinFormFactory::make($id);
        $html = do_shortcode($form->optin_form());

        $this->assertStringContainsString('data-slices="2"', $html);
        $this->assertStringNotContainsString('<script>x', $html, 'Slice labels are escaped.');
        $this->assertMatchesRegularExpression('/&#0?91;mo-optin-form id=1&#0?93;/', $html, 'And never run as shortcodes.');
        $this->assertStringContainsString('5 in 10 spins win a prize.', $html, 'The odds, from the chances.');

        preg_match('/=\s*(\{.*\});\s*$/s', $form->optin_js_config(), $m);
        $config = json_decode($m[1] ?? '{}', true);
        $this->assertTrue($config['is_wheel']);

        $this->assertFalse(TwoStep::supported($id), 'No two steps on a wheel.');

        $names = array_column(OptinThemesRepository::wheel_themes(), 'optin_class');
        $this->assertContains('WheelSplit', $names);
        $this->assertContains('WheelInline', $names);
    }

    public function test_deleting_the_campaign_deletes_its_spins()
    {
        $id = $this->campaign(['wheel_slices' => $this->slices([['chance' => 100], ['chance' => 0]])]);
        Wheel::spin($id, 'g@example.com');
        $this->assertSame(1, Spins::counts($id)['spins']);

        Repository::delete_optin_campaign($id);
        $this->made = array_diff($this->made, [$id]);

        $this->assertSame(0, Spins::counts($id)['spins']);
    }

    public function test_one_spin_is_reserved_per_address_and_pending_spins_are_not_counted()
    {
        $id = $this->campaign(['wheel_slices' => $this->slices([['chance' => 100], ['chance' => 0]])]);

        $first = Spins::reserve($id, 'h@example.com', true);
        $this->assertGreaterThan(0, $first);
        $this->assertSame(0, Spins::reserve($id, 'H@example.com ', true), 'A second request for the same address is refused, even at the same moment.');
        $this->assertGreaterThan(0, Spins::reserve($id, 'h@example.com', false), 'Without one spin per address, it isn\'t.');

        $this->assertSame(0, Spins::counts($id)['spins'], 'Spins still being drawn aren\'t counted.');
        $this->assertNull(Spins::find($id, 'h@example.com'));
        $this->assertSame([], Spins::totals([$id]));

        // The address that already holds a reservation doesn't get a prize shown.
        $again = Wheel::spin($id, 'h@example.com');
        $this->assertTrue($again['already']);
        $this->assertArrayNotHasKey('code', $again);
    }

    public function test_a_prize_whose_code_comes_back_empty_is_drawn_again()
    {
        $id = $this->campaign(['wheel_slices' => $this->slices([['label' => 'Gone', 'code' => 'GONE', 'chance' => 90], ['label' => 'Kept', 'code' => 'KEPT', 'chance' => 10]])]);
        $empty = function ($code) { return 'GONE' === $code ? '' : $code; };
        add_filter('mailoptin_wheel_prize_code', $empty);

        for ($i = 0; $i < 5; $i++) {
            $r = Wheel::spin($id, "r$i@example.com");
            $this->assertSame('KEPT', $r['code'], 'Never an empty code.');
            $this->assertSame(1, $r['slice']);
        }

        remove_filter('mailoptin_wheel_prize_code', $empty);
    }
}
