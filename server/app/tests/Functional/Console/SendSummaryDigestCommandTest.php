<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\Enum\PageStatus;
use App\Repository\PageRepository;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Email;

class SendSummaryDigestCommandTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['SUMMARY_DIGEST_RECIPIENT'], $_ENV['MAILER_FROM']);
        parent::tearDown();
    }

    public function testExecute(): void
    {
        self::bootKernel();
        $pageRepository = static::getContainer()->get(PageRepository::class);

        // Fixtures: page 1 is DONE without summary (never emailed), page 2 is TO_READ.
        $pageToRead = $pageRepository->find(2);
        static::assertNotNull($pageToRead);
        $page = $pageRepository->find(4);
        static::assertNotNull($page);
        $page->status = PageStatus::DONE;
        $page->processedAt = new \DateTime();
        $page->summary = "## Résumé\n- Un point.\n\n<script>alert(1)</script>\n\nUn [lien](javascript:alert(1)).";
        $pageRepository->save($page, true);

        $display = $this->runCommand();
        static::assertStringContainsString('Summaries emailed = 1, pages to read emailed = 1', $display);

        static::assertEmailCount(1);
        $email = static::getMailerMessage();
        static::assertInstanceOf(Email::class, $email);
        static::assertSame('reader@example.com', $email->getTo()[0]->getAddress());
        static::assertSame('gosummarize@example.com', $email->getFrom()[0]->getAddress());
        static::assertSame('GoSummarize: 1 new summary, 1 page to read', $email->getSubject());

        $html = (string) $email->getHtmlBody();
        static::assertStringContainsString('Foo Bar', $html);
        static::assertStringContainsString('href="'.$page->url.'"', $html);
        static::assertStringContainsString('<h2>Résumé</h2>', $html);
        static::assertStringContainsString('<li>Un point.</li>', $html);
        // Untrusted summary: no raw HTML, no unsafe link.
        static::assertStringNotContainsString('<script>', $html);
        static::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        static::assertStringContainsString('lien</a>', $html); // Parsed as a link...
        static::assertStringNotContainsString('javascript:', $html); // ...but its unsafe URL is dropped.

        // Pages to read are listed after the summaries.
        $toReadSection = strstr($html, 'To read</h1>');
        static::assertIsString($toReadSection);
        static::assertStringContainsString($pageToRead->title, $toReadSection);
        static::assertStringContainsString('href="'.$pageToRead->url.'"', $toReadSection);
        static::assertStringNotContainsString($page->url, $toReadSection);

        $text = (string) $email->getTextBody();
        static::assertStringContainsString($page->title, $text);
        static::assertStringContainsString($page->url, $text);
        static::assertStringContainsString('- Un point.', $text);
        static::assertStringContainsString("TO READ\n\n".$pageToRead->title."\n".$pageToRead->url, $text);

        static::assertNotNull($page->summaryEmailedAt);
        static::assertSame(PageStatus::DONE, $pageToRead->status);

        // Already emailed: nothing sent on the next run.
        $display = $this->runCommand();
        static::assertStringContainsString('Summaries emailed = 0, pages to read emailed = 0', $display);
        static::assertEmailCount(1);
    }

    public function testOnlyPagesToRead(): void
    {
        self::bootKernel();

        static::assertStringContainsString('Summaries emailed = 0, pages to read emailed = 1', $this->runCommand());

        static::assertEmailCount(1);
        $email = static::getMailerMessage();
        static::assertInstanceOf(Email::class, $email);
        static::assertSame('GoSummarize: 1 page to read', $email->getSubject());
        static::assertStringNotContainsString('Summaries</h1>', (string) $email->getHtmlBody());
        static::assertStringNotContainsString('SUMMARIES', (string) $email->getTextBody());
    }

    public function testDisabled(): void
    {
        $_ENV['SUMMARY_DIGEST_RECIPIENT'] = '';
        self::bootKernel();

        static::assertStringContainsString('Summary digest is disabled', $this->runCommand());
        static::assertEmailCount(0);
    }

    public function testMissingSender(): void
    {
        $_ENV['MAILER_FROM'] = '';
        self::bootKernel();

        $commandTester = new CommandTester(new Application(self::$kernel)->find('app:summarizer:send-digest'));
        $commandTester->execute([]);
        static::assertSame(Command::FAILURE, $commandTester->getStatusCode());
        static::assertStringContainsString('MAILER_FROM is empty', $commandTester->getDisplay());
    }

    private function runCommand(): string
    {
        $commandTester = new CommandTester(new Application(self::$kernel)->find('app:summarizer:send-digest'));
        $commandTester->execute([]);
        $commandTester->assertCommandIsSuccessful();

        return $commandTester->getDisplay();
    }
}
