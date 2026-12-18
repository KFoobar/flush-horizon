<?php

namespace KFoobar\Horizon;

use Illuminate\Contracts\Redis\Factory;
use Laravel\Horizon\Horizon;
use Predis\Client as Predis;
use Predis\Connection\NodeConnectionInterface;
use Redis as PhpRedis;
use RedisException;
use RuntimeException;

class HorizonKeys
{
    private const BATCH_SIZE = 100;

    private readonly string $prefix;

    private readonly PhpRedis|Predis $client;

    public function __construct(Factory $redis)
    {
        $this->prefix = $this->configuredPrefix();
        $client = $redis->connection('horizon')->client();

        if ($client instanceof PhpRedis) {
            $activePrefix = $client->getOption(PhpRedis::OPT_PREFIX);
        } elseif ($client instanceof Predis && $client->getConnection() instanceof NodeConnectionInterface) {
            $activePrefix = (string) $client->getOptions()->prefix;
        } else {
            throw new RuntimeException('Horizon cleanup requires a standalone PhpRedis or Predis connection.');
        }

        $this->client = $client;
        if ($activePrefix !== $this->prefix) {
            throw new RuntimeException('The active Horizon Redis connection prefix does not match horizon.prefix.');
        }
    }

    public function flush(bool $dryRun = false): int
    {
        $count = $this->scan($this->prefix.'failed:', $dryRun);

        return $count + $this->process([$this->prefix.'failed_jobs'], $dryRun);
    }

    public function reset(bool $dryRun = false): int
    {
        return $this->scan($this->prefix, $dryRun);
    }

    private function configuredPrefix(): string
    {
        if (!class_exists(Horizon::class)) {
            throw new RuntimeException('Install and configure Laravel Horizon before running this command.');
        }

        $source = config('horizon.use', 'default');

        if (config("database.redis.clusters.{$source}") !== null || config('database.redis.clusters.horizon') !== null) {
            throw new RuntimeException('Horizon cleanup requires a standalone Redis connection.');
        }

        if (!is_array(config('database.redis.horizon'))) {
            throw new RuntimeException('Laravel Horizon has not configured its reserved Redis connection.');
        }

        $prefix = config('horizon.prefix');

        if (!is_string($prefix) || trim($prefix) === '') {
            throw new RuntimeException('Set a non-empty, dedicated Horizon Redis prefix before cleanup.');
        }

        $applicationPrefixes = [
            config('database.redis.options.prefix') ?? '',
            config("database.redis.{$source}.prefix"),
            config("database.redis.{$source}.options.prefix"),
        ];

        foreach ($applicationPrefixes as $applicationPrefix) {
            if (!is_string($applicationPrefix)) {
                continue;
            }

            $queuePrefix = $applicationPrefix.'queues:';

            if (strpos($queuePrefix, $prefix) === 0 || strpos($prefix, $queuePrefix) === 0) {
                throw new RuntimeException('The Horizon prefix overlaps the application Redis or queue namespace.');
            }
        }

        foreach (config('cache.stores', []) as $store) {
            if (($store['driver'] ?? null) !== 'redis' || ($store['connection'] ?? 'default') !== $source) {
                continue;
            }

            $cachePrefix = $store['prefix'] ?? config('cache.prefix');
            if (!is_string($cachePrefix) || $cachePrefix === '') {
                continue;
            }

            foreach ($applicationPrefixes as $applicationPrefix) {
                if (!is_string($applicationPrefix)) {
                    continue;
                }

                $physical = $applicationPrefix.$cachePrefix;
                if (strpos($physical, $prefix) === 0 || strpos($prefix, $physical) === 0) {
                    throw new RuntimeException('The Horizon prefix overlaps the configured Redis cache namespace.');
                }
            }
        }

        return $prefix;
    }

    private function scan(string $prefix, bool $dryRun): int
    {
        $pattern = addcslashes($prefix, '\\*?[]').'*';
        $cursor = '0';
        $count = 0;

        do {
            $page = $this->command('SCAN', [$cursor, 'MATCH', $pattern, 'COUNT', self::BATCH_SIZE]);

            if (!is_array($page) || !isset($page[0], $page[1]) || !ctype_digit((string) $page[0]) || !is_array($page[1])) {
                throw new RuntimeException('Redis did not return a valid SCAN result. Cleanup stopped.');
            }

            [$cursor, $keys] = $page;

            foreach ($keys as $key) {
                if (!is_string($key) || strpos($key, $prefix) !== 0) {
                    throw new RuntimeException('Redis returned a key outside the requested prefix. Cleanup stopped.');
                }
            }

            foreach (array_chunk($keys, self::BATCH_SIZE) as $batch) {
                $count += $this->process($batch, $dryRun);
            }
        } while ((string) $cursor !== '0');

        return $count;
    }

    private function process(array $keys, bool $dryRun): int
    {
        $count = $this->command($dryRun ? 'EXISTS' : 'DEL', $keys);

        if (!is_int($count)) {
            throw new RuntimeException('Redis did not confirm the current batch. Cleanup stopped.');
        }

        return $count;
    }

    private function command(string $name, array $arguments): array|int
    {
        // SCAN returns physical keys. Both raw APIs pass them back to DEL without adding a second prefix.
        try {
            $result = $this->client instanceof PhpRedis
                ? $this->client->rawCommand($name, ...$arguments)
                : $this->client->executeRaw(array_merge([$name], $arguments));
        } catch (RedisException $exception) {
            throw new RuntimeException("Redis {$name} failed. Cleanup stopped.", 0, $exception);
        }

        if (!is_array($result) && !is_int($result)) {
            throw new RuntimeException("Redis {$name} failed. Cleanup stopped.");
        }

        return $result;
    }
}
