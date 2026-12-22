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

    public function test_the_unsubscribe_page_reads_well_for_one_list_and_for_all()
    {
        $id   = \MailOptin\Core\Repositories\SubscribersRepository::create(['email' => 'maya@example.org', 'status' => 'subscribed']);
        $list = \MailOptin\Core\Repositories\ListsRepository::create(['name' => 'Garden & more']);
        $page = function ($list_id, $method) use ($id) {
            $subscriber = \MailOptin\Core\Repositories\SubscribersRepository::get($id);
            parse_str(wp_parse_url(\MailOptin\Core\Audience\Tokens::unsubscribe_url($subscriber, $list_id), PHP_URL_QUERY), $_GET);
            $_REQUEST                  = $_GET;
            $_SERVER['REQUEST_METHOD'] = $method;

            try {
                \MailOptin\Core\Audience\PublicEndpoints::get_instance()->unsubscribe();
            } catch (\WPDieException $e) {
                return wp_strip_all_tags($e->getMessage());
            } finally {
                $_GET                      = $_REQUEST = [];
                $_SERVER['REQUEST_METHOD'] = 'GET';
            }
        };

        $this->assertStringContainsString(' from all our emails.', $page(0, 'GET'));
        $this->assertStringContainsString(' from Garden &amp; more.', $page($list, 'GET'));
        $this->assertStringContainsString(' will no longer receive emails from Garden &amp; more.', $page($list, 'POST'));
        $this->assertStringContainsString(' will no longer receive our emails.', $page(0, 'POST'));
    }
}
