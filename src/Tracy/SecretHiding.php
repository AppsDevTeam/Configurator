<?php

declare(strict_types=1);

namespace ADT\Tracy;

use Tracy\Debugger;

/**
 * Hides secrets of the env in everything Tracy renders: the BlueScreen (in the browser and in the error
 * log, HTML and .md, the attachments of the e-mails of adt/error-logger), dumps of the Tracy bar and the
 * DI container panel (ADT\Tracy\ContainerPanel).
 *
 * $_ENV and $_SERVER carry the whole .env (a console command run by `docker exec --env-file`, FPM with
 * clear_env = no), the DI container has it in the parameter `env`, and the values turn up under other
 * names too - an argument ($dsn, $key), a property of a service, a header. Tracy itself hides only a few
 * exact names (password, pin ...).
 *
 * - names matching $sensitiveKeys are hidden on the BlueScreen (a regular expression, its scrubber),
 * - values of the env keys matching $secretEnvKeys or $sensitiveKeys, $minLength characters and longer,
 *   are hidden under any key on the BlueScreen, and their names are added to the keysToHide of the
 *   BlueScreen and of Debugger (dumps of the bar match exact names only, they have no scrubber),
 * - the value of every cookie, whatever its name (remember-me and similar logins).
 *
 * A project without ADT\Bootstrap calls install() right after Tracy is enabled:
 *
 *     $configurator->enableTracy($logDir);
 *     \ADT\Tracy\SecretHiding::install($_ENV);
 */
final class SecretHiding
{
	/** Names of keys whose values are hidden on the BlueScreen, whatever the value */
	public const SensitiveKeys = '~pass|pwd|secret|token|(^|[_-])(api)?key($|[_-])|apikey|salt|dsn'
		. '|(^|[_-])auth|authorization|developers|cookie|sessid|session|bypass|app-debug~i';

	/**
	 * Env keys whose values are secrets (encrypted_regex of .sops.yaml of adt/recipes, SECRETS_PATTERN
	 * of adt/make), hidden under any key
	 */
	public const SecretEnvKeys = '~password|secret|token|key~i';

	/** Shorter values are left out - a value such as "1" or "root" would hide every dump that contains it */
	public const MinLength = 8;

	private static string $sensitiveKeys = self::SensitiveKeys;

	/** @var array<string, string> */
	private static array $secretValues = [];


	/**
	 * @param array<string|int, mixed> $env typically $_ENV after loadEnv()
	 */
	public static function install(
		array $env,
		string $sensitiveKeys = self::SensitiveKeys,
		string $secretEnvKeys = self::SecretEnvKeys,
		int $minLength = self::MinLength,
	): void
	{
		self::$sensitiveKeys = $sensitiveKeys;
		self::$secretValues = array_filter(
			$env,
			static fn(mixed $value, string|int $key): bool => is_string($value) && strlen($value) >= $minLength
				&& (preg_match($secretEnvKeys, (string) $key) || preg_match($sensitiveKeys, (string) $key)),
			ARRAY_FILTER_USE_BOTH,
		);

		$secretKeys = array_map(strtolower(...), array_map(strval(...), array_keys(self::$secretValues)));
		$blueScreen = Debugger::getBlueScreen();
		$blueScreen->keysToHide = array_values(array_unique([...$blueScreen->keysToHide, ...$secretKeys]));
		Debugger::$keysToHide = array_values(array_unique([...Debugger::$keysToHide, ...$secretKeys]));

		$projectScrubber = $blueScreen->scrubber;
		$blueScreen->scrubber = static fn(string $key, mixed $value, ?string $class): bool
			=> self::isSecret($key, $value)
				|| ($projectScrubber !== null && $projectScrubber($key, $value, $class));
	}


	/**
	 * The rule of the scrubber: a sensitive name, the value of a cookie or a value containing a secret
	 * of the env
	 */
	public static function isSecret(string $key, mixed $value): bool
	{
		return (bool) preg_match(self::$sensitiveKeys, $key)
			// Every cookie, not only the ones named by $sensitiveKeys: any of them can carry a login
			// (remember-me, a token of a third party ...); the scrubber gets the key only, not the array
			|| (isset($_COOKIE[$key]) && $_COOKIE[$key] === $value)
			|| (is_string($value) && self::containsSecret($value));
	}


	/** Whether the text contains a value of a secret of the env */
	public static function containsSecret(string $text): bool
	{
		foreach (self::$secretValues as $secret) {
			if (str_contains($text, $secret)) {
				return true;
			}
		}
		return false;
	}


	/**
	 * Names of the keys of a nested array whose values are secrets (by the rule of the scrubber) -
	 * for dumps that take keysToHide only, such as the parameters of the DI container panel
	 *
	 * @param array<mixed> $data
	 * @return list<string> lower-case, as keysToHide compares them
	 */
	public static function findSecretKeys(array $data): array
	{
		$keys = [];
		foreach ($data as $key => $value) {
			if (is_array($value)) {
				array_push($keys, ...self::findSecretKeys($value));
			} elseif (self::isSecret((string) $key, $value)) {
				$keys[] = strtolower((string) $key);
			}
		}
		return array_values(array_unique($keys));
	}


	/** For tests: back to the state before install() (the settings of Tracy are not restored) */
	public static function reset(): void
	{
		self::$sensitiveKeys = self::SensitiveKeys;
		self::$secretValues = [];
	}
}
