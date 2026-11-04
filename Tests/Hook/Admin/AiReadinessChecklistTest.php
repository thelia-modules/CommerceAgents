<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Hook\Admin;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\CommerceAgents;
use CommerceAgents\Service\AiReadiness;
use CommerceAgents\Service\AiReadinessReason;
use CommerceAgents\Service\AiSetupLinks;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\RouterInterface;
use Thelia\Model\AiConnection;
use Thelia\Model\AiConnectionQuery;
use Thelia\Model\AiModel;
use Thelia\Model\AiModelQuery;
use Thelia\Model\AiTierAssignment;
use Thelia\Model\AiTierAssignmentQuery;
use Thelia\Model\AiUsageSetting;
use Thelia\Model\AiUsageSettingQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The configuration page of the module says, assistant by assistant, whether it can work and the first thing that
 * stops it, in the order of the setup page of the AI settings of Thelia. Each state is built with the rows the AI
 * layer reads and proved on the page as the administrator sees it, through the real container and the real Twig.
 */
final class AiReadinessChecklistTest extends WebIntegrationTestCase
{
    private const PAGE = '/admin/module/CommerceAgents';
    private const SHOPPING = AgentRuntime::SHOPPING_USAGE;
    private const MERCHANT = AgentRuntime::MERCHANT_USAGE;
    private const RUN = AgentRuntime::RUN_USAGE;

    private AdminSessionInjector $injector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->loginAs('en_US');
    }

    protected function tearDown(): void
    {
        $this->injector->clear();
        // The rows roll back with the transaction, the cache of ConfigQuery does not.
        ConfigQuery::write('ai_enabled', '1');

        parent::tearDown();
    }

    public function testWithoutAConnectionEveryAssistantAsksForOne(): void
    {
        $page = $this->openThePage();

        foreach ([self::SHOPPING, self::MERCHANT, self::RUN] as $usage) {
            self::assertSame('no_connection', $this->stateOf($page, $usage));
        }
        self::assertStringContainsString('No connection to an AI service is set up yet.', $this->statusOf($page, self::MERCHANT));
        self::assertSame('3 assistants out of 3 cannot work yet.', $this->summaryOf($page));
    }

    public function testTurningTheAiOffForTheShopIsTheFirstThingSaid(): void
    {
        $this->serveEveryRange();
        $this->setting(self::MERCHANT, enabled: false);
        ConfigQuery::write('ai_enabled', '0');

        $page = $this->openThePage();

        foreach ([self::SHOPPING, self::MERCHANT, self::RUN] as $usage) {
            self::assertSame('global_off', $this->stateOf($page, $usage), 'before the switch of the assistant');
        }
        self::assertStringContainsString('AI is turned off for the whole shop.', $this->statusOf($page, self::SHOPPING));
    }

    public function testAnAssistantTheMerchantSwitchedOffSaysSoBeforeAnythingElse(): void
    {
        $this->setting(self::MERCHANT, enabled: false);

        $page = $this->openThePage();

        self::assertSame('switched_off', $this->stateOf($page, self::MERCHANT), 'before the missing connection');
        self::assertSame('no_connection', $this->stateOf($page, self::RUN));
        self::assertStringContainsString('You switched this assistant off.', $this->statusOf($page, self::MERCHANT));
        self::assertSame('2 assistants out of 3 cannot work yet.', $this->summaryOf($page), 'the assistant switched off is not counted');
        self::assertCount(1, $page->filter('[data-testid="ca-usage-fix-'.self::MERCHANT.'"]'), 'it keeps its link');
    }

    public function testAnAssistantSwitchedOffIsListedButNotCountedAndNeedsNoSummary(): void
    {
        $this->serveEveryRange();
        $this->setting(self::SHOPPING, budget: '5.000000');
        $this->setting(self::MERCHANT, enabled: false);

        $page = $this->openThePage();

        self::assertSame('switched_off', $this->stateOf($page, self::MERCHANT));
        self::assertSame('ready', $this->stateOf($page, self::SHOPPING));
        self::assertCount(0, $page->filter('[data-testid="ca-readiness-summary"]'), 'ready or off on purpose: nothing to warn about');
        self::assertStringNotContainsString('cannot work yet', (string) $page->filter('[data-testid="ca-readiness"]')->text());
        self::assertStringNotContainsString('All 3 assistants are ready.', (string) $page->filter('[data-testid="ca-readiness"]')->text(), 'one is off: not "all ready"');
        self::assertCount(1, $page->filter('[data-testid="ca-usage-fix-'.self::MERCHANT.'"]'));
    }

    public function testAnAssistantSwitchedOffDoesNotHideAnotherThatIsBlocked(): void
    {
        $this->serveEveryRange();
        $this->setting(self::MERCHANT, enabled: false);

        $page = $this->openThePage();

        self::assertSame('One assistant out of 3 cannot work yet.', $this->summaryOf($page), 'the shopping assistant misses its budget');
    }

    public function testAConnectionWithoutModelNamesTheRangeInPlainWords(): void
    {
        $this->connection();

        $page = $this->openThePage();

        self::assertSame('no_model', $this->stateOf($page, self::SHOPPING));
        self::assertStringContainsString('No model is chosen yet for the "fast and economical" range.', $this->statusOf($page, self::SHOPPING));
        self::assertStringContainsString('No model is chosen yet for the "standard" range.', $this->statusOf($page, self::MERCHANT));
    }

    public function testTheRangeNamedIsTheOneTheMerchantChoseForTheAssistant(): void
    {
        $this->connection();
        $this->setting(self::MERCHANT, tier: 'advanced');

        $page = $this->openThePage();

        self::assertStringContainsString('No model is chosen yet for the "advanced" range.', $this->statusOf($page, self::MERCHANT));
    }

    public function testAConnectionThatFailedItsLastTestIsNamedBeforeTheBudget(): void
    {
        $this->serveEveryRange(checkedAt: new \DateTime('-1 hour'), checkError: 'Authentication failed (401)');

        $page = $this->openThePage();

        self::assertSame('connection_failed', $this->stateOf($page, self::SHOPPING), 'the budget is missing too, the connection comes first');
        self::assertSame('connection_failed', $this->stateOf($page, self::MERCHANT));
        self::assertStringContainsString('The connection to the AI service failed its last test.', $this->statusOf($page, self::MERCHANT));
    }

    public function testAConnectionNeverTestedIsNotReportedAsFailed(): void
    {
        $this->serveEveryRange(checkedAt: null, checkError: 'left over from an old test');

        $page = $this->openThePage();

        self::assertSame('ready', $this->stateOf($page, self::MERCHANT));
    }

    public function testAConnectionWhoseLastTestWorkedIsReady(): void
    {
        $this->serveEveryRange(checkedAt: new \DateTime('-1 hour'), checkError: null);

        $page = $this->openThePage();

        self::assertSame('ready', $this->stateOf($page, self::MERCHANT));
        self::assertSame('Ready', trim($this->statusOf($page, self::MERCHANT)));
    }

    public function testOnlyTheAssistantThatTalksToVisitorsAsksForABudget(): void
    {
        $this->serveEveryRange();

        $page = $this->openThePage();

        self::assertSame('no_budget', $this->stateOf($page, self::SHOPPING));
        self::assertSame('ready', $this->stateOf($page, self::MERCHANT));
        self::assertSame('ready', $this->stateOf($page, self::RUN));
        self::assertSame('One assistant out of 3 cannot work yet.', $this->summaryOf($page));
        self::assertStringContainsString('No monthly budget is set', $this->statusOf($page, self::SHOPPING));
    }

    public function testABudgetOfZeroIsNoBudgetAndARealOneMakesTheAssistantReady(): void
    {
        $this->serveEveryRange();
        $this->setting(self::SHOPPING, budget: '0.000000');
        self::assertSame('no_budget', $this->stateOf($this->openThePage(), self::SHOPPING));

        $this->setting(self::SHOPPING, budget: '12.500000');
        $page = $this->openThePage();

        self::assertSame('ready', $this->stateOf($page, self::SHOPPING));
        self::assertSame('All 3 assistants are ready.', $this->summaryOf($page));
        self::assertCount(0, $page->filter('[data-testid^="ca-usage-fix-"]'), 'nothing to fix');
        self::assertCount(0, $page->filter('[data-testid="ca-alerts"] a[href="#ca-readiness"]'));
    }

    public function testTheChecklistIsInTheLanguageOfTheAdministrator(): void
    {
        $this->serveEveryRange();

        $this->assertPageRenders(self::PAGE.'?lang=fr_FR');
        $page = $this->client->getCrawler();

        self::assertStringContainsString("Aucun budget mensuel n'est défini", $this->statusOf($page, self::SHOPPING));
        self::assertSame('1 assistant sur 3 ne peut pas encore fonctionner.', $this->summaryOf($page));
        self::assertSame('Prêt', trim($this->statusOf($page, self::MERCHANT)));
        self::assertSame('Régler', trim($page->filter('[data-testid="ca-usage-fix-'.self::SHOPPING.'"]')->text()));
    }

    public function testTheMissingPrerequisitesAreSaidOnceInTheCardAndNotInAnAlert(): void
    {
        $page = $this->openThePage();

        self::assertSame(1, substr_count((string) $this->client->getResponse()->getContent(), 'cannot work yet'), 'one occurrence on the whole page');
        self::assertCount(1, $page->filter('[data-testid="ca-readiness-summary"]'));
        self::assertCount(0, $page->filter('[data-testid="ca-alerts"] a[href="#ca-readiness"]'));
        self::assertStringNotContainsString('is inactive: it needs a connection', (string) $this->client->getResponse()->getContent());
    }

    public function testTheOtherAlertsStayOnThePage(): void
    {
        CommerceAgents::setConfigValue('enable_front_chat', '0');

        $page = $this->openThePage();

        self::assertCount(1, $page->filter('[data-testid="ca-alerts"]'));
        self::assertStringContainsString('The front shopping assistant is disabled.', $page->filter('[data-testid="ca-alerts"]')->text());
        self::assertSame(1, substr_count((string) $this->client->getResponse()->getContent(), 'cannot work yet'));
    }

    public function testEveryBlockedAssistantHasAFixButtonOnTheSetupPageWhenTheThemeHasIt(): void
    {
        $this->serveEveryRange();

        $page = $this->openThePage();

        $href = (string) $page->filter('[data-testid="ca-usage-fix-'.self::SHOPPING.'"]')->attr('href');
        if ($this->themeHasTheSetupPage()) {
            self::assertStringEndsWith('/admin/configuration/ai/setup?usage=commerceagents.shopping_assistant', $href);
        } else {
            self::assertStringEndsWith('/admin/configuration/ai/usages/commerceagents.shopping_assistant#ai-usage-budget', $href);
        }
    }

    public function testTheFixLinkOfEachReasonLeadsToARouteOfTheTheme(): void
    {
        $links = $this->getService(AiSetupLinks::class);
        $router = $this->getService(RouterInterface::class);

        foreach (AiReadinessReason::cases() as $reason) {
            $url = $links->forReason($reason, self::SHOPPING);
            self::assertNotNull($url, $reason->value);
            $path = explode('#', explode('?', $url)[0])[0];
            self::assertArrayHasKey('_route', $router->match($path), $reason->value.' resolves to a route');
        }
    }

    public function testTheServiceReadsAndNeverWritesTheAiSettings(): void
    {
        $this->serveEveryRange(checkedAt: new \DateTime('-1 hour'), checkError: 'boom');
        $counts = static fn (): array => [
            AiConnectionQuery::create()->count(),
            AiUsageSettingQuery::create()->count(),
            AiTierAssignmentQuery::create()->count(),
            AiModelQuery::create()->count(),
        ];
        $before = $counts();

        $readiness = $this->getService(AiReadiness::class);
        $result = $readiness->forUsage(self::MERCHANT);

        self::assertSame(AiReadinessReason::ConnectionFailed, $result->reason);
        self::assertSame($before, $counts());
    }

    private function openThePage(): Crawler
    {
        $this->assertPageRenders(self::PAGE);

        return $this->client->getCrawler();
    }

    private function stateOf(Crawler $page, string $usage): string
    {
        return (string) $page->filter('[data-testid="ca-usage-status-'.$usage.'"]')->attr('data-state');
    }

    private function statusOf(Crawler $page, string $usage): string
    {
        return (string) preg_replace('/\s+/u', ' ', $page->filter('[data-testid="ca-usage-status-'.$usage.'"]')->text());
    }

    private function summaryOf(Crawler $page): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $page->filter('[data-testid="ca-readiness-summary"]')->text()));
    }

    private function themeHasTheSetupPage(): bool
    {
        try {
            $this->getService(RouterInterface::class)->generate(AiSetupLinks::SETUP_ROUTE);

            return true;
        } catch (RouteNotFoundException) {
            return false;
        }
    }

    private function loginAs(string $locale): void
    {
        $admin = (new FixtureFactory($this->getPropelConnection()))->admin(['locale' => $locale]);
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    private function connection(?\DateTimeInterface $checkedAt = null, ?string $checkError = null): AiConnection
    {
        $connection = (new AiConnection())
            ->setCode('readiness-probe')
            ->setTitle('Readiness probe')
            ->setProvider('mistral')
            ->setJurisdiction('eu')
            ->setActive(true)
            ->setCheckedAt($checkedAt)
            ->setCheckError($checkError);
        $connection->save();

        return $connection;
    }

    /**
     * A connection that serves the three ranges, as the setup page leaves it.
     */
    private function serveEveryRange(?\DateTimeInterface $checkedAt = null, ?string $checkError = null): void
    {
        $connection = $this->connection($checkedAt, $checkError);

        foreach (['fast' => 'mistral-small-latest', 'standard' => 'mistral-medium-latest', 'advanced' => 'mistral-large-latest'] as $tier => $name) {
            $model = (new AiModel())->setProvider('mistral')->setName($name)->setActive(true)->setSupportsTools(true)->setSupportsStreaming(true);
            $model->save();
            (new AiTierAssignment())->setTier($tier)->setConnectionId($connection->getId())->setModelId($model->getId())->save();
        }
    }

    private function setting(string $usage, bool $enabled = true, ?string $tier = null, ?string $budget = null): void
    {
        $setting = AiUsageSettingQuery::create()->findOneByUsageId($usage) ?? (new AiUsageSetting())->setUsageId($usage);
        $setting->setEnabled($enabled)->setTier($tier)->setMonthlyBudget($budget)->save();
    }
}
