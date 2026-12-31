<?php

namespace MailOptin\Core\Connections;

use MailOptin\Core\Core;
use MailOptin\Core\EmailCampaigns\TemplateTrait;
use MailOptin\Core\Logging\CampaignLogRepository;
use MailOptin\Core\Repositories\AbstractCampaignLogMeta;
use MailOptin\Core\Repositories\EmailCampaignRepository;
use MailOptin\Core\Repositories\OptinCampaignsRepository;
use MailOptin\Core\PluginSettings\Settings;

use function MailOptin\Core\is_valid_data;
use function MailOptin\Core\moVar;
use function MailOptin\Core\protect_folder;

abstract class AbstractConnect
{
    use TemplateTrait;

    const EMAIL_MARKETING_TYPE = 'emailmarketing';
    const SOCIAL_TYPE = 'social';
    const CRM_TYPE = 'crm';
    const OTHER_TYPE = 'other';
    const ANALYTICS_TYPE = 'analytics';

    const OPTIN_CAMPAIGN_SUPPORT = 'optin_campaign';
    const OPTIN_CUSTOM_FIELD_SUPPORT = 'optin_custom_field';
    const EMAIL_CAMPAIGN_SUPPORT = 'email_campaign';
    /** @var string by default only custom fields are mappable excluding name and email field. this flag now include name and email in field mapping UI */
    const FULL_FIELDS_MAPPING_SUPPORT = 'full_fields_mapping';

    public $extras = [];

    public $name;

    public function __construct()
    {
    }

    public function get_oauth_url($slug)
    {
        return add_query_arg([
            'redirect_url'    => MAILOPTIN_CONNECTIONS_SETTINGS_PAGE,
            'moconnect_nonce' => wp_create_nonce('mo_save_oauth_credentials')
        ],
            MAILOPTIN_OAUTH_URL . "/$slug/"
        );
    }

    public function get_integration_data($data_key, $integration_data = [], $default = '')
    {
        $optin_campaign_id = isset($this->extras['optin_campaign_id']) ? absint($this->extras['optin_campaign_id']) : '';
        $defaults          = OptinCampaignsRepository::get_customizer_defaults($optin_campaign_id)['integrations'] ?? [];

        $data   = is_valid_data($default) ? $default : ($defaults[$data_key] ?? '');
        $bucket = is_array($integration_data) && ! empty($integration_data) ? $integration_data : ($this->extras['integration_data'] ?? []);

        if (isset($bucket[$data_key]) && is_valid_data($bucket[$data_key])) {
            $data = $bucket[$data_key];
        }

        return $data;
    }

    public function get_integration_tags($data_key)
    {
        $lead_tags = $this->get_integration_data($data_key);

        if ( ! empty($this->extras['form_tags'])) {
            $lead_tags = $this->extras['form_tags'];
        }

        return $lead_tags;
    }

    public function form_custom_fields()
    {
        return OptinCampaignsRepository::form_custom_fields($this->extras['optin_campaign_id']);
    }

    public function form_custom_field_mappings()
    {
        // used by our elementor and others for field mapping
        if (isset($this->extras['form_custom_field_mappings'])) {
            return $this->extras['form_custom_field_mappings'];
        }

        $custom_field_mappings = OptinCampaignsRepository::get_merged_customizer_value($this->extras['optin_campaign_id'], 'custom_field_mappings');

        if ( ! empty($custom_field_mappings)) {
            $custom_field_mappings = OptinCampaignsRepository::decode_json_list($custom_field_mappings);
        }

        if (isset($this->extras['index'])) {
            return moVar($custom_field_mappings, $this->extras['index'], []);
        }

        return \MailOptin\Core\array_flatten($custom_field_mappings);
    }

    public function data_filter($value)
    {
        return \MailOptin\Core\is_boolean($value) || is_int($value) || ! empty($value);
    }

    /**
     * Helper to check if ajax response is successful.
     *
     * @param $response
     *
     * @return bool
     */
    public static function is_ajax_success($response)
    {
        return isset($response['success']) && $response['success'] === true;
    }

    /**
     * Helper to return success error.
     *
     * @return array
     */
    public static function ajax_success()
    {
        return ['success' => true];
    }

    /**
     * Check if HTTP status code is not successful.
     *
     * @param int $code
     *
     * @return bool
     */
    public static function is_http_code_not_success($code)
    {
        $code = absint($code);

        return $code < 200 || $code > 299;
    }

    /**
     * Check if HTTP status code is successful.
     *
     * @param int $code
     *
     * @return bool
     */
    public static function is_http_code_success($code)
    {
        $code = absint($code);

        return $code >= 200 && $code <= 299;
    }

    /**
     * Helper to return failed error.
     *
     * @param string $error
     * @param bool $skipMessage
     *
     * @return array
     */
    public static function ajax_failure($error = '', $skipMessage = false)
    {
        if (empty($error) && ! $skipMessage) {
            $error = __('There was an error saving your contact. Please try again.', 'mailoptin');
        }

        return ['success' => false, 'message' => apply_filters('mo_optin_ajax_error_message', $error)];
    }

    /**
     * Save error log.
     *
     * @param string $message
     * @param int $campaign_log_id
     * @param int $email_campaign_id
     */
    /**
     * Logs without an email campaign, such as a list's welcome email, would otherwise be named md5() of
     * a small number, so they get a keyed name that can't be guessed.
     *
     * @return string
     */
    public static function campaign_error_log_filename($email_campaign_id, $campaign_log_id)
    {
        $email_campaign_name = EmailCampaignRepository::get_email_campaign_name($email_campaign_id);

        if (empty($email_campaign_name)) {
            return hash_hmac('md5', 'campaign-error-log|' . $campaign_log_id, wp_salt('auth'));
        }

        return md5($email_campaign_name . $campaign_log_id);
    }

    /**
     * @param bool $notify email the site's admin about it too
     */
    public static function save_campaign_error_log($message, $campaign_log_id, $email_campaign_id, $notify = true)
    {
        if ( ! isset($message) || ! isset($campaign_log_id) || ! isset($email_campaign_id)) return;

        static $cache_bucket = [];

        $cache_key = hash("sha256", sprintf('%s:%s:%s', $message, $campaign_log_id, $email_campaign_id));

        if (isset($cache_bucket[$cache_key])) return;

        $cache_bucket[$cache_key] = true;

        $filename = self::campaign_error_log_filename($email_campaign_id, $campaign_log_id);

        $error_log_folder = MAILOPTIN_CAMPAIGN_ERROR_LOG;

        // does bugs folder exist? if NO, create it.
        if ( ! file_exists($error_log_folder)) {
            mkdir($error_log_folder, 0755);
        }

        // The logs contain recipient addresses, so block direct downloads where the server honours these.
        if ( ! file_exists($error_log_folder . '.htaccess')) {
            @file_put_contents($error_log_folder . '.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
            @file_put_contents($error_log_folder . 'index.php', "<?php\n// Silence is golden.\n");
        }

        error_log(current_time('mysql') . ': ' . $message . "\r\n\r\n", 3, "{$error_log_folder}{$filename}.log");

        if ($notify && ! apply_filters('mailoptin_disable_sending_email_campaign_error', false, $email_campaign_id)) {

            // Welcome and import emails have no campaign of their own; their log has a title.
            $email_campaign_name = EmailCampaignRepository::get_email_campaign_name($email_campaign_id) ?: CampaignLogRepository::instance()->retrieveTitle($campaign_log_id);

            $main_message = apply_filters(
                'mo_email_campaign_error_email_message',
                sprintf(
                    __('The email campaign "%s" in %s had the following error "%s".', 'mailoptin'),
                    $email_campaign_name,
                    home_url(),
                    $message
                )
            );

            $email = apply_filters('mo_email_campaign_error_email_address', get_option('admin_email'));

            $subject = apply_filters('mo_email_campaign_error_email_subject', sprintf(__('Warning! "%s" Email Campaign Is Not Working', 'mailoptin'), $email_campaign_name), $email_campaign_id);

            wp_mail($email, $subject, $main_message);
        }
    }

    /**
     * Where an integration's optin errors are logged. The logs hold what integrations replied, which can
     * include subscribers' details, so the file name can't be guessed.
     *
     * @param string $filename log file name.
     *
     * @return string
     */
    public static function optin_error_log_path($filename)
    {
        $filename = sanitize_file_name($filename);

        return MAILOPTIN_OPTIN_ERROR_LOG . $filename . '-' . wp_hash('optin-error-log-' . $filename) . '.log';
    }

    /**
     * Close the log folder to the web and rename logs saved under the plain names used before.
     */
    public static function secure_optin_error_logs()
    {
        if ( ! is_dir(MAILOPTIN_OPTIN_ERROR_LOG)) return;

        protect_folder(MAILOPTIN_OPTIN_ERROR_LOG);

        foreach ((array)glob(MAILOPTIN_OPTIN_ERROR_LOG . '*.log') as $file) {

            if (preg_match('/-[0-9a-f]{32}\.log$/', $file)) continue;

            $new_file = self::optin_error_log_path(basename($file, '.log'));

            file_exists($new_file) ? unlink($file) : rename($file, $new_file);
        }
    }

    /**
     * get email service/connect specific optin error log.
     *
     * @param string $filename log file name.
     *
     * @return string
     */
    public static function get_optin_error_log($filename = 'error')
    {
        $error_log_file = self::optin_error_log_path($filename);

        // Return an empty string if the file does not exist
        if ( ! file_exists($error_log_file)) {
            return '';
        }

        return file_get_contents($error_log_file);
    }

    /**
     * return link to email service/connect specific optin error log.
     *
     * @param string $filename log file name.
     * @param bool $raw_url
     *
     * @return string
     */
    public static function get_optin_error_log_link($filename = 'error', $raw_url = false)
    {
        if ( ! self::has_optin_error_log($filename)) {
            return '';
        }


        $url = esc_url(
            add_query_arg(
                '_wpnonce',
                wp_create_nonce('mailoptin-log'),
                admin_url('admin-ajax.php?action=mailoptin_view_error_log&file=' . $filename)
            )
        );

        if ($raw_url) return $url;

        return sprintf(
            __('%sView Error Log%s', 'mailoptin'),
            "<a href='$url' style='color: #cc0000; font-weight: 400' target='_blank'>",
            '</a>'
        );
    }

    /**
     * check if there is an email service/connect specific optin error log.
     *
     * @param string $filename log file name.
     *
     * @return bool
     */
    public static function has_optin_error_log($filename = 'error')
    {
        $error_log_file = self::optin_error_log_path($filename);

        if (file_exists($error_log_file)) {
            return true;
        }

        return false;
    }

    /**
     * Save email service/connect specific optin errors.
     *
     * @param string $message error message
     * @param string $filename log file name.
     * @param int|null $optin_campaign_id
     *
     * @return bool
     */
    public static function save_optin_error_log($message, $filename = 'error', $optin_campaign_id = null, $optin_campaign_type = null)
    {
        // some integrations pass the API's reply as is, or nothing when the reply has no message.
        if ( ! is_string($message)) $message = is_null($message) ? '' : (string)wp_json_encode($message);

        // Lets the Submissions screen show why a submission didn't reach the integration.
        do_action('mo_optin_error_logged', $message, $filename, $optin_campaign_id);

        // skip api keys not found errors.
        if (preg_match('/not found\.$/', $message)) return false;

        protect_folder(MAILOPTIN_OPTIN_ERROR_LOG);

        $response = error_log(current_time('mysql') . ': ' . $message . "\r\n", 3, self::optin_error_log_path($filename));

        self::send_optin_error_email($optin_campaign_id, $message, $optin_campaign_type);

        return $response;
    }

    public static function error_message_html_template($main_content, $footer_content, $url)
    {
        ob_start();
        require dirname(__FILE__) . '/error-html-tmpl.php';

        return ob_get_clean();
    }

    public static function error_message_plain_text($main_content, $footer_content, $url)
    {
        return "$main_content

" . sprintf(esc_html__("Use the coupon %s on checkout to save 20%% off MailOptin premium (%s)", 'mailoptin'), 'MOSAVE20', $url) . "

" . sprintf(esc_html__('Get 20%% Discount Now (%s)', 'mailoptin'), $url) . "

$footer_content";
    }

    public static function send_optin_error_email($optin_campaign_id, $error_message, $optin_campaign_type = '')
    {
        $disable_optin_error_emails = apply_filters('mailoptin_disable_send_optin_error_email', Settings::instance()->disable_optin_error_emails());

        if ( ! empty($disable_optin_error_emails) && ($disable_optin_error_emails == 'true' || $disable_optin_error_emails === true)) {
            return;
        }

        if ( ! isset($optin_campaign_id, $error_message)) return;

        $notification_key = 'mailoptin_optin_error_email_' . md5(
            $optin_campaign_id . '|' . $optin_campaign_type . '|' . $error_message
        );
        $notification_interval = absint(
            apply_filters('mailoptin_optin_error_email_interval', DAY_IN_SECONDS, $optin_campaign_id, $error_message)
        );

        if ($notification_interval > 0 && get_transient($notification_key)) return;

        if ($notification_interval > 0) {
            set_transient($notification_key, true, $notification_interval);
        }

        $email = apply_filters('mo_optin_campaign_error_email_address', get_option('admin_email'));

        $optin_campaign_name = OptinCampaignsRepository::get_optin_campaign_name($optin_campaign_id);

        if (intval($optin_campaign_id) === 0) {
            $optin_campaign_name = $optin_campaign_type;
        }

        if (empty($optin_campaign_name)) {
            $optin_campaign_name = __('Unknown optin campaign', 'mailoptin');
        }

        $subject = apply_filters(
            'mo_optin_form_email_error_email_subject',
            sprintf(__('Warning! "%s" Optin Campaign Is Not Working', 'mailoptin'), $optin_campaign_name),
            $optin_campaign_id,
            $error_message
        );

        if ( ! defined('MAILOPTIN_DETACH_LIBSODIUM')) {

            $main_message = apply_filters(
                'mo_optin_form_email_error_email_message',
                sprintf(
                    __('The optin campaign "%s" is failing to convert leads due to the following error "%s".', 'mailoptin'),
                    $optin_campaign_name,
                    $error_message
                )
            );

            $footer_message = sprintf(
                __('This e-mail was sent by %s plugin on %s (%s)', 'mailoptin'),
                'MailOptin',
                \MailOptin\Core\site_title(),
                home_url()
            );

            $url = 'https://bit.ly/2KyV3Ng';

            $plain_text_message = self::error_message_plain_text($main_message, $footer_message, $url);
            $html_message       = self::error_message_html_template($main_message, $footer_message, $url);

            add_action('phpmailer_init', function ($phpmailer) use ($plain_text_message) {
                $phpmailer->AltBody = $plain_text_message;
            });

            $response = wp_mail($email, $subject, $html_message, ['Content-Type' => 'text/html']);

            if ( ! $response) wp_mail($email, $subject, $plain_text_message);

        } else {

            $message = apply_filters(
                'mo_optin_form_email_error_email_message',
                sprintf(
                    __('The optin campaign "%1$s" is failing to convert leads due to the following error "%2$s". %6$s -- %6$sThis e-mail was sent by %3$s plugin on %4$s (%5$s)', 'mailoptin'),
                    $optin_campaign_name,
                    $error_message,
                    'MailOptin',
                    \MailOptin\Core\site_title(),
                    home_url(),
                    "\r\n\n"
                )
            );

            wp_mail($email, $subject, $message);
        }
    }

    /**
     * Split full name into first and last names.
     *
     * @param string $name
     *
     * @return array
     */
    public static function get_first_last_names($name)
    {
        $data = [];

        $names = explode(' ', sanitize_text_field($name));

        if (isset($names[0])) {
            $data[] = trim($names[0]);
            unset($names[0]);
        }

        $data[] = implode(' ', $names);

        return $data;
    }

    public function get_first_name()
    {
        return moVar(self::get_first_last_names($this->name), 0, '');
    }

    public function get_last_name()
    {
        return moVar(self::get_first_last_names($this->name), 1, '');
    }

    /**
     * Get selected list ID of an email campaign.
     *
     * @param int $email_campaign_id
     *
     * @return int|string
     */
    public function get_email_campaign_list_id($email_campaign_id)
    {
        return EmailCampaignRepository::get_customizer_value($email_campaign_id, 'connection_email_list');
    }

    /**
     * Get campaign title of an email campaign.
     *
     * @param int $email_campaign_id
     *
     * @return string
     */
    public function get_email_campaign_campaign_title($email_campaign_id)
    {
        return EmailCampaignRepository::get_email_campaign_name($email_campaign_id);
    }

    /**
     * Convert campaign log ID to UUID.
     *
     * @param int $id
     * @param string $meta_key
     *
     * @return string
     */
    public function campaignlog_id_to_uuid($id, $meta_key)
    {
        $uuid = wp_generate_password(12, false);

        AbstractCampaignLogMeta::add_campaignlog_meta($id, $meta_key, $uuid);

        return $uuid;
    }

    /**
     * Convert UUID back to campaign log ID.
     *
     * @param string $uuid
     * @param string $meta_key
     *
     * @return null|string
     */
    public function uuid_to_campaignlog_id($uuid, $meta_key)
    {
        global $wpdb;
        $table = $wpdb->prefix . Core::campaign_log_meta_table_name;

        return $wpdb->get_var(
            $wpdb->prepare(
                "SELECT campaign_log_id from $table WHERE meta_key = '%s' AND meta_value = %s",
                $meta_key,
                $uuid
            )
        );
    }

    protected static function increment_oauth_refresh_error_count($integration_id)
    {
        $refresh_count_option_key = "mailoptin_oauth_refresh_count_" . $integration_id;
        $refresh_time_option_key  = "mailoptin_oauth_refresh_time_" . $integration_id;

        $count = (int)get_option($refresh_count_option_key, 0);

        \update_option($refresh_count_option_key, $count + 1);
        \update_option($refresh_time_option_key, time());
    }

    protected static function delete_oauth_refresh_error_count($integration_id)
    {
        \delete_option("mailoptin_oauth_refresh_count_" . $integration_id);
        \delete_option("mailoptin_oauth_refresh_time_" . $integration_id);
    }

    /**
     * @throws \Exception
     */
    protected static function is_rate_limit_exceeded($integration_id)
    {
        $count     = (int)\get_option("mailoptin_oauth_refresh_count_" . $integration_id, 0);
        $timestamp = (int)\get_option("mailoptin_oauth_refresh_time_" . $integration_id, 0);

        $error_message = sprintf('%s: %s', $integration_id, esc_html__('rate limit exceeded', 'mailoptin'));

        if ($count > 3 && time() < ($timestamp + (6 * HOUR_IN_SECONDS))) {
            throw new \Exception($error_message);
        }

        if ($count > 6 && time() < ($timestamp + (12 * HOUR_IN_SECONDS))) {
            throw new \Exception($error_message);
        }

        if ($count > 12 && time() < ($timestamp + (HOUR_IN_SECONDS))) {
            throw new \Exception($error_message);
        }

        if ($count > 24 && time() < ($timestamp + (DAY_IN_SECONDS))) {
            throw new \Exception($error_message);
        }
    }

    /**
     * Created this method because a need arose where we needed to call statically a method to refresh token
     *
     * @param $integration
     * @param $refresh_token
     * @param array $args
     *
     * @return mixed
     * @throws \Exception
     */
    public static function static_oauth_token_refresh($integration, $refresh_token, $args = [])
    {
        self::is_rate_limit_exceeded($integration);

        try {

            $url = sprintf(MAILOPTIN_OAUTH_URL . '/%s/?refresh_token=%s', $integration, $refresh_token);

            if ( ! empty($args)) {
                $url = add_query_arg($args, $url);
            }

            $response = wp_remote_get($url);

            if (is_wp_error($response)) {
                throw new \Exception($response->get_error_message());
            }

            $response_body = wp_remote_retrieve_body($response);

            $result = \json_decode($response_body, true);

            if ( ! isset($result['success']) || $result['success'] !== true) {
                throw new \Exception('Error failed to refresh ' . $response_body);
            }

            self::delete_oauth_refresh_error_count($integration);

            return $result;

        } catch (\Exception $e) {

            self::increment_oauth_refresh_error_count($integration);

            throw new \Exception($e->getMessage(), $e->getCode());
        }
    }

    /**
     * @param $integration
     * @param $refresh_token
     * @param array $args
     *
     * @return mixed
     * @throws \Exception
     */
    public function oauth_token_refresh($integration, $refresh_token, $args = [])
    {
        return self::static_oauth_token_refresh($integration, $refresh_token, $args);
    }

    /**
     * Subtracting 5 minute to account for any lag and to ensure token is refreshed before it expires.
     *
     * @param $expires_at
     *
     * @return float|int
     */
    public function oauth_expires_at_transform($expires_at)
    {
        return absint($expires_at) - (5 * MINUTE_IN_SECONDS);
    }
}
