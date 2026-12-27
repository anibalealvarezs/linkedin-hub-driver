<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInHubDriver\Tests\Unit;

use Anibalealvarezs\LinkedInApi\LinkedInApi;
use Anibalealvarezs\LinkedInHubDriver\Auth\LinkedInAuthProvider;
use Anibalealvarezs\LinkedInHubDriver\Drivers\LinkedInOrganicDriver;
use DateTime;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class LinkedInOrganicDriverSyncTest extends TestCase
{
    public function testSyncEntitiesAndMetricsInvokeDataProcessorWithExplicitEntityTypes(): void
    {
        $mock = new MockHandler([
            // 1. syncEntities -> getOrganizationPosts
            new Response(200, [], json_encode([
                'elements' => [
                    [
                        'id' => 'urn:li:share:501',
                        'publishedAt' => 1735689600000,
                        'commentary' => 'Launch post',
                    ],
                ],
            ])),
            // 2. sync -> getOrganizationShareStatistics (daily)
            new Response(200, [], json_encode([
                'elements' => [
                    [
                        'timeRange' => ['start' => 1735689600000, 'end' => 1735776000000],
                        'totalShareStatistics' => [
                            'impressionCount' => 500,
                            'uniqueImpressionsCount' => 400,
                            'clickCount' => 25,
                            'likeCount' => 10,
                            'commentCount' => 2,
                            'shareCount' => 1,
                        ],
                    ],
                ],
            ])),
            // 3. sync -> getOrganizationPageStatistics (daily)
            new Response(200, [], json_encode([
                'elements' => [
                    [
                        'timeRange' => ['start' => 1735689600000, 'end' => 1735776000000],
                        'totalPageStatistics' => [
                            'views' => [
                                'allPageViews' => ['pageViews' => 100, 'uniquePageViews' => 80],
                                'allDesktopPageViews' => ['pageViews' => 60],
                                'allMobilePageViews' => ['pageViews' => 40],
                            ],
                            'clicks' => [],
                        ],
                    ],
                ],
            ])),
            // 4. sync -> getOrganizationFollowerStatistics (daily)
            new Response(200, [], json_encode([
                'elements' => [
                    [
                        'timeRange' => ['start' => 1735689600000, 'end' => 1735776000000],
                        'followerGains' => [
                            'organicFollowerGain' => 7,
                            'paidFollowerGain' => 0,
                        ],
                    ],
                ],
            ])),
            // 5. sync -> getOrganizationNetworkSize
            new Response(200, [], json_encode([
                'firstDegreeSize' => 4200,
            ])),
            // 6. sync -> getOrganizationPosts (for post lifetime stats)
            new Response(200, [], json_encode([
                'elements' => [
                    [
                        'id' => 'urn:li:share:501',
                        'publishedAt' => 1735689600000,
                        'commentary' => 'Launch post',
                    ],
                ],
            ])),
            // 7. sync -> getOrganizationShareStatisticsBatched (lifetime per-post)
            new Response(200, [], json_encode([
                'elements' => [
                    [
                        'share' => 'urn:li:share:501',
                        'totalShareStatistics' => [
                            'impressionCount' => 500,
                            'uniqueImpressionsCount' => 400,
                            'clickCount' => 25,
                            'likeCount' => 10,
                            'commentCount' => 2,
                            'shareCount' => 1,
                        ],
                    ],
                ],
            ])),
        ]);

        $guzzle = new GuzzleClient(['handler' => HandlerStack::create($mock)]);
        $api = new LinkedInApi(accessToken: 'test-token', guzzleClient: $guzzle);
        $auth = new LinkedInAuthProvider(['access_token' => 'test-token']);
        $driver = new LinkedInOrganicDriver($auth, null, $api);

        $invocations = [];
        $driver->setDataProcessor(static function ($collection, string $entityType) use (&$invocations): void {
            $invocations[] = ['type' => $entityType, 'count' => $collection->count()];
        });

        $config = [
            'pages' => [
                ['id' => '123456', 'name' => 'Acme Corp', 'enabled' => true],
            ],
        ];

        $entityResult = $driver->syncEntities($config);
        $this->assertSame(['organizations' => 1, 'posts' => 1], $entityResult);

        $start = new DateTime('-5 days');
        $end = new DateTime('today');
        $response = $driver->sync($start, $end, $config);
        $payload = json_decode((string) $response->getContent(), true);

        $this->assertSame('success', $payload['status']);
        $this->assertSame(1, $payload['pages_synced']);
        // 7 share + 5 page + 2 follower + 1 networkSize + 7 post lifetime = 22 metrics
        $this->assertSame(22, $payload['metrics_synced']);

        $types = array_column($invocations, 'type');
        $this->assertContains('channeled_account', $types);
        $this->assertContains('page', $types);
        $this->assertContains('post', $types);
        $this->assertContains('metric', $types);
    }

    public function testRespectsShouldContinueCancellationHook(): void
    {
        $api = new LinkedInApi(accessToken: 'test-token');
        $auth = new LinkedInAuthProvider(['access_token' => 'test-token']);
        $driver = new LinkedInOrganicDriver($auth, null, $api);

        $response = $driver->sync(
            new DateTime('-3 days'),
            new DateTime('today'),
            ['pages' => [['id' => '123456', 'enabled' => true]]],
            static fn (): bool => false
        );

        $payload = json_decode((string) $response->getContent(), true);
        $this->assertSame('success', $payload['status']);
        $this->assertSame(0, $payload['pages_synced']);
        $this->assertSame(0, $payload['metrics_synced']);
    }
}
