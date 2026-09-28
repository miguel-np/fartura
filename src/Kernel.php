<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    public function process(ContainerBuilder $container): void
    {
        if ('test' !== $this->environment) {
            return;
        }

        // Functional tests that exercise an authenticated browser session across
        // multiple HTTP requests must retain the security token between client
        // resets. Production and non-test environments keep Symfony's defaults.
        $container->getDefinition('security.token_storage')->clearTag('kernel.reset');
    }
}
