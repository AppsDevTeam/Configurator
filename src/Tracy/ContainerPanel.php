<?php

declare(strict_types=1);

namespace ADT\Tracy;

use Nette\DI\Container;
use Tracy\Debugger;

/**
 * DI container panel of the Tracy bar that does not show the secrets of the env.
 *
 * The panel of nette/di (>= 3.2.9) dumps the parameters and the created services with the keysToHide of
 * the BlueScreen only, without its scrubber, so a secret stays readable under a name that is not on the
 * list (a URL with a token, a `$token` property of an API client). For the time of the rendering, the
 * names of the parameters and of the properties of the created services whose values are secrets
 * (SecretHiding::isSecret()) are added to keysToHide. Every key of such a name is then hidden in the
 * panel, not only the one with the secret - on the safe side, at the cost of some information.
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
		$secretKeys = SecretHiding::findSecretKeys($this->container->getParameters());
		foreach ($this->container->getServiceDescriptors() as $service) {
			if ($service->instance !== null) {
				// the panel dumps services 5 levels deep
				array_push($secretKeys, ...SecretHiding::findSecretKeys($service->instance, 5));
			}
		}
		$blueScreen->keysToHide = array_values(array_unique([...$keysToHide, ...$secretKeys]));
		try {
			return parent::getPanel();
		} finally {
			$blueScreen->keysToHide = $keysToHide;
		}
	}
}
