<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Controller\Admin;

use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentDefinitionQuery;
use CommerceAgents\Model\AgentOutboundMessageQuery;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Service\AgentDefinitionSeeder;
use CommerceAgents\Service\AgentMemoryManager;
use CommerceAgents\Service\AgentPresets;
use CommerceAgents\Service\Run\AgentRunQueue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\ModuleQuery;
use Thelia\Model\ProfileModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * End-to-end coverage of the "Agents IA" edit page: the prompt
 * preview, the "Memory" tab and its CRUD routes, rendered through the real
 * Twig templates and DI container (not just unit-level string assertions).
 */
final class AgentsControllerTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $factory = new FixtureFactory($this->getPropelConnection());
        $admin = $factory->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    protected function tearDown(): void
    {
        $this->injector->clear();
        parent::tearDown();
    }

    public function testEditPageOfTheShoppingAssistantRendersThePreviewAndTheMemoryTab(): void
    {
        $assistant = $this->requireAssistant(AgentDefinitionSeeder::SHOPPING_CODE);

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/%d/edit', $assistant->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('data-testid="agent-effective-prompt"', $html);
        self::assertStringNotContainsString('data-testid="agent-role-prompt-reset"', $html, 'a built-in assistant has no preset to go back to');
        self::assertStringContainsString('id="agent-memory"', $html);
        self::assertStringContainsString('data-testid="agent-memory-empty"', $html);
    }

    public function testEditPageOfAConfigurableAgentRendersThePreview(): void
    {
        $agent = $this->createAgentDefinition();

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/%d/edit', $agent->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('data-testid="agent-effective-prompt"', $html);
        self::assertStringContainsString('data-testid="agent-effective-prompt-text"', $html);
    }

    public function testTheResetToPresetButtonCarriesTheTextOfThePresetOfTheAgent(): void
    {
        $agent = $this->createAgentDefinition();
        $agent->setPresetCode(AgentPresets::STOCK_WATCH_RESTOCK)->save($this->getPropelConnection());

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/%d/edit', $agent->getId()));

        $button = $this->client->getCrawler()->filter('#agent-role-prompt-reset');
        self::assertSame(AgentPresets::find(AgentPresets::STOCK_WATCH_RESTOCK)['rolePrompt'], $button->attr('data-reset-value'));
    }

    #[DataProvider('agentsWithoutAPresetText')]
    public function testTheResetToPresetButtonIsHiddenWithoutATextToGoBackTo(?string $presetCode): void
    {
        $agent = $this->createAgentDefinition();
        $agent->setPresetCode($presetCode)->save($this->getPropelConnection());

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/%d/edit', $agent->getId()));

        self::assertCount(0, $this->client->getCrawler()->filter('#agent-role-prompt-reset'));
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function agentsWithoutAPresetText(): array
    {
        return ['made from no preset' => [null], 'made from a preset since removed' => ['removed-preset']];
    }

    public function testAddingAMemoryEntryThroughTheFormMakesItAppearInTheList(): void
    {
        $agent = $this->createAgentDefinition();
        $token = $this->csrfToken($agent->getId());

        $this->client->request('POST', \sprintf('/admin/module/CommerceAgents/agents/%d/memory/add', $agent->getId()), [
            '_token' => $token,
            'content' => 'The customer prefers email over SMS.',
        ]);

        self::assertSame(302, $this->client->getResponse()->getStatusCode());

        $this->client->followRedirect();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('The customer prefers email over SMS.', $html);
        self::assertStringContainsString('data-testid="agent-memory-table"', $html);
    }

    public function testTogglingAMemoryEntryDisablesIt(): void
    {
        $agent = $this->createAgentDefinition();
        $entry = $this->getService(AgentMemoryManager::class)->create($agent->getId(), 'Toggle me');
        $token = $this->csrfToken($agent->getId());

        $this->client->request('POST', \sprintf('/admin/module/CommerceAgents/agents/%d/memory/%d/toggle', $agent->getId(), $entry->getId()), [
            '_token' => $token,
        ]);

        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertFalse((bool) $this->getService(AgentMemoryManager::class)->listForAgent($agent->getId())[0]->getEnabled());
    }

    /**
     * The "apply automatically, without review" checkbox did nothing,
     * and the column is dropped now that every write waits for the approval of
     * the core. Posting the old field name must have no effect.
     */
    public function testSavingWithAutoApplyPostedHasNoEffect(): void
    {
        $agent = $this->createAgentDefinition();
        $token = $this->csrfToken($agent->getId());

        $this->client->request('POST', '/admin/module/CommerceAgents/agents/save', [
            '_token' => $token,
            'agent_id' => (string) $agent->getId(),
            'title' => 'Test agent',
            'role_prompt' => 'Watch stock levels.',
            'auto_apply' => '1',
        ]);

        self::assertSame(302, $this->client->getResponse()->getStatusCode());

        self::assertFalse(\CommerceAgents\Model\Map\AgentDefinitionTableMap::getTableMap()->hasColumn('auto_apply'), 'there is no column left for an agent to apply by itself');
        self::assertSame('Test agent', AgentDefinitionQuery::create()->findPk($agent->getId())->getTitle());
    }

    /**
     * The model and the monthly cap of an agent are the core's now (the range of
     * its usage decides the model, its budget the spend): neither field is offered.
     */
    public function testTheAgentFormOffersNoModelPickerAndNoBudgetField(): void
    {
        $agent = $this->createAgentDefinition();

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/%d/edit', $agent->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('data-testid="agent-model"', $html);
        self::assertStringNotContainsString('name="model"', $html);
        self::assertStringNotContainsString('monthly_budget_eur', $html);
    }

    public function testEditFormNoLongerRendersTheAutoApplyCheckbox(): void
    {
        $agent = $this->createAgentDefinition();

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/%d/edit', $agent->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('auto_apply', $html);
        self::assertStringNotContainsString('agent-auto-apply', $html);
    }

    public function testDeletingAMemoryEntryRemovesIt(): void
    {
        $agent = $this->createAgentDefinition();
        $entry = $this->getService(AgentMemoryManager::class)->create($agent->getId(), 'Delete me');
        $token = $this->csrfToken($agent->getId());

        $this->client->request('POST', \sprintf('/admin/module/CommerceAgents/agents/%d/memory/%d/delete', $agent->getId(), $entry->getId()), [
            '_token' => $token,
        ]);

        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->getService(AgentMemoryManager::class)->listForAgent($agent->getId()));
    }

    /**
     * the per-agent page renders a Conversation tab wired to the
     * agent-scoped chat endpoint (not the global merchant chat one) and a
     * Run history tab.
     */
    public function testShowPageRendersConversationAndRunHistoryTabsForAConfigurableAgent(): void
    {
        $agent = $this->createAgentDefinition();

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/%d', $agent->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('data-testid="commerceagents-agent-show-page"', $html);
        self::assertStringContainsString('id="merchant-chat"', $html);
        self::assertStringContainsString(\sprintf('/admin/module/CommerceAgents/agents/%d/chat', $agent->getId()), $html);
        self::assertStringContainsString('data-testid="agent-tab-runs"', $html);
    }

    /**
     * the registry must resolve to the generic pane -- never throw
     * -- for an agent with no preset_code and no granted capabilities
     * (createAgentDefinition() below is exactly that: from_scratch style).
     */
    public function testShowPageOfAnAgentWithNoPresetCodeRendersTheResultsTabWithoutError(): void
    {
        $agent = $this->createAgentDefinition();
        self::assertNull($agent->getPresetCode());

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/%d', $agent->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('data-testid="agent-tab-results"', $html);
        self::assertStringContainsString('data-testid="agent-pane-results"', $html);
        self::assertStringContainsString('data-testid="agent-results-empty"', $html);
    }

    /**
     * resolved a recognized preset_code to its own specialty
     * pane, still a stub back then. The real pane replaced that
     * stub with the real "Propositions à valider" pane -- assert its own
     * empty state now renders instead.
     */
    public function testShowPageOfAStockWatchAgentRendersItsSpecialtyResultsPane(): void
    {
        $agent = $this->createAgentDefinition();
        $agent->setPresetCode(AgentPresets::STOCK_WATCH_RESTOCK)->save($this->getPropelConnection());

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/%d', $agent->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('data-testid="agent-results-stock-watch-restock-empty"', $html);
    }

    /**
     * a real proposal for the current agent renders its
     * quantity change and a link to the approval console -- through the real
     * Twig template and DI container, not just SpecialtyPane unit coverage.
     */
    public function testShowPageOfAStockWatchAgentWithAProposalRendersItsQuantityChange(): void
    {
        $agent = $this->createAgentDefinition();
        $agent->setPresetCode(AgentPresets::STOCK_WATCH_RESTOCK)->save($this->getPropelConnection());

        $run = (new AgentRun())->setAgentDefinitionId($agent->getId())->setStatus(AgentRunQueue::STATUS_DONE);
        $run->save($this->getPropelConnection());
        $change = \CommerceAgents\Tests\Support\ApprovalRows::create(
            'commerceagents_update_stock',
            'product_sale_elements:1',
            ['pseRef' => 'SKU-42', 'quantity' => 2],
            ['quantity' => 30],
            correlationId: \CommerceAgents\Service\Approval\ToolApprovals::runCorrelation($run->getId()),
        );

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/%d', $agent->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString(\sprintf('data-testid="agent-results-proposal-%d"', $change->getId()), $html);
        self::assertStringContainsString('SKU-42', $html);
        self::assertStringNotContainsString('data-testid="agent-results-stub"', $html);
        self::assertStringContainsString(\sprintf('/admin/merchant-agent/changes?agentId=%d', $agent->getId()), $html);
    }

    public function testShowPageHidesTheProposalOfAToolTheAdministratorHoldsNoRightOn(): void
    {
        $agent = $this->createAgentDefinition();
        $agent->setPresetCode(AgentPresets::STOCK_WATCH_RESTOCK)->save($this->getPropelConnection());
        $run = (new AgentRun())->setAgentDefinitionId($agent->getId())->setStatus(AgentRunQueue::STATUS_DONE);
        $run->save($this->getPropelConnection());
        \CommerceAgents\Tests\Support\ApprovalRows::create(
            'commerceagents_update_stock',
            'product_sale_elements:1',
            ['pseRef' => 'SKU-HIDDEN', 'quantity' => 2],
            ['quantity' => 30],
            correlationId: \CommerceAgents\Service\Approval\ToolApprovals::runCorrelation($run->getId()),
        )->setAclAccess(AccessManager::UPDATE)->save();
        $this->injector->setAdmin(\CommerceAgents\Tests\Support\ModuleViewer::create($this->getPropelConnection()));

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/%d', $agent->getId()));

        self::assertStringNotContainsString('SKU-HIDDEN', (string) $this->client->getResponse()->getContent());
    }

    /**
     * a run history that is not a raw log — a typed status per
     * row, and a callout pointing to the proposal review screen for the
     * two presets that stage changes (review drafts, restock proposals).
     */
    public function testShowPageOfACustomerReviewsReplyAgentListsItsRunsAndLinksToProposals(): void
    {
        $agent = $this->createAgentDefinition();
        $agent->setPresetCode(AgentPresets::CUSTOMER_REVIEWS_REPLY)->save($this->getPropelConnection());

        $run = new AgentRun();
        $run
            ->setAgentDefinitionId($agent->getId())
            ->setStatus(AgentRunQueue::STATUS_DONE)
            ->setStartedAt(new \DateTimeImmutable('-10 minutes'))
            ->setFinishedAt(new \DateTimeImmutable('-9 minutes'))
            ->setSummary('Replied to 3 reviews.')
            ->save($this->getPropelConnection());

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/%d', $agent->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('data-testid="agent-recent-runs"', $html);
        self::assertStringContainsString('data-testid="agent-proposals-callout"', $html);
        self::assertStringContainsString(\sprintf('/admin/merchant-agent/changes?agentId=%d', $agent->getId()), $html);
    }

    /**
     * a real review-reply proposal renders the original
     * review and the agent's draft as readable text -- through the real Twig
     * template and DI container, never a raw json_encode dump.
     */
    public function testShowPageOfACustomerReviewsReplyAgentWithAProposalRendersTheReviewAndDraft(): void
    {
        if (!class_exists(\Comment\Model\Comment::class)) {
            self::markTestSkipped('The Comment module is not installed.');
        }

        $agent = $this->createAgentDefinition();
        $agent->setPresetCode(AgentPresets::CUSTOMER_REVIEWS_REPLY)->save($this->getPropelConnection());

        $factory = new FixtureFactory($this->getPropelConnection());
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $comment = new \Comment\Model\Comment();
        $comment
            ->setUsername('Jane')
            ->setEmail('jane@example.com')
            ->setRef('product')
            ->setRefId($product->getId())
            ->setContent('Great product, fast delivery!')
            ->setRating(4)
            ->setStatus(\Comment\Model\Comment::ACCEPTED)
            ->save($this->getPropelConnection());

        $run = (new AgentRun())->setAgentDefinitionId($agent->getId())->setStatus(AgentRunQueue::STATUS_DONE);
        $run->save($this->getPropelConnection());
        $change = \CommerceAgents\Tests\Support\ApprovalRows::create(
            'commerceagents_draft_review_reply',
            'review:'.$comment->getId(),
            ['content' => $comment->getContent(), 'rating' => 4],
            ['reply' => 'Merci pour votre retour !'],
            correlationId: \CommerceAgents\Service\Approval\ToolApprovals::runCorrelation($run->getId()),
        );

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/%d', $agent->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString(\sprintf('data-testid="agent-results-proposal-%d"', $change->getId()), $html);
        self::assertStringContainsString('Great product, fast delivery!', $html);
        self::assertStringContainsString('Merci pour votre retour !', $html);
        self::assertStringNotContainsString('data-testid="agent-results-stub"', $html);
        self::assertStringNotContainsString('json_encode', $html);
    }

    public function testShowPageOfAnAgentWithNoStagedChangesPresetHasNoProposalsCallout(): void
    {
        $agent = $this->createAgentDefinition();

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/%d', $agent->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('data-testid="agent-proposals-callout"', $html);
    }

    public function testShowPageOfAnUnknownAgentReturns404(): void
    {
        $this->client->request('GET', '/admin/module/CommerceAgents/agents/999999');

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testAgentCardOnTheListPageLinksToItsShowPage(): void
    {
        $agent = $this->createAgentDefinition();

        $this->assertPageRenders('/admin/module/CommerceAgents/agents');

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString(\sprintf('/admin/module/CommerceAgents/agents/%d"', $agent->getId()), $html);
    }

    public function testResendingAReportNeedsTheRightToUpdateTheModule(): void
    {
        $agent = $this->createAgentDefinition();
        $run = (new AgentRun())->setAgentDefinitionId($agent->getId())->setStatus(AgentRunQueue::STATUS_DONE)->setSummary('Report');
        $run->save($this->getPropelConnection());
        $token = $this->csrfToken($agent->getId());

        $factory = new FixtureFactory($this->getPropelConnection());
        $profile = $factory->profile();
        $factory->profileResource($profile, 'admin.home', [AccessManager::VIEW]);
        $access = new AccessManager(0);
        $access->build([AccessManager::VIEW]);
        (new ProfileModule())
            ->setProfileId($profile->getId())
            ->setModuleId(ModuleQuery::create()->findOneByCode('CommerceAgents')->getId())
            ->setAccess($access->getAccessValue())
            ->save($this->getPropelConnection());
        $viewer = $factory->admin(['profile' => $profile]);
        $viewer->eraseCredentials();
        $this->injector->setAdmin($viewer);

        $this->client->request('POST', \sprintf('/admin/module/CommerceAgents/agents/%d/results/%d/resend', $agent->getId(), $run->getId()), ['_token' => $token]);

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertSame(0, AgentOutboundMessageQuery::create()->filterByAgentRunId($run->getId())->count());
    }

    private function requireAssistant(string $code): AgentDefinition
    {
        $definition = AgentDefinitionQuery::create()->filterByCode($code)->findOne();
        self::assertNotNull($definition, \sprintf('AgentDefinitionSeeder must have seeded "%s"', $code));

        return $definition;
    }

    private function createAgentDefinition(): AgentDefinition
    {
        $definition = new AgentDefinition();
        $definition
            ->setCode('agent-'.uniqid())
            ->setTitle('Test agent')
            ->setRolePrompt('Watch stock levels.')
            ->setEnabled(1)
            ->save($this->getPropelConnection());

        return $definition;
    }

    private function csrfToken(int $agentId): string
    {
        $this->client->request('GET', \sprintf('/admin/module/CommerceAgents/agents/%d/edit', $agentId));
        $crawler = $this->client->getCrawler();

        return (string) $crawler->filter('#agent-form input[name="_token"]')->attr('value');
    }
}
