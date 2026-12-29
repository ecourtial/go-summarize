<?php

declare(strict_types=1);

namespace App\Service\Summarizer;

use App\Entity\Page;
use App\Enum\PageStatus;
use App\Exception\SummarizerException;
use App\Repository\PageRepository;
use Doctrine\ORM\EntityManagerInterface;
use League\CommonMark\CommonMarkConverter;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

/**
 * Emails to SUMMARY_DIGEST_RECIPIENT the summaries not sent yet (title, URL and summary of each page), followed by
 * the TO_READ pages (title and URL), which become DONE once sent.
 *
 * Summaries are untrusted (produced from third-party pages): the Markdown is rendered with raw HTML escaped
 * and unsafe links (javascript:, data:...) removed, and the page URL is only linked when it is http(s).
 */
final readonly class SummaryDigestMailer
{
    public const int MAX_PAGES_PER_SECTION = 50;

    public function __construct(
        private PageRepository $pageRepository,
        private EntityManagerInterface $entityManager,
        private MailerInterface $mailer,
        private LoggerInterface $summarizerLogger,
        #[Autowire(env: 'SUMMARY_DIGEST_RECIPIENT')]
        private string $recipient,
        #[Autowire(env: 'MAILER_FROM')]
        private string $sender,
    ) {
    }

    public function isEnabled(): bool
    {
        return '' !== trim($this->recipient);
    }

    /**
     * Sends as many emails as needed, with at most MAX_PAGES_PER_SECTION pages in each section. Pages are
     * only updated (summaryEmailedAt, or TO_READ -> DONE) once their email is sent.
     *
     * @return array{summaries: int, toRead: int} Number of pages emailed in each section
     *
     * @throws SummarizerException         on misconfiguration
     * @throws TransportExceptionInterface if an email cannot be sent (its pages will be sent on the next run)
     */
    public function send(): array
    {
        if ('' === trim($this->sender)) {
            throw new SummarizerException('The summary digest is enabled but MAILER_FROM is empty.');
        }

        $converter = new CommonMarkConverter([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
        ]);

        $sent = ['summaries' => 0, 'toRead' => 0];
        while (true) {
            $summarizedPages = $this->pageRepository->findSummariesToEmail(self::MAX_PAGES_PER_SECTION);
            $pagesToRead = $this->pageRepository->findByStatus(PageStatus::TO_READ, self::MAX_PAGES_PER_SECTION);
            if ([] === $summarizedPages && [] === $pagesToRead) {
                return $sent;
            }

            $summaryBlocks = array_map(
                fn (Page $page): array => [
                    ...$this->describePage($page),
                    'summary' => (string) $page->summary,
                    'summaryHtml' => $converter->convert((string) $page->summary)->getContent(),
                ],
                $summarizedPages,
            );

            $email = new TemplatedEmail()
                ->from(Address::create($this->sender))
                ->to(Address::create($this->recipient))
                ->subject($this->buildSubject(count($summarizedPages), count($pagesToRead)))
                ->htmlTemplate('email/summary_digest.html.twig')
                ->textTemplate('email/summary_digest.txt.twig')
                ->context([
                    'summaries' => $summaryBlocks,
                    'pagesToRead' => array_map($this->describePage(...), $pagesToRead),
                ]);

            $this->mailer->send($email);

            $now = new \DateTime();
            foreach ($summarizedPages as $page) {
                $page->summaryEmailedAt = $now;
            }
            foreach ($pagesToRead as $page) {
                $page->status = PageStatus::DONE;
                $page->processedAt = $now;
            }
            $this->entityManager->flush();

            $sent['summaries'] += count($summarizedPages);
            $sent['toRead'] += count($pagesToRead);
            $this->summarizerLogger->info('Summary digest sent.', [
                'summaries' => count($summarizedPages),
                'toRead' => count($pagesToRead),
            ]);
        }
    }

    /**
     * @return array{title: string, url: string, linkable: bool}
     */
    private function describePage(Page $page): array
    {
        return [
            'title' => $page->title,
            'url' => $page->url,
            'linkable' => 1 === preg_match('~^https?://~i', $page->url),
        ];
    }

    private function buildSubject(int $summaryCount, int $toReadCount): string
    {
        $parts = [];
        if ($summaryCount > 0) {
            $parts[] = sprintf('%d new summar%s', $summaryCount, 1 === $summaryCount ? 'y' : 'ies');
        }
        if ($toReadCount > 0) {
            $parts[] = sprintf('%d page%s to read', $toReadCount, 1 === $toReadCount ? '' : 's');
        }

        return 'GoSummarize: '.implode(', ', $parts);
    }
}
