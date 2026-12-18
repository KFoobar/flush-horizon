<?php

namespace KFoobar\Horizon\Commands;

use KFoobar\Horizon\HorizonKeys;

class ResetHorizonCommand extends CleanupCommand
{
    protected $signature = 'horizon:reset
                            {--dry-run : Count matching keys without deleting them}
                            {--force : Run without confirmation}';

    protected $description = 'Delete Redis keys in the Horizon namespace';

    protected string $scope = 'Horizon keys';

    protected function clean(HorizonKeys $keys, bool $dryRun): int
    {
        return $keys->reset($dryRun);
    }
}
