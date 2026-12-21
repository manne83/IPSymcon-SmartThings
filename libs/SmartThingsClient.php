<?php

declare(strict_types=1);

/**
 * Small, dependency-free SmartThings cloud client for IP-Symcon.
 *
 * Covers OAuth (authorization code and refresh), device discovery, device
 * status and device commands. Access tokens live 24 hours, refresh tokens
 * 30 days, so the client refreshes shortly before expiry.
 */
final class SmartThingsClient
{
    private const API = 'https://api.smartthings.com/v1';
    private const OAUTH = 'https://api.smartthings.com/oauth';
    private const SCOPE = 'r:devices:* w:devices:* x:devices:* r:locations:*';
    private const REFRESH_MARGIN = 3600;

    private string $clientID;
    private string $clientSecret;
    private string $pat;
    private string $accessToken;
    private string $refreshToken;
    private int $expiresAt;

    public function __construct(
        string $clientID,
        string $clientSecret,
        string $pat,
        string $accessToken = '',
        string $refreshToken = '',
        int $expiresAt = 0
    ) {
        $this->clientID = trim($clientID);
        $this->clientSecret = $clientSecret;
        $this->pat = trim($pat);
        $this->accessToken = $accessToken;
        $this->refreshToken = $refreshToken;
        $this->expiresAt = $expiresAt;
    }

    public static function authorizeUrl(string $clientID, string $redirectUri, string $state): string
    {
        return self::OAUTH . '/authorize?' . http_build_query([
            'client_id'     => $clientID,
            'response_type' => 'code',
            'redirect_uri'  => $redirectUri,
            'scope'         => self::SCOPE,
            'state'         => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function getAccessToken(): string
    {
        return $this->accessToken;
    }

    public function getRefreshToken(): string
    {
        return $this->refreshToken;
    }

    public function getExpiresAt(): int
    {
        return $this->expiresAt;
    }

    public function hasSession(): bool
    {
        return $this->refreshToken !== '' || $this->pat !== '';
    }

    public function exchangeCode(string $code, string $redirectUri): void
    {
        $this->requestToken(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri]);
    }

    /** @return array<int, array<string, mixed>> */
    public function getDevices(): array
    {
        $data = $this->request('GET', '/devices');
        return is_array($data['items'] ?? null) ? $data['items'] : [];
    }

    /** @return array<string, mixed> */
    public function getStatus(string $deviceID): array
    {
        return $this->request('GET', '/devices/' . rawurlencode($deviceID) . '/status');
    }

    /** @param array<int, mixed> $arguments */
    public function sendCommand(string $deviceID, string $capability, string $command, array $arguments = []): void
    {
        $this->request('POST', '/devices/' . rawurlencode($deviceID) . '/commands', [
            'commands' => [[
                'component'  => 'main',
                'capability' => $capability,
                'command'    => $command,
                'arguments'  => $arguments,
            ]],
        ]);
    }

    private function token(): string
    {
        if ($this->refreshToken !== '') {
            if ($this->accessToken === '' || time() > $this->expiresAt - self::REFRESH_MARGIN) {
                $this->requestToken(['grant_type' => 'refresh_token', 'refresh_token' => $this->refreshToken]);
            }
            return $this->accessToken;
        }
        if ($this->pat !== '') {
            return $this->pat;
        }
        throw new RuntimeException('SmartThings login is missing');
    }

    /** @param array<string, string> $params */
    private function requestToken(array $params): void
    {
        if ($this->clientID === '' || $this->clientSecret === '') {
            throw new RuntimeException('SmartThings credentials are missing');
        }
        $params['client_id'] = $this->clientID;
        $ch = curl_init(self::OAUTH . '/token');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_USERPWD        => $this->clientID . ':' . $this->clientSecret,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $json = is_string($body) ? json_decode($body, true) : null;
        if ($status !== 200 || !is_array($json) || !isset($json['access_token'])) {
            throw new RuntimeException('SmartThings login failed (HTTP ' . $status . ')');
        }
        $this->accessToken = (string) $json['access_token'];
        if (isset($json['refresh_token'])) {
            $this->refreshToken = (string) $json['refresh_token'];
        }
        $this->expiresAt = time() + (int) ($json['expires_in'] ?? 86000);
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $options = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $this->token(), 'Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        $ch = curl_init(self::API . $path);
        curl_setopt_array($ch, $options);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($response === false || $status === 0) {
            throw new RuntimeException('SmartThings is not reachable');
        }
        if ($status === 401 || $status === 403) {
            throw new RuntimeException('SmartThings login failed (HTTP ' . $status . ')');
        }
        if ($status >= 300) {
            throw new RuntimeException(sprintf('SmartThings returned HTTP %d', $status));
        }
        $json = json_decode((string) $response, true);
        return is_array($json) ? $json : [];
    }
}
