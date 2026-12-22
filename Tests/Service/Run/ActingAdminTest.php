<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Run;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Agent\Tool\Capability;
use CommerceAgents\Agent\Tool\ToolRegistry;
use CommerceAgents\Model\AgentCapability;
use CommerceAgents\Model\AgentConversationQuery;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentDefinitionQuery;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Model\Map\AgentDefinitionTableMap;
use CommerceAgents\Service\AgentDefinitionManager;
use CommerceAgents\Service\AgentMemoryManager;
use CommerceAgents\Service\ConversationService;
use CommerceAgents\Service\Locale\AssistantLocaleResolver;
use CommerceAgents\Service\Run\AgentRunner;
use CommerceAgents\Service\Run\AgentRunQueue;
use CommerceAgents\Service\Shopping\TheliaNewsletterGateway;
use CommerceAgents\Service\SystemPromptFactory;
use CommerceAgents\Tests\Support\FakeActorResolver;
use CommerceAgents\Tests\Support\FakeAiGateway;
use CommerceAgents\Tests\Support\LogsInAdmin;
use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Log\NullLogger;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiToolRegistryInterface;
use Thelia\Model\AdminQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * An agent acts for the administrator who saved it: a scheduled run or one fired by an event is offered the tools
 * that administrator holds the rights to, narrowed by the capabilities of the agent, and nothing without him.
 */
final class ActingAdminTest extends IntegrationTestCase
{
    use LogsInAdmin;

    private FakeAiGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = new FakeAiGateway();
    }

    protected function tearDown(): void
    {
        $this->logOutAdmin();
        AgentDefinitionQuery::create()->filterByCode('acting-test-%', Criteria::LIKE)->delete();
        AgentConversationQuery::create()->filterBySessionRef('agent_run:%')->delete();

        parent::tearDown();
    }

    private function manager(): AgentDefinitionManager
    {
        return $this->getService(AgentDefinitionManager::class);
    }

    private function runner(?ToolRegistry $localTools = null): AgentRunner
    {
        return new AgentRunner(
            new AgentRuntime($this->gateway, $this->getService(AiToolRegistryInterface::class), $localTools ?? new ToolRegistry(), new FakeActorResolver()),
            $this->getService(ConversationService::class),
            $this->getService(SystemPromptFactory::class),
            $this->getService(AgentMemoryManager::class),
            new NullLogger(),
            $this->getService(AssistantLocaleResolver::class),
            new TheliaNewsletterGateway(),
        );
    }

    /**
     * @param list<string> $capabilities
     */
    private function scheduledRunOf(?int $actingAdminId, array $capabilities): AgentRun
    {
        $definition = (new AgentDefinition())->setCode('acting-test-'.uniqid())->setTitle('Acting test')->setEnabled(1)->setActingAdminId($actingAdminId);
        $definition->save($this->getPropelConnection());
        foreach ($capabilities as $capability) {
            (new AgentCapability())->setAgentDefinitionId($definition->getId())->setCapability($capability)->save($this->getPropelConnection());
        }

        $run = (new AgentRun())->setAgentDefinitionId($definition->getId())->setStatus(AgentRunQueue::STATUS_QUEUED)->setContext('{"trigger":"cron"}');
        $run->save($this->getPropelConnection());

        return $run;
    }

    /**
     * @return list<string> the tools of the module the gateway was offered
     */
    private function offeredToTheModel(): array
    {
        $names = array_map(static fn ($tool): string => $tool->name, $this->gateway->requests[0]->tools);
        $names = array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'commerceagents_')));
        sort($names);

        return $names;
    }

    public function testSavingADefinitionRecordsTheAdministratorWhoIsLoggedIn(): void
    {
        $factory = $this->createFixtureFactory();
        $marie = $factory->admin(['login' => 'marie']);
        $paul = $factory->admin(['login' => 'paul']);

        $this->logInAsAdmin($marie);
        $definition = $this->manager()->save(null, $this->data());
        self::assertSame($marie->getId(), $definition->getActingAdminId());

        $this->logInAsAdmin($paul);
        $definition = $this->manager()->save($definition->getId(), $this->data());
        self::assertSame($paul->getId(), $definition->getActingAdminId(), 'the administrator who saves the definition now is the one it acts for');
    }

    public function testSavingWithoutAnAdministratorGuessesNoOne(): void
    {
        $definition = $this->manager()->save(null, $this->data());

        self::assertNull($definition->getActingAdminId());
    }

    public function testAScheduledRunActsForTheAdministratorOfTheDefinitionAndIsOfferedHisTools(): void
    {
        $admin = $this->createFixtureFactory()->admin();
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));

        $this->runner()->executeRun($this->scheduledRunOf($admin->getId(), [Capability::CATALOG_READ, Capability::ORDERS_READ]));

        $request = $this->gateway->requests[0];
        self::assertSame('admin', $request->actor->type->value);
        self::assertSame((string) $admin->getId(), $request->actor->identifier);
        self::assertContains('commerceagents_get_inventory', $this->offeredToTheModel());
        self::assertContains('commerceagents_get_customer_orders', $this->offeredToTheModel());
    }

    public function testASuperAdministratorDoesNotGiveTheAgentEveryTool(): void
    {
        $admin = $this->createFixtureFactory()->admin();
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));

        $this->runner()->executeRun($this->scheduledRunOf($admin->getId(), [Capability::ANALYTICS_READ]));

        self::assertSame(['commerceagents_get_analytics', 'commerceagents_get_campaigns', 'commerceagents_get_sales_velocity'], $this->offeredToTheModel());
    }

    public function testAnAdministratorWithFewRightsGivesTheAgentFewTools(): void
    {
        $admin = $this->createFixtureFactory()->restrictedAdmin([AdminResources::PRODUCT => [AccessManager::VIEW]]);
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));

        $this->runner()->executeRun($this->scheduledRunOf($admin->getId(), [Capability::CATALOG_READ, Capability::ORDERS_READ]));

        self::assertSame(['commerceagents_get_inventory', 'commerceagents_get_listings', 'commerceagents_get_pricing'], $this->offeredToTheModel(), 'the order tool needs a right this administrator does not hold');
    }

    public function testADefinitionWhoseAdministratorWasDeletedIsOfferedNoToolOfTheRegistry(): void
    {
        $admin = $this->createFixtureFactory()->admin();
        $run = $this->scheduledRunOf($admin->getId(), [Capability::CATALOG_READ]);
        AdminQuery::create()->filterById($admin->getId())->delete();
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));

        AgentDefinitionTableMap::clearInstancePool();
        self::assertNull(AgentDefinitionQuery::create()->findPk($run->getAgentDefinitionId())?->getActingAdminId(), 'the foreign key empties the column');
        $this->runner()->executeRun($run);

        self::assertSame('system', $this->gateway->requests[0]->actor?->type->value);
        self::assertSame([], $this->offeredToTheModel());
    }

    /**
     * The tools of the visitor (cart, checkout, own orders) act with his session: a run has none, so the
     * capabilities of the agent never offer them, and an agent without administrator is offered nothing at all.
     */
    public function testARunWithoutAnAdministratorIsOfferedNoToolAtAll(): void
    {
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));

        $this->runner($this->getService(ToolRegistry::class))->executeRun($this->scheduledRunOf(null, Capability::ALL));

        self::assertSame([], array_map(static fn ($tool): string => $tool->name, $this->gateway->requests[0]->tools));
    }

    public function testARunIsNeverOfferedTheCartOfAVisitor(): void
    {
        $admin = $this->createFixtureFactory()->admin();
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));

        $this->runner($this->getService(ToolRegistry::class))->executeRun($this->scheduledRunOf($admin->getId(), Capability::ALL));

        $names = array_map(static fn ($tool): string => $tool->name, $this->gateway->requests[0]->tools);
        self::assertNotContains('add_to_cart', $names);
        self::assertNotContains('prepare_checkout', $names);
    }

    public function testAManualRunActsForTheAdministratorWhoStartedIt(): void
    {
        $factory = $this->createFixtureFactory();
        $owner = $factory->admin();
        $starter = $factory->admin();
        $run = $this->scheduledRunOf($owner->getId(), [Capability::CATALOG_READ]);
        $run->setContext(json_encode(['trigger' => 'manual', 'admin_id' => $starter->getId()]))->save($this->getPropelConnection());
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));

        $this->runner()->executeRun($run);

        self::assertSame((string) $starter->getId(), $this->gateway->requests[0]->actor?->identifier);
    }

    /**
     * @return array<string, mixed>
     */
    private function data(): array
    {
        return ['title' => 'Acting test '.uniqid(), 'description' => '', 'rolePrompt' => '', 'enabled' => false, 'capabilities' => [], 'triggers' => [], 'channels' => []];
    }
}
