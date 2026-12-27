<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInHubDriver\Conversions;

use Anibalealvarezs\ApiDriverCore\Conversions\UniversalEntityConverter;
use Anibalealvarezs\LinkedInApi\Support\LinkedInQueryBuilder;
use Carbon\Carbon;
use Doctrine\Common\Collections\ArrayCollection;
use Psr\Log\LoggerInterface;

/**
 * Normalizes LinkedIn Organization Pages and Posts into APIs Hub UniversalEntity collections.
 */
final class LinkedInOrganicEntityConvert
{
    /**
     * Convert LinkedIn organization descriptors into `channeled_account` / `page` UniversalEntities.
     *
     * @param list<array<string, mixed>> $organizations
     */
    public static function organizations(
        array $organizations,
        ?LoggerInterface $logger = null,
    ): ArrayCollection {
        $prepared = [];

        foreach ($organizations as $org) {
            $rawId = (string) ($org['id'] ?? $org['urn'] ?? '');
            $numericId = LinkedInQueryBuilder::extractNumericId($rawId);
            if ($numericId === '') {
                continue;
            }

            $urn = LinkedInQueryBuilder::normalizeOrganizationUrn($numericId);
            $vanityName = (string) ($org['vanityName'] ?? $org['vanity_name'] ?? '');
            $name = (string) ($org['localizedName'] ?? $org['name'] ?? ($vanityName !== '' ? $vanityName : "LinkedIn Organization {$numericId}"));
            $url = $vanityName !== ''
                ? "https://www.linkedin.com/company/{$vanityName}/"
                : "https://www.linkedin.com/company/{$numericId}/";

            $prepared[] = [
                'platform_id' => $numericId,
                'urn' => $urn,
                'name' => $name,
                'title' => $name,
                'vanity_name' => $vanityName,
                'url' => $url,
                'type' => 'linkedin_page',
                'created_at' => Carbon::now('UTC')->toIso8601String(),
                'raw' => $org,
            ];
        }

        return UniversalEntityConverter::convert($prepared, [
            'channel' => 'linkedin_organic',
            'platform_id_field' => 'platform_id',
            'date_field' => 'created_at',
            'mapping' => [
                'name' => 'name',
                'title' => 'title',
                'url' => 'url',
                'type' => 'type',
                'urn' => 'urn',
                'vanityName' => 'vanity_name',
            ],
        ], $logger);
    }

    /**
     * Convert LinkedIn organization posts (`/rest/posts`) into `post` UniversalEntities.
     *
     * @param list<array<string, mixed>> $posts
     */
    public static function posts(
        array $posts,
        string $organizationId,
        object|string|null $page = null,
        object|string|null $channeledAccount = null,
        ?LoggerInterface $logger = null,
    ): ArrayCollection {
        $prepared = [];
        $numericOrgId = LinkedInQueryBuilder::extractNumericId($organizationId);

        foreach ($posts as $post) {
            $postUrn = (string) ($post['id'] ?? '');
            if ($postUrn === '') {
                continue;
            }

            $publishedMs = $post['publishedAt'] ?? $post['createdAt'] ?? null;
            $createdAt = is_numeric($publishedMs)
                ? Carbon::createFromTimestampMs((int) $publishedMs, 'UTC')->toIso8601String()
                : Carbon::now('UTC')->toIso8601String();

            $commentary = (string) ($post['commentary'] ?? '');
            $mediaType = self::resolveMediaType($post);
            $permalinkUrl = 'https://www.linkedin.com/feed/update/' . rawurlencode($postUrn) . '/';

            $prepared[] = [
                'platform_id' => $postUrn,
                'created_at' => $createdAt,
                'message' => $commentary,
                'caption' => $commentary,
                'media_type' => $mediaType,
                'permalink_url' => $permalinkUrl,
                'permalink' => $permalinkUrl,
                'organization_id' => $numericOrgId,
                'lifecycle_state' => (string) ($post['lifecycleState'] ?? 'PUBLISHED'),
                'visibility' => (string) ($post['visibility'] ?? 'PUBLIC'),
                'raw' => $post,
            ];
        }

        $context = [];
        if ($page !== null) {
            $context['page'] = $page;
        }
        if ($channeledAccount !== null) {
            $context['channeledAccount'] = $channeledAccount;
        }

        return UniversalEntityConverter::convert($prepared, [
            'channel' => 'linkedin_organic',
            'platform_id_field' => 'platform_id',
            'date_field' => 'created_at',
            'mapping' => [
                'message' => 'message',
                'caption' => 'caption',
                'mediaType' => 'media_type',
                'permalinkUrl' => 'permalink_url',
                'permalink' => 'permalink',
                'createdTime' => 'created_at',
                'lifecycleState' => 'lifecycle_state',
                'visibility' => 'visibility',
            ],
            'context' => $context,
        ], $logger);
    }

    /**
     * Infer normalized media type from LinkedIn `/rest/posts` `content` structure.
     *
     * @param array<string, mixed> $post
     */
    public static function resolveMediaType(array $post): string
    {
        $content = $post['content'] ?? [];
        if (!is_array($content) || $content === []) {
            return isset($post['reshareContext']) ? 'REPOST' : 'TEXT';
        }

        if (isset($content['multiImage'])) {
            return 'MULTI_IMAGE';
        }
        if (isset($content['article'])) {
            return 'ARTICLE';
        }
        if (isset($content['poll'])) {
            return 'POLL';
        }
        if (isset($content['carousel'])) {
            return 'DOCUMENT';
        }
        if (isset($content['media']['id']) && is_string($content['media']['id'])) {
            $mediaId = $content['media']['id'];
            if (str_contains($mediaId, ':video:')) {
                return 'VIDEO';
            }
            if (str_contains($mediaId, ':document:')) {
                return 'DOCUMENT';
            }
            if (str_contains($mediaId, ':image:')) {
                return 'IMAGE';
            }
        }

        return 'MEDIA';
    }
}
