<?php

namespace MailOptin\Core\Admin\SettingsPage;


use MailOptin\Core\Audience\SubscriberExport;
use MailOptin\Core\Repositories\OptinCampaignsRepository;
use MailOptin\Core\Repositories\OptinConversionsRepository;

class ConversionExport
{
    const BATCH = 1000;

    /**
     * Call to export all leads.
     */
    public function all()
    {
        $this->download(function ($handle) {
            $page = 1;

            // In parts: all of a large site's submissions at once don't fit in memory.
            do {
                $data = (array)OptinConversionsRepository::get_conversions(self::BATCH, $page++);
                self::write($handle, $data);
            } while (count($data) === self::BATCH);
        });
    }

    public function selected_ids($conversions_ids)
    {
        if (empty($conversions_ids)) return;

        $this->do_export(
            OptinConversionsRepository::get_conversions_by_ids($conversions_ids)
        );
    }

    /**
     * Perform the actual csv export.
     *
     * @param array $data rows of the conversions table
     */
    public function do_export($data)
    {
        $this->download(function ($handle) use ($data) {
            self::write($handle, $data);
        });
    }

    protected function download($write)
    {
        // ensure no output buffer gets into the csv, and that it isn't kept in memory.
        while (ob_get_level() > 0 && ob_end_clean()) ;

        // A cut-off download would look complete.
        if (function_exists('set_time_limit')) @set_time_limit(0);

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="optin-conversions-' . date('m-d-Y') . '.csv"');

        $handle = fopen('php://output', 'w');

        fputcsv($handle, apply_filters('mailoptin_conversion_csv_headers', array(
            __('Campaign', 'mailoptin'),
            __('Subscriber Name', 'mailoptin'),
            __('Subscriber Email', 'mailoptin'),
            __('Custom Fields', 'mailoptin'),
            __('User Agent', 'mailoptin'),
            __('Conversion Page', 'mailoptin'),
            __('Referrer', 'mailoptin'),
            __('Date & Time', 'mailoptin'),
            __('IP Address', 'mailoptin')
        )), ',', '"', '');

        $write($handle);
        fclose($handle);

        exit;
    }

    /**
     * @param resource $handle
     * @param array $data rows of the conversions table
     */
    public static function write($handle, $data)
    {
        static $names = [];

        foreach ($data as $row) {
            $id = (int)$row['optin_id'];
            if ( ! isset($names[$id])) $names[$id] = (string)OptinCampaignsRepository::get_optin_campaign_name($id);

            $meta = json_decode((string)$row['meta_data'], true);

            // Visitors typed these: a spreadsheet mustn't run them as formulas.
            fputcsv($handle, array_map([SubscriberExport::class, 'safe_cell'], [
                $names[$id], $row['name'], $row['email'], $row['custom_fields'], $row['user_agent'], $row['conversion_page'], $row['referrer'], $row['date_added'], $meta['ip_address'] ?? ''
            ]), ',', '"', '');
        }
    }

    /**
     * @return ConversionExport|null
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