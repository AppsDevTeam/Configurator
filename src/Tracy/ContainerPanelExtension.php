<?php

declare(strict_types=1);

namespace ADT\Tracy;

use Nette\DI\CompilerExtension;
use Nette\DI\Definitions\Statement;
use Nette\DI\Extensions\DIExtension;
use Nette\PhpGenerator\ClassType;
use Tracy\Bar;

/**
 * Puts ADT\Tracy\ContainerPanel (does not show the secrets of the env) into the Tracy bar in place of
 * the DI container panel of nette/di. ADT\Configurator registers it for every project.
 *
 * DIExtension is final and adds its panel in afterCompile() when its option `debugger` allows it, so the
 * option is switched off before and the same decision (debug mode, `di: debugger` of the project,
 * otherwise a Tracy bar in the container) adds this panel instead.
 */
final class ContainerPanelExtension extends CompilerExtension
{
	private ?bool $debugger = null;

	private bool $replace = false;

	private float $time;


	public function __construct()
	{
		$this->time = microtime(true);
	}


	public function beforeCompile(): void
	{
		$di = current($this->compiler->getExtensions(DIExtension::class));
		$config = $di !== false ? $di->getConfig() : null;
		if (!is_object($config) || !property_exists($config, 'debugger')) {
			// nette/di without the option: its panel stays
			return;
		}
		$this->debugger = $config->debugger;
		$config->debugger = false;
		$this->replace = true;
	}


	public function afterCompile(ClassType $class): void
	{
		$builder = $this->getContainerBuilder();
		if (
			!$this->replace
			|| empty($builder->parameters['debugMode'])
			|| !($this->debugger ?? $builder->getByType(Bar::class))
		) {
			return;
		}

		// the tab shows the time of the compilation like the panel of nette/di
		ContainerPanel::$compilationTime = $this->time;
		$this->initialization->addBody($builder->formatPhp('?;', [
			new Statement('@Tracy\Bar::addPanel', [new Statement(ContainerPanel::class)]),
		]));
	}
}
