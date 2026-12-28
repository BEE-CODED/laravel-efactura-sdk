<?php

declare(strict_types=1);

namespace BeeCoded\EFacturaSdk\Support;

use BeeCoded\EFacturaSdk\Enums\DocumentStandardType;
use BeeCoded\EFacturaSdk\Exceptions\RequestNotSentException;
use BeeCoded\EFacturaSdk\Exceptions\ValidationException;
use Illuminate\Http\Client\Request;

/** @internal Fixed destinations, independent of published or overridden endpoint configuration. */
final class Sandbox
{
    public const string FILING = 'https://api.anaf.ro/test/FCTEL/rest';

    public const string COMPANY = 'https://webservicesp.anaf.ro/api/PlatitorTvaRest/v9/tva';

    private const array DOCUMENT_PATHS = [
        'validate' => '/prod/FCTEL/rest/validare',
        'transform' => '/prod/FCTEL/rest/transformare',
        'verify_signature' => '/api/validate/signature',
    ];

    public static function enabled(bool $fallback = true): bool
    {
        // An OAuth client can be constructed directly with just an HTTP factory and an array.
        if (! function_exists('app') || ! app()->bound('config')) {
            return $fallback;
        }

        return ! in_array(config('efactura-sdk.sandbox', true), [false, 0, '0'], true);
    }

    public static function ensureMode(bool $sandbox): void
    {
        if ($sandbox !== self::enabled()) {
            throw new RequestNotSentException('The sandbox setting changed during the operation.');
        }
    }

    /** Laravel runs global request middleware before the pending request's beforeSending callbacks. */
    public static function matches(Request $request, string $url, string $method): bool
    {
        return $request->method() === strtoupper($method)
            && $request->url() === $url
            && $request->header('Host') === [parse_url($url, PHP_URL_HOST)];
    }

    private static function allowsDocuments(): bool
    {
        return config('efactura-sdk.allow_live_document_services_in_sandbox') === true;
    }

    /** @param  'validate'|'transform'|'verify_signature'  $service */
    public static function checkDocumentService(string $service, mixed $url): void
    {
        if (! self::enabled()) {
            return;
        }

        if (! self::allowsDocuments()) {
            $name = match ($service) {
                'validate' => 'Standalone XML validation',
                'transform' => 'XML to PDF conversion',
                'verify_signature' => 'Signature verification',
            };

            throw new ValidationException($name.' is unavailable in sandbox mode.');
        }

        $path = self::DOCUMENT_PATHS[$service];
        if ($url !== 'https://webservicesp.anaf.ro'.$path && $url !== 'https://api.anaf.ro'.$path) {
            throw new ValidationException("Invalid sandbox endpoint for {$service}.");
        }
    }

    /** Recheck the resolved URL on every attempt, including retries. */
    public static function checkRequest(string $url, string $method): void
    {
        $method = strtoupper($method);
        $post = $method === 'POST';
        if ($post && $url === self::COMPANY) {
            return;
        }

        $path = explode('?', $url, 2)[0];
        $routes = match ($method) {
            'POST' => ['/upload', '/uploadb2c'],
            'GET' => ['/stareMesaj', '/descarcare', '/listaMesajeFactura', '/listaMesajePaginatieFactura'],
            default => [],
        };
        foreach ($routes as $route) {
            if ($path === self::FILING.$route) {
                return;
            }
        }

        if ($post && self::allowsDocuments()) {
            foreach (['https://webservicesp.anaf.ro', 'https://api.anaf.ro'] as $host) {
                if ($url === $host.self::DOCUMENT_PATHS['verify_signature']) {
                    return;
                }
                foreach (DocumentStandardType::cases() as $type) {
                    $standard = '/'.$type->value;
                    $pdf = $host.self::DOCUMENT_PATHS['transform'].$standard;
                    if ($url === $pdf || $url === $pdf.'/DA' || $url === $host.self::DOCUMENT_PATHS['validate'].$standard) {
                        return;
                    }
                }
            }
        }

        throw new RequestNotSentException('Request refused outside the sandbox destinations.');
    }
}
