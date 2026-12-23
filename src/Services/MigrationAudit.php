<?php

declare(strict_types=1);

namespace Moffhub\Billing\Services;

use Carbon\CarbonInterface;

/**
 * Compares the package's migrations with the ones an app has published, by name (the file name without its
 * timestamp), and plans which files a publish still has to copy. Apps can call `unpublished()` from a test to
 * fail when a package upgrade added a migration they have not published yet.
 */
class MigrationAudit
{
    public function __construct(
        private readonly ?string $sourcePath = null,
        private readonly ?string $appPath = null,
    ) {}

    /**
     * The file name without its `YYYY_MM_DD_HHMMSS_` prefix, e.g. `create_billing_wallets_table.php`.
     */
    public static function nameOf(string $file): string
    {
        $name = basename($file);

        return preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $name) ?? $name;
    }

    /**
     * The short key of a migration used by the publish order: `plans` for `create_billing_plans_table.php`,
     * `add_geo_columns_to_payments` for `add_geo_columns_to_payments_table.php`.
     */
    public static function keyOf(string $file): string
    {
        $key = (string) preg_replace('/\.php$/', '', self::nameOf($file));
        $key = (string) preg_replace('/_table$/', '', $key);

        return (string) preg_replace('/^create_billing_/', '', $key);
    }

    /**
     * Names of the package migrations the app has not published.
     *
     * @return list<string>
     */
    public function unpublished(): array
    {
        $published = [];

        foreach ($this->files($this->appPath()) as $file) {
            $published[self::nameOf($file)] = true;
        }

        $missing = [];

        foreach ($this->files($this->sourcePath()) as $file) {
            $name = self::nameOf($file);

            if (! isset($published[$name])) {
                $missing[] = $name;
            }
        }

        return $missing;
    }

    /**
     * Source file => destination file for every migration still to publish, in dependency order, one second
     * apart so the migrator keeps that order. Migrations the app already has are skipped.
     *
     * @param  list<string>  $order  migration keys (see keyOf) in the order they must run; unknown ones follow
     * @return array<string, string>
     */
    public function publishPlan(string $to, array $order, ?CarbonInterface $now = null): array
    {
        $pending = [];

        foreach ($this->unpublished() as $name) {
            $pending[self::keyOf($name)] = $name;
        }

        $sources = [];

        foreach ($this->files($this->sourcePath()) as $file) {
            $sources[self::nameOf($file)] = $file;
        }

        $now ??= now();
        $paths = [];
        $second = 0;

        $queue = [];

        foreach ($order as $key) {
            if (isset($pending[$key])) {
                $queue[] = $pending[$key];
                unset($pending[$key]);
            }
        }

        foreach ($pending as $name) {
            $queue[] = $name;
        }

        foreach ($queue as $name) {
            $timestamp = $now->copy()->addSeconds($second)->format('Y_m_d_His');
            $paths[$sources[$name]] = $to.DIRECTORY_SEPARATOR.$timestamp.'_'.$name;
            $second++;
        }

        return $paths;
    }

    /**
     * @return list<string>
     */
    private function files(string $directory): array
    {
        $files = glob($directory.DIRECTORY_SEPARATOR.'*.php');

        if ($files === false) {
            return [];
        }

        sort($files);

        return $files;
    }

    private function sourcePath(): string
    {
        return $this->sourcePath ?? __DIR__.'/../Database/Migrations';
    }

    private function appPath(): string
    {
        return $this->appPath ?? database_path('migrations');
    }
}
