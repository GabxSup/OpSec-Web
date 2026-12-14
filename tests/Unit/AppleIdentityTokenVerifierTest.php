<?php

declare(strict_types=1);

require_once __DIR__ . '/../../www/core/AppleIdentityTokenVerifier.php';

use PHPUnit\Framework\TestCase;

final class AppleIdentityTokenVerifierTest extends TestCase
{
    private $privateKey;
    private array $keys;
    private string $clientId = 'com.example.app';
    private string $nonce = 'one-time-nonce';

    protected function setUp(): void
    {
        $this->privateKey = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        $details = openssl_pkey_get_details($this->privateKey);
        $this->keys = [[
            'kid' => 'test-key',
            'kty' => 'RSA',
            'n' => $this->base64UrlEncode($details['rsa']['n']),
            'e' => $this->base64UrlEncode($details['rsa']['e']),
        ]];
    }

    public function testAcceptsValidAppleIdentityToken(): void
    {
        $claims = $this->validClaims();

        self::assertSame(
            $claims,
            AppleIdentityTokenVerifier::verify(
                $this->createToken($claims),
                $this->clientId,
                $this->nonce,
                $this->keys
            )
        );
    }

    public function testRejectsTokenWithInvalidSignature(): void
    {
        $otherKey = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        $token = $this->createToken($this->validClaims(), $otherKey);

        self::assertNull(
            AppleIdentityTokenVerifier::verify($token, $this->clientId, $this->nonce, $this->keys)
        );
    }

    public function testRejectsTokenWithWrongAudienceNonceOrExpiredClaim(): void
    {
        foreach ([
            ['aud' => 'another-client'],
            ['nonce' => 'another-nonce'],
            ['exp' => time() - 1],
        ] as $overrides) {
            $claims = array_replace($this->validClaims(), $overrides);
            $token = $this->createToken($claims);

            self::assertNull(
                AppleIdentityTokenVerifier::verify($token, $this->clientId, $this->nonce, $this->keys)
            );
        }
    }

    private function validClaims(): array
    {
        return [
            'iss' => 'https://appleid.apple.com',
            'aud' => $this->clientId,
            'exp' => time() + 300,
            'nonce' => $this->nonce,
            'sub' => 'apple-user-123',
            'email' => 'user@example.com',
        ];
    }

    private function createToken(array $claims, $key = null): string
    {
        $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'kid' => 'test-key']));
        $payload = $this->base64UrlEncode(json_encode($claims));
        $message = $header . '.' . $payload;
        openssl_sign($message, $signature, $key ?? $this->privateKey, OPENSSL_ALGO_SHA256);

        return $message . '.' . $this->base64UrlEncode($signature);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
