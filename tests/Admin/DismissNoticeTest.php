<?php

namespace MailOptin\Tests\Core\Admin;

use MailOptin\Core\Repositories\StateRepository;

/** Closing the Customizer's reminders. */
class DismissNoticeTest extends \WP_Ajax_UnitTestCase
{
    protected function dismiss($notification, $nonce = null)
    {
        $_POST = ['notification' => $notification, 'optin_id' => '7', 'security' => $nonce ?? wp_create_nonce('mailoptin-dismiss-toastr')];

        try {
            $this->_handleAjax('mailoptin_dismiss_toastr_notifications');
        } catch (\WPAjaxDieStopException $e) {
        } catch (\WPAjaxDieContinueException $e) {
        }

        return (new StateRepository())->getAll();
    }

    public function set_up()
    {
        parent::set_up();
        // WordPress's own actions there ask wordpress.org about updates.
        remove_all_actions('admin_init');
        delete_option('mo_state_repository');
        if ( ! has_action('wp_ajax_mailoptin_dismiss_toastr_notifications')) \MailOptin\Core\AjaxHandler::get_instance();
    }

    public function test_kept_for_someone_who_manages_mailoptin()
    {
        $this->_setRole('administrator');
        $this->assertSame(['optinNotActive' => 7], $this->dismiss('optinNotActive'));
    }

    public function test_needs_the_customizers_nonce()
    {
        $this->_setRole('administrator');
        $this->assertSame([], $this->dismiss('optinNotActive', 'wrong'));
    }
}
