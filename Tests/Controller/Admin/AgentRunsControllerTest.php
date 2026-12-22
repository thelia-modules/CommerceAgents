<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Controller\Admin;

use CommerceAgents\Model\AgentActionLog;
use CommerceAgents\Model\AgentConversation;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\Run\AgentRunQueue;
use CommerceAgents\Tests\Support\ApprovalRows;
use CommerceAgents\Tests\Support\ModuleViewer;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Translation\Translator;
use Thelia\Model\AiToolApproval;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * End-to-end coverage of the "Run history" screen: the
 * `agent_run` list with its agent/status filters, and the detail page that
 * surfaces the full summary/error plus anything linked via conversation_id.
 */
final class AgentRunsControllerTest extends WebIntegrationTestCase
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

    public function testListPageShowsRunsMostRecentFirst(): void
    {
        $agent = $this->createAgentDefinition('Antichronological order agent');
        $older = $this->createRun($agent, AgentRunQueue::STATUS_DONE, new \DateTimeImmutable('-2 hours'));
        $newer = $this->createRun($agent, AgentRunQueue::STATUS_DONE, new \DateTimeImmutable('-10 minutes'));

        $this->assertPageRenders('/admin/module/CommerceAgents/agents/runs');

        $html = (string) $this->client->getResponse()->getContent();
        $posNewer = strpos($html, 'data-testid="commerceagents-run-'.$newer->getId().'"');
        $posOlder = strpos($html, 'data-testid="commerceagents-run-'.$older->getId().'"');
        self::assertNotFalse($posNewer);
        self::assertNotFalse($posOlder);
        self::assertLessThan($posOlder, $posNewer, 'the most recently started run must be listed first');
    }

    public function testListPageFiltersByAgent(): void
    {
        $agentA = $this->createAgentDefinition('Agent A');
        $agentB = $this->createAgentDefinition('Agent B');
        $runA = $this->createRun($agentA, AgentRunQueue::STATUS_DONE, new \DateTimeImmutable('-1 hour'));
        $runB = $this->createRun($agentB, AgentRunQueue::STATUS_DONE, new \DateTimeImmutable('-1 hour'));

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/runs?agentId=%d', $agentA->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('data-testid="commerceagents-run-'.$runA->getId().'"', $html);
        self::assertStringNotContainsString('data-testid="commerceagents-run-'.$runB->getId().'"', $html);
    }

    public function testListPageFiltersByStatus(): void
    {
        $agent = $this->createAgentDefinition('Status filter agent');
        $failed = $this->createRun($agent, AgentRunQueue::STATUS_FAILED, new \DateTimeImmutable('-1 hour'));
        $done = $this->createRun($agent, AgentRunQueue::STATUS_DONE, new \DateTimeImmutable('-1 hour'));

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/runs?status=%s', AgentRunQueue::STATUS_FAILED));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('data-testid="commerceagents-run-'.$failed->getId().'"', $html);
        self::assertStringNotContainsString('data-testid="commerceagents-run-'.$done->getId().'"', $html);
    }

    public function testDetailPageShowsTheFullErrorOfAFailedRun(): void
    {
        $agent = $this->createAgentDefinition('Failing agent');
        // Longer than the ~150 char excerpt shown on the list page: the
        // detail page must not truncate it.
        $longError = trim(str_repeat('boom ', 60));
        $run = $this->createRun($agent, AgentRunQueue::STATUS_FAILED, new \DateTimeImmutable('-5 minutes'), error: $longError);

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/runs/%d', $run->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($longError, $html);
    }

    /**
     * a run that recovers from a failed tool call (e.g. the LLM
     * tried an unknown tool) still finishes STATUS_DONE with `error` set to
     * the recovered warning — the list must not badge it as a plain,
     * indistinguishable "Success" the way it used to.
     */
    public function testListPageBadgesADoneRunWithARecoveredToolFailureAsWarningNotPlainSuccess(): void
    {
        $agent = $this->createAgentDefinition('Recovered warning agent');
        $clean = $this->createRun($agent, AgentRunQueue::STATUS_DONE, new \DateTimeImmutable('-1 hour'));
        $withWarning = $this->createRun($agent, AgentRunQueue::STATUS_DONE, new \DateTimeImmutable('-30 minutes'), error: 'Unknown tool "report"');

        $this->assertPageRenders('/admin/module/CommerceAgents/agents/runs');

        $html = (string) $this->client->getResponse()->getContent();
        $rowClean = self::extractRow($html, $clean->getId());
        $rowWithWarning = self::extractRow($html, $withWarning->getId());

        self::assertStringContainsString('text-bg-success', $rowClean);
        self::assertStringNotContainsString('text-bg-warning', $rowClean);
        self::assertStringContainsString('text-bg-warning', $rowWithWarning);
        self::assertStringNotContainsString('text-bg-danger', $rowWithWarning);
    }

    public function testARunSkippedForWantOfConsentIsNotShownAsInProgressNorAsFailed(): void
    {
        $agent = $this->createAgentDefinition('Skipped consent agent');
        $skipped = $this->createRun($agent, AgentRunQueue::STATUS_SKIPPED_CONSENT, new \DateTimeImmutable('-5 minutes'));
        $label = $this->getService(Translator::class)->trans('Skipped: no consent', [], 'commerceagents');

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/runs?status=%s', AgentRunQueue::STATUS_SKIPPED_CONSENT));

        $html = (string) $this->client->getResponse()->getContent();
        $row = self::extractRow($html, $skipped->getId());
        self::assertStringContainsString('text-bg-secondary', $row);
        self::assertStringContainsString(htmlspecialchars($label), $row);
        self::assertStringContainsString('value="'.AgentRunQueue::STATUS_SKIPPED_CONSENT.'" selected', $html);
    }

    public function testARunStoppedByTheDailyCapReadsAsSuchInTheHistory(): void
    {
        $agent = $this->createAgentDefinition('Capped agent');
        $this->createRun($agent, AgentRunQueue::STATUS_SKIPPED_CAP, new \DateTimeImmutable('-5 minutes'));

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/runs?status=%s', AgentRunQueue::STATUS_SKIPPED_CAP));

        $label = $this->getService(Translator::class)->trans('Skipped: daily limit reached', [], 'commerceagents');
        $html = html_entity_decode((string) $this->client->getResponse()->getContent(), \ENT_QUOTES | \ENT_HTML5);
        self::assertStringContainsString($label, $html);
        self::assertStringContainsString('value="'.AgentRunQueue::STATUS_SKIPPED_CAP.'" selected', $html);
    }

    public function testDetailPageHidesAProposalFromAnAdministratorWithoutTheRightOfItsTool(): void
    {
        $agent = $this->createAgentDefinition('Hidden proposal agent');
        $run = $this->createRun($agent, AgentRunQueue::STATUS_DONE, new \DateTimeImmutable('-5 minutes'), summary: 'Done');
        ApprovalRows::create('commerceagents_update_stock', 'product_sale_elements:77', ['quantity' => 3], ['quantity' => 10], correlationId: ToolApprovals::runCorrelation($run->getId()))
            ->setAclAccess(AccessManager::UPDATE)->save();
        $this->injector->setAdmin(ModuleViewer::create($this->getPropelConnection()));

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/runs/%d', $run->getId()));

        self::assertStringNotContainsString('product_sale_elements:77', (string) $this->client->getResponse()->getContent());
    }

    public function testDetailPageShowsTheFullSummaryAndLinkedActionsAndChanges(): void
    {
        $agent = $this->createAgentDefinition('Summary agent');
        $conversation = (new AgentConversation())->setType('agent')->setSessionRef('test:'.uniqid('', true));
        $conversation->save($this->getPropelConnection());

        $longSummary = trim(str_repeat('did stuff ', 30));
        $run = $this->createRun($agent, AgentRunQueue::STATUS_DONE, new \DateTimeImmutable('-5 minutes'), summary: $longSummary, conversationId: $conversation->getId());

        (new AgentActionLog())
            ->setToolName('commerceagents_get_customer_orders')
            ->setStatus('success')
            ->setChannel('agent')
            ->setConversationId($conversation->getId())
            ->setAgentDefinitionId($agent->getId())
            ->setArguments(json_encode(['customerId' => 42], \JSON_THROW_ON_ERROR))
            ->save($this->getPropelConnection());

        (new AiToolApproval())
            ->setToolName('commerceagents_update_stock')
            ->setModule('commerceagents')
            ->setAclResource('admin.product')
            ->setAclAccess('update')
            ->setTarget('product_sale_elements:7')
            ->setSummary('Stock of PSE 7')
            ->setOriginalArguments('{}')
            ->setArguments('{}')
            ->setBeforeState(json_encode(['quantity' => 3], \JSON_THROW_ON_ERROR))
            ->setAfterState(json_encode(['quantity' => 10], \JSON_THROW_ON_ERROR))
            ->setStatus('pending')
            ->setChannel('gateway')
            ->setCorrelationId(ToolApprovals::runCorrelation($run->getId()))
            ->setProposedByType('system')
            ->setProposedByHash(str_repeat('a', 64))
            ->setExpiresAt(new \DateTime('+1 day'))
            ->save($this->getPropelConnection());

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/runs/%d', $run->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($longSummary, $html);
        self::assertStringContainsString('data-testid="commerceagents-run-action-logs"', $html);
        self::assertStringContainsString('commerceagents_get_customer_orders', $html);
        self::assertStringContainsString('data-testid="commerceagents-run-staged-changes"', $html);
        self::assertStringContainsString('commerceagents_update_stock', $html);
        self::assertStringContainsString('product_sale_elements:7', $html);
    }

    public function testDetailPageHidesTheArgumentsAndTheErrorOfAnActionToAnAdministratorWithoutTheRightOfItsTool(): void
    {
        $run = $this->createRunWithActionLog();
        $this->injector->setAdmin(ModuleViewer::create($this->getPropelConnection()));

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/runs/%d', $run->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('commerceagents_get_customer_orders', $html);
        self::assertStringContainsString('data-testid="commerceagents-run-action-log-hidden"', $html);
        self::assertStringNotContainsString('secret-customer-4242', $html);
        self::assertStringNotContainsString('secret-failure-detail', $html);
    }

    public function testDetailPageShowsTheArgumentsAndTheErrorOfAnActionToAnAdministratorWhoHoldsTheRightOfItsTool(): void
    {
        $run = $this->createRunWithActionLog();
        $this->injector->setAdmin(ModuleViewer::create($this->getPropelConnection(), [AdminResources::ORDER => [AccessManager::VIEW]]));

        $this->assertPageRenders(\sprintf('/admin/module/CommerceAgents/agents/runs/%d', $run->getId()));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('secret-customer-4242', $html);
        self::assertStringContainsString('secret-failure-detail', $html);
        self::assertStringNotContainsString('data-testid="commerceagents-run-action-log-hidden"', $html);
    }

    private function createRunWithActionLog(): AgentRun
    {
        $agent = $this->createAgentDefinition('Action log visibility agent');
        $conversation = (new AgentConversation())->setType('agent')->setSessionRef('test:'.uniqid('', true));
        $conversation->save($this->getPropelConnection());
        $run = $this->createRun($agent, AgentRunQueue::STATUS_DONE, new \DateTimeImmutable('-5 minutes'), summary: 'Done', conversationId: $conversation->getId());

        (new AgentActionLog())
            ->setToolName('commerceagents_get_customer_orders')
            ->setStatus('error')
            ->setChannel('agent')
            ->setConversationId($conversation->getId())
            ->setAgentDefinitionId($agent->getId())
            ->setArguments(json_encode(['customer' => 'secret-customer-4242'], \JSON_THROW_ON_ERROR))
            ->setError('secret-failure-detail')
            ->save($this->getPropelConnection());

        return $run;
    }

    private function createAgentDefinition(string $title): AgentDefinition
    {
        $definition = new AgentDefinition();
        $definition
            ->setCode('agent-'.uniqid('', true))
            ->setTitle($title)
            ->setRolePrompt('Test agent.')
            ->setEnabled(1)
            ->save($this->getPropelConnection());

        return $definition;
    }

    private function createRun(
        AgentDefinition $agent,
        string $status,
        \DateTimeImmutable $startedAt,
        ?string $summary = null,
        ?string $error = null,
        ?int $conversationId = null,
    ): AgentRun {
        $run = new AgentRun();
        $run
            ->setAgentDefinitionId($agent->getId())
            ->setStatus($status)
            ->setStartedAt(\DateTime::createFromImmutable($startedAt))
            ->setFinishedAt(\DateTime::createFromImmutable($startedAt->modify('+30 seconds')))
            ->setSummary($summary)
            ->setError($error)
            ->setConversationId($conversationId);
        $run->save($this->getPropelConnection());

        return $run;
    }

    /**
     * Isolates one run's <tr> so a badge class assertion cannot accidentally
     * match a different row on the same list page.
     */
    private static function extractRow(string $html, int $runId): string
    {
        $marker = 'data-testid="commerceagents-run-'.$runId.'"';
        $start = strpos($html, $marker);
        self::assertNotFalse($start, \sprintf('Row for run %d not found in page', $runId));
        $end = strpos($html, '</tr>', $start);
        self::assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }
}
