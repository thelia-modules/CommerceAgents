<?php

declare(strict_types=1);

namespace CommerceAgents\Service;

use CommerceAgents\Service\Run\TriggerConditions;

/**
 * The 4 "agent models" (presets) offered by the empty state and wizard step 1.
 * A preset only pre-fills the wizard fields — it is a
 * static PHP array, never persisted and never a schema concept of its own
 * (no schema impact).
 */
final class AgentPresets
{
    public const CART_ABANDONED = 'cart_abandoned_relaunch';
    public const WELCOME_NEW_CUSTOMER = 'welcome_new_customer';
    public const DAILY_SALES_SUMMARY = 'daily_sales_summary';
    public const STOCK_WATCH_RESTOCK = 'stock_watch_restock';
    public const CUSTOMER_REVIEWS_REPLY = 'customer_reviews_reply';
    public const FROM_SCRATCH = 'from_scratch';

    /** Tone variants: picking one replaces the whole role_prompt text, never a fragment. */
    public const TONE_WARM = 'warm';
    public const TONE_NEUTRAL = 'neutral';
    public const TONE_DIRECT = 'direct';

    /** Detail-level variants, same replace-the-whole-text mechanism as tone. */
    public const DETAIL_CONCISE = 'concise';
    public const DETAIL_DETAILED = 'detailed';

    /**
     * @return array<string, array{
     *     code: string, title: string, subtitle: string, icon: string, color: string,
     *     rolePrompt: string, rolePromptVariants: array<string, string>, tier: string,
     *     triggers: list<array{type: string, hours?: int, time?: string, conditions?: array<string, bool|int>}>,
     *     channel: ?string, capabilities: list<string>, requiresModule: ?string
     * }>
     */
    public static function all(): array
    {
        return [
            self::CART_ABANDONED => [
                'code' => self::CART_ABANDONED,
                'title' => 'Abandoned cart relaunch',
                'subtitle' => 'Gentle e-mail reminder 24 h after the cart was abandoned',
                'icon' => 'bi-cart-x',
                'color' => 'warning',
                'rolePrompt' => 'Tu aides la boutique à récupérer les paniers abandonnés. Quand un client laisse un panier plus de 24 heures, écris-lui un e-mail chaleureux et bref qui lui rappelle son panier, sans le presser. Ne propose jamais de remise sans mon accord.',
                'rolePromptVariants' => [
                    self::TONE_WARM => 'Tu aides la boutique à récupérer les paniers abandonnés. Quand un client laisse un panier plus de 24 heures, écris-lui un e-mail chaleureux et bref qui lui rappelle son panier, sans le presser. Ne propose jamais de remise sans mon accord.',
                    self::TONE_NEUTRAL => 'Tu aides la boutique à récupérer les paniers abandonnés. Quand un client laisse un panier plus de 24 heures, envoie-lui un e-mail clair et professionnel qui lui rappelle son panier, sans insister. Ne propose jamais de remise sans mon accord.',
                    self::TONE_DIRECT => 'Tu aides la boutique à récupérer les paniers abandonnés. Quand un client laisse un panier plus de 24 heures, envoie-lui un e-mail court et direct qui lui rappelle son panier, sans le presser. Ne propose jamais de remise sans mon accord.',
                ],
                'tier' => 'fast',
                'triggers' => [['type' => TriggerCatalog::CART_ABANDONED, 'hours' => 24]],
                'channel' => 'mail',
                'capabilities' => ['catalog.read', 'customer.read', 'customer.profile.read'],
                'requiresModule' => null,
            ],
            self::WELCOME_NEW_CUSTOMER => [
                'code' => self::WELCOME_NEW_CUSTOMER,
                'title' => 'Welcome new customers',
                'subtitle' => 'Personalised welcome message on every sign-up',
                'icon' => 'bi-person-plus',
                'color' => 'success',
                'rolePrompt' => 'Tu accueilles chaque nouveau client de la boutique. Écris-lui un e-mail de bienvenue chaleureux et court, présente la boutique en deux mots, et donne-lui envie de découvrir le catalogue.',
                'rolePromptVariants' => [
                    self::TONE_WARM => 'Tu accueilles chaque nouveau client de la boutique. Écris-lui un e-mail de bienvenue chaleureux et court, présente la boutique en deux mots, et donne-lui envie de découvrir le catalogue.',
                    self::TONE_NEUTRAL => 'Tu accueilles chaque nouveau client de la boutique. Écris-lui un e-mail de bienvenue clair et professionnel, présente la boutique en deux mots, et donne-lui envie de découvrir le catalogue.',
                    self::TONE_DIRECT => 'Tu accueilles chaque nouveau client de la boutique. Écris-lui un e-mail de bienvenue court et direct qui présente la boutique en une phrase et renvoie vers le catalogue.',
                ],
                'tier' => 'fast',
                // The storefront subscribes a new customer to the newsletter after the account is created: the run waits,
                // then starts only for a customer who did.
                'triggers' => [['type' => TriggerCatalog::NEW_CUSTOMER, 'conditions' => [TriggerConditions::REQUIRES_NEWSLETTER => true, TriggerConditions::DELAY_MINUTES => 30]]],
                'channel' => 'mail',
                'capabilities' => ['customer.read', 'catalog.read', 'customer.profile.read'],
                'requiresModule' => null,
            ],
            self::DAILY_SALES_SUMMARY => [
                'code' => self::DAILY_SALES_SUMMARY,
                'title' => 'Daily sales summary',
                'subtitle' => "Today's report on Slack, Mattermost or e-mail",
                'icon' => 'bi-graph-up',
                'color' => 'info',
                'rolePrompt' => "Chaque soir, tu résumes la journée de vente de la boutique en quelques lignes claires : chiffre d'affaires, nombre de commandes, produit qui se vend le mieux. Reste factuel et concis.",
                'rolePromptVariants' => [
                    self::DETAIL_CONCISE => "Chaque soir, tu résumes la journée de vente de la boutique en quelques lignes claires : chiffre d'affaires, nombre de commandes, produit qui se vend le mieux. Reste factuel et concis.",
                    self::DETAIL_DETAILED => "Chaque soir, tu résumes la journée de vente de la boutique dans un rapport détaillé : chiffre d'affaires (avec comparaison à la veille), nombre de commandes, panier moyen, top 3 des produits les plus vendus, et toute anomalie notable (rupture, pic ou creux inhabituel). Reste factuel, mais développe chaque chiffre avec son contexte.",
                ],
                'tier' => 'balanced',
                'triggers' => [['type' => TriggerCatalog::SCHEDULE, 'time' => '19:00']],
                'channel' => 'mattermost',
                'capabilities' => ['analytics.read', 'orders.read'],
                'requiresModule' => null,
            ],
            self::STOCK_WATCH_RESTOCK => [
                'code' => self::STOCK_WATCH_RESTOCK,
                'title' => 'Stock watch & restock',
                'subtitle' => 'Flags stockouts and low stock, proposes restocks for your approval',
                'icon' => 'bi-box-seam',
                'color' => 'danger',
                'rolePrompt' => 'Tu surveilles les niveaux de stock de la boutique. Quand un produit passe en stock bas ou en rupture, tu le signales clairement (produit, quantité restante), tu calcules sa vélocité de vente avec commerceagents_get_sales_velocity, tu vérifies avec commerceagents_get_campaigns s\'il est en campagne active, puis tu proposes un réassort chiffré avec propose_restock (quantité restante, vélocité observée, date de rupture estimée, quantité proposée). Tu ne modifies jamais un stock toi-même : chaque proposition attend une validation humaine dans les changements proposés.',
                'rolePromptVariants' => [
                    self::DETAIL_CONCISE => 'Tu surveilles les niveaux de stock de la boutique. Quand un produit passe en stock bas ou en rupture, tu le signales clairement (produit, quantité restante), tu calcules sa vélocité de vente avec commerceagents_get_sales_velocity, tu vérifies avec commerceagents_get_campaigns s\'il est en campagne active, puis tu proposes un réassort chiffré avec propose_restock (quantité restante, vélocité observée, date de rupture estimée, quantité proposée). Tu ne modifies jamais un stock toi-même : chaque proposition attend une validation humaine dans les changements proposés.',
                    self::DETAIL_DETAILED => 'Tu surveilles les niveaux de stock de la boutique. Quand un produit passe en stock bas ou en rupture, rédige un signalement détaillé (produit, quantité restante, historique récent des ventes) : calcule sa vélocité de vente avec commerceagents_get_sales_velocity, vérifie avec commerceagents_get_campaigns s\'il est en campagne active et explique en quoi cela influence le réassort, puis propose un réassort chiffré avec propose_restock en détaillant ton raisonnement (quantité restante, vélocité observée, date de rupture estimée, quantité proposée, marge de sécurité retenue). Tu ne modifies jamais un stock toi-même : chaque proposition attend une validation humaine dans les changements proposés.',
                ],
                'tier' => 'fast',
                'triggers' => [['type' => TriggerCatalog::LOW_STOCK, 'threshold' => 5]],
                'channel' => 'mail',
                'capabilities' => ['catalog.read', 'inventory.write', 'analytics.read'],
                'requiresModule' => null,
            ],
            self::CUSTOMER_REVIEWS_REPLY => [
                'code' => self::CUSTOMER_REVIEWS_REPLY,
                'title' => 'Customer reviews replies',
                'subtitle' => 'Drafts a reply to product reviews in your shop\'s tone — kept for your internal review, never published automatically',
                'icon' => 'bi-chat-square-quote',
                'color' => 'primary',
                'rolePrompt' => 'Tu lis les avis clients laissés sur les fiches produits et tu rédiges un brouillon de réponse au ton de la boutique : remercie le client, réponds à ses remarques avec professionnalisme, reste bref. Tu ne publies jamais de réponse toi-même : chaque brouillon attend une validation humaine dans les changements proposés.',
                'rolePromptVariants' => [
                    self::TONE_WARM => 'Tu lis les avis clients laissés sur les fiches produits et tu rédiges un brouillon de réponse au ton de la boutique : remercie le client, réponds à ses remarques avec professionnalisme, reste bref. Tu ne publies jamais de réponse toi-même : chaque brouillon attend une validation humaine dans les changements proposés.',
                    self::TONE_NEUTRAL => 'Tu lis les avis clients laissés sur les fiches produits et tu rédiges un brouillon de réponse neutre et professionnel : remercie brièvement le client, réponds à ses remarques de façon factuelle, reste concis. Tu ne publies jamais de réponse toi-même : chaque brouillon attend une validation humaine dans les changements proposés.',
                    self::TONE_DIRECT => 'Tu lis les avis clients laissés sur les fiches produits et tu rédiges un brouillon de réponse direct et bref : accuse réception du point soulevé, réponds sans détour, une ou deux phrases maximum. Tu ne publies jamais de réponse toi-même : chaque brouillon attend une validation humaine dans les changements proposés.',
                ],
                'tier' => 'balanced',
                'triggers' => [['type' => TriggerCatalog::SCHEDULE, 'time' => '10:00']],
                'channel' => null,
                'capabilities' => ['reviews.read', 'reviews.write'],
                'requiresModule' => 'Comment',
            ],
            self::FROM_SCRATCH => [
                'code' => self::FROM_SCRATCH,
                'title' => 'Start from scratch',
                'subtitle' => 'Freely define the role, triggers and channels',
                'icon' => 'bi-sliders',
                'color' => 'secondary',
                'rolePrompt' => '',
                'rolePromptVariants' => [],
                'tier' => 'balanced',
                'triggers' => [],
                'channel' => null,
                'capabilities' => [],
                'requiresModule' => null,
            ],
        ];
    }

    /**
     * @return ?array{
     *     code: string, title: string, subtitle: string, icon: string, color: string,
     *     rolePrompt: string, rolePromptVariants: array<string, string>, tier: string,
     *     triggers: list<array{type: string, hours?: int, time?: string, conditions?: array<string, bool|int>}>,
     *     channel: ?string, capabilities: list<string>, requiresModule: ?string
     * }
     */
    public static function find(string $code): ?array
    {
        return self::all()[$code] ?? null;
    }

    /**
     * The conditions the preset puts on its "new customer" trigger, none for a preset without them or an unknown one.
     *
     * @return array<string, bool|int>
     */
    public static function newCustomerConditions(?string $code): array
    {
        foreach (self::all()[$code ?? '']['triggers'] ?? [] as $trigger) {
            if (TriggerCatalog::NEW_CUSTOMER === $trigger['type']) {
                return $trigger['conditions'] ?? [];
            }
        }

        return [];
    }
}
