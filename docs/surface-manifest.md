# LinkedIn Hub Driver — Surface & Status Manifest

## Active Channels

| Channel Key | Driver Class | Status | SDK |
| :--- | :--- | :--- | :--- |
| `linkedin_organic` | `LinkedInOrganicDriver` | `IMPLEMENTED` | `anibalealvarezs/linkedin-api` |
| `linkedin` *(legacy placeholder)* | `LinkedInDriver` | `PLACEHOLDER` | None |

---

## `linkedin_organic` Surface Specification

### 1. Entity Hierarchy & Scopes
- **Hierarchy:** `Organization Page` (`ChanneledAccount` + `Page`, type `linkedin_page`, prefix `li:page`) → `Post` (`Post`, URN `urn:li:share:*` or `urn:li:ugcPost:*`)
- **Identity Mapping:** Numeric organization ID extracted from `urn:li:organization:{id}`; full post URN for post-level records.

### 2. Metric Sets & Tiers
- **BASIC / KEY (Daily Organization Flows — `sum` reducer):**
  - `impressions` (`impressionCount`)
  - `reach` (`unique_impressions` / `uniqueImpressionsCount`)
  - `clicks` (`clickCount`)
  - `likes` (`likeCount`, clamped `>= 0`)
  - `comments` (`commentCount`, clamped `>= 0`)
  - `shares` (`shareCount`, clamped `>= 0`)
  - `total_interactions` (`likes + comments + shares + clicks`)
  - `page_views` (`allPageViews.pageViews`)
  - `page_views_unique` (`allPageViews.uniquePageViews`)
  - `page_views_desktop` (`allDesktopPageViews.pageViews`)
  - `page_views_mobile` (`allMobilePageViews.pageViews`)
  - `button_clicks` (desktop + mobile custom CTA button clicks)
  - `followers_organic_gain` (`followerGains.organicFollowerGain`)
  - `followers_paid_gain` (`followerGains.paidFollowerGain`)
- **SNAPSHOT (`latest_snapshot` reducer):**
  - `followers_total` (`networkSizes.firstDegreeSize`, daily snapshot)
  - Per-post lifetime metrics (`impressions`, `unique_impressions`, `clicks`, `likes`, `comments`, `shares`, `total_interactions`)

### 3. Breakdown Passes & Dimensions
- **Pass 1 (Page Daily Flows):** Daily time-series by `page` (Organization Page), 30-day chunks, max 365-day lookback.
- **Pass 2 (Page Follower Snapshot):** Current total followers (`networkSizes`).
- **Pass 3 (Post Lifetime Breakdown):** Batched in groups of 20 URNs (`shares` and `ugcPosts` separated) by `post` and `media_type`.

### 4. Funnel Capability Contract
- **Roles:** `[FunnelRole::ORGANIC_SOCIAL]`
- **TOFU:** `impressions`, `reach`, `page_views` (primary: `impressions`)
- **MOFU:** `clicks`, `button_clicks`, `total_interactions` (primary: `clicks`)
- **RETENTION:** `followers_organic_gain`, `followers_total`, `shares`, `comments` (primary: `followers_organic_gain`)
- **Objective Splitting:** `false`
- **Identity Bridge:** `participates_in_journeys = false` (`role = none`)
