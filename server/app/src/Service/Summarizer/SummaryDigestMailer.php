<?php

declare(strict_types=1);

namespace App\Service\Summarizer;

use App\Entity\Page;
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
 * Emails the summaries not sent yet (title, URL and summary of each page) to SUMMARY_DIGEST_RECIPIENT.
 *
 * Summaries are untrusted (produced from third-party pages): the Markdown is rendered with raw HTML escaped
 * and unsafe links (javascript:, data:...) removed, and the page URL is only linked when it is http(s).
 */
final readonly class SummaryDigestMailer
{
    public const int MAX_PAGES_PER_EMAIL = 50;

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
     * Sends one email per MAX_PAGES_PER_EMAIL pages. A page is marked as emailed once its email is sent.
     *
     * @return int Number of pages emailed
     *
     * @throws SummarizerException         on misconfiguration
     * @throws TransportExceptionInterface if an email cannot be sent (its pages will be sent on the next run)
     */
    public function send(): int
    {
        if ('' === trim($this->sender)) {
            throw new SummarizerException('The summary digest is enabled but MAILER_FROM is empty.');
        }

        $converter = new CommonMarkConverter([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
        ]);

        $count = 0;
        while ([] !== $pages = $this->pageRepository->findSummariesToEmail(self::MAX_PAGES_PER_EMAIL)) {
            $blocks = array_map(
                static fn (Page $page): array => [
                    'title' => $page->title,
                    'url' => $page->url,
                    'linkable' => 1 === preg_match('~^https?://~i', $page->url),
                    'summary' => (string) $page->summary,
                    'summaryHtml' => $converter->convert((string) $page->summary)->getContent(),
                ],
                $pages,
            );

            $email = new TemplatedEmail()
                ->from(Address::create($this->sender))
                ->to(Address::create($this->recipient))
                ->subject(sprintf('GoSummarize: %d new summar%s', count($pages), 1 === count($pages) ? 'y' : 'ies'))
                ->htmlTemplate('email/summary_digest.html.twig')
                ->textTemplate('email/summary_digest.txt.twig')
                ->context(['pages' => $blocks]);

            $this->mailer->send($email);

            $now = new \DateTime();
            foreach ($pages as $page) {
                $page->summaryEmailedAt = $now;
            }
            $this->entityManager->flush();

            $count += count($pages);
            $this->summarizerLogger->info('Summary digest sent.', ['pages' => count($pages)]);
        }

        return $count;
    }
}
