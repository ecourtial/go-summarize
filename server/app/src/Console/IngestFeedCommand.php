<?php

declare(strict_types=1);

namespace App\Console;

use App\Service\RssIngestService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

#[AsCommand(name: 'app:feed:ingest', description: 'Ingest feeds. Example, with option and optional feed id:  bin/console app:feed:ingest --force 1')]
#[AsCronTask('0 3,11,19 * * *')] // Every 8 hours: 03:00, 11:00 and 19:00. See Feed::MIN_HOURS_BETWEEN_FETCHES.
final class IngestFeedCommand extends Command
{
    private const string FEED_ID_PARAM = 'feedId';
    private const string FORCE_OPTION = 'force';

    public function __construct(
        private readonly RssIngestService $service,
        private readonly LoggerInterface $feedLogger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(self::FEED_ID_PARAM, InputArgument::OPTIONAL, 'Only fetch the feed with this id.');
        $this->addOption(self::FORCE_OPTION, description: 'Ignore last fetch date of the feed(s): force fetch again.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->feedLogger->info('Starting command to ingest feeds.', []);

        // Console arguments are always strings: validate and cast explicitly.
        $feedIdArgument = $input->getArgument(self::FEED_ID_PARAM);
        $feedId = null;
        if (null !== $feedIdArgument) {
            if (!is_string($feedIdArgument) || !ctype_digit($feedIdArgument)) {
                $output->writeln('<error>The feed id must be a positive integer.</error>');

                return Command::INVALID;
            }

            $feedId = (int) $feedIdArgument;
        }

        $force = $input->getOption(self::FORCE_OPTION);
        $force = (bool) $force;

        if (true === $force) {
            $output->writeln('<info>Force mode enabled: all feeds will be fetched to look for new entries.</info>');
            $force = true;
        }

        $stats = $this->service->processFeeds($force, $feedId);

        $output->writeln(sprintf(
            'Done. URL created = %d URL skipped = %d Feed error = %s',
            $stats['urlCreated'],
            $stats['urlSkipped'],
            $stats['feedInError'],
        ));

        $this->feedLogger->info('Ingestion of feeds ended with success.', []);

        return Command::SUCCESS;
    }
}
