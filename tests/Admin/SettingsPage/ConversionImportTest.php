<?php

namespace MailOptin\Tests\Core\Admin\SettingsPage;

use MailOptin\Core\Admin\SettingsPage\ConversionImport;
use WP_UnitTestCase;
use function MailOptin\Core\protect_folder;

class ConversionImportTest extends WP_UnitTestCase
{
    public function test_only_csv_and_text_files_are_accepted()
    {
        $file = wp_tempnam('leads');

        foreach (['leads.php', 'leads.csv.html', 'leads', ''] as $name) {
            $message = ConversionImport::get_instance()->process_upload(['name' => $name, 'type' => 'text/csv', 'tmp_name' => $file]);

            $this->assertStringContainsString('not a csv file', $message, $name);
        }

        $this->assertFalse(get_option('mo_conversion_csv_path'));

        unlink($file);
    }

    public function test_protected_folder_is_closed_to_the_web()
    {
        $folder = get_temp_dir() . 'mo-protected-' . wp_generate_password(8, false);

        protect_folder($folder);

        $this->assertStringContainsString('denied', file_get_contents($folder . '/.htaccess'));
        $this->assertFileExists($folder . '/index.php');

        $this->rmdir($folder);
        rmdir($folder);
    }
}
