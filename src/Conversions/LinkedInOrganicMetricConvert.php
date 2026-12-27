<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInHubDriver\Conversions;

use Anibalealvarezs\ApiDriverCore\Conversions\UniversalMetricConverter;
use Carbon\Carbon;
use Doctrine\Common\Collections\ArrayCollection;
use Psr\Log\LoggerInterface;

/**
 * Standardizes LinkedIn Organic API analytics responses into APIs Hub UniversalMetric collections.
 */
final class LinkedInOrganicMetricConvert
{
    /**
     * Convert `organizationalEntityShareStatistics` elements (both daily org-level and lifetime per-post).
     *
     * @param list<array<string, mixed>> $elements
     */
    public static function shareStatistics(
        array $elements,
        string $pagePlatformId,
        string $period = 'daily',
        ?LoggerInterface $logger = null,
        object|string|null $page = null,
        object|string|null $post = null,
        object|string|null $channeledAccount = null,
        object|string|null $account = null,
        ?string $snapshotDate = null,
    ): ArrayCollection {
        $collection = new ArrayCollection();
        $rows = [];

        foreach ($elements as $el) {
            if (!is_array($el)) {
                continue;
            }

            $stats = $el['totalShareStatistics'] ?? [];
            if (!is_array($stats) || $stats === []) {
                continue;
            }

            $date = self::resolveElementDate($el, $period, $snapshotDate);
            $postUrn = (string) ($el['share'] ?? $el['ugcPost'] ?? '');
            $platformId = $postUrn !== '' ? $postUrn : $pagePlatformId;

            $impressions = max(0, (int) ($stats['impressionCount'] ?? 0));
            $uniqueImpressions = max(0, (int) ($stats['uniqueImpressionsCount'] ?? 0));
            $clicks = max(0, (int) ($stats['clickCount'] ?? 0));

            // LinkedIn can occasionally return negative daily like/comment deltas on unlikes/deletes; clamp to >= 0.
            $likes = max(0, (int) ($stats['likeCount'] ?? 0));
            $comments = max(0, (int) ($stats['commentCount'] ?? 0));
            $shares = max(0, (int) ($stats['shareCount'] ?? 0));
            $totalInteractions = $likes + $comments + $shares + $clicks;

            $rows[] = [
                'date' => $date,
                'platform_id' => $platformId,
                'impressions' => $impressions,
                'unique_impressions' => $uniqueImpressions,
                'clicks' => $clicks,
                'likes' => $likes,
                'comments' => $comments,
                'shares' => $shares,
                'total_interactions' => $totalInteractions,
            ];
        }

        if ($rows === []) {
            return $collection;
        }

        $context = self::buildContext($page, $post, $channeledAccount, $account);

        return UniversalMetricConverter::convert($rows, [
            'channel' => 'linkedin_organic',
            'period' => $period,
            'platform_id_field' => 'platform_id',
            'fallback_platform_id' => $pagePlatformId,
            'date_field' => 'date',
            'metrics' => [
                'impressions' => 'impressions',
                'unique_impressions' => 'unique_impressions',
                'clicks' => 'clicks',
                'likes' => 'likes',
                'comments' => 'comments',
                'shares' => 'shares',
                'total_interactions' => 'total_interactions',
            ],
            'context' => $context,
        ], $logger);
    }

    /**
     * Convert `organizationPageStatistics` elements (daily page views & custom button clicks).
     *
     * @param list<array<string, mixed>> $elements
     */
    public static function pageStatistics(
        array $elements,
        string $pagePlatformId,
        string $period = 'daily',
        ?LoggerInterface $logger = null,
        object|string|null $page = null,
        object|string|null $channeledAccount = null,
        object|string|null $account = null,
    ): ArrayCollection {
        $collection = new ArrayCollection();
        $rows = [];

        foreach ($elements as $el) {
            if (!is_array($el)) {
                continue;
            }

            $stats = $el['totalPageStatistics'] ?? [];
            if (!is_array($stats) || $stats === []) {
                continue;
            }

            $date = self::resolveElementDate($el, $period);
            $views = is_array($stats['views'] ?? null) ? $stats['views'] : [];
            $clicks = is_array($stats['clicks'] ?? null) ? $stats['clicks'] : [];

            $allViews = is_array($views['allPageViews'] ?? null) ? $views['allPageViews'] : [];
            $desktopViews = is_array($views['allDesktopPageViews'] ?? null) ? $views['allDesktopPageViews'] : [];
            $mobileViews = is_array($views['allMobilePageViews'] ?? null) ? $views['allMobilePageViews'] : [];

            $buttonClicks = self::sumCustomButtonClicks($clicks);

            $rows[] = [
                'date' => $date,
                'platform_id' => $pagePlatformId,
                'page_views' => max(0, (int) ($allViews['pageViews'] ?? 0)),
                'page_views_unique' => max(0, (int) ($allViews['uniquePageViews'] ?? 0)),
                'page_views_desktop' => max(0, (int) ($desktopViews['pageViews'] ?? 0)),
                'page_views_mobile' => max(0, (int) ($mobileViews['pageViews'] ?? 0)),
                'button_clicks' => $buttonClicks,
            ];
        }

        if ($rows === []) {
            return $collection;
        }

        $context = self::buildContext($page, null, $channeledAccount, $account);

        return UniversalMetricConverter::convert($rows, [
            'channel' => 'linkedin_organic',
            'period' => $period,
            'platform_id_field' => 'platform_id',
            'fallback_platform_id' => $pagePlatformId,
            'date_field' => 'date',
            'metrics' => [
                'page_views' => 'page_views',
                'page_views_unique' => 'page_views_unique',
                'page_views_desktop' => 'page_views_desktop',
                'page_views_mobile' => 'page_views_mobile',
                'button_clicks' => 'button_clicks',
            ],
            'context' => $context,
        ], $logger);
    }

    /**
     * Convert `organizationalEntityFollowerStatistics` time-bound elements (daily organic & paid follower gains).
     *
     * @param list<array<string, mixed>> $elements
     */
    public static function followerStatistics(
        array $elements,
        string $pagePlatformId,
        string $period = 'daily',
        ?LoggerInterface $logger = null,
        object|string|null $page = null,
        object|string|null $channeledAccount = null,
        object|string|null $account = null,
    ): ArrayCollection {
        $collection = new ArrayCollection();
        $rows = [];

        foreach ($elements as $el) {
            if (!is_array($el)) {
                continue;
            }

            $gains = $el['followerGains'] ?? [];
            if (!is_array($gains) || $gains === []) {
                continue;
            }

            $date = self::resolveElementDate($el, $period);

            $rows[] = [
                'date' => $date,
                'platform_id' => $pagePlatformId,
                'followers_organic_gain' => max(0, (int) ($gains['organicFollowerGain'] ?? 0)),
                'followers_paid_gain' => max(0, (int) ($gains['paidFollowerGain'] ?? 0)),
            ];
        }

        if ($rows === []) {
            return $collection;
        }

        $context = self::buildContext($page, null, $channeledAccount, $account);

        return UniversalMetricConverter::convert($rows, [
            'channel' => 'linkedin_organic',
            'period' => $period,
            'platform_id_field' => 'platform_id',
            'fallback_platform_id' => $pagePlatformId,
            'date_field' => 'date',
            'metrics' => [
                'followers_organic_gain' => 'followers_organic_gain',
                'followers_paid_gain' => 'followers_paid_gain',
            ],
            'context' => $context,
        ], $logger);
    }

    /**
     * Convert `networkSizes` response into a `followers_total` daily snapshot metric.
     *
     * @param array<string, mixed> $response
     */
    public static function networkSize(
        array $response,
        string $pagePlatformId,
        ?string $snapshotDate = null,
        ?LoggerInterface $logger = null,
        object|string|null $page = null,
        object|string|null $channeledAccount = null,
        object|string|null $account = null,
    ): ArrayCollection {
        if (!isset($response['firstDegreeSize'])) {
            return new ArrayCollection();
        }

        $date = $snapshotDate ?? Carbon::now('UTC')->toDateString();
        $context = self::buildContext($page, null, $channeledAccount, $account);

        return UniversalMetricConverter::convert([
            [
                'date' => $date,
                'platform_id' => $pagePlatformId,
                'followers_total' => max(0, (int) $response['firstDegreeSize']),
            ],
        ], [
            'channel' => 'linkedin_organic',
            'period' => 'daily',
            'platform_id_field' => 'platform_id',
            'fallback_platform_id' => $pagePlatformId,
            'date_field' => 'date',
            'metrics' => [
                'followers_total' => 'followers_total',
            ],
            'context' => $context,
        ], $logger);
    }

    /**
     * Sum all custom button click counts across desktop and mobile arrays.
     *
     * @param array<string, mixed> $clicks
     */
    private static function sumCustomButtonClicks(array $clicks): int
    {
        $total = 0;

        foreach (['desktopCustomButtonClickCounts', 'mobileCustomButtonClickCounts'] as $bucketKey) {
            $bucket = $clicks[$bucketKey] ?? [];
            if (!is_array($bucket)) {
                continue;
            }
            foreach ($bucket as $item) {
                if (is_array($item) && isset($item['clicks'])) {
                    $total += max(0, (int) $item['clicks']);
                }
            }
        }

        return $total;
    }

    /**
     * @param array<string, mixed> $element
     */
    private static function resolveElementDate(array $element, string $period, ?string $fallbackDate = null): string
    {
        $startMs = $element['timeRange']['start'] ?? null;
        if (is_numeric($startMs)) {
            return Carbon::createFromTimestampMs((int) $startMs, 'UTC')->toDateString();
        }

        if ($fallbackDate !== null && $fallbackDate !== '') {
            return $fallbackDate;
        }

        return Carbon::now('UTC')->toDateString();
    }

    /**
     * @return array<string, mixed>
     */
    private static function buildContext(
        object|string|null $page,
        object|string|null $post,
        object|string|null $channeledAccount,
        object|string|null $account,
    ): array {
        $channeledAccountId = is_object($channeledAccount) && method_exists($channeledAccount, 'getId')
            ? $channeledAccount->getId()
            : (string) $channeledAccount;

        return UniversalMetricConverter::getUniversalContext([
            'page' => $page,
            'post' => $post,
            'account' => $account,
            'channeledAccount' => $channeledAccount,
            'channeledAccountId' => $channeledAccountId,
        ]);
    }
}
