<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInHubDriver\Tests\Unit;

use Anibalealvarezs\LinkedInHubDriver\Conversions\LinkedInOrganicMetricConvert;
use PHPUnit\Framework\TestCase;

final class LinkedInOrganicMetricConvertTest extends TestCase
{
    public function testConvertsShareStatisticsAndClampsNegativeDailyDeltas(): void
    {
        $elements = [
            [
                'timeRange' => ['start' => 1735689600000, 'end' => 1735776000000], // 2025-01-01 UTC
                'totalShareStatistics' => [
                    'impressionCount' => 1000,
                    'uniqueImpressionsCount' => 750,
                    'clickCount' => 40,
                    'likeCount' => -2, // negative delta edge case
                    'commentCount' => 5,
                    'shareCount' => 3,
                ],
            ],
        ];

        $collection = LinkedInOrganicMetricConvert::shareStatistics($elements, '123456', 'daily');
        $byName = [];
        foreach ($collection as $m) {
            $byName[$m->name] = $m;
        }

        $this->assertCount(7, $byName);
        $this->assertSame(1000, (int) $byName['impressions']->value);
        $this->assertSame(750, (int) $byName['unique_impressions']->value);
        $this->assertSame(40, (int) $byName['clicks']->value);
        $this->assertSame(0, (int) $byName['likes']->value);
        $this->assertSame(5, (int) $byName['comments']->value);
        $this->assertSame(3, (int) $byName['shares']->value);
        // total_interactions = 0 + 5 + 3 + 40 = 48
        $this->assertSame(48, (int) $byName['total_interactions']->value);
        $this->assertSame('2025-01-01', (string) $byName['impressions']->metricDate);
    }

    public function testConvertsPageStatisticsIncludingCustomButtonClicks(): void
    {
        $elements = [
            [
                'timeRange' => ['start' => 1735689600000, 'end' => 1735776000000],
                'totalPageStatistics' => [
                    'views' => [
                        'allPageViews' => ['pageViews' => 320, 'uniquePageViews' => 210],
                        'allDesktopPageViews' => ['pageViews' => 200],
                        'allMobilePageViews' => ['pageViews' => 120],
                    ],
                    'clicks' => [
                        'desktopCustomButtonClickCounts' => [
                            ['customButtonType' => 'VISIT_WEBSITE', 'clicks' => 14],
                        ],
                        'mobileCustomButtonClickCounts' => [
                            ['customButtonType' => 'VISIT_WEBSITE', 'clicks' => 9],
                        ],
                    ],
                ],
            ],
        ];

        $collection = LinkedInOrganicMetricConvert::pageStatistics($elements, '123456', 'daily');
        $byName = [];
        foreach ($collection as $m) {
            $byName[$m->name] = $m;
        }

        $this->assertSame(320, (int) $byName['page_views']->value);
        $this->assertSame(210, (int) $byName['page_views_unique']->value);
        $this->assertSame(200, (int) $byName['page_views_desktop']->value);
        $this->assertSame(120, (int) $byName['page_views_mobile']->value);
        $this->assertSame(23, (int) $byName['button_clicks']->value);
    }

    public function testConvertsFollowerGainsAndNetworkSize(): void
    {
        $gains = LinkedInOrganicMetricConvert::followerStatistics([
            [
                'timeRange' => ['start' => 1735689600000, 'end' => 1735776000000],
                'followerGains' => [
                    'organicFollowerGain' => 18,
                    'paidFollowerGain' => 4,
                ],
            ],
        ], '123456', 'daily');

        $gainMap = [];
        foreach ($gains as $m) {
            $gainMap[$m->name] = (int) $m->value;
        }
        $this->assertSame(['followers_organic_gain' => 18, 'followers_paid_gain' => 4], $gainMap);

        $net = LinkedInOrganicMetricConvert::networkSize(['firstDegreeSize' => 14250], '123456', '2025-01-01');
        $this->assertCount(1, $net);
        $this->assertSame('followers_total', $net->first()->name);
        $this->assertSame(14250, (int) $net->first()->value);
    }
}
