<?php

namespace MailOptin\Tests\Core\OptinForms;

use MailOptin\Core\Repositories\OptinCampaignsRepository as Repository;
use WP_UnitTestCase;

/** Which pages a campaign loads on. */
class TargetingTest extends WP_UnitTestCase
{
    private $id;

    public function set_up()
    {
        parent::set_up();

        $this->id = Repository::add_optin_campaign(wp_generate_password(10, false), 'Targeting', 'BareMetal', 'lightbox');
        $this->go_to('/');
    }

    private function shows($settings)
    {
        Repository::update_settings_by_id($this->id, $settings);
        \MailOptin\Core\cache_transform_flush();

        $rules = new class { use \MailOptin\Core\OptinForms\PageTargetingRuleTrait; };

        return $rules->page_level_targeting_rule_checker($this->id);
    }

    public function test_a_condition_applies_to_a_campaign_shown_on_all_pages()
    {
        $met = false;
        add_filter('mailoptin_page_targeting_optin_rule_short_circuit', function ($status) use (&$met) {
            return $met ? $status : false;
        });

        $this->assertFalse($this->shows(['load_optin_globally' => true]));
        $this->assertTrue($this->shows(['click_launch_status' => true]), 'Opened by a click.');

        $met = true;
        $this->assertTrue($this->shows(['click_launch_status' => false]));
    }
}
