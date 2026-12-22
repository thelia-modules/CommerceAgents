<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Agent\History\LlmMessage;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Agent\Tool\ToolRegistry;
use CommerceAgents\Model\AgentConversationQuery;
use CommerceAgents\Model\AgentMessageQuery;
use CommerceAgents\Service\ChatStreamer;
use CommerceAgents\Service\ConversationService;
use CommerceAgents\Service\SessionFreezer;
use CommerceAgents\Service\Suggestion\QuickReplySuggestionResolver;
use CommerceAgents\Tests\Support\FakeAiGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Ai\AiFinishReason;
use Thelia\Domain\Ai\AiResponse;
use Thelia\Domain\Ai\AiTokenUsage;
use Thelia\Domain\Ai\Exception\AiGuardrailBlockedException;
use Thelia\Domain\Ai\Exception\AiRateLimitExceededException;
use Thelia\Domain\Ai\Exception\InactiveAiUsageException;
use Thelia\Domain\Ai\Guardrail\GuardrailStage;
use Thelia\Domain\Ai\Guardrail\GuardrailVerdict;
use Thelia\Domain\Ai\Service\AiFailureExplainer;
use Thelia\Test\IntegrationTestCase;

/**
 * The chat of the visitors and of the merchant, end to end through the SSE
 * transport, against a gateway that never reaches a provider.
 */
final class ChatStreamerTest extends IntegrationTestCase
{
    private const SESSION_PREFIX = 'chat-streamer-test-';

    private FakeAiGateway $gateway;

    private ConversationService $conversations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = new FakeAiGateway();
        $this->conversations = $this->getService(ConversationService::class);
    }

    protected function tearDown(): void
    {
        AgentConversationQuery::create()->filterBySessionRef(self::SESSION_PREFIX.'%', \Propel\Runtime\ActiveQuery\Criteria::LIKE)->delete();

        parent::tearDown();
    }

    private function streamer(): ChatStreamer
    {
        return new ChatStreamer(
            $this->conversations,
            new SessionFreezer(new RequestStack()),
            new AgentRuntime($this->gateway, new \CommerceAgents\Tests\Support\FakeAiToolRegistry(), new ToolRegistry(), new \CommerceAgents\Tests\Support\FakeActorResolver(), null, $this->getService(AiFailureExplainer::class)),
            $this->getService(QuickReplySuggestionResolver::class),
            new NullLogger(),
            $this->getService(Translator::class),
        );
    }

    /**
     * @return array{0: list<array{event: string, data: array<string, mixed>}>, 1: string, 2: int}
     */
    private function play(string $usageId, bool $admin, string $type = 'shopping', string $locale = 'en_US'): array
    {
        $conversation = $this->conversations->getOrCreate($type, self::SESSION_PREFIX.uniqid('', true), null, 'en_US', $admin ? 1 : null);
        $this->conversations->appendMessage($conversation->getId(), 'user', 'Do you sell coffee?');

        $response = $this->streamer()->stream(
            [LlmMessage::user('Do you sell coffee?')],
            'system',
            new ToolContext(isAdmin: $admin, adminId: $admin ? 1 : null, locale: $locale),
            $usageId,
            $conversation,
            'Do you sell coffee?',
        );

        // ChatStreamer flushes after every event: a buffer with a callback
        // collects what each flush sends.
        $raw = '';
        ob_start(static function (string $chunk) use (&$raw): string {
            $raw .= $chunk;

            return '';
        });
        $response->sendContent();
        ob_end_clean();

        $events = [];
        foreach (array_filter(explode("\n\n", $raw)) as $block) {
            preg_match('/^event: (.+)\ndata: (.+)$/s', $block, $matches);
            $events[] = ['event' => $matches[1], 'data' => json_decode($matches[2], true)];
        }

        return [$events, $raw, $conversation->getId()];
    }

    public function testTheVisitorChatStreamsTheAnswerAndKeepsTheCostOutOfTheBrowser(): void
    {
        $this->gateway->streamed(['Yes, ', 'we do.'], new AiResponse('Yes, we do.', null, [], new AiTokenUsage(120, 9), '0.00007000', 'ministral-3b-latest', 'mistral-main', AiFinishReason::Completed, [], 5));

        [$events, $raw, $conversationId] = $this->play(AgentRuntime::SHOPPING_USAGE, false);

        $this->assertSame(['text_delta', 'text_delta', 'done'], array_column($events, 'event'));
        $this->assertStringNotContainsString('0.00007', $raw);
        $this->assertStringNotContainsString('ministral', $raw);
        $this->assertSame('commerceagents.shopping_assistant', $this->gateway->requests[0]->usageId);

        $assistant = AgentMessageQuery::create()->filterByConversationId($conversationId)->filterByRole('assistant')->findOne();
        $this->assertSame('Yes, we do.', $assistant->getContent());
        // Tokens, model and cost are the journal of the core's: the message keeps the text only.
        $this->assertFalse(method_exists($assistant, 'getTokensIn'));
        $this->assertFalse(method_exists($assistant, 'getCost'));
    }

    public function testTheMerchantChatStreamsUnderItsOwnUsage(): void
    {
        $this->gateway->streamed(['Stock is fine.'], FakeAiGateway::response('Stock is fine.'));

        [$events] = $this->play(AgentRuntime::MERCHANT_USAGE, true, 'merchant');

        $this->assertSame(['text_delta', 'done'], array_column($events, 'event'));
        $this->assertSame([], $events[1]['data'], 'the merchant chat keeps its bare done payload');
        $this->assertSame('commerceagents.merchant_assistant', $this->gateway->requests[0]->usageId);
    }

    public function testARateLimitedVisitorGetsOneGenericErrorEvent(): void
    {
        $this->gateway->answer(new AiRateLimitExceededException('commerceagents.shopping_assistant', new \DateTimeImmutable('2026-10-28T10:00:00+00:00')));

        [$events] = $this->play(AgentRuntime::SHOPPING_USAGE, false);

        $this->assertSame(['error'], array_column($events, 'event'));
        $this->assertSame('rate_limit', $events[0]['data']['reason']);
    }

    /**
     * @return iterable<string, array{\Throwable, string}>
     */
    public static function refusals(): iterable
    {
        yield 'no budget' => [new InactiveAiUsageException('commerceagents.shopping_assistant'), "L'assistant n'est pas disponible pour le moment."];
        yield 'too fast' => [new AiRateLimitExceededException('commerceagents.shopping_assistant', new \DateTimeImmutable('2026-10-28T10:00:00+00:00')), 'Vous envoyez des messages trop vite. Réessayez dans un instant.'];
        yield 'crash' => [new \RuntimeException('boom'), "L'assistant a rencontré une erreur inattendue."];
    }

    #[DataProvider('refusals')]
    public function testAVisitorReadsTheRefusalInTheLanguageOfThePage(\Throwable $refusal, string $expected): void
    {
        $this->gateway->answer($refusal);

        [$events] = $this->play(AgentRuntime::SHOPPING_USAGE, false, locale: 'fr_FR');

        $this->assertSame($expected, $events[0]['data']['message']);
    }

    public function testAnAdministratorReadsTheExplanationOfTheCoreAsItIs(): void
    {
        $refusal = new InactiveAiUsageException('commerceagents.merchant_assistant');
        $this->gateway->answer($refusal);

        [$events] = $this->play(AgentRuntime::MERCHANT_USAGE, true, 'merchant', 'fr_FR');

        $this->assertSame($this->getService(AiFailureExplainer::class)->explain($refusal, 'fr_FR'), $events[0]['data']['message']);
        $this->assertNotSame("L'assistant n'est pas disponible pour le moment.", $events[0]['data']['message']);
    }

    public function testAGuardrailRefusalNeverShowsItsReasonToTheVisitor(): void
    {
        $this->gateway->answer(new AiGuardrailBlockedException(GuardrailVerdict::fail('mistral_moderation', GuardrailStage::Input, 'self_harm: classified 0.98')));

        [$events, $raw] = $this->play(AgentRuntime::SHOPPING_USAGE, false);

        $this->assertSame('refused', $events[0]['data']['reason']);
        $this->assertStringNotContainsString('self_harm', $raw);
    }

    public function testAnUnexpectedExceptionNeverLeaksItsMessageToTheBrowser(): void
    {
        $this->gateway->answer(new \RuntimeException('SQLSTATE[HY000]: connection to db.internal refused'));

        [$events, $raw] = $this->play(AgentRuntime::SHOPPING_USAGE, false);

        $this->assertSame(['error'], array_column($events, 'event'));
        $this->assertSame('The assistant hit an unexpected error.', $events[0]['data']['message']);
        $this->assertStringNotContainsString('SQLSTATE', $raw);
        $this->assertStringNotContainsString('db.internal', $raw);
    }
}
