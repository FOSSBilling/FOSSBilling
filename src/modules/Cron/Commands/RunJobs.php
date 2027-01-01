<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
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
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'jobs:run', description: 'Process a bounded batch of background jobs')]
final class RunJobs extends Command implements InjectionAwareInterface
{
    private Container $di;

    public function setDi(Container $di): void
    {
        $this->di = $di;
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum messages to process', '50')
            ->addOption('time-limit', null, InputOption::VALUE_REQUIRED, 'Seconds to accept new messages', '60');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $positiveInteger = ['options' => ['min_range' => 1]];
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT, $positiveInteger);
        $timeLimit = filter_var($input->getOption('time-limit'), FILTER_VALIDATE_INT, $positiveInteger);
        if ($limit === false || $timeLimit === false) {
            $output->writeln('<error>Job limits must be positive integers.</error>');

            return Command::INVALID;
        }

        $outcome = 'failed';

        try {
            $finalization = $this->di['update_finalization'];
            if ($finalization->isRequired()) {
                $outcome = 'paused';
                $output->writeln('<error>Background jobs are paused until update finalization is completed.</error>');

                return Command::FAILURE;
            }
            $finalization->healSchemaDrift();

            if ($this->di['job_queue']->run($limit, $timeLimit)) {
                $outcome = 'completed';

                return Command::SUCCESS;
            }

            $output->writeln('<error>One or more background jobs failed. Check the cron log for details.</error>');
        } catch (\Throwable $e) {
            $output->writeln('<error>Background job worker failed. ' . OutputFormatter::escape($e->getMessage()) . '</error>');
        } finally {
            try {
                $this->di['mod_service']('Cron')->recordWorkerRun($outcome);
            } catch (\Throwable) {
                $output->writeln('<comment>Could not record the worker status.</comment>');
            }
        }

        return Command::FAILURE;
    }
}
