<?php

declare(strict_types=1);

namespace Moffhub\Billing\Support;

/**
 * Merges the package's default config under an app's (possibly older) published copy. Laravel's own
 * mergeConfigFrom is shallow: a nested block the app published hides keys added to it later. Here
 * associative arrays merge key by key and the app's value always wins; a list (enabled providers, wallet
 * packs) is a single value, so an app's list replaces the default one wholesale. Blocks keyed by an app-chosen
 * name (the wallet packs are keyed by slug) are listed in `COLLECTIONS` and behave the same way, so a pack the
 * app removed does not come back.
 */
final class ConfigMerger
{
    /**
     * Dot paths of blocks the app defines entry by entry: the app's block replaces the default one.
     */
    public const array COLLECTIONS = ['wallet.packs', 'bank.links'];

    /**
     * @param  array<mixed>  $defaults
     * @param  array<mixed>  $app
     * @return array<mixed>
     */
    public static function merge(array $defaults, array $app, string $prefix = ''): array
    {
        $merged = $app;

        foreach ($defaults as $key => $default) {
            if (! array_key_exists($key, $app)) {
                $merged[$key] = $default;

                continue;
            }

            $value = $app[$key];
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            $defaultBlock = self::block($default);
            $appBlock = self::block($value);

            if (! in_array($path, self::COLLECTIONS, true) && $defaultBlock !== null && $appBlock !== null) {
                $merged[$key] = self::merge($defaultBlock, $appBlock, $path);
            }
        }

        return $merged;
    }

    /**
     * Dot notation keys present in the defaults but absent from the app's config. Lists are not descended into.
     *
     * @param  array<mixed>  $defaults
     * @param  array<mixed>  $app
     * @return list<string>
     */
    public static function missing(array $defaults, array $app, string $prefix = ''): array
    {
        $missing = [];

        foreach ($defaults as $key => $default) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (! array_key_exists($key, $app)) {
                $missing[] = $path;

                continue;
            }

            $value = $app[$key];

            $defaultBlock = self::block($default);
            $appBlock = self::block($value);

            if (! in_array($path, self::COLLECTIONS, true) && $defaultBlock !== null && $appBlock !== null) {
                foreach (self::missing($defaultBlock, $appBlock, $path) as $nested) {
                    $missing[] = $nested;
                }
            }
        }

        return $missing;
    }

    /**
     * The value as a block to merge into (a non-empty associative array), or null for a scalar, a list or an
     * empty array, which are plain values.
     *
     * @return array<mixed>|null
     */
    private static function block(mixed $value): ?array
    {
        return is_array($value) && $value !== [] && ! array_is_list($value) ? $value : null;
    }
}
