<?php

namespace KFoobar\Horizon\Commands;

use Illuminate\Console\Command;
use KFoobar\Horizon\HorizonKeys;

abstract class CleanupCommand extends Command
{
    protected string $scope;

    public function handle(HorizonKeys $keys): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (!$dryRun && !$this->option('force')) {
            if (!$this->input->isInteractive() || !$this->confirm("Delete {$this->scope} under ".config('horizon.prefix').'?')) {
                $this->warn('Cleanup cancelled. Use --force for unattended cleanup.');

                return self::INVALID;
            }
        }

        $count = $this->clean($keys, $dryRun);
        $operation = $dryRun ? 'matched' : 'deleted';
        $this->info("{$this->scope} {$operation}: {$count}");

        return self::SUCCESS;
    }

    abstract protected function clean(HorizonKeys $keys, bool $dryRun): int;
}
