<?php

namespace MailOptin\Tests\Core\OptinForms;

use MailOptin\Core\OptinForms\ConversionDataBuilder;
use MailOptin\Core\OptinForms\Recaptcha;
use MailOptin\Core\PluginSettings\Settings;
use MailOptin\Core\Repositories\OptinCampaignsRepository as Repository;
use WP_UnitTestCase;

/**
 * A form with a reCAPTCHA field, on both of Google's platforms.
 *
 * In its own process: it runs as Premium, which other tests must not.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class RecaptchaTest extends WP_UnitTestCase
{
    private $before;

    public function set_up()
    {
        parent::set_up();

        if ( ! defined('MAILOPTIN_DETACH_LIBSODIUM')) define('MAILOPTIN_DETACH_LIBSODIUM', true);

        $data = new \ReflectionProperty(Settings::class, 'settings_data');
        $data->setAccessible(true);
        $this->before = $data->getValue(Settings::instance());
    }

    public function tear_down()
    {
        $this->settings($this->before);

        parent::tear_down();
    }

    private function settings($settings)
    {
        $data = new \ReflectionProperty(Settings::class, 'settings_data');
        $data->setAccessible(true);
        $data->setValue(Settings::instance(), $settings);
    }

    /** Submits the form: true when it's accepted. */
    private function accepts($token, $answer = [])
    {
        $id = Repository::add_optin_campaign(wp_generate_password(10, false), 'Captcha ' . wp_generate_password(6, false), 'BareMetal', 'lightbox');
        Repository::update_settings_by_id($id, ['fields' => json_encode([['field_type' => 'recaptcha_v3', 'cid' => 'c1']])]);
        \MailOptin\Core\cache_transform_flush();

        $data                    = new ConversionDataBuilder();
        $data->optin_campaign_id = $id;
        $data->payload           = $token ? ['g-recaptcha-response' => $token] : [];

        $filter = function () use ($answer) {
            return ['response' => ['code' => 200], 'body' => json_encode($answer), 'headers' => [], 'cookies' => []];
        };
        add_filter('pre_http_request', $filter);
        $result = (new \ReflectionClass(Recaptcha::class))->newInstanceWithoutConstructor()->validate_submission(null, $data);
        remove_filter('pre_http_request', $filter);

        return ! is_wp_error($result);
    }

    public function test_enterprise_checks_submissions_without_a_secret_key()
    {
        $this->settings(['recaptcha_api_platform' => 'enterprise', 'recaptcha_type' => 'v3', 'recaptcha_site_key' => 's', 'recaptcha_api_key' => 'k', 'recaptcha_project_id' => 'p']);

        $answer = function ($score) { return ['tokenProperties' => ['valid' => true, 'action' => 'form'], 'riskAnalysis' => ['score' => $score]]; };

        $this->assertFalse($this->accepts(''));
        $this->assertFalse($this->accepts('t', ['tokenProperties' => ['valid' => false]]));
        $this->assertFalse($this->accepts('t', $answer(0.3)));
        $this->assertTrue($this->accepts('t', $answer(0.9)));
    }

    public function test_classic_checks_submissions_once_its_secret_key_is_saved()
    {
        $classic = ['recaptcha_api_platform' => 'classic', 'recaptcha_type' => 'v2', 'recaptcha_site_key' => 's'];

        $this->settings($classic);
        $this->assertTrue($this->accepts(''), 'Not set up.');

        $this->settings($classic + ['recaptcha_site_secret' => 'x']);
        $this->assertFalse($this->accepts(''));
        $this->assertTrue($this->accepts('t', ['success' => true]));
    }
}
