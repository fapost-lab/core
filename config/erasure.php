<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Owner data erasure
|--------------------------------------------------------------------------
|
| How the job that erases a deleted contact's, assistant's or channel's data paces itself. These are the job's own
| working sizes, not settings an operator tunes: they are read through `ErasureTuning` and overridden only by tests.
|
| A segment runs batches until its budget is spent, saves its position and queues the next one. The lease must outlive
| the queue timeout (60 s), so a second worker never leads the same erasure, and end before the redis `retry_after`
| (90 s): a segment killed by the timeout is re-reserved at `retry_after`, and its lease must have expired by then or
| the retried job would find the erasure held and stop.
*/
return [
    'segment_budget_seconds' => 40,
    'lease_seconds'          => 75,
    'message_batch'          => 1000,
    'thread_batch'           => 100,
    'session_batch'          => 200,
    'notification_batch'     => 100,
    'media_batch'            => 100,
    'settle_delay_minutes'   => 10,
    'resume_idle_minutes'    => 15,
    'max_attempts'           => 10,
];
