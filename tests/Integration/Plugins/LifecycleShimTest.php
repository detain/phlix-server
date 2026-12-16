<?php

declare(strict_types=1);

namespace Phlix\Tests\Integration\Plugins;

use Phlix\Plugins\Contract\LifecycleInterface as LegacyLifecycleInterface;
use Phlix\Shared\Plugin\LifecycleInterface as SharedLifecycleInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Guard for the `interface … extends …` bridge that keeps
 * `Phlix\Plugins\Contract\LifecycleInterface` (pre-0.11 FQCN) usable
 * after the contract moved to `Phlix\Shared\Plugin\LifecycleInterface`.
 */
final class LifecycleShimTest extends TestCase
{
    public function test_legacy_implementer_satisfies_shared_contract(): void
    {
        $impl = new LegacyImplementer();

        $this->assertInstanceOf(LegacyLifecycleInterface::class, $impl);
        // Legacy implementers must satisfy the shared LifecycleInterface contract.
        $this->assertInstanceOf(SharedLifecycleInterface::class, $impl);
    }
}

/**
 * Fixture: implements the LEGACY `Phlix\Plugins\Contract\LifecycleInterface`
 * — proving the `extends` bridge keeps existing plugin code working.
 */
final class LegacyImplementer implements LegacyLifecycleInterface
{
    #[\Override]
    public function onEnable(ContainerInterface $container): void
    {
    }

    #[\Override]
    public function onDisable(): void
    {
    }

    #[\Override]
    public function subscribedEvents(): array
    {
        return [];
    }
}
