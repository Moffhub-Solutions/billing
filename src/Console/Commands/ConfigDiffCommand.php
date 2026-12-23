<?php

declare(strict_types=1);

namespace Moffhub\Billing\Console\Commands;

use Illuminate\Console\Command;
use Moffhub\Billing\Support\ConfigMerger;

class ConfigDiffCommand extends Command
{
    protected $signature = 'billing:config-diff
        {--path= : The published config file to compare (default: config/billing.php)}
        {--fail : Exit with code 1 when the published config lacks keys}';

    protected $description = 'List config keys the package defines that your published config/billing.php does not have';

    public function handle(): int
    {
        $option = $this->option('path');
        $path = is_string($option) && $option !== '' ? $option : config_path('billing.php');

        if (! is_file($path)) {
            $this->info("No published config at {$path}; the package defaults apply.");

            return self::SUCCESS;
        }

        $defaults = require __DIR__.'/../../Config/billing.php';
        $published = require $path;

        if (! is_array($defaults) || ! is_array($published)) {
            $this->error('The config files must return arrays.');

            return self::FAILURE;
        }

        $missing = ConfigMerger::missing($defaults, $published);

        if ($missing === []) {
            $this->info('Your published config has every key the package defines.');

            return self::SUCCESS;
        }

        $this->warn(count($missing).' key(s) are in the package config but not in yours (the package default is used for each):');

        foreach ($missing as $key) {
            $this->line("  {$key}");
        }

        return $this->option('fail') === true ? self::FAILURE : self::SUCCESS;
    }
}
