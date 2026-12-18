<?php

namespace MailOptin\Tests\Core\Audience;

use MailOptin\Core\Admin\SettingsPage\SendingSettings;
use MailOptin\Core\Admin\SettingsPage\Subscriber_Filters;
use MailOptin\Core\Admin\UI;
use MailOptin\Core\Audience\Sources\StoreConditions;
use MailOptin\Core\Automations\Engine;
use MailOptin\Core\Repositories\SegmentsRepository as Segments;
use WP_UnitTestCase;

/**
 * MailOptin Premium on a Standard license: automations, segments and the direct sending services are
 * Pro and Agency's, like post email digests. Each test runs in its own process because the license
 * constants can't be undefined afterwards.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class StandardLicenseTest extends WP_UnitTestCase
{
    public function set_up()
    {
        if ( ! defined('MAILOPTIN_DETACH_LIBSODIUM')) define('MAILOPTIN_DETACH_LIBSODIUM', true);

        parent::set_up();
    }

    public function test_standard_has_no_automations_segments_or_sending_services()
    {
        $this->assertFalse(defined('MAILOPTIN_DETACH_LIBPRODIUM'));
        $this->assertFalse(\MailOptin\Core\pro_features_available());

        $this->assertFalse(Engine::is_available());
        $this->assertFalse(Segments::is_available());
        $this->assertFalse(Subscriber_Filters::has_engagement());
        $this->assertFalse(StoreConditions::can_use('bought'));
    }

    public function test_a_service_chosen_on_pro_falls_back_to_wordpress_on_standard()
    {
        // As if MailOptin Premium had hooked the service in while the site was on Pro.
        add_filter('mailoptin_sending_service', function () {
            return 'postmark';
        });

        $this->assertSame('wp_mail', SendingSettings::service());
    }

    public function test_upgrade_prompts_ask_for_pro_not_premium()
    {
        $this->assertSame('MailOptin Pro', UI::upgrade_name());
        $this->assertSame('Pro', UI::upgrade_badge());
        $this->assertSame('Upgrade to MailOptin Pro', UI::upgrade_button());
    }

    public function test_pro_turns_them_on()
    {
        define('MAILOPTIN_DETACH_LIBPRODIUM', true);

        $this->assertTrue(\MailOptin\Core\pro_features_available());
        $this->assertTrue(Segments::is_available());

        add_filter('mailoptin_sending_service', function () {
            return 'postmark';
        });
        $this->assertSame('postmark', SendingSettings::service());
    }
}
