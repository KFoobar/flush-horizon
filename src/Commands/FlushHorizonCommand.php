<?php

namespace KFoobar\Horizon\Commands;

use Illuminate\Console\Command;
use KFoobar\Horizon\HorizonKeys;

class FlushHorizonCommand extends Command
{
    protected $signature = 'horizon:flush';

    protected $description = 'Clear the failed-job indexes from Horizon';

    /** @return int */
    public function handle()
    {
        $count = app(HorizonKeys::class)->flush();

        $this->info("Horizon failed-job index keys deleted: {$count}");

        return 0;
    }
}
