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
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;

#[AsCommand(name: 'app:summarizer:submit-batch', description: 'Auto-summarization step 2: send the pages whose content is extracted to the summarizer, in one batch.')]
#[AsCronTask('*/15 * * * *')] // Every 15 minutes.
final class SubmitSummaryBatchCommand extends Command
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
            $count = $this->workflow->submitBatch();
        } catch (SummarizerException|HttpClientExceptionInterface $exception) {
            // The pages stay CONTENT_EXTRACTED: they will be sent on the next run.
            $this->summarizerLogger->error('Cannot submit batch.', ['error' => $exception->getMessage()]);
            $output->writeln(sprintf('<error>Cannot submit batch: %s</error>', $exception->getMessage()));

            return Command::FAILURE;
        }

        $output->writeln(sprintf('Done. Pages sent for summarization = %d', $count));

        return Command::SUCCESS;
    }
}
