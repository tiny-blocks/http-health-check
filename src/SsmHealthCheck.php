<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck;

use Aws\Ssm\SsmClient;
use TinyBlocks\HttpHealthCheck\Internal\Attempt;

/**
 * {@see HealthCheck} that verifies AWS SSM availability through a lightweight describe call.
 *
 * <p>Configure the client with a short timeout and without retries, because the check waits for as long as the
 * client does. By default the AWS SDK sets no timeout and repeats a request that timed out.</p>
 *
 * <p>SSM accepts 10 of these calls per second for each account and region by default, shared by the probes of every
 * instance, so register the check as optional.</p>
 */
final readonly class SsmHealthCheck implements HealthCheck
{
    private function __construct(private ?string $name, private SsmClient $client)
    {
    }

    /**
     * Creates an SsmHealthCheck probing the given SSM client.
     *
     * @param SsmClient $client The SSM client used to check availability, configured with a short timeout.
     * @return SsmHealthCheck The check.
     */
    public static function from(SsmClient $client): SsmHealthCheck
    {
        return new SsmHealthCheck(name: null, client: $client);
    }

    public function name(): ?string
    {
        return $this->name;
    }

    public function check(): Health
    {
        return Attempt::of(probe: function (): Health {
            $this->client->describeParameters(['MaxResults' => 1]);

            return Health::up();
        })->health();
    }

    /**
     * Returns a copy of the SsmHealthCheck with the discriminator name set.
     *
     * @param string $name The discriminator distinguishing this check in the report.
     * @return SsmHealthCheck A new check carrying the given name.
     */
    public function withName(string $name): SsmHealthCheck
    {
        return new SsmHealthCheck(name: $name, client: $this->client);
    }

    public function component(): string
    {
        return 'ssm';
    }
}
