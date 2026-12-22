<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service;

use CommerceAgents\Model\AgentConversation;
use CommerceAgents\Model\AgentDefinitionQuery;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Model\AgentStagedChange;
use CommerceAgents\Service\ActingAdminRecorder;
use CommerceAgents\Service\AgentDefinitionManager;
use CommerceAgents\Service\AgentDefinitionSeeder;
use CommerceAgents\Service\AgentPresets;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\CapabilityCatalog;
use CommerceAgents\Service\Locale\AssistantLocaleResolver;
use CommerceAgents\Service\Run\AbandonedCartFinder;
use CommerceAgents\Service\Run\AgentRunQueue;
use CommerceAgents\Service\Run\LowStockFinder;
use CommerceAgents\Service\ScopeCatalog;
use CommerceAgents\Service\Shopping\TheliaNewsletterGateway;
use CommerceAgents\Service\SkillCatalog;
use CommerceAgents\Service\TriggerCatalog;
use CommerceAgents\Tests\Support\ApprovalRows;
use CommerceAgents\Tests\Support\FakeSiteDefaultLocaleProvider;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\Translation\Translator;
use Thelia\Test\IntegrationTestCase;

/**
 * `state`, and `acceptanceRate` must all be
 * derived from real rows (`agent_definition`, `agent_staged_change`,
 * `agent_message`) -- never a hardcoded number (AC2/AC3/AC4). A `soon` skill
 * must never become activable just because its code happens to be passed in.
 */
class SkillCatalogTest extends IntegrationTestCase
{
    private SkillCatalog $catalog;

    protected function setUp(): void
    {
        parent::setUp();

        $definitionManager = new AgentDefinitionManager(
            new TriggerCatalog(new Translator(new RequestStack())),
            new AgentRunQueue(
                new NullLogger(),
                new AbandonedCartFinder(new TheliaNewsletterGateway()),
                new LowStockFinder(),
                new AssistantLocaleResolver(new FakeSiteDefaultLocaleProvider('en_US')),
                new ToolApprovals(),
            ),
            new NullLogger(),
            new ActingAdminRecorder($this->getService(SecurityContext::class)),
        );

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $name, array $params = []): string => '/'.$name.'/'.($params['id'] ?? ''),
        );

        $this->catalog = new SkillCatalog($definitionManager, $urlGenerator, new CapabilityCatalog(new Translator(new RequestStack())), new ToolApprovals());
    }

    public function testSoonSkillIsNeverActivable(): void
    {
        $soon = self::findRow($this->catalog->all(), 'campaign_proposal');

        self::assertSame('soon', $soon['state']);
        self::assertNull($soon['agentDefinitionId']);
        self::assertNull($soon['editUrl']);

        $this->expectException(\RuntimeException::class);
        $this->catalog->activate('campaign_proposal');
    }

    /**
     * Regression net: `SkillCatalog::all()` fed `brief.html.twig`
     * (`{% if skill.guidedSettings %}`) a `SOON` row with no `guidedSettings`
     * key at all. With `strict_variables: true` (active in `dev`) that is a
     * fatal Twig error, but `phpunit.xml.dist` forces `APP_DEBUG=0`, which
     * disables `strict_variables` for every PHPUnit run -- so the 500 shipped
     * with a fully green suite. `array_key_exists()`, not `isset()`/`??`: the
     * key must be *present*, even though its value is legitimately `null` for
     * every never-activated or `soon` row.
     */
    public function testEveryRowHasTheFullRowContract(): void
    {
        $contractKeys = [
            'code', 'labelKey', 'icon', 'color', 'state',
            'agentDefinitionId', 'acceptanceRate', 'editUrl',
            'guidedSettings',
        ];

        foreach ($this->catalog->all() as $row) {
            foreach ($contractKeys as $key) {
                self::assertArrayHasKey($key, $row, \sprintf('skill "%s" is missing row key "%s"', $row['code'], $key));
            }
        }
    }

    public function testActivateCreatesAgentDefinitionFromPresetAndIsIdempotent(): void
    {
        $code = AgentPresets::STOCK_WATCH_RESTOCK;

        $this->catalog->activate($code);
        $first = self::findRow($this->catalog->all(), $code);
        self::assertSame('active', $first['state']);
        self::assertNotNull($first['agentDefinitionId']);
        self::assertSame('/commerceagents_agents_edit/'.$first['agentDefinitionId'], $first['editUrl']);

        // Idempotent: calling it again must not create a second agent_definition.
        $this->catalog->activate($code);
        self::assertSame(1, AgentDefinitionQuery::create()->filterByPresetCode($code)->count());
    }

    public function testDeactivateDisablesWithoutDeletingHistory(): void
    {
        $code = AgentPresets::CUSTOMER_REVIEWS_REPLY;
        $this->catalog->activate($code);
        $definitionId = self::findRow($this->catalog->all(), $code)['agentDefinitionId'];

        $this->catalog->deactivate($code);
        $inactiveRow = self::findRow($this->catalog->all(), $code);

        self::assertSame('inactive', $inactiveRow['state']);
        self::assertSame($definitionId, $inactiveRow['agentDefinitionId'], 'the agent_definition row must still exist, just disabled');

        // Idempotent too.
        $this->catalog->deactivate($code);
        self::assertSame('inactive', self::findRow($this->catalog->all(), $code)['state']);
    }

    public function testAcceptanceRateAggregatesRealDecisionsOfTheApprovalsAndTheRetiredHistory(): void
    {
        $code = AgentPresets::CART_ABANDONED;
        $this->catalog->activate($code);
        $definitionId = self::findRow($this->catalog->all(), $code)['agentDefinitionId'];

        $conversation = (new AgentConversation())->setType('run');
        $conversation->save();

        // Retired history: two accepted, one refused, one pending and one closed by the migration (none of the last two counts).
        self::stageChange($conversation->getId(), $definitionId, 'applied');
        self::stageChange($conversation->getId(), $definitionId, 'applied');
        self::stageChange($conversation->getId(), $definitionId, 'rejected');
        self::stageChange($conversation->getId(), $definitionId, 'pending');
        self::stageChange($conversation->getId(), $definitionId, 'rejected', 'migrated');

        // Approvals of the core: one accepted by the agent's run, one still pending, one of another agent's run.
        $run = (new AgentRun())->setAgentDefinitionId($definitionId)->setStatus('done');
        $run->save();
        ApprovalRows::create('commerceagents_update_price', 'product_sale_elements:1', status: 'applied', correlationId: ToolApprovals::runCorrelation($run->getId()));
        ApprovalRows::create('commerceagents_update_price', 'product_sale_elements:2', status: 'pending', correlationId: ToolApprovals::runCorrelation($run->getId()));
        ApprovalRows::create('commerceagents_update_price', 'product_sale_elements:3', status: 'rejected', correlationId: ToolApprovals::runCorrelation(987654321));

        $row = self::findRow($this->catalog->all(), $code);
        self::assertSame(0.75, $row['acceptanceRate']);
    }

    public function testAggregatesAreNullWithoutAnyStagedChangeHistory(): void
    {
        $code = AgentPresets::STOCK_WATCH_RESTOCK;
        $this->catalog->activate($code);

        $row = self::findRow($this->catalog->all(), $code);
        self::assertNull($row['acceptanceRate']);
    }

    /**
     * the protected conversational copilot has no guided
     * settings button/card, however it is activated.
     */
    public function testGuidedSettingsIsNullForTheProtectedConversationalCopilot(): void
    {
        $row = self::findRow($this->catalog->all(), AgentDefinitionSeeder::MERCHANT_CODE);

        self::assertNull($row['guidedSettings']);
    }

    public function testGuidedSettingsIsNullBeforeActivation(): void
    {
        $row = self::findRow($this->catalog->all(), AgentPresets::CART_ABANDONED);

        self::assertNull($row['agentDefinitionId']);
        self::assertNull($row['guidedSettings']);
    }

    /**
     * right after activation, `role_prompt` is exactly the
     * preset's own default text, which is always identical to its "warm"
     * tone variant -- so no drift, and the tone selector pre-fills correctly.
     */
    public function testGuidedSettingsDetectsTheMatchingToneWithNoDriftRightAfterActivation(): void
    {
        $this->catalog->activate(AgentPresets::CART_ABANDONED);

        $gs = self::findRow($this->catalog->all(), AgentPresets::CART_ABANDONED)['guidedSettings'];

        self::assertSame('tone', $gs['variantKind']);
        self::assertSame(AgentPresets::TONE_WARM, $gs['currentVariant']);
        self::assertFalse($gs['drift']);
    }

    /**
     * a role_prompt hand-edited in the expert wizard no longer
     * matches any known variant -- strict text equality, no fuzzy match.
     */
    public function testGuidedSettingsDetectsDriftWhenRolePromptWasHandEdited(): void
    {
        $code = AgentPresets::CUSTOMER_REVIEWS_REPLY;
        $this->catalog->activate($code);
        $definitionId = self::findRow($this->catalog->all(), $code)['agentDefinitionId'];

        AgentDefinitionQuery::create()->findPk($definitionId)->setRolePrompt('Something the merchant typed by hand.')->save();

        $gs = self::findRow($this->catalog->all(), $code)['guidedSettings'];

        self::assertSame('tone', $gs['variantKind']);
        self::assertNull($gs['currentVariant']);
        self::assertTrue($gs['drift']);
    }

    public function testGuidedSettingsExposesRealThresholdAndScheduleValues(): void
    {
        $this->catalog->activate(AgentPresets::STOCK_WATCH_RESTOCK);
        $stockGs = self::findRow($this->catalog->all(), AgentPresets::STOCK_WATCH_RESTOCK)['guidedSettings'];
        self::assertSame(['kind' => 'threshold', 'value' => 5, 'min' => 1, 'max' => 50], $stockGs['trigger']);

        $this->catalog->activate(AgentPresets::CUSTOMER_REVIEWS_REPLY);
        $reviewsGs = self::findRow($this->catalog->all(), AgentPresets::CUSTOMER_REVIEWS_REPLY)['guidedSettings'];
        self::assertSame(['kind' => 'schedule', 'time' => '10:00'], $reviewsGs['trigger']);

        $this->catalog->activate(AgentPresets::CART_ABANDONED);
        $cartGs = self::findRow($this->catalog->all(), AgentPresets::CART_ABANDONED)['guidedSettings'];
        self::assertSame(['kind' => 'delay_hours', 'value' => 24, 'min' => 1, 'max' => 72, 'minAmount' => null], $cartGs['trigger']);
    }

    public function testSaveGuidedSettingsRejectsAnUnconfirmedDrift(): void
    {
        $code = AgentPresets::CUSTOMER_REVIEWS_REPLY;
        $this->catalog->activate($code);
        $definitionId = self::findRow($this->catalog->all(), $code)['agentDefinitionId'];
        AgentDefinitionQuery::create()->findPk($definitionId)->setRolePrompt('Custom text.')->save();

        $this->expectException(\RuntimeException::class);
        $this->catalog->saveGuidedSettings($code, [
            'variant' => null, 'threshold' => null, 'delayHours' => null, 'minAmount' => null,
            'time' => null, 'dailyCap' => null,
            'categoryTitles' => [], 'customerScope' => null,
        ]);
    }

    /**
     * full guided save -- variant replaces the whole text,
     * scope sentences are appended after it, the matching trigger's
     * threshold/daily-cap persist to the real rows.
     */
    public function testSaveGuidedSettingsAppliesVariantThresholdCapAndScope(): void
    {
        $code = AgentPresets::STOCK_WATCH_RESTOCK;
        $this->catalog->activate($code);
        $definitionId = self::findRow($this->catalog->all(), $code)['agentDefinitionId'];

        $this->catalog->saveGuidedSettings($code, [
            'variant' => AgentPresets::DETAIL_DETAILED,
            'threshold' => 10,
            'delayHours' => null,
            'minAmount' => null,
            'time' => null,
            'dailyCap' => 3,
            'categoryTitles' => ['Chaises'],
            'customerScope' => ScopeCatalog::CUSTOMER_SCOPE_EXCLUDE_RESELLERS,
        ]);

        $definition = AgentDefinitionQuery::create()->findPk($definitionId);
        $expectedPrompt = AgentPresets::find($code)['rolePromptVariants'][AgentPresets::DETAIL_DETAILED]
            .' Concentre-toi uniquement sur les produits des catégories : Chaises.'
            .' N\'inclus jamais les comptes revendeurs dans ton périmètre.';
        self::assertSame($expectedPrompt, $definition->getRolePrompt());

        // A scope sentence was appended, so role_prompt no longer equals the pure
        // "detailed" variant text -- AC4's drift detection flags that on reopen too,
        // by design (ScopeCatalog is write-only, never re-read to pre-fill a variant).
        $gs = self::findRow($this->catalog->all(), $code)['guidedSettings'];
        self::assertNull($gs['currentVariant']);
        self::assertTrue($gs['drift']);
        self::assertSame(10, $gs['trigger']['value']);
        self::assertSame(3, $gs['dailyCap']);
    }

    /**
     * Without any category/customer scope selected (the default), the saved
     * text is exactly the chosen variant -- no drift on reopen.
     */
    public function testSaveGuidedSettingsWithoutScopeKeepsTheVariantMatching(): void
    {
        $code = AgentPresets::CUSTOMER_REVIEWS_REPLY;
        $this->catalog->activate($code);

        $this->catalog->saveGuidedSettings($code, [
            'variant' => AgentPresets::TONE_DIRECT,
            'threshold' => null, 'delayHours' => null, 'minAmount' => null,
            'time' => null, 'dailyCap' => null,
            'categoryTitles' => [], 'customerScope' => ScopeCatalog::CUSTOMER_SCOPE_ALL,
        ]);

        $gs = self::findRow($this->catalog->all(), $code)['guidedSettings'];
        self::assertSame(AgentPresets::TONE_DIRECT, $gs['currentVariant']);
        self::assertFalse($gs['drift']);
    }

    /**
     * A save always starts from the text of the preset, never from whatever
     * role_prompt currently holds -- this is what keeps repeated scope saves from piling up
     * duplicate sentences (see {@see SkillCatalog::saveGuidedSettings()}).
     */
    public function testSaveGuidedSettingsStartsFromTheTextOfThePresetEachTime(): void
    {
        $code = AgentPresets::CUSTOMER_REVIEWS_REPLY;
        $this->catalog->activate($code);

        $this->catalog->saveGuidedSettings($code, [
            'variant' => AgentPresets::TONE_WARM, 'threshold' => null, 'delayHours' => null, 'minAmount' => null,
            'time' => '11:30', 'dailyCap' => null,
            'categoryTitles' => ['Bureaux'], 'customerScope' => null,
        ]);
        $this->catalog->saveGuidedSettings($code, [
            'variant' => AgentPresets::TONE_WARM, 'threshold' => null, 'delayHours' => null, 'minAmount' => null,
            'time' => '11:30', 'dailyCap' => null,
            'categoryTitles' => ['Étagères'], 'customerScope' => null,
        ]);

        $definitionId = self::findRow($this->catalog->all(), $code)['agentDefinitionId'];
        $definition = AgentDefinitionQuery::create()->findPk($definitionId);
        self::assertSame(
            AgentPresets::find($code)['rolePromptVariants'][AgentPresets::TONE_WARM].' Concentre-toi uniquement sur les produits des catégories : Étagères.',
            $definition->getRolePrompt(),
        );

        $gs = self::findRow($this->catalog->all(), $code)['guidedSettings'];
        self::assertSame('11:30', $gs['trigger']['time']);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, mixed>
     */
    private static function findRow(array $rows, string $code): array
    {
        foreach ($rows as $row) {
            if ($row['code'] === $code) {
                return $row;
            }
        }

        self::fail(\sprintf('No skill row for code "%s"', $code));
    }

    private static function stageChange(int $conversationId, int $agentDefinitionId, string $status, ?string $error = null): void
    {
        $change = (new AgentStagedChange())
            ->setConversationId($conversationId)
            ->setAgentDefinitionId($agentDefinitionId)
            ->setTargetType('customer_email')
            ->setTargetId(1)
            ->setStatus($status)
            ->setError($error);
        $change->save();
    }
}
