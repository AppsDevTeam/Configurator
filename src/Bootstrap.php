<?php

declare(strict_types=1);

namespace ADT;

use Nette\DI\Compiler;
use Nette\DI\CompilerExtension;
use Nette\DI\Container;
use Nette\DI\Definitions\FactoryDefinition;
use ReflectionClass;
use Tracy\Debugger;

/**
 * Bootstrap of an AppsDevTeam web project (sandbox layout): the project's App\Bootstrap extends it
 * and only adds what is its own (form extensions in init(), extra configs in addConfigs()).
 *
 * Layout: <root>/.env, <root>/config/{common,interface/<ui|console>,stage/<STAGE>,test}.neon,
 * <root>/log, <root>/temp, <root>/app/error.phtml (optional, replaces the error page of production of
 * this package, src/error.phtml).
 *
 * Env: STAGE, APP_DEBUG (debug mode of the console and, when set, of the web),
 * APP_DEVELOPERS (JSON list of developer keys - debug mode of the web by a cookie),
 * APP_ENV (comma-separated extra configs), APP_TEST (test mode, adds test.neon), APP_SANDBOX
 * (sandbox of a restore drill: outgoing HTTP to SANDBOX_HTTP_PROXY, no error e-mails, config/sandbox.neon).
 *
 * Several tenants (projects) in one code base: APP_ENV=project/<name> (config/project/<name>.neon)
 * adds config/project.neon (shared by all tenants, e.g. the database of the tenant from its
 * parameters) and config/env/<STAGE>-<name>.neon (overrides of the tenant on the stage).
 */
abstract class Bootstrap
{
	protected Configurator $configurator;

	/** Root of the project (the directory with .env, app/, config/) */
	protected string $rootDir;

	/**
	 * Recipient of the errors of production (adt/error-logger, when installed); null = no ErrorLogger.
	 * ERROR_EMAIL of .env overrides it per stage, empty = errors only in log/, no e-mails.
	 */
	protected ?string $errorEmail = 'error@mail.appsdevteam.com';

	/**
	 * Stages that are not a server (STAGE of adt/make): no error e-mails there whatever ERROR_EMAIL says -
	 * CI, console commands with APP_DEBUG=0 and a local emulation of production run in production mode
	 * too, and projects keep ERROR_EMAIL in .env.common, which every stage gets. [] = e-mails on every
	 * stage (before 7.13).
	 *
	 * @var list<string>
	 */
	protected array $stagesWithoutErrorEmails = ['local', 'ci'];

	/**
	 * Deprecations in strict mode of Tracy: true = a deprecation in a web request ends with an error
	 * page. A project whose vendor still triggers deprecations of the current PHP sets false - they
	 * are then left out of strict mode and of error_reporting (Tracy would echo them into AJAX
	 * responses and break snippets).
	 */
	protected bool $strictDeprecations = true;

	/**
	 * Debug mode of web requests in test mode (APP_TEST, nginx on port 1420) by APP_DEBUG. false = they
	 * run in production mode (error page, no Tracy bar), for tests that check what users get - a Tracy
	 * bar echoes request headers and the error page differs. The developer token still turns it on.
	 */
	protected bool $debugInTests = true;

	/**
	 * Tracy bar in test mode (APP_TEST): off by default - tests do not use it, it makes every response
	 * bigger (over 1 MB with a larger DI container, Codeception then fails to strip the scripts from it)
	 * and may cover elements a browser test clicks. Debug mode itself (BlueScreen) stays.
	 */
	protected bool $barInTests = false;

	/** Directory of the tenant configs in APP_ENV (<group>/<name>), null = no tenants */
	protected ?string $tenantGroup = 'project';

	/**
	 * Keys whose values Tracy hides in the error log (HTML and .md, also attached to the e-mails of
	 * ErrorLogger) and on the BlueScreen: $_ENV and $_SERVER carry the whole .env of the container
	 * (FPM clear_env = no), $_COOKIE the session ID and the developer key. Tracy itself hides only
	 * a few exact names (password, pin ...). A project extends the pattern by overriding it.
	 */
	protected string $sensitiveKeys = '~pass|pwd|secret|token|(^|[_-])(api)?key($|[_-])|apikey|salt|dsn'
		. '|(^|[_-])auth|authorization|developers|cookie|sessid|session|bypass|app-debug~i';

	/**
	 * Env keys whose values are secrets (encrypted_regex of .sops.yaml of adt/recipes, SECRETS_PATTERN
	 * of adt/make): Tracy hides their values wherever they turn up, not only under these keys - in an
	 * argument ($dsn, $key), a property of a service, a header. Bar panels dump with exact key names only
	 * (Debugger::$keysToHide, no scrubber), so the names of these keys are added there as well.
	 */
	protected string $secretEnvKeys = '~password|secret|token|key~i';


	/**
	 * @param string|null $rootDir root of the project, default = parent directory of the directory
	 *                             of the project's Bootstrap class (app/Bootstrap.php)
	 */
	public function __construct(?string $rootDir = null)
	{
		$this->rootDir = $rootDir ?? dirname((string) (new ReflectionClass(static::class))->getFileName(), 2);
		$this->configurator = new Configurator();
		$this->configurator->loadEnv($this->rootDir);
		if ($this->isSandbox()) {
			$this->blockOutgoingHttp();
		}
		$this->configurator->handlePreprodAccess();

		// Maintenance window of a deploy (adt/docker-deployer): web 503, console commands skipped,
		// consumers wait - before the DI container and any database connection exist
		$this->configurator->handleMaintenance();

		$this->init();
	}


	/** Project-wide registrations that must precede the container (e.g. extension methods of forms) */
	protected function init(): void
	{
	}


	/** Extra configs after common, interface, stage, APP_ENV and the tenant configs, before test */
	protected function addConfigs(string $interface): void
	{
	}


	public function bootConsole(): Container
	{
		$this->configurator->setDebugMode((bool) $_ENV['APP_DEBUG']);
		return $this->setupContainer('console');
	}


	public function bootUI(): Container
	{
		// Error page of production: app/error.phtml of the project, otherwise the one of this package
		$errorTemplate = $this->rootDir . '/app/error.phtml';
		if (!is_file($errorTemplate)) {
			$errorTemplate = __DIR__ . '/error.phtml';
		}
		Debugger::$errorTemplate = $errorTemplate;
		if (Debugger::$productionMode) {
			Debugger::$onFatalError[] = function () use ($errorTemplate) {
				require $errorTemplate;
			};
		}

		$this->configurator->setDebugMode($this->webDebugMode());
		if ($this->rebuildsInProductionTests()) {
			$this->rebuildOnChange();
		}
		$container = $this->setupContainer('ui');
		if ($_ENV['APP_TEST'] || getenv('APP_TEST')) {
			$this->checkErrorPresenter($container);
			if (!$this->barInTests) {
				Debugger::$showBar = false;
			}
		}
		return $container;
	}


	/**
	 * Without application.errorPresenter users get the English page of Nette:Error instead of the error page
	 * of production (ADT\Utils\ErrorPresenter of adt/utils) - the tests fail instead. Nette sets the error
	 * presenter in production mode only, in debug mode there is nothing to check.
	 */
	private function checkErrorPresenter(Container $container): void
	{
		$application = $container->getByType('Nette\Application\Application', false);
		if ($application !== null && in_array('Nette:Error', [$application->errorPresenter, $application->error4xxPresenter], true)) {
			throw new \LogicException('application.errorPresenter is not set, users would get Nette:Error - see ADT\Utils\ErrorPresenter of adt/utils');
		}
	}


	/**
	 * Locally APP_DEBUG is enough, on servers the cookie app-debug with a token signed by the SSH key
	 * of a developer from APP_DEVELOPERS, from an IP allowed by the proxy - make debug-token of adt/make
	 *
	 * @return true|list<string> true, or the developer keys for setDebugMode()
	 */
	protected function webDebugMode(): bool|array
	{
		$isTest = $_ENV['APP_TEST'] || getenv('APP_TEST');
		if ($_ENV['APP_DEBUG'] && ($this->debugInTests || !$isTest)) {
			return true;
		}
		return json_decode($_ENV['APP_DEVELOPERS'] ?? '[]', true);
	}


	/**
	 * Tests of a developer ($debugInTests = false with APP_DEBUG) run in production mode, which never
	 * checks the files - they would run the container and templates of the last build, not the edited code
	 */
	protected function rebuildsInProductionTests(): bool
	{
		$isTest = $_ENV['APP_TEST'] || getenv('APP_TEST');
		return $_ENV['APP_DEBUG'] && $isTest && !$this->debugInTests;
	}


	private function rebuildOnChange(): void
	{
		$this->configurator->setAutoRebuild(true);
		// after LatteExtension, which sets auto refresh by debug mode; nette/application is not a dependency
		$this->configurator->onCompile[] = static function (Configurator $configurator, Compiler $compiler): void {
			$compiler->addExtension('adtRebuildOnChange', new class extends CompilerExtension {
				public function beforeCompile(): void
				{
					foreach ($this->getContainerBuilder()->findByType('Nette\Bridges\ApplicationLatte\LatteFactory') as $definition) {
						if ($definition instanceof FactoryDefinition) {
							$definition->getResultDefinition()->addSetup('setAutoRefresh', [true]);
						}
					}
				}
			});
		};
	}


	/**
	 * Values of $secretEnvKeys and $sensitiveKeys in the env. Short ones are left out - a value such as
	 * "1" or "root" would hide every dump that contains it.
	 *
	 * @return array<string, string>
	 */
	private function getSecretEnv(): array
	{
		return array_filter(
			$_ENV,
			fn(mixed $value, string|int $key): bool => is_string($value) && strlen($value) >= 8
				&& (preg_match($this->secretEnvKeys, (string) $key) || preg_match($this->sensitiveKeys, (string) $key)),
			ARRAY_FILTER_USE_BOTH,
		);
	}


	/** @param array<string, string> $needles */
	private function containsAny(string $haystack, array $needles): bool
	{
		foreach ($needles as $_needle) {
			if (str_contains($haystack, $_needle)) {
				return true;
			}
		}
		return false;
	}


	protected function setupContainer(string $interface): Container
	{
		$this->configurator->enableTracy($this->rootDir . '/log');
		$blueScreen = Debugger::getBlueScreen();
		$projectScrubber = $blueScreen->scrubber;
		$secretEnv = $this->getSecretEnv();
		$secretKeys = array_map(strtolower(...), array_keys($secretEnv));
		$blueScreen->keysToHide = [...$blueScreen->keysToHide, ...$secretKeys];
		Debugger::$keysToHide = [...Debugger::$keysToHide, ...$secretKeys];
		// Every cookie, not only the ones named by $sensitiveKeys: any of them can carry a login
		// (remember-me, a token of a third party ...); the scrubber gets the key only, not the array
		$blueScreen->scrubber = fn(string $key, mixed $value, ?string $class): bool
			=> (bool) preg_match($this->sensitiveKeys, $key)
				|| (isset($_COOKIE[$key]) && $_COOKIE[$key] === $value)
				|| (is_string($value) && $this->containsAny($value, $secretEnv))
				|| ($projectScrubber !== null && $projectScrubber($key, $value, $class));
		if (!$this->strictDeprecations) {
			Debugger::$strictMode = E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED;
			error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
		}

		// APP_TEST comes from $_ENV (.env, CLI) or getenv() (www/index.php sets it by putenv as well)
		$isTest = $_ENV['APP_TEST'] || getenv('APP_TEST');

		if ($this->errorEmail !== null && class_exists(ErrorLogger::class)) {
			// Configurator turns an empty value of .env into null
			$errorEmail = array_key_exists('ERROR_EMAIL', $_ENV) ? (string) $_ENV['ERROR_EMAIL'] : $this->errorEmail;
			$logger = ErrorLogger::install($errorEmail);
			// no e-mails outside production; tests run in production mode too ($debugInTests, CI) and
			// the sandbox over production data - their errors are not errors of the application
			if (
				!Debugger::$productionMode || $errorEmail === '' || $isTest || $this->isSandbox()
				|| in_array((string) ($_ENV['STAGE'] ?? ''), ['', ...$this->stagesWithoutErrorEmails], true)
			) {
				$logger->mailer = null;
			}
		}

		$this->configurator->setTempDirectory($this->rootDir . '/temp');
		$this->configurator->addStaticParameters([
			'rootDir' => $this->rootDir,
			'appDir' => $this->rootDir . '/app',
			'wwwDir' => $this->rootDir . '/www',
		]);

		// Before setConfigDirectory(): addConfig() resolves names against it, this one is an absolute path.
		// Only with the http extension (nette/http) - its section would not compile without it.
		if (isset($this->configurator->defaultExtensions['http']) && class_exists(\Nette\Bridges\HttpDI\HttpExtension::class)) {
			$this->configurator->setConfigDirectory('')->addConfig(__DIR__ . '/defaults.neon');
		}

		$this->configurator
			->setConfigDirectory($this->rootDir . '/config')
			->addConfig('common')
			->addConfig('interface/' . $interface)
			->addConfig('stage/' . $_ENV['STAGE']);

		// One by one - the inherited phpdoc of Nette addConfig() does not allow a list
		foreach ($_ENV['APP_ENV'] ? explode(',', $_ENV['APP_ENV']) : [] as $envConfig) {
			$this->configurator->addConfig($envConfig);
		}

		$tenant = $this->tenantGroup !== null ? Configurator::get($this->tenantGroup) : '';
		if ($tenant !== '') {
			$this->configurator
				->addConfig($this->tenantGroup)
				->addConfig('env/' . $_ENV['STAGE'] . '-' . $tenant);
		}

		$this->addConfigs($interface);

		// After the project's configs, so that it overrides their production values too (payment
		// gateways, URLs of APIs, SSO ...)
		if ($this->isSandbox() && is_file($this->rootDir . '/config/sandbox.neon')) {
			$this->configurator->addConfig('sandbox');
		}

		if ($isTest) {
			$this->configurator->addConfig('test');

			// Own test database of a suite running next to another one (make test of adt/make,
			// TEST_ENV_<Suite>) - an explicit static parameter beats the value from test.neon
			if (getenv('TEST_DB_NAME')) {
				$this->configurator->addStaticParameters(['testDbName' => getenv('TEST_DB_NAME')]);
			}

			// Part of a suite split into concurrent processes (TEST_SHARDS_<Suite> of adt/make): the test
			// process has it in env TEST_SHARD, the browser and HTTP clients of the tests send it in
			// the cookie test_shard. testShardSuffix ('' or '_<part>') separates the data of the part,
			// typically `dbname: <test database>%testShardSuffix%` in test.neon.
			$shard = getenv('TEST_SHARD') ?: ($_COOKIE['test_shard'] ?? null);
			$valid = is_string($shard) && preg_match('/^[1-9][0-9]?$/', $shard);
			$this->configurator->addStaticParameters(['testShardSuffix' => $valid ? '_' . $shard : '']);
		}

		return $this->configurator->createContainer();
	}


	/** Sandbox of a restore drill (APP_SANDBOX in .env, server-management-scripts restore.sh merges it in) */
	protected function isSandbox(): bool
	{
		return !empty($_ENV['APP_SANDBOX']);
	}


	/**
	 * The sandbox runs the application over restored production data: no outgoing HTTP may leave it
	 * except SANDBOX_NO_PROXY. Configs redirect services with a configured URL (config/sandbox.neon),
	 * but clients with a hardcoded URL and credentials from the database would call live APIs on
	 * behalf of the customers - hence a dead proxy (SANDBOX_HTTP_PROXY, typically http://127.0.0.1:9)
	 * for everything. Without it the sandbox does not start at all.
	 *
	 * In the process environment and $_SERVER, not only $_ENV: Guzzle reads the proxy from $_SERVER
	 * (php-fpm with clear_env has it nowhere else), libcurl from getenv(). Guzzle ignores HTTP_PROXY
	 * outside the CLI (httpoxy), plain HTTP of the web is therefore not covered.
	 */
	private function blockOutgoingHttp(): void
	{
		if (empty($_ENV['SANDBOX_HTTP_PROXY'])) {
			throw new \LogicException('APP_SANDBOX without SANDBOX_HTTP_PROXY - outgoing HTTP would not be blocked.');
		}

		$vars = [
			'HTTP_PROXY' => (string) $_ENV['SANDBOX_HTTP_PROXY'],
			'HTTPS_PROXY' => (string) $_ENV['SANDBOX_HTTP_PROXY'],
			'NO_PROXY' => (string) ($_ENV['SANDBOX_NO_PROXY'] ?? ''),
		];
		foreach ($vars as $name => $value) {
			foreach ([$name, strtolower($name)] as $envName) {
				$_SERVER[$envName] = $value;
				putenv("$envName=$value");
			}
		}
	}
}
