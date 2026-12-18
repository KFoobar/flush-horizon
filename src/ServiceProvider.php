<?php

namespace KFoobar\Horizon;

use Illuminate\Support\ServiceProvider as BaseServiceProvider;
use KFoobar\Horizon\Commands\FlushHorizonCommand;
use KFoobar\Horizon\Commands\ResetHorizonCommand;

class ServiceProvider extends BaseServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                FlushHorizonCommand::class,
                ResetHorizonCommand::class,
            ]);
        }
    }
}
