<?php

namespace MailOptin\Tests\Core\Audience;

use MailOptin\Core\Audience\SubscriberImport as Import;
use MailOptin\Core\Repositories\CustomFieldsRepository as Fields;
use MailOptin\Core\Repositories\SubscribersRepository as Subscribers;

/**
 * Importing into custom fields, a premium feature. Each test runs in its own process because the
 * premium constant can't be undefined afterwards.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class SubscriberImportPremiumTest extends SubscriberImportTest
{
    public function set_up()
    {
        if ( ! defined('MAILOPTIN_DETACH_LIBSODIUM')) define('MAILOPTIN_DETACH_LIBSODIUM', true);
        if ( ! defined('MAILOPTIN_DETACH_LIBPRODIUM')) define('MAILOPTIN_DETACH_LIBPRODIUM', true);

        parent::set_up();
    }

    public function test_custom_field_columns_are_not_imported_without_premium()
    {
        $this->assertTrue(Import::can_import_fields());
    }

    public function test_imports_custom_fields_and_notes_invalid_values()
    {
        Subscribers::create(['email' => 'old@example.com', 'status' => 'subscribed']);
        $company = Fields::create(['type' => 'text', 'label' => 'Company']);
        $orders  = Fields::create(['type' => 'number', 'label' => 'Orders placed', 'merge_key' => 'orders']);
        Fields::set_values(Subscribers::get_by_email('old@example.com')['id'], [$company => 'Kept Ltd']);

        $job = $this->job("Email,Company,orders\nnew@example.com,Acme,seven\nold@example.com,Spoofed,3\n");
        $this->assertSame([0 => 'email', 1 => 'field:' . $company, 2 => 'field:' . $orders], $job['mapping']);

        Import::start($job['id'], ['mapping' => $job['mapping'], 'lists' => [$this->news], 'permission' => 'subscribed']);
        $job = Import::run_batch($job['id']);

        $this->assertSame(['company' => 'Acme', 'orders' => ''], Fields::merge_values(Subscribers::get_by_email('new@example.com')['id']));
        $this->assertSame(['company' => 'Kept Ltd', 'orders' => '3'], Fields::merge_values(Subscribers::get_by_email('old@example.com')['id']));
        $this->assertSame(1, $job['counts'][Import::PROBLEM_NOTE]);
        $this->assertStringContainsString('Orders placed must be a number', $job['problems'][0]['message']);
        $this->assertSame(2, $job['counts']['added'] + $job['counts']['updated']);
    }

    public function test_dates_are_read_in_the_order_the_file_uses()
    {
        $field = Fields::create(['type' => 'date', 'label' => 'Birthday']);
        $read  = function ($dates) use ($field) {
            $csv = "Email,Birthday\n";
            foreach ($dates as $i => $date) $csv .= "p$i@example.com,$date\n";
            $job = $this->run_import($csv, ['existing' => Import::EXISTING_REPLACE]);

            return array_map(function ($i) use ($field) {
                return Fields::get_values(Subscribers::get_by_email("p$i@example.com")['id'])[$field]['value_text'] ?? '';
            }, array_keys($dates));
        };

        update_option('date_format', 'F j, Y');
        $this->assertSame(['2024-04-03', '2024-05-13', '1985-12-31'], $read(['03/04/2024', '13/05/2024', '31/12/85']), 'A 13th month settles it for the column.');
        $this->assertSame(['2024-03-04', '2024-05-13'], $read(['03/04/2024', '05/13/2024']));
        $this->assertSame(['2024-03-04'], $read(['03/04/2024']));

        update_option('date_format', 'd/m/Y');
        $this->assertSame(['2024-04-03', '2024-05-06'], $read(['03/04/2024', '2024-05-06']), 'Nothing in the file settles it: the site\'s format.');
        $this->assertSame(['2024-03-04', '2024-05-13'], $read(['03/04/2024', '05/13/2024']));
    }
}
