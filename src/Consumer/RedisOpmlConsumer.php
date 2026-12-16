<?php

namespace Wallabag\Consumer;

use Simpleue\Job\Job;

class RedisOpmlConsumer extends AbstractOpmlConsumer implements Job
{
    public function manage($job)
    {
        return $this->handleMessage((string) $job);
    }

    public function isStopJob($job)
    {
        return false;
    }

    public function isMyJob($job)
    {
        return true;
    }
}
