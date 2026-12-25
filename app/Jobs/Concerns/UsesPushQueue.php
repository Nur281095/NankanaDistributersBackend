<?php

namespace App\Jobs\Concerns;

trait UsesPushQueue
{
    private function usePushQueue(): void
    {
        $connection = config('services.fcm.queue_connection');
        if (is_string($connection) && $connection !== '') {
            $this->onConnection($connection)->onQueue('push');
        }
    }
}
