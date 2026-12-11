<?php

namespace KFoobar\Horizon\Tests;

use Illuminate\Contracts\Console\Kernel;
use KFoobar\Horizon\ServiceProvider;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonServiceProvider;
use Orchestra\Testbench\TestCase;
use Predis\Client;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class HorizonCommandsTest extends TestCase
{
    private string $prefix;

    private string $socket;

    protected function getPackageProviders($app): array
    {
        return [HorizonServiceProvider::class, ServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $socket = getenv('FLUSH_HORIZON_TEST_SOCKET');
        $driver = getenv('FLUSH_HORIZON_TEST_DRIVER');

        if (!$socket || !file_exists($socket) || !in_array($driver, ['phpredis', 'predis'], true)) {
            throw new RuntimeException('Run composer test to start the private Redis server.');
        }

        $this->socket = $socket;
        $this->prefix = bin2hex(random_bytes(6)).':[ab]*?\\:horizon:';
        $connection = $driver === 'phpredis' ? ['host' => $socket, 'port' => 0] : ['scheme' => 'unix', 'path' => $socket];

        $app['config']->set('database.redis', [
            'client' => $driver,
            'options' => ['prefix' => 'application:'],
            'default' => $connection + ['database' => 0],
            'metadata' => $connection + ['database' => 5],
        ]);
        $app['config']->set('horizon.use', 'metadata');
        $app['config']->set('horizon.prefix', $this->prefix);
        Horizon::use('metadata');
    }

    public function testFlushClearsOnlyTheLegacyFailedIndexesAndReportsKeys(): void
    {
        $horizon = $this->app['redis']->connection('horizon');
        $horizon->zadd('failed_jobs', 1, 'job-one', 2, 'job-two');
        $horizon->zadd('failed:team:'.$this->prefix.'red', 1, 'job-one');
        $horizon->hset('job-one', 'status', 'failed');
        $horizon->zadd('recent_failed_jobs', 1, 'job-one');
        $horizon->set('failed_jobs_backup', 'keep');

        $store = $this->store();
        $store->set('failed_jobs', 'another application');
        $store->set($this->prefix.'failed:team:red', 'also a failed index');

        $this->assertCommand('horizon:flush', 0, 'Horizon failed-job index keys deleted: 3');
        $this->assertCommand('horizon:flush', 0, 'Horizon failed-job index keys deleted: 0');

        self::assertSame(0, $store->exists($this->prefix.'failed_jobs', $this->prefix.'failed:team:'.$this->prefix.'red', $this->prefix.'failed:team:red'));
        self::assertSame('failed', $horizon->hget('job-one', 'status'));
        self::assertSame(1, $horizon->zcard('recent_failed_jobs'));
        self::assertSame('keep', $horizon->get('failed_jobs_backup'));
        self::assertSame('another application', $store->get('failed_jobs'));
    }

    public function testResetScansMultipleBatchesAndPreservesOtherNamespacesAndDatabases(): void
    {
        $store = $this->store();
        $horizon = $this->app['redis']->connection('horizon');
        $neighbor = str_replace('[ab]*?\\', 'ax', $this->prefix).'supervisors';
        $store->set($neighbor, 'other Horizon');
        $store->set('application:session', 'session');
        $store->rpush('queues:default', 'pending job');
        $this->store(0)->set($this->prefix.'supervisors', 'other database');
        $horizon->set('supervisors', 'local');
        $horizon->set('tag:'.$this->prefix.'inside', 'local');

        for ($number = 0; $number < 350; $number++) {
            $horizon->set('job:'.$number, 'record');
            $store->set('other:'.$number, 'keep');
        }

        $this->assertCommand('horizon:reset', 0, 'Horizon keys deleted: 352');
        $this->assertCommand('horizon:reset', 0, 'Horizon keys deleted: 0');

        self::assertSame(0, $store->exists($this->prefix.'supervisors', $this->prefix.'tag:'.$this->prefix.'inside'));
        self::assertSame('other Horizon', $store->get($neighbor));
        self::assertSame('session', $store->get('application:session'));
        self::assertSame('pending job', $store->lindex('queues:default', 0));
        self::assertSame('keep', $store->get('other:349'));
        self::assertSame('other database', $this->store(0)->get($this->prefix.'supervisors'));
    }

    public function testFlushContinuesPastAnEmptyScanPage(): void
    {
        $store = $this->store();
        $keys = [];
        for ($number = 0; $number < 400; $number++) {
            $key = $this->prefix.$number.':failed:tag';
            $store->set($key, 'index');
            $keys[] = $key;
        }

        [, $firstPage] = $store->executeRaw(['SCAN', '0', 'COUNT', 100]);
        $target = array_values(array_diff($keys, $firstPage))[0];
        $prefix = substr($target, 0, -strlen('failed:tag'));
        $pattern = addcslashes($prefix, '\\*?[]').'failed:*';
        [$cursor, $matches] = $store->executeRaw(['SCAN', '0', 'MATCH', $pattern, 'COUNT', 100]);
        self::assertNotSame('0', (string) $cursor);
        self::assertSame([], $matches);

        config(['horizon.prefix' => $prefix]);
        Horizon::use('metadata');
        $this->app->forgetInstance('redis');

        $this->assertCommand('horizon:flush', 0, 'Horizon failed-job index keys deleted: 1');
        self::assertSame(0, $store->exists($target));
    }

    public function testBothCommandsRefuseAnEmptyPrefix(): void
    {
        $this->store()->set('failed_jobs', 'keep');
        config(['horizon.prefix' => '']);

        $this->assertCommand('horizon:flush', 1, 'non-empty, dedicated Horizon Redis prefix');
        $this->assertCommand('horizon:reset', 1, 'non-empty, dedicated Horizon Redis prefix');
        self::assertSame('keep', $this->store()->get('failed_jobs'));
    }

    public function testResetChecksThePrefixOnTheLiveConnection(): void
    {
        $this->app['redis']->connection('horizon')->set('supervisors', 'keep');
        config(['horizon.prefix' => 'stale:']);
        $this->store()->set('stale:supervisors', 'keep');

        $this->assertCommand('horizon:reset', 1, 'does not match horizon.prefix');
        self::assertSame('keep', $this->store()->get($this->prefix.'supervisors'));
        self::assertSame('keep', $this->store()->get('stale:supervisors'));
    }

    public function testResetRefusesAnOverlappingApplicationPrefix(): void
    {
        config(['database.redis.options.prefix' => $this->prefix.'application:']);
        $this->store()->set($this->prefix.'application:session', 'keep');

        $this->assertCommand('horizon:reset', 1, 'overlaps the application Redis or queue namespace');
        self::assertSame('keep', $this->store()->get($this->prefix.'application:session'));
    }

    public function testResetRefusesToEnterTheApplicationQueueNamespace(): void
    {
        config(['horizon.prefix' => 'application:queues:billing']);
        Horizon::use('metadata');
        $this->store()->rpush('application:queues:billing', 'pending');

        $this->assertCommand('horizon:reset', 1, 'overlaps the application Redis or queue namespace');
        self::assertSame('pending', $this->store()->lindex('application:queues:billing', 0));
    }

    public function testResetRefusesAnOverlappingCacheOnTheHorizonSource(): void
    {
        config([
            'horizon.prefix' => 'application:cache:',
            'cache.stores.shared' => ['driver' => 'redis', 'connection' => 'metadata', 'prefix' => 'cache:'],
        ]);
        Horizon::use('metadata');
        $this->store()->set('application:cache:session', 'keep');

        $this->assertCommand('horizon:reset', 1, 'overlaps the configured Redis cache namespace');
        self::assertSame('keep', $this->store()->get('application:cache:session'));
    }

    public function testResetRefusesAMissingHorizonConnection(): void
    {
        config(['database.redis.horizon' => null]);

        $this->assertCommand('horizon:reset', 1, 'has not configured its reserved Redis connection');
    }

    public function testResetRefusesAClusterBeforeConnecting(): void
    {
        config(['database.redis.clusters.metadata' => [['host' => 'unused.invalid']]]);

        $this->assertCommand('horizon:reset', 1, 'requires a standalone Redis connection');
    }

    public function testRedisErrorsDoNotReportSuccess(): void
    {
        $store = $this->store();
        $store->set($this->prefix.'failed:tag', 'keep');

        foreach (['SCAN', 'DEL'] as $command) {
            $store->executeRaw(['ACL', 'SETUSER', 'default', '-'.$command]);

            try {
                $this->assertCommand('horizon:flush', 1, 'Cleanup stopped');
                self::assertSame('keep', $store->get($this->prefix.'failed:tag'));
            } finally {
                $store->executeRaw(['ACL', 'SETUSER', 'default', '+'.$command]);
            }
        }
    }

    public function testAnInterruptedFlushCanBeRetriedAndCountsOnlyRemainingKeys(): void
    {
        $store = $this->store();
        $store->set($this->prefix.'failed:tag', 'tag');
        $store->zadd($this->prefix.'failed_jobs', 1, 'job');
        $allowed = '~'.addcslashes($this->prefix, '\\*?[]').'failed:*';
        $store->executeRaw(['ACL', 'SETUSER', 'default', 'resetkeys', $allowed]);

        try {
            $this->assertCommand('horizon:flush', 1, 'Cleanup stopped');
        } finally {
            $store->executeRaw(['ACL', 'SETUSER', 'default', 'allkeys']);
        }

        self::assertSame(0, $store->exists($this->prefix.'failed:tag'));
        self::assertSame(1, $store->zcard($this->prefix.'failed_jobs'));
        $this->assertCommand('horizon:flush', 0, 'Horizon failed-job index keys deleted: 1');
    }

    public function testDryRunOnlyReadsAndCountsTheSelectedScope(): void
    {
        $store = $this->store();
        $store->set($this->prefix.'failed:team', 'tag');
        $store->set($this->prefix.'failed_jobs', 'index');
        $store->set($this->prefix.'metrics', 'keep');
        $store->executeRaw(['ACL', 'SETUSER', 'default', '-del']);
        try {
            $this->assertCommand('horizon:flush', 0, 'Horizon failed-job index keys matched: 2', ['--dry-run' => true]);
            $this->assertCommand('horizon:reset', 0, 'Horizon keys matched: 3', ['--dry-run' => true, '--force' => true]);
        } finally {
            $store->executeRaw(['ACL', 'SETUSER', 'default', '+del']);
        }

        self::assertSame(3, $store->exists($this->prefix.'failed:team', $this->prefix.'failed_jobs', $this->prefix.'metrics'));
    }

    public function testUnattendedCallsRequireForce(): void
    {
        $this->store()->set($this->prefix.'failed_jobs', 'keep');
        $this->assertCommand('horizon:flush', 2, 'Cleanup cancelled', []);
        $this->assertCommand('horizon:reset', 2, 'Cleanup cancelled', []);
        self::assertSame('keep', $this->store()->get($this->prefix.'failed_jobs'));
    }

    public function testAnInteractiveAnswerControlsDeletion(): void
    {
        $this->store()->set($this->prefix.'metrics', 'keep');
        $question = 'Delete Horizon keys under '.$this->prefix.'?';
        $this->artisan('horizon:reset')->expectsConfirmation($question, 'no')->assertExitCode(2);
        self::assertSame('keep', $this->store()->get($this->prefix.'metrics'));
        $this->artisan('horizon:reset')->expectsConfirmation($question, 'yes')->assertExitCode(0);
        self::assertSame(0, $this->store()->exists($this->prefix.'metrics'));
    }

    private function store(int $database = 5): Client
    {
        return new Client(['scheme' => 'unix', 'path' => $this->socket, 'database' => $database]);
    }

    private function assertCommand(string $name, int $status, string $message, ?array $options = null): void
    {
        $output = new BufferedOutput();
        $artisan = $this->app->make(Kernel::class)->all()[$name]->getApplication();
        $artisan->setCatchExceptions(true);
        $input = new ArrayInput(['command' => $name] + ($options ?? ['--force' => true]));
        $input->setInteractive(false);
        $actual = $artisan->run($input, $output);
        $text = $output->fetch();

        self::assertSame($status, $actual, $text);
        if ($status === 0) {
            self::assertSame($message, trim($text));
        } else {
            self::assertStringContainsString($message, $text);
        }
    }
}
