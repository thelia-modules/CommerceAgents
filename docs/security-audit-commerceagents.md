# Audit de sécurité du module CommerceAgents

**Périmètre** : le module `CommerceAgents` (conformité Thelia 3 : droits, CSRF, Propel, gabarits ; failles applicatives classiques ; risques propres aux LLM et aux agents).
**Méthode** : lecture des zones à risque, traçage du flux de données réel pour chaque piste (pas de constat sans chemin d'exploitation vérifié dans le code), classement Critique, Haute, Moyenne, Basse, Info.
**Version auditée** : 0.5.0, construite sur la couche IA du cœur de Thelia 3.3 (`<thelia>3.3.0</thelia>`).

Ce document a été écrit à l'origine pour la version 0.4 puis refait pour la 0.5.0 : le module a retiré sa propre couche LLM, son serveur MCP et son écran d'approbation au profit de ceux du cœur. Le tableau donne le statut final de chaque constat ; la colonne « Preuve ou renvoi » cite le code ou le test qui le démontre.

## Synthèse

| Sévérité | Nombre | Statut final |
|---|---|---|
| Critique | 0 | Aucun constat : ni exécution de code à distance, ni contournement d'authentification, ni fuite de masse. |
| Haute | 6 | H6 corrigée et conservée ; H1 réglée par le cœur ; H3, H4 et H5 disparues avec le code retiré (H5 des webhooks : client du cœur) ; **H2 n'est plus déclarée corrigée** (décision assumée, voir le tableau). |
| Moyenne | 6 | M3 et M4 corrigées et conservées ; M2, M5 et M6 couvertes par le cœur (M6 en partie) ; M1 reste une limite connue en Thelia 3.3.0. |
| Basse | 6 | B1 et B4 corrigées ; B2, B3 et B5 disparues avec le code retiré ; B6 documentée. |
| Info | 8 | Revérifiées sur le code de la 0.5.0. |

## Constats

### Hautes

| Constat | Sévérité | Statut final | Preuve ou renvoi |
|---|---|---|---|
| H1 : aucune limite réelle de messages sur `/agent/chat` (coût illimité) | Haute | Réglé par le cœur. Le plafond maison par conversation est supprimé ; le débit est limité par acteur (requêtes par minute et par jour de l'usage `commerceagents.shopping_assistant`), et un usage public sans budget reste inactif. Limite connue : voir M1. | `Tests/Service/AiUsageDeclarationTest.php` (`testAVisitorOfThePublicChatIsRateLimitedWithoutAnyWebServerRule`, `testThePublicChatStaysInactiveUntilTheMerchantGivesItABudget`) ; `README.md`, section Security |
| H2 : pas de séparation demandeur / approbateur sur les changements différés | Haute | **Non corrigée, décision assumée.** Le garde avait été posé puis retiré : aucune proposition ne vient d'un humain (elles viennent toujours d'un agent), comparer le demandeur à l'approbateur n'avait plus de sens. En 3.3 l'approbation est celle du cœur et l'auto-approbation est permise : un administrateur peut approuver ce que l'agent qui agit pour lui propose. Le principe des « quatre yeux » est hors périmètre de la 3.3. | `docs/guide-exploitation.md`, point 4 ; `CHANGELOG.md`, 0.5.0 |
| H3 : l'approbation ne relisait pas le droit catalogue réel | Haute | Disparue avec le code retiré (`StagedChangesController`). Le droit natif de l'outil (produits, clients, commandes ou module) est relu à l'approbation par le cœur. | `Tests/Tool/Approval/*ApprovalTest.php` (approbation par l'API du cœur, état relu) ; le droit de l'approbateur est relu par le cœur, hors module |
| H4 : clés API des fournisseurs LLM en clair, puis repli de déchiffrement renvoyant la valeur chiffrée | Haute | Disparue : le module ne stocke plus de clé LLM. Elles sont dans le coffre du cœur ; une clé qui ne se déchiffre pas n'est jamais envoyée au fournisseur. Les clés d'avant sont reportées par `commerceagents:migrate-ai-settings`. | `Tests/Service/Migration/LegacyAiSettingsMigratorTest.php` ; `CHANGELOG.md`, 0.5.0 |
| H5 : SSRF par `base_url` LLM et par les webhooks | Haute | LLM : disparue, les clients HTTP des fournisseurs sont ceux du cœur, qui refusent les réseaux privés par connexion. Webhooks Slack et Mattermost : envoyés par le client HTTP du cœur, l'adresse est validée à l'enregistrement et à chaque connexion. | `Channel/Connector/AbstractWebhookChannelConnector.php` (`WebhookUrlValidator` du cœur) ; `Tests/Channel/Connector/WebhookConnectorWiringTest.php` |
| H6 : fuite de conversation entre identités par réutilisation de session | Haute | Corrigée et conservée. Une conversation n'est réutilisée que si le client et l'administrateur correspondent exactement. | `Service/ConversationService.php` ; `Tests/Service/ConversationServiceTest.php` |

### Moyennes

| Constat | Sévérité | Statut final | Preuve ou renvoi |
|---|---|---|---|
| M1 : limite par IP absente | Moyenne | **Réglée par le cœur à partir de Thelia 3.3.1**, qui compte un visiteur par session et par adresse IP. **Limite connue en 3.3.0** : l'acteur d'un visiteur est sa session, l'IP n'est utilisée que sans session, un client qui abandonne son cookie à chaque requête obtient une nouvelle fenêtre. Prérequis d'exploitation en 3.3.0 : une limite par IP en amont sur `/agent/chat*`. | `README.md`, « Production deployment prerequisites », M1 |
| M2 : DNS rebinding sur les URL sortantes | Moyenne | Couverte : le cœur vérifie l'adresse à chaque connexion, pour les appels LLM et pour les webhooks. Le validateur maison du module est supprimé. | Voir H5 |
| M3 : pas de contrôle CSRF sur les routes JSON du front | Moyenne | Corrigée et conservée. Les 5 routes exigent l'en-tête `X-Requested-With: XMLHttpRequest` (la cinquième, `subscribe-newsletter`, a été ajoutée après le premier audit). | `Controller/Front/ChatController.php` (`assertRequestedWithHeader`, 5 appels) ; `Tests/Controller/Front/ChatControllerCsrfTest.php` |
| M4 : pas de jeton CSRF sur le chat marchand | Moyenne | Corrigée et conservée : jeton `X-CSRF-Token` obligatoire. | `Controller/Admin/MerchantChatController.php` ; `Tests/Controller/Admin/MerchantChatControllerTest.php` |
| M5 : écrasement sans comparaison de l'état (TOCTOU) | Moyenne | Corrigée, puis déplacée dans le cœur. Chaque outil d'écriture compare l'état courant à celui de la proposition ; un écart fait échouer l'approbation sans rien écrire ; une seconde décision est refusée. | `Tests/Tool/Approval/VariantToolsApprovalTest.php` (`testAPriceThatChangedSinceTheProposalMakesTheApprovalFailAndKeepsTheOtherChange`, `testAStockThatChangedSinceTheProposalMakesTheApprovalFail`, `testApprovingAPriceProposalWritesThePriceOnceAndNeverTwice`), `ReviewReplyApprovalTest.php` |
| M6 : pas de séparation instructions / données dans les prompts | Moyenne | Réglée par la couche IA : les résultats d'outils sont enveloppés comme non fiables par la passerelle, le message du visiteur est traité comme une saisie non fiable. Reste côté module : la mémoire et le texte libre du marchand sont injectés tels quels ; une consigne non éditable, placée après eux, interdit la manipulation. | `Tests/Service/SystemPromptFactoryTest.php` (`testManipulationBanComesAfterTheMerchantTextAndTheMemoryInEveryPrompt`) ; l'enveloppe « non fiable » est celle de la passerelle du cœur, hors module |

### Basses

| Constat | Sévérité | Statut final | Preuve ou renvoi |
|---|---|---|---|
| B1 : pas de borne sur `context` et `code` | Basse | Corrigée : `context` limité à 20 clés, 3 niveaux et 2 Ko, `code` à 64 caractères, e-mail à 254, message à 2000. | `Controller/Front/ChatController.php` (constantes `MAX_*`) ; `Tests/Controller/Front/ChatControllerBoundsTest.php` |
| B2 : pas de délai sur les appels LLM | Basse | Disparue avec les clients retirés ; les délais sont ceux du cœur. | Voir H5 |
| B3 : `commerceagents:mcp:serve --admin` sans authentification | Basse | Disparue : la commande et le serveur MCP du module sont supprimés. Le serveur MCP est celui du cœur, avec ses jetons. | `CHANGELOG.md`, 0.5.0, « Removed » |
| B4 : case « appliquer sans validation » enregistrée mais jamais lue | Basse | Corrigée : colonne `agent_definition.auto_apply` supprimée (`Config/update/0.5.0.sql`). | `Tests/Config/UpdateSql050Test.php` |
| B5 : `\|raw` dans le gabarit MCP | Basse | Disparue avec le gabarit. | `git grep -n "|raw" -- templates` |
| B6 : la confidentialité des secrets chiffrés dépend de l'entropie de `kernel.secret` | Basse | Documentée, sans correctif de code. Concerne désormais les seuls réglages de canaux (chiffrement du module) ; les clés LLM sont dans le coffre du cœur. Procédure de rotation : `commerce-agents:rotate-secrets`. | `README.md`, « B6 » |

### Constats ajoutés à la relecture de la 0.5.0

| Constat | Sévérité | Statut final | Preuve ou renvoi |
|---|---|---|---|
| Message d'exception renvoyé au visiteur ou au modèle | Moyenne | Corrigé : une phrase générique et un code de raison pour le visiteur, la phrase du cœur pour l'administrateur, détail au journal ; un outil qui plante ne dit au modèle que l'échec. | `Tests/Agent/AgentRuntimeFailureTest.php` |
| Chat marchand accessible avec le seul droit de lecture du module | Haute | Corrigé : le droit de modification est exigé sur la page et sur les deux routes POST. | `Controller/Admin/MerchantChatController.php` ; `Tests/Controller/Admin/MerchantChatControllerTest.php` (`testBothChatRoutesAreRefusedToAProfileThatOnlyViewsTheModule`) |
| Outils d'administration offerts sans relecture des droits de l'acteur | Haute | Corrigé : l'offre est l'intersection des droits de l'administrateur qui agit et de l'audience de l'usage, relue à chaque appel ; les capacités de l'agent ne font que la restreindre, et chaque outil garde ses propres règles (un run ne reçoit aucun outil du visiteur, un run sans administrateur ne reçoit rien) ; un outil non offert est inconnu. L'administrateur qui agit est celui qui a modifié en dernier ce que fait l'agent ou l'endroit où partent ses sorties (enregistrement, mémoire, activation, skill, réglages d'un canal qu'il utilise) : un administrateur restreint ne peut pas faire travailler un agent avec les droits d'un superadministrateur. | `Tests/Tool/Registry/ModuleToolsRegistryTest.php` (`testASuperAdministratorOnTheMerchantUsageIsOfferedTheAdministratorToolsOnly`), `Tests/Tool/CapabilityFilteringTest.php`, `Tests/Tool/ToolIsolationTest.php` (`testAnAgentRunIsOfferedNoToolOfTheVisitorWhateverItsCapabilities`), `Tests/Service/Run/ActingAdminTest.php` (`testARunWithoutAnAdministratorIsOfferedNoToolAtAll`), `Tests/Service/ActingAdminRecorderTest.php`, `Tests/Controller/Admin/ChannelsConfigControllerTest.php` (`testSavingAChannelMakesTheAdministratorTheOneEveryAgentOnItActsFor`) |
| Propositions (résumé, avant/après) lues par tout administrateur qui voit le module | Moyenne | Corrigé : chaque ligne n'est montrée qu'à l'administrateur qui détient le droit de l'outil, relu par le service d'approbation du cœur (Brief, détail d'un run, page d'un agent, centre de notifications). « Renvoyer le rapport » exige le droit de modification du module. | `Service/Approval/ApprovalVisibility.php` ; `Tests/Controller/Admin/BriefControllerTest.php` (`testAProposalIsShownOnlyToAnAdministratorWhoHoldsTheRightOfItsTool`) et les tests homonymes des trois autres écrans ; `Tests/Controller/Admin/AgentsControllerTest.php` (`testResendingAReportNeedsTheRightToUpdateTheModule`) |
| Modération du chat public en mode bloquant sans connexion Mistral | Moyenne | Corrigé : mode annotation par défaut ; le marchand passe en blocage dans les usages des réglages IA une fois la connexion en place. | `Tests/Service/AiUsageDeclarationTest.php` (`testThePublicChatDeclaresAnAnnotatingModeration`) ; README, « Moderation » |
| Budget public à zéro équivalait à « illimité » | Haute | Corrigé : un usage public sans budget reste inactif. | `Tests/Service/AiUsageDeclarationTest.php` (`testThePublicChatStaysInactiveUntilTheMerchantGivesItABudget`) |
| Triade létale du chat client (données privées, entrée non fiable, action) | Moyenne | Matrice outil par outil dans le README ; le cœur ne signale la triade que pour les outils du registre. Les outils du visiteur sont locaux et isolés du registre. | `README.md`, « Lethal trifecta of the visitor chat » ; `Tests/Tool/ToolIsolationTest.php` |
| `subscribe_to_newsletter` appelable par le modèle du chat public | Moyenne | Corrigé : l'outil sort du chat ; l'inscription ne se fait que par le clic sur la carte. | `Tests/Tool/ToolIsolationTest.php` (`testTheNewsletterSubscriptionIsNotAToolOfTheChat`) |
| Mention « vous échangez avec une IA » absente de plusieurs états du widget et des e-mails | Moyenne | Corrigée sur toutes les surfaces, y compris quand le marchand coupe la mention dans le cœur. | `Tests/Service/Transparency/AiNoticeSurfacesTest.php` |
| Messages proactifs : formulations de pression, absence de date de fin des coupons | Moyenne | Corrigés ; revue et test d'échantillon sur les formules d'urgence. | `docs/ai-act-article-5-review.md` ; `Tests/Service/Proactive/ProactiveTextsPressureTest.php` |

## Constats Info

Revérifiés sur le code de la 0.5.0.

- **Coupons** : le client n'envoie qu'un `code` ; l'éligibilité et le montant sont recalculés côté serveur par l'événement `COUPON_CONSUME`, comme le formulaire du panier.
- **Isolation de `conversationId`** : jamais accepté en entrée depuis le front, toujours dérivé côté serveur.
- **Outils** : l'offre est calculée côté serveur à partir de l'acteur, jamais à partir du texte du modèle ; les outils d'écriture ne font que proposer (voir M5).
- **Serveur MCP** : celui du cœur ; les outils du module déclarés `#[AsAiTool]` y figurent avec les droits de l'administrateur du jeton. Les écritures y sont proposables (`mcp` vaut `true` par défaut) : chaque appel enregistre une proposition qui attend l'approbation d'une personne dans la console du cœur. `send_to_channel` et les deux outils de navigation sont déclarés `mcp: false` ; les outils du visiteur ne sont pas dans le registre du cœur.
- **XSS** : le rendu des réponses du modèle construit le DOM par `createElement` et `textContent`, jamais `innerHTML`.
- **Injection SQL** : aucune requête brute ni concaténation dans un `where()` ; les recherches libres passent par un paramètre lié.

## Gates

Mesurées sur le module seul, contre le cœur 3.3 (couche IA comprise).

| Gate | Résultat |
|---|---|
| PHPUnit (`Tests`, base de test réelle) | OK : 745 tests, 5142 assertions, 0 échec |
| Tests JavaScript (`node --test Tests/js`) | OK : 114 tests, 0 échec |
| Tests du module `Comment` absent | 12 sautés avec la raison « The Comment module is not installed. », 0 échec |
| PHP-CS-Fixer (règles du dépôt Thelia, sans la règle d'en-tête de licence que le module n'a jamais portée) | 0 écart sur 370 fichiers |
| PHPStan niveau 0 | 0 erreur |
| PHPStan niveau 6 (`phpstan.neon.dist` du module ; la baseline ne couvre que le module `Comment`, optionnel) | 0 erreur |

## Limites et prérequis d'exploitation

- Limite par IP en amont sur `/agent/chat*` et plafond de taille du corps de requête : voir le README, « Production deployment prerequisites ».
- `kernel.secret` aléatoire et procédure de rotation : voir le README (B6).
- L'auto-approbation est permise (H2) : le marchand qui veut deux personnes distinctes doit l'organiser par les droits de ses administrateurs.
- Limite connue : l'outil `commerceagents_send_email_to_customer` est rattaché à la capacité `customer.profile.read` (`Agent/Tool/RegistryToolCapabilities.php`) ; un agent qui peut lire le profil d'un client peut donc proposer un e-mail à ce client. La proposition reste soumise à l'approbation d'un administrateur qui détient le droit de l'outil, et rien ne part avant.
- Limite connue, inchangée : `OrderCoupons::apply()` (`Service/Merchant/OrderCoupons.php`) ajoute le coupon à une commande sans recalculer son total ; même comportement sur `main`, hors du périmètre de cette relecture.
- Journal d'actions et erreur du run : le texte d'erreur d'un appel d'outil en échec et ses arguments ne s'affichent, dans le journal d'actions, qu'à l'administrateur qui détient le droit de l'outil (`Service/Approval/ActionLogVisibility.php`). L'erreur du run (`agent_run.error`) ne garde que le nom des outils en échec, jamais le texte (`Service/Run/AgentRunner.php`), pour que le bandeau du run ne contourne pas ce filtre.
- Limite de conception assumée : le résumé du run (`agent_run.summary`) est le texte final du modèle. Il peut reprendre des arguments ou des résultats d'outils dans ses phrases, et il s'affiche à tout administrateur qui a accès au module en lecture, sans filtre par outil. Le module ne peut pas garantir ce que le modèle écrit ; le marchand qui veut le réserver limite le droit de lecture du module (`commerceagents`).
