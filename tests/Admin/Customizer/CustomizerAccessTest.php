<?php

namespace MailOptin\Tests\Core\Admin\Customizer;

use WP_UnitTestCase;

/**
 * WordPress's Customizer is open to everyone who can change themes, campaigns are not.
 */
class CustomizerAccessTest extends WP_UnitTestCase
{
    private function refused($role, $method, $class)
    {
        $user = self::factory()->user->create_and_get(['role' => $role]);
        // What WooCommerce gives shop managers.
        $user->add_cap('edit_theme_options');
        wp_set_current_user($user->ID);

        $customizer = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $check      = new \ReflectionMethod($customizer, 'check_access');
        $check->setAccessible(true);

        try {
            $check->invoke($customizer);
        } catch (\WPDieException $e) {
            // The page itself, too.
            try {
                $customizer->$method(new \stdClass());
            } catch (\WPDieException $e) {
                return true;
            }
        }

        return false;
    }

    public function test_only_people_who_can_use_mailoptin_can_edit_a_campaign()
    {
        foreach (['OptinForm' => 'register_optin_form_customizer', 'EmailCampaign' => 'register_campaign_customizer'] as $type => $method) {
            $class = "MailOptin\\Core\\Admin\\Customizer\\$type\\Customizer";

            $this->assertTrue($this->refused('editor', $method, $class));
            $this->assertFalse($this->refused('administrator', $method, $class));
        }
    }
}
