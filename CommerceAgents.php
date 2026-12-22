<?php

declare(strict_types=1);

namespace CommerceAgents;

use Comment\Service\BackOffice\CommentListPresenter;
use Propel\Runtime\Connection\ConnectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Finder\Finder;
use Thelia\Core\Install\Database;
use Thelia\Module\BaseModule;

class CommerceAgents extends BaseModule
{
    public const DOMAIN_NAME = 'commerceagents';

    public function postActivation(?ConnectionInterface $con = null): void
    {
        if (!self::getConfigValue('is_initialized')) {
            $database = new Database($con);
            $database->insertSql(null, [__DIR__.'/Config/TheliaMain.sql']);
            self::setConfigValue('is_initialized', '1');
        }

        $this->seedAgentDefinitions();
    }

    public function update($currentVersion, $newVersion, ?ConnectionInterface $con = null): void
    {
        // $currentVersion comes from Thelia\Module\ModuleManagement, which
        // persists the *target* module version to the `module` table before calling
        // update() rather than after -- and MySQL/MariaDB implicitly commit whatever
        // is pending in the current transaction as soon as a DDL statement (the ALTER/
        // CREATE TABLE below) runs. So a failure partway through this loop still
        // leaves `module.version` at $newVersion even though the schema is only
        // partially migrated, and a later run believes there is nothing left to do.
        // Every Config/update/*.sql file is therefore written to be safely replayable
        // (CREATE TABLE IF NOT EXISTS, and every ALTER run only when information_schema
        // says the change is missing: MySQL has no ADD COLUMN IF NOT EXISTS). Replaying all of them on
        // every update() call -- instead of trusting $currentVersion to skip files --
        // makes this call self-healing: whatever the (possibly wrong) recorded version
        // says, the schema converges to what HEAD's update files describe.
        $finder = Finder::create()->name('*.sql')->depth(0)->sortByName()->in(__DIR__.'/Config/update');
        $database = new Database($con);

        foreach ($finder as $file) {
            $database->insertSql(null, [$file->getPathname()]);
        }

        $configService = $this->getContainer()->get(Service\AgentConfigService::class);

        if (version_compare($currentVersion, '0.4.4', '<')) {
            $configService->reseedMaxProactivePromptsDefaultDownTo2();
        }

        $this->seedAgentDefinitions();
    }

    private function seedAgentDefinitions(): void
    {
        if (!$this->hasContainer() || !$this->getContainer()->has(Service\AgentDefinitionSeeder::class)) {
            return;
        }

        $this->getContainer()->get(Service\AgentDefinitionSeeder::class)->seed();
    }

    public static function configureServices(ServicesConfigurator $servicesConfigurator): void
    {
        $servicesConfigurator->instanceof(Agent\Tool\ToolInterface::class)
            ->tag('commerce_agents.tool');

        $servicesConfigurator->instanceof(Channel\ChannelConnectorInterface::class)
            ->tag('commerce_agents.channel_connector');

        $servicesConfigurator->instanceof(Agent\Proactive\ProactiveScenarioResolverInterface::class)
            ->tag('commerce_agents.proactive_scenario_resolver');

        // only the 5 concrete specialty panes implement this marker
        // (GenericResultsPane deliberately does not) -- it is wired as the
        // registry's separate, unconditional fallback argument instead (see
        // SpecialtyResultsPaneRegistry) so it can never race the specific
        // panes on tag priority/iteration order.
        $servicesConfigurator->instanceof(Service\SpecialtyPane\SpecificSpecialtyResultsPaneInterface::class)
            ->tag('commerce_agents.specialty_pane');

        $servicesConfigurator->load(self::getModuleCode().'\\', __DIR__)
            ->exclude([__DIR__.'/I18n/*', __DIR__.'/Config/*', __DIR__.'/Model/*', __DIR__.'/Tests/*'])
            ->autowire(true)
            ->autoconfigure(true);

        $servicesConfigurator->alias(Tool\Shopping\Gateway\CatalogGatewayInterface::class, Service\Shopping\TheliaCatalogGateway::class);
        $servicesConfigurator->alias(Tool\Shopping\Gateway\CartGatewayInterface::class, Service\Shopping\TheliaCartGateway::class);
        $servicesConfigurator->alias(Tool\Shopping\Gateway\CategoryGatewayInterface::class, Service\Shopping\TheliaCategoryGateway::class);
        $servicesConfigurator->alias(Tool\Shopping\Gateway\OptionGatewayInterface::class, Service\Shopping\TheliaOptionGateway::class);
        $servicesConfigurator->alias(Tool\Shopping\Gateway\FeatureGatewayInterface::class, Service\Shopping\TheliaFeatureGateway::class);
        $servicesConfigurator->alias(Tool\Shopping\Gateway\OrderGatewayInterface::class, Service\Shopping\TheliaOrderGateway::class);
        $servicesConfigurator->alias(Tool\Shopping\Gateway\PolicyGatewayInterface::class, Service\Shopping\TheliaPolicyGateway::class);
        $servicesConfigurator->alias(Tool\Shopping\Gateway\CheckoutUrlProviderInterface::class, Service\Shopping\CheckoutUrlProvider::class);
        $servicesConfigurator->alias(Tool\Shopping\Gateway\SitePagesGatewayInterface::class, Service\Shopping\TheliaSitePagesGateway::class);
        $servicesConfigurator->alias(Tool\Shopping\Gateway\CustomerGatewayInterface::class, Service\Shopping\TheliaCustomerGateway::class);
        $servicesConfigurator->alias(Tool\Admin\Gateway\CustomerAdminGatewayInterface::class, Service\Merchant\TheliaCustomerAdminGateway::class);
        $servicesConfigurator->alias(Tool\Admin\Gateway\CustomerOrdersGatewayInterface::class, Service\Merchant\TheliaCustomerOrdersGateway::class);
        $servicesConfigurator->alias(Tool\Shopping\Gateway\CouponGatewayInterface::class, Service\Shopping\TheliaCouponGateway::class);
        $servicesConfigurator->alias(Tool\Shopping\Gateway\NewsletterGatewayInterface::class, Service\Shopping\TheliaNewsletterGateway::class);
        $servicesConfigurator->alias(Tool\Shopping\Gateway\ScenarioToggleGatewayInterface::class, Service\Shopping\TheliaScenarioToggleGateway::class);
        $servicesConfigurator->alias(Tool\Shopping\Gateway\SiteUrlValidatorInterface::class, Service\Shopping\TheliaSiteUrlValidator::class);
        $servicesConfigurator->alias(Tool\Admin\Gateway\AdminPagesGatewayInterface::class, Service\Merchant\TheliaAdminPagesGateway::class);
        $servicesConfigurator->alias(Tool\Admin\Gateway\AnalyticsGatewayInterface::class, Service\Merchant\TheliaAnalyticsGateway::class);
        $servicesConfigurator->alias(Tool\Admin\Gateway\CatalogAdminGatewayInterface::class, Service\Merchant\TheliaCatalogAdminGateway::class);
        $servicesConfigurator->alias(Tool\Admin\Gateway\CampaignGatewayInterface::class, Service\Merchant\TheliaCampaignGateway::class);
        $servicesConfigurator->alias(Tool\Admin\Gateway\SalesVelocityGatewayInterface::class, Service\Merchant\TheliaSalesVelocityGateway::class);
        $servicesConfigurator->alias(Tool\Admin\Gateway\ReviewsGatewayInterface::class, Service\Merchant\TheliaReviewsGateway::class);
        $servicesConfigurator->alias(Service\ModuleAvailabilityInterface::class, Service\ModuleAvailability::class);
        $servicesConfigurator->alias(Tool\Channel\Gateway\ChannelGatewayInterface::class, Service\Channel\TheliaChannelGateway::class);
        $servicesConfigurator->alias(Service\Locale\SiteDefaultLocaleProviderInterface::class, Service\Locale\TheliaSiteDefaultLocaleProvider::class);
        $servicesConfigurator->alias(Agent\Tool\AgentActionLoggerInterface::class, Service\Audit\TheliaAgentActionLogger::class);
        $servicesConfigurator->alias(Agent\Tool\AgentOutboundMessageLoggerInterface::class, Service\Audit\TheliaAgentOutboundMessageLogger::class);

        $servicesConfigurator->set(Service\Channel\ChannelSettingsEncryptor::class)
            ->autowire(true)->autoconfigure(true)
            ->arg('$appSecret', '%kernel.secret%');

        // Reached from the module lifecycle (postActivation / update) through the container.
        $servicesConfigurator->set(Service\AgentConfigService::class)->autowire(true)->autoconfigure(true)->public();
        $servicesConfigurator->set(Service\AgentDefinitionSeeder::class)->autowire(true)->autoconfigure(true)->public();
        $servicesConfigurator->set(Service\Migration\LegacyAiSettingsMigrator::class)->autowire(true)->autoconfigure(true)->public();

        $configServiceRef = str_replace('\\', '\\\\', Service\AgentConfigService::class);
        $servicesConfigurator->set(Tool\Shopping\AddToCartTool::class)
            ->autowire(true)->autoconfigure(true)
            ->arg('$cartEnabled', new Expression(\sprintf("service('%s').isCartEnabled()", $configServiceRef)));
        $servicesConfigurator->set(Tool\Shopping\PrepareCheckoutTool::class)
            ->autowire(true)->autoconfigure(true)
            ->arg('$checkoutEnabled', new Expression(\sprintf("service('%s').isCheckoutEnabled()", $configServiceRef)));
        $servicesConfigurator->set(Tool\Shopping\GetOrdersTool::class)
            ->autowire(true)->autoconfigure(true)
            ->arg('$ordersEnabled', new Expression(\sprintf("service('%s').areOrdersEnabled()", $configServiceRef)));
        $servicesConfigurator->set(Service\Proactive\LowStockScenarioResolver::class)
            ->autowire(true)->autoconfigure(true)
            ->arg('$lowStockThreshold', new Expression(\sprintf("service('%s').getLowStockThreshold()", $configServiceRef)));

        // Comment is not part of the core `bin/install` module set, so a
        // freshly installed site can have CommerceAgents active without Comment.
        // nullOnInvalid() keeps the container compiling in that case instead of
        // crashing the whole site (BO/FO/console) on a missing service; the hook
        // itself no-ops when the injected presenter is null.
        $servicesConfigurator->set(Hook\Admin\ReviewsTabHook::class)
            ->autowire(true)->autoconfigure(true)
            ->arg('$commentListPresenter', new Reference(CommentListPresenter::class, ContainerInterface::NULL_ON_INVALID_REFERENCE));
    }
}
