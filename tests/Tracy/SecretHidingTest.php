<?php

declare(strict_types=1);

namespace ADT\Configurator\Tests\Tracy;

use ADT\Tracy\SecretHiding;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tracy\Debugger;
use Tracy\Dumper;

/**
 * SecretHiding without ADT\Bootstrap (a project with its own bootstrap). Each test in its own process:
 * the settings of Tracy are static.
 */
final class SecretHidingTest extends TestCase
{
	private string $file;

	protected function setUp(): void
	{
		$this->file = sys_get_temp_dir() . '/adt-hiding-' . uniqid() . '.html';
	}

	protected function tearDown(): void
	{
		@unlink($this->file);
		@unlink(substr($this->file, 0, -5) . '.md');
	}

	/** Built at runtime: BlueScreen shows the source of this test too, the values must not be in it */
	private static function secret(string $name): string
	{
		return 'sec' . 'ret-' . $name;
	}

	#[RunInSeparateProcess]
	public function testValuesOfSecretEnvAreHiddenUnderAnyKey(): void
	{
		SecretHiding::install([
			'OKK_DATABASE_PASSWORD' => self::secret('database'),
			'PARTNER_API_KEY' => self::secret('partner'),
			'SHORT_TOKEN' => 'short',
			'PROJECT_URL' => 'visible-project-url',
		]);
		$service = new class (self::secret('partner')) {
			public function __construct(public string $value) {}
		};
		$connect = static function (string $dsn, string $url): never {
			throw new \RuntimeException('boom');
		};

		try {
			$connect('mysql://user:' . self::secret('database') . '@db', 'visible-project-url');
		} catch (\RuntimeException $e) {
			Debugger::getBlueScreen()->addPanel(fn() => ['tab' => 'service', 'panel' => Dumper::toHtml($service, [
				Dumper::SCRUBBER => Debugger::getBlueScreen()->scrubber,
			])]);
			Debugger::getBlueScreen()->renderToFile($e, $this->file);
		}

		$html = (string) file_get_contents($this->file);
		$this->assertStringNotContainsString(self::secret(''), $html);
		$this->assertStringContainsString('visible-project-url', $html);
	}

	#[RunInSeparateProcess]
	public function testShortValuesAndOtherEnvStay(): void
	{
		SecretHiding::install(['SHORT_TOKEN' => 'short', 'PROJECT_URL' => 'visible-project-url']);

		$this->assertFalse(SecretHiding::isSecret('note', 'a short note'));
		$this->assertFalse(SecretHiding::isSecret('url', 'visible-project-url'));
		$this->assertTrue(SecretHiding::isSecret('SHORT_TOKEN', 'short'), 'the name itself is sensitive');
	}

	#[RunInSeparateProcess]
	public function testNamesOfSecretEnvGoToKeysToHide(): void
	{
		SecretHiding::install(['MAPS_API_KEYS' => self::secret('maps'), 'PROJECT_URL' => 'visible-project-url']);

		$this->assertContains('maps_api_keys', Debugger::$keysToHide);
		$this->assertContains('maps_api_keys', Debugger::getBlueScreen()->keysToHide);
		$this->assertNotContains('project_url', Debugger::$keysToHide);

		// bdump() and the bar have no scrubber, the name is enough
		$dump = Dumper::toText(['MAPS_API_KEYS' => self::secret('maps')], [Dumper::KEYS_TO_HIDE => Debugger::$keysToHide]);
		$this->assertStringNotContainsString(self::secret('maps'), $dump);
	}

	#[RunInSeparateProcess]
	public function testEveryCookieIsHidden(): void
	{
		$_COOKIE = ['remember' => self::secret('remember-me')];
		SecretHiding::install([]);

		$this->assertTrue(SecretHiding::isSecret('remember', self::secret('remember-me')));
		$this->assertFalse(SecretHiding::isSecret('remember', 'another value'));
	}

	#[RunInSeparateProcess]
	public function testScrubberOfTheProjectIsKept(): void
	{
		Debugger::getBlueScreen()->scrubber = fn(string $key): bool => $key === 'rodneCislo';
		SecretHiding::install([]);

		$scrubber = Debugger::getBlueScreen()->scrubber;
		$this->assertTrue($scrubber('rodneCislo', '1234567890', null));
		$this->assertTrue($scrubber('password', 'whatever', null));
		$this->assertFalse($scrubber('name', 'Jane', null));
	}

	#[RunInSeparateProcess]
	public function testPatternsOfTheProject(): void
	{
		SecretHiding::install(
			['ANONYMIZE_PEPPER' => self::secret('pepper'), 'OAUTH_CLIENT_ID' => self::secret('client-id')],
			SecretHiding::SensitiveKeys,
			'~password|secret|token|key|pepper|_id$~i',
		);

		$this->assertTrue(SecretHiding::containsSecret('x' . self::secret('pepper') . 'x'));
		$this->assertTrue(SecretHiding::isSecret('clientId', self::secret('client-id')));
		$this->assertFalse(SecretHiding::isSecret('user_id', '42'), 'a name matching only $secretEnvKeys is not hidden');
	}

	#[RunInSeparateProcess]
	public function testFindSecretKeysOfNestedParameters(): void
	{
		SecretHiding::install(['PARTNER_API_KEY' => self::secret('partner')]);

		$keys = SecretHiding::findSecretKeys([
			'partner' => ['url' => 'https://partner.example/?k=' . self::secret('partner'), 'timeout' => 10],
			'env' => ['PARTNER_API_KEY' => self::secret('partner'), 'PROJECT_URL' => 'visible-project-url'],
			'database' => ['password' => 'from-neon', 'host' => 'db'],
		]);

		sort($keys);
		$this->assertSame(['partner_api_key', 'password', 'url'], $keys);
	}
}
