<?php

namespace MailOptin\Tests\Core\Admin;

use WP_UnitTestCase;

class AdminFixesTest extends WP_UnitTestCase
{
    public function set_up()
    {
        parent::set_up();

        \MailOptin\Core\Base::get_instance()->register_metadata_table();

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
    }

    public function test_a_choice_with_the_value_0_is_shown_as_chosen()
    {
        $args = ['label' => 'Keep activity for', 'options' => ['365' => '1 year', '0' => 'Forever'], 'value' => '365'];
        $api  = \W3Guy\Custom_Settings_Page_Api::instance();

        $chosen = function ($saved) use ($api, $args) {
            preg_match('/value="([^"]*)"\s+selected/', $api->_select($saved, 'days', $args), $m);

            return str_replace("'", '', $m[1] ?? '');
        };

        $this->assertSame('0', $chosen(['days' => '0']));
        $this->assertSame('365', $chosen([]));
        $this->assertSame('365', $chosen(['days' => 'removed']));
    }

    public function test_the_unsubscribe_page_reads_well_for_one_list_and_for_all()
    {
        $id   = \MailOptin\Core\Repositories\SubscribersRepository::create(['email' => 'maya@example.org', 'status' => 'subscribed']);
        $list = \MailOptin\Core\Repositories\ListsRepository::create(['name' => 'Garden & more']);
        $page = function ($list_id, $method) use ($id) {
            $subscriber = \MailOptin\Core\Repositories\SubscribersRepository::get($id);
            parse_str(wp_parse_url(\MailOptin\Core\Audience\Tokens::unsubscribe_url($subscriber, $list_id), PHP_URL_QUERY), $_GET);
            $_REQUEST                  = $_GET;
            $_SERVER['REQUEST_METHOD'] = $method;

            try {
                \MailOptin\Core\Audience\PublicEndpoints::get_instance()->unsubscribe();
            } catch (\WPDieException $e) {
                return wp_strip_all_tags($e->getMessage());
            } finally {
                $_GET                      = $_REQUEST = [];
                $_SERVER['REQUEST_METHOD'] = 'GET';
            }
        };

        $this->assertStringContainsString(' from all our emails.', $page(0, 'GET'));
        $this->assertStringContainsString(' from Garden &amp; more.', $page($list, 'GET'));
        $this->assertStringContainsString(' will no longer receive emails from Garden &amp; more.', $page($list, 'POST'));
        $this->assertStringContainsString(' will no longer receive our emails.', $page(0, 'POST'));
    }

    public function test_the_submissions_export_has_a_heading_per_column_and_no_formulas()
    {
        $handle = fopen('php://memory', 'w+');
        \MailOptin\Core\Admin\SettingsPage\ConversionExport::write($handle, [[
            'id' => '1', 'optin_id' => '0', 'optin_type' => '', 'name' => '=1+1', 'email' => 'maya@example.org', 'custom_fields' => '{"City":"Lagos"}', 'user_agent' => '',
            'conversion_page' => 'https://example.org/a', 'referrer' => '', 'date_added' => '2026-12-01 10:00:00', 'meta_data' => '{"ip_address":"203.0.113.9"}'
        ]]);
        rewind($handle);
        $row = fgetcsv($handle, 0, ',', '"', '');

        $this->assertCount(9, $row);
        $this->assertSame(["'=1+1", 'maya@example.org', '{"City":"Lagos"}'], array_slice($row, 1, 3));
        $this->assertSame('203.0.113.9', $row[8]);
    }

    public function test_the_submissions_import_leaves_out_rows_without_an_email_address()
    {
        $path = get_temp_dir() . 'mo-import-' . wp_generate_password(6, false) . '.csv';
        file_put_contents($path, "Name,Email\nMaya,not an address\n,\n");
        update_option('mo_conversion_csv_path', $path);

        $result = \MailOptin\Core\Admin\SettingsPage\ConversionImport::get_instance()->import(['name' => 'Name', 'email' => 'Email']);

        $this->assertStringContainsString('Nothing was imported', $result);
        $this->assertFileExists($path, 'Another column can be matched.');
        unlink($path);
    }


    /** @return array[] the rows the import adds from a file, by name */
    protected function import_submissions($csv)
    {
        global $wpdb;

        $table   = $wpdb->prefix . \MailOptin\Core\Core::conversions_table_name;
        $columns = $wpdb->get_col("SHOW COLUMNS FROM $table");
        if ( ! in_array('custom_fields', $columns, true)) \MailOptin\Core\DBUpdates::get_instance()->update_routine_9();
        if ( ! in_array('meta_data', $columns, true)) \MailOptin\Core\DBUpdates::get_instance()->update_routine_15();
        $wpdb->query("DELETE FROM $table");

        $path = get_temp_dir() . 'mo-import-' . wp_generate_password(6, false) . '.csv';
        file_put_contents($path, "Campaign,Name,Email,Fields,Agent,Page,Referrer,Date,IP\n" . $csv);
        update_option('mo_conversion_csv_path', $path);

        $import = \MailOptin\Core\Admin\SettingsPage\ConversionImport::get_instance();
        $this->assertSame('Fields', $import->read_csv_headers()[3]);

        // It ends by leading to the last step.
        ob_start();
        $import->import(['name' => 'Name', 'email' => 'Email', 'custom_fields' => 'Fields', 'user_agent' => 'Agent', 'conversion_page' => 'Page', 'referrer' => 'Referrer', 'date_added' => 'Date']);
        $this->assertStringContainsString('step=3', ob_get_clean());

        return $wpdb->get_results("SELECT name, email, custom_fields, user_agent, conversion_page, referrer FROM $table ORDER BY id", 'ARRAY_A');
    }

    /** What people type, as rows of the conversions table. */
    protected function typed_submissions()
    {
        $rows = [];

        foreach (['She said "hi" to me, twice', 'the "best"', '"', 'C:\\garden\\', '10"', 'both \\"', "one\ntwo", 'plain'] as $i => $answer) {
            $rows[] = [
                'id' => (string)($i + 1), 'optin_id' => '0', 'optin_type' => '', 'name' => 7 === $i ? '=1+1' : 'Maya "M", ' . $i, 'email' => "maya$i@example.org",
                'custom_fields' => wp_json_encode(['note' => $answer, 'size' => 'M']), 'user_agent' => 'Mozilla', 'conversion_page' => 'https://example.org/a', 'referrer' => '',
                'date_added' => '2026-12-01 10:00:00', 'meta_data' => '{"ip_address":"203.0.113.9"}'
            ];
        }

        return $rows;
    }

    public function test_the_submissions_import_reads_our_export_back_as_it_was()
    {
        $rows   = $this->typed_submissions();
        $handle = fopen('php://memory', 'w+');
        \MailOptin\Core\Admin\SettingsPage\ConversionExport::write($handle, $rows);
        rewind($handle);

        $want = array_map(function ($row) { return array_intersect_key($row, array_flip(['name', 'email', 'custom_fields', 'user_agent', 'conversion_page', 'referrer'])); }, $rows);
        $this->assertSame($want, $this->import_submissions(stream_get_contents($handle)));
    }

    public function test_the_submissions_import_still_reads_the_export_of_earlier_versions()
    {
        // Those wrote \" as it is.
        foreach ([0, 1, 2, 4, 6] as $i) {
            $row    = $this->typed_submissions()[$i];
            $handle = fopen('php://memory', 'w+');
            fputcsv($handle, ['', $row['name'], $row['email'], $row['custom_fields'], $row['user_agent'], $row['conversion_page'], '', $row['date_added'], $row['meta_data']], ',', '"', '\\');
            rewind($handle);

            $saved = $this->import_submissions(stream_get_contents($handle));
            $this->assertSame([$row['name'], $row['custom_fields'], 'Mozilla'], [$saved[0]['name'], $saved[0]['custom_fields'], $saved[0]['user_agent']]);
        }
    }
}
