<?php

declare(strict_types=1);

namespace ADT\Configurator\Tests\Tracy;

use ADT\Configurator;
use ADT\Tracy\ContainerPanel;
use ADT\Tracy\SecretHiding;
use Nette\DI\Container;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tracy\Debugger;

/**
 * DI container panel of the Tracy bar: the parameters of the container (the whole .env in `env`, values
 * of secrets under other names) do not show the secrets. Each test in its own process: the settings of
 * Tracy and the included configs of Configurator are static.
 */
final class ContainerPanelTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/adt-container-panel-test-' . uniqid();
		mkdir($this->root . '/temp', 0777, true);
	}

	protected function tearDown(): void
	{
		exec('rm -rf ' . escapeshellarg($this->root));
	}

	private static function secret(string $name): string
	{
		return 'sec' . 'ret-' . $name;
	}

	private function createContainer(bool $debugMode, array $di = []): Container
	{
		$neon = "parameters:\n\tpartner:\n\t\turl: 'https://partner.example/?k=" . self::secret('partner') . "'\n"
			. "\t\ttimeout: 10\n\tvisible: visible-parameter\n"
			. ($di ? "di:\n" . implode('', array_map(fn($k, $v) => "\t$k: $v\n", array_keys($di), $di)) : '');
		file_put_contents($this->root . '/common.neon', $neon);

		$configurator = new Configurator();
		// nette/http, latte ... are not dependencies of the library
		$configurator->defaultExtensions = array_intersect_key(
			$configurator->defaultExtensions,
			array_flip(['php', 'constants', 'extensions', 'decorator', 'di', 'search', 'inject', 'tracy', 'adtContainerPanel']),
		);
		$configurator->setTempDirectory($this->root . '/temp');
		$configurator->setDebugMode($debugMode);
		// getParameters() would evaluate the dynamic baseUrl, which needs nette/http
		$configurator->addDynamicParameters(['baseUrl' => 'https://example.loc']);
		$configurator->addStaticParameters(['env' => ['PARTNER_API_KEY' => self::secret('partner'), 'PROJECT_URL' => 'visible-project-url']]);
		$configurator->addConfig($this->root . '/common.neon');
		return $configurator->createContainer();
	}

	#[RunInSeparateProcess]
	public function testPanelDoesNotShowSecrets(): void
	{
		SecretHiding::install(['PARTNER_API_KEY' => self::secret('partner')]);
		$container = $this->createContainer(debugMode: false);
		$keysToHide = Debugger::getBlueScreen()->keysToHide;

		$html = (new ContainerPanel($container))->getPanel();

		$this->assertStringNotContainsString(self::secret(''), $html);
		$this->assertStringContainsString('visible-parameter', $html);
		$this->assertStringContainsString('visible-project-url', $html);
		$this->assertSame($keysToHide, Debugger::getBlueScreen()->keysToHide, 'the extra keys are only for the rendering');
	}

	#[RunInSeparateProcess]
	public function testReplacesThePanelOfNetteInDebugMode(): void
	{
		$container = $this->createContainer(debugMode: true, di: ['debugger' => 'true']);
		$code = (string) file_get_contents((new \ReflectionClass($container))->getFileName());

		$this->assertStringContainsString('ADT\Tracy\ContainerPanel', $code);
		$this->assertStringNotContainsString('Nette\Bridges\DITracy\ContainerPanel', $code);
	}

	#[RunInSeparateProcess]
	public function testNoPanelWhenTheProjectTurnsItOff(): void
	{
		$container = $this->createContainer(debugMode: true, di: ['debugger' => 'false']);
		$code = (string) file_get_contents((new \ReflectionClass($container))->getFileName());

		$this->assertStringNotContainsString('ContainerPanel', $code);
	}

	#[RunInSeparateProcess]
	public function testNoPanelInProductionMode(): void
	{
		$container = $this->createContainer(debugMode: false, di: ['debugger' => 'true']);
		$code = (string) file_get_contents((new \ReflectionClass($container))->getFileName());

		$this->assertStringNotContainsString('ContainerPanel', $code);
	}
}
