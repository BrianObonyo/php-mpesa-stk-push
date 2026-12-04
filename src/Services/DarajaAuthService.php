<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

final class DarajaAuthService
{
    private ?string $accessToken = null;
    private ?int $expiresAt = null;

    public function __construct(
        private readonly ?string $baseUrl = null,
        private readonly ?string $consumerKey = null,
        private readonly ?string $consumerSecret = null,
        private readonly mixed $httpRequest = null,
    ) {}

    public function getAccessToken(): string
    {
        if ($this->accessToken !== null && $this->expiresAt !== null && time() < $this->expiresAt - 30) {
            return $this->accessToken;
        }

        $baseUrl = rtrim($this->baseUrl ?? ($_ENV['DARAJA_BASE_URL'] ?? 'https://sandbox.safaricom.co.ke'), '/');
        $consumerKey = $this->consumerKey ?? ($_ENV['DARAJA_CONSUMER_KEY'] ?? '');
        $consumerSecret = $this->consumerSecret ?? ($_ENV['DARAJA_CONSUMER_SECRET'] ?? '');
        if ($consumerKey === '' || $consumerSecret === '') {
            throw new RuntimeException('Daraja consumer credentials are not configured.');
        }

        $response = $this->request(
            $baseUrl . '/oauth/v1/generate?grant_type=client_credentials',
            'GET',
            null,
            ['Authorization: Basic ' . base64_encode($consumerKey . ':' . $consumerSecret), 'Accept: application/json'],
        );
        $token = is_string($response['access_token'] ?? null) ? $response['access_token'] : null;
        if ($token === null || $token === '') {
            throw new RuntimeException('Daraja did not return an access token.');
        }

        $expiresIn = isset($response['expires_in']) ? (int) $response['expires_in'] : 3600;
        $this->accessToken = $token;
        $this->expiresAt = time() + max(60, $expiresIn);
        return $token;
    }

    public function clearCache(): void
    {
        $this->accessToken = null;
        $this->expiresAt = null;
    }

    /** @param array<string, mixed>|null $payload
     *  @param array<int, string> $headers
     *  @return array<string, mixed>
     */
    private function request(string $url, string $method, ?array $payload, array $headers): array
    {
        $client = is_callable($this->httpRequest) ? $this->httpRequest : new DarajaHttpClient();
        $response = call_user_func($client, $url, $method, $payload, $headers);
        if (!is_array($response)) {
            throw new RuntimeException('Daraja HTTP request failed.');
        }

        return $response;
    }
}
