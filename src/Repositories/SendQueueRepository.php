<?php

namespace MailOptin\Core\Repositories;

use MailOptin\Core\Core;

/**
 * One row per recipient per campaign log. All datetimes are UTC.
 *
 * Row lifecycle: pending -> claimed -> sending -> sent | failed | skipped.
 * A failed send that can be retried goes back to pending with a later next_attempt_at.
 */
class SendQueueRepository extends AbstractRepository
{
    const STATUS_PENDING = 'pending';
    const STATUS_CLAIMED = 'claimed';
    const STATUS_SENDING = 'sending';
    const STATUS_SENT = 'sent';
    const STATUS_FAILED = 'failed';
    const STATUS_SKIPPED = 'skipped';

    const INSERT_BATCH_SIZE = 500;

    // Marks a row whose send was interrupted part way. It may have gone out, so it is never retried.
    const ATTEMPTS_INTERRUPTED = 9999;

    public static function table()
    {
        return self::wpdb()->prefix . Core::send_queue_table_name;
    }

    public static function get($id)
    {
        $table = self::table();

        return self::wpdb()->get_row(self::wpdb()->prepare("SELECT * FROM $table WHERE id = %d", $id), 'ARRAY_A');
    }

    public static function now($offset_seconds = 0)
    {
        return gmdate('Y-m-d H:i:s', time() + $offset_seconds);
    }

    /**
     * Add recipients to a campaign's queue. An email already queued for the campaign is ignored.
     *
     * @param int $campaign_log_id
     * @param int $email_campaign_id
     * @param array $recipients each ['email' => string, 'recipient_type' => string, 'recipient_id' => int]
     *
     * @return int number of rows added
     */
    public static function enqueue($campaign_log_id, $email_campaign_id, $recipients)
    {
        $table = self::table();
        $now   = self::now();
        $added = 0;

        $rows = [];
        foreach ($recipients as $recipient) {
            $email = strtolower(trim($recipient['email'] ?? ''));
            if ( ! is_email($email)) continue;

            $rows[] = self::wpdb()->prepare(
                '(%d, %d, %s, %s, %d, %s, %s)',
                $campaign_log_id,
                $email_campaign_id,
                $email,
                $recipient['recipient_type'] ?? 'subscriber',
                absint($recipient['recipient_id'] ?? 0),
                self::STATUS_PENDING,
                $now
            );
        }

        foreach (array_chunk($rows, self::INSERT_BATCH_SIZE) as $chunk) {
            $added += (int)self::wpdb()->query(
                "INSERT IGNORE INTO $table (campaign_log_id, email_campaign_id, email, recipient_type, recipient_id, status, next_attempt_at) VALUES " . implode(',', $chunk)
            );
        }

        return $added;
    }

    /**
     * Atomically reserve up to $limit ready rows for one worker, then return them.
     *
     * @param int $campaign_log_id
     * @param string $worker_id
     * @param int $limit
     * @param int $lease_seconds how long the claim is held before another worker may recover it
     *
     * @return array
     */
    public static function claim($campaign_log_id, $worker_id, $limit, $lease_seconds)
    {
        $table = self::table();

        self::release_expired($campaign_log_id);

        // Two small steps rather than one UPDATE ... ORDER BY id LIMIT: MySQL runs that as a read of
        // every pending row of every campaign plus a sort, and locks each row it reads. Here a plain
        // read walks the (campaign_log_id, status, id) key for the first $limit ready rows, and the
        // UPDATE locks only those, re-checking they are still pending so two workers never both take
        // one. A worker that lost every row to another tries the next ones.
        for ($attempt = 0; $attempt < 5; $attempt++) {

            $now = self::now();

            $ids = array_map('intval', (array)self::wpdb()->get_col(
                self::wpdb()->prepare(
                    "SELECT id FROM $table WHERE campaign_log_id = %d AND status = %s AND next_attempt_at <= %s ORDER BY id LIMIT %d",
                    $campaign_log_id,
                    self::STATUS_PENDING,
                    $now,
                    $limit
                )
            ));

            if (empty($ids)) break;

            $claimed = (int)self::wpdb()->query(
                self::wpdb()->prepare(
                    "UPDATE $table SET status = %s, claimed_by = %s, claimed_until = %s
                    WHERE id IN (" . implode(',', $ids) . ") AND campaign_log_id = %d AND status = %s AND next_attempt_at <= %s",
                    self::STATUS_CLAIMED,
                    $worker_id,
                    self::now($lease_seconds),
                    $campaign_log_id,
                    self::STATUS_PENDING,
                    $now
                )
            );

            if ($claimed > 0) break;
        }

        return self::wpdb()->get_results(
            self::wpdb()->prepare(
                "SELECT * FROM $table WHERE campaign_log_id = %d AND status = %s AND claimed_by = %s ORDER BY id",
                $campaign_log_id,
                self::STATUS_CLAIMED,
                $worker_id
            ),
            'ARRAY_A'
        );
    }

    /**
     * Recover rows whose worker died. Rows that were never started go back to pending.
     * Rows that were mid-send are failed, not retried, because the email may already have gone out.
     *
     * @param int $campaign_log_id
     */
    public static function release_expired($campaign_log_id)
    {
        $table = self::table();
        $now   = self::now();

        self::wpdb()->query(
            self::wpdb()->prepare(
                "UPDATE $table SET status = %s, claimed_by = '', claimed_until = NULL
                WHERE campaign_log_id = %d AND status = %s AND claimed_until < %s",
                self::STATUS_PENDING,
                $campaign_log_id,
                self::STATUS_CLAIMED,
                $now
            )
        );

        self::wpdb()->query(
            self::wpdb()->prepare(
                "UPDATE $table SET status = %s, claimed_by = '', claimed_until = NULL, attempts = %d, error = %s
                WHERE campaign_log_id = %d AND status = %s AND claimed_until < %s",
                self::STATUS_FAILED,
                self::ATTEMPTS_INTERRUPTED,
                __('Sending stopped before it finished. Not retried, to avoid sending this email twice.', 'mailoptin'),
                $campaign_log_id,
                self::STATUS_SENDING,
                $now
            )
        );
    }

    /**
     * @param int $id
     * @param string $worker_id
     *
     * @return bool false when the row is no longer claimed by this worker.
     */
    public static function mark_sending($id, $worker_id)
    {
        $table = self::table();

        return 1 === (int)self::wpdb()->query(
                self::wpdb()->prepare(
                    "UPDATE $table SET status = %s, attempts = attempts + 1 WHERE id = %d AND status = %s AND claimed_by = %s",
                    self::STATUS_SENDING,
                    $id,
                    self::STATUS_CLAIMED,
                    $worker_id
                )
            );
    }

    /**
     * Hand an unstarted claimed row back to the pending pool.
     */
    public static function release($id, $worker_id)
    {
        $table = self::table();

        return (bool)self::wpdb()->query(
            self::wpdb()->prepare(
                "UPDATE $table SET status = %s, claimed_by = '', claimed_until = NULL WHERE id = %d AND status = %s AND claimed_by = %s",
                self::STATUS_PENDING,
                $id,
                self::STATUS_CLAIMED,
                $worker_id
            )
        );
    }

    /**
     * Hand a claimed row back to the pending pool until $retry_at, with why it waits, before any attempt
     * to send it: for an email that can't go now but mustn't be lost.
     */
    public static function defer($id, $worker_id, $retry_at, $reason)
    {
        $table = self::table();

        return (bool)self::wpdb()->query(
            self::wpdb()->prepare(
                "UPDATE $table SET status = %s, claimed_by = '', claimed_until = NULL, next_attempt_at = %s, error = %s WHERE id = %d AND status = %s AND claimed_by = %s",
                self::STATUS_PENDING,
                $retry_at,
                $reason,
                $id,
                self::STATUS_CLAIMED,
                $worker_id
            )
        );
    }

    /**
     * Put a row being sent back in the pending pool without counting the attempt, for a failure that
     * wasn't this email's fault, such as the sending service refusing the credentials.
     */
    public static function requeue($id, $error, $retry_at)
    {
        $table = self::table();

        return (bool)self::wpdb()->query(
            self::wpdb()->prepare(
                "UPDATE $table SET status = %s, claimed_by = '', claimed_until = NULL, attempts = GREATEST(attempts - 1, 0), next_attempt_at = %s, error = %s WHERE id = %d AND status = %s",
                self::STATUS_PENDING,
                $retry_at,
                $error,
                $id,
                self::STATUS_SENDING
            )
        );
    }

    /**
     * Make the emails a stop put back (with this error) ready now, after sending started again.
     *
     * @return int how many
     */
    public static function release_waiting($error)
    {
        $table = self::table();
        $now   = self::now();

        return (int)self::wpdb()->query(
            self::wpdb()->prepare("UPDATE $table SET next_attempt_at = %s WHERE status = %s AND next_attempt_at > %s AND error = %s", $now, self::STATUS_PENDING, $now, $error)
        );
    }

    public static function mark_sent($id)
    {
        return self::finish($id, self::STATUS_SENT, null, self::now());
    }

    public static function mark_skipped($id, $reason)
    {
        return self::finish($id, self::STATUS_SKIPPED, $reason);
    }

    /**
     * @param int $id
     * @param string $error
     * @param string|null $retry_at UTC datetime to retry at, or null to fail permanently.
     *
     * @return bool
     */
    public static function mark_failed($id, $error, $retry_at = null)
    {
        if (is_null($retry_at)) {
            return self::finish($id, self::STATUS_FAILED, $error);
        }

        return false !== self::wpdb()->update(
                self::table(),
                [
                    'status'          => self::STATUS_PENDING,
                    'claimed_by'      => '',
                    'claimed_until'   => null,
                    'next_attempt_at' => $retry_at,
                    'error'           => $error,
                ],
                ['id' => $id]
            );
    }

    protected static function finish($id, $status, $error = null, $sent_at = null)
    {
        return false !== self::wpdb()->update(
                self::table(),
                [
                    'status'        => $status,
                    'claimed_by'    => '',
                    'claimed_until' => null,
                    'sent_at'       => $sent_at,
                    'error'         => $error,
                ],
                ['id' => $id]
            );
    }

    /**
     * Put a campaign's failed rows back in the queue, for the Campaign Log "Resend" action.
     * Rows already sent, and rows whose send was interrupted part way, are left alone, so nobody gets the email twice.
     *
     * @return int rows requeued
     */
    public static function retry_failed($campaign_log_id)
    {
        $table = self::table();

        return (int)self::wpdb()->query(
            self::wpdb()->prepare(
                "UPDATE $table SET status = %s, attempts = 0, next_attempt_at = %s, error = NULL WHERE campaign_log_id = %d AND status = %s AND attempts <> %d",
                self::STATUS_PENDING,
                self::now(),
                $campaign_log_id,
                self::STATUS_FAILED,
                self::ATTEMPTS_INTERRUPTED
            )
        );
    }

    /**
     * Cancel a recipient's unsent email in one campaign, for example after they unsubscribe mid-send.
     * A row another worker is sending right now is left alone.
     */
    public static function skip_unsent($campaign_log_id, $email, $reason)
    {
        $table = self::table();

        return (bool)self::wpdb()->query(
            self::wpdb()->prepare(
                "UPDATE $table SET status = %s, claimed_by = '', claimed_until = NULL, error = %s
                WHERE campaign_log_id = %d AND email = %s AND status IN (%s, %s)",
                self::STATUS_SKIPPED,
                $reason,
                $campaign_log_id,
                strtolower(trim($email)),
                self::STATUS_PENDING,
                self::STATUS_CLAIMED
            )
        );
    }

    /**
     * @param int $campaign_log_id
     *
     * @return array status => count, with every status present.
     */
    public static function counts($campaign_log_id)
    {
        $table = self::table();

        $counts = array_fill_keys([
            self::STATUS_PENDING,
            self::STATUS_CLAIMED,
            self::STATUS_SENDING,
            self::STATUS_SENT,
            self::STATUS_FAILED,
            self::STATUS_SKIPPED
        ], 0);

        $rows = self::wpdb()->get_results(
            self::wpdb()->prepare("SELECT status, COUNT(*) AS total FROM $table WHERE campaign_log_id = %d GROUP BY status", $campaign_log_id),
            'ARRAY_A'
        );

        foreach ($rows as $row) {
            $counts[$row['status']] = (int)$row['total'];
        }

        // Rows deleted after the retention period still count.
        if (CampaignActivityRepository::is_ready()) {
            foreach (self::wpdb()->get_results(self::wpdb()->prepare(
                'SELECT metric, value FROM ' . CampaignActivityRepository::stats_table() . ' WHERE campaign_log_id = %d AND metric IN (%s, %s)',
                $campaign_log_id, self::METRIC_PRUNED_SENT, self::METRIC_PRUNED_SKIPPED
            ), 'ARRAY_A') as $row) {
                $counts[self::METRIC_PRUNED_SENT === $row['metric'] ? self::STATUS_SENT : self::STATUS_SKIPPED] += (int)$row['value'];
            }
        }

        return $counts;
    }

    // Campaign totals (campaign_stats) of sent and skipped rows deleted by prune_finished().
    const METRIC_PRUNED_SENT = 'queue_pruned_sent';
    const METRIC_PRUNED_SKIPPED = 'queue_pruned_skipped';

    /**
     * Delete sent and skipped rows older than $before_utc, in batches, keeping what the engagement
     * filters still read: sends of campaigns that are tracked, still have their opens and clicks,
     * and aren't welcome emails. Those count towards "didn't open" and "never engaged" for as long
     * as the campaign's activity is kept, so they go once the campaign's activity is pruned. Welcome
     * emails' sends older than the retention period are already ignored (see
     * CampaignActivityRepository::kept_sends_sql()). The numbers deleted are added to the
     * campaign's totals, so counts() and the reports built on it don't change.
     *
     * @param string $before_utc
     * @param int $batches
     * @param int $batch_size
     *
     * @return int rows deleted
     */
    public static function prune_finished($before_utc, $batches = 40, $batch_size = 5000)
    {
        if ( ! CampaignActivityRepository::is_ready()) return 0;

        $wpdb    = self::wpdb();
        $table   = self::table();
        $stats   = CampaignActivityRepository::stats_table();
        $ongoing = $wpdb->prepare('SELECT m.campaign_log_id FROM ' . $wpdb->prefix . Core::campaign_log_meta_table_name . ' m WHERE m.meta_key = %s', 'mo_welcome_list_id');
        $deleted = 0;

        $sql = $wpdb->prepare(
            "SELECT id, campaign_log_id, status FROM $table WHERE (
                (status = %s AND sent_at < %s AND (
                    campaign_log_id IN (SELECT p.campaign_log_id FROM $stats p WHERE p.metric = %s)
                    OR campaign_log_id IN ($ongoing)
                    OR campaign_log_id NOT IN (SELECT t.campaign_log_id FROM $stats t WHERE t.metric IN (%s, %s))
                ))
                OR (status = %s AND COALESCE(sent_at, next_attempt_at) < %s)
            ) LIMIT %d",
            self::STATUS_SENT,
            $before_utc,
            CampaignActivityRepository::METRIC_PRUNED,
            CampaignActivityRepository::METRIC_OPEN_TRACKED,
            CampaignActivityRepository::METRIC_CLICK_TRACKED,
            self::STATUS_SKIPPED,
            $before_utc,
            $batch_size
        );

        for ($i = 0; $i < $batches; $i++) {
            $rows = $wpdb->get_results($sql, 'ARRAY_A');

            if (empty($rows)) break;

            $totals = [];
            foreach ($rows as $row) {
                $metric = self::STATUS_SENT === $row['status'] ? self::METRIC_PRUNED_SENT : self::METRIC_PRUNED_SKIPPED;
                $totals[(int)$row['campaign_log_id']][$metric] = ($totals[(int)$row['campaign_log_id']][$metric] ?? 0) + 1;
            }

            $removed = (int)$wpdb->query("DELETE FROM $table WHERE id IN (" . implode(',', array_map('absint', wp_list_pluck($rows, 'id'))) . ')');

            foreach ($totals as $campaign_log_id => $metrics) {
                foreach ($metrics as $metric => $count) {
                    $wpdb->query($wpdb->prepare(
                        "INSERT INTO $stats (campaign_log_id, metric, value) VALUES (%d, %s, %d) ON DUPLICATE KEY UPDATE value = value + VALUES(value)",
                        $campaign_log_id, $metric, $count
                    ));
                }
            }

            $deleted += $removed;

            if (count($rows) < $batch_size) break;
        }

        return $deleted;
    }

    /**
     * When a campaign's first email went out (UTC); '' when that isn't known.
     */
    public static function first_sent_at($campaign_log_id)
    {
        $table = self::table();

        return (string)self::wpdb()->get_var(self::wpdb()->prepare("SELECT MIN(sent_at) FROM $table WHERE campaign_log_id = %d", $campaign_log_id));
    }

    public static function has_unfinished($campaign_log_id)
    {
        $table = self::table();

        return (bool)self::wpdb()->get_var(
            self::wpdb()->prepare(
                "SELECT 1 FROM $table WHERE campaign_log_id = %d AND status IN (%s, %s, %s) LIMIT 1",
                $campaign_log_id,
                self::STATUS_PENDING,
                self::STATUS_CLAIMED,
                self::STATUS_SENDING
            )
        );
    }

    public static function has_ready($campaign_log_id)
    {
        $table = self::table();

        return (bool)self::wpdb()->get_var(
            self::wpdb()->prepare(
                "SELECT 1 FROM $table WHERE campaign_log_id = %d AND status = %s AND next_attempt_at <= %s LIMIT 1",
                $campaign_log_id,
                self::STATUS_PENDING,
                self::now()
            )
        );
    }

    /**
     * Emails sent across all campaigns since a UTC datetime. Used for the hourly sending limit.
     */
    public static function sent_since($datetime)
    {
        $table = self::table();

        return (int)self::wpdb()->get_var(
            self::wpdb()->prepare("SELECT COUNT(*) FROM $table WHERE status = %s AND sent_at >= %s", self::STATUS_SENT, $datetime)
        );
    }

    /**
     * @return int[] campaign log IDs that still have rows to send.
     */
    public static function campaigns_with_work()
    {
        $table = self::table();

        return array_map('absint', self::wpdb()->get_col(
            self::wpdb()->prepare(
                "SELECT DISTINCT campaign_log_id FROM $table WHERE status IN (%s, %s, %s)",
                self::STATUS_PENDING,
                self::STATUS_CLAIMED,
                self::STATUS_SENDING
            )
        ));
    }

    public static function delete_campaign($campaign_log_id)
    {
        return self::wpdb()->delete(self::table(), ['campaign_log_id' => $campaign_log_id], ['%d']);
    }
}
