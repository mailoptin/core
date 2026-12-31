<?php

namespace MailOptin\Tests\Core\EmailCampaigns;

use Carbon\CarbonImmutable;
use MailOptin\Core\EmailCampaigns\PostsEmailDigest\PostsEmailDigest;
use WP_UnitTestCase;

/**
 * A posts digest is still sent when the hourly job runs late, as long as it's under two hours late.
 */
class DigestGraceTest extends WP_UnitTestCase
{
    public function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    /**
     * @dataProvider minutes_late
     */
    public function test_a_late_digest_is_sent_when_it_is_under_two_hours_late($minutes, $expected)
    {
        $slot = CarbonImmutable::parse('2026-12-29 10:00:00', 'UTC');

        CarbonImmutable::setTestNow($slot->addMinutes($minutes));

        $digest = (new \ReflectionClass(PostsEmailDigest::class))->newInstanceWithoutConstructor();

        $this->assertSame($expected, $digest->should_send(999999, $slot, 'every_day'));
    }

    public function minutes_late()
    {
        return [
            'on time'        => [0, true],
            '10 minutes'     => [10, true],
            '61 minutes'     => [61, true],
            '119 minutes'    => [119, true],
            'two hours'      => [120, false],
            'the next day'   => [1500, false],
        ];
    }
}
