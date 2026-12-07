<?php

declare(strict_types=1);

namespace ADT\Configurator\Tests;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * ADT\Bootstrap over a generated project (.env, config/, app/Bootstrap.php) in a temporary directory.
 * Parameters one by one - getParameters() would evaluate the dynamic baseUrl, which needs nette/http.
 * Each test in its own process: Configurator keeps the included configs in a static property and
 * loadEnv() fills $_ENV.
 */
final class BootstrapTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/adt-bootstrap-test-' . uniqid();
		mkdir($this->root . '/log', 0777, true);
		mkdir($this->root . '/temp');
		$this->write('.env', "STAGE=local\nAPP_DEBUG=1\nAPP_DEVELOPERS=[]\nAPP_ENV=\nAPP_TEST=0\n");
		$this->write('config/common.neon', "parameters:\n\tfrom: common\n");
		$this->write('config/interface/console.neon', "parameters:\n\tinterface: console\n");
		$this->write('config/stage/local.neon', "parameters:\n\tstage: local\n");
		$this->write('config/extra.neon', "parameters:\n\textra: yes\n");
		$this->write('config/tenant.neon', "parameters:\n\ttenant: yes\n");
		$this->write('config/project.neon', "parameters:\n\tdatabase: db_%project%\n");
		$this->write('config/project/clinic.neon', "parameters:\n\tproject: clinic\n");
		$this->write('config/env/local-clinic.neon', "parameters:\n\tdomain: clinic.loc\n");
		$this->write('config/test.neon', "parameters:\n\tfrom: test\n\ttestDbName: from_neon\n\ttestShardSuffix: ''\n");
		$this->write('app/Bootstrap.php', <<<'PHP'
			<?php
			namespace FixtureApp;

			class Bootstrap extends \ADT\Bootstrap
			{
				public bool $initCalled = false;

				protected function init(): void
				{
					$this->initCalled = true;
					// nette/http, latte ... are not dependencies of the library
					$this->configurator->defaultExtensions = array_intersect_key(
						$this->configurator->defaultExtensions,
						array_flip(['php', 'constants', 'extensions', 'decorator', 'di', 'search', 'inject']),
					);
				}

				protected function addConfigs(string $interface): void
				{
					$this->configurator->addConfig('tenant');
				}
			}

			class ProductionTestsBootstrap extends Bootstrap
			{
				protected bool $debugInTests = false;
			}
			PHP);
		require_once $this->root . '/app/Bootstrap.php';
	}

	protected function tearDown(): void
	{
		exec('rm -rf ' . escapeshellarg($this->root));
	}

	#[RunInSeparateProcess]
	public function testConsoleContainerWithConfigsInOrder(): void
	{
		$_ENV['APP_ENV'] = 'extra';
		$bootstrap = new \FixtureApp\Bootstrap();
		$this->assertTrue($bootstrap->initCalled);

		$container = $bootstrap->bootConsole();

		// root directory derived from app/Bootstrap.php
		$this->assertSame(realpath($this->root), realpath($container->getParameter('rootDir')));
		$this->assertSame('common', $container->getParameter('from'));
		$this->assertSame('console', $container->getParameter('interface'));
		$this->assertSame('local', $container->getParameter('stage'));
		$this->assertTrue($container->getParameter('extra'));
		$this->assertTrue($container->getParameter('tenant'));
		$this->assertTrue($container->getParameter('debugMode'));
	}

	#[RunInSeparateProcess]
	public function testErrorPageOfPackageWithoutProjectOne(): void
	{
		$this->write('config/interface/ui.neon', "parameters:\n\tinterface: ui\n");

		(new \FixtureApp\Bootstrap())->bootUI();

		$this->assertSame(realpath(__DIR__ . '/../src/error.phtml'), realpath(\Tracy\Debugger::$errorTemplate));
	}

	#[RunInSeparateProcess]
	public function testProjectErrorPageReplacesPackageOne(): void
	{
		$this->write('config/interface/ui.neon', "parameters:\n\tinterface: ui\n");
		$this->write('app/error.phtml', "<?php echo 'project error page';\n");

		(new \FixtureApp\Bootstrap())->bootUI();

		$this->assertSame(realpath($this->root . '/app/error.phtml'), realpath(\Tracy\Debugger::$errorTemplate));
	}

	#[RunInSeparateProcess]
	public function testTenantAddsProjectAndStageConfigs(): void
	{
		$_ENV['APP_ENV'] = 'project/clinic';

		$container = (new \FixtureApp\Bootstrap($this->root))->bootConsole();

		$this->assertSame('db_clinic', $container->getParameter('database'));
		$this->assertSame('clinic.loc', $container->getParameter('domain'));
	}

	#[RunInSeparateProcess]
	public function testTestModeAddsTestConfigDatabaseAndShard(): void
	{
		putenv('APP_TEST=1');
		putenv('TEST_DB_NAME=own_db');
		putenv('TEST_SHARD=3');

		$container = (new \FixtureApp\Bootstrap($this->root))->bootConsole();

		$this->assertSame('test', $container->getParameter('from'));
		$this->assertSame('own_db', $container->getParameter('testDbName'));
		$this->assertSame('_3', $container->getParameter('testShardSuffix'));
	}

	#[RunInSeparateProcess]
	public function testInvalidShardMeansNoSuffix(): void
	{
		putenv('APP_TEST=1');
		putenv('TEST_SHARD=../x');

		$container = (new \FixtureApp\Bootstrap($this->root))->bootConsole();

		$this->assertSame('', $container->getParameter('testShardSuffix'));
		$this->assertSame('from_neon', $container->getParameter('testDbName'));
	}

	#[RunInSeparateProcess]
	public function testSecretsAreHiddenInErrorLog(): void
	{
		// Built at runtime: BlueScreen shows the source of this test too, the values must not be in it
		$secret = fn(string $name): string => 'sec' . 'ret-' . $name;
		$secrets = [
			'DB_PASSWORD' => $secret('db-password'),
			'MAILAPI_KEY' => $secret('mailapi-key'),
			'ZOHO_REFRESH_TOKEN' => $secret('refresh-token'),
			'APP_DEVELOPERS' => '["' . $secret('developer-key') . '"]',
			'HTTP_COOKIE' => 'PHPSESSID=' . $secret('session-id'),
		];
		$_ENV = $secrets + $_ENV + ['PROJECT_URL' => 'visible-project-url'];
		$_SERVER = $secrets + $_SERVER;
		$_COOKIE = ['PHPSESSID' => $secret('session-id'), 'app-debug' => $secret('developer-key')];

		(new \FixtureApp\Bootstrap($this->root))->bootConsole();
		$file = $this->root . '/log/exception.html';
		\Tracy\Debugger::getBlueScreen()->renderToFile(new \RuntimeException('boom'), $file);

		// the environment is in the HTML log only, the .md one (for AI agents) has none
		$this->assertStringContainsString('visible-project-url', (string) file_get_contents($file));
		foreach ([$file, substr($file, 0, -5) . '.md'] as $log) {
			$this->assertStringNotContainsString($secret(''), (string) file_get_contents($log), $log);
		}
	}

	#[RunInSeparateProcess]
	public function testSecretEnvValuesAreHiddenUnderAnyKey(): void
	{
		$secret = fn(string $name): string => 'sec' . 'ret-' . $name;
		$_ENV = ['MAPS_API_KEYS' => $secret('maps'), 'SHORT_TOKEN' => 'short'] + $_ENV;

		(new \FixtureApp\Bootstrap($this->root))->bootConsole();

		// in an argument and a property of a service the value no longer has the name of its env key
		$connect = static function (string $dsn): never {
			throw new \RuntimeException('boom');
		};
		$service = new class ($secret('maps')) {
			public function __construct(public string $value) {}
		};
		try {
			$connect('https://maps.example/?k=' . $secret('maps'));
		} catch (\RuntimeException $e) {
			$file = $this->root . '/log/exception.html';
			\Tracy\Debugger::getBlueScreen()->addPanel(fn() => ['tab' => 'service', 'panel' => \Tracy\Dumper::toHtml($service, [
				\Tracy\Dumper::SCRUBBER => \Tracy\Debugger::getBlueScreen()->scrubber,
			])]);
			\Tracy\Debugger::getBlueScreen()->renderToFile($e, $file);
			$this->assertStringNotContainsString($secret('maps'), (string) file_get_contents($file));
		}

		// bar panels dump with the exact key names only
		$this->assertContains('maps_api_keys', \Tracy\Debugger::$keysToHide);
		$this->assertStringNotContainsString($secret('maps'), \Tracy\Dumper::toText(['MAPS_API_KEYS' => $secret('maps')], [
			\Tracy\Dumper::KEYS_TO_HIDE => \Tracy\Debugger::$keysToHide,
		]));
		// short values would hide every dump that contains them
		$this->assertNotContains('short_token', \Tracy\Debugger::$keysToHide);
	}

	#[RunInSeparateProcess]
	public function testSandboxBlocksOutgoingHttpAndAddsItsConfigLast(): void
	{
		$this->write('config/sandbox.neon', "parameters:\n\ttenant: sandbox\n\tfrom: sandbox\n");
		$_ENV['APP_SANDBOX'] = '1';
		$_ENV['SANDBOX_HTTP_PROXY'] = 'http://127.0.0.1:9';
		$_ENV['SANDBOX_NO_PROXY'] = 'localhost';

		$container = (new \FixtureApp\Bootstrap())->bootConsole();

		// after addConfigs() of the project (tenant.neon)
		$this->assertSame('sandbox', $container->getParameter('tenant'));
		$this->assertSame('http://127.0.0.1:9', getenv('HTTPS_PROXY'));
		$this->assertSame('http://127.0.0.1:9', $_SERVER['https_proxy']);
		$this->assertSame('localhost', getenv('NO_PROXY'));
	}

	#[RunInSeparateProcess]
	public function testSandboxWithoutProxyDoesNotStart(): void
	{
		$_ENV['APP_SANDBOX'] = '1';
		$_ENV['SANDBOX_HTTP_PROXY'] = '';

		$this->expectException(\LogicException::class);
		new \FixtureApp\Bootstrap();
	}

	#[RunInSeparateProcess]
	public function testWithoutSandboxNoProxyAndNoSandboxConfig(): void
	{
		$this->write('config/sandbox.neon', "parameters:\n\ttenant: sandbox\n");

		$container = (new \FixtureApp\Bootstrap())->bootConsole();

		$this->assertTrue($container->getParameter('tenant'));
		$this->assertFalse(getenv('HTTPS_PROXY'));
	}

	#[RunInSeparateProcess]
	public function testWebDebugModeInTestModeByDefault(): void
	{
		$_ENV['APP_TEST'] = 1;

		$this->assertTrue($this->webDebugMode(new \FixtureApp\Bootstrap()));
	}

	#[RunInSeparateProcess]
	public function testWebWithoutDebugInTestsIsInProductionModeInTestMode(): void
	{
		$_ENV['APP_TEST'] = 1;

		// developer keys only (APP_DEVELOPERS=[]) - production mode without a token
		$this->assertSame([], $this->webDebugMode(new \FixtureApp\ProductionTestsBootstrap()));
	}

	#[RunInSeparateProcess]
	public function testWebWithoutDebugInTestsKeepsAppDebugOutsideTestMode(): void
	{
		$this->assertTrue($this->webDebugMode(new \FixtureApp\ProductionTestsBootstrap()));
	}

	#[RunInSeparateProcess]
	public function testWithoutDebugInTestsRebuildsOnlyTestsOfDeveloper(): void
	{
		$this->assertFalse($this->rebuildsInProductionTests(new \FixtureApp\ProductionTestsBootstrap()));

		$_ENV['APP_TEST'] = 1;
		$this->assertTrue($this->rebuildsInProductionTests(new \FixtureApp\ProductionTestsBootstrap()));
		$this->assertFalse($this->rebuildsInProductionTests(new \FixtureApp\Bootstrap()));

		$_ENV['APP_DEBUG'] = 0;
		$this->assertFalse($this->rebuildsInProductionTests(new \FixtureApp\ProductionTestsBootstrap()));
	}

	#[RunInSeparateProcess]
	public function testWithoutDebugInTestsLatteRefreshesTemplatesInTestsOfDeveloper(): void
	{
		$this->write('latte-stub.php', <<<'PHP'
			<?php
			namespace Latte {
				class Engine
				{
					public bool $autoRefresh = false;

					public function setAutoRefresh(bool $autoRefresh): void
					{
						$this->autoRefresh = $autoRefresh;
					}
				}
			}
			namespace Nette\Bridges\ApplicationLatte {
				interface LatteFactory
				{
					public function create(): \Latte\Engine;
				}
			}
			PHP);
		require_once $this->root . '/latte-stub.php';
		$this->write('config/interface/ui.neon', <<<'NEON'
			services:
				latteFactory:
					implement: Nette\Bridges\ApplicationLatte\LatteFactory
					setup:
						- setAutoRefresh(false)
			NEON);
		$_ENV['APP_TEST'] = 1;
		$bootstrap = new class ($this->root) extends \FixtureApp\ProductionTestsBootstrap {
			// production mode by developer keys is not allowed in CLI
			protected function webDebugMode(): bool|array
			{
				return false;
			}
		};

		$container = $bootstrap->bootUI();

		$this->assertFalse($container->getParameter('debugMode'));
		$this->assertTrue($container->getByType(\Nette\Bridges\ApplicationLatte\LatteFactory::class)->create()->autoRefresh);
	}

	#[RunInSeparateProcess]
	public function testTestModeFailsWithoutErrorPresenter(): void
	{
		$this->expectException(\LogicException::class);
		$this->bootUIWithErrorPresenter('Nette:Error');
	}

	#[RunInSeparateProcess]
	public function testTestModeWithErrorPresenter(): void
	{
		$container = $this->bootUIWithErrorPresenter('Web:Error');

		$this->assertSame('Web:Error', $container->getByType(\Nette\Application\Application::class)->errorPresenter);
	}

	private function bootUIWithErrorPresenter(string $errorPresenter): \Nette\DI\Container
	{
		$this->write('application-stub.php', <<<'PHP'
			<?php
			namespace Nette\Application;

			class Application
			{
				public ?string $errorPresenter = null;
				public ?string $error4xxPresenter = null;
			}
			PHP);
		require_once $this->root . '/application-stub.php';
		// what ApplicationExtension sets up in production mode
		$this->write('config/interface/ui.neon', <<<NEON
			services:
				application:
					factory: Nette\Application\Application
					setup:
						- \$errorPresenter = $errorPresenter
						- \$error4xxPresenter = $errorPresenter
			NEON);
		$_ENV['APP_TEST'] = 1;
		$bootstrap = new class ($this->root) extends \FixtureApp\ProductionTestsBootstrap {
			// production mode by developer keys is not allowed in CLI
			protected function webDebugMode(): bool|array
			{
				return false;
			}
		};

		return $bootstrap->bootUI();
	}

	private function rebuildsInProductionTests(\ADT\Bootstrap $bootstrap): bool
	{
		return (new \ReflectionMethod($bootstrap, 'rebuildsInProductionTests'))->invoke($bootstrap);
	}

	/** @return true|list<string> */
	private function webDebugMode(\ADT\Bootstrap $bootstrap): bool|array
	{
		return (new \ReflectionMethod($bootstrap, 'webDebugMode'))->invoke($bootstrap);
	}

	private function write(string $file, string $content): void
	{
		$path = $this->root . '/' . $file;
		@mkdir(dirname($path), 0777, true);
		file_put_contents($path, $content);
	}
}
