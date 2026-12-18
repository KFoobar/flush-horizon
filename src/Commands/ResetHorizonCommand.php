<?php

namespace KFoobar\Horizon\Commands;

use Illuminate\Console\Command;
use KFoobar\Horizon\HorizonKeys;

class ResetHorizonCommand extends Command
{
    protected $signature = 'horizon:reset';

    protected $description = 'Delete Redis keys in the Horizon namespace';

    /** @return int */
    public function handle()
    {
        $count = app(HorizonKeys::class)->reset();

        $this->info("Horizon keys deleted: {$count}");

        return 0;
    }
}
