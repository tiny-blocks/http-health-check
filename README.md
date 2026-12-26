# Http Health Check

[![License](https://img.shields.io/badge/license-MIT-green)](https://github.com/tiny-blocks/http-health-check/blob/main/LICENSE)

* [Overview](#overview)
* [Installation](#installation)
* [How to use](#how-to-use)
    + [Liveness handler](#liveness-handler)
    + [Readiness handler](#readiness-handler)
    + [Timeouts](#timeouts)
    + [Database checks with Doctrine](#database-checks-with-doctrine)
    + [AWS SSM checks](#aws-ssm-checks)
    + [HTTP upstream checks](#http-upstream-checks)
    + [Drain marker](#drain-marker)
    + [Custom health checks](#custom-health-checks)
    + [Redacting a third-party check](#redacting-a-third-party-check)
    + [Observing failures](#observing-failures)
    + [Readiness payload](#readiness-payload)
* [License](#license)
* [Contributing](#contributing)

## Overview

Framework-agnostic, infrastructure-agnostic readiness and liveness checking, exposed over HTTP through
PSR-15 request handlers.

The library separates two concerns. The domain (`HealthCheck`, `Health`, `Status`, `Readiness`,
`HealthChecks`, `HealthReport`) describes dependencies and aggregates their outcome without importing
Doctrine, AWS, or PSR. It is usable outside HTTP. The HTTP adapter (`LivenessHandler`,
`ReadinessHandler`, `DrainMarker`) is the deliverable you route your probes to.

Each dependency is registered as critical or optional. The aggregate readiness follows a single rule:
any critical check down makes the service `UNAVAILABLE`, otherwise any optional check down makes it
`DEGRADED`, otherwise it is `HEALTHY`. An empty set of checks is `HEALTHY` because nothing was
registered. The readiness endpoint maps that outcome to an HTTP status.

| Readiness     | Meaning                                                       | HTTP status |
|---------------|---------------------------------------------------------------|-------------|
| `HEALTHY`     | Every critical check is up and no optional check is down.     | `200`       |
| `DEGRADED`    | Every critical check is up, at least one optional check down. | `200`       |
| `UNAVAILABLE` | At least one critical check is down, or the service drains.   | `503`       |

Three concrete drivers ship with the library: `DoctrineHealthCheck` for databases, `SsmHealthCheck`
for AWS SSM, and `HttpHealthCheck` for upstream services. The third-party packages of the first two are
optional. Install `doctrine/dbal` only when you use the Doctrine driver, and `aws/aws-sdk-php` only when
you use the SSM driver. Every check exposes a generic `component()` category (for example "database"),
never a specific host or connection name.

The readiness payload never carries the message of an exception, because a driver message can reveal
hosts, users, and queries ([CWE-209](https://cwe.mitre.org/data/definitions/209.html)). A check that
fails with an exception reports a fixed neutral detail, and operators receive the original failure
through a [failure listener](#observing-failures). `FailureLogger` is a ready one for any PSR-3 logger.

## Installation

```bash
composer require tiny-blocks/http-health-check
```

## How to use

### Liveness handler

The liveness endpoint answers `200` as long as the process can serve the request. It runs no checks
and exists to tell an orchestrator whether the process should be restarted.

Every response of both handlers carries `Cache-Control: no-store`, so a proxy or a CDN in front of the endpoint
never answers with an old outcome.

```php
<?php

declare(strict_types=1);

use TinyBlocks\HttpHealthCheck\LivenessHandler;

# LivenessHandler is a PSR-15 RequestHandlerInterface.
$handler = LivenessHandler::create();

# Route your liveness endpoint (for example, GET /health/live) to this handler.
# handle() returns a PSR-7 response with status 200 and body {"status":"UP"}.
$response = $handler->handle($request);
```

### Readiness handler

The readiness endpoint runs every registered check and maps the aggregate readiness to an HTTP status.
Register each dependency as critical or optional. A critical failure returns `503`, an optional
failure keeps `200` while reporting `DEGRADED`.

```php
<?php

declare(strict_types=1);

use Aws\Ssm\SsmClient;
use Doctrine\DBAL\DriverManager;
use TinyBlocks\HttpHealthCheck\DoctrineHealthCheck;
use TinyBlocks\HttpHealthCheck\HealthChecks;
use TinyBlocks\HttpHealthCheck\ReadinessHandler;
use TinyBlocks\HttpHealthCheck\SsmHealthCheck;

# The checks wait for as long as their clients do, so each client has a short timeout.
$connection = DriverManager::getConnection([
    'host'          => 'localhost',
    'user'          => 'user',
    'dbname'        => 'app',
    'driver'        => 'pdo_pgsql',
    'password'      => 'pass',
    'driverOptions' => [PDO::ATTR_TIMEOUT => 2]
]);
$client = new SsmClient([
    'http'    => ['timeout' => 1, 'connect_timeout' => 0.5],
    'region'  => 'us-east-1',
    'retries' => 0,
    'version' => 'latest'
]);

# A failing critical check makes the service UNAVAILABLE (503).
# A failing optional check only marks the service DEGRADED (still 200).
$checks = HealthChecks::createFromEmpty()
    ->withCritical(check: DoctrineHealthCheck::from(connection: $connection)->withName(name: 'primary'))
    ->withOptional(check: SsmHealthCheck::from(client: $client));

# Route your readiness endpoint (for example, GET /health/ready) to this handler.
$handler = ReadinessHandler::from(checks: $checks);

$response = $handler->handle($request);
```

`HealthChecks` is immutable. Every `withCritical` and `withOptional` returns a new set, so the
original is never mutated.

### Timeouts

Checks run one after the other, so the readiness response takes the sum of their times. An optional check that
hangs holds the response as long as a critical one does. The library sets no timeout, because it belongs to the
client you hand over. Give the checks clients of their own with short timeouts, and keep the sum below the timeout
of the probe that calls your readiness endpoint, which is 1 second by default in Kubernetes.

| Check                 | Configuration in the examples                                            | Longest wait                |
|-----------------------|--------------------------------------------------------------------------|-----------------------------|
| `SsmHealthCheck`      | `'http' => ['timeout' => 1, 'connect_timeout' => 0.5]`, `'retries' => 0` | About 1 second.             |
| `HttpHealthCheck`     | `['timeout' => 1, 'connect_timeout' => 0.5]`                             | About 1 second.             |
| `DoctrineHealthCheck` | `'driverOptions' => [PDO::ATTR_TIMEOUT => 2]`                            | About 2 seconds to connect. |

* **AWS SDK.** By default it sets no timeout and repeats a request that timed out, so set `retries` to `0` as well.
  Credentials read from the metadata service of AWS have a timeout of their own, `AWS_METADATA_SERVICE_TIMEOUT`.
* **Doctrine.** The option limits the connection, not the query. Limit the query in the database, for example with
  `statement_timeout` in PostgreSQL.

### Database checks with Doctrine

`DoctrineHealthCheck` verifies database availability by issuing a SQL query through a Doctrine DBAL
connection. The default probe is the platform's own dummy select, resolved from the connection, so it
works on any DBAL platform without assuming a specific database. Customize the probe query and the
report name when a service runs more than one database.

```php
<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use TinyBlocks\HttpHealthCheck\DoctrineHealthCheck;
use TinyBlocks\HttpHealthCheck\HealthChecks;

# doctrine/dbal is only required when you use DoctrineHealthCheck.
$connection = DriverManager::getConnection([
    'host'          => 'localhost',
    'user'          => 'user',
    'dbname'        => 'app',
    'driver'        => 'pdo_pgsql',
    'password'      => 'pass',
    'driverOptions' => [PDO::ATTR_TIMEOUT => 2]
]);

$checks = HealthChecks::createFromEmpty()
    ->withCritical(
        check: DoctrineHealthCheck::from(connection: $connection)
            ->withName(name: 'primary')
            ->withQuery(query: 'SELECT version()')
    );
```

### AWS SSM checks

`SsmHealthCheck` verifies AWS SSM availability through a lightweight describe call. Register it as
optional when the service can still serve traffic while SSM is unreachable.

```php
<?php

declare(strict_types=1);

use Aws\Ssm\SsmClient;
use TinyBlocks\HttpHealthCheck\HealthChecks;
use TinyBlocks\HttpHealthCheck\SsmHealthCheck;

# aws/aws-sdk-php is only required when you use SsmHealthCheck.
# Without the timeouts the check can wait forever, and each retry waits again.
$client = new SsmClient([
    'http'    => ['timeout' => 1, 'connect_timeout' => 0.5],
    'region'  => 'us-east-1',
    'retries' => 0,
    'version' => 'latest'
]);

$checks = HealthChecks::createFromEmpty()
    ->withOptional(check: SsmHealthCheck::from(client: $client)->withName(name: 'parameters'));
```

### HTTP upstream checks

`HttpHealthCheck` verifies another service by sending a GET request through the `Http` facade of
[tiny-blocks/http](https://github.com/tiny-blocks/http). Any 2xx status is UP. Any other status is DOWN,
with a detail that carries only the status code. An upstream that cannot be reached is DOWN with the
neutral detail. Both reach the [failure listener](#observing-failures).

```php
<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use TinyBlocks\Http\Client\Transports\NetworkTransport;
use TinyBlocks\Http\Http;
use TinyBlocks\HttpHealthCheck\HealthChecks;
use TinyBlocks\HttpHealthCheck\HttpHealthCheck;

# Any PSR-18 client works. This one is guzzlehttp/guzzle.
# The check waits for as long as the client does, so give it a client of its own with a short timeout.
$client = new Client(config: ['timeout' => 1, 'connect_timeout' => 0.5]);

$http = Http::with(
    baseUrl: 'https://payment.example.com',
    transport: NetworkTransport::with(client: $client, factory: new HttpFactory())
);

$checks = HealthChecks::createFromEmpty()
    ->withOptional(
        check: HttpHealthCheck::from(http: $http, path: '/health/live', component: 'payment')
            ->withName(name: 'primary')
    );
```

Two choices keep one failing service from spreading to its callers:

* **Use a short timeout.** PSR-18 does not standardize timeouts, so configure them on the client, and count them
  in the [sum of all checks](#timeouts).
* **Register the upstream as optional.** A critical upstream takes every instance of your service out of
  rotation when it goes down, and the services that call yours follow. Optional reports `DEGRADED` and
  keeps serving. For the same reason, probe the liveness endpoint of the upstream, not its readiness.

### Drain marker

A drain marker lets an orchestrator gracefully remove an instance from rotation. While the watched
file exists, the readiness endpoint short-circuits to `503` without running any check, so traffic
stops before the process shuts down. Use `default()` to watch `/tmp/draining`, or `from()` to watch a
custom path.

```php
<?php

declare(strict_types=1);

use TinyBlocks\HttpHealthCheck\DrainMarker;
use TinyBlocks\HttpHealthCheck\HealthChecks;
use TinyBlocks\HttpHealthCheck\ReadinessHandler;

# Watch the default path (/tmp/draining).
$default = DrainMarker::default();

# Or watch a custom path.
$custom = DrainMarker::from(path: '/var/run/app/draining');

$handler = ReadinessHandler::from(checks: HealthChecks::createFromEmpty(), drainMarker: $custom);
```

### Custom health checks

Implement `HealthCheck` to verify any dependency. The `component()` is the generic category exposed in
the report, the optional `name()` distinguishes checks that share a component, and `check()` catches
its own infrastructure failures and reports them with `Health::failed()`. The response carries a neutral
detail, and the exception reaches only the [failure listener](#observing-failures). An exception that
escapes from a registered check is reported the same way.

When the check can tell more than the neutral detail, use `Health::failedWithDetail()`, which publishes your
detail and hands the exception over to the listener. `Health::down()` carries no exception, so it never
notifies the listener.

The `detail` of `Health::up()`, `Health::down()`, and `Health::failedWithDetail()` is published as given.
Write a fixed text there, never the message of an exception.

```php
<?php

declare(strict_types=1);

use TinyBlocks\HttpHealthCheck\Health;
use TinyBlocks\HttpHealthCheck\HealthCheck;
use TinyBlocks\HttpHealthCheck\HealthChecks;

final readonly class RedisHealthCheck implements HealthCheck
{
    public function __construct(private Redis $client)
    {
    }

    public function name(): ?string
    {
        return null;
    }

    public function check(): Health
    {
        # Hand the exception over instead of publishing its message.
        try {
            $this->client->ping();

            return Health::up();
        } catch (Throwable $exception) {
            return Health::failed(failure: $exception);
        }
    }

    public function component(): string
    {
        return 'cache';
    }
}

$checks = HealthChecks::createFromEmpty()->withOptional(check: new RedisHealthCheck(client: $redis));
```

### Redacting a third-party check

`RedactedHealthCheck` decorates a check that you cannot change and that writes its own message in the
detail. An UP outcome loses its detail, and a DOWN outcome carries the neutral one. The name, the
component, and the failure behind a DOWN outcome are preserved. The discarded detail is not kept, so in a
check of your own prefer `Health::failed()`.

```php
<?php

declare(strict_types=1);

use TinyBlocks\HttpHealthCheck\HealthChecks;
use TinyBlocks\HttpHealthCheck\RedactedHealthCheck;

# $thirdParty is any HealthCheck whose detail is not safe to expose.
$checks = HealthChecks::createFromEmpty()
    ->withCritical(check: RedactedHealthCheck::from(check: $thirdParty));
```

### Observing failures

A failure listener receives the exceptions kept out of the response, each one with the measured
`DependencyHealth` of its dependency. The listener is optional. Without one, the failures are discarded.
`FailureLogger` is the ready listener, and it writes to any PSR-3 logger.

```php
<?php

declare(strict_types=1);

use TinyBlocks\HttpHealthCheck\FailureLogger;
use TinyBlocks\HttpHealthCheck\ReadinessHandler;

# $checks is the HealthChecks set, and $logger is any Psr\Log\LoggerInterface.
$handler = ReadinessHandler::from(checks: $checks)
    ->withFailureListener(listener: FailureLogger::from(logger: $logger));
```

Each failure is one entry with the message `Health check failed.`, at level `error` for a critical dependency
and `warning` for an optional one. The class and the message of the failure are also written as text, so the
entry stays useful when the logger ignores the exception object.

| Context key       | Value                                                            |
|-------------------|------------------------------------------------------------------|
| `name`            | The name of the check. Absent when the check has none.           |
| `component`       | The component of the check, such as `database`.                  |
| `failure_class`   | The class of the failure.                                        |
| `failure_message` | The message of the failure, unchanged.                           |
| `exception`       | The failure itself, under the key that PSR-3 reserves for it.    |

`FailureLogger` does not redact anything. The message of a driver exception may carry host names, user names,
queries, and URLs with their credentials, and the exception object adds its stack trace and its previous
exceptions. Send these entries to a log that only operators read.

An upstream that answers `HttpHealthCheck` with a status outside the 2xx range reaches the listener as
`HealthProbeUnsuccessful`. Its message has the status and nothing from the response or the URL, and
`statusCode()` returns the status as an integer. A dependency reported with `Health::down()` is visible in the
payload and does not notify the listener.

To record something else, such as a metric or a redacted message, implement `FailureListener`. Its only
method, `dependencyFailed()`, receives the `Throwable` and the `DependencyHealth`, which exposes `name`,
`component`, `critical`, and `durationInMilliseconds`.

The listener runs inside the readiness request, once per failure, after every check has finished, so a
dependency that stays down is reported again on every probe. An exception the listener throws goes to the PHP
error log and never changes the response, so an outage of your logging does not take an instance out of
rotation.

Outside HTTP, deliver the failures of a report with `notify`. There, an exception thrown by the listener
propagates to you. The failure of a single check is also available through `Health::failure()`.

```php
$checks->report()->notify(listener: $listener);
```

### Readiness payload

A successful readiness response carries the aggregate `status` and one entry per check. The `name` and
`detail` fields appear only when present, so a check without a discriminator omits `name`, and a check
that is up omits `detail`. The `detail` is a text for people and may change between releases. Automate on
`status`.

```json
{
    "checks": [
        {
            "name": "primary",
            "status": "UP",
            "critical": true,
            "component": "database",
            "duration_in_milliseconds": 4.21
        },
        {
            "detail": "The dependency did not answer its health probe.",
            "status": "DOWN",
            "critical": false,
            "component": "ssm",
            "duration_in_milliseconds": 12.5
        }
    ],
    "status": "DEGRADED"
}
```

When the service is draining, the readiness endpoint returns `503` with a minimal body and runs no
check.

```json
{
    "status": "UNAVAILABLE"
}
```

## License

Http Health Check is licensed under [MIT](LICENSE).

## Contributing

Please follow the [contributing guidelines](https://github.com/tiny-blocks/.github/blob/main/CONTRIBUTING.md) to
contribute to the project.
