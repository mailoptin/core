<?php

namespace MailOptin\Core\Admin\SettingsPage;


use League\Csv\Reader;
use MailOptin\Core\Audience\SubscriberImport;
use MailOptin\Core\Repositories\OptinConversionsRepository;
use function MailOptin\Core\moVar;
use function MailOptin\Core\protect_folder;

class ConversionImport
{
    private $conversion_data;

    public function __construct()
    {
        $this->conversion_data = 'mo_conversion_csv_path';
    }

    public function process_upload($file)
    {
        $file_temp_name = $file['tmp_name'];

        if (in_array(strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)), ['csv', 'txt'], true)) {

            // submissions are personal data: keep the file out of reach until it is imported and deleted.
            $target_dir = wp_get_upload_dir()['basedir'] . '/mailoptin-imports';

            protect_folder($target_dir);

            $new_file_path = $target_dir . '/' . wp_generate_password(40, false) . '.csv';

            // left over from an import that was never finished
            $previous_file = get_option($this->conversion_data);

            if ( ! empty($previous_file)) wp_delete_file($previous_file);

            if (is_uploaded_file($file_temp_name) && move_uploaded_file($file_temp_name, $new_file_path)) {
                //save csv
                if (update_option($this->conversion_data, $new_file_path)) {
                    \MailOptin\Core\do_admin_redirect(add_query_arg('step', '2', MAILOPTIN_LEAD_IMPORT_CSV_SETTINGS_PAGE));
                }

                return __('There was an error. Could not save the csv file path', 'mailoptin');
            }

            return __('CSV file could not be moved.', 'mailoptin');

        }

        return __('The uploaded file is not a csv file. Please try again.', 'mailoptin');
    }

    /**
     * @param $fields
     *
     * @return string|void
     */
    public function import($fields)
    {
        try {

            $file_path = get_option($this->conversion_data);

            $reader = self::reader($file_path);
            $reader->setHeaderOffset(0);
            $records = $reader->getRecords();

            $added   = 0;
            $skipped = 0;

            foreach ($records as $record) {

                // Without the apostrophe our export puts before what a spreadsheet would run as a formula.
                $record = array_map([SubscriberImport::class, 'clean_cell'], $record);

                if ( ! is_email(moVar($record, $fields['email'] ?? '', ''))) {
                    $skipped++;
                    continue;
                }

                $insert_data = [];

                foreach ($fields as $field_key => $field_value) {

                    switch ($field_key) {
                        case 'custom_fields':
                            $insert_data[$field_key] = moVar($record, $field_value, '[]');
                            break;
                        default:
                            $insert_data[$field_key] = moVar($record, $field_value, '');
                    }
                }

                //add fields to data before passing
                $insert_data['optin_campaign_id']   = 0; // since it's non mailoptin form, set it to zero.
                $insert_data['optin_campaign_type'] = esc_html__('CSV', 'mailoptin');

                OptinConversionsRepository::add($insert_data) ? $added++ : $skipped++;
            }

            if (0 === $added) return __('Nothing was imported: no row has an email address in the column you matched to Subscriber Email.', 'mailoptin');

            //remove the file path
            wp_delete_file($file_path);

            //delete the path saved in wp_options table
            delete_option($this->conversion_data);
            \MailOptin\Core\do_admin_redirect(add_query_arg(['step' => '3', 'mo_skipped' => $skipped], MAILOPTIN_LEAD_IMPORT_CSV_SETTINGS_PAGE));
        } catch (\Exception $e) {
            return $e->getMessage();
        }

        return __('There was an error importing leads into the leadbank', 'mailoptin');
    }

    /**
     * A quote inside a cell is doubled, as our export and spreadsheets write it. Exports of earlier versions
     * have \" for a quote in an answer: an odd number of quotes after a backslash, with the cell going on.
     */
    private static function reader($file_path)
    {
        $reader = Reader::createFromPath($file_path, 'r');
        $handle = fopen($file_path, 'r');
        $older  = false;

        while ( ! $older && false !== ($line = fgets($handle))) {
            $older = (bool)preg_match('/\\\\(?:"")*+"(?:(?![",\r\n]|$)|(?=,""[^",\r\n]))/', $line);
        }

        fclose($handle);

        return $older ? $reader : $reader->setEscape('');
    }

    public function read_csv_headers()
    {
        $file_path = get_option('mo_conversion_csv_path');

        if (empty($file_path)) {
            \MailOptin\Core\do_admin_redirect(MAILOPTIN_LEAD_IMPORT_CSV_SETTINGS_PAGE);
        }

        $reader = self::reader($file_path);

        //return the first row, usually the CSV header
        return $reader->fetchOne();
    }

    /**
     * @return ConversionImport|null
     *
     */
    public static function get_instance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new self();
        }

        return $instance;
    }
}