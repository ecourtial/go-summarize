<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\Enum\PageStatus;
use App\Repository\PageRepository;
use App\Repository\SummaryBatchRepository;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class SubmitSummaryBatchCommandTest extends KernelTestCase
{
    private const int PAGE_ID = 4; // See fixtures.

    protected function tearDown(): void
    {
        unset($_ENV['OPENAI_API_KEY']);
        parent::tearDown();
    }

    public function testExecute(): void
    {
        self::bootKernel();

        $requests = [];
        $mock = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];

            return match ($url) {
                'https://api.openai.com/v1/files' => new MockResponse((string) json_encode(['id' => 'file-input-1', 'object' => 'file'])),
                'https://api.openai.com/v1/batches' => new MockResponse((string) json_encode(['id' => 'batch_1', 'status' => 'validating'])),
                default => throw new \LogicException('Unexpected request: '.$url),
            };
        });
        static::getContainer()->set(HttpClientInterface::class, $mock);

        $pageRepository = static::getContainer()->get(PageRepository::class);
        $page = $pageRepository->find(self::PAGE_ID);
        static::assertNotNull($page);
        $page->status = PageStatus::CONTENT_EXTRACTED;
        $page->content = 'Some extracted content.';
        $pageRepository->save($page, true);

        $commandTester = new CommandTester(new Application(self::$kernel)->find('app:summarizer:submit-batch'));
        $commandTester->execute([]);
        $commandTester->assertCommandIsSuccessful();
        static::assertStringContainsString('Pages sent for summarization = 1', $commandTester->getDisplay());

        // HTTP calls: file upload, then batch creation.
        static::assertCount(2, $requests);
        static::assertSame(['POST', 'https://api.openai.com/v1/files'], [$requests[0][0], $requests[0][1]]);
        static::assertSame(['POST', 'https://api.openai.com/v1/batches'], [$requests[1][0], $requests[1][1]]);
        static::assertContains('Authorization: Bearer test-api-key', $requests[1][2]['headers']);
        $batchPayload = json_decode($requests[1][2]['body'], true);
        static::assertSame('file-input-1', $batchPayload['input_file_id']);
        static::assertSame('/v1/chat/completions', $batchPayload['endpoint']);
        static::assertSame('24h', $batchPayload['completion_window']);

        // DB.
        static::assertSame(PageStatus::PENDING_SUMMARY, $page->status);
        static::assertNotNull($page->summaryBatch);
        $batch = static::getContainer()->get(SummaryBatchRepository::class)->findOneBy(['providerBatchId' => 'batch_1']);
        static::assertNotNull($batch);
        static::assertSame($batch, $page->summaryBatch);
        static::assertSame('openai', $batch->provider);
        static::assertSame('file-input-1', $batch->inputFileId);
        static::assertSame('validating', $batch->status);
        static::assertSame(1, $batch->pageCount);
        static::assertNull($batch->finishedAt);
    }

    public function testNothingToSend(): void
    {
        self::bootKernel();
        // Any HTTP call would make the test fail.
        static::getContainer()->set(HttpClientInterface::class, new MockHttpClient([]));

        $commandTester = new CommandTester(new Application(self::$kernel)->find('app:summarizer:submit-batch'));
        $commandTester->execute([]);
        $commandTester->assertCommandIsSuccessful();
        static::assertStringContainsString('Pages sent for summarization = 0', $commandTester->getDisplay());
    }

    public function testMissingApiKey(): void
    {
        $_ENV['OPENAI_API_KEY'] = '';
        self::bootKernel();

        $commandTester = new CommandTester(new Application(self::$kernel)->find('app:summarizer:submit-batch'));
        $statusCode = $commandTester->execute([]);

        static::assertSame(Command::FAILURE, $statusCode);
        static::assertStringContainsString('OPENAI_API_KEY is empty', $commandTester->getDisplay());
    }
}
