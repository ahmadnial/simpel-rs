<?php

namespace App\Support;

trait OnlyOfficeRequests
{
    private function isAllowedOnlyOfficeUrl(string $url): bool
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $allowedHosts = collect(config('onlyoffice.allowed_hosts', []))
            ->map(fn ($item) => strtolower(trim($item)))
            ->filter();

        return in_array($scheme, ['http', 'https'], true)
            && $host !== ''
            && $allowedHosts->contains($host);
    }

    /**
     * Tanda-tangani payload konfigurasi editor dengan HS256 supaya Document Server mempercayai
     * config yang dikirim front-end (wajib bila JWT diaktifkan di sisi OnlyOffice).
     */
    private function signOnlyOfficeConfig(array $payload, string $secret): string
    {
        $header = $this->base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = $this->base64UrlEncode(json_encode($payload));
        $signature = $this->base64UrlEncode(hash_hmac('sha256', "{$header}.{$body}", $secret, true));

        return "{$header}.{$body}.{$signature}";
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
