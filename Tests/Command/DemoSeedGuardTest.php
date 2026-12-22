<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Command;

use CommerceAgents\Command\DemoSeedCommand;
use CommerceAgents\Service\ModuleAvailabilityInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Thelia\Test\IntegrationTestCase;

/**
 * The demo seed writes made-up data: a shop in production gets none of it without asking for it.
 * The module is reported inactive, so a run that goes past the guard stops before writing.
 */
final class DemoSeedGuardTest extends IntegrationTestCase
{
    public function testTheSeedIsRefusedInProduction(): void
    {
        $tester = $this->commandIn('prod');

        self::assertSame(Command::FAILURE, $tester->execute([]));
        $written = preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('newsletter subscription', $written);
        self::assertStringContainsString('--force', $written);
        self::assertStringNotContainsString('nothing to seed', $written);
    }

    public function testForceLetsTheSeedRunInProduction(): void
    {
        $tester = $this->commandIn('prod');

        self::assertSame(Command::SUCCESS, $tester->execute(['--force' => true]));
        self::assertStringContainsString('nothing to seed', $tester->getDisplay());
    }

    #[DataProvider('otherEnvironments')]
    public function testTheSeedRunsOutsideProduction(string $environment): void
    {
        $tester = $this->commandIn($environment);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('nothing to seed', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherEnvironments(): iterable
    {
        yield 'dev' => ['dev'];
        yield 'test' => ['test'];
    }

    /**
     * The registered command, with another environment and no active module.
     */
    private function commandIn(string $environment): CommandTester
    {
        $registered = $this->getService(DemoSeedCommand::class);
        $inactive = $this->createStub(ModuleAvailabilityInterface::class);
        $inactive->method('isActive')->willReturn(false);

        $arguments = [];
        foreach ((new \ReflectionClass(DemoSeedCommand::class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $name = $parameter->getName();
            $arguments[$name] = match ($name) {
                'environment' => $environment,
                'moduleAvailability' => $inactive,
                default => (new \ReflectionProperty(DemoSeedCommand::class, $name))->getValue($registered),
            };
        }

        return new CommandTester(new DemoSeedCommand(...$arguments));
    }
}
