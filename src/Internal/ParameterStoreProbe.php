<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Internal;

use Aws\Ssm\Exception\SsmException;
use Aws\Ssm\SsmClient;
use TinyBlocks\HttpHealthCheck\Health;

final readonly class ParameterStoreProbe
{
    private function __construct(private CallLimit $limit, private SsmClient $client)
    {
    }

    public static function from(CallLimit $limit, SsmClient $client): ParameterStoreProbe
    {
        return new ParameterStoreProbe(limit: $limit, client: $client);
    }

    public function health(): Health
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
}
