<?php

namespace MailOptin\Core\Repositories;

use MailOptin\Core\Connections\ConnectionFactory;
use MailOptin\MailOptinConnect\Connect as MailOptinConnect;

class ConnectionsRepository
{
    const OPTIN_CAMPAIGN_TYPE = 'optin_campaign';
    const EMAIL_CAMPAIGN_TYPE = 'email_campaign';

    /**
     * List of connections available.
     *
     * @param string $customizer_type the customizer calling this function.
     *
     * @return mixed
     */
    public static function get_connections($customizer_type = self::OPTIN_CAMPAIGN_TYPE)
    {
        // hooked array must be a key/label pair eg $arg['sendy'] = 'Sendy'
        $connections = apply_filters('mailoptin_registered_connections', array('' => __('Select...', 'mailoptin')));

        foreach ($connections as $className => $label) {
            $connection_class = "MailOptin\\$className\\Connect";


            /** remove unconnected connections.  eg if an api key is missing or oauth authorization missing */
            if (class_exists($connection_class) && method_exists($connection_class, 'is_connected') && self::is_connected($connection_class) === false) {
                unset($connections[$className]);
            }

            if (class_exists($connection_class) && method_exists($connection_class, 'features_support')) {
                if ($customizer_type == 'optin_campaign') {
                    if ( ! in_array('optin_campaign', $connection_class::features_support())) {
                        unset($connections[$className]);
                    }
                }

                if ($customizer_type == 'email_campaign') {
                    if ( ! in_array('email_campaign', $connection_class::features_support())) {
                        unset($connections[$className]);
                    }
                }
            }
        }

        // Remove all ESP in email campaign customizer in lite.
        if ( ! apply_filters('mailoptin_enable_email_customizer_connections', false) && $customizer_type == 'email_campaign') {
            foreach ($connections as $key => $value) {
                if ($key == '') {
                    continue;
                }
                if ( ! in_array($key, ['RegisteredUsersConnect', MailOptinConnect::$connectionName], true)) {
                    unset($connections[$key]);
                }
            }
        }

        return $connections;
    }

    /**
     * One page can list the connections many times. Working ones remember that they are, but each
     * check of one that doesn't answer waits for its service again.
     *
     * @param string $connection_class
     *
     * @return mixed
     */
    protected static function is_connected($connection_class)
    {
        static $checked = [];

        $key = $connection_class . md5(serialize([$_POST['mailoptin_connections'] ?? '', get_option(MAILOPTIN_CONNECTIONS_DB_OPTION_NAME)]));

        if ( ! array_key_exists($key, $checked)) $checked[$key] = $connection_class::is_connected();

        return $checked[$key];
    }

    /**
     * Get the array of email list belonging to a connection/email provider.
     *
     * @param string $connection connection/email-provider email list to fetch.
     *
     * @return array
     */
    public static function connection_email_list($connection = '')
    {
        if (empty($connection) || $connection == 'RegisteredUsersConnect') {
            return array();
        }

        $cache_key = 'mo_connection_email_list_' . $connection;

        $email_list = get_transient($cache_key);

        if (empty($email_list)) {

            $connectInstance = ConnectionFactory::make($connection);

            $email_list = [];

            if(is_object($connectInstance)) {
                $email_list = (array)$connectInstance->get_email_list();
            }

            set_transient($cache_key, $email_list, MINUTE_IN_SECONDS);
        }

        return apply_filters('mo_connection_email_list', $email_list, $connection);
    }
}
