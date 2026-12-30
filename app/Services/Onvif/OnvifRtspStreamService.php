<?php

namespace App\Services\Onvif;

use App\Models\Camera;
use App\Support\CameraUrl;
use App\Support\OnvifXml;
use App\Support\Strings;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class OnvifRtspStreamService
{
    private const GET_CAPABILITIES_ACTION = 'http://www.onvif.org/ver10/device/wsdl/GetCapabilities';

    private const GET_PROFILES_ACTION = 'http://www.onvif.org/ver10/media/wsdl/GetProfiles';

    private const GET_STREAM_URI_ACTION = 'http://www.onvif.org/ver10/media/wsdl/GetStreamUri';

    /**
     * @return array{device_service_url: string, media_service_url: string, profiles: array<int, array<string, string|null>>}
     */
    public function discover(Camera $camera, int $timeoutSeconds = 5): array
    {
        $deviceServiceUrl = $camera->onvifEndpoint();

        if ($deviceServiceUrl === null) {
            throw new RuntimeException('This camera does not have a usable ONVIF device service URL yet.');
        }

        $credentials = [$camera->username, $camera->password];
        $capabilities = $this->sendSoapRequest(
            $deviceServiceUrl,
            self::GET_CAPABILITIES_ACTION,
            '<tds:GetCapabilities><tds:Category>Media</tds:Category></tds:GetCapabilities>',
            [
                'tds' => 'http://www.onvif.org/ver10/device/wsdl',
            ],
            ...$credentials,
            timeoutSeconds: $timeoutSeconds,
        );

        $mediaServiceUrl = $this->parseMediaServiceUrl($capabilities) ?? $deviceServiceUrl;
        CameraUrl::assertSameHost($mediaServiceUrl, $deviceServiceUrl);
        $profilesResponse = $this->sendSoapRequest(
            $mediaServiceUrl,
            self::GET_PROFILES_ACTION,
            '<trt:GetProfiles />',
            [
                'trt' => 'http://www.onvif.org/ver10/media/wsdl',
                'tt' => 'http://www.onvif.org/ver10/schema',
            ],
            ...$credentials,
            timeoutSeconds: $timeoutSeconds,
        );

        $profiles = [];

        foreach ($this->parseProfiles($profilesResponse) as $profile) {
            $token = $profile['token'] ?? null;

            if (! is_string($token) || $token === '') {
                continue;
            }

            $streamResponse = $this->sendSoapRequest(
                $mediaServiceUrl,
                self::GET_STREAM_URI_ACTION,
                $this->buildGetStreamUriBody($token),
                [
                    'trt' => 'http://www.onvif.org/ver10/media/wsdl',
                    'tt' => 'http://www.onvif.org/ver10/schema',
                ],
                ...$credentials,
                timeoutSeconds: $timeoutSeconds,
            );

            $streamUri = $this->parseStreamUri($streamResponse);

            if ($streamUri === null) {
                continue;
            }

            $streamUri = CameraUrl::withoutCredentials($streamUri);
            CameraUrl::assertRtspFromDevice($streamUri, $deviceServiceUrl);

            $profiles[] = array_merge($profile, [
                'uri' => $streamUri,
                'path' => CameraUrl::profileRtspPath(['uri' => $streamUri]),
            ]);
        }

        return [
            'device_service_url' => $deviceServiceUrl,
            'media_service_url' => $mediaServiceUrl,
            'profiles' => $profiles,
        ];
    }

    /**
     * @param  array<string, string>  $namespaces
     */
    private function sendSoapRequest(
        string $serviceUrl,
        string $action,
        string $body,
        array $namespaces,
        ?string $username = null,
        ?string $password = null,
        int $timeoutSeconds = 5,
    ): ?DOMXPath {
        CameraUrl::assertHttp($serviceUrl);

        try {
            $response = Http::timeout($timeoutSeconds)
                ->connectTimeout($timeoutSeconds)
                ->withOptions(['verify' => true, 'allow_redirects' => false])
                ->accept('application/soap+xml, application/xml, text/xml')
                ->withHeaders([
                    'Content-Type' => 'application/soap+xml; charset=utf-8; action="'.$action.'"',
                    'SOAPAction' => $action,
                    'User-Agent' => 'BigBrotha ONVIF Media Probe',
                ])
                ->withBody($this->buildEnvelope($serviceUrl, $action, $body, $namespaces, $username, $password), 'application/soap+xml; charset=utf-8')
                ->post($serviceUrl);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Unable to reach the ONVIF media service for this camera.', previous: $exception);
        }

        $xpath = OnvifXml::createXPath($response->body());
        $fault = OnvifXml::extractFault($xpath);

        if ($fault !== null) {
            throw new RuntimeException('The ONVIF media service rejected the request: '.$fault);
        }

        if ($response->failed()) {
            $message = 'The ONVIF media service returned HTTP '.$response->status().'.';
            $excerpt = OnvifXml::excerpt($response->body());

            if ($excerpt !== null) {
                $message .= ' Response excerpt: '.$excerpt;
            }

            throw new RuntimeException($message);
        }

        return $xpath;
    }

    /**
     * @param  array<string, string>  $namespaces
     */
    private function buildEnvelope(
        string $serviceUrl,
        string $action,
        string $body,
        array $namespaces,
        ?string $username,
        ?string $password,
    ): string {
        $namespaceString = '';

        foreach ($namespaces as $prefix => $uri) {
            $namespaceString .= PHP_EOL.'    xmlns:'.$prefix.'="'.$uri.'"';
        }

        $messageId = 'urn:uuid:'.Str::uuid()->toString();
        $securityHeader = OnvifXml::buildSecurityHeader($username, $password);
        $escapedServiceUrl = OnvifXml::escapeXml($serviceUrl);

        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope"
    xmlns:a="http://www.w3.org/2005/08/addressing"{$namespaceString}>
    <s:Header>
        <a:Action s:mustUnderstand="1">{$action}</a:Action>
        <a:MessageID>{$messageId}</a:MessageID>
        <a:ReplyTo>
            <a:Address>http://www.w3.org/2005/08/addressing/anonymous</a:Address>
        </a:ReplyTo>
        <a:To s:mustUnderstand="1">{$escapedServiceUrl}</a:To>{$securityHeader}
    </s:Header>
    <s:Body>
        {$body}
    </s:Body>
</s:Envelope>
XML;
    }

    private function buildGetStreamUriBody(string $profileToken): string
    {
        $escapedToken = OnvifXml::escapeXml($profileToken);

        return <<<XML
<trt:GetStreamUri>
    <trt:StreamSetup>
        <tt:Stream>RTP-Unicast</tt:Stream>
        <tt:Transport>
            <tt:Protocol>RTSP</tt:Protocol>
        </tt:Transport>
    </trt:StreamSetup>
    <trt:ProfileToken>{$escapedToken}</trt:ProfileToken>
</trt:GetStreamUri>
XML;
    }

    private function parseMediaServiceUrl(?DOMXPath $xpath): ?string
    {
        if ($xpath === null) {
            return null;
        }

        foreach ([
            '//*[local-name()="Capabilities"]//*[local-name()="Media"]/*[local-name()="XAddr"]',
            '//*[local-name()="Capabilities"]//*[local-name()="Media2"]/*[local-name()="XAddr"]',
        ] as $query) {
            $value = trim((string) $xpath->evaluate('string('.$query.')'));

            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @return array<int, array<string, string|null>>
     */
    private function parseProfiles(?DOMXPath $xpath): array
    {
        if ($xpath === null) {
            return [];
        }

        $nodes = $xpath->query('//*[local-name()="Profiles" or local-name()="Profile"]');

        if ($nodes === false) {
            return [];
        }

        $profiles = [];

        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            $videoEncoder = './*[local-name()="VideoEncoderConfiguration"]';
            $width = trim((string) $xpath->evaluate('string('.$videoEncoder.'/*[local-name()="Resolution"]/*[local-name()="Width"])', $node));
            $height = trim((string) $xpath->evaluate('string('.$videoEncoder.'/*[local-name()="Resolution"]/*[local-name()="Height"])', $node));

            $profiles[] = [
                'token' => Strings::trimOrNull($node->getAttribute('token')),
                'name' => Strings::trimOrNull((string) $xpath->evaluate('string(./*[local-name()="Name"])', $node)),
                'encoding' => Strings::trimOrNull((string) $xpath->evaluate('string('.$videoEncoder.'/*[local-name()="Encoding"])', $node)),
                'resolution' => $width !== '' && $height !== '' ? $width.'x'.$height : null,
                'uri' => null,
                'path' => null,
            ];
        }

        return $profiles;
    }

    private function parseStreamUri(?DOMXPath $xpath): ?string
    {
        if ($xpath === null) {
            return null;
        }

        return Strings::trimOrNull((string) $xpath->evaluate('string(//*[local-name()="MediaUri"]/*[local-name()="Uri"])'));
    }
}
