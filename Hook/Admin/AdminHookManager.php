<?php

declare(strict_types=1);

namespace CommerceAgents\Hook\Admin;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Channel\ChannelConnectorRegistry;
use CommerceAgents\Service\AgentConfigService;
use CommerceAgents\Service\AiReadiness;
use CommerceAgents\Service\AiSetupLinks;
use CommerceAgents\Service\AiUsageReadiness;
use CommerceAgents\Service\Channel\ChannelConnectorConfigService;
use CommerceAgents\Service\Migration\LegacyAiSettingsMigrator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Thelia\Core\Event\Hook\HookRenderEvent;
use Thelia\Core\Hook\BaseHook;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Domain\Ai\AiUsageRegistryInterface;
use Twig\Environment;

class AdminHookManager extends BaseHook
{
    public const CSRF_TOKEN_ID = 'commerceagents_config';

    /** Usage => label of the AI uses the module declares, as shown on the configuration page. */
    private const USAGE_LABELS = [
        AgentRuntime::SHOPPING_USAGE => 'Shopping assistant',
        AgentRuntime::MERCHANT_USAGE => 'Merchant assistant',
        AgentRuntime::RUN_USAGE => 'Scheduled and triggered agents',
    ];

    /** Usage => what the assistant does, in one sentence a merchant understands (key of the module catalogues). */
    private const USAGE_DESCRIPTIONS = [
        AgentRuntime::SHOPPING_USAGE => 'Answers the questions of your visitors about products, their cart and their orders, in a chat on the shop.',
        AgentRuntime::MERCHANT_USAGE => 'Helps you read the data of your shop and prepare changes, in a chat of the back office.',
        AgentRuntime::RUN_USAGE => 'Carries out the missions of your scheduled and triggered agents, without anyone in front of the screen.',
    ];

    public const MIGRATION_COMMAND = 'php bin/console commerceagents:migrate-ai-settings';

    /**
     * Native-language labels for the locales the module actually ships translations
     * for (cf. {@see coveredLocales()}). Falls back to the raw locale code for any
     * covered locale missing from this map, so adding an I18n/*.php file never breaks
     * the banner — it just shows a less friendly label until this map is updated.
     */
    private const LOCALE_LABELS = [
        'en_US' => 'English',
        'es_ES' => 'español',
        'fr_FR' => 'français',
        'it_IT' => 'italiano',
    ];

    public function __construct(
        private readonly SecurityContext $securityContext,
        private readonly AgentConfigService $configService,
        private readonly AiUsageRegistryInterface $usageRegistry,
        private readonly LegacyAiSettingsMigrator $legacySettingsMigrator,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly Environment $twig,
        private readonly ChannelConnectorRegistry $channelRegistry,
        private readonly ChannelConnectorConfigService $channelConfig,
        private readonly RequestStack $requestStack,
        private readonly AiReadiness $aiReadiness,
        private readonly AiSetupLinks $aiSetupLinks,
        ?EventDispatcherInterface $dispatcher = null,
        ?ParserResolver $parserResolver = null,
    ) {
        parent::__construct($dispatcher, $parserResolver);
    }

    /**
     * @return array<string, list<array{type: string, method: string}>|null>
     */
    public static function getSubscribedHooks(): array
    {
        return [
            'main.in-top-menu-items' => [['type' => 'back', 'method' => 'onMainTopMenuItems']],
            'module.configuration' => [['type' => 'back', 'method' => 'onModuleConfiguration']],
            'module.config-js' => [['type' => 'back', 'method' => 'onModuleConfigJs']],
            'main.footer-js' => [['type' => 'back', 'method' => 'onMainFooterJs']],
            'main.before-content' => [['type' => 'back', 'method' => 'onMainBeforeContent']],
            'main.topbar-top' => [['type' => 'back', 'method' => 'onMainTopbarTop']],
        ];
    }

    /**
     * agent notification center (icon + badge + dropdown), anchored
     * by the theme's own {@see \safe_hook('main.topbar-top')} in
     * `_top_nav.html.twig` -- that file is never touched, this listener is
     * the only thing that makes the anchor render something. Renders on
     * every back-office screen (not gated by {@see isCommerceAgentsScreen()}
     * like the locale banner), so its i18n rides the theme's own 21-locale
     * `translations/messages.<locale>.php` catalog (bare `|trans`, no
     * `'commerceagents'` domain) instead of the module's 4-locale one --
     * see the Twig template.
     */
    public function onMainTopbarTop(HookRenderEvent $event): void
    {
        if (!$this->securityContext->isGranted(['ADMIN'], [], ['commerceagents'], [AccessManager::VIEW])) {
            return;
        }

        $event->add($this->twig->render('@CommerceAgentsModule/backOffice/default-twig/hook/notification-center.html.twig', [
            'summaryUrl' => $this->urlGenerator->generate('commerceagents_notifications'),
            'ackUrl' => $this->urlGenerator->generate('commerceagents_notifications_ack'),
            'briefUrl' => $this->urlGenerator->generate('commerceagents_changes'),
        ]));
    }

    /**
     * the BO manages 21 locales, CommerceAgents ships translations for 4
     * (cf. {@see coveredLocales()}). Outside those 4, every module screen silently
     * falls back to English with no signal — flagged as not acceptable during the
     * UX review. Fired from the single hook point common to every module
     * screen (`main.before-content` in base.html.twig) rather than patched into each
     * template, so new screens inherit the banner for free.
     */
    public function onMainBeforeContent(HookRenderEvent $event): void
    {
        if (!$this->isCommerceAgentsScreen()) {
            return;
        }

        if (!$this->securityContext->isGranted(['ADMIN'], [], ['commerceagents'], [AccessManager::VIEW])) {
            return;
        }

        $locale = $this->securityContext->getAdminUser()?->getLocale();
        $covered = $this->coveredLocales();

        if (null === $locale || \in_array($locale, $covered, true)) {
            return;
        }

        $event->add($this->twig->render('@CommerceAgentsModule/backOffice/default-twig/hook/locale-fallback-banner.html.twig', [
            'locale' => $locale,
            'availableLanguages' => implode(', ', array_map(
                static fn (string $code): string => self::LOCALE_LABELS[$code] ?? $code,
                $covered,
            )),
        ]));
    }

    /**
     * True on every full-page CommerceAgents screen: its own routes (all named
     * `commerceagents_*`) plus the generic Thelia module-configuration page
     * (`admin.module.configure`) when it targets this module specifically — that
     * route is shared by every module, so it needs the extra `module_code` check.
     */
    private function isCommerceAgentsScreen(): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        $route = $request?->attributes->get('_route');

        if (null === $request || !\is_string($route)) {
            return false;
        }

        if (str_starts_with($route, 'commerceagents_')) {
            return true;
        }

        return 'admin.module.configure' === $route
            && 'commerceagents' === strtolower((string) $request->attributes->get('module_code'));
    }

    /**
     * Locale codes the module ships a translation catalog for, derived straight from
     * `I18n/*.php` (the files `BaseModule::initializeCoreI18n()` itself loads) so this
     * never drifts from what's actually installed.
     *
     * @return list<string>
     */
    private function coveredLocales(): array
    {
        $moduleDir = $this->module?->getModuleDir();

        if (null === $moduleDir) {
            return [];
        }

        $locales = array_map(
            static fn (string $file): string => basename($file, '.php'),
            glob($moduleDir.'/I18n/*.php') ?: [],
        );

        sort($locales);

        return $locales;
    }

    public function onMainFooterJs(HookRenderEvent $event): void
    {
        // The chat page and both chat routes need the UPDATE right: a profile that only views the module gets no widget.
        if (!$this->securityContext->isGranted(['ADMIN'], [], ['commerceagents'], [AccessManager::UPDATE])) {
            return;
        }

        $event->add($this->twig->render('@CommerceAgentsModule/backOffice/default-twig/hook/bo-chat-widget.html.twig', [
            'endpoint' => $this->urlGenerator->generate('commerceagents_merchant_chat'),
            'fullPageUrl' => $this->urlGenerator->generate('commerceagents_merchant_page'),
        ]));
    }

    public function onModuleConfigJs(HookRenderEvent $event): void
    {
        if (strtolower((string) $event->getArgument('modulecode')) !== 'commerceagents') {
            return;
        }

        $event->add($this->twig->render('@CommerceAgentsModule/backOffice/default-twig/hook/module-config-js.html.twig'));
    }

    public function onMainTopMenuItems(HookRenderEvent $event): void
    {
        if (!$this->securityContext->isGranted(['ADMIN'], [], ['commerceagents'], [AccessManager::VIEW])) {
            return;
        }

        $event->add($this->twig->render('@CommerceAgentsModule/backOffice/default-twig/hook/menu-item.html.twig', [
            'agentsPageUrl' => $this->urlGenerator->generate('commerceagents_agents_page'),
            'isActive' => \in_array($event->getArgument('admin_current_location'), ['commerceagents_agents_page', 'commerceagents_agents_new', 'commerceagents_agents_edit'], true),
        ]));
    }

    public function onModuleConfiguration(HookRenderEvent $event): void
    {
        if (strtolower((string) $event->getArgument('modulecode')) !== 'commerceagents') {
            return;
        }

        $usages = [];
        foreach (self::USAGE_LABELS as $usageId => $label) {
            $usages[] = ['code' => $usageId, 'label' => $label, 'active' => $this->usageRegistry->isActive($usageId)];
        }

        $readiness = $this->buildReadiness();

        $event->add($this->twig->render('@CommerceAgentsModule/backOffice/default-twig/hook/module-configuration.html.twig', [
            'usages' => $usages,
            'readiness' => $readiness,
            'alerts' => $this->buildAlerts($readiness),
            'assistantName' => $this->configService->getAssistantName(),
            'enableFrontChat' => $this->configService->isFrontChatEnabled(),
            'enableCart' => $this->configService->isCartEnabled(),
            'enableCheckout' => $this->configService->isCheckoutEnabled(),
            'enableOrders' => $this->configService->areOrdersEnabled(),
            'maxProactivePrompts' => $this->configService->getMaxProactivePrompts(),
            'lowStockThreshold' => $this->configService->getLowStockThreshold(),
            'policyContentIds' => implode(',', $this->configService->getPolicyContentIds()),
            'saveUrl' => $this->urlGenerator->generate('commerceagents_config_save'),
            'csrfToken' => $this->csrfTokenManager->getToken(self::CSRF_TOKEN_ID)->getValue(),
            'channels' => $this->buildChannelsViewModel(),
        ]));
    }

    /**
     * "Canaux" tab: one card per registered connector, its form
     * fields generated from getSettingsSchema() — never hardcoded per
     * connector — with secret fields (format "uri") masked, exactly like the
     * LLM API key field above.
     *
     * @return list<array<string, mixed>>
     */
    private function buildChannelsViewModel(): array
    {
        $icons = ['mail' => 'bi-envelope', 'mattermost' => 'bi-chat-square-dots', 'slack' => 'bi-slack'];

        $channels = [];
        foreach ($this->channelRegistry->describeAll() as $description) {
            $code = $description['code'];
            $schema = $description['settingsSchema'];
            $current = $this->channelConfig->getSettings($code);
            $secretProperties = ChannelConnectorConfigService::secretProperties($schema);

            $fields = [];
            foreach ($schema['properties'] ?? [] as $name => $definition) {
                $isSecret = \in_array($name, $secretProperties, true);
                $fields[] = [
                    'name' => $name,
                    'label' => $definition['description'] ?? $name,
                    'type' => ($definition['format'] ?? null) === 'email' ? 'email' : ($isSecret ? 'password' : 'text'),
                    'required' => \in_array($name, $schema['required'] ?? [], true),
                    'secret' => $isSecret,
                    'value' => $isSecret ? '' : ($current[$name] ?? ''),
                    'configured' => $isSecret && ($current[$name] ?? '') !== '',
                ];
            }

            $channels[] = [
                'code' => $code,
                'label' => $description['label'],
                'icon' => $icons[$code] ?? 'bi-broadcast',
                'configured' => $current !== [],
                'fields' => $fields,
                'testUrl' => $this->urlGenerator->generate('commerceagents_channels_test', ['code' => $code]),
                'saveUrl' => $this->urlGenerator->generate('commerceagents_channels_save', ['code' => $code]),
            ];
        }

        return $channels;
    }

    /**
     * The checklist of the configuration page: for each assistant what it does, whether it can work and, when it
     * cannot, the first thing that stops it with the link that leads to where the merchant fixes it.
     *
     * @return array{total: int, blocked: int, items: list<array{code: string, label: string, description: string, ready: bool, reason: string|null, message: string|null, range: string|null, url: string|null}>}
     */
    private function buildReadiness(): array
    {
        $items = array_map(
            fn (AiUsageReadiness $readiness): array => [
                'code' => $readiness->usageId,
                'label' => self::USAGE_LABELS[$readiness->usageId],
                'description' => self::USAGE_DESCRIPTIONS[$readiness->usageId],
                'ready' => $readiness->isReady(),
                'reason' => $readiness->reason?->value,
                'message' => $readiness->reason?->message(),
                'range' => $readiness->rangeLabel(),
                'url' => null === $readiness->reason ? null : $this->aiSetupLinks->forReason($readiness->reason, $readiness->usageId),
            ],
            $this->aiReadiness->forUsages(array_keys(self::USAGE_LABELS)),
        );

        return [
            'total' => \count($items),
            'blocked' => \count(array_filter($items, static fn (array $item): bool => !$item['ready'])),
            'items' => $items,
        ];
    }

    /**
     * @param array{total: int, blocked: int, items: list<array<string, mixed>>} $readiness
     *
     * @return list<array{level: string, icon: string, message: string, tab: string, command?: string, params?: array<string, int>, href?: string}>
     */
    private function buildAlerts(array $readiness): array
    {
        $alerts = [];

        if ($this->legacySettingsMigrator->hasLegacySettings()) {
            $alerts[] = [
                'level' => 'danger',
                'icon' => 'bi-arrow-repeat',
                'message' => 'Settings of the former AI layer (keys, budgets) have not been moved to the AI settings of Thelia yet. Run:',
                'tab' => 'assistants',
                'command' => self::MIGRATION_COMMAND,
            ];
        }
        if ($readiness['blocked'] > 0) {
            $alerts[] = [
                'level' => 'warning',
                'icon' => 'bi-key',
                'message' => 1 === $readiness['blocked'] ? 'One assistant out of %total% cannot work yet.' : '%count% assistants out of %total% cannot work yet.',
                'params' => ['%count%' => $readiness['blocked'], '%total%' => $readiness['total']],
                'tab' => 'assistants',
                'href' => '#ca-readiness',
            ];
        }
        if (!$this->configService->isFrontChatEnabled()) {
            $alerts[] = ['level' => 'info', 'icon' => 'bi-chat-left', 'message' => 'The front shopping assistant is disabled.', 'tab' => 'assistants'];
        }

        return $alerts;
    }
}
