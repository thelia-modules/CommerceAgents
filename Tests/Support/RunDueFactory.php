<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Service\AgentMemoryManager;
use CommerceAgents\Service\ConversationService;
use CommerceAgents\Service\Locale\AssistantLocaleResolver;
use CommerceAgents\Service\Run\AgentRunner;
use CommerceAgents\Service\Run\AgentRunQueue;
use CommerceAgents\Service\Run\RunDueService;
use CommerceAgents\Service\Shopping\TheliaNewsletterGateway;
use CommerceAgents\Service\SystemPromptFactory;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The services that drain the queue, built the same way by a test and by the other process it starts.
 */
final class RunDueFactory
{
    /** Before any schedule of a trigger: a pass at that date queues nothing and only drains. */
    public const NOW = '2000-01-01 12:00:00';

    public static function runner(ContainerInterface $container, AgentRuntime $runtime): AgentRunner
    {
        return new AgentRunner(
            $runtime,
            $container->get(ConversationService::class),
            $container->get(SystemPromptFactory::class),
            $container->get(AgentMemoryManager::class),
            new NullLogger(),
            $container->get(AssistantLocaleResolver::class),
            new TheliaNewsletterGateway(),
        );
    }

    /**
     * `$applicationSecret` is the one of another shop of the same server, when a test needs one.
     */
    public static function runDueService(ContainerInterface $container, AgentRuntime $runtime, ?string $applicationSecret = null): RunDueService
    {
        return new RunDueService(
            $container->get(AgentRunQueue::class),
            self::runner($container, $runtime),
            $container->get('lock.factory'),
            $applicationSecret ?? (string) $container->getParameter('kernel.secret'),
        );
    }
}
