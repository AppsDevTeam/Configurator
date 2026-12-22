<?php

declare(strict_types=1);

// Front controller of BootstrapWebTest, run by `php -S`; the project root comes from env FIXTURE_ROOT

require __DIR__ . '/../../../vendor/autoload.php';

// PHP-FPM with clear_env = no passes the environment of the container in $_SERVER, php -S does not
$_SERVER += getenv();

$root = (string) getenv('FIXTURE_ROOT');
require $root . '/app/Bootstrap.php';

(new \FixtureApp\Bootstrap($root))->bootUI();

$logger = \Tracy\Debugger::getLogger();
// Only where Bootstrap left the mailer on (production, ERROR_EMAIL not empty)
if ($logger instanceof \ADT\ErrorLogger && $logger->mailer !== null) {
	$logger->mailer = function ($message, string $email, ?string $exceptionFile, ?string $exceptionMdFile) use ($root): void {
		file_put_contents($root . '/log/mail.txt', implode("\n", [
			(string) $message,
			$exceptionFile ? (string) file_get_contents($exceptionFile) : '',
			$exceptionMdFile ? (string) file_get_contents($exceptionMdFile) : '',
		]));
	};
}

// A page that renders without an error (in debug mode Tracy appends its bar)
if (isset($_GET['ok'])) {
	header('Content-Type: text/html; charset=utf-8');
	echo '<!DOCTYPE html><html><body>fixture-ok</body></html>';
	exit;
}

// The error page as the error presenter of an application shows it (ADT\Utils\ErrorPresenter): after Nette
// set the response to an HTML 500
if (isset($_GET['error-page'])) {
	http_response_code(500);
	header('Content-Type: text/html; charset=utf-8');
	require \Tracy\Debugger::$errorTemplate;
	exit;
}

function processRequest(string $password, string $note): never
{
	throw new \RuntimeException('fixture-exception ' . $note);
}

processRequest((string) ($_POST['password'] ?? ''), (string) ($_POST['note'] ?? ''));
