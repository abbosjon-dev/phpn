<?php

namespace App\Jobs;

use Phpn\Job;

/** abstract: not registered itself, its subclasses are */
abstract class BaseJob extends Job
{
    public int $tries = 2;
}
