<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Factory;

use A2aForge\Core\AgentCardData;
use A2aForge\Core\AgentCardProviderInterface;
use A2aForge\Core\StaticAgentCardProvider;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;

use function is_array;
use function is_string;
use function trim;

/**
 * Creates the static A2A agent card provider from configuration.
 */
final class ConfigurableAgentCardProviderFactory
{
    public function __invoke(ContainerInterface $container): AgentCardProviderInterface
    {
        $config = $container->get('config');

        if (! is_array($config)) {
            throw new InvalidArgumentException('Application configuration must be an array.');
        }

        $section = $config['a2a-forge'] ?? [];

        if (! is_array($section)) {
            throw new InvalidArgumentException(
                'Configuration "a2a-forge" must be an array.',
            );
        }

        $agentId = $section['agent_id'] ?? null;

        if (! is_string($agentId) || trim($agentId) === '') {
            throw new InvalidArgumentException(
                'Configuration "a2a-forge.agent_id" must be a non-empty string.',
            );
        }

        $cardConfig = $section['card'] ?? [];

        if (! is_array($cardConfig)) {
            throw new InvalidArgumentException(
                'Configuration "a2a-forge.card" must be an array.',
            );
        }

        return new StaticAgentCardProvider(
            AgentCardData::fromArray($cardConfig),
            $agentId,
        );
    }
}
