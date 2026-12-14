<?php

class AppleIdentityTokenVerifier
{
    public static function verify(string $token, string $clientId, string $nonce, array $keys): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        $header = self::decodeJson($parts[0]);
        $claims = self::decodeJson($parts[1]);
        $signature = self::decodeBase64Url($parts[2]);

        if (
            !is_array($header)
            || !is_array($claims)
            || $signature === null
            || ($header['alg'] ?? null) !== 'RS256'
            || empty($header['kid'])
        ) {
            return null;
        }

        $key = null;
        foreach ($keys as $candidate) {
            if (
                ($candidate['kid'] ?? null) === $header['kid']
                && ($candidate['kty'] ?? null) === 'RSA'
                && !empty($candidate['n'])
                && !empty($candidate['e'])
            ) {
                $key = self::publicKeyFromJwk($candidate['n'], $candidate['e']);
                break;
            }
        }

        if ($key === null) {
            return null;
        }

        $verified = openssl_verify(
            $parts[0] . '.' . $parts[1],
            $signature,
            $key,
            OPENSSL_ALGO_SHA256
        );

        if (
            $verified !== 1
            || ($claims['iss'] ?? null) !== 'https://appleid.apple.com'
            || ($claims['aud'] ?? null) !== $clientId
            || !isset($claims['exp'])
            || !is_numeric($claims['exp'])
            || (int) $claims['exp'] <= time()
            || !isset($claims['nonce'])
            || !hash_equals($nonce, (string) $claims['nonce'])
            || empty($claims['sub'])
        ) {
            return null;
        }

        return $claims;
    }

    private static function decodeJson(string $value): ?array
    {
        $decoded = self::decodeBase64Url($value);
        if ($decoded === null) {
            return null;
        }

        $result = json_decode($decoded, true);
        return is_array($result) ? $result : null;
    }

    private static function decodeBase64Url(string $value): ?string
    {
        $value = strtr($value, '-_', '+/');
        $padding = strlen($value) % 4;
        if ($padding !== 0) {
            $value .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode($value, true);
        return $decoded === false ? null : $decoded;
    }

    private static function publicKeyFromJwk(string $modulus, string $exponent)
    {
        $modulus = self::decodeBase64Url($modulus);
        $exponent = self::decodeBase64Url($exponent);
        if ($modulus === null || $modulus === '' || $exponent === null || $exponent === '') {
            return null;
        }

        $rsaKey = self::derSequence(self::derInteger($modulus) . self::derInteger($exponent));
        $algorithm = hex2bin('300d06092a864886f70d0101010500');
        $subjectPublicKey = "\x03" . self::derLength(strlen($rsaKey) + 1) . "\x00" . $rsaKey;
        $pem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode(self::derSequence($algorithm . $subjectPublicKey)), 64, "\n")
            . "-----END PUBLIC KEY-----\n";

        $key = openssl_pkey_get_public($pem);
        return $key === false ? null : $key;
    }

    private static function derInteger(string $value): string
    {
        if ((ord($value[0]) & 0x80) !== 0) {
            $value = "\x00" . $value;
        }

        return "\x02" . self::derLength(strlen($value)) . $value;
    }

    private static function derSequence(string $value): string
    {
        return "\x30" . self::derLength(strlen($value)) . $value;
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }

        $encoded = '';
        while ($length > 0) {
            $encoded = chr($length & 0xff) . $encoded;
            $length >>= 8;
        }

        return chr(0x80 | strlen($encoded)) . $encoded;
    }
}
