<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\Entity\Page;
use App\Enum\PageStatus;
use App\Message\ExtractPageContent;
use App\Repository\PageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

class QueueContentExtractionCommandTest extends KernelTestCase
{
    private const int PAGE_TO_SUMMARIZE_ID = 4; // See fixtures.

    protected function tearDown(): void
    {
        unset($_ENV['SUMMARIZER_ENABLED']);
        parent::tearDown();
    }

    public function testExecute(): void
    {
        self::bootKernel();
        $commandTester = new CommandTester(new Application(self::$kernel)->find('app:summarizer:queue-extraction'));
        $pageRepository = static::getContainer()->get(PageRepository::class);
        $transport = static::getContainer()->get('messenger.transport.async');
        static::assertInstanceOf(InMemoryTransport::class, $transport);

        $commandTester->execute([]);
        $commandTester->assertCommandIsSuccessful();
        static::assertStringContainsString('Pages queued for content extraction = 1', $commandTester->getDisplay());

        $page = $pageRepository->find(self::PAGE_TO_SUMMARIZE_ID);
        static::assertNotNull($page);
        static::assertSame(PageStatus::PENDING_CONTENT_EXTRACTION, $page->status);

        $sent = $transport->getSent();
        static::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        static::assertInstanceOf(ExtractPageContent::class, $message);
        static::assertSame(self::PAGE_TO_SUMMARIZE_ID, $message->pageId);

        // Running again right away: the page is already queued, nothing new.
        $commandTester->execute([]);
        static::assertStringContainsString('Pages queued for content extraction = 0', $commandTester->getDisplay());
        static::assertCount(1, $transport->getSent());

        // The page has been waiting for too long (e.g. worker down): queued again.
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->createQueryBuilder()
            ->update(Page::class, 'p')
            ->set('p.updatedAt', ':updatedAt')
            ->where('p.id = :id')
            ->setParameter('id', self::PAGE_TO_SUMMARIZE_ID)
            ->setParameter('updatedAt', new \DateTime('-2 hours'))
            ->getQuery()
            ->execute();
        $entityManager->clear();

        $commandTester->execute([]);
        static::assertStringContainsString('Pages queued for content extraction = 1', $commandTester->getDisplay());
        static::assertCount(2, $transport->getSent());
    }

    public function testExecuteWhenDisabled(): void
    {
        $_ENV['SUMMARIZER_ENABLED'] = 'false';
        self::bootKernel();

        $commandTester = new CommandTester(new Application(self::$kernel)->find('app:summarizer:queue-extraction'));
        $commandTester->execute([]);
        $commandTester->assertCommandIsSuccessful();
        static::assertStringContainsString('Auto-summarization is disabled', $commandTester->getDisplay());

        $page = static::getContainer()->get(PageRepository::class)->find(self::PAGE_TO_SUMMARIZE_ID);
        static::assertNotNull($page);
        static::assertSame(PageStatus::TO_SUMMARIZE, $page->status);

        $transport = static::getContainer()->get('messenger.transport.async');
        static::assertInstanceOf(InMemoryTransport::class, $transport);
        static::assertCount(0, $transport->getSent());
    }
}
