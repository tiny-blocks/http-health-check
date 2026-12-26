# Http Health Check

[![License](https://img.shields.io/badge/license-MIT-green)](https://github.com/tiny-blocks/http-health-check/blob/main/LICENSE)

* [Overview](#overview)
* [Installation](#installation)
* [How to use](#how-to-use)
    + [Liveness](#liveness)
    + [Readiness](#readiness)
    + [Ready-made checks](#ready-made-checks)
    + [Timeouts](#timeouts)
    + [Custom checks](#custom-checks)
    + [Observing failures](#observing-failures)
    + [Draining an instance](#draining-an-instance)
    + [Reporting outside HTTP](#reporting-outside-http)
* [FAQ](#faq)
* [License](#license)
* [Contributing](#contributing)

## Overview

Liveness and readiness endpoints for PHP services, as PSR-15 request handlers. An orchestrator or a load balancer
probes them to decide whether to restart an instance and whether to send traffic to it.

Each dependency of the service is a check, registered as critical or optional. The library ships checks for databases,
AWS SSM, and HTTP services, and an interface for your own. It does not route requests, so you map the handlers to your
endpoints.

## Installation

```bash
composer require tiny-blocks/http-health-check
```

## How to use

The examples use the messages of `guzzlehttp/psr7`. Any PSR-7 implementation works.

### Liveness

`LivenessHandler` answers `200` while the process can serve a request. It runs no checks.

```php
<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\ServerRequest;
use TinyBlocks\HttpHealthCheck\LivenessHandler;

$handler = LivenessHandler::create();

# Route GET /health/live to the handler.
$response = $handler->handle(new ServerRequest('GET', '/health/live'));

$response->getStatusCode(); # 200
echo $response->getBody();  # {"status":"UP"}
```

### Readiness

`ReadinessHandler` runs every registered check and turns the outcome into a status code.

```php
<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use GuzzleHttp\Psr7\ServerRequest;
use TinyBlocks\HttpHealthCheck\DoctrineHealthCheck;
use TinyBlocks\HttpHealthCheck\HealthChecks;
use TinyBlocks\HttpHealthCheck\ReadinessHandler;

$connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

$checks = HealthChecks::createFromEmpty()
    ->withCritical(check: DoctrineHealthCheck::from(connection: $connection)->withName(name: 'primary'))
    ->withOptional(check: DoctrineHealthCheck::from(connection: $connection)->withQuery(query: 'SELECT * FROM missing'));

# Route GET /health/ready to the handler.
$response = ReadinessHandler::from(checks: $checks)->handle(new ServerRequest('GET', '/health/ready'));

echo $response->getStatusCode(); # 200, because only an optional check is down.
```

| Readiness     | When                                             | HTTP status |
|---------------|--------------------------------------------------|-------------|
| `HEALTHY`     | Every check is up, or none is registered.        | `200`       |
| `DEGRADED`    | Only optional checks are down.                   | `200`       |
| `UNAVAILABLE` | A critical check is down, or the service drains. | `503`       |

The body of the example. `name` and `detail` appear only when the check has them.

```json
{
    "checks": [
        {"name": "primary", "status": "UP", "critical": true, "component": "database", "duration_in_milliseconds": 4.2},
        {
            "detail": "The dependency did not answer its health probe.",
            "status": "DOWN",
            "critical": false,
            "component": "database",
            "duration_in_milliseconds": 0.4
        }
    ],
    "status": "DEGRADED"
}
```

The message of an exception never reaches the body, because it can reveal hosts, users, and queries. Read it with a
[failure listener](#observing-failures). Automate on `status`, since `detail` is a text for people.

`HealthChecks` is immutable, so keep the instance that `withCritical` and `withOptional` return. Both handlers answer
with `Cache-Control: no-store`.

### Ready-made checks

| Check                 | UP when                                    | Component      | Package to install |
|-----------------------|--------------------------------------------|----------------|--------------------|
| `DoctrineHealthCheck` | A query runs. Replace it with `withQuery`. | `database`     | `doctrine/dbal`    |
| `SsmHealthCheck`      | AWS SSM answers `DescribeParameters`.      | `ssm`          | `aws/aws-sdk-php`  |
| `HttpHealthCheck`     | A GET request is answered with a 2xx.      | The one given. | Any PSR-18 client. |

All of them have `withName`, which tells apart checks of the same component.

```php
<?php

declare(strict_types=1);

use Aws\Ssm\SsmClient;
use Doctrine\DBAL\DriverManager;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use TinyBlocks\Http\Client\Transports\NetworkTransport;
use TinyBlocks\Http\Http;
use TinyBlocks\HttpHealthCheck\DoctrineHealthCheck;
use TinyBlocks\HttpHealthCheck\HealthChecks;
use TinyBlocks\HttpHealthCheck\HttpHealthCheck;
use TinyBlocks\HttpHealthCheck\SsmHealthCheck;

$connection = DriverManager::getConnection([
    'host'          => 'localhost',
    'user'          => 'user',
    'dbname'        => 'app',
    'driver'        => 'pdo_mysql',
    'password'      => 'pass',
    'driverOptions' => [PDO::ATTR_TIMEOUT => 2]
]);

$ssm = new SsmClient([
    'http'    => ['timeout' => 1, 'connect_timeout' => 0.5],
    'region'  => 'us-east-1',
    'retries' => 0,
    'version' => 'latest'
]);

$payment = Http::with(
    baseUrl: 'https://payment.example.com',
    transport: NetworkTransport::with(
        client: new Client(config: ['timeout' => 1, 'connect_timeout' => 0.5]),
        factory: new HttpFactory()
    )
);

$checks = HealthChecks::createFromEmpty()
    ->withCritical(check: DoctrineHealthCheck::from(connection: $connection))
    ->withOptional(check: SsmHealthCheck::from(client: $ssm)->withName(name: 'parameters'))
    ->withOptional(check: HttpHealthCheck::from(http: $payment, path: '/health/live', component: 'payment'));
```

Register as critical only what the service cannot answer any request without, usually its own database. Register another
service as optional and probe its liveness endpoint. When it is critical, its outage takes every instance of your
service out of rotation, and then the services that call yours.

### Timeouts

The library sets no timeout. Each check waits for as long as its client does, and the checks run one after the other,
so the response takes the sum of their times. Give the checks clients of their own with short timeouts, as in the
example above, and keep the sum below the timeout of the probe. In Kubernetes it is 1 second by default.

* **AWS SDK.** It has no timeout by default and repeats a request that timed out, so set `retries` to `0` too.
* **Doctrine.** `PDO::ATTR_TIMEOUT` limits the connection, not the query. Limit the query in the database.

### Custom checks

Implement `HealthCheck` for any other dependency. `component()` is a generic category, `name()` is the optional
discriminator, and neither may reveal a host.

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

| Outcome                    | Status | Published detail        | Reaches the listener |
|----------------------------|--------|-------------------------|----------------------|
| `Health::up`               | UP     | The one given, or none. | No                   |
| `Health::down`             | DOWN   | The one given, or none. | No                   |
| `Health::failed`           | DOWN   | A fixed neutral text.   | Yes                  |
| `Health::failedWithDetail` | DOWN   | The one given.          | Yes                  |

A detail is published as given, so write a fixed text and never the message of an exception. An exception that escapes
from `check()` is handled as `Health::failed`.

A `Health` answers `isUp()`, `isDown()`, and `failure()`, the exception behind a DOWN outcome or `null`.

When a check that you cannot change writes unsafe details, register `RedactedHealthCheck::from(check: $check)` in its
place. UP loses the detail, and DOWN carries the neutral one.

### Observing failures

Without a listener the exceptions are discarded. `FailureLogger` writes each one to a PSR-3 logger, as `error` for a
critical dependency and `warning` for an optional one.

```php
<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use TinyBlocks\HttpHealthCheck\FailureLogger;
use TinyBlocks\HttpHealthCheck\HealthChecks;
use TinyBlocks\HttpHealthCheck\ReadinessHandler;

# Replace NullLogger with the logger of your application.
$handler = ReadinessHandler::from(checks: HealthChecks::createFromEmpty())
    ->withFailureListener(listener: FailureLogger::from(logger: new NullLogger()));
```

The entry has the message `Health check failed.` and this context.

| Key               | Value                                       |
|-------------------|---------------------------------------------|
| `name`            | Name of the check, absent when it has none. |
| `component`       | Component of the check.                     |
| `failure_class`   | Class of the exception.                     |
| `failure_message` | Message of the exception, unchanged.        |
| `exception`       | The exception.                              |

`FailureLogger` redacts nothing. The message of a driver may carry hosts, users, queries, and credentials in URLs, so
send these entries to a log that only operators read.

A status outside 2xx reaches the listener of `HttpHealthCheck` as `HealthProbeUnsuccessful`, whose `statusCode()`
returns the status. To record something else, such as a metric, implement `FailureListener`. Its method
`dependencyFailed` receives the exception and a `DependencyHealth` with `name`, `health`, `critical`, `component`, and
`durationInMilliseconds`.

The listener is called on every probe while the dependency is down. An exception it throws goes to the PHP error log
and does not change the response.

### Draining an instance

While the file of a `DrainMarker` exists, readiness answers `503` with `{"status":"UNAVAILABLE"}` and runs no check.
Create the file before you stop the process, so traffic leaves the instance first.

```php
<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\ServerRequest;
use TinyBlocks\HttpHealthCheck\DrainMarker;
use TinyBlocks\HttpHealthCheck\HealthChecks;
use TinyBlocks\HttpHealthCheck\ReadinessHandler;

touch('/tmp/app-draining');

$handler = ReadinessHandler::from(
    checks: HealthChecks::createFromEmpty(),
    drainMarker: DrainMarker::from(path: '/tmp/app-draining')
);

echo $handler->handle(new ServerRequest('GET', '/health/ready'))->getStatusCode(); # 503
```

`DrainMarker::default()` watches `/tmp/draining`, and `isDraining()` tells whether the file exists.

### Reporting outside HTTP

`HealthChecks::report()` runs the checks without a request, in a console command for example.

```php
<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use TinyBlocks\HttpHealthCheck\FailureLogger;
use TinyBlocks\HttpHealthCheck\HealthChecks;

$report = HealthChecks::createFromEmpty()->report();

$report->toArray();                    # ['checks' => [], 'status' => 'HEALTHY']
$report->readiness()->isHealthy();     # true
$report->readiness()->isDegraded();    # false
$report->readiness()->isUnavailable(); # false

# Here an exception thrown by the listener propagates to you.
$report->notify(listener: FailureLogger::from(logger: new NullLogger()));
```

## FAQ

### 01. Should the liveness endpoint check the database?

No. A failing liveness probe restarts the process, and a restart does not repair a database. Dependencies belong to the
readiness endpoint.

## License

**Http Health Check** is licensed under [MIT](LICENSE).

## Contributing

Please follow the [contributing guidelines](https://github.com/tiny-blocks/.github/blob/main/CONTRIBUTING.md) to
contribute to the project.
