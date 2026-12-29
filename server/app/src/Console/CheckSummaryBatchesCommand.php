<?php

declare(strict_types=1);

namespace App\Console;

use App\Exception\SummarizerException;
use App\Service\Summarizer\SummarizationWorkflow;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

#[AsCommand(name: 'app:summarizer:check-batches', description: 'Auto-summarization step 3: check the pending batches and store the summaries.')]
#[AsCronTask('*/30 * * * *')] // Every 30 minutes (status checks are free).
final class CheckSummaryBatchesCommand extends Command
{
    public function __construct(
        private readonly SummarizationWorkflow $workflow,
        private readonly LoggerInterface $summarizerLogger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (false === $this->workflow->isEnabled()) {
            $output->writeln('Auto-summarization is disabled (SUMMARIZER_ENABLED).');

            return Command::SUCCESS;
        }

        try {
            $stats = $this->workflow->checkBatches();
        } catch (SummarizerException $exception) {
            $this->summarizerLogger->error('Cannot check batches.', ['error' => $exception->getMessage()]);
            $output->writeln(sprintf('<error>Cannot check batches: %s</error>', $exception->getMessage()));

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            'Done. Batches checked = %d Pages summarized = %d Pages failed = %d',
            $stats['checked'],
            $stats['summarized'],
            $stats['failed'],
        ));

        return Command::SUCCESS;
    }
}
