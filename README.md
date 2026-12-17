## ADT\Configurator

Extended nette/configurator.

## Installation

```
composer require adt/configurator
```

## Usage

```
$configurator = new Configurator();

$configurator->loadEnv(__DIR__ . '/..', ['.env.common']);

$configurator
	->addDeveloper(json_decode($_ENV['NETTE_DEVELOPERS'], true))
	->setDebugMode((bool) $_ENV['NETTE_DEBUG']);

$configurator
	->setConfigDirectory(__DIR__ . '/config')
	->addConfig('common')
	->addConfig('interface/' . php_sapi_name())
	->addConfig('stage/' . $_ENV['STAGE'])
	->addConfig(explode(',', $_ENV['NETTE_ENV']))
	->addConfig(Configurator::isCli() && Configurator::get('country') ? 'cli-country' : null)
	->addConfig(Configurator::get('country') ? 'env/' . $_ENV['STAGE'] . '-' . Configurator::get('country') : null)
	->addConfig($_ENV['NETTE_TEST'] ? 'test' : null);
```

## Bootstrap of a project

`ADT\Bootstrap` is the bootstrap of the AppsDevTeam web projects (sandbox layout: `.env`, `app/`,
`config/`, `log/`, `temp/` in one root). The project's class only adds what is its own:

```php
namespace App;

class Bootstrap extends \ADT\Bootstrap
{
	// deprecations of the vendor on the current PHP: out of strict mode of Tracy
	protected bool $strictDeprecations = false;

	protected function init(): void
	{
		// before the container (static registrations of the project)
		CzechValidationMessages::register();
	}

	protected function addConfigs(string $interface): void
	{
		// after common, interface/<ui|console>, stage/<STAGE>, APP_ENV and tenant configs, before sandbox and test
		$this->configurator->addConfig(\ADT\Configurator::isCli() ? 'cli-extra' : null);
	}
}
```

`new \App\Bootstrap()` (root = parent of the directory of the class) then `bootUI()` in
`www/index.php`, `bootConsole()` in `bin/console` and the test bootstrap. It does:

- `loadEnv()`, `handlePreprodAccess()` and `handleMaintenance()` (see below) in the constructor
- `src/defaults.neon` of the package before `config/common.neon` (with nette/http only): no `X-Powered-By`,
  `Cache-Control: no-store` (since 7.10), CSP `object-src 'none'`, `base-uri 'none'`, `frame-ancestors 'self'` -
  the project overrides them in `common.neon` (`http: headers:` merges with the defaults key by key, `null`
  removes a header), `script-src` stays in the project (it depends on its templates)
- `Cache-Control: no-store` on every response of the application (**behaviour change of 7.10**): pages carry
  personal data and the browser would otherwise keep them in its disk cache and bfcache. Static files
  served by nginx are not affected. A response that may be cached sets its own header in the presenter
  (`$this->getHttpResponse()->setExpiration('1 hour')`, `$this->lastModified(..., expire: '1 hour')` or
  `setHeader('Cache-Control', ...)` replace it); the whole application returns to the Nette default by
  `http: headers: Cache-Control: null` in `common.neon`. A session started later in the request sends its own
  `Cache-Control` (PHP `session.cache_limiter`, default `nocache`) over the one set before
- debug mode: console `APP_DEBUG`, web `APP_DEBUG` or a developer token (see *Debug mode on servers*);
  web requests in test mode (`APP_TEST`, nginx on port 1420) have no Tracy bar (`protected bool
  $barInTests = true` brings it back) - tests do not use it and it made responses over 1 MB;
  `protected bool $debugInTests = false` runs web requests in test mode in production mode - for tests that check the error page or the absence of request data in
  the output (the Tracy bar echoes the request headers); with `APP_DEBUG` (tests of a developer) the
  container and the Latte templates are still rebuilt after a change, as in debug mode;
  error page of production
  `src/error.phtml` of this package (500, AJAX gets just the text), `app/error.phtml` of the project
  replaces it; web requests in test mode fail when `application.errorPresenter` is not set (users would
  get the English page of `Nette:Error`) - `ADT\Utils\ErrorPresenter` of adt/utils renders the error page
- Tracy (`log/`), `ADT\ErrorLogger` when adt/error-logger is installed (`$errorEmail`, null = off,
  e-mails only in production and only on a server stage, never in test mode (`APP_TEST`) nor on the stages of
  `$stagesWithoutErrorEmails` (default `local`, `ci` - since 7.13, whatever `ERROR_EMAIL` says: CI, console
  commands with `APP_DEBUG=0` and a local emulation of production run in production mode as well);
  `ERROR_EMAIL` of `.env` overrides the recipient per stage, empty = no e-mails), `temp/`, parameters
  `rootDir`, `appDir`, `wwwDir`
- secrets hidden in the Tracy log, on the BlueScreen and in the Tracy bar by `ADT\Tracy\SecretHiding`
  (see *Secrets in Tracy*) with the patterns `$sensitiveKeys` and `$secretEnvKeys` - a project extends
  them by overriding the properties
- configs `common`, `interface/<ui|console>`, `stage/<STAGE>`, `APP_ENV` (comma-separated),
  tenant configs, `addConfigs()`, `sandbox` (see *Sandbox of a restore drill*), `test` (`APP_TEST`
  in `.env` or env)
- tenants (several projects in one code base): `APP_ENV=project/<name>` (`config/project/<name>.neon`)
  adds `config/project.neon` (shared by the tenants) and `config/env/<STAGE>-<name>.neon`
  (`$tenantGroup`, null = off)
- in test mode the parameters of [adt/make](https://github.com/AppsDevTeam/make) `make test`:
  `testDbName` from env `TEST_DB_NAME` (a suite with its own database) and `testShardSuffix`
  (`''` or `_<part>` from env `TEST_SHARD` or cookie `test_shard`) for a suite split into parts

## Content-Security-Policy with script-src (opt-in)

The defaults restrict only what no template needs (`object-src`, `base-uri`, `frame-ancestors`). A project
whose templates have no inline handlers (`onclick=`, `href="javascript:..."`) adds a script policy in
`common.neon` - it merges with the defaults directive by directive, Nette generates the nonce per request
and Latte adds it to every `<script>`:

```neon
http:
	csp:
		script-src: [nonce, strict-dynamic, self]
```

Try it on a test stage first: `cspReportOnly` with `nonce` does not work next to the defaults, Latte takes
the nonce from the enforced `Content-Security-Policy` header, which then has none.

## Sandbox of a restore drill

The restore drill of server-management-scripts (`restore.sh`) restores a production release with
its data into an isolated VM zone and switches it into a sandbox by `.env.sandbox` (merged into
`.env` of the release and passed to the containers). `APP_SANDBOX=1` makes `ADT\Bootstrap`:

- send all outgoing HTTP to a dead proxy `SANDBOX_HTTP_PROXY` (e.g. `http://127.0.0.1:9`, except
  `SANDBOX_NO_PROXY`) - clients with a hardcoded URL and credentials from the restored database
  would otherwise call live APIs on behalf of the customers; without the proxy the application
  does not start
- send no error e-mails (production mode over production data)
- add `config/sandbox.neon` of the project (optional) after all its configs - test endpoints of
  payment gateways and other services with a configured URL

```
APP_SANDBOX=1
SANDBOX_HTTP_PROXY=http://127.0.0.1:9
SANDBOX_NO_PROXY=localhost,mysql,rabbitmq
```

## Maintenance window

The recipe of [adt/docker-deployer](https://github.com/AppsDevTeam/docker-deployer) runs pending
migrations in a maintenance window: it creates `~/project/maintenance` on all servers, so that
the application holds no metadata locks of the tables being changed (DDL on a Galera cluster
conflicts with them). Handle it right after `loadEnv()`, before the DI container is created:

```php
$configurator->loadEnv(__DIR__ . '/..');
$configurator->handleMaintenance();
```

- web: `503` with `Retry-After`, a default page or your own (`handleMaintenance($template)`)
- console: ends with exit code 0 (cron jobs skip a run), except the waiting commands
  (default `['background-queue:consume']`, second argument), which wait until the maintenance
  ends - supervisor would restart a consumer that exits in a loop

`.env` of the project:

```
# inside the containers; the deploy root ~/project is mounted at /var/www/html
MAINTENANCE_FILE=/var/www/html/maintenance
# commands of the deploy get 1 and skip the check; it must be listed (empty),
# otherwise `de` does not pass it into the container
MAINTENANCE_BYPASS=
```

`Configurator::isMaintenance()` tells whether the maintenance is on.

## Preprod access

Preprod of a deploy (port 4434 of the edge proxy, nginx serves `release/www` by the header
`X-Forwarded-Port: 4434`) is decided by the edge proxy: nginx-proxy sends `X-App-Preprod-Allowed: 1`
for the IPs of its `NGINX_PROXY_PREPROD_IPS` and for the host (the smoke check of the deploy goes
through the proxy of each host), `0` for anybody else (since 7.13). `PREPROD_IPS` of the project
(comma-separated IPs or CIDRs) adds its own IPs on top of the list of the server (since 7.14),
compared with `REMOTE_ADDR` only - nginx of adt/recipes (≥ 1.14) puts the client there by `real_ip` for
the edge proxy alone, `X-Real-IP` of a request bypassing the proxy is whatever the client sent (7.14.1).

```php
$configurator->loadEnv(__DIR__ . '/..');
$configurator->handlePreprodAccess();
```

- others get `403` with `X-App-Preprod-Denied: 1` before the application starts (the console is not
  affected; the smoke check of adt/docker-deployer fails on that header, a 403 of an app behind
  a login passes); static files are served by nginx and stay public
- nginx of adt/recipes (≥ 1.20) passes the header only from the edge proxy (empty otherwise), so
  nobody bypassing the proxy (host port over the VPN, a container of a shared network) can claim it
- `PREPROD_IPS=*` in `.env` = open to everybody, whatever the proxy says
- without the header at all (an edge proxy that does not send it yet) also private and loopback
  addresses
- the client is `X-Real-IP` when the request comes from a private address, otherwise `REMOTE_ADDR`;
  an invalid entry of `PREPROD_IPS` matches nothing

## Debug mode on servers

The developer's own SSH key (ssh-ed25519) turns the debug mode on - nothing else is generated:

- `APP_DEVELOPERS` (`config/project/.env.common`) is a JSON list of `"<Slug>@ssh-ed25519 <base64>"`, the
  public SSH keys of the developers - nothing secret.
- The cookie `app-debug` carries a token: an expiry (at most 366 days) and a host
  signed by the SSH key through ssh-agent (`ssh-keygen -Y sign -n app-debug`, `ADT\DebugToken`). The
  private key never leaves the developer's machine and never goes into a cookie.
- The server turns the debug mode on only with the header `X-App-Debug-Allowed: 1`, which the edge
  proxy (nginx-proxy of server-management-scripts) sends only to the IPs in `NGINX_PROXY_DEBUG_IPS` and
  always overwrites. Without the proxy (locally, directly) the cookie does nothing; locally `APP_DEBUG=1`.

With [adt/make](https://github.com/AppsDevTeam/make) in any project:

```bash
make debug-token [DOMAIN=www.example.cz] [DAYS=365]   # prints the cookie value
```

- A token of every host (`DOMAIN='*'`): one cookie turns the debug mode on in every project that lists
  the key. **This is the intended default** (one cookie for all projects of a developer, limited by the IP
  allowlist of the edge proxy), decided by the owner after 7.13 had made it opt-in - do not change it
  without his explicit consent. A project turns it off by `APP_DEBUG_ANY_HOST=0` (or `false`, `no`,
  `off`) in `.env`; an empty or missing value keeps it on (since 7.14.1, in 7.14 an empty value
  turned it off).

- New developer: add `"<Slug>@" + ~/.ssh/id_ed25519.pub` (without the comment) to `APP_DEVELOPERS`, deploy.
- Leaving developer: remove the line, deploy. Tokens of the key stop working at once.
- A leaked cookie works only from the allowed IPs and until it expires.

## Secrets in Tracy

`$_ENV` and `$_SERVER` carry the whole `.env` (a console command run by `docker exec --env-file`, FPM
with `clear_env = no`), the DI container has it in the parameter `env`, and the values turn up under
other names too - an argument (`$dsn`), a property of a service, a header. Tracy itself hides only a few
exact names (`password`, `pin` ...). `ADT\Tracy\SecretHiding::install()` (called by `ADT\Bootstrap`)
hides them in everything Tracy renders:

- the BlueScreen (in the browser and in the error log, HTML and `.md`, the attachments of ErrorLogger
  e-mails): a scrubber hides every key matching `$sensitiveKeys` (`*PASS*`, `*SECRET*`, `*TOKEN*`,
  `*_KEY*`, `*SALT*`, `*DSN*`, `*AUTH*`, `APP_DEVELOPERS`, cookies and the session ID, `app-debug`,
  `MAINTENANCE_BYPASS` ...), the value of every cookie, whatever its name (remember-me and similar logins),
  and the values of the env keys matching `$secretEnvKeys` (`*PASSWORD*`, `*SECRET*`, `*TOKEN*`, `*KEY*`, as
  `encrypted_regex` of adt/recipes) or `$sensitiveKeys`, 8 characters and longer, under any key; a scrubber
  set by the project before is kept,
- dumps of the bar (`bdump()`, `dump()`): they have no scrubber, so the names of those env keys are added
  to `Debugger::$keysToHide` (and to the `keysToHide` of the BlueScreen) - a dumped object with the
  secret in a property named otherwise stays readable,
- the DI container panel of the bar: `ADT\Configurator` replaces the panel of nette/di by
  `ADT\Tracy\ContainerPanel`, which hides the parameters and the properties of the created services
  whose values are secrets (a URL with a token, a `$token` of an API client) as well - every key of such
  a name in the panel; `unset($configurator->defaultExtensions['adtContainerPanel'])` returns
  the panel of nette/di, `di: debugger: false` turns the panel off.

A project with its own bootstrap (without `ADT\Bootstrap`) calls it right after Tracy is enabled, with
its own patterns when it has secrets named otherwise:

```php
$configurator->enableTracy($logDir);
\ADT\Tracy\SecretHiding::install(
	$_ENV,
	secretEnvKeys: '~password|secret|token|key|pepper|credential~i',
);
```

ErrorLogger >= 3.4.5 leaves the Environment section (`$_SERVER`, ini directives, `phpinfo()`) out of the
logged reports and scrubs the URL. Not covered: the message of an exception, the `.md` report of plain
Tracy without ErrorLogger >= 3.4 (request headers and unnamed call arguments raw), and the URL (report
title, `REQUEST_URI`, `QUERY_STRING`, the line of `exception.log`) without ErrorLogger
(`tests/BootstrapWebTest.php`, `tests/Tracy/`).

## Tracy bar with concurrent AJAX requests

In debug mode `enableTracy()` stores the deferred Tracy bar content in `ADT\Tracy\LockFreeFileSession`
instead of Tracy's `FileSession`. `FileSession` keeps the file of the `tracy-session` cookie
locked for the whole request, so concurrent AJAX requests of one browser (a page firing several
signals at once) run one after another. `LockFreeFileSession` locks the file only while reading
and writing and merges the changes of concurrent requests. A storage set by the project before
`enableTracy()` (`Debugger::setSessionStorage()`) is kept.

## Upgrading

### 7.15

- **Secrets in Tracy** are hidden by the public `ADT\Tracy\SecretHiding` (formerly private code of
  `ADT\Bootstrap`, same behaviour), so a project without `ADT\Bootstrap` can use it too.
- **DI container panel** of the Tracy bar is `ADT\Tracy\ContainerPanel` for every project on
  `ADT\Configurator` (nette/di >= 3.2.9): the panel of nette/di showed the values of secrets under names
  that were not in `keysToHide` (the whole `env` before 7.12, a URL with a token, a `$token` of a service).

### 7.14.1

- **Preprod**: `PREPROD_IPS` of the project is compared with `REMOTE_ADDR` only when the edge proxy
  sends `X-App-Preprod-Allowed` - in 7.14 a request bypassing the proxy (host port over the VPN,
  a container of a shared network) got in with a forged `X-Real-IP` of a listed IP. A project on
  adt/recipes older than 1.14 (no `real_ip`) has the proxy in `REMOTE_ADDR`, so its own list does not
  match there - put the IPs into `NGINX_PROXY_PREPROD_IPS` of the server.
- **Debug token of every host**: an empty `APP_DEBUG_ANY_HOST=` keeps the default (on), only an explicit
  false value turns it off.

### 7.14

- **Debug token of every host** (`*`) works again on every project, `APP_DEBUG_ANY_HOST=0` in `.env`
  turns it off (7.13 accepted it only with `APP_DEBUG_ANY_HOST=1`).
- **Preprod**: `PREPROD_IPS` of the project allows its IPs on top of the list of the server
  (`NGINX_PROXY_PREPROD_IPS`); in 7.13 the header of the edge proxy alone decided.

### 7.13

Safer defaults on servers - check the project before the update:

- **Debug token**: a server accepts a token of every host (`*`, the default of `make debug-token` of
  adt/make < 1.24) only with `APP_DEBUG_ANY_HOST=1` in `.env`.
  Developers issue new tokens for the domain (`make debug-token DOMAIN=www.example.cz`).
- **Error e-mails**: none on the stages `local` and `ci`, even when `ERROR_EMAIL` is set (typically in
  `.env.common`). A project with another non-server stage adds it to `$stagesWithoutErrorEmails`,
  `protected array $stagesWithoutErrorEmails = [];` in its `App\Bootstrap` returns to the previous behaviour.
- **Preprod**: the edge proxy decides (`X-App-Preprod-Allowed`, list `NGINX_PROXY_PREPROD_IPS` of
  server-management-scripts); `PREPROD_IPS` of the project matters only behind a proxy that does not
  send the header yet, and then an empty one means private addresses only, not everybody.
  `PREPROD_IPS=*` keeps a public preprod.

## Tests

```
composer install
composer test
```
