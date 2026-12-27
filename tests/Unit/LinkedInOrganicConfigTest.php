<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInHubDriver\Tests\Unit;

use Anibalealvarezs\LinkedInHubDriver\Drivers\LinkedInOrganicDriver;
use PHPUnit\Framework\TestCase;

final class LinkedInOrganicConfigTest extends TestCase
{
    public function testUpdateConfigurationSupportsNestedAndFlatPayloadsAndPreservesTokens(): void
    {
        $driver = new LinkedInOrganicDriver();

        $currentNested = [
            'channels' => [
                'linkedin_organic' => [
                    'enabled' => false,
                    'access_token' => 'keep-me-secret',
                    'refresh_token' => 'keep-my-refresh',
                    'accounts' => ['acct_1' => ['access_token' => 'tok_1']],
                ],
            ],
        ];

        $updatedNested = $driver->updateConfiguration([
            'channels' => [
                'linkedin_organic' => [
                    'enabled' => true,
                    'assets' => [
                        'pages' => [
                            ['id' => '123456', 'name' => 'Acme', 'enabled' => true],
                        ],
                    ],
                ],
            ],
        ], $currentNested);

        $channelCfg = $updatedNested['channels']['linkedin_organic'];
        $this->assertTrue($channelCfg['enabled']);
        $this->assertSame('keep-me-secret', $channelCfg['access_token']);
        $this->assertSame('keep-my-refresh', $channelCfg['refresh_token']);
        $this->assertArrayHasKey('acct_1', $channelCfg['accounts']);
        $this->assertCount(1, $channelCfg['pages']);
        $this->assertArrayNotHasKey('assets', $channelCfg);

        // Flat structure support
        $updatedFlat = $driver->updateConfiguration(
            ['enabled' => true, 'assets' => ['pages' => [['id' => '999', 'enabled' => true]]]],
            ['enabled' => false, 'access_token' => 'flat-token']
        );
        $this->assertTrue($updatedFlat['enabled']);
        $this->assertSame('flat-token', $updatedFlat['access_token']);
        $this->assertSame('999', $updatedFlat['pages'][0]['id']);
    }

    public function testCanonicalMetricDictionaryIsStrictlyOneToOne(): void
    {
        $dict = LinkedInOrganicDriver::getCanonicalMetricDictionary();

        $this->assertNotEmpty($dict);
        foreach ($dict as $canonical => $rawList) {
            $this->assertCount(
                1,
                $rawList,
                "Canonical metric '{$canonical}' must map 1:1 to a single raw metric to prevent double-counting."
            );
        }

        $this->assertSame(['impressions'], $dict['impressions']);
        $this->assertSame(['unique_impressions'], $dict['reach']);
        $this->assertSame(['clicks'], $dict['clicks']);
        $this->assertSame(['followers_organic_gain'], $dict['followers_organic_gain']);
    }

    public function testInstanceRulesAndMaxWorkers(): void
    {
        $this->assertSame(['entities_sync' => true, 'metrics_sync' => true], LinkedInOrganicDriver::getInstanceRules());
        $this->assertSame(1, LinkedInOrganicDriver::getDefaultMaxWorkers());
    }
}
