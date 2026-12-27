<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInHubDriver\Drivers;

use Anibalealvarezs\ApiDriverCore\Classes\AggregationProfileTemplates;
use Anibalealvarezs\ApiDriverCore\Classes\MetricProfileTemplates;
use Anibalealvarezs\ApiDriverCore\Enums\FunnelRole;
use Anibalealvarezs\ApiDriverCore\Enums\FunnelStage;
use Anibalealvarezs\ApiDriverCore\Interfaces\AggregationProfileProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\AuthProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\CanonicalMetricDictionaryProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\ChanneledAccountableInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\FunnelCapabilityProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\MetricProfileProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\PageableInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\SeederInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\SyncDriverInterface;
use Anibalealvarezs\ApiDriverCore\Services\ConfigSchemaRegistryService;
use Anibalealvarezs\ApiDriverCore\Traits\SyncDriverTrait;
use Anibalealvarezs\ApiSkeleton\Classes\Exceptions\PermanentAuthenticationException;
use Anibalealvarezs\LinkedInApi\LinkedInApi;
use Anibalealvarezs\LinkedInApi\Support\LinkedInErrorClassifier;
use Anibalealvarezs\LinkedInApi\Support\LinkedInQueryBuilder;
use Anibalealvarezs\LinkedInHubDriver\Auth\LinkedInAuthProvider;
use Anibalealvarezs\LinkedInHubDriver\Conversions\LinkedInOrganicEntityConvert;
use Anibalealvarezs\LinkedInHubDriver\Conversions\LinkedInOrganicMetricConvert;
use Carbon\Carbon;
use DateTime;
use Exception;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

class LinkedInOrganicDriver implements
    SyncDriverInterface,
    PageableInterface,
    ChanneledAccountableInterface,
    MetricProfileProviderInterface,
    AggregationProfileProviderInterface,
    CanonicalMetricDictionaryProviderInterface,
    FunnelCapabilityProviderInterface
{
    use SyncDriverTrait;

    private const int DEFAULT_MAX_WORKERS = 1;
    private const int MAX_LOOKBACK_DAYS = 365;
    private const int DATE_CHUNK_DAYS = 30;

    private ?AuthProviderInterface $authProvider = null;
    private ?LoggerInterface $logger = null;
    private ?LinkedInApi $apiInstance = null;
    /** @var callable|null */
    private $dataProcessor = null;

    public function __construct(
        ?AuthProviderInterface $authProvider = null,
        ?LoggerInterface $logger = null,
        ?LinkedInApi $api = null,
    ) {
        $this->authProvider = $authProvider;
        $this->logger = $logger;
        $this->apiInstance = $api;
    }

    public function setApi(?LinkedInApi $api): void
    {
        $this->apiInstance = $api;
    }

    public function setDataProcessor(callable $processor): void
    {
        $this->dataProcessor = $processor;
    }

    public function setAuthProvider(AuthProviderInterface $provider): void
    {
        $this->authProvider = $provider;
    }

    public function getAuthProvider(): ?AuthProviderInterface
    {
        return $this->authProvider;
    }

    public function getChannel(): string
    {
        return 'linkedin_organic';
    }

    public static function getCommonConfigKey(): ?string
    {
        return 'linkedin';
    }

    public static function getProviderName(): string
    {
        return 'linkedin';
    }

    public static function getProviderLabel(): string
    {
        return 'LinkedIn';
    }

    public static function getChannelLabel(): string
    {
        return 'LinkedIn Organic';
    }

    public static function getChannelIcon(): string
    {
        return 'in';
    }

    public static function getDefaultMaxWorkers(): int
    {
        return self::DEFAULT_MAX_WORKERS;
    }

    public static function getInstanceRules(): array
    {
        return [
            'entities_sync' => true,
            'metrics_sync' => true,
        ];
    }

    public static function getPublicResources(): array
    {
        return ['metrics' => 'linkedin_organic_metrics'];
    }

    public static function getRoutes(): array
    {
        return [];
    }

    public static function getEntityPaths(): array
    {
        return [];
    }

    public static function storeCredentials(array $credentials): void
    {
        $provider = new LinkedInAuthProvider();
        $provider->updateCredentials($credentials);
    }

    public static function getAssetPatterns(): array
    {
        return [
            'linkedin_page' => [
                'prefix' => 'li:page',
                'hostnames' => ['linkedin.com'],
                'url_id_regex' => '/linkedin\.com\/company\/([^\/\?]+)/i',
            ],
        ];
    }

    public static function getPageTypes(): array
    {
        return [
            'linkedin_page' => 'LinkedIn Page',
        ];
    }

    public static function getAccountTypes(): array
    {
        return [
            'linkedin_page' => 'LinkedIn Page',
        ];
    }

    public static function getPlatformEntityIdField(): string
    {
        return 'organization_id';
    }

    // --- PageableInterface ---

    public static function getPagePlatformId(array $asset, ?string $key = null): string
    {
        $raw = (string) ($asset['id'] ?? $asset['organization_id'] ?? $asset['urn'] ?? $key ?? '');
        return LinkedInQueryBuilder::extractNumericId($raw);
    }

    public static function getPageCanonicalId(array $asset, ?string $key = null): string
    {
        return 'li:page:' . self::getPagePlatformId($asset, $key);
    }

    public static function getPageHostname(array $asset, ?string $key = null): string
    {
        return 'linkedin.com';
    }

    public static function getPageTitle(array $asset, ?string $key = null): string
    {
        $id = self::getPagePlatformId($asset, $key);
        return (string) ($asset['name'] ?? $asset['localizedName'] ?? $asset['vanity_name'] ?? "LinkedIn Page {$id}");
    }

    public static function getPageUrl(array $asset, ?string $key = null): string
    {
        if (!empty($asset['url'])) {
            return (string) $asset['url'];
        }
        $vanity = (string) ($asset['vanity_name'] ?? $asset['vanityName'] ?? '');
        $id = self::getPagePlatformId($asset, $key);

        return $vanity !== ''
            ? "https://www.linkedin.com/company/{$vanity}/"
            : "https://www.linkedin.com/company/{$id}/";
    }

    public static function getPageData(array $asset, ?string $key = null): array
    {
        $id = self::getPagePlatformId($asset, $key);
        return [
            'id' => $id,
            'urn' => LinkedInQueryBuilder::normalizeOrganizationUrn($id !== '' ? $id : '0'),
            'name' => self::getPageTitle($asset, $key),
            'vanity_name' => (string) ($asset['vanity_name'] ?? $asset['vanityName'] ?? ''),
            'type' => 'linkedin_page',
        ];
    }

    // --- ChanneledAccountableInterface ---

    public static function getChanneledAccountPlatformId(array $asset, ?string $key = null): string
    {
        return self::getPagePlatformId($asset, $key);
    }

    public static function getChanneledAccountPlatformCreatedAt(array $asset, ?string $key = null): string
    {
        return (string) ($asset['created_at'] ?? Carbon::now('UTC')->toIso8601String());
    }

    public static function getChanneledAccountName(array $asset, ?string $key = null): string
    {
        return self::getPageTitle($asset, $key);
    }

    public static function getChanneledAccountType(): string
    {
        return 'linkedin_page';
    }

    public static function getChanneledAccountData(array $asset, ?string $key = null): array
    {
        return self::getPageData($asset, $key);
    }

    // --- Metric & Aggregation Profiles ---

    public static function getMetricProfiles(): array
    {
        return [
            MetricProfileTemplates::pageTotals(
                channel: 'linkedin_organic',
                key: 'linkedin_organic_page',
                label: 'LinkedIn Organic Page'
            ),
            MetricProfileTemplates::pagePostBreakdown(
                channel: 'linkedin_organic',
                key: 'linkedin_organic_post',
                label: 'LinkedIn Organic Post'
            ),
        ];
    }

    public static function getEntityMetricDefinitions(): array
    {
        return [
            'posts.records' => [
                'version' => 1,
                'producer' => 'catalog_entity@1',
                'entity_type' => 'posts',
                'measure' => 'post_count',
                'label' => 'Published posts',
                'unit' => 'posts',
                'reducer' => 'count_distinct',
                'query' => [
                    'temporal_grains' => ['daily', 'monthly', 'lifetime'],
                    'breakdowns' => ['page', 'media_type'],
                    'dimensions' => ['page', 'media_type'],
                    'filters' => [],
                ],
            ],
        ];
    }

    public static function getAggregationProfiles(): array
    {
        return [
            AggregationProfileTemplates::organicPageFlowProfile(
                channel: 'linkedin_organic',
                key: 'linkedin_organic_page_flow',
                label: 'LinkedIn Organic Page Flow',
                overrides: [
                    'asset_type' => 'page',
                    'group_patterns' => [
                        ['page', 'page_id', 'page_title'],
                        ['daily'],
                    ],
                    'filter_contract' => [
                        'channel' => ['eq'],
                        'account_type' => ['eq'],
                        'channeledAccount' => ['eq', 'in'],
                        'page_platform_id' => ['eq', 'in'],
                        'metricDate' => ['between', '>=', '<='],
                    ],
                    'reducer_strategies' => [
                        '*' => 'sum',
                        'followers_total' => 'latest_snapshot',
                    ],
                    'metric_definitions' => self::getEntityMetricDefinitions(),
                ]
            ),
            AggregationProfileTemplates::organicPostMixedProfile(
                channel: 'linkedin_organic',
                key: 'linkedin_organic_post_snapshot',
                label: 'LinkedIn Organic Post Snapshot',
                overrides: [
                    'asset_type' => 'post',
                    'group_patterns' => [
                        ['caption', 'created_time', 'media_type', 'message', 'permalink', 'permalink_url', 'post', 'post_id'],
                        ['post'],
                    ],
                    'filter_contract' => [
                        'channel' => ['eq'],
                        'account_type' => ['eq'],
                        'channeledAccount' => ['eq', 'in'],
                        'post' => ['eq', 'is_not_null'],
                        'period' => ['eq'],
                        'latest_snapshot' => ['eq'],
                        'metricDate' => ['between', '>=', '<='],
                    ],
                    'reducer_strategies' => [
                        '*' => 'latest_snapshot',
                    ],
                ]
            ),
        ];
    }

    /**
     * Strict 1:1 canonical metric dictionary (Disambiguation Rule compliant).
     */
    public static function getCanonicalMetricDictionary(): array
    {
        return [
            'impressions' => ['impressions'],
            'reach' => ['unique_impressions'],
            'clicks' => ['clicks'],
            'likes' => ['likes'],
            'comments' => ['comments'],
            'shares' => ['shares'],
            'total_interactions' => ['total_interactions'],
            'page_views' => ['page_views'],
            'page_views_unique' => ['page_views_unique'],
            'page_views_desktop' => ['page_views_desktop'],
            'page_views_mobile' => ['page_views_mobile'],
            'button_clicks' => ['button_clicks'],
            'followers_organic_gain' => ['followers_organic_gain'],
            'followers_paid_gain' => ['followers_paid_gain'],
            'followers_total' => ['followers_total'],
        ];
    }

    // --- FunnelCapabilityProviderInterface ---

    public static function getFunnelRoles(): array
    {
        return [FunnelRole::ORGANIC_SOCIAL];
    }

    public static function getFunnelStageSignals(): array
    {
        return [
            FunnelStage::TOFU->value => [
                'metrics' => ['impressions', 'reach', 'page_views'],
                'primary_metric' => 'impressions',
                'attribution_type' => 'platform_attributed',
            ],
            FunnelStage::MOFU->value => [
                'metrics' => ['clicks', 'button_clicks', 'total_interactions'],
                'primary_metric' => 'clicks',
                'attribution_type' => 'platform_attributed',
            ],
            FunnelStage::RETENTION->value => [
                'metrics' => ['followers_organic_gain', 'followers_total', 'shares', 'comments'],
                'primary_metric' => 'followers_organic_gain',
                'attribution_type' => 'platform_attributed',
            ],
        ];
    }

    public static function supportsObjectiveSplitting(): bool
    {
        return false;
    }

    public static function getIdentityBridgeCapabilities(): array
    {
        return [
            'participates_in_journeys' => false,
            'identity_keys' => [],
            'role' => 'none',
        ];
    }

    // --- API & Authentication ---

    public function getApi(array $config = []): LinkedInApi
    {
        if ($this->apiInstance !== null) {
            return $this->apiInstance;
        }

        if (!$this->authProvider || !$this->authProvider->hasCredentials()) {
            throw new Exception('LinkedIn credentials not configured.');
        }

        $clientId = $this->authProvider instanceof LinkedInAuthProvider ? $this->authProvider->getClientId() : '';
        $clientSecret = $this->authProvider instanceof LinkedInAuthProvider ? $this->authProvider->getClientSecret() : '';
        $refreshToken = $this->authProvider instanceof LinkedInAuthProvider ? $this->authProvider->getRefreshToken() : '';

        return new LinkedInApi(
            clientId: $clientId,
            clientSecret: $clientSecret,
            accessToken: $this->authProvider->getAccessToken(),
            refreshToken: $refreshToken,
            scopes: $this->authProvider->getScopes(),
            apiVersion: (string) ($config['api_version'] ?? LinkedInApi::DEFAULT_API_VERSION),
            logger: $this->logger,
            tokenRefresherCallback: $this->authProvider->getTokenRefresherCallback(),
        );
    }

    public function validateAuthentication(): array
    {
        if (!$this->authProvider || !$this->authProvider->hasCredentials()) {
            return [
                'success' => false,
                'message' => 'LinkedIn credentials not configured.',
                'details' => [],
            ];
        }

        try {
            $api = $this->getApi();
            $orgs = $api->getAuthorizedOrganizations();

            return [
                'success' => true,
                'message' => 'LinkedIn authentication is valid.',
                'details' => [
                    'organizations_count' => count($orgs),
                ],
            ];
        } catch (PermanentAuthenticationException $e) {
            return [
                'success' => false,
                'message' => 'LinkedIn token expired or revoked: ' . $e->getMessage(),
                'details' => ['category' => 'fatal_auth'],
            ];
        } catch (Exception $e) {
            $classified = LinkedInErrorClassifier::classify($e);
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'details' => $classified,
            ];
        }
    }

    public function fetchAvailableAssets(bool $throwOnError = false): array
    {
        try {
            $api = $this->getApi();
            $acls = $api->getAuthorizedOrganizations();

            $orgIds = [];
            foreach ($acls as $acl) {
                $orgUrn = (string) ($acl['organization'] ?? $acl['organizationalTarget'] ?? '');
                if ($orgUrn !== '') {
                    $orgIds[] = LinkedInQueryBuilder::extractNumericId($orgUrn);
                }
            }

            $orgIds = array_values(array_unique(array_filter($orgIds)));
            if ($orgIds === []) {
                return ['pages' => []];
            }

            $detailsMap = $api->getOrganizationsBatch($orgIds);
            $pages = [];

            foreach ($orgIds as $orgId) {
                $detail = $detailsMap[$orgId] ?? [];
                $vanityName = (string) ($detail['vanityName'] ?? '');
                $name = (string) ($detail['localizedName'] ?? ($vanityName !== '' ? $vanityName : "LinkedIn Page {$orgId}"));

                $pages[] = [
                    'id' => $orgId,
                    'urn' => LinkedInQueryBuilder::normalizeOrganizationUrn($orgId),
                    'name' => $name,
                    'vanity_name' => $vanityName,
                    'type' => 'linkedin_page',
                    'url' => $vanityName !== ''
                        ? "https://www.linkedin.com/company/{$vanityName}/"
                        : "https://www.linkedin.com/company/{$orgId}/",
                ];
            }

            return ['pages' => $pages];
        } catch (Exception $e) {
            if ($this->logger) {
                $this->logger->error('LinkedInOrganicDriver::fetchAvailableAssets failed: ' . $e->getMessage());
            }
            if ($throwOnError) {
                throw $e;
            }
            return ['pages' => []];
        }
    }

    // --- Configuration ---

    public function getConfigSchema(): array
    {
        return [
            'global' => [
                'enabled' => false,
                'cache_history_range' => '6 months',
                'cache_aggregations' => true,
                'sync_post_metrics' => true,
                'api_version' => LinkedInApi::DEFAULT_API_VERSION,
            ],
            'entity' => [
                'id' => '',
                'urn' => '',
                'name' => '',
                'vanity_name' => '',
                'enabled' => true,
            ],
        ];
    }

    public function validateConfig(array $config): array
    {
        return ConfigSchemaRegistryService::hydrate(
            $this->getChannel(),
            'global',
            $config,
            $this->getConfigSchema()
        );
    }

    /**
     * Supports both nested (`channels.linkedin_organic`) and flat payloads,
     * unpacks `assets.pages` into channel root, and preserves credentials/tokens.
     */
    public function updateConfiguration(array $newData, array $currentConfig): array
    {
        $channelKey = $this->getChannel();
        $isNested = isset($currentConfig['channels']) && is_array($currentConfig['channels']);

        $incomingChannelData = $newData['channels'][$channelKey]
            ?? $newData[$channelKey]
            ?? $newData;

        if (!is_array($incomingChannelData)) {
            return $currentConfig;
        }

        // Unpack `assets.pages` into top-level `pages`
        if (isset($incomingChannelData['assets']['pages']) && is_array($incomingChannelData['assets']['pages'])) {
            $incomingChannelData['pages'] = $incomingChannelData['assets']['pages'];
            unset($incomingChannelData['assets']);
        }

        $existingChannelConfig = $isNested
            ? ($currentConfig['channels'][$channelKey] ?? [])
            : $currentConfig;

        if (!is_array($existingChannelConfig)) {
            $existingChannelConfig = [];
        }

        $merged = array_merge($existingChannelConfig, $incomingChannelData);

        // Preserve tokens, credentials, and multi-account entries if absent from incoming payload
        foreach (['access_token', 'refresh_token', 'client_id', 'client_secret', 'expires_at', 'accounts', 'credentials', 'token_path'] as $protectedKey) {
            if (!array_key_exists($protectedKey, $incomingChannelData) && array_key_exists($protectedKey, $existingChannelConfig)) {
                $merged[$protectedKey] = $existingChannelConfig[$protectedKey];
            }
        }

        if ($isNested) {
            $currentConfig['channels'][$channelKey] = $merged;
            return $currentConfig;
        }

        return $merged;
    }

    public function prepareUiConfig(array $channelConfig): array
    {
        return [
            'enabled' => (bool) ($channelConfig['enabled'] ?? false),
            'cache_history_range' => (string) ($channelConfig['cache_history_range'] ?? '6 months'),
            'cache_aggregations' => (bool) ($channelConfig['cache_aggregations'] ?? true),
            'sync_post_metrics' => (bool) ($channelConfig['sync_post_metrics'] ?? true),
            'pages' => array_values(is_array($channelConfig['pages'] ?? null) ? $channelConfig['pages'] : []),
        ];
    }

    // --- Sync Pipeline ---

    public function syncEntities(array $config = [], ?callable $shouldContinue = null): array
    {
        $pagesConfig = $this->extractEnabledPages($config);
        if ($pagesConfig === []) {
            return ['organizations' => 0, 'posts' => 0];
        }

        $api = $this->getApi($config);
        $orgCount = 0;
        $postCount = 0;

        $orgCollection = LinkedInOrganicEntityConvert::organizations($pagesConfig, $this->logger);
        if ($orgCollection->count() > 0 && $this->dataProcessor !== null) {
            ($this->dataProcessor)($orgCollection, 'channeled_account');
            ($this->dataProcessor)($orgCollection, 'page');
            $orgCount = $orgCollection->count();
        }

        foreach ($pagesConfig as $pageCfg) {
            if ($shouldContinue !== null && !$shouldContinue()) {
                break;
            }

            $orgId = LinkedInQueryBuilder::extractNumericId((string) ($pageCfg['id'] ?? $pageCfg['urn'] ?? ''));
            if ($orgId === '') {
                continue;
            }

            $posts = $api->getOrganizationPosts($orgId, count: 100, start: 0, shouldContinue: $shouldContinue);
            if ($posts === []) {
                continue;
            }

            $postCollection = LinkedInOrganicEntityConvert::posts(
                posts: $posts,
                organizationId: $orgId,
                page: $pageCfg['page'] ?? null,
                channeledAccount: $pageCfg['channeled_account'] ?? $orgId,
                logger: $this->logger
            );

            if ($postCollection->count() > 0 && $this->dataProcessor !== null) {
                ($this->dataProcessor)($postCollection, 'post');
                $postCount += $postCollection->count();
            }
        }

        return ['organizations' => $orgCount, 'posts' => $postCount];
    }

    public function sync(
        DateTime $startDate,
        DateTime $endDate,
        array $config = [],
        ?callable $shouldContinue = null,
        ?callable $identityMapper = null,
    ): Response {
        $pagesConfig = $this->extractEnabledPages($config);
        if ($pagesConfig === []) {
            return new Response(json_encode([
                'status' => 'skipped',
                'message' => 'No enabled LinkedIn Organization Pages configured.',
            ]));
        }

        try {
            $api = $this->getApi($config);
        } catch (PermanentAuthenticationException $e) {
            if ($this->logger) {
                $this->logger->error('LinkedInOrganicDriver auth error: ' . $e->getMessage());
            }
            return new Response(json_encode([
                'status' => 'auth_error',
                'message' => $e->getMessage(),
            ]), 401);
        }

        // Enforce LinkedIn's rolling 12-month (365-day) retention window
        $minAllowedStart = Carbon::now('UTC')->subDays(self::MAX_LOOKBACK_DAYS)->startOfDay();
        $effectiveStart = Carbon::instance($startDate)->setTimezone('UTC')->startOfDay();
        if ($effectiveStart->lt($minAllowedStart)) {
            $effectiveStart = $minAllowedStart->copy();
        }
        $effectiveEnd = Carbon::instance($endDate)->setTimezone('UTC')->endOfDay();

        $syncPostMetrics = (bool) ($config['sync_post_metrics']
            ?? $config['linkedin_organic']['sync_post_metrics']
            ?? true);

        $syncedMetrics = 0;
        $syncedPages = 0;

        foreach ($pagesConfig as $pageCfg) {
            if ($shouldContinue !== null && !$shouldContinue()) {
                break;
            }

            $orgId = LinkedInQueryBuilder::extractNumericId((string) ($pageCfg['id'] ?? $pageCfg['urn'] ?? ''));
            if ($orgId === '') {
                continue;
            }

            $syncedPages++;
            $channeledAccount = $pageCfg['channeled_account'] ?? $orgId;
            $pageEntity = $pageCfg['page'] ?? null;

            // 1. Chunked Daily Organization Flows (30-day chunks)
            $chunkStart = $effectiveStart->copy();
            while ($chunkStart->lte($effectiveEnd)) {
                if ($shouldContinue !== null && !$shouldContinue()) {
                    break 2;
                }

                $chunkEnd = $chunkStart->copy()->addDays(self::DATE_CHUNK_DAYS - 1)->endOfDay();
                if ($chunkEnd->gt($effectiveEnd)) {
                    $chunkEnd = $effectiveEnd->copy();
                }

                $startMs = (int) $chunkStart->getTimestampMs();
                $endMs = (int) $chunkEnd->getTimestampMs();

                // 1a. Share Statistics (impressions, reach, clicks, likes, comments, shares, total_interactions)
                $shareElements = $api->getOrganizationShareStatistics($orgId, $startMs, $endMs, 'DAY');
                $shareMetrics = LinkedInOrganicMetricConvert::shareStatistics(
                    elements: $shareElements,
                    pagePlatformId: $orgId,
                    period: 'daily',
                    logger: $this->logger,
                    page: $pageEntity,
                    channeledAccount: $channeledAccount
                );
                if ($shareMetrics->count() > 0 && $this->dataProcessor !== null) {
                    ($this->dataProcessor)($shareMetrics, 'metric');
                    $syncedMetrics += $shareMetrics->count();
                }

                if ($shouldContinue !== null && !$shouldContinue()) {
                    break 2;
                }

                // 1b. Page Statistics (page_views*, button_clicks)
                $pageElements = $api->getOrganizationPageStatistics($orgId, $startMs, $endMs, 'DAY');
                $pageMetrics = LinkedInOrganicMetricConvert::pageStatistics(
                    elements: $pageElements,
                    pagePlatformId: $orgId,
                    period: 'daily',
                    logger: $this->logger,
                    page: $pageEntity,
                    channeledAccount: $channeledAccount
                );
                if ($pageMetrics->count() > 0 && $this->dataProcessor !== null) {
                    ($this->dataProcessor)($pageMetrics, 'metric');
                    $syncedMetrics += $pageMetrics->count();
                }

                if ($shouldContinue !== null && !$shouldContinue()) {
                    break 2;
                }

                // 1c. Follower Gains (followers_organic_gain, followers_paid_gain)
                $followerElements = $api->getOrganizationFollowerStatistics($orgId, $startMs, $endMs, 'DAY');
                $followerMetrics = LinkedInOrganicMetricConvert::followerStatistics(
                    elements: $followerElements,
                    pagePlatformId: $orgId,
                    period: 'daily',
                    logger: $this->logger,
                    page: $pageEntity,
                    channeledAccount: $channeledAccount
                );
                if ($followerMetrics->count() > 0 && $this->dataProcessor !== null) {
                    ($this->dataProcessor)($followerMetrics, 'metric');
                    $syncedMetrics += $followerMetrics->count();
                }

                $chunkStart = $chunkEnd->copy()->addSecond()->startOfDay();
            }

            if ($shouldContinue !== null && !$shouldContinue()) {
                break;
            }

            // 2. Daily Total Followers Snapshot (`networkSizes`)
            $networkSize = $api->getOrganizationNetworkSize($orgId);
            $networkMetrics = LinkedInOrganicMetricConvert::networkSize(
                response: $networkSize,
                pagePlatformId: $orgId,
                snapshotDate: $effectiveEnd->toDateString(),
                logger: $this->logger,
                page: $pageEntity,
                channeledAccount: $channeledAccount
            );
            if ($networkMetrics->count() > 0 && $this->dataProcessor !== null) {
                ($this->dataProcessor)($networkMetrics, 'metric');
                $syncedMetrics += $networkMetrics->count();
            }

            // 3. Per-Post Lifetime Snapshots (batched in groups of 20 URNs)
            if ($syncPostMetrics) {
                if ($shouldContinue !== null && !$shouldContinue()) {
                    break;
                }

                $posts = $api->getOrganizationPosts($orgId, count: 100, start: 0, shouldContinue: $shouldContinue);
                if ($posts !== []) {
                    $postCollection = LinkedInOrganicEntityConvert::posts(
                        posts: $posts,
                        organizationId: $orgId,
                        page: $pageEntity,
                        channeledAccount: $channeledAccount,
                        logger: $this->logger
                    );
                    if ($postCollection->count() > 0 && $this->dataProcessor !== null) {
                        ($this->dataProcessor)($postCollection, 'post');
                    }

                    $postUrns = array_values(array_filter(array_map(
                        static fn (array $p): string => (string) ($p['id'] ?? ''),
                        $posts
                    )));

                    if ($postUrns !== []) {
                        $postStats = $api->getOrganizationShareStatisticsBatched($orgId, $postUrns, $shouldContinue);
                        $postMetrics = LinkedInOrganicMetricConvert::shareStatistics(
                            elements: $postStats,
                            pagePlatformId: $orgId,
                            period: 'lifetime',
                            logger: $this->logger,
                            page: $pageEntity,
                            channeledAccount: $channeledAccount,
                            snapshotDate: $effectiveEnd->toDateString()
                        );
                        if ($postMetrics->count() > 0 && $this->dataProcessor !== null) {
                            ($this->dataProcessor)($postMetrics, 'metric');
                            $syncedMetrics += $postMetrics->count();
                        }
                    }
                }
            }
        }

        return new Response(json_encode([
            'status' => 'success',
            'channel' => $this->getChannel(),
            'pages_synced' => $syncedPages,
            'metrics_synced' => $syncedMetrics,
        ]));
    }

    public function seedDemoData(SeederInterface $seeder, array $config = []): void
    {
        // Delegated to orchestrator's SeedLinkedInOrganicMetricsCommand
    }

    public function boot(): void
    {
    }

    public function initializeEntities(array $config = []): array
    {
        $result = $this->syncEntities($config);
        return [
            'initialized' => $result['organizations'] + $result['posts'],
            'skipped' => 0,
        ];
    }

    public function reset(string $mode = 'all', array $config = []): array
    {
        return ['cleared' => 0, 'mode' => $mode];
    }

    /**
     * Extract enabled LinkedIn Organization Pages from either nested or flat config structures.
     *
     * @param array<string, mixed> $config
     * @return list<array<string, mixed>>
     */
    private function extractEnabledPages(array $config): array
    {
        $rawPages = $config['pages']
            ?? $config['linkedin_organic']['pages']
            ?? $config['channels']['linkedin_organic']['pages']
            ?? $config['assets']['pages']
            ?? [];

        if (!is_array($rawPages)) {
            return [];
        }

        $enabled = [];
        foreach ($rawPages as $page) {
            if (!is_array($page)) {
                continue;
            }
            if (array_key_exists('enabled', $page) && $page['enabled'] === false) {
                continue;
            }
            if (empty($page['id']) && empty($page['urn'])) {
                continue;
            }
            $enabled[] = $page;
        }

        return $enabled;
    }
}
