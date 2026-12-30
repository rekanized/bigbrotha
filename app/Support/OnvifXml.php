<?php

namespace App\Support;

use App\Support\Logging\SensitiveDataRedactor;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Str;
use RuntimeException;

class OnvifXml
{
    public static function assertSafe(string $payload): void
    {
        // Reject DTDs before libxml processes the internal subset. NONET and
        // checking DOMDocument::doctype after parsing are too late for parser bugs.
        if (strlen($payload) > 1024 * 1024
            || str_contains($payload, "\0")
            || ! mb_check_encoding($payload, 'UTF-8')
            || preg_match('/<!DOCTYPE|<!ENTITY/i', $payload)) {
            throw new RuntimeException('The camera returned an unsafe or oversized ONVIF XML response.');
        }
    }

    public static function createXPath(string $payload): ?DOMXPath
    {
        self::assertSafe($payload);
        $document = new DOMDocument;
        $previousState = libxml_use_internal_errors(true);

        try {
            if (! @$document->loadXML($payload, LIBXML_NONET) || $document->doctype !== null) {
                return null;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousState);
        }

        return new DOMXPath($document);
    }

    public static function extractFault(?DOMXPath $xpath): ?string
    {
        if ($xpath === null) {
            return null;
        }

        foreach ([
            '//*[local-name()="Fault"]/*[local-name()="Reason"]/*[local-name()="Text"]',
            '//*[local-name()="Fault"]/*[local-name()="faultstring"]',
            '//*[local-name()="Reason"]/*[local-name()="Text"]',
        ] as $query) {
            $value = trim((string) $xpath->evaluate('string('.$query.')'));

            if ($value !== '') {
                return SensitiveDataRedactor::message($value);
            }
        }

        return null;
    }

    public static function excerpt(string $payload): ?string
    {
        $excerpt = trim(preg_replace('/\s+/', ' ', strip_tags($payload)) ?? '');

        if ($excerpt === '') {
            return null;
        }

        return Str::limit(SensitiveDataRedactor::message($excerpt), 240);
    }

    public static function buildSecurityHeader(?string $username, ?string $password): string
    {
        if ($username === null || $username === '' || $password === null || $password === '') {
            return '';
        }

        $username = self::escapeXml($username);
        $created = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $nonceBytes = random_bytes(16);
        $nonce = base64_encode($nonceBytes);
        $digest = base64_encode(sha1($nonceBytes.$created.$password, true));

        return <<<XML

        <wsse:Security s:mustUnderstand="1"
            xmlns:wsse="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd"
            xmlns:wsu="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-utility-1.0.xsd">
            <wsse:UsernameToken>
                <wsse:Username>{$username}</wsse:Username>
                <wsse:Password Type="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-username-token-profile-1.0#PasswordDigest">{$digest}</wsse:Password>
                <wsse:Nonce EncodingType="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-soap-message-security-1.0#Base64Binary">{$nonce}</wsse:Nonce>
                <wsu:Created>{$created}</wsu:Created>
            </wsse:UsernameToken>
        </wsse:Security>
XML;
    }

    public static function escapeXml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_COMPAT, 'UTF-8');
    }
}
