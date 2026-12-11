# Flush Redis for Laravel Horizon

This package adds two Artisan commands for clearing Laravel Horizon's failed-job indexes or resetting its Redis metadata.

## Requirements

- PHP 8.3+ and Laravel 12 or 13.
- Laravel Horizon 5.52+ installed through Composer and configured in the application.
- A standalone Redis connection using PhpRedis or Predis, with permission to run `SCAN` and `DEL` for deletion, or `SCAN` and `EXISTS` for preview.

## Installing the Package

Install the package in your Horizon application.

```sh
composer require kfoobar/flush-horizon:^2.0
```

## Getting Started

### Clear the failed-job indexes

```sh
php artisan horizon:flush
```

This command clears the `failed_jobs` sorted set and keys starting with `failed:` in Horizon's namespace. A single index can reference many jobs. The output reports how many Redis keys were deleted.

Individual job hashes, the `recent_failed_jobs` index and Laravel's failed-job provider retain their records. Recent failures can still appear on the dashboard. For removal through both Horizon and Laravel's failed-job provider, use `horizon:forget --all` when your Horizon version provides it. [Laravel Horizon documentation](https://laravel.com/docs/13.x/horizon#deleting-failed-jobs)

### Reset Horizon metadata

```sh
php artisan horizon:reset
```

Reset deletes every key starting with the configured `horizon.prefix` in the database selected by Horizon's reserved `horizon` connection. This includes job records, metrics, tags and supervisor state.

Reserve a unique prefix such as `shop:horizon:` exclusively for this installation. Horizon can resolve an empty setting to `horizon:` during boot. Two installations sharing a prefix are indistinguishable to Redis. A prefix such as `shop:` would also match `shop:billing:`. Keep queue payloads, cache, sessions and other applications outside the Horizon namespace. Keys in other logical databases are outside the scope of both commands.

Both commands check the active client's prefix against Horizon's configuration. They refuse an empty or mismatched prefix, a prefix that would cover the configured application prefix or overlap its `queues:` namespace, overlap with a configured Redis cache prefix on the same connection, and cluster connections. Prefix characters such as `*` and `[` are matched literally.

For a complete reset, stop processes that write Horizon data and suspend automatic worker restarts until cleanup finishes. The commands scan the database incrementally and delete in batches of up to 100 keys. Concurrent writes can survive a scan, and a large individual key can take time to delete. An error returns a nonzero exit code. Earlier batches may already have been deleted. After resolving the error, run the command again.

## Preview and confirmation

Both commands accept `--dry-run` to count matches with read-only Redis commands. SCAN can report a key more than once, and concurrent writers can change the eventual deletion count. Interactive deletion asks for confirmation. Scheduled jobs and non-interactive callers must pass `--force`. A dry run takes precedence over `--force`.

```sh
php artisan horizon:reset --dry-run
php artisan horizon:flush --force
```

Exit code 0 indicates a completed preview or cleanup, 1 indicates an operational failure, and 2 indicates cancellation or missing confirmation. When upgrading from 1.x, review scheduled commands and add `--force` only where unattended deletion is intended.

Horizon also provides `horizon:clear-metrics` for metrics and `horizon:clear` for pending queue jobs. The package commands operate on Horizon metadata. [Horizon commands](https://laravel.com/docs/13.x/horizon)

## Running the tests

The suite requires the PhpRedis extension and a Redis 6 or later `redis-server` executable on your path.

```sh
composer install
composer test
```

The suite runs both clients against a temporary Redis server on a private Unix socket with TCP and persistence disabled.

## Contributing

Your contributions are highly appreciated! We welcome any form of contribution to improve and expand the functionality of this package.

## License

The MIT License (MIT). Please see [License File](LICENSE) for more information.
