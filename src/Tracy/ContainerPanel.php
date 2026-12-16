<?php

declare(strict_types=1);

namespace ADT\Tracy;

use Nette\DI\Container;
use Tracy\Debugger;

/**
 * DI container panel of the Tracy bar that does not show the secrets of the env.
 *
 * The panel of nette/di (>= 3.2.9) dumps the parameters with the keysToHide of the BlueScreen only,
 * without its scrubber, so a secret stays readable under a name that is not on the list (an `apiKey`
 * of a service, a URL with a token, the parameter `env` before SecretHiding::install() named its keys).
 * While rendering, the names of the parameters whose values are secrets (SecretHiding::isSecret())
 * are added to keysToHide for the time of the rendering. The services keep the behaviour of nette/di.
 *
 * Registered by ContainerPanelExtension in place of the panel of nette/di.
 */
class ContainerPanel extends \Nette\Bridges\DITracy\ContainerPanel
{
	public function __construct(
		private readonly Container $container,
	) {
		parent::__construct($container);
	}


	public function getPanel(): string
	{
		$blueScreen = Debugger::getBlueScreen();
		$keysToHide = $blueScreen->keysToHide;
		$blueScreen->keysToHide = array_values(array_unique([
			...$keysToHide,
			...SecretHiding::findSecretKeys($this->container->getParameters()),
		]));
		try {
			return parent::getPanel();
		} finally {
			$blueScreen->keysToHide = $keysToHide;
		}
	}
}
