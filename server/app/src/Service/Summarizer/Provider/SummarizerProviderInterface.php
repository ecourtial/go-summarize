<?php

declare(strict_types=1);

namespace App\Service\Summarizer\Provider;

use App\Exception\SummarizerException;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;

/**
 * A "summarizing third party" working in batch mode.
 * The active one is selected with the SUMMARIZER_PROVIDER env var, matched against getName().
 */
#[AutoconfigureTag('app.summarizer_provider')]
interface SummarizerProviderInterface
{
    public const string TAG = 'app.summarizer_provider';

    public function getName(): string;

    /**
     * @throws SummarizerException when the provider is not properly configured (e.g. missing API key)
     */
    public function assertConfigured(): void;

    /**
     * @param non-empty-list<SummaryRequest> $requests
     *
     * @throws SummarizerException|HttpClientExceptionInterface
     */
    public function submitBatch(array $requests): SubmittedBatch;

    /**
     * Fetches the batch status and, once it is finished, its results.
     *
     * @throws SummarizerException|HttpClientExceptionInterface
     */
    public function checkBatch(string $providerBatchId): BatchCheckResult;

    /**
     * Deletes a file stored by the provider (batch input or results). A file that no longer exists is not an error.
     *
     * @throws SummarizerException|HttpClientExceptionInterface
     */
    public function deleteFile(string $fileId): void;
}
