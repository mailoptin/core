<?php

namespace MailOptin\Core\Api {
    /** The API's clock: the times a test sets, one for each reading, then the real one. */
    function time()
    {
        return array_shift(\MailOptin\Tests\Core\Api\RateLimitClockTest::$clock) ?? \time();
    }
}

namespace MailOptin\Tests\Core\Api {

    use MailOptin\Core\Api\SubscribersApi;
    use WP_UnitTestCase;

    class RateLimitClockTest extends WP_UnitTestCase
    {
        public static $clock = [];

        public function test_the_wait_is_never_zero_when_the_minute_ends_during_the_check()
        {
            add_filter('mo_api_rate_limit', function () { return 1; });

            $api   = (new \ReflectionClass(SubscribersApi::class))->newInstanceWithoutConstructor();
            $check = new \ReflectionMethod($api, 'rate_limited');
            $check->setAccessible(true);

            // The last second of a minute, and the next minute for any second reading.
            $last = (int)(floor(\time() / 60) * 60) + 59;

            self::$clock = [$last];
            $this->assertNull($check->invoke($api, 'key'));

            self::$clock = [$last, $last + 1];
            $error       = $check->invoke($api, 'key');
            self::$clock = [];

            $this->assertSame(1, $error->get_error_data()['retry_after']);
        }
    }
}
