<?php

namespace MailOptin\Tests\Core\OptinForms;

use MailOptin\Core\Admin\Customizer\OptinForm\OptinFormFactory;
use MailOptin\Core\Repositories\OptinCampaignsRepository;
use WP_UnitTestCase;

/** A Customizer link to a campaign that no longer exists. */
class OptinFormFactoryTest extends WP_UnitTestCase
{
    public function test_a_missing_campaign_makes_nothing_without_a_php_notice()
    {
        $notices = [];
        set_error_handler(function ($errno, $errstr) use (&$notices) {
            $notices[] = $errstr;

            return true;
        });

        try {
            $made = OptinFormFactory::make(987654);
        } finally {
            restore_error_handler();
        }

        $this->assertFalse($made);
        $this->assertSame([], $notices);
    }

    public function test_an_existing_campaign_is_still_made()
    {
        $id = OptinCampaignsRepository::add_optin_campaign(wp_generate_password(10, false), 'Factory ' . wp_generate_password(6, false), 'BareMetal', 'lightbox');
        $this->assertIsInt($id);

        try {
            $this->assertInstanceOf(\MailOptin\Core\OptinForms\AbstractOptinForm::class, OptinFormFactory::make($id));
        } finally {
            OptinCampaignsRepository::delete_optin_campaign($id);
        }
    }
}
