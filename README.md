# Componenta App RoadRunner

`componenta/app-roadrunner` runs Componenta's existing HTTP application pipeline
inside a RoadRunner worker. It keeps `Componenta\App\Scope::HTTP`, the normal
HTTP bootloaders, middleware configuration, routing, and error handling.

The package owns only the RoadRunner transport lifecycle. Application services
that retain request data must expose their own cleanup through
`RequestResetterInterface`; this package does not inspect private framework,
Cycle, or PHP runtime state.

A Russian guide is available in [README.ru.md](README.ru.md).

## Installation

```bash
composer require componenta/app-roadrunner:^4.0.3
composer require --dev spiral/roadrunner-cli:^2.7
vendor/bin/rr get-binary
```

Copy the worker entry point and the example server configuration into the
application:

```bash
cp vendor/componenta/app-roadrunner/resources/bin/roadrunner.php bin/roadrunner.php
cp vendor/componenta/app-roadrunner/resources/.rr.yaml .rr.yaml
```

The Componenta Composer plugin discovers
`Componenta\App\RoadRunner\ConfigProvider` from the package metadata. If the
application maintains its provider list manually, add this provider together with the
standard `Componenta\App\Server\ConfigProvider`.

Rebuild Componenta's production cache after installing the package or changing
its configuration:

```bash
php bin/console.php app:build
```

Build and publish caches before starting or reloading the worker pool. Workers
must only read completed shared artifacts; they must not race to generate config,
container, discovery, route, DI, or ORM caches during concurrent boot. Restart
all workers after a cache or code deployment so no long-lived container keeps
the previous release.

Start the server:

```bash
./rr serve -c .rr.yaml
```

## Runtime selection

The worker factories use `Componenta\Config\ContainerValue` from `componenta/config ^4.1`. `service()` checks the requested class or interface. Custom resetter IDs are checked against `RequestResetterInterface`.

Use `Componenta\App\AppFactoryInterface` to resolve the shared factory. Remove
any explicit registration of `Componenta\App\RoadRunner\AppFactory` when upgrading.

The provider configures the HTTP runtime service. The shared application factory
resolves the service registered for the HTTP scope. It creates the RoadRunner
application when `RR_MODE=http` and resolves the ordinary SAPI application otherwise.
Only the selected runtime is constructed; provider order does not affect selection.
CLI and WebSocket registrations remain independent. The standard HTTP boot target
always wraps the runnable application and exposes middleware configuration only.

There is no separate RoadRunner scope and no manual `always` mode. Starting the
RoadRunner app without the RoadRunner worker protocol would be invalid, while
forcing the SAPI app inside a worker would corrupt that protocol.

## Request lifecycle

The RoadRunner app:

1. builds the configured PSR-15 middleware pipeline once;
2. refreshes RoadRunner's `$_SERVER` baseline after Componenta boot completes;
3. receives PSR-7 requests through the official `PSR7Worker`;
4. handles every request through the same Componenta pipeline;
5. prepares and sends the PSR-7 response;
6. runs configured request resetters in declaration order;
7. clears output buffers opened by the request;
8. accepts the next request.

The worker shares middleware registration with `componenta/app-http ^4.1`.
Each application keeps its own list. Equal priorities preserve registration
order across runs, and resolution errors identify the caller of `App::pipe()`.

The container resolves application dependencies and PSR-17 factories before
starting the transport. Invalid request data produces an empty `400`. If the
pipeline or response preparation fails, the worker sends an empty `500`.
Every request goes through cleanup once, including these error paths. A
failure during transmission, object release or reset ends the worker with
exit code `1`. The worker never attempts a second response.

## Request state

Applications own the user context and register a resetter for each mutable
shared service. The following example clears the tenant after every request.

```php
namespace App\Infrastructure\Reset;

use App\Tenant\TenantContext;
use Componenta\App\RoadRunner\Reset\RequestResetterInterface;

final readonly class TenantContextResetter implements RequestResetterInterface
{
    public function __construct(private TenantContext $context) {}

    public function reset(): void
    {
        $this->context->clear();
    }
}
```

Register its service id in execution order:

```php
return [
    'roadrunner' => [
        'resetters' => [
            App\Infrastructure\Reset\TenantContextResetter::class,
        ],
    ],
];
```

All resetters are attempted even if one fails. Failures are aggregated into
`ResetFailedException`, and the worker exits after cleanup.

Cycle transactions, `EntityManager`, ORM heap, tenant context, locale, profiler
state, and similar mutable services belong to their owning integration. Register
resetters for the services used by the application. Do not store request objects
or users in static properties or long-lived controller properties. Keep
RoadRunner's `max_jobs` limit as a final guard against third-party leaks and
memory fragmentation.

## Configuration

```php
return [
    'roadrunner' => [
        'http' => [
            'chunk_size' => 0,
            'buffer_unknown_size' => false,
            'max_buffer_bytes' => 67_108_864,
        ],
        'worker' => [
            'intercept_side_effects' => true,
        ],
        'resetters' => [],
    ],
];
```

- `roadrunner.http.chunk_size` defaults to `0`. The worker reads the whole
  source before sending any bytes. It can then send a large body in multiple
  frames. A positive value streams the response in chunks up to that size.
- `roadrunner.http.buffer_unknown_size` defaults to `false`. Set it to `true`
  with a positive chunk size when all unknown-size bodies are finite and
  must be read successfully before sending headers. Known-size files can
  still stream directly.
- `roadrunner.http.max_buffer_bytes` is a positive per-body limit in bytes.
  The default is 64 MiB. Increase it for larger buffered responses. It
  does not limit direct streaming. The temporary stream spills to disk at
  2 MiB. Allow space in PHP's temporary directory for each active worker.
- `roadrunner.worker.intercept_side_effects` protects the Goridge protocol from
  accidental PHP output to stdout.
- `roadrunner.resetters` is an ordered list of container service ids implementing
  `RequestResetterInterface`.

A copyable configuration file is included at
`resources/config/autoload/roadrunner.global.php`.

## Response transport

`ResponsePreparer` preserves the observable HTTP response semantics for `HEAD`,
informational and bodyless statuses, full responses, `206 Content-Range`,
non-seekable streams, `X-Sendfile`, and `X-Accel-Redirect`. It performs
RoadRunner-specific transport normalization before the response crosses
Goridge, so internal PSR-7 headers and body objects are not guaranteed to be
identical to those passed to Componenta's SAPI emitter.

A `206` response must already contain the selected range in its PSR-7 body. The
preparer transfers that body without applying the representation offset again.
It preserves explanatory bodies on `416` responses and suppresses content on `205`.

Both modes buffer non-seekable bodies from the current cursor. They also
buffer seekable bodies of unknown size when a `Content-Length` needs checking.
With `chunk_size = 8192` and `buffer_unknown_size = true` the preparer reads
all other unknown-size bodies too. A source failure or overflow during this
step produces an empty `500`. After successful cleanup the same worker can
serve another request.

For an open-ended seekable stream, use a positive chunk size and leave
`buffer_unknown_size` off. Once the first chunk has been sent, the HTTP
status cannot change. A late read failure causes worker replacement, but
a client without a known length may accept a truncated `200`. Keep
`chunk_size = 0` when every source must be read in full before transmission.

The following configuration enables RoadRunner's sendfile middleware.

```yaml
http:
  middleware: ["sendfile"]
```

## Public API

- `ConfigProvider` wires the integration into Componenta's application factory.
- `App` is the long-running HTTP application and is not exposed as the HTTP boot target.
- `RequestResetterInterface` is the application cleanup extension point.
- `ResetFailedException` exposes all cleanup failures through its `failures`
  property.

The worker loop and factory are container-managed infrastructure; application
code normally interacts only with `RequestResetterInterface`.
