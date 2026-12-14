<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

use Box\Mod\Cron\Commands\Run;
use Box\Mod\Cron\Service;
use Doctrine\DBAL\DriverManager;
use FOSSBilling\Core\Update\Finalization;
use Pimple\Container;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

test('a CLI bootstrap response that interrupts a command exits with failure', function (): void {
    $process = new Process([PHP_BINARY, '-r', <<<'PHP'
        require $argv[2];
        emitResponse(new Symfony\Component\HttpFoundation\RedirectResponse('/cron-test-redirect', 307));
        PHP, PATH_TEST_RUNTIME, Path::join(PATH_TESTS, 'Support', 'WorkerBootstrap.php')]);

    expect($process->run())->toBe(Command::FAILURE)
        ->and($process->getOutput())->toContain('/cron-test-redirect');
});

test('CLI cron runs legacy tasks with no job handlers registered', function (): void {
    $cron = Mockery::mock(Service::class);
    $cron->shouldReceive('getLastExecutionTime')->once()->andReturn(null);
    $cron->shouldReceive('runCrons')->once()->with(true)->andReturn(true);
    $di = new Container();
    $di['job_handlers'] = [];
    $di['mod_service'] = $di->protect(static fn (): Service => $cron);

    $command = new class extends Run {
        protected function createWorkerProcess(): Process
        {
            throw new LogicException('The worker must not start without registered handlers.');
        }
    };
    $command->setDi($di);

    expect((new CommandTester($command))->execute(['interval' => '5']))->toBe(Command::SUCCESS);
});

test('CLI cron runs both phases even if either leaves a failed database transaction', function (string $failingPhase): void {
    $filesystem = new Filesystem();
    $path = $filesystem->tempnam(sys_get_temp_dir(), 'fossbilling-cron-');
    $lockPath = Path::join(PATH_DATA, 'update-finalization.lock');
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);

    try {
        $connection->executeStatement('CREATE TABLE cron_probe (id INT NOT NULL PRIMARY KEY)');
        $connection->insert('cron_probe', ['id' => 1]);
        $worker = new Process([PHP_BINARY, '-r', <<<'PHP'
            $lock = fopen($argv[2], 'c');
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                fwrite(STDERR, 'The parent still holds the finalization lock.');
                exit(1);
            }

            $db = new PDO('sqlite:' . $argv[1]);
            $db->exec('INSERT INTO cron_probe (id) VALUES (2)');
            if ($argv[3] === 'worker') {
                $db->beginTransaction();
                $db->exec('INSERT INTO cron_probe (id) VALUES (4)');
                $db->exec('INSERT INTO cron_probe (id) VALUES (1)');
            }
            PHP, $path, $lockPath, $failingPhase], timeout: 5);
        $cron = Mockery::mock(Service::class);
        $cron->shouldReceive('getLastExecutionTime')->once()->andReturn(null);
        $cron->shouldReceive('runCrons')->once()->with(true)->andReturnUsing(function () use ($connection, $failingPhase, $lockPath): bool {
            $probe = fopen($lockPath, 'c');

            try {
                expect(flock($probe, LOCK_EX | LOCK_NB))->toBeFalse();
            } finally {
                fclose($probe);
            }
            $connection->insert('cron_probe', ['id' => 3]);
            if ($failingPhase === 'cron') {
                $connection->beginTransaction();
                $connection->insert('cron_probe', ['id' => 4]);
                $connection->insert('cron_probe', ['id' => 1]);
            }

            return true;
        });
        $finalization = new Finalization();
        $di = new Container();
        $di['job_handlers'] = [stdClass::class => ['handle' => static function (): void {}]];
        $di['mod_service'] = $di->protect(static fn (): Service => $cron);
        $di['update_finalization'] = $finalization;
        $command = new class($worker) extends Run {
            public function __construct(private readonly Process $worker)
            {
                parent::__construct();
            }

            protected function createWorkerProcess(): Process
            {
                return $this->worker;
            }
        };
        $command->setDi($di);

        $tester = new CommandTester($command);
        expect($finalization->withRuntimeLock(fn (): int => $tester->execute([])))->toBe(Command::FAILURE)
            ->and($worker->isSuccessful())->toBe($failingPhase === 'cron')
            ->and($tester->getDisplay())->toContain($failingPhase === 'cron' ? 'Cron jobs failed.' : 'Background job worker exited');

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        expect(array_map(intval(...), $connection->fetchFirstColumn('SELECT id FROM cron_probe ORDER BY id')))->toBe([1, 2, 3]);
    } finally {
        $connection->close();
        $filesystem->remove($path);
    }
})->with(['worker', 'cron']);
