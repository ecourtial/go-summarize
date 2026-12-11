<?php

declare(strict_types=1);

namespace App\Tests\Functional\MessageHandler;

use App\Entity\Page;
use App\Enum\PageStatus;
use App\Message\ExtractPageContent;
use App\MessageHandler\ExtractPageContentHandler;
use App\Repository\PageRepository;
use App\Service\Summarizer\ContentExtractor;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class ExtractPageContentHandlerTest extends KernelTestCase
{
    private const int PAGE_ID = 4; // See fixtures.

    public function testExtractArticleAndComments(): void
    {
        $paragraph = 'Le télescope spatial a observé une galaxie située à 13 milliards d’années-lumière, ce qui en fait l’une des plus anciennes jamais détectées. Les chercheurs de l’université de Genève ont publié leurs résultats le 3 mars 2026, après deux ans d’analyse des données.';
        $html = <<<HTML
<!DOCTYPE html>
<html lang="fr">
<head><meta charset="utf-8"><title>Une galaxie record</title></head>
<body>
    <nav class="menu"><ul><li><a href="/">Accueil du site navigation</a></li><li><a href="/contact">Contact</a></li></ul></nav>
    <div class="ad banner">Publicité : achetez nos produits</div>
    <article>
        <h1>Une galaxie record</h1>
        <p>$paragraph</p>
        <p>$paragraph</p>
        <p>$paragraph</p>
        <p>$paragraph</p>
    </article>
    <section id="comments">
        <h2>3 commentaires</h2>
        <ol class="comment-list">
            <li>Alice : Résultat impressionnant, mais j’attends la confirmation par une autre équipe.</li>
            <li>Bob : Je trouve que la méthode de mesure du décalage vers le rouge est discutable.</li>
        </ol>
    </section>
    <footer>Copyright pied de page</footer>
</body>
</html>
HTML;

        self::bootKernel();
        static::getContainer()->set(HttpClientInterface::class, new MockHttpClient(
            new MockResponse($html, ['http_code' => 200, 'response_headers' => ['content-type' => 'text/html; charset=utf-8']])
        ));
        $page = $this->setPagePendingExtraction();

        $this->handle();

        static::assertSame(PageStatus::CONTENT_EXTRACTED, $page->status);
        static::assertNotNull($page->content);
        static::assertStringContainsString('Les chercheurs de l’université de Genève', $page->content);
        static::assertStringNotContainsString('Accueil du site navigation', $page->content);
        static::assertStringNotContainsString('Copyright pied de page', $page->content);
        static::assertStringContainsString(ContentExtractor::COMMENTS_MARKER, $page->content);
        static::assertStringContainsString('la méthode de mesure du décalage vers le rouge est discutable', $page->content);
        static::assertSame(0, $page->processingAttempts);
        static::assertNull($page->lastError);
    }

    public function testHttpErrorSendsThePageBackForRetry(): void
    {
        self::bootKernel();
        static::getContainer()->set(HttpClientInterface::class, new MockHttpClient(
            new MockResponse('Not found', ['http_code' => 404])
        ));
        $page = $this->setPagePendingExtraction();

        $this->handle();

        static::assertSame(PageStatus::TO_SUMMARIZE, $page->status);
        static::assertSame(1, $page->processingAttempts);
        static::assertNotNull($page->lastError);
        static::assertStringStartsWith('Content extraction:', $page->lastError);
        static::assertNull($page->content);
    }

    public function testLastAttemptMarksThePageAsFailed(): void
    {
        self::bootKernel();
        static::getContainer()->set(HttpClientInterface::class, new MockHttpClient(
            new MockResponse('%PDF-1.4', ['http_code' => 200, 'response_headers' => ['content-type' => 'application/pdf']])
        ));
        $page = $this->setPagePendingExtraction(Page::MAX_PROCESSING_ATTEMPTS - 1);

        $this->handle();

        static::assertSame(PageStatus::SUMMARY_FAILED, $page->status);
        static::assertSame(Page::MAX_PROCESSING_ATTEMPTS, $page->processingAttempts);
        static::assertNotNull($page->lastError);
        static::assertStringContainsString('Unsupported content type', $page->lastError);
    }

    public function testPageInAnotherStatusIsIgnored(): void
    {
        self::bootKernel();
        // Any HTTP call would make the test fail.
        static::getContainer()->set(HttpClientInterface::class, new MockHttpClient([]));

        $page = static::getContainer()->get(PageRepository::class)->find(self::PAGE_ID);
        static::assertNotNull($page);

        $this->handle();

        static::assertSame(PageStatus::TO_SUMMARIZE, $page->status);
    }

    private function setPagePendingExtraction(int $attempts = 0): Page
    {
        $pageRepository = static::getContainer()->get(PageRepository::class);
        $page = $pageRepository->find(self::PAGE_ID);
        static::assertNotNull($page);
        $page->status = PageStatus::PENDING_CONTENT_EXTRACTION;
        $page->processingAttempts = $attempts;
        $pageRepository->save($page, true);

        return $page;
    }

    private function handle(): void
    {
        $handler = static::getContainer()->get(ExtractPageContentHandler::class);
        $handler(new ExtractPageContent(self::PAGE_ID));
    }
}
