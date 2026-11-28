<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Switchyard\Kit\Navigation\NavigationProviderInterface;
use Switchyard\Kit\Navigation\NavItem;
use Switchyard\Kit\Navigation\NavSection;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Fluxx's side menu in the Switchyard shell; the administration entries need FLUXX_ADMIN (ROLE_ADMIN or ROLE_SWITCHYARD_ADMIN).
 */
final readonly class FluxxNavigation implements NavigationProviderInterface
{
    public function __construct(private ?AuthorizationCheckerInterface $authorization = null)
    {
    }

    public function product(): string
    {
        return 'fluxx';
    }

    public function sections(): array
    {
        $admin = null !== $this->authorization && $this->authorization->isGranted('FLUXX_ADMIN');

        return [
            new NavSection([
                self::item('workflows', 'fluxx_workflow_index', 'workflows', 'fluxx_workflow'),
                self::item('runs', 'fluxx_run_index', 'list', 'fluxx_run_index'),
                self::item('active_runs', 'fluxx_run_active', 'play-circle', 'fluxx_run_active'),
                self::item('statistics', 'fluxx_statistics_index', 'chart', 'fluxx_statistics'),
            ]),
            new NavSection([
                self::item('runtime', 'fluxx_runtime_index', 'cpu', 'fluxx_runtime', $admin),
                self::item('health', 'fluxx_system_health', 'pulse', 'fluxx_system_health', $admin),
                self::item('users', 'fluxx_user_index', 'users', 'fluxx_user', $admin),
                self::item('configuration', 'fluxx_configuration_index', 'sliders', 'fluxx_configuration', $admin),
            ]),
        ];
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
