<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInHubDriver\Auth;

use Anibalealvarezs\ApiDriverCore\Auth\BaseAuthProvider;
use Anibalealvarezs\ApiDriverCore\Interfaces\AuthProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\MultiAccountAuthProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\OAuthProviderInterface;
use GuzzleHttp\Client as GuzzleClient;

class LinkedInAuthProvider extends BaseAuthProvider implements
    OAuthProviderInterface,
    MultiAccountAuthProviderInterface,
    AuthProviderInterface
{
    public const array DEFAULT_ORGANIC_SCOPES = [
        'rw_organization_admin',
        'r_organization_social',
        'openid',
        'profile',
        'email',
    ];

    /** @var array<string, mixed> */
    private array $inlineCredentials = [];

    public function __construct(array|string $configOrPath = '')
    {
        if (is_array($configOrPath)) {
            $this->inlineCredentials = $configOrPath;
            $tokenPath = $configOrPath['token_path']
                ?? $_ENV['LINKEDIN_TOKEN_PATH']
                ?? getenv('LINKEDIN_TOKEN_PATH')
                ?: (getcwd() . '/storage/tokens/linkedin_tokens.json');
        } elseif ($configOrPath === '') {
            $tokenPath = $_ENV['LINKEDIN_TOKEN_PATH']
                ?? getenv('LINKEDIN_TOKEN_PATH')
                ?: (getcwd() . '/storage/tokens/linkedin_tokens.json');
        } else {
            $tokenPath = $configOrPath;
        }

        parent::__construct($tokenPath);

        if (!empty($this->inlineCredentials)) {
            $this->hydrateInlineCredentials($this->inlineCredentials);
        }
    }

    private function hydrateInlineCredentials(array $config): void
    {
        if (!isset($this->data['linkedin_auth'])) {
            $this->data['linkedin_auth'] = [];
        }

        foreach (['access_token', 'refresh_token', 'client_id', 'client_secret', 'expires_at', 'user_id', 'person_id'] as $key) {
            if (!empty($config[$key])) {
                $this->data['linkedin_auth'][$key] = $config[$key];
            }
        }

        if (!empty($config['linkedin_api_key']) && empty($this->data['linkedin_auth']['access_token'])) {
            $this->data['linkedin_auth']['access_token'] = $config['linkedin_api_key'];
        }

        if (isset($config['accounts']) && is_array($config['accounts'])) {
            $this->data['accounts'] = array_merge($this->data['accounts'] ?? [], $config['accounts']);
        }
    }

    public function getAccessToken(): string
    {
        $token = $this->data['linkedin_auth']['access_token']
            ?? $this->data['linkedin_organic']['access_token']
            ?? $this->inlineCredentials['access_token']
            ?? $_ENV['LINKEDIN_ACCESS_TOKEN']
            ?? '';

        if ($token === '' && !empty($this->data['accounts']) && is_array($this->data['accounts'])) {
            foreach ($this->data['accounts'] as $acct) {
                if (!empty($acct['access_token'])) {
                    return (string) $acct['access_token'];
                }
            }
        }

        return (string) $token;
    }

    public function getRefreshToken(): string
    {
        return (string) (
            $this->data['linkedin_auth']['refresh_token']
            ?? $this->inlineCredentials['refresh_token']
            ?? $_ENV['LINKEDIN_REFRESH_TOKEN']
            ?? ''
        );
    }

    public function getClientId(): string
    {
        return (string) (
            $this->data['linkedin_auth']['client_id']
            ?? $this->data['client_id']
            ?? $this->inlineCredentials['client_id']
            ?? $_ENV['LINKEDIN_CLIENT_ID']
            ?? ''
        );
    }

    public function getClientSecret(): string
    {
        return (string) (
            $this->data['linkedin_auth']['client_secret']
            ?? $this->data['client_secret']
            ?? $this->inlineCredentials['client_secret']
            ?? $_ENV['LINKEDIN_CLIENT_SECRET']
            ?? ''
        );
    }

    public function getUserId(): string
    {
        return (string) (
            $this->data['linkedin_auth']['user_id']
            ?? $this->data['linkedin_auth']['person_id']
            ?? ''
        );
    }

    public function hasCredentials(): bool
    {
        return $this->getAccessToken() !== '';
    }

    public function isValid(): bool
    {
        return $this->hasCredentials() && !$this->isExpired();
    }

    public function isExpired(): bool
    {
        $expiresAt = $this->data['linkedin_auth']['expires_at'] ?? null;
        if ($expiresAt === null || $expiresAt === '') {
            return false;
        }

        $ts = is_numeric($expiresAt) ? (int) $expiresAt : strtotime((string) $expiresAt);
        if ($ts === false) {
            return false;
        }

        return $ts <= (time() + 60);
    }

    public function setAccessToken(string $token): void
    {
        if (!isset($this->data['linkedin_auth'])) {
            $this->data['linkedin_auth'] = [];
        }
        $this->data['linkedin_auth']['access_token'] = $token;
        if ($this->filePath) {
            $this->save();
        }
    }

    public function updateCredentials(array $credentials): void
    {
        $this->hydrateInlineCredentials($credentials);
        if ($this->filePath) {
            $this->save();
        }
    }

    public function getScopes(): array
    {
        $scopes = $this->data['linkedin_auth']['scopes'] ?? self::DEFAULT_ORGANIC_SCOPES;
        return is_array($scopes) ? array_values($scopes) : self::DEFAULT_ORGANIC_SCOPES;
    }

    /**
     * @inheritdoc
     */
    public function getAuthUrl(string $redirectUri, array $config = []): string
    {
        $clientId = $config['client_id'] ?? $this->getClientId();
        $scopes = $config['scopes'] ?? self::DEFAULT_ORGANIC_SCOPES;
        $state = $config['state'] ?? bin2hex(random_bytes(16));

        return 'https://www.linkedin.com/oauth/v2/authorization?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'scope' => implode(' ', array_unique($scopes)),
        ]);
    }

    /**
     * @inheritdoc
     */
    public function handleCallback(string $code, string $redirectUri): array
    {
        $client = new GuzzleClient();
        $response = $client->post('https://www.linkedin.com/oauth/v2/accessToken', [
            'form_params' => [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $redirectUri,
                'client_id' => $this->getClientId(),
                'client_secret' => $this->getClientSecret(),
            ],
        ]);

        $payload = json_decode($response->getBody()->getContents(), true) ?? [];
        if (!empty($payload['access_token'])) {
            $expiresIn = (int) ($payload['expires_in'] ?? 5184000);
            $this->updateCredentials([
                'access_token' => $payload['access_token'],
                'refresh_token' => $payload['refresh_token'] ?? $this->getRefreshToken(),
                'expires_at' => time() + $expiresIn,
            ]);
        }

        return $payload;
    }

    public function refresh(): bool
    {
        $refreshToken = $this->getRefreshToken();
        $clientId = $this->getClientId();
        $clientSecret = $this->getClientSecret();

        if ($refreshToken === '' || $clientId === '' || $clientSecret === '') {
            return false;
        }

        try {
            $client = new GuzzleClient();
            $response = $client->post('https://www.linkedin.com/oauth/v2/accessToken', [
                'form_params' => [
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $refreshToken,
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                ],
            ]);

            $payload = json_decode($response->getBody()->getContents(), true) ?? [];
            if (empty($payload['access_token'])) {
                return false;
            }

            $expiresIn = (int) ($payload['expires_in'] ?? 5184000);
            $this->updateCredentials([
                'access_token' => $payload['access_token'],
                'refresh_token' => $payload['refresh_token'] ?? $refreshToken,
                'expires_at' => time() + $expiresIn,
            ]);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    // --- MultiAccountAuthProviderInterface ---

    public function getAccounts(): array
    {
        $accounts = $this->data['accounts'] ?? [];
        if (!is_array($accounts)) {
            return [];
        }

        $result = [];
        foreach ($accounts as $accountId => $creds) {
            if (!is_array($creds)) {
                continue;
            }
            $id = (string) ($creds['account_id'] ?? $accountId);
            $result[$id] = [
                'account_id' => $id,
                'name' => isset($creds['name']) ? (string) $creds['name'] : null,
                'is_valid' => !empty($creds['access_token']),
            ];
        }

        return $result;
    }

    public function getCredentialsForAccount(string $accountId): ?array
    {
        $accounts = $this->data['accounts'] ?? [];
        if (isset($accounts[$accountId]) && is_array($accounts[$accountId])) {
            return $accounts[$accountId];
        }

        return null;
    }

    public function storeAccountCredentials(string $accountId, array $credentials): void
    {
        if (!isset($this->data['accounts']) || !is_array($this->data['accounts'])) {
            $this->data['accounts'] = [];
        }

        $this->data['accounts'][$accountId] = array_merge(
            $this->data['accounts'][$accountId] ?? [],
            $credentials,
            ['account_id' => $accountId]
        );

        if ($this->filePath) {
            $this->save();
        }
    }

    public function removeAccountCredentials(string $accountId): void
    {
        if (isset($this->data['accounts'][$accountId])) {
            unset($this->data['accounts'][$accountId]);
            if ($this->filePath) {
                $this->save();
            }
        }
    }
}
