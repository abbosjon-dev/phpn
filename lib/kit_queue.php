<?php
// phpn kit (queue): dispatch(), dispatch_sync() — lib/Queue.php

/** queue a job on its connection (sync: runs now): dispatch(new SendReport($id))->... returns the stored job's id */
function dispatch(\Phpn\Job $job): int|string|null
{
    return \Phpn\Queue::push($job);
}

/** run a job now, in this process, whatever the queue connection */
function dispatch_sync(\Phpn\Job $job): mixed
{
    return \Phpn\Queue::runSync($job);
}
