<?php

declare(strict_types=1);

namespace App\Service\Summarizer;

use App\Entity\Page;
use App\Entity\SummaryBatch;
use App\Enum\PageStatus;
use App\Exception\ContentExtractionException;
use App\Exception\SummarizerException;
use App\Message\ExtractPageContent;
use App\Repository\PageRepository;
use App\Repository\SummaryBatchRepository;
use App\Service\Summarizer\Provider\SummarizerProviderInterface;
use App\Service\Summarizer\Provider\SummaryRequest;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;

/**
 * Auto-summarization pipeline:
 *
 * 1. queueContentExtraction(): TO_SUMMARIZE -> PENDING_CONTENT_EXTRACTION (+ one async message per page)
 * 2. extractContent():         PENDING_CONTENT_EXTRACTION -> CONTENT_EXTRACTED (run by the Messenger worker)
 * 3. submitBatch():            CONTENT_EXTRACTED -> PENDING_SUMMARY (pages sent to the provider in one batch)
 * 4. checkBatches():           PENDING_SUMMARY -> DONE (summary stored)
 *
 * On failure, a page goes back one step, or to SUMMARY_FAILED after Page::MAX_PROCESSING_ATTEMPTS.
 */
final readonly class SummarizationWorkflow
{
    /** A page still waiting for extraction after this delay is queued again (lost message, worker down...). */
    private const string STUCK_EXTRACTION_DELAY = '-1 hour';
    private const int MAX_PAGES_PER_RUN = 200;
    private const int MAX_PAGES_PER_BATCH = 500;
    private const int MAX_SUMMARY_LENGTH = 20000;

    public function __construct(
        private PageRepository $pageRepository,
        private SummaryBatchRepository $batchRepository,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        private ContentExtractor $contentExtractor,
        private SummarizerSettings $settings,
        private LoggerInterface $summarizerLogger,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->settings->enabled;
    }

    /**
     * @return int number of pages queued
     */
    public function queueContentExtraction(): int
    {
        $pages = $this->pageRepository->findPagesToExtract(new \DateTime(self::STUCK_EXTRACTION_DELAY), self::MAX_PAGES_PER_RUN);

        foreach ($pages as $page) {
            $page->status = PageStatus::PENDING_CONTENT_EXTRACTION;
            $page->updatedAt = new \DateTime(); // Explicit, so that an already pending page is not seen as stuck again.
        }
        $this->entityManager->flush();

        foreach ($pages as $page) {
            $this->bus->dispatch(new ExtractPageContent((int) $page->id));
            $this->summarizerLogger->info('Page queued for content extraction.', ['pageId' => $page->id]);
        }

        return count($pages);
    }

    public function extractContent(int $pageId): void
    {
        $page = $this->pageRepository->find($pageId);
        if (null === $page || PageStatus::PENDING_CONTENT_EXTRACTION !== $page->status) {
            // Deleted, or already handled (e.g. duplicate message): nothing to do.
            return;
        }

        try {
            $page->content = $this->contentExtractor->extract($page->url);
            $page->status = PageStatus::CONTENT_EXTRACTED;
            $page->lastError = null;
            $this->summarizerLogger->info('Content extracted.', ['pageId' => $pageId, 'length' => mb_strlen($page->content)]);
        } catch (ContentExtractionException|HttpClientExceptionInterface $exception) {
            $page->recordProcessingFailure('Content extraction: '.$exception->getMessage(), PageStatus::TO_SUMMARIZE);
            $this->summarizerLogger->warning('Content extraction failed.', [
                'pageId' => $pageId,
                'url' => $page->url,
                'attempts' => $page->processingAttempts,
                'error' => $exception->getMessage(),
            ]);
        }

        $this->entityManager->flush();
    }

    /**
     * @return int number of pages sent
     *
     * @throws SummarizerException|HttpClientExceptionInterface
     */
    public function submitBatch(): int
    {
        $provider = $this->settings->getProvider();
        $pages = $this->pageRepository->findByStatus(PageStatus::CONTENT_EXTRACTED, self::MAX_PAGES_PER_BATCH);
        if ([] === $pages) {
            return 0;
        }

        $requests = array_map(
            static fn (Page $page): SummaryRequest => new SummaryRequest((int) $page->id, $page->title, $page->url, (string) $page->content),
            $pages,
        );
        $submitted = $provider->submitBatch($requests);

        $batch = new SummaryBatch();
        $batch->provider = $provider->getName();
        $batch->providerBatchId = $submitted->providerBatchId;
        $batch->inputFileId = $submitted->inputFileId;
        $batch->status = $submitted->status;
        $batch->pageCount = count($pages);
        $this->batchRepository->save($batch);

        foreach ($pages as $page) {
            $page->status = PageStatus::PENDING_SUMMARY;
            $page->summaryBatch = $batch;
        }
        $this->entityManager->flush();

        $this->summarizerLogger->info('Batch submitted.', ['batchId' => $batch->providerBatchId, 'pages' => count($pages)]);

        return count($pages);
    }

    /**
     * @return array{checked: int, summarized: int, failed: int}
     *
     * @throws SummarizerException when the provider is not properly configured
     */
    public function checkBatches(): array
    {
        $provider = $this->settings->getProvider();
        $stats = ['checked' => 0, 'summarized' => 0, 'failed' => 0];

        foreach ($this->batchRepository->findUnfinished() as $batch) {
            if ($batch->provider !== $provider->getName()) {
                $this->summarizerLogger->warning('Batch belongs to another provider, skipped.', ['batchId' => $batch->providerBatchId, 'provider' => $batch->provider]);
                continue;
            }

            try {
                $result = $provider->checkBatch($batch->providerBatchId);
            } catch (SummarizerException|HttpClientExceptionInterface $exception) {
                $this->summarizerLogger->error('Cannot check batch.', ['batchId' => $batch->providerBatchId, 'error' => $exception->getMessage()]);
                continue;
            }

            ++$stats['checked'];
            $batch->status = $result->status;

            if (false === $result->finished) {
                $this->entityManager->flush();
                continue;
            }

            $pages = [];
            foreach ($this->pageRepository->findPendingSummaryInBatch($batch) as $page) {
                $pages[(int) $page->id] = $page;
            }

            foreach ($result->results as $summaryResult) {
                $page = $pages[$summaryResult->pageId] ?? null;
                if (null === $page) {
                    continue;
                }
                unset($pages[$summaryResult->pageId]);

                if (null !== $summaryResult->summary) {
                    // Model output is untrusted too (prompt injection): stored as plain data, with a bounded size.
                    $page->summary = mb_substr($summaryResult->summary, 0, self::MAX_SUMMARY_LENGTH);
                    $page->status = PageStatus::DONE;
                    $page->processedAt = new \DateTime();
                    $page->lastError = null;
                    ++$stats['summarized'];
                } else {
                    $page->recordProcessingFailure('Summary: '.($summaryResult->error ?? 'unknown error'), PageStatus::CONTENT_EXTRACTED);
                    ++$stats['failed'];
                }
            }

            // Pages without any result (failed/expired/cancelled batch...): they will be sent again.
            foreach ($pages as $page) {
                $page->recordProcessingFailure(
                    sprintf('Summary: no result (batch status "%s"%s).', $result->status, null !== $result->errorMessage ? ': '.$result->errorMessage : ''),
                    PageStatus::CONTENT_EXTRACTED,
                );
                ++$stats['failed'];
            }

            $batch->finishedAt = new \DateTime();
            $this->entityManager->flush();

            $this->summarizerLogger->info('Batch finished.', ['batchId' => $batch->providerBatchId, 'status' => $result->status]);

            // Only once the results are safely stored: remove the page contents and summaries kept by the provider.
            $this->deleteProviderFiles($provider, $batch, [$batch->inputFileId, ...$result->resultFileIds]);
        }

        return $stats;
    }

    /**
     * A failure is only logged: it must not prevent the other batches from being processed.
     *
     * @param list<string> $fileIds
     */
    private function deleteProviderFiles(SummarizerProviderInterface $provider, SummaryBatch $batch, array $fileIds): void
    {
        foreach ($fileIds as $fileId) {
            try {
                $provider->deleteFile($fileId);
            } catch (SummarizerException|HttpClientExceptionInterface $exception) {
                $this->summarizerLogger->warning('Cannot delete provider file.', [
                    'batchId' => $batch->providerBatchId,
                    'fileId' => $fileId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }
}
