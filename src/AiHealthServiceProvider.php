<?php

namespace VaibhavJethva\LaravelAiHealth;

use Illuminate\Support\ServiceProvider;
use VaibhavJethva\LaravelAiHealth\Console\Commands\AiHealthCommand;

class AiHealthServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                AiHealthCommand::class,
            ]);
        }
    }
}
