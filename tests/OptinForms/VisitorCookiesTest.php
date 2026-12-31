<?php

namespace MailOptin\Tests\Core\OptinForms;

use MailOptin\Core\OptinForms\FrontEndOutput;
use MailOptin\Core\OptinForms\InPost;
use MailOptin\Core\OptinForms\Shortcodes;
use MailOptin\Core\OptinForms\SidebarWidgets;
use MailOptin\Core\Repositories\OptinCampaignsRepository as Repository;
use WP_UnitTestCase;

/** A page may be cached and shown to everyone, so a visitor's cookies never change what's in it. */
class VisitorCookiesTest extends WP_UnitTestCase
{
    protected $ids = [];

    public function set_up()
    {
        parent::set_up();

        if ( ! defined('MAILOPTIN_VERSION_NUMBER')) define('MAILOPTIN_VERSION_NUMBER', 'tests');

        wp_set_current_user(0);
        $this->settings(['global_cookie' => 30, 'global_success_cookie' => 30]);
        $this->go_to(get_permalink(self::factory()->post->create(['post_content' => '<p>Hello</p>'])));
    }

    public function tear_down()
    {
        $_COOKIE = [];
        $this->settings([]);
        parent::tear_down();
    }

    /** The settings are read once a request, so they're set on the object too. */
    protected function settings($settings)
    {
        $data = new \ReflectionProperty(\MailOptin\Core\PluginSettings\Settings::class, 'settings_data');
        $data->setAccessible(true);
        $data->setValue(\MailOptin\Core\PluginSettings\Settings::instance(), $settings);
    }

    protected function draw($state)
    {
        foreach (['lightbox' => 'BareMetal', 'inpost' => 'BareMetal', 'sidebar' => 'Lupin'] as $type => $class) {
            if ( ! isset($this->ids[$type])) $this->ids[$type] = Repository::add_optin_campaign(\MailOptin\Core\AjaxHandler::generateUniqueId(), 'Test ' . $type, $class, $type);
            Repository::update_settings_by_id($this->ids[$type], ['inpost_form_optin_position' => 'after_content', 'load_optin_globally' => true, 'activate_optin' => true, 'state_after_conversion' => $state]);
        }

        // Flushed by hooks the test framework removes; see InPostPositionsTest.
        Repository::flush_saved_customizer_data_cache();
        \MailOptin\Core\cache_transform_flush();
        foreach (['inpost_display', 'footer_display'] as $name) delete_transient('mo_get_optin_ids_' . $name);

        ob_start();
        FrontEndOutput::get_instance()->load_optin();
        (new SidebarWidgets())->widget(['before_widget' => '', 'after_widget' => '', 'before_title' => '', 'after_title' => ''], ['sidebar_optin_id' => $this->ids['sidebar']]);
        echo InPost::get_instance()->insert_optin('<p>Hello</p>');
        echo InPost::get_instance()->display_variant($this->ids['inpost'], 'after_content');

        return preg_replace('/(name="mo-timestamp" value=")\d+/', '$1', ob_get_clean());
    }

    public function test_a_page_is_the_same_for_a_new_visitor_and_a_subscriber()
    {
        foreach (['success_message_shown', 'optin_form_hidden', 'optin_form_shown'] as $state) {
            $_COOKIE = [];
            $new     = $this->draw($state);

            foreach ($this->ids as $type => $id) {
                $uuid = Repository::get_optin_campaign_uuid($id);
                $this->assertStringContainsString("id='$uuid'", $new, "$type, $state");
                $_COOKIE["mo_success_$uuid"] = 'true';
            }
            $_COOKIE['mo_global_cookie'] = $_COOKIE['mo_global_success_cookie'] = 'true';

            $this->assertSame($new, $this->draw($state), $state);
        }
    }

    public function test_the_browser_is_told_which_cookies_keep_a_campaign_away()
    {
        $page = $this->draw('optin_form_hidden');
        $uuid = Repository::get_optin_campaign_uuid($this->ids['inpost']);

        $this->assertStringContainsString('"gone_with":["mo_success_' . $uuid . '","mo_global_cookie","mo_global_success_cookie"]', $page);
        $this->assertStringContainsString('"gone_with":["mo_global_cookie","mo_global_success_cookie"]', $this->draw('success_message_shown'));
    }

    /** By shortcode or block (the template function draws it the same way): the global cookies don't apply, its own setting does. */
    public function test_a_form_placed_by_hand()
    {
        $this->draw('optin_form_hidden');
        $uuid = Repository::get_optin_campaign_uuid($this->ids['inpost']);

        if ( ! \WP_Block_Type_Registry::get_instance()->is_registered('mailoptin/email-optin')) \MailOptin\Core\BlockEditor\Init::get_instance()->register_blocks();

        $placed = [
            'shortcode' => do_shortcode('[mo-optin-form id="' . $uuid . '"]'),
            'block'     => render_block(['blockName' => 'mailoptin/email-optin', 'attrs' => ['id' => $uuid], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []]),
        ];

        foreach ($placed as $how => $form) {
            $this->assertStringContainsString('"gone_with":["mo_success_' . $uuid . '"]', $form, $how);
            $this->assertStringContainsString('(mo_success_' . $uuid . ')=true/.test(document.cookie)', $form, "$how: hidden before it's drawn");
        }

        $this->draw('success_message_shown');
        $this->assertStringContainsString('"gone_with":[]', do_shortcode('[mo-optin-form id="' . $uuid . '"]'));
    }

    public function test_a_sites_own_rule_still_hides_the_form()
    {
        add_filter('mo_user_has_successful_optin', '__return_true');

        $this->assertStringNotContainsString('moOptinForm', $this->draw('optin_form_hidden'));
    }
}
