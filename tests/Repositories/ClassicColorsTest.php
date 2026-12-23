<?php

namespace MailOptin\Tests\Core\Repositories;

use MailOptin\Core\Admin\Customizer\OptinForm\OptinFormFactory;
use MailOptin\Core\Admin\SettingsPage\CloneEmailCampaign;
use MailOptin\Core\Admin\SettingsPage\CloneOptinCampaign;
use MailOptin\Core\Admin\SettingsPage\SplitTestOptinCampaign;
use MailOptin\Core\DBUpdates;
use MailOptin\Core\Repositories\ClassicColors;
use MailOptin\Core\Repositories\EmailCampaignRepository as ER;
use MailOptin\Core\Repositories\OptinCampaignsRepository as OCR;

/** Campaigns from before the templates' new default colors keep the ones they had. */
class ClassicColorsTest extends \WP_UnitTestCase
{
    public function set_up()
    {
        parent::set_up();
        if ( ! defined('MAILOPTIN_VERSION_NUMBER')) define('MAILOPTIN_VERSION_NUMBER', 'tests');
        delete_option(ClassicColors::OPTION);
        DBUpdates::get_instance()->update_routine_7();
        \MailOptin\Core\Base::get_instance()->register_metadata_table();
    }

    private function optin($template = 'Lupin', $type = 'sidebar')
    {
        return (int)OCR::add_optin_campaign(wp_generate_password(10, false), 'Form ' . wp_generate_password(6, false), $template, $type);
    }

    private function email($type = ER::NEW_PUBLISH_POST)
    {
        return (int)ER::add_email_campaign('Email ' . wp_generate_password(6, false), $type, 'Lucid');
    }

    private function background($id)
    {
        OCR::flush_customizer_defaults_cache();

        return OptinFormFactory::make($id)->get_customizer_value('form_background_color');
    }

    public function test_an_update_does_not_change_forms_that_exist()
    {
        $old   = $this->optin();
        $saved = $this->optin();
        OCR::save_settings_by_id($saved, ['form_background_color' => '#157eb1']);

        DBUpdates::get_instance()->update_routine_31();
        $new = $this->optin();

        $this->assertSame('#1998d6', $this->background($old));
        $this->assertSame('#157eb1', $this->background($saved), 'Chosen by the site.');
        $this->assertSame('#157eb1', $this->background($new));
        $this->assertStringContainsString('background-color: #1998d6;border-color: #1998d6;', OptinFormFactory::make($old)->get_optin_form_structure());

        // Updating again doesn't take in the campaigns made since.
        DBUpdates::get_instance()->update_routine_31();
        $this->assertSame('#157eb1', $this->background($new));
    }

    public function test_the_colors_a_template_adds_itself()
    {
        $old = $this->optin('Gridgum');
        ClassicColors::keep_for_existing();
        $new = $this->optin('Gridgum');

        foreach ([$old => '#46ca9b', $new => '#268463'] as $id => $color) {
            OCR::flush_customizer_defaults_cache();
            $this->assertStringContainsString("color:$color", OptinFormFactory::make($id)->get_optin_form_structure());
            $this->assertSame($color, ClassicColors::optin_customizer_settings(['mini_headline_font_color' => ['default' => '#268463']], $id)['mini_headline_font_color']['default']);
        }
    }

    public function test_copies_look_like_their_original()
    {
        $old = $this->optin();
        ClassicColors::keep_for_existing();
        $new = $this->optin();

        $variant = (new SplitTestOptinCampaign($old, 'Version B', ''))->forge();
        $this->assertSame('#1998d6', $this->background($variant));

        (new CloneOptinCampaign($old))->forge();
        $this->assertSame('#1998d6', $this->background($GLOBALS['wpdb']->get_var('SELECT MAX(id) FROM ' . $GLOBALS['wpdb']->prefix . 'mo_optin_campaigns')));

        (new CloneOptinCampaign($new))->forge();
        $this->assertSame('#157eb1', $this->background($GLOBALS['wpdb']->get_var('SELECT MAX(id) FROM ' . $GLOBALS['wpdb']->prefix . 'mo_optin_campaigns')));
    }

    public function test_emails_keep_theirs()
    {
        foreach ([ER::NEW_PUBLISH_POST, ER::NEWSLETTER, ER::POSTS_EMAIL_DIGEST] as $type) {
            delete_option(ClassicColors::OPTION);
            $old = $this->email($type);
            ClassicColors::keep_for_existing();
            $new = $this->email($type);

            foreach (['content_text_color' => ['#74787e', '#6d7076'], 'footer_text_color' => ['#aeaeae', '#6d7076'], 'content_ellipsis_button_background_color' => ['#dc4d2f', '#d54324']] as $setting => $colors) {
                foreach ([$old, $new] as $i => $id) {
                    \MailOptin\Core\Admin\Customizer\EmailCampaign\EmailCampaignFactory::make($id);
                    $this->assertSame($colors[$i], ER::get_customizer_value($id, $setting), "$type $setting");
                }
            }
        }

        (new CloneEmailCampaign($old))->forge();
        $copy = $GLOBALS['wpdb']->get_var('SELECT MAX(id) FROM ' . $GLOBALS['wpdb']->prefix . 'mo_email_campaigns');
        $this->assertSame('#74787e', ER::get_customizer_value($copy, 'content_text_color'));
    }
}
