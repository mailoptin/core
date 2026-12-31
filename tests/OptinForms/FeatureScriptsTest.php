<?php

namespace MailOptin\Tests\Core\OptinForms;

use MailOptin\Core\Admin\Customizer\OptinForm\OptinFormFactory;
use MailOptin\Core\OptinForms\Wheel\Spins;
use MailOptin\Core\RegisterScripts;
use MailOptin\Core\Repositories\OptinCampaignMeta;
use MailOptin\Core\Repositories\OptinCampaignsRepository as Repository;
use WP_UnitTestCase;

/**
 * The spin-to-win, countdown and two-step code is in files of its own (mailoptin-wheel.min.js and so on),
 * which a page gets only when a campaign output on it uses them: what loads for which campaigns, and when.
 */
class FeatureScriptsTest extends WP_UnitTestCase
{
    const HANDLES = ['mailoptin-wheel', 'mailoptin-countdown', 'mailoptin-twostep'];

    protected $made = [];

    public function set_up()
    {
        parent::set_up();
        if ( ! defined('MAILOPTIN_VERSION_NUMBER')) define('MAILOPTIN_VERSION_NUMBER', 'tests');
        global $wpdb;
        $wpdb->optin_campaignmeta = $wpdb->prefix . \MailOptin\Core\Core::optin_campaign_meta_table_name;
        Spins::maybe_install();
        add_filter('mailoptin_premium_two_step', '__return_true');
        update_option('timezone_string', 'America/New_York');
        Repository::flush_saved_customizer_data_cache();

        // A fresh page: nothing enqueued or printed yet.
        $GLOBALS['wp_scripts'] = null;
        wp_scripts();
    }

    public function tear_down()
    {
        foreach ($this->made as $id) Repository::delete_optin_campaign($id);
        remove_filter('mailoptin_premium_two_step', '__return_true');
        update_option('timezone_string', '');
        Repository::flush_saved_customizer_data_cache();
        unset($_GET['mailoptin_optin_campaign_id']);
        $GLOBALS['wp_scripts']   = null;
        $GLOBALS['wp_customize'] = null;
        set_current_screen('front');
        parent::tear_down();
    }

    protected function campaign($class, $type, $settings = [])
    {
        $id           = Repository::add_optin_campaign('F' . wp_generate_password(9, false), 'Feature ' . wp_generate_password(6, false), $class, $type);
        $this->made[] = $id;

        $all      = Repository::get_settings();
        $all[$id] = array_merge($all[$id] ?? [], ['activate_optin' => true], $settings);
        Repository::updateSettings($all);
        Repository::flush_saved_customizer_data_cache();

        return $id;
    }

    protected function countdown($class = 'BareMetal', $type = 'inpost')
    {
        return $this->campaign($class, $type, [
            'countdown_enabled' => true,
            'countdown_mode'    => 'fixed',
            'countdown_end'     => wp_date('m/d/Y h:i A', time() + 2 * DAY_IN_SECONDS),
        ]);
    }

    protected function twostep($class = 'BareMetal', $type = 'lightbox')
    {
        return $this->campaign($class, $type, ['twostep_status' => true]);
    }

    protected function wheel($class = 'WheelSplit', $type = 'lightbox')
    {
        return $this->campaign($class, $type);
    }

    /** The feature files the page has asked for so far. */
    protected function enqueued()
    {
        return array_values(array_filter(self::HANDLES, function ($handle) {
            return wp_script_is($handle, 'enqueued');
        }));
    }

    public function test_a_plain_campaign_loads_none_of_them()
    {
        foreach ([['BareMetal', 'lightbox'], ['BareMetal', 'inpost'], ['Gridgum', 'sidebar']] as $c) {
            $form = OptinFormFactory::make($this->campaign($c[0], $c[1]));
            preg_match('/=\s*(\{.*\});\s*$/s', $form->optin_js_config(), $m);
            $this->assertSame([], RegisterScripts::features_for_config(json_decode($m[1] ?? '{}', true)), implode(' ', $c));
            OptinFormFactory::build($form->optin_campaign_id);
        }

        $this->assertSame([], $this->enqueued());
    }

    public function test_each_feature_loads_its_own_file_only()
    {
        OptinFormFactory::build($this->wheel());
        $this->assertSame(['mailoptin-wheel'], $this->enqueued(), 'A wheel pop-up.');

        $GLOBALS['wp_scripts'] = null;
        OptinFormFactory::build($this->countdown());
        $this->assertSame(['mailoptin-countdown'], $this->enqueued(), 'A countdown in a post.');

        $GLOBALS['wp_scripts'] = null;
        OptinFormFactory::build($this->twostep());
        $this->assertSame(['mailoptin-twostep'], $this->enqueued(), 'Two steps on a pop-up.');
    }

    public function test_campaigns_on_one_page_add_up()
    {
        OptinFormFactory::build($this->campaign('BareMetal', 'inpost'));
        OptinFormFactory::build($this->wheel('WheelInline', 'inpost'));
        OptinFormFactory::build($this->countdown('Gridgum', 'sidebar'));

        $this->assertSame(['mailoptin-wheel', 'mailoptin-countdown'], $this->enqueued());
    }

    public function test_a_shortcode_embed_loads_what_it_uses()
    {
        $id = $this->countdown();

        $html = do_shortcode('[mo-optin-form id="' . $id . '"]');

        $this->assertStringContainsString('mo-countdown', $html);
        $this->assertSame(['mailoptin-countdown'], $this->enqueued());
    }

    public function test_a_split_test_loads_what_the_chosen_variant_uses()
    {
        $parent  = $this->campaign('BareMetal', 'inpost');
        $variant = $this->countdown();
        OptinCampaignMeta::add_campaign_meta($variant, 'split_test_parent', $parent);

        // The variant is picked at random for each page: the file follows the one actually output.
        $seen = [];
        for ($i = 0; $i < 60 && count($seen) < 2; $i++) {
            $GLOBALS['wp_scripts'] = null;
            $has_countdown         = false !== strpos(do_shortcode('[mo-optin-form id="' . $parent . '"]'), 'mo-countdown');

            $this->assertSame($has_countdown ? ['mailoptin-countdown'] : [], $this->enqueued());
            $seen[$has_countdown ? 'variant' : 'parent'] = true;
        }

        $this->assertCount(2, $seen, 'Both the parent and the variant were output.');
    }

    public function test_the_files_come_after_mailoptin_js_in_the_footer()
    {
        OptinFormFactory::build($this->wheel());

        $script = wp_scripts()->registered['mailoptin-wheel'];

        $this->assertSame(['mailoptin'], $script->deps);
        $this->assertSame(1, wp_scripts()->get_data('mailoptin-wheel', 'group'), 'In the footer.');
        $this->assertStringEndsWith('assets/js/mailoptin-wheel.min.js', $script->src);
    }

    public function test_footer_campaigns_output_after_the_footer_scripts_still_get_their_files()
    {
        $register = RegisterScripts::get_instance();
        wp_register_script('mailoptin', 'https://example.org/mailoptin.min.js');

        // Before mailoptin.min.js is out there's nothing to print after it.
        OptinFormFactory::build($this->countdown());
        ob_start();
        $register->print_late_feature_scripts();
        $this->assertSame('', ob_get_clean());

        // FrontEndOutput: the footer scripts are out, then the pop-ups and their configs.
        wp_scripts()->done[] = 'mailoptin';
        OptinFormFactory::build($this->wheel());
        ob_start();
        $register->print_late_feature_scripts();
        $out = ob_get_clean();

        $this->assertStringContainsString('mailoptin-wheel.min.js', $out);
        $this->assertStringContainsString('mailoptin-countdown.min.js', $out);
        $this->assertStringNotContainsString('mailoptin.min.js', $out, 'mailoptin.min.js once only.');
        $this->assertStringNotContainsString('mailoptin-twostep', $out);

        ob_start();
        $register->print_late_feature_scripts();
        $this->assertSame('', ob_get_clean(), 'Each file once.');
    }

    public function test_the_footer_runs_the_late_print_after_the_campaigns()
    {
        $this->assertSame(PHP_INT_MAX, has_action('wp_footer', [RegisterScripts::get_instance(), 'print_late_feature_scripts']));
        $this->assertLessThan(PHP_INT_MAX, has_action('wp_footer', [\MailOptin\Core\OptinForms\FrontEndOutput::get_instance(), 'load_optin']));
    }

    public function test_the_customizer_preview_gets_every_file()
    {
        global $wp_customize;
        require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
        $wp_customize = new \WP_Customize_Manager();
        $wp_customize->start_previewing_theme();
        $_GET['mailoptin_optin_campaign_id'] = $this->campaign('BareMetal', 'lightbox');

        RegisterScripts::get_instance()->modal_scripts();

        $this->assertSame(self::HANDLES, $this->enqueued());

        $wp_customize->stop_previewing_theme();
    }

    public function test_admin_screens_get_none()
    {
        $id = $this->wheel();

        set_current_screen('dashboard');
        OptinFormFactory::build($id);
        $this->assertSame([], $this->enqueued());

        set_current_screen('front');
        OptinFormFactory::build($id);
        $this->assertSame(['mailoptin-wheel'], $this->enqueued(), 'The same campaign on the front end.');
    }

    public function test_mailoptin_js_knows_where_the_files_are_and_keeps_its_strings()
    {
        RegisterScripts::get_instance()->modal_scripts();

        $data = wp_scripts()->get_data('mailoptin', 'data');

        $this->assertStringContainsString('"feature_js":{', $data);
        foreach (['wheel', 'countdown', 'twostep'] as $feature) {
            $this->assertMatchesRegularExpression('#"' . $feature . '":"[^"]*assets\\\\/js\\\\/mailoptin-' . $feature . '\.min\.js\?ver=tests"#', $data);
        }
        // The wheel's strings stay in mailoptin_globals, which its file reads.
        $this->assertStringContainsString('"wheel_copy":"Copy"', $data);
        $this->assertStringContainsString('"wheel_not_in_cart":', $data);
    }
}
