<?php

declare(strict_types=1);

namespace App\Service\Summarizer\Provider;

use App\Exception\SummarizerException;
use App\Service\Summarizer\SummaryPrompt;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * OpenAI Batch API: https://platform.openai.com/docs/guides/batch.
 *
 * 1. Upload a JSONL file (one chat completion request per page, purpose "batch").
 * 2. Create a batch from this file (24h completion window, ~50% cheaper than synchronous calls).
 * 3. Poll the batch; once finished, download the output and error files (JSONL, one line per request).
 */
final readonly class OpenAiProvider implements SummarizerProviderInterface
{
    public const string NAME = 'openai';
    private const string BASE_URL = 'https://api.openai.com/v1';
    private const string BATCH_ENDPOINT = '/v1/chat/completions';
    private const string CUSTOM_ID_PREFIX = 'page-';
    private const array FINISHED_STATUSES = ['completed', 'failed', 'expired', 'cancelled'];
    private const int HTTP_TIMEOUT = 60;
    private const int MAX_COMPLETION_TOKENS = 8000;

    public function __construct(
        private HttpClientInterface $httpClient,
        #[Autowire(env: 'OPENAI_API_KEY')]
        private string $apiKey,
        #[Autowire(env: 'OPENAI_MODEL')]
        private string $model,
        #[Autowire(env: 'OPENAI_PROJECT')]
        private string $project,
    ) {
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function assertConfigured(): void
    {
        if ('' === trim($this->apiKey)) {
            throw new SummarizerException('The OpenAI summarizer is enabled but OPENAI_API_KEY is empty.');
        }

        if ('' === trim($this->model)) {
            throw new SummarizerException('The OpenAI summarizer is enabled but OPENAI_MODEL is empty.');
        }
    }

    public function submitBatch(array $requests): SubmittedBatch
    {
        $lines = [];
        foreach ($requests as $request) {
            $lines[] = json_encode(
                [
                    'custom_id' => self::CUSTOM_ID_PREFIX.$request->pageId,
                    'method' => 'POST',
                    'url' => self::BATCH_ENDPOINT,
                    // No "tools"/"functions": the model can only return text (prompt injection mitigation).
                    'body' => [
                        'model' => $this->model,
                        // Bounds the cost if an injected page asks for a huge output (includes reasoning tokens).
                        'max_completion_tokens' => self::MAX_COMPLETION_TOKENS,
                        'messages' => [
                            ['role' => 'system', 'content' => SummaryPrompt::SYSTEM],
                            ['role' => 'user', 'content' => SummaryPrompt::buildUserMessage($request)],
                        ],
                    ],
                ],
                \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE
            );
        }

        // 1. Upload the input file.
        $formData = new FormDataPart([
            'purpose' => 'batch',
            'file' => new DataPart(implode("\n", $lines)."\n", 'summaries.jsonl', 'application/jsonl'),
        ]);
        $file = $this->decode($this->request('POST', '/files', [
            'headers' => $formData->getPreparedHeaders()->toArray(),
            'body' => $formData->bodyToIterable(),
        ]));
        $inputFileId = $this->getString($file, 'id');

        // 2. Create the batch.
        $batch = $this->decode($this->request('POST', '/batches', [
            'json' => [
                'input_file_id' => $inputFileId,
                'endpoint' => self::BATCH_ENDPOINT,
                'completion_window' => '24h',
                'metadata' => ['source' => 'go-summarize'],
            ],
        ]));

        return new SubmittedBatch($this->getString($batch, 'id'), $inputFileId, $this->getString($batch, 'status'));
    }

    public function checkBatch(string $providerBatchId): BatchCheckResult
    {
        $batch = $this->decode($this->request('GET', '/batches/'.rawurlencode($providerBatchId)));
        $status = $this->getString($batch, 'status');

        if (false === in_array($status, self::FINISHED_STATUSES, true)) {
            return new BatchCheckResult($status, false);
        }

        $results = [];
        $resultFileIds = [];
        foreach (['output_file_id', 'error_file_id'] as $fileKey) {
            $fileId = self::dig($batch, $fileKey);
            if (is_string($fileId) && '' !== $fileId) {
                array_push($results, ...$this->parseResultFile($fileId));
                $resultFileIds[] = $fileId;
            }
        }

        $errorMessage = self::dig($batch, 'errors', 'data', 0, 'message');

        return new BatchCheckResult(
            $status,
            true,
            $results,
            is_string($errorMessage) ? $errorMessage : null,
            $resultFileIds,
        );
    }

    public function deleteFile(string $fileId): void
    {
        $response = $this->request('DELETE', '/files/'.rawurlencode($fileId));

        if (404 === $response->getStatusCode()) {
            return; // Already deleted (or expired).
        }

        $this->decode($response); // Throws on any other error.
    }

    /**
     * @return list<SummaryResult>
     */
    private function parseResultFile(string $fileId): array
    {
        try {
            $content = $this->request('GET', '/files/'.rawurlencode($fileId).'/content')->getContent();
        } catch (HttpExceptionInterface $exception) {
            throw self::toSummarizerException($exception);
        }
        $results = [];

        foreach (explode("\n", $content) as $line) {
            $line = trim($line);
            if ('' === $line) {
                continue;
            }

            $data = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
            $customId = self::dig($data, 'custom_id');
            if (!is_string($customId) || !str_starts_with($customId, self::CUSTOM_ID_PREFIX)) {
                continue;
            }
            $pageId = (int) substr($customId, strlen(self::CUSTOM_ID_PREFIX));

            $statusCode = self::dig($data, 'response', 'status_code');
            $summary = self::dig($data, 'response', 'body', 'choices', 0, 'message', 'content');

            if (200 === $statusCode && is_string($summary) && '' !== trim($summary)) {
                $results[] = new SummaryResult($pageId, trim($summary));
                continue;
            }

            $error = self::dig($data, 'error', 'message') ?? self::dig($data, 'response', 'body', 'error', 'message');
            $results[] = new SummaryResult(
                $pageId,
                null,
                is_string($error) ? $error : sprintf('No summary returned (HTTP status: %s).', is_int($statusCode) ? $statusCode : 'unknown'),
            );
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function request(string $method, string $path, array $options = []): ResponseInterface
    {
        $headers = ['Authorization: Bearer '.$this->apiKey];
        if ('' !== $this->project) {
            $headers[] = 'OpenAI-Project: '.$this->project;
        }

        $extraHeaders = $options['headers'] ?? [];
        $options['headers'] = array_merge($headers, is_array($extraHeaders) ? array_values($extraHeaders) : []);
        $options['timeout'] = self::HTTP_TIMEOUT;

        return $this->httpClient->request($method, self::BASE_URL.$path, $options);
    }

    /**
     * Decodes a JSON response. On an HTTP error, throws with the error message returned by OpenAI
     * (the default HttpClient exception message only contains the status code).
     *
     * @return array<mixed>
     */
    private function decode(ResponseInterface $response): array
    {
        try {
            return $response->toArray();
        } catch (HttpExceptionInterface $exception) {
            throw self::toSummarizerException($exception);
        }
    }

    private static function toSummarizerException(HttpExceptionInterface $exception): SummarizerException
    {
        $response = $exception->getResponse();
        $body = $response->getContent(false);

        try {
            $message = self::dig(json_decode($body, true, 512, \JSON_THROW_ON_ERROR), 'error', 'message');
        } catch (\JsonException) {
            $message = null;
        }
        if (!is_string($message) || '' === $message) {
            $message = mb_substr(trim($body), 0, 500);
        }

        $url = $response->getInfo('url');

        return new SummarizerException(
            sprintf('OpenAI API error (HTTP %d on %s): %s', $response->getStatusCode(), is_string($url) ? $url : 'unknown URL', $message),
            0,
            $exception,
        );
    }

    /**
     * @param array<mixed> $data
     */
    private function getString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || '' === $value) {
            throw new SummarizerException(sprintf('Unexpected OpenAI response: missing "%s".', $key));
        }

        return $value;
    }

    /**
     * Safely reads a nested value from decoded JSON.
     */
    private static function dig(mixed $data, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }
}
