<?php

declare(strict_types=1);

namespace App\Console;

use App\Exception\SummarizerException;
use App\Service\Summarizer\SummaryDigestMailer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

#[AsCommand(name: 'app:summarizer:send-digest', description: 'Email the summaries and the pages to read not sent yet to SUMMARY_DIGEST_RECIPIENT.')]
#[AsCronTask('0 7,12 * * *')] // Every day at 07:00 and 12:00.
final class SendSummaryDigestCommand extends Command
{
    public function __construct(
        private readonly SummaryDigestMailer $digestMailer,
        private readonly LoggerInterface $summarizerLogger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (false === $this->digestMailer->isEnabled()) {
            $output->writeln('Summary digest is disabled (SUMMARY_DIGEST_RECIPIENT is empty).');

            return Command::SUCCESS;
        }

        try {
            $sent = $this->digestMailer->send();
        } catch (SummarizerException|TransportExceptionInterface $exception) {
            // Pages not emailed are left unchanged: they will be sent on the next run.
            $this->summarizerLogger->error('Cannot send summary digest.', ['error' => $exception->getMessage()]);
            $output->writeln(sprintf('<error>Cannot send summary digest: %s</error>', $exception->getMessage()));

            return Command::FAILURE;
        }

        $output->writeln(sprintf('Done. Summaries emailed = %d, pages to read emailed = %d', $sent['summaries'], $sent['toRead']));

        return Command::SUCCESS;
    }
}
