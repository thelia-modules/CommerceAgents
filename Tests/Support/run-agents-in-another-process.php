<?php

declare(strict_types=1);

/*
 * Runs a pass of the agents from a process of its own, the way a second cron does: its own kernel, its own
 * connection, its own lock. Run by RunDueConcurrencyTest with the environment of the test process, so that it works on
 * the same database and lock directory. The model call of its first run writes the first marker file, then waits for
 * the second one: the test acts while this pass is in the middle of a run. Prints, as JSON, the runs it drained.
 *
 * Usage: php run-agents-in-another-process.php <Thelia root> <inside marker> <release marker>
 */

use App\Kernel;
use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Agent\Tool\ToolRegistry;
use CommerceAgents\Tests\Support\FakeActorResolver;
use CommerceAgents\Tests\Support\FakeAiGateway;
use CommerceAgents\Tests\Support\FakeAiToolRegistry;
use CommerceAgents\Tests\Support\RunDueFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Ai\AiGatewayInterface;
use Thelia\Domain\Ai\AiRequest;
use Thelia\Domain\Ai\AiResponse;

[, $root, $insideMarker, $releaseMarker] = $argv;

require $root.'/tests/bootstrap.php';

$kernel = new Kernel('test', false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');

$container->get('thelia.translator');
$container->get('thelia.url.manager');
$request = Request::create('http://localhost');
$request->setSession(new Session(new MockArraySessionStorage()));
$container->get('request_stack')->push($request);

$gateway = new class($insideMarker, $releaseMarker) implements AiGatewayInterface {
    private FakeAiGateway $answers;

    public function __construct(private readonly string $insideMarker, private readonly string $releaseMarker)
    {
        $this->answers = new FakeAiGateway();
    }

    public function complete(AiRequest $request): AiResponse
    {
        throw new LogicException('A run streams its answer.');
    }

    public function stream(AiRequest $request): iterable
    {
        file_put_contents($this->insideMarker, (string) getmypid());
        for ($attempt = 0; $attempt < 1200 && !is_file($this->releaseMarker); ++$attempt) {
            usleep(50000);
            clearstatcache();
        }

        return $this->answers->streamed(['Done.'], FakeAiGateway::response('Done.'))->stream($request);
    }
};

$runtime = new AgentRuntime($gateway, new FakeAiToolRegistry(), new ToolRegistry(), new FakeActorResolver());
$drained = RunDueFactory::runDueService($container, $runtime)->run(new DateTimeImmutable(RunDueFactory::NOW));

echo json_encode(['runs' => array_map(static fn ($run): array => [$run->getId(), $run->getStatus()], $drained)], \JSON_THROW_ON_ERROR);

$kernel->shutdown();
