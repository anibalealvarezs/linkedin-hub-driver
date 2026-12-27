<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInHubDriver\Tests\Unit;

use Anibalealvarezs\LinkedInHubDriver\Conversions\LinkedInOrganicEntityConvert;
use PHPUnit\Framework\TestCase;

final class LinkedInOrganicEntityConvertTest extends TestCase
{
    public function testConvertsOrganizationsIntoUniversalEntities(): void
    {
        $collection = LinkedInOrganicEntityConvert::organizations([
            [
                'id' => 'urn:li:organization:987654',
                'localizedName' => 'Acme B2B Corp',
                'vanityName' => 'acme-b2b',
            ],
        ]);

        $this->assertCount(1, $collection);
        $entity = $collection->first();
        $this->assertSame('987654', $entity->platformId);
        $this->assertSame('linkedin_organic', $entity->channel);
        $this->assertSame('Acme B2B Corp', $entity->name);
        $this->assertSame('linkedin_page', $entity->type);
        $this->assertSame('https://www.linkedin.com/company/acme-b2b/', $entity->url);
    }

    public function testConvertsPostsAndInfersMediaTypes(): void
    {
        $collection = LinkedInOrganicEntityConvert::posts([
            [
                'id' => 'urn:li:share:1001',
                'publishedAt' => 1735689600000,
                'commentary' => 'New B2B benchmark report',
                'content' => ['media' => ['id' => 'urn:li:document:555']],
                'lifecycleState' => 'PUBLISHED',
                'visibility' => 'PUBLIC',
            ],
            [
                'id' => 'urn:li:ugcPost:2002',
                'publishedAt' => 1735776000000,
                'commentary' => 'Product walkthrough video',
                'content' => ['media' => ['id' => 'urn:li:video:777']],
            ],
        ], '987654');

        $this->assertCount(2, $collection);
        $first = $collection->get(0);
        $second = $collection->get(1);

        $this->assertSame('urn:li:share:1001', $first->platformId);
        $this->assertSame('DOCUMENT', $first->mediaType);
        $this->assertSame('New B2B benchmark report', $first->message);
        $this->assertSame('2025-01-01', $first->platformCreatedAt->toDateString());

        $this->assertSame('urn:li:ugcPost:2002', $second->platformId);
        $this->assertSame('VIDEO', $second->mediaType);
    }
}
