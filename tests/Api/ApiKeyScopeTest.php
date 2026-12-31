<?php

namespace MailOptin\Tests\Core\Api;

use MailOptin\Core\Api\ApiKeys;
use MailOptin\Core\DBUpdates;
use MailOptin\Core\Repositories\ListsRepository;
use MailOptin\Core\Repositories\SubscribersRepository as Subscribers;
use WP_UnitTestCase;

/**
 * A MailOptin API key only works on the Subscriber API's own routes, whatever the request's URL says.
 */
class ApiKeyScopeTest extends WP_UnitTestCase
{
    protected $admin;
    protected $read_key;
    protected $write_key;

    public function set_up()
    {
        parent::set_up();

        \MailOptin\Core\Base::get_instance()->register_metadata_table();
        DBUpdates::get_instance()->update_routine_7();
        DBUpdates::get_instance()->update_routine_17();
        DBUpdates::get_instance()->update_routine_20();
        update_option('mo_db_ver', DBUpdates::DB_VER);
        delete_option(ApiKeys::OPTION);
        add_filter('pre_http_request', function () {
            return ['response' => ['code' => 200], 'body' => ''];
        });

        $_SERVER['HTTPS']       = 'on';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';

        ListsRepository::create(['name' => 'Workshops', 'double_optin' => 0]);

        $this->admin     = self::factory()->user->create(['role' => 'administrator']);
        $this->read_key  = ApiKeys::create('Report', ApiKeys::ACCESS_READ, $this->admin)['key'];
        $this->write_key = ApiKeys::create('Zapier', ApiKeys::ACCESS_WRITE, $this->admin)['key'];

        wp_set_current_user(0);

        global $wp_rest_server;
        $wp_rest_server = new \WP_REST_Server();
        do_action('rest_api_init', $wp_rest_server);
    }

    public function tear_down()
    {
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['PATH_INFO'], $_POST['rest_route'], $_GET['rest_route']);
        $_SERVER['REQUEST_URI']    = '';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        global $wp_rest_server;
        $wp_rest_server = null;
        parent::tear_down();
    }

    /**
     * Who WordPress decides is asking, then what it does with the route it picked.
     */
    protected function attempt_user_creation($route)
    {
        wp_set_current_user(0);
        $user = (int)apply_filters('determine_current_user', false);
        wp_set_current_user($user);

        $request = new \WP_REST_Request('POST', $route);
        $request->set_header('Authorization', 'Bearer ' . $this->read_key);
        $request->set_body_params(['username' => 'intruder', 'email' => 'intruder@example.com', 'password' => 'x1!Long-pass', 'roles' => ['administrator']]);

        return [$user, rest_do_request($request)];
    }

    public function test_read_only_key_does_not_reach_core_routes_through_the_post_rest_route()
    {
        // The URL names the Subscriber API; WordPress routes by the body's rest_route.
        $_SERVER['REQUEST_URI']        = '/wp-json/mailoptin/v1/subscribers';
        $_SERVER['REQUEST_METHOD']     = 'POST';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->read_key;
        $_POST['rest_route']           = '/wp/v2/users';

        list($user, $response) = $this->attempt_user_creation($_POST['rest_route']);

        $this->assertSame(0, $user);
        $this->assertSame(401, $response->get_status());
        $this->assertFalse(get_user_by('login', 'intruder'));
    }

    public function test_read_only_key_does_not_reach_core_routes_through_path_info()
    {
        $_SERVER['REQUEST_URI']        = '/wp-admin/admin-ajax.php/wp-json/mailoptin/v1/subscribers';
        $_SERVER['PATH_INFO']          = '/wp-json/mailoptin/v1/subscribers';
        $_SERVER['REQUEST_METHOD']     = 'POST';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->read_key;

        list($user, $response) = $this->attempt_user_creation('/wp/v2/users');

        $this->assertSame(0, $user);
        $this->assertSame(401, $response->get_status());
        $this->assertFalse(get_user_by('login', 'intruder'));
        $this->assertFalse(current_user_can('list_users'));
    }

    public function test_keys_still_read_and_write_the_subscriber_api()
    {
        $_SERVER['REQUEST_URI']        = '/wp-json/mailoptin/v1/subscribers';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->write_key;
        wp_set_current_user((int)apply_filters('determine_current_user', false));

        $request = new \WP_REST_Request('POST', '/mailoptin/v1/subscribers');
        $request->set_header('Authorization', 'Bearer ' . $this->write_key);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode(['email' => 'kai@example.org', 'lists' => ['Workshops'], 'consent' => ['given' => true]]));
        $this->assertSame(201, rest_do_request($request)->get_status());
        $this->assertNotNull(Subscribers::get_by_email('kai@example.org'));

        // The permission check is what sets the key's user, for the request it approved.
        $this->assertSame($this->admin, get_current_user_id());

        wp_set_current_user(0);
        $request = new \WP_REST_Request('GET', '/mailoptin/v1/subscribers');
        $request->set_header('Authorization', 'Bearer ' . $this->read_key);
        $this->assertSame(200, rest_do_request($request)->get_status());

        wp_set_current_user(0);
        $request = new \WP_REST_Request('POST', '/mailoptin/v1/subscribers');
        $request->set_header('Authorization', 'Bearer ' . $this->read_key);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode(['email' => 'lee@example.org', 'lists' => ['Workshops'], 'consent' => ['given' => true]]));
        $this->assertSame(403, rest_do_request($request)->get_status());
        $this->assertNull(Subscribers::get_by_email('lee@example.org'));
    }
}
