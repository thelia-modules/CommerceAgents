<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Transparency;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Agent\Proactive\ProactiveMessage;
use CommerceAgents\Agent\Proactive\ProactiveScenarioResolverInterface;
use CommerceAgents\Agent\Proactive\ProactiveSignal;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Service\ProactiveScenarioRegistry;
use CommerceAgents\Service\Transparency\ChatNotice;
use CommerceAgents\Tests\Support\AiConnectionRows;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\Ai\AiUsageRegistryInterface;
use Thelia\Domain\Ai\Service\AiSettingsWriter;
use Thelia\Model\Lang;
use Thelia\Model\ModuleQuery;
use Thelia\Model\ProfileModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * AI Act, article 50(1): every screen where a person reads the assistant says it is an AI. The merchant can turn the
 * notice off in the core; this module shows it anyway, so each test below runs with the notice turned off in the core
 * and reads the rendered output (HTML or JSON), not the code that builds it.
 */
final class AiNoticeSurfacesTest extends WebIntegrationTestCase
{
    private const NOTICES = [
        'en_US' => 'You are talking with an AI assistant. Its answers can contain mistakes.',
        'fr_FR' => 'Vous échangez avec un assistant IA. Ses réponses peuvent comporter des erreurs.',
        'es_ES' => 'Está conversando con un asistente de IA. Sus respuestas pueden contener errores.',
        'it_IT' => 'Sta conversando con un assistente IA. Le sue risposte possono contenere errori.',
    ];

    private AdminSessionInjector $injector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        AiConnectionRows::serveEveryRange();
        $this->merchantTurnsTheNoticeOffInTheCore();
    }

    protected function tearDown(): void
    {
        $this->injector->clear();
        parent::tearDown();
    }

    private function merchantTurnsTheNoticeOffInTheCore(): void
    {
        $writer = $this->getService(AiSettingsWriter::class);
        $writer->setEnabled(true);
        $writer->saveUsageSetting(null, AgentRuntime::SHOPPING_USAGE, true, null, '10.00', transparencyNotice: false);
        $writer->saveUsageSetting(null, AgentRuntime::MERCHANT_USAGE, true, null, null, transparencyNotice: false);

        $registry = $this->getService(AiUsageRegistryInterface::class);
        // The premise of every test: the core has nothing to show any more.
        self::assertNull($registry->transparencyNotice(AgentRuntime::SHOPPING_USAGE));
        self::assertNull($registry->transparencyNotice(AgentRuntime::MERCHANT_USAGE));
    }

    private function expected(): string
    {
        $locale = Lang::getDefaultLanguage()->getLocale();

        return self::NOTICES[$locale] ?? self::markTestSkipped('The default language of the test shop has no notice to compare with: '.$locale);
    }

    private function widget(): \DOMXPath
    {
        $this->client->request('GET', '/');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>'.$this->client->getResponse()->getContent());
        $xpath = new \DOMXPath($document);
        self::assertSame(1, $xpath->query('//*[@id="commerce-agents-widget"]')->length, 'The widget is not in the page.');

        return $xpath;
    }

    private function assertSurfaceHasTheNotice(string $surfaceClass, string $step = '//'): void
    {
        $nodes = $this->widget()->query(\sprintf('//*[contains(concat(" ", normalize-space(@class), " "), " %s ")]%s*[@data-ai-notice]', $surfaceClass, $step));

        self::assertGreaterThan(0, $nodes->length, 'No notice in '.$surfaceClass);
        self::assertSame($this->expected(), trim($nodes->item(0)->textContent));
    }

    public function testTheDockHasTheNotice(): void
    {
        $this->assertSurfaceHasTheNotice('caw-dock');
    }

    public function testTheDockOfTheCartPageHasTheNotice(): void
    {
        $this->assertSurfaceHasTheNotice('caw-dock-cartpage');
    }

    public function testTheCollapsedCardHasTheNotice(): void
    {
        $this->assertSurfaceHasTheNotice('caw-collapsed-card');
    }

    public function testTheOpenPanelHasTheNoticeWhateverItShows(): void
    {
        // The notice sits in the panel itself, not in a message: the first message, an error and a lost connection
        // are all drawn inside this same panel.
        $this->assertSurfaceHasTheNotice('caw-main', '/');
    }

    public function testTheFloatingProactiveBubbleHasTheNotice(): void
    {
        $this->assertSurfaceHasTheNotice('caw-proactive-card');
    }

    public function testTheProactiveMessageInTheThreadHasTheNotice(): void
    {
        $this->assertSurfaceHasTheNotice('caw-message-proactive');
    }

    public function testTheWidgetCarriesTheNoticeToTheScriptForItsOwnStates(): void
    {
        $config = $this->widget()->query('//*[@id="commerce-agents-widget"]/@data-config')->item(0)?->nodeValue;
        self::assertNotNull($config);

        $decoded = json_decode($config, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame($this->expected(), $decoded['i18n']['aiNotice']);
    }

    public function testTheProactiveMessageCarriesTheNoticeInItsJson(): void
    {
        static::getContainer()->set(ProactiveScenarioRegistry::class, new ProactiveScenarioRegistry([new class implements ProactiveScenarioResolverInterface {
            public function resolve(ProactiveSignal $signal, ToolContext $context): ProactiveMessage
            {
                return new ProactiveMessage('A suggestion for you.');
            }
        }]));

        $this->client->request('POST', '/agent/chat/proactive-check', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], json_encode(['signal_type' => 'first_visit', 'context' => []], \JSON_THROW_ON_ERROR));

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame($this->expected(), $payload['notice']);
    }

    public function testEveryLanguageTheModuleTranslatesHasItsNotice(): void
    {
        $notice = $this->getService(ChatNotice::class);

        foreach (self::NOTICES as $locale => $text) {
            self::assertSame($text, $notice->forUsage(AgentRuntime::SHOPPING_USAGE, $locale), $locale);
        }
    }

    public function testTheMerchantChatPageHasTheNotice(): void
    {
        $this->loginAsSuperAdministrator();

        $this->client->request('GET', '/admin/merchant-agent');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $node = $this->client->getCrawler()->filter('#merchant-chat [data-ai-notice]');
        self::assertCount(1, $node);
        self::assertContains(trim($node->text()), self::NOTICES);
    }

    public function testTheChatOfOneAgentHasTheNotice(): void
    {
        $this->loginAsSuperAdministrator();
        $agent = new AgentDefinition();
        $agent->setCode('agent-'.uniqid())->setTitle('Test agent')->setRolePrompt('Watch stock levels.')->setEnabled(1)->save($this->getPropelConnection());

        $this->client->request('GET', '/admin/module/CommerceAgents/agents/'.$agent->getId());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $node = $this->client->getCrawler()->filter('#merchant-chat [data-ai-notice]');
        self::assertCount(1, $node);
        self::assertContains(trim($node->text()), self::NOTICES);
    }

    public function testTheMerchantWidgetOfTheHomePageHasTheNotice(): void
    {
        $this->loginAsSuperAdministrator();

        $this->client->request('GET', '/admin/home');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $node = $this->client->getCrawler()->filter('#commerceagents-bo-widget [data-ai-notice]');
        self::assertCount(1, $node);
        self::assertContains(trim($node->text()), self::NOTICES);
    }

    public function testTheMerchantWidgetIsHiddenFromAProfileThatOnlyViewsTheModule(): void
    {
        $this->loginAsProfile([AccessManager::VIEW]);

        $this->client->request('GET', '/admin/home');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $this->client->getCrawler()->filter('#commerceagents-bo-widget'));
    }

    public function testTheMerchantWidgetIsShownToAProfileThatMayUpdateTheModule(): void
    {
        $this->loginAsProfile([AccessManager::VIEW, AccessManager::UPDATE]);

        $this->client->request('GET', '/admin/home');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $this->client->getCrawler()->filter('#commerceagents-bo-widget'));
    }

    private function loginAsSuperAdministrator(): void
    {
        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    /**
     * @param list<string> $accesses what the profile may do with the module and with the home page
     */
    private function loginAsProfile(array $accesses): void
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $profile = $factory->profile();
        $factory->profileResource($profile, 'admin.home', [AccessManager::VIEW]);

        $access = new AccessManager(0);
        $access->build($accesses);
        (new ProfileModule())
            ->setProfileId($profile->getId())
            ->setModuleId(ModuleQuery::create()->findOneByCode('CommerceAgents')->getId())
            ->setAccess($access->getAccessValue())
            ->save($this->getPropelConnection());

        $admin = $factory->admin(['profile' => $profile]);
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }
}
