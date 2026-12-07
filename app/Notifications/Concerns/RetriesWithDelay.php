<?php

namespace App\Notifications\Concerns;

/**
 * Mail providers refuse messages for short spells (rate limits, brief outages). Retrying at once only meets the same
 * refusal, so each retry waits longer: about 21 minutes of trying before the job is recorded as failed.
 */
trait RetriesWithDelay
{
    public int $tries = 5;

    /** @return list<int> seconds to wait before each retry */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }
}
