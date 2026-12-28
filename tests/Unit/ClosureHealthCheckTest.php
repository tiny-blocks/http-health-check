<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TinyBlocks\HttpHealthCheck\ClosureHealthCheck;
use TinyBlocks\HttpHealthCheck\Health;
use TypeError;

final class ClosureHealthCheckTest extends TestCase
{
    public function testNameWhenNotSetThenReturnsNull(): void
    {
        /** @Given a check without a discriminator */
        $check = ClosureHealthCheck::from(probe: static fn(): Health => Health::up(), component: 'cache');

        /** @When asking for its name */
        $name = $check->name();

        /** @Then there is none */
        self::assertNull($name);
    }

    public function testFromThenCarriesTheGivenComponent(): void
    {
        /** @Given a check over a closure */
        $check = ClosureHealthCheck::from(probe: static fn(): Health => Health::up(), component: 'cache');

        /** @When asking for its component */
        $component = $check->component();

        /** @Then it is the given one */
        self::assertSame('cache', $component);
    }

    public function testWithNameThenReturnsANamedCopyOfTheCheck(): void
    {
        /** @Given the health of a full disk */
        $health = Health::down(detail: 'The disk is full.');

        /** @And a check whose closure reports it */
        $check = ClosureHealthCheck::from(probe: static fn(): Health => $health, component: 'storage');

        /** @When setting the discriminator */
        $named = $check->withName(name: 'uploads');

        /** @Then the copy carries the discriminator */
        self::assertSame('uploads', $named->name());

        /** @And the copy keeps the component */
        self::assertSame('storage', $named->component());

        /** @And the copy keeps the closure */
        self::assertSame($health, $named->check());

        /** @And the original stays without a discriminator */
        self::assertNull($check->name());
    }

    public function testCheckWhenClosureReturnsAHealthThenReportsIt(): void
    {
        /** @Given the health of a dependency */
        $health = Health::up(detail: 'The cache answered.');

        /** @And a check whose closure reports it */
        $check = ClosureHealthCheck::from(probe: static fn(): Health => $health, component: 'cache');

        /** @When checking the dependency */
        $reported = $check->check();

        /** @Then the health is the one of the closure */
        self::assertSame($health, $reported);
    }

    #[DataProvider('probesWithoutHealthDataProvider')]
    public function testCheckWhenClosureReturnsNoHealthThenHealthIsDown(Closure $probe): void
    {
        /** @Given a check whose closure does not return a health */
        $check = ClosureHealthCheck::from(probe: $probe, component: 'cache');

        /** @When checking the dependency */
        $health = $check->check();

        /** @Then the health is down */
        self::assertTrue($health->isDown());

        /** @And the failure tells the wrong type */
        self::assertInstanceOf(TypeError::class, $health->failure());
    }

    public function testCheckWhenClosureThrowsThenHealthIsDownWithNeutralDetail(): void
    {
        /** @Given the failure of an unreachable dependency */
        $failure = new RuntimeException(message: 'connection refused by 10.0.0.7');

        /** @And a check whose closure throws it */
        $check = ClosureHealthCheck::from(probe: static fn(): Health => throw $failure, component: 'cache');

        /** @When checking the dependency */
        $health = $check->check();

        /** @Then the health is down */
        self::assertTrue($health->isDown());

        /** @And the detail is neutral */
        self::assertSame('The dependency did not answer its health probe.', $health->detail);

        /** @And the original failure is kept beside the detail */
        self::assertSame($failure, $health->failure());
    }

    /**
     * @return array<string, array<string, Closure>>
     */
    public static function probesWithoutHealthDataProvider(): array
    {
        return [
            'True'    => ['probe' => static fn(): bool => true],
            'Nothing' => ['probe' => static fn(): null => null]
        ];
    }
}
