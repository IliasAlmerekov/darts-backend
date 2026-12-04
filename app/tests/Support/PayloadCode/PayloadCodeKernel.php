<?php

declare(strict_types=1);

namespace App\Tests\Support\PayloadCode;

use Override;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * The application kernel plus one route whose payload has a constraint with a
 * `payload: ['code' => ...]` override, which no production DTO has yet, and routes next to
 * the public /api/ready and /api/client-logs and the player-only Public profile that only the
 * firewall rule can deny.
 * Its cache lives apart from the application's.
 */
final class PayloadCodeKernel extends BaseKernel
{
    use MicroKernelTrait {
        configureRoutes as private configureApplicationRoutes;
        registerContainerConfiguration as private registerApplicationConfiguration;
    }
    public const string PATH = '/api/test/payload-code';
    public const string NEXT_TO_READY_PATH = '/api/ready/extra';
    public const string NEXT_TO_PUBLIC_PROFILE_PATH = '/api/player/1/profile/extra';
    public const string NEXT_TO_CLIENT_LOGS_PATH = '/api/client-logs/extra';

    #[Override]
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $this->registerApplicationConfiguration($loader);
        $loader->load(static function (ContainerBuilder $container): void {
            $container->register(PayloadCodeController::class)
                ->setAutoconfigured(true)
                ->setAutowired(true)
                ->addTag('controller.service_arguments');
            $container->register(FirewallOnlyController::class)
                ->setAutoconfigured(true)
                ->setAutowired(true)
                ->addTag('controller.service_arguments');
        });
    }

    #[Override]
    public function getCacheDir(): string
    {
        return $this->getProjectDir().'/var/cache/'.$this->environment.'_payload_code';
    }

    #[Override]
    public function getBuildDir(): string
    {
        return $this->getCacheDir();
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $this->configureApplicationRoutes($routes);
        $routes->add('test_payload_code', self::PATH)
            ->controller(PayloadCodeController::class)
            ->methods(['POST'])
            ->format('json');
        $routes->add('test_next_to_ready', self::NEXT_TO_READY_PATH)
            ->controller(FirewallOnlyController::class)
            ->methods(['GET'])
            ->format('json');
        $routes->add('test_next_to_public_profile', self::NEXT_TO_PUBLIC_PROFILE_PATH)
            ->controller(FirewallOnlyController::class)
            ->methods(['GET'])
            ->format('json');
        $routes->add('test_next_to_client_logs', self::NEXT_TO_CLIENT_LOGS_PATH)
            ->controller(FirewallOnlyController::class)
            ->methods(['POST'])
            ->format('json');
        $routes->add('test_access_control_anchor_probe', '/api/{anchorPath}/extra')
            ->controller(FirewallOnlyController::class)
            ->requirements(['anchorPath' => '.+'])
            ->methods(['GET'])
            ->format('json');
    }
}
