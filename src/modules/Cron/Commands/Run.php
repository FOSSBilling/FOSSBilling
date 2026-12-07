<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Cron\Commands;

use FOSSBilling\Core\Container\InjectionAwareInterface;
use Pimple\Container;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'cron:run', description: 'Run scheduled cron tasks')]
class Run extends Command implements InjectionAwareInterface
{
    private Container $di;

    public function setDi(Container $di): void
    {
        $this->di = $di;
    }

    protected function configure(): void
    {
        $this->addArgument('interval', InputArgument::OPTIONAL, 'Legacy cron interval (ignored)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(['FOSSBilling Cron Job Runner', '============']);

        // Give queued work a turn before a cron task can leave a database transaction open.
        $jobsSucceeded = $this->runBackgroundJobs($output);

        try {
            $service = $this->di['mod_service']('cron');
            $output->writeln('Last executed: ' . $service->getLastExecutionTime());
            $success = $service->runCrons(queueScheduledTasks: true);
        } catch (\Throwable $e) {
            $output->writeln('<error>Cron jobs failed. ' . OutputFormatter::escape($e->getMessage()) . '</error>');

            return Command::FAILURE;
        }

        if (!$success) {
            $output->writeln('<error>Cron jobs finished with failures. Check the logs for details.</error>');

            return Command::FAILURE;
        }

        $output->writeln('<info>Scheduled cron tasks finished successfully.</info>');

        return $jobsSucceeded ? Command::SUCCESS : Command::FAILURE;
    }

    private function runBackgroundJobs(OutputInterface $output): bool
    {
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        try {
            if ($this->di['job_handlers'] === []) {
                return true;
            }

            $process = $this->createWorkerProcess();
            // The worker may need the exclusive finalization lock to heal the schema.
            $exitCode = $this->di['update_finalization']->withoutRuntimeLock(fn (): int => $process->run(
                static function (string $type, string $buffer) use ($output, $errorOutput): void {
                    ($type === Process::ERR ? $errorOutput : $output)->write($buffer, false, OutputInterface::OUTPUT_RAW);
                },
            ));
            if ($exitCode === 0) {
                return true;
            }

            $errorOutput->writeln("<error>Background job worker exited with status {$exitCode}.</error>");
        } catch (\Throwable $e) {
            $errorOutput->writeln('<error>Background job worker failed. ' . OutputFormatter::escape($e->getMessage()) . '</error>');
        }

        return false;
    }

    protected function createWorkerProcess(): Process
    {
        return new Process([PHP_BINARY, Path::join(PATH_ROOT, 'console.php'), 'jobs:run', '--no-interaction'], timeout: 240);
    }
}
