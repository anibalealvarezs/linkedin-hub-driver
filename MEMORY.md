# LinkedIn Hub Driver Memory
## Scope
- Package role: Normalization (Drivers)
- Purpose: Single provider driver package for the LinkedIn ecosystem, hosting channel-specific drivers (starting with `LinkedInOrganicDriver` for `linkedin_organic`, and future `LinkedInMarketingDriver` for paid ads), mirroring `meta-hub-driver`.
- Dependency stance: Consumes `anibalealvarezs/api-client-skeleton`, `anibalealvarezs/api-driver-core`, and `anibalealvarezs/linkedin-api`; serves the Orchestrator (`apis-hub`).
## Local working rules
- Consult `AGENTS.md` first for package-specific instructions.
- Use this `MEMORY.md` for repository-specific decisions, learnings, and follow-up notes.
- Use `D:\laragon\www\_shared\AGENTS.md` and `D:\laragon\www\_shared\MEMORY.md` for cross-repository protocols and workspace-wide learnings.
- Keep secrets, credentials, tokens, and private endpoints out of this file.
## Current notes
- `LinkedInOrganicDriver` (`linkedin_organic`) implemented with `LinkedInApi` SDK (`anibalealvarezs/linkedin-api`), `LinkedInAuthProvider` (OAuth 2.0 + `MultiAccountAuthProviderInterface`), `LinkedInOrganicEntityConvert`, `LinkedInOrganicMetricConvert`, `FunnelCapabilityProviderInterface`, and `docs/surface-manifest.md`.
- Legacy placeholder `LinkedInDriver` (`linkedin`) preserved for backward compatibility until LinkedIn Ads (`linkedin_marketing`) is implemented.
