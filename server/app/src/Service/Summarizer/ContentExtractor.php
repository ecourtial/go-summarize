<?php

declare(strict_types=1);

namespace App\Service\Summarizer;

use App\Exception\ContentExtractionException;
use App\Service\Http\ExternalContentFetcher;
use fivefilters\Readability\ParseException;
use fivefilters\Readability\Readability;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;

/**
 * Fetches a web page and extracts its readable content: the article itself (through Readability, which drops
 * navigation, footers, ads...) and, when they are present in the HTML, the reader comments.
 *
 * Comments loaded with JavaScript (Disqus...) are not in the HTML and therefore cannot be extracted.
 */
final readonly class ContentExtractor
{
    public const string COMMENTS_MARKER = '--- Reader comments ---';

    private const int MAX_PAGE_SIZE = 5 * 1024 * 1024; // 5 MB of HTML.

    /** Limits the size (and cost) of what is sent to the summarizer. */
    private const int MAX_ARTICLE_LENGTH = 60000;
    private const int MAX_COMMENTS_LENGTH = 15000;
    private const int MIN_ARTICLE_LENGTH = 200;
    private const int MIN_COMMENTS_LENGTH = 50;

    /** Common comment containers (WordPress, Drupal, Ghost, generic themes...). */
    private const string COMMENTS_SELECTOR = '#comments, .comments, .comment-list, .commentlist, .comments-area, #comment-section, .comment-section, section[id*="comment"]';
    private const string BLOCK_TAGS = 'p|div|section|article|header|footer|aside|blockquote|pre|ul|ol|li|dl|dt|dd|table|tr|h1|h2|h3|h4|h5|h6|figure|figcaption|br|hr';

    public function __construct(private ExternalContentFetcher $fetcher)
    {
    }

    /**
     * @throws ContentExtractionException|HttpClientExceptionInterface
     */
    public function extract(string $url): string
    {
        // Throws on 4xx/5xx, forbidden URLs (private networks, non-http schemes...) and oversized responses.
        $fetched = $this->fetcher->fetch(
            $url,
            [
                'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.1',
                'User-Agent' => 'Mozilla/5.0 (compatible; GoSummarize/1.0)',
            ],
            maxBytes: self::MAX_PAGE_SIZE,
            maxRedirects: 5,
            timeout: 15,
            maxDuration: 30,
        );

        $html = $fetched->content;
        if ('' !== $fetched->contentType && !str_contains($fetched->contentType, 'html')) {
            throw new ContentExtractionException(sprintf('Unsupported content type "%s".', $fetched->contentType));
        }

        if ('' === trim($html)) {
            throw new ContentExtractionException('Empty page.');
        }

        $document = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);

        // Comments first: Readability modifies the document and removes them.
        $comments = $this->extractComments($document);

        try {
            $article = new Readability()->parse($document);
        } catch (ParseException $exception) {
            throw new ContentExtractionException('Readability error: '.$exception->getMessage(), 0, $exception);
        }

        $text = true === $article->hasContent() ? $this->htmlToText((string) $article->content) : '';
        if (mb_strlen($text) < self::MIN_ARTICLE_LENGTH) {
            throw new ContentExtractionException('No readable article content found.');
        }

        $text = $this->truncate($text, self::MAX_ARTICLE_LENGTH);

        if (null !== $comments) {
            $text .= "\n\n".self::COMMENTS_MARKER."\n".$comments;
        }

        return $text;
    }

    private function extractComments(\Dom\HTMLDocument $document): ?string
    {
        $best = '';
        foreach ($document->querySelectorAll(self::COMMENTS_SELECTOR) as $element) {
            $text = $this->normalizeWhitespace((string) $element->textContent);
            if (mb_strlen($text) > mb_strlen($best)) {
                $best = $text;
            }
        }

        if (mb_strlen($best) < self::MIN_COMMENTS_LENGTH) {
            return null;
        }

        return $this->truncate($best, self::MAX_COMMENTS_LENGTH);
    }

    private function htmlToText(string $html): string
    {
        // Keep the paragraph structure: line break around block elements, then drop the tags.
        $html = preg_replace('~<li\b[^>]*>~i', "\n- ", $html) ?? $html;
        $html = preg_replace('~<(/?)('.self::BLOCK_TAGS.')\b[^>]*>~i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        return $this->normalizeWhitespace($text);
    }

    private function normalizeWhitespace(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = preg_replace('~[ \t\x{00A0}]+~u', ' ', $text) ?? $text;
        $text = preg_replace('~ *\n *~', "\n", $text) ?? $text;
        $text = preg_replace('~\n{3,}~', "\n\n", $text) ?? $text;

        return trim($text);
    }

    private function truncate(string $text, int $maxLength): string
    {
        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }

        return mb_substr($text, 0, $maxLength).' [...]';
    }
}
