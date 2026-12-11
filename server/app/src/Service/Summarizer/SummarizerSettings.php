<?php

declare(strict_types=1);

namespace App\Service\Summarizer;

use App\Exception\SummarizerException;
use App\Service\Summarizer\Provider\SummarizerProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Feature flag (SUMMARIZER_ENABLED) and selection of the "summarizing third party" (SUMMARIZER_PROVIDER).
 */
final readonly class SummarizerSettings
{
    /**
     * @param iterable<SummarizerProviderInterface> $providers
     */
    public function __construct(
        #[Autowire(env: 'bool:SUMMARIZER_ENABLED')]
        public bool $enabled,
        #[Autowire(env: 'SUMMARIZER_PROVIDER')]
        public string $providerName,
        #[AutowireIterator(SummarizerProviderInterface::TAG)]
        private iterable $providers,
    ) {
    }

    /**
     * @throws SummarizerException when the provider is unknown or not properly configured
     */
    public function getProvider(): SummarizerProviderInterface
    {
        foreach ($this->providers as $provider) {
            if ($provider->getName() === $this->providerName) {
                $provider->assertConfigured();

                return $provider;
            }
        }

        throw new SummarizerException(sprintf('Unknown summarizer provider "%s" (SUMMARIZER_PROVIDER).', $this->providerName));
    }
}
