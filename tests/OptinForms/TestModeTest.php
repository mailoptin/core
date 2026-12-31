<?php

namespace MailOptin\Tests\Core\OptinForms;

use MailOptin\Core\OptinForms\FrontEndOutput;
use MailOptin\Core\OptinForms\InPost;
use MailOptin\Core\OptinForms\Shortcodes;
use MailOptin\Core\OptinForms\SidebarWidgets;
use MailOptin\Core\Repositories\OptinCampaignsRepository as Repository;
use WP_UnitTestCase;

/** Test mode shows a campaign only to people who manage MailOptin, wherever it's drawn. */
class TestModeTest extends WP_UnitTestCase
{
    public function set_up()
    {
        parent::set_up();

        // Set by mailoptin.php, which the core tests don't load; drawing a form needs it.
        if ( ! defined('MAILOPTIN_VERSION_NUMBER')) define('MAILOPTIN_VERSION_NUMBER', 'tests');

        $this->go_to(get_permalink(self::factory()->post->create(['post_content' => '<p>Hello</p>'])));
    }

    protected function campaign($type)
    {
        $id = Repository::add_optin_campaign(wp_generate_password(10, false), 'Test ' . wp_generate_password(6, false), 'sidebar' === $type ? 'Lupin' : 'BareMetal', $type);
        Repository::update_settings_by_id($id, ['inpost_form_optin_position' => 'after_content', 'load_optin_globally' => true, 'activate_optin' => true]);

        return $id;
    }

    protected function set_test_mode($id, $on)
    {
        $on ? Repository::enable_test_mode($id) : Repository::disable_test_mode($id);
        // Flushed by hooks the test framework removes; see InPostPositionsTest.
        Repository::flush_saved_customizer_data_cache();
        \MailOptin\Core\cache_transform_flush();
        foreach (['inpost_display', 'footer_display'] as $name) delete_transient('mo_get_optin_ids_' . $name);
    }

    /** @return string[] the places a form was drawn */
    protected function shown($ids)
    {
        $uuid   = Repository::get_optin_campaign_uuid($ids['lightbox']);
        $widget = function () use ($ids) {
            ob_start();
            (new SidebarWidgets())->widget(['before_widget' => '', 'after_widget' => '', 'before_title' => '', 'after_title' => ''], ['sidebar_optin_id' => $ids['sidebar']]);

            return ob_get_clean();
        };

        ob_start();
        FrontEndOutput::get_instance()->load_optin();
        $footer = ob_get_clean();

        return array_keys(array_filter([
            'lightbox'  => false !== strpos($footer, $uuid),
            'inpost'    => '<p>Hello</p>' !== InPost::get_instance()->insert_optin('<p>Hello</p>'),
            'own place' => 0 !== InPost::get_instance()->display_variant($ids['inpost'], 'after_content'),
            'sidebar'   => '' !== $widget(),
            'shortcode' => '' !== Shortcodes::get_instance()->get_optin($ids['inpost']),
        ]));
    }

    public function test_only_people_who_manage_mailoptin_see_a_campaign_in_test_mode()
    {
        wp_set_current_user(0); // The tests' bootstrap logs in as the admin.

        $everywhere = ['lightbox', 'inpost', 'own place', 'sidebar', 'shortcode'];
        $ids        = ['lightbox' => $this->campaign('lightbox'), 'inpost' => $this->campaign('inpost'), 'sidebar' => $this->campaign('sidebar')];

        foreach ($ids as $id) $this->set_test_mode($id, false);
        $this->assertSame($everywhere, $this->shown($ids), 'Out of test mode, visitors see it.');

        foreach ($ids as $id) $this->set_test_mode($id, true);
        $this->assertSame([], $this->shown($ids));

        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        $this->assertSame([], $this->shown($ids), 'Being logged in is not enough.');

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->assertSame($everywhere, $this->shown($ids));
    }
}
