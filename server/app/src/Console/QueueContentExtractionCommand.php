<?php

declare(strict_types=1);

namespace App\Console;

use App\Service\Summarizer\SummarizationWorkflow;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

#[AsCommand(name: 'app:summarizer:queue-extraction', description: 'Auto-summarization step 1: queue the pages to summarize for content extraction (handled by the Messenger worker).')]
#[AsCronTask('*/10 * * * *')] // Every 10 minutes.
final class QueueContentExtractionCommand extends Command
{
    public function __construct(private readonly SummarizationWorkflow $workflow)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (false === $this->workflow->isEnabled()) {
            $output->writeln('Auto-summarization is disabled (SUMMARIZER_ENABLED).');

            return Command::SUCCESS;
        }

        $count = $this->workflow->queueContentExtraction();
        $output->writeln(sprintf('Done. Pages queued for content extraction = %d', $count));

        return Command::SUCCESS;
    }
}
