<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Switchyard\Kit\Navigation\NavigationProviderInterface;
use Switchyard\Kit\Navigation\NavItem;
use Switchyard\Kit\Navigation\NavSection;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Fluxx's side menu in the Switchyard shell; the administration entries need FLUXX_ADMIN (ROLE_ADMIN or ROLE_SWITCHYARD_ADMIN).
 */
final readonly class FluxxNavigation implements NavigationProviderInterface
{
    /**
     * @param iterable<object> $products the installed Switchyard products
     */
    public function __construct(
        private ?AuthorizationCheckerInterface $authorization = null,
        private bool $suiteUsers = false,
        private ?UrlGeneratorInterface $urls = null,
        private iterable $products = [],
    ) {
    }

    public function product(): string
    {
        return 'fluxx';
    }

    public function sections(): array
    {
        $admin = null !== $this->authorization && $this->authorization->isGranted('FLUXX_ADMIN');
        // The suite's user pages exist when the host imports switchyard-kit's routes (type: switchyard). With
        // several products they belong to the suite's own app and the suite bar's user menu, so Fluxx's menu
        // shows them only when Fluxx is the one product.
        $suitePages = $this->suiteUsers && $this->alone() && $this->routeExists('switchyard_users');
        $suiteAdmin = $suitePages && null !== $this->authorization && $this->authorization->isGranted('ROLE_SWITCHYARD_ADMIN');

        return [
            new NavSection([
                self::item('home', 'fluxx_home', 'grid', 'fluxx_home'),
                self::item('workflows', 'fluxx_workflow_index', 'workflows', 'fluxx_workflow'),
                self::item('runs', 'fluxx_run_index', 'list', 'fluxx_run_index'),
                self::item('active_runs', 'fluxx_run_active', 'play-circle', 'fluxx_run_active'),
                self::item('statistics', 'fluxx_statistics_index', 'chart', 'fluxx_statistics'),
            ]),
            new NavSection([
                self::item('runtime', 'fluxx_runtime_index', 'cpu', 'fluxx_runtime', $admin),
                self::item('health', 'fluxx_system_health', 'pulse', 'fluxx_system_health', $admin),
                self::item('users', 'switchyard_users', 'users', 'switchyard_user', $suiteAdmin),
                self::item('configuration', 'fluxx_configuration_index', 'sliders', 'fluxx_configuration', $admin),
            ]),
        ];
    }

    private function alone(): bool
    {
        $count = 0;

        foreach ($this->products as $product) {
            if (++$count > 1) {
                return false;
            }
        }

        return true;
    }

    private function routeExists(string $route): bool
    {
        if (null === $this->urls) {
            return false;
        }

        try {
            $this->urls->generate($route);
        } catch (RouteNotFoundException) {
            return false;
        }

        return true;
    }

    private static function item(string $label, string $route, string $icon, string $prefix, bool $visible = true): NavItem
    {
        return new NavItem(
            'navigation.'.$label,
            $route,
            icon: $icon,
            domain: 'fluxx',
            active: static fn (string $current): bool => str_starts_with($current, $prefix),
            visible: $visible,
        );
    }
}
