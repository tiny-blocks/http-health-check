<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck;

use Aws\Ssm\Exception\SsmException;
use Aws\Ssm\SsmClient;
use TinyBlocks\HttpHealthCheck\Exceptions\TimeoutOutOfRange;
use TinyBlocks\HttpHealthCheck\Internal\Attempt;
use TinyBlocks\HttpHealthCheck\Internal\CallLimit;
use TinyBlocks\HttpHealthCheck\Internal\ThrottlingCode;

/**
 * {@see HealthCheck} that verifies AWS SSM availability through a lightweight describe call.
 *
 * <p>Limit the call with {@see withTimeout()}. Without it the check waits for as long as the client does, and by
 * default the AWS SDK sets no timeout and repeats a request that timed out.</p>
 *
 * <p>SSM accepts 10 of these calls per second for each account and region by default, shared by the probes of every
 * instance. An answer that only says that the call was throttled is UP, because the service answered.</p>
 */
final readonly class SsmHealthCheck implements HealthCheck
{
    private function __construct(private ?string $name, private CallLimit $limit, private SsmClient $client)
    {
    }

    /**
     * Creates an SsmHealthCheck probing the given SSM client.
     *
     * @param SsmClient $client The SSM client used to check availability.
     * @return SsmHealthCheck The check.
     */
    public static function from(SsmClient $client): SsmHealthCheck
    {
        return new SsmHealthCheck(name: null, limit: CallLimit::ofClient(), client: $client);
    }

    public function name(): ?string
    {
        return $this->name;
    }

    public function check(): Health
    {
        return Attempt::of(probe: function (): Health {
            try {
                $this->client->describeParameters(['MaxResults' => 1, ...$this->limit->options]);
            } catch (SsmException $exception) {
                if (is_null(ThrottlingCode::tryFrom(($exception->getAwsErrorCode() ?? '')))) {
                    throw $exception;
                }
            }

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
        return new SsmHealthCheck(name: $name, limit: $this->limit, client: $this->client);
    }

    public function component(): string
    {
        return 'ssm';
    }

    /**
     * Returns a copy of the SsmHealthCheck with the limit of time of the call replaced.
     *
     * <p>The limit is of this check only, whatever the client says, and the call is not repeated. The credentials
     * keep the limit of their own provider, and a client in the <code>adaptive</code> retry mode can wait before the
     * call, after AWS limits its rate.</p>
     *
     * @param float $seconds The limit in seconds, which can be a fraction of a second, such as <code>0.5</code>.
     * @return SsmHealthCheck A new check limited by the given time.
     * @throws TimeoutOutOfRange If the limit is not finite, or is below one millisecond.
     */
    public function withTimeout(float $seconds): SsmHealthCheck
    {
        return new SsmHealthCheck(
            name: $this->name,
            limit: CallLimit::ofSeconds(seconds: $seconds),
            client: $this->client
        );
    }
}
