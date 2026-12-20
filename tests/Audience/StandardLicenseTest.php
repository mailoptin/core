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
        $this->assertStringContainsString('Upgrade to MailOptin Pro', UI::locked_feature(['title' => 'Segments', 'pro' => true]));
    }

    public function test_the_setup_wizard_doesnt_say_sending_services_are_included()
    {
        $wizard = (new \ReflectionClass(\MailOptin\Core\Admin\SetupWizard::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($wizard, 'step_sender');
        $method->setAccessible(true);
        ob_start();
        $method->invoke($wizard, ['list_id' => 0, 'forms' => 0, 'sender' => false, 'test' => '']);
        $html = ob_get_clean();

        $this->assertStringNotContainsString('Included in your plan', $html);
        $this->assertStringContainsString('<span class="mo-ui-pro">Pro</span>', $html);
    }

    public function test_the_sending_services_card_asks_for_an_upgrade()
    {
        $method = new \ReflectionMethod(SendingSettings::class, 'services_html');
        $method->setAccessible(true);
        $html = $method->invoke((new \ReflectionClass(SendingSettings::class))->newInstanceWithoutConstructor());

        $this->assertStringContainsString('Upgrade to MailOptin Pro', $html);
        $this->assertStringContainsString('disabled', $html);
    }

    public function test_a_campaign_held_back_for_its_segment_names_pro()
    {
        $error = Segments::filters_for(5, []);

        $this->assertWPError($error);
        $this->assertSame('mo_segment_premium', $error->get_error_code());
        $this->assertStringContainsString('needs MailOptin Pro', $error->get_error_message());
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
