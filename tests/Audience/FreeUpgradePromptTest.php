<?php

namespace MailOptin\Tests\Core\Audience;

use MailOptin\Core\Admin\SettingsPage\SendingSettings;
use MailOptin\Core\Admin\UI;
use WP_UnitTestCase;

/**
 * A site without MailOptin Premium. Automations, segments, sending services and digests come with Pro
 * and Agency only, so their prompts name MailOptin Pro: buying Standard wouldn't unlock them. Other
 * premium features still name MailOptin Premium. Each test runs in its own process so no license
 * constant from another test is defined.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class FreeUpgradePromptTest extends WP_UnitTestCase
{
    public function test_pro_features_ask_for_pro()
    {
        $this->assertFalse(defined('MAILOPTIN_DETACH_LIBSODIUM'));

        $this->assertSame('MailOptin Pro', UI::upgrade_name());
        $this->assertSame('Pro', UI::upgrade_badge());
        $this->assertSame('Get MailOptin Pro', UI::upgrade_button());

        $locked = UI::locked_feature(['title' => 'Segments', 'pro' => true]);
        $this->assertStringContainsString('MailOptin Pro', $locked);
        $this->assertStringContainsString('Get MailOptin Pro', $locked);
        $this->assertStringNotContainsString('Premium', $locked);
    }

    public function test_other_premium_features_still_ask_for_premium()
    {
        $this->assertStringContainsString('Premium', UI::pro_pill());

        $locked = UI::locked_feature(['title' => 'Lead bank']);
        $this->assertStringContainsString('MailOptin Premium', $locked);
        $this->assertStringContainsString('See Premium plans', $locked);
        $this->assertStringContainsString('stays free', $locked);
    }

    public function test_the_sending_services_card_asks_for_pro()
    {
        $method = new \ReflectionMethod(SendingSettings::class, 'services_html');
        $method->setAccessible(true);
        $html = $method->invoke((new \ReflectionClass(SendingSettings::class))->newInstanceWithoutConstructor());

        $this->assertStringContainsString('with MailOptin Pro', $html);
        $this->assertStringContainsString('Get MailOptin Pro', $html);
        $this->assertStringNotContainsString('MailOptin Premium', $html);
    }
}
