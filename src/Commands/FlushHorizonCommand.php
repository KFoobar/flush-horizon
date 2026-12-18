<?php

namespace KFoobar\Horizon\Commands;

use KFoobar\Horizon\HorizonKeys;

class FlushHorizonCommand extends CleanupCommand
{
    protected $signature = 'horizon:flush
                            {--dry-run : Count matching keys without deleting them}
                            {--force : Run without confirmation}';

    protected $description = 'Clear the failed-job indexes from Horizon';

    protected string $scope = 'Horizon failed-job index keys';

    protected function clean(HorizonKeys $keys, bool $dryRun): int
    {
        return $keys->flush($dryRun);
    }
}
