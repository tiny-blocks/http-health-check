# Http Health Check

[![License](https://img.shields.io/badge/license-MIT-green)](https://github.com/tiny-blocks/http-health-check/blob/main/LICENSE)

* [Overview](#overview)
* [Installation](#installation)
* [How to use](#how-to-use)
    + [Registering](#registering)
        - [Liveness](#liveness)
        - [Readiness](#readiness)
    + [Checking](#checking)
        - [withCritical and withOptional](#withcritical-and-withoptional)
        - [DoctrineHealthCheck](#doctrinehealthcheck)
        - [SsmHealthCheck](#ssmhealthcheck)
        - [HttpHealthCheck](#httphealthcheck)
        - [ClosureHealthCheck](#closurehealthcheck)
        - [Custom checks](#custom-checks)
        - [Health](#health)
        - [RedactedHealthCheck](#redactedhealthcheck)
    + [Configuring](#configuring)
        - [Timeouts](#timeouts)
        - [drainMarker](#drainmarker)
        - [withFailureListener](#withfailurelistener)
    + [Logging](#logging)
        - [Levels](#levels)
        - [Fields](#fields)
        - [Sensitive data](#sensitive-data)
    + [Reporting](#reporting)
        - [report](#report)
        - [notify](#notify)
* [FAQ](#faq)
* [License](#license)
* [Contributing](#contributing)

## Overview

Liveness and readiness endpoints for PHP services, as PSR-15 request handlers. An orchestrator or a load balancer
probes them to decide whether to restart an instance and whether to send traffic to it.

Each dependency of the service is a check, critical or optional. The library ships checks for databases, AWS SSM, and
HTTP services, and takes a closure or a class of yours for anything else. It does not route requests, so you map the
handlers to your endpoints.

Documentation: [tiny-blocks.github.io/http-health-check](https://tiny-blocks.github.io/http-health-check/)

## Installation

```bash
composer require tiny-blocks/http-health-check
```

## How to use

Register the checks, and give them to `ReadinessHandler`. This example calls the handler directly, as a framework does.

```php
<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use GuzzleHttp\Psr7\ServerRequest;
use TinyBlocks\HttpHealthCheck\DoctrineHealthCheck;
use TinyBlocks\HttpHealthCheck\HealthChecks;
use TinyBlocks\HttpHealthCheck\ReadinessHandler;

$connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

$checks = HealthChecks::createFromEmpty()->withCritical(check: DoctrineHealthCheck::from(connection: $connection));

$response = ReadinessHandler::from(checks: $checks)->handle(new ServerRequest('GET', '/health/ready'));

echo $response->getStatusCode(); # 200
echo $response->getBody();
# {"checks":[{"status":"UP","critical":true,"component":"database","duration_in_milliseconds":4.2}],"status":"HEALTHY"}
```

The examples use the messages of `guzzlehttp/psr7`. Any PSR-7 implementation works. The short examples below use the
same imports and variables, and the other classes they name are in the same namespace, `TinyBlocks\HttpHealthCheck`.

### Registering

Map each handler to an endpoint of your framework. Both answer with `Cache-Control: no-store`, so no cache answers in
their place.

#### Liveness

`LivenessHandler` answers `200` while the process can serve a request. It runs no checks. Use it to decide whether the
process should be restarted.

```php
$response = LivenessHandler::create()->handle(new ServerRequest('GET', '/health/live'));
$response->getStatusCode(); # 200
echo $response->getBody();  # {"status":"UP"}
```

#### Readiness

`ReadinessHandler` runs every check and turns the outcome into a status code. Use it to decide whether the instance
receives traffic. Keep it reachable only by the orchestrator or the load balancer, because each request runs every check
and the body names the dependencies.

| Readiness     | When                                             | HTTP status |
|---------------|--------------------------------------------------|-------------|
| `HEALTHY`     | Every check is up, or none is registered.        | `200`       |
| `DEGRADED`    | Only optional checks are down.                   | `200`       |
| `UNAVAILABLE` | A critical check is down, or the service drains. | `503`       |

The body has one entry for each check. `name` and `detail` appear only when the check has them.

```json
{
    "checks": [
        {"name": "primary", "status": "UP", "critical": true, "component": "database", "duration_in_milliseconds": 4.2},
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

The message of an exception never reaches the body, because it can reveal hosts, users, and queries. Read it in the
[logs](#logging). Automate on `status`, since `detail` is a text for people.

### Checking

`HealthChecks` holds the checks, starting from `createFromEmpty()`. The checks of the library use a client that you
create, so they wait for as long as it does. Give it short [timeouts](#timeouts).

Raises `TinyBlocks\HttpHealthCheck\Exceptions\DependencyIsInvalid` when an element is registered without its
criticality, for example a check given to `createFrom`. A lazy set and `merge` raise it when the checks run.

#### withCritical and withOptional

Register a check. When a critical one is down, the instance leaves the rotation. When an optional one is down, it stays,
as `DEGRADED`. See the [FAQ](#faq) to choose.

```php
$broken = DoctrineHealthCheck::from(connection: $connection)->withQuery(query: 'SELECT * FROM missing');
$checks->withOptional(check: $broken)->report()->readiness(); # Readiness::DEGRADED
$checks->withCritical(check: $broken)->report()->readiness(); # Readiness::UNAVAILABLE
```

`HealthChecks` is immutable, so keep the instance that they return.

#### DoctrineHealthCheck

Is up when a query runs. It needs `doctrine/dbal`, and works on any database that the package supports. `withQuery`
replaces the default query, which selects a constant. `withName` tells apart the databases of one service.

```php
$primary = DoctrineHealthCheck::from(connection: $connection)->withName(name: 'primary');
$primary->withQuery(query: 'SELECT sqlite_version()')->check()->isUp(); # true
```

The component is `database`.

#### SsmHealthCheck

Is up when AWS SSM answers `DescribeParameters`, so the credentials need that permission. It needs `aws/aws-sdk-php`.
`withTimeout` limits the call in seconds, whatever the client says, and `withName` is available. A client in the
`adaptive` retry mode can also wait before the call, after AWS limits its rate.

```php
<?php

declare(strict_types=1);

use Aws\Ssm\SsmClient;
use TinyBlocks\HttpHealthCheck\HealthChecks;
use TinyBlocks\HttpHealthCheck\SsmHealthCheck;

$client = new SsmClient(['region' => 'us-east-1', 'version' => 'latest']);

$checks = HealthChecks::createFromEmpty()
    ->withOptional(check: SsmHealthCheck::from(client: $client)->withTimeout(seconds: 0.5));
```

The component is `ssm`. With `withTimeout` the call is never repeated. Without it, the timeouts and the retries are the
ones of the client.

SSM accepts 10 of these calls per second for each account and region by default, shared by every instance. An answer
that only says that the call was throttled counts as up, because the service answered. Any other failure is down, and so
is a throttled call of the service that gives the credentials.

Raises `TinyBlocks\HttpHealthCheck\Exceptions\TimeoutOutOfRange` when the timeout is not finite, or is below 0.001,
because the client reads zero as no limit.

#### HttpHealthCheck

Is up when another service answers a GET request with a 2xx. It uses the `Http` client of
[tiny-blocks/http](https://github.com/tiny-blocks/http), which is installed with this library, over any PSR-18 client.

```php
<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use TinyBlocks\Http\Client\Transports\NetworkTransport;
use TinyBlocks\Http\Http;
use TinyBlocks\HttpHealthCheck\HealthChecks;
use TinyBlocks\HttpHealthCheck\HttpHealthCheck;

$payment = Http::with(
    baseUrl: 'https://payment.example.com',
    transport: NetworkTransport::with(
        client: new Client(config: ['timeout' => 1, 'connect_timeout' => 0.5]),
        factory: new HttpFactory()
    )
);

$checks = HealthChecks::createFromEmpty()
    ->withOptional(check: HttpHealthCheck::from(http: $payment, path: '/health/live', component: 'payment'));
```

The component is the one you give, and `withName` is available. Any other status is down, and the detail has only that
status. Probe the liveness endpoint of the other service, not its readiness, so that an outage behind it does not reach
you.

#### ClosureHealthCheck

Runs a closure that returns a [`Health`](#health), for a dependency that needs no class of its own. An exception that
the closure throws is handled as `failed`, and so is any other return, such as `true`.

```php
$probe = static fn(): Health => is_writable('/tmp') ? Health::up() : Health::down(detail: 'It is read only.');
ClosureHealthCheck::from(probe: $probe, component: 'storage')->check()->isUp(); # true
```

The component is the one you give, and `withName` is available.

#### Custom checks

Implement `HealthCheck` for a check that deserves a class of its own. `component()` is a generic category, and `name()`
tells apart checks of the same component, or is `null`. Neither may reveal a host.

```php
<?php

declare(strict_types=1);

use TinyBlocks\HttpHealthCheck\Health;
use TinyBlocks\HttpHealthCheck\HealthCheck;
use TinyBlocks\HttpHealthCheck\HealthChecks;

final readonly class DirectoryHealthCheck implements HealthCheck
{
    public function __construct(private string $path)
    {
    }

    public function name(): ?string
    {
        return 'uploads';
    }

    public function check(): Health
    {
        try {
            new FilesystemIterator($this->path);

            return Health::up();
        } catch (UnexpectedValueException $exception) {
            return Health::failed(failure: $exception);
        }
    }

    public function component(): string
    {
        return 'storage';
    }
}

$checks = HealthChecks::createFromEmpty()->withCritical(check: new DirectoryHealthCheck(path: '/missing'));

echo $checks->report()->readiness()->value; # UNAVAILABLE
```

#### Health

It is the outcome of a check.

| Outcome                               | Status | Published detail        | Reaches the listener |
|---------------------------------------|--------|-------------------------|----------------------|
| `up(detail:)`                         | UP     | The one given, or none. | No                   |
| `down(detail:)`                       | DOWN   | The one given, or none. | No                   |
| `failed(failure:)`                    | DOWN   | A fixed neutral text.   | Yes                  |
| `failedWithDetail(detail:, failure:)` | DOWN   | The one given.          | Yes                  |

```php
$health = Health::failedWithDetail(detail: 'The disk is full.', failure: new RuntimeException('/dev/sda1 at 100%'));
$health->isDown();                # true
$health->failure()->getMessage(); # /dev/sda1 at 100%
```

**A detail is published as given**, so write a fixed text and never the message of an exception. An exception that
escapes from `check()` is handled as `failed`.

#### RedactedHealthCheck

Decorates a check that you cannot change and that writes unsafe details. UP loses its detail, and DOWN has the neutral
one. The name, the component, and the exception stay.

```php
$checks = HealthChecks::createFromEmpty()->withCritical(check: RedactedHealthCheck::from(check: $thirdParty));
```

### Configuring

#### Timeouts

The library sets no timeout by default, and the checks run one after the other, so the response takes the sum of their
times. An optional check that hangs delays it as much as a critical one. Give the checks short timeouts, in clients of
their own or with `withTimeout`, and give the probe a timeout above the sum, because the default of Kubernetes is 1
second.

| Check                 | Client      | Limit                                                             |
|-----------------------|-------------|-------------------------------------------------------------------|
| `DoctrineHealthCheck` | `mysqli`    | `[MYSQLI_OPT_CONNECT_TIMEOUT => 1, MYSQLI_OPT_READ_TIMEOUT => 1]` |
| `DoctrineHealthCheck` | `pdo_pgsql` | `[PDO::ATTR_TIMEOUT => 1]`                                        |
| `SsmHealthCheck`      | AWS SDK     | `withTimeout(seconds: 0.5)`                                       |
| `HttpHealthCheck`     | Guzzle      | `['timeout' => 1, 'connect_timeout' => 0.5]`                      |

* **MySQL.** Set the options as `driverOptions`, on a connection that only the check uses, because the read limit also
  cuts slow queries. With `pdo_mysql`, `PDO::ATTR_TIMEOUT` limits only the TCP connect, and a server that accepts and
  stays silent holds the check for `mysqlnd.net_read_timeout`, one day by default.
* **PostgreSQL.** The option, also in `driverOptions`, limits only the connection. `statement_timeout` limits the query
  while the server runs, and `request_terminate_timeout` of PHP-FPM is the last limit when it freezes.
* **AWS SDK.** It has no timeout by default, and repeats a request that timed out or was throttled. `withTimeout` limits
  the call and not the credentials, which keep the limit of their provider. The ones that come from the metadata service
  of AWS have `AWS_METADATA_SERVICE_TIMEOUT`, which is 1 second and is paid twice.

#### drainMarker

Watches a file. While it exists, readiness answers `503` with `{"status":"UNAVAILABLE"}` and runs no check. Create the
file before you stop the process, so that traffic leaves the instance first.

```php
touch('/tmp/app-draining');
$handler = ReadinessHandler::from(checks: $checks, drainMarker: DrainMarker::from(path: '/tmp/app-draining'));
$handler->handle(new ServerRequest('GET', '/health/ready'))->getStatusCode(); # 503
```

`DrainMarker::default()` watches `/tmp/draining`, and `isDraining()` tells whether the file exists.

#### withFailureListener

Sets who receives the exceptions that the body does not show. **Without it, they are discarded.** The library ships
`FailureLogger`, which [logs](#logging) them.

```php
$handler = ReadinessHandler::from(checks: $checks)->withFailureListener(listener: FailureLogger::from(logger: $logger));
```

The listener is called after the checks, on every probe while the dependency is down. An exception it throws goes to the
PHP error log and does not change the response.

To record something else, such as a metric, implement `FailureListener`:

```php
<?php

declare(strict_types=1);

use TinyBlocks\HttpHealthCheck\DependencyHealth;
use TinyBlocks\HttpHealthCheck\FailureListener;

final class FailureCounter implements FailureListener
{
    public array $failures = [];

    public function dependencyFailed(Throwable $failure, DependencyHealth $dependency): void
    {
        $this->failures[$dependency->component] = ($this->failures[$dependency->component] ?? 0) + 1;
    }
}
```

A `DependencyHealth` has `name`, `health`, `critical`, `component`, and `durationInMilliseconds`. A status outside 2xx in
`HttpHealthCheck` arrives as `TinyBlocks\HttpHealthCheck\Exceptions\HealthProbeUnsuccessful`, whose `statusCode()`
returns the status.

### Logging

`FailureLogger` writes each exception to a PSR-3 logger, as one entry with the message `Health check failed.`

#### Levels

| Check    | Level     |
|----------|-----------|
| Critical | `error`   |
| Optional | `warning` |

#### Fields

| Field             | Value                                           |
|-------------------|-------------------------------------------------|
| `name`            | The name of the check. Absent when it has none. |
| `component`       | The component of the check.                     |
| `failure_class`   | The class of the exception.                     |
| `failure_message` | The message of the exception.                   |
| `exception`       | The exception.                                  |

#### Sensitive data

**The exception is logged as it is.** The message of a driver may have hosts, users, queries, and credentials in URLs,
so send these entries to a log that only operators read.

### Reporting

#### report

Runs the checks without a request, in a console command for example, and returns a `HealthReport`.

```php
$report = HealthChecks::createFromEmpty()->report();
$report->toArray();                # ['checks' => [], 'status' => 'HEALTHY']
$report->readiness()->isHealthy(); # true
```

`readiness()` returns a `Readiness`, which also has `isDegraded` and `isUnavailable`.

#### notify

Delivers the exceptions of a report to a [listener](#withfailurelistener). Here, an exception that the listener throws
reaches you.

```php
$checks->report()->notify(listener: FailureLogger::from(logger: $logger));
```

## FAQ

### 01. Should the liveness endpoint check the database?

No. A failing liveness probe restarts the process, and a restart does not repair a database. Dependencies belong to the
readiness endpoint. Amazon ECS also replaces a task that fails the health check of its target group, so point that check
to the liveness endpoint.

### 02. Should a dependency be critical or optional?

Critical only when the service cannot answer any request without it, which is usually the case of its own database.
Register another service as optional. When it is critical, its outage takes every instance of your service out of the
rotation, and then the services that call yours.

## License

**Http Health Check** is licensed under [MIT](LICENSE).

## Contributing

Please follow the [contributing guidelines](https://github.com/tiny-blocks/.github/blob/main/CONTRIBUTING.md) to
contribute to the project.
