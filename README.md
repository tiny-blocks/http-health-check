# Http Health Check

[![License](https://img.shields.io/badge/license-MIT-green)](https://github.com/tiny-blocks/http-health-check/blob/main/LICENSE)

* [Overview](#overview)
* [Installation](#installation)
* [How to use](#how-to-use)
    + [HealthChecks](#healthchecks)
    + [ReadinessHandler](#readinesshandler)
    + [LivenessHandler](#livenesshandler)
    + [DrainMarker](#drainmarker)
    + [HealthCheck](#healthcheck)
    + [Health](#health)
    + [Status](#status)
    + [DoctrineHealthCheck](#doctrinehealthcheck)
    + [SsmHealthCheck](#ssmhealthcheck)
    + [HttpHealthCheck](#httphealthcheck)
    + [ClosureHealthCheck](#closurehealthcheck)
    + [RedactedHealthCheck](#redactedhealthcheck)
    + [FailureListener](#failurelistener)
    + [FailureLogger](#failurelogger)
    + [HealthReport](#healthreport)
    + [Readiness](#readiness)
    + [DependencyHealths](#dependencyhealths)
    + [DependencyHealth](#dependencyhealth)
    + [Dependency](#dependency)
* [FAQ](#faq)
* [License](#license)
* [Contributing](#contributing)

## Overview

[Http Health Check](https://tiny-blocks.github.io/http-health-check/) gives PHP services their liveness and readiness
endpoints, as PSR-15 request handlers. An orchestrator or a load balancer probes them to decide whether to restart an
instance and whether to send traffic to it.

Each dependency of the service is a check, critical or optional. The library ships checks for databases, AWS SSM, and
HTTP services, and takes a closure or a class of yours for anything else. It does not route requests, so you map the
handlers to your endpoints.

## Installation

```bash
composer require tiny-blocks/http-health-check
```

## How to use

Register the checks, give them to [ReadinessHandler](#readinesshandler), and map each handler to an endpoint of your
framework. This example calls the handler directly, as a framework does.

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

$response->getStatusCode(); # 200
echo $response->getBody();
# {"checks":[{"status":"UP","critical":true,"component":"database","duration_in_milliseconds":4.2}],"status":"HEALTHY"}
```

The examples use the messages of `guzzlehttp/psr7`. Any PSR-7 implementation works. The short examples below use the
same imports and variables, and the other classes they name are in the same namespace, `TinyBlocks\HttpHealthCheck`.

The exceptions are in `TinyBlocks\HttpHealthCheck\Exceptions`.

### HealthChecks

The set of checks of a service. It is an immutable [collection](https://github.com/tiny-blocks/collection) of
[Dependency](#dependency), so keep the instance that each method returns. Start it with `createFromEmpty()`.

The checks run one after the other, so the readiness takes the sum of their times, and an optional check that hangs
delays it as much as a critical one. The library sets no timeout by default. The checks of the library use a client that
you create, so they wait for as long as it does.

Give the checks short timeouts, in clients of their own or with
[SsmHealthCheck::withTimeout](#ssmhealthcheckwithtimeout). [DoctrineHealthCheck](#doctrinehealthcheck),
[SsmHealthCheck](#ssmhealthcheck), and [HttpHealthCheck](#httphealthcheck) show the options. Then give the probe a
timeout above the sum, because the default of Kubernetes is 1 second.

#### HealthChecks::withCritical

Registers a check that takes the instance out of the rotation when it is down.

```php
$broken = DoctrineHealthCheck::from(connection: $connection)->withQuery(query: 'SELECT * FROM missing');
$checks->withCritical(check: $broken)->report()->readiness(); # Readiness::UNAVAILABLE
```

See the [FAQ](#faq) to choose between critical and optional.

#### HealthChecks::withOptional

Registers a check that leaves the instance in the rotation when it is down, as `DEGRADED`.

```php
$broken = DoctrineHealthCheck::from(connection: $connection)->withQuery(query: 'SELECT * FROM missing');
$checks->withOptional(check: $broken)->report()->readiness(); # Readiness::DEGRADED
```

#### HealthChecks::createFrom

Creates the set from a list of [Dependency](#dependency).

```php
$database = DoctrineHealthCheck::from(connection: $connection);
HealthChecks::createFrom(elements: [Dependency::critical(check: $database)])->count(); # 1
```

Raises `DependencyIsInvalid` when an element is registered without its criticality, for example a check alone.

#### HealthChecks::createFromClosure

Creates the set from a closure that returns the list. The closure is called at once.

```php
$database = Dependency::critical(check: DoctrineHealthCheck::from(connection: $connection));
$checks = HealthChecks::createFromClosure(factory: static fn(): array => [$database]);
$checks->count(); # 1
```

Raises `DependencyIsInvalid` as [HealthChecks::createFrom](#healthcheckscreatefrom) does.

#### HealthChecks::add

Registers more elements of the type [Dependency](#dependency).

```php
$checks->add(Dependency::optional(check: DoctrineHealthCheck::from(connection: $connection)))->count(); # 2
```

Raises `DependencyIsInvalid` as [HealthChecks::createFrom](#healthcheckscreatefrom) does.

#### HealthChecks::report

Runs each check once and returns a [HealthReport](#healthreport). Use it to run the checks without a request, in a
console command for example.

```php
$report = HealthChecks::createFromEmpty()->report();
$report->toArray(); # ['checks' => [], 'status' => 'HEALTHY']
```

Raises `DependencyIsInvalid` when a lazy set, or one that came from `merge`, has an element without its criticality. In
them it is known only here.

### ReadinessHandler

Runs every check and turns the outcome into a status code. Use it to decide whether the instance receives traffic. It
implements `RequestHandlerInterface` of PSR-15.

Keep it reachable only by the orchestrator or the load balancer, because each request runs every check and the body
names the dependencies. It answers with `Cache-Control: no-store`, so no cache answers in its place.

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

The message of an exception never reaches the body, because it can reveal hosts, users, and queries. Read it with a
[FailureListener](#failurelistener). Automate on `status`, since `detail` is a text for people.

#### ReadinessHandler::from

Creates the handler from its checks, and from a [DrainMarker](#drainmarker) when the service has one.

```php
$handler = ReadinessHandler::from(checks: $checks);
$handler->handle(new ServerRequest('GET', '/health/ready'))->getStatusCode(); # 200
```

#### ReadinessHandler::withFailureListener

Sets who receives the exceptions that the body does not show, a [FailureListener](#failurelistener). **Without it, they
are discarded.** The library ships [FailureLogger](#failurelogger), which logs them.

```php
$handler = ReadinessHandler::from(checks: $checks)->withFailureListener(listener: FailureLogger::from(logger: $logger));
```

The listener is called after the checks, on every probe while the dependency is down. An exception it throws goes to the
PHP error log and does not change the response.

### LivenessHandler

Answers `200` while the process can serve a request. It runs no checks. Use it to decide whether the process should be
restarted. It implements `RequestHandlerInterface` of PSR-15, and answers with `Cache-Control: no-store` too.

#### LivenessHandler::create

Creates the handler.

```php
$response = LivenessHandler::create()->handle(new ServerRequest('GET', '/health/live'));
$response->getStatusCode();   # 200
(string)$response->getBody(); # {"status":"UP"}
```

### DrainMarker

A file that takes the instance out of the rotation. While it exists, [ReadinessHandler](#readinesshandler) answers `503`
with `{"status":"UNAVAILABLE"}` and runs no check. Create the file before you stop the process, so that traffic leaves
the instance first.

#### DrainMarker::from

Watches the file at a path.

```php
touch('/tmp/app-draining');
$handler = ReadinessHandler::from(checks: $checks, drainMarker: DrainMarker::from(path: '/tmp/app-draining'));
$handler->handle(new ServerRequest('GET', '/health/ready'))->getStatusCode(); # 503
```

#### DrainMarker::default

Watches `/tmp/draining`.

```php
$handler = ReadinessHandler::from(checks: $checks, drainMarker: DrainMarker::default());
$handler->handle(new ServerRequest('GET', '/health/ready'))->getStatusCode(); # 200
```

#### DrainMarker::isDraining

Tells whether the file exists.

```php
DrainMarker::default()->isDraining(); # false
```

### HealthCheck

The interface of a check. [DoctrineHealthCheck](#doctrinehealthcheck), [SsmHealthCheck](#ssmhealthcheck),
[HttpHealthCheck](#httphealthcheck), [ClosureHealthCheck](#closurehealthcheck), and
[RedactedHealthCheck](#redactedhealthcheck) implement it. Implement it for a check that deserves a class of its own.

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

$checks->report()->readiness(); # Readiness::UNAVAILABLE
```

#### HealthCheck::check

Runs the check and returns its [Health](#health). An exception that escapes is handled as
[Health::failed](#healthfailed).

```php
DoctrineHealthCheck::from(connection: $connection)->check()->isUp(); # true
```

#### HealthCheck::component

Returns a generic category, such as `database`. It must not reveal a host, and must not throw.

```php
new DirectoryHealthCheck(path: '/var/uploads')->component(); # storage
```

#### HealthCheck::name

Returns the text that tells apart checks of the same component, or `null`. It must not reveal a host, and must not
throw.

```php
new DirectoryHealthCheck(path: '/var/uploads')->name();     # uploads
DoctrineHealthCheck::from(connection: $connection)->name(); # null
```

### Health

The outcome of a check. Its properties are `status`, a [Status](#status), and `detail`, a text or `null`.

**A detail is published as given**, so write a fixed text and never the message of an exception.

#### Health::up

Creates an outcome with the status UP, and with a detail when one is given.

```php
Health::up(detail: 'Two replicas answered.')->isUp(); # true
```

#### Health::down

Creates an outcome with the status DOWN, and with a detail when one is given. It has no exception, so it does not reach
the [FailureListener](#failurelistener).

```php
Health::down(detail: 'The disk is read only.')->isDown(); # true
```

#### Health::failed

Creates an outcome with the status DOWN from an exception. The detail is a fixed neutral text, and the exception reaches
the [FailureListener](#failurelistener).

```php
$health = Health::failed(failure: new RuntimeException('/dev/sda1 at 100%'));
$health->detail; # The dependency did not answer its health probe.
```

#### Health::failedWithDetail

Creates an outcome as [Health::failed](#healthfailed) does, with a detail of yours.

```php
$health = Health::failedWithDetail(detail: 'The disk is full.', failure: new RuntimeException('/dev/sda1 at 100%'));
$health->detail;                  # The disk is full.
$health->failure()->getMessage(); # /dev/sda1 at 100%
```

#### Health::redacted

Returns a copy without the detail when the status is UP, and with the neutral detail when it is DOWN. The exception
stays.

```php
Health::down(detail: 'db-1 refused root')->redacted()->detail; # The dependency did not answer its health probe.
```

#### Health::isUp

Tells whether the status is UP.

```php
$broken = DoctrineHealthCheck::from(connection: $connection)->withQuery(query: 'SELECT * FROM missing');
$broken->check()->isUp(); # false
```

#### Health::isDown

Tells whether the status is DOWN.

```php
Health::failed(failure: new RuntimeException('Connection refused.'))->isDown(); # true
```

#### Health::failure

Returns the exception, or `null` when there is none. Never publish its message.

```php
new DirectoryHealthCheck(path: '/missing')->check()->failure()::class; # UnexpectedValueException
Health::down(detail: 'The disk is read only.')->failure();             # null
```

### Status

The status of one check, with the cases `UP` and `DOWN`. The value of each case is its name.

#### Status::isUp

Tells whether the case is `UP`.

```php
Status::UP->isUp(); # true
```

#### Status::isDown

Tells whether the case is `DOWN`.

```php
Status::UP->isDown(); # false
```

### DoctrineHealthCheck

Is up when a query runs on a database. It needs `doctrine/dbal`, and works on any database that the package supports.
The component is `database`. It implements [HealthCheck](#healthcheck).

It waits for as long as the driver does, so give it a connection with a limit, set as `driverOptions`:

| Driver      | Limit                                                             |
|-------------|-------------------------------------------------------------------|
| `mysqli`    | `[MYSQLI_OPT_CONNECT_TIMEOUT => 1, MYSQLI_OPT_READ_TIMEOUT => 1]` |
| `pdo_pgsql` | `[PDO::ATTR_TIMEOUT => 1]`                                        |

In MySQL, use a connection that only the check uses, because the read limit also cuts slow queries. With `pdo_mysql`,
`PDO::ATTR_TIMEOUT` limits only the TCP connect, and a server that accepts and stays silent holds the check for
`mysqlnd.net_read_timeout`, one day by default.

In PostgreSQL, the option limits only the connection. `statement_timeout` limits the query while the server runs, and
`request_terminate_timeout` of PHP-FPM is the last limit when it freezes.

When a connection that was already open lost its session, the check closes it and tries once more on a new one, so it
can take twice the limit. It never does this inside a transaction.

It checks one connection. With `PrimaryReadReplicaConnection` that is a replica, so give the primary a connection and a
check of its own.

#### DoctrineHealthCheck::from

Creates the check for a connection. The query selects a constant.

```php
DoctrineHealthCheck::from(connection: $connection)->component(); # database
```

#### DoctrineHealthCheck::withQuery

Replaces the query.

```php
$check = DoctrineHealthCheck::from(connection: $connection)->withQuery(query: 'SELECT sqlite_version()');
$check->check()->isUp(); # true
```

#### DoctrineHealthCheck::withName

Sets the name, which tells apart the databases of one service.

```php
DoctrineHealthCheck::from(connection: $connection)->withName(name: 'primary')->name(); # primary
```

### SsmHealthCheck

Is up when AWS SSM answers `DescribeParameters`, so the credentials need that permission. It needs `aws/aws-sdk-php`.
The component is `ssm`. It implements [HealthCheck](#healthcheck).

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

SSM accepts 10 of these calls per second for each account and region by default, shared by every instance. An answer
that only says that the call was throttled counts as up, because the service answered. Any other failure is down, and so
is a throttled call of the service that gives the credentials.

#### SsmHealthCheck::from

Creates the check for a client. The timeouts and the retries are the ones of the client. By default, the AWS SDK has no
timeout, and repeats a request that timed out or was throttled.

```php
$options = ['region' => 'us-east-1', 'version' => 'latest', 'http' => ['timeout' => 1], 'retries' => 0];
SsmHealthCheck::from(client: new SsmClient($options))->component(); # ssm
```

#### SsmHealthCheck::withTimeout

Limits the call in seconds, whatever the client says. The call is then never repeated.

```php
$check = SsmHealthCheck::from(client: $client)->withTimeout(seconds: 0.5);
$check->check()->isUp(); # true
```

The limit is for the call and not for the credentials, which keep the limit of their provider. The ones that come from
the metadata service of AWS have `AWS_METADATA_SERVICE_TIMEOUT`, which is 1 second and is paid twice. A client in the
`adaptive` retry mode can also wait before the call, after AWS limits its rate.

Raises `TimeoutOutOfRange` when the timeout is not finite, or is below 0.001, because the client reads zero as no limit.

#### SsmHealthCheck::withName

Sets the name, which tells apart the checks of the same component.

```php
SsmHealthCheck::from(client: $client)->withName(name: 'parameters')->name(); # parameters
```

### HttpHealthCheck

Is up when another service answers a GET request with a 2xx. It uses the `Http` client of
[tiny-blocks/http](https://github.com/tiny-blocks/http), which is installed with this library, over any PSR-18 client.
It implements [HealthCheck](#healthcheck).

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

Any other status is down, and the detail has only that status. The [FailureListener](#failurelistener) receives it as
`HealthProbeUnsuccessful`, whose `statusCode()` returns the status.

Probe the liveness endpoint of the other service, not its readiness, so that an outage behind it does not reach you.

#### HttpHealthCheck::from

Creates the check from the client, the path of the endpoint, and the component.

```php
$check = HttpHealthCheck::from(http: $payment, path: '/health/live', component: 'payment');
$check->check()->isUp(); # true
```

#### HttpHealthCheck::withName

Sets the name, which tells apart the checks of the same component.

```php
$check = HttpHealthCheck::from(http: $payment, path: '/cards/health/live', component: 'payment');
$check->withName(name: 'cards')->name(); # cards
```

### ClosureHealthCheck

Runs a closure that returns a [Health](#health), for a dependency that needs no class of its own. An exception that the
closure throws is handled as [Health::failed](#healthfailed), and so is any other return, such as `true`. It implements
[HealthCheck](#healthcheck).

#### ClosureHealthCheck::from

Creates the check from the closure and the component.

```php
$probe = static fn(): Health => is_writable('/tmp') ? Health::up() : Health::down(detail: 'It is read only.');
ClosureHealthCheck::from(probe: $probe, component: 'storage')->check()->isUp(); # true
```

#### ClosureHealthCheck::withName

Sets the name, which tells apart the checks of the same component.

```php
$check = ClosureHealthCheck::from(probe: static fn(): Health => Health::up(), component: 'storage');
$check->withName(name: 'uploads')->name(); # uploads
```

### RedactedHealthCheck

Decorates a check that you cannot change and that writes unsafe details. UP loses its detail, and DOWN has the neutral
one. The name, the component, and the exception stay. It implements [HealthCheck](#healthcheck).

#### RedactedHealthCheck::from

Creates the check from the one it decorates.

```php
$checks = HealthChecks::createFromEmpty()->withCritical(check: RedactedHealthCheck::from(check: $thirdParty));
```

### FailureListener

The interface that receives the exceptions behind the checks that are down. [FailureLogger](#failurelogger) implements
it. To record something else, such as a metric, implement it:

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

#### FailureListener::dependencyFailed

Receives the exception and the [DependencyHealth](#dependencyhealth) of the check. It is called once for each exception,
after all the checks ran.

```php
$counter = new FailureCounter();
$checks->withOptional(check: new DirectoryHealthCheck(path: '/missing'))->report()->notify(listener: $counter);
$counter->failures; # ['storage' => 1]
```

### FailureLogger

Writes each exception to a PSR-3 logger, as one entry with the message `Health check failed.` The level is `error` for a
critical check and `warning` for an optional one. It implements [FailureListener](#failurelistener).

| Field             | Value                                           |
|-------------------|-------------------------------------------------|
| `name`            | The name of the check. Absent when it has none. |
| `component`       | The component of the check.                     |
| `failure_class`   | The class of the exception.                     |
| `failure_message` | The message of the exception.                   |
| `exception`       | The exception.                                  |

**The exception is logged as it is.** The message of a driver may have hosts, users, queries, and credentials in URLs,
so send these entries to a log that only operators read.

#### FailureLogger::from

Creates the listener from the logger that receives the entries.

```php
$listener = FailureLogger::from(logger: $logger);
$checks->withOptional(check: new DirectoryHealthCheck(path: '/missing'))->report()->notify(listener: $listener);
# warning Health check failed. {"name":"uploads","component":"storage",
# "failure_class":"UnexpectedValueException","failure_message":"FilesystemIterator::__construct(/missing):
# Failed to open directory: No such file or directory"}, and the exception in its field.
```

### HealthReport

The outcome of all the checks. [HealthChecks::report](#healthchecksreport) creates it.

#### HealthReport::from

Creates a report from [DependencyHealths](#dependencyhealths). The outcomes are read once, here.

```php
$database = new DependencyHealth(null, Health::down(), true, 'database', 4.2);
$report = HealthReport::from(dependencies: DependencyHealths::createFrom(elements: [$database]));
$report->readiness(); # Readiness::UNAVAILABLE
```

#### HealthReport::readiness

Returns the [Readiness](#readiness) of the service.

```php
$checks->report()->readiness(); # Readiness::HEALTHY
```

#### HealthReport::notify

Delivers the exceptions of the report to a [FailureListener](#failurelistener). An exception that the listener throws
reaches you.

```php
$checks->report()->notify(listener: FailureLogger::from(logger: $logger));
```

#### HealthReport::toArray

Returns the content of the body of [ReadinessHandler](#readinesshandler), as an array.

```php
HealthChecks::createFromEmpty()->report()->toArray(); # ['checks' => [], 'status' => 'HEALTHY']
```

### Readiness

The readiness of the service, with the cases `HEALTHY`, `DEGRADED`, and `UNAVAILABLE`. The table of
[ReadinessHandler](#readinesshandler) says when each one applies. The value of each case is its name.

#### Readiness::isHealthy

Tells whether the case is `HEALTHY`.

```php
$checks->report()->readiness()->isHealthy(); # true
```

#### Readiness::isDegraded

Tells whether the case is `DEGRADED`.

```php
$checks->report()->readiness()->isDegraded(); # false
```

#### Readiness::isUnavailable

Tells whether the case is `UNAVAILABLE`.

```php
$checks->report()->readiness()->isUnavailable(); # false
```

### DependencyHealths

A [collection](https://github.com/tiny-blocks/collection) of [DependencyHealth](#dependencyhealth), with all the methods
of `Collection`.

#### DependencyHealths::readiness

Returns the [Readiness](#readiness) that results from the outcomes.

```php
DependencyHealths::createFromEmpty()->readiness(); # Readiness::HEALTHY
```

### DependencyHealth

The outcome of one check, with its duration. [Dependency::measure](#dependencymeasure) creates it. Its properties are
the arguments of the constructor:

```php
<?php

declare(strict_types=1);

use TinyBlocks\HttpHealthCheck\DependencyHealth;
use TinyBlocks\HttpHealthCheck\Health;

$dependency = new DependencyHealth(
    name: 'primary',
    health: Health::down(),
    critical: true,
    component: 'database',
    durationInMilliseconds: 4.2
);

$dependency->isCriticalFailure(); # true
$dependency->isOptionalFailure(); # false
```

#### DependencyHealth::isCriticalFailure

Tells whether the check is critical and is down.

```php
$cache = new DependencyHealth(null, Health::down(), false, 'cache', 1.8);
$cache->isCriticalFailure(); # false
```

#### DependencyHealth::isOptionalFailure

Tells whether the check is optional and is down.

```php
$uploads = Dependency::optional(check: new DirectoryHealthCheck(path: '/missing'));
$uploads->measure(clock: new SystemMonotonicClock())->isOptionalFailure(); # true
```

#### DependencyHealth::notify

Delivers the exception of the check to a [FailureListener](#failurelistener), when there is one.

```php
$health = Health::failed(failure: new RuntimeException('Connection refused.'));
$dependency = new DependencyHealth('primary', $health, true, 'database', 4.2);
$dependency->notify(listener: FailureLogger::from(logger: $logger));
# error Health check failed. {"name":"primary","component":"database","failure_class":"RuntimeException",
# "failure_message":"Connection refused."}, and the exception in its field.
```

#### DependencyHealth::toArray

Returns the entry of the check in the body of [ReadinessHandler](#readinesshandler), as an array.

```php
$health = new DependencyHealth(null, Health::up(), true, 'database', 4.2);
json_encode($health->toArray()); # {"status":"UP","critical":true,"component":"database","duration_in_milliseconds":4.2}
```

### Dependency

A [HealthCheck](#healthcheck) with its criticality, which is the element of [HealthChecks](#healthchecks).
[HealthChecks::withCritical](#healthcheckswithcritical) and [HealthChecks::withOptional](#healthcheckswithoptional)
create it.

#### Dependency::critical

Creates a critical one from a check.

```php
$database = Dependency::critical(check: DoctrineHealthCheck::from(connection: $connection));
HealthChecks::createFrom(elements: [$database])->report()->readiness(); # Readiness::HEALTHY
```

#### Dependency::optional

Creates an optional one from a check.

```php
$uploads = Dependency::optional(check: new DirectoryHealthCheck(path: '/missing'));
HealthChecks::createFrom(elements: [$uploads])->report()->readiness(); # Readiness::DEGRADED
```

#### Dependency::measure

Runs the check, measures its duration with a `MonotonicClock` of
[tiny-blocks/time](https://github.com/tiny-blocks/time), and returns a [DependencyHealth](#dependencyhealth).

```php
$dependency = Dependency::optional(check: DoctrineHealthCheck::from(connection: $connection));
$dependency->measure(clock: new SystemMonotonicClock())->critical; # false
```

An exception that the check throws is handled as [Health::failed](#healthfailed).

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
