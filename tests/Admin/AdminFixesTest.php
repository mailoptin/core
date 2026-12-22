<?php

namespace MailOptin\Tests\Core\Admin;

use WP_UnitTestCase;

class AdminFixesTest extends WP_UnitTestCase
{
    public function set_up()
    {
        parent::set_up();

        \MailOptin\Core\Base::get_instance()->register_metadata_table();

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
    }

    public function test_a_choice_with_the_value_0_is_shown_as_chosen()
    {
        $args = ['label' => 'Keep activity for', 'options' => ['365' => '1 year', '0' => 'Forever'], 'value' => '365'];
        $api  = \W3Guy\Custom_Settings_Page_Api::instance();

        $chosen = function ($saved) use ($api, $args) {
            preg_match('/value="([^"]*)"\s+selected/', $api->_select($saved, 'days', $args), $m);

            return str_replace("'", '', $m[1] ?? '');
        };

        $this->assertSame('0', $chosen(['days' => '0']));
        $this->assertSame('365', $chosen([]));
        $this->assertSame('365', $chosen(['days' => 'removed']));
    }
}
