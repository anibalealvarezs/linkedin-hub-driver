<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInHubDriver\Tests\Unit;

use Anibalealvarezs\ApiDriverCore\Enums\FunnelRole;
use Anibalealvarezs\ApiDriverCore\Enums\FunnelStage;
use Anibalealvarezs\LinkedInHubDriver\Drivers\LinkedInOrganicDriver;
use PHPUnit\Framework\TestCase;

final class LinkedInOrganicFunnelCapabilityTest extends TestCase
{
    public function testDeclaresOrganicSocialFunnelRoleAndStageSignals(): void
    {
        $roles = LinkedInOrganicDriver::getFunnelRoles();
        $this->assertSame([FunnelRole::ORGANIC_SOCIAL], $roles);

        $signals = LinkedInOrganicDriver::getFunnelStageSignals();
        $this->assertArrayHasKey(FunnelStage::TOFU->value, $signals);
        $this->assertArrayHasKey(FunnelStage::MOFU->value, $signals);
        $this->assertArrayHasKey(FunnelStage::RETENTION->value, $signals);
        $this->assertArrayNotHasKey(FunnelStage::BOFU->value, $signals);

        $this->assertContains('impressions', $signals[FunnelStage::TOFU->value]['metrics']);
        $this->assertContains('clicks', $signals[FunnelStage::MOFU->value]['metrics']);
        $this->assertContains('followers_organic_gain', $signals[FunnelStage::RETENTION->value]['metrics']);

        $this->assertFalse(LinkedInOrganicDriver::supportsObjectiveSplitting());

        $identity = LinkedInOrganicDriver::getIdentityBridgeCapabilities();
        $this->assertFalse($identity['participates_in_journeys']);
        $this->assertSame('none', $identity['role']);
    }
}
