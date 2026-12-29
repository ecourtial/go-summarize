<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\Entity\Page;
use App\Entity\SummaryBatch;
use App\Enum\PageStatus;
use App\Repository\PageRepository;
use App\Repository\SummaryBatchRepository;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class CheckSummaryBatchesCommandTest extends KernelTestCase
{
    public function testCompletedBatch(): void
    {
        $outputFile = json_encode([
            'id' => 'batch_req_1',
            'custom_id' => 'page-4',
            'response' => [
                'status_code' => 200,
                'body' => ['choices' => [['message' => ['role' => 'assistant', 'content' => "## Résumé\n- Un point."]]]],
            ],
            'error' => null,
        ]);
        $errorFile = json_encode([
            'id' => 'batch_req_2',
            'custom_id' => 'page-2',
            'response' => [
                'status_code' => 400,
                'body' => ['error' => ['message' => 'Context length exceeded']],
            ],
            'error' => null,
        ]);

        self::bootKernel();
        $deletedFiles = [];
        static::getContainer()->set(HttpClientInterface::class, new MockHttpClient(
            function (string $method, string $url) use ($outputFile, $errorFile, &$deletedFiles): MockResponse {
                if ('DELETE' === $method) {
                    $fileId = basename($url);
                    $deletedFiles[] = $fileId;

                    // A deletion failure must not prevent the processing.
                    return 'file-err' === $fileId
                        ? new MockResponse('{"error":{"message":"Internal error"}}', ['http_code' => 500])
                        : new MockResponse((string) json_encode(['id' => $fileId, 'deleted' => true]));
                }

                return match ($url) {
                    'https://api.openai.com/v1/batches/batch_1' => new MockResponse((string) json_encode([
                        'id' => 'batch_1',
                        'status' => 'completed',
                        'output_file_id' => 'file-out',
                        'error_file_id' => 'file-err',
                    ])),
                    'https://api.openai.com/v1/files/file-out/content' => new MockResponse($outputFile."\n"),
                    'https://api.openai.com/v1/files/file-err/content' => new MockResponse($errorFile."\n"),
                    default => throw new \LogicException('Unexpected request: '.$url),
                };
            }
        ));

        $batch = $this->createBatch();
        $summarizedPage = $this->setPagePendingSummary(4, $batch);
        $failedPage = $this->setPagePendingSummary(2, $batch);
        $pageWithoutResult = $this->setPagePendingSummary(3, $batch);

        $commandTester = new CommandTester(new Application(self::$kernel)->find('app:summarizer:check-batches'));
        $commandTester->execute([]);
        $commandTester->assertCommandIsSuccessful();
        static::assertStringContainsString('Batches checked = 1 Pages summarized = 1 Pages failed = 2', $commandTester->getDisplay());

        static::assertSame('completed', $batch->status);
        static::assertNotNull($batch->finishedAt);

        // Input and result files deleted from the provider once processed.
        static::assertSame(['file-input-1', 'file-out', 'file-err'], $deletedFiles);

        static::assertSame(PageStatus::DONE, $summarizedPage->status);
        static::assertSame("## Résumé\n- Un point.", $summarizedPage->summary);
        static::assertTrue(isset($summarizedPage->processedAt));

        // Failed pages will be sent again in the next batch.
        static::assertSame(PageStatus::CONTENT_EXTRACTED, $failedPage->status);
        static::assertSame(1, $failedPage->processingAttempts);
        static::assertSame('Summary: Context length exceeded', $failedPage->lastError);

        static::assertSame(PageStatus::CONTENT_EXTRACTED, $pageWithoutResult->status);
        static::assertSame(1, $pageWithoutResult->processingAttempts);
        static::assertNotNull($pageWithoutResult->lastError);
        static::assertStringContainsString('no result', $pageWithoutResult->lastError);
    }

    public function testBatchInProgress(): void
    {
        self::bootKernel();
        static::getContainer()->set(HttpClientInterface::class, new MockHttpClient(
            new MockResponse((string) json_encode(['id' => 'batch_1', 'status' => 'in_progress']))
        ));

        $batch = $this->createBatch();
        $page = $this->setPagePendingSummary(4, $batch);

        $commandTester = new CommandTester(new Application(self::$kernel)->find('app:summarizer:check-batches'));
        $commandTester->execute([]);
        $commandTester->assertCommandIsSuccessful();
        static::assertStringContainsString('Batches checked = 1 Pages summarized = 0 Pages failed = 0', $commandTester->getDisplay());

        static::assertSame('in_progress', $batch->status);
        static::assertNull($batch->finishedAt);
        static::assertSame(PageStatus::PENDING_SUMMARY, $page->status);
    }

    private function createBatch(): SummaryBatch
    {
        $batch = new SummaryBatch();
        $batch->provider = 'openai';
        $batch->providerBatchId = 'batch_1';
        $batch->inputFileId = 'file-input-1';
        $batch->status = 'validating';
        $batch->pageCount = 3;
        static::getContainer()->get(SummaryBatchRepository::class)->save($batch, true);

        return $batch;
    }

    private function setPagePendingSummary(int $pageId, SummaryBatch $batch): Page
    {
        $pageRepository = static::getContainer()->get(PageRepository::class);
        $page = $pageRepository->find($pageId);
        static::assertNotNull($page);
        $page->status = PageStatus::PENDING_SUMMARY;
        $page->content = 'Some extracted content.';
        $page->summaryBatch = $batch;
        $pageRepository->save($page, true);

        return $page;
    }
}
