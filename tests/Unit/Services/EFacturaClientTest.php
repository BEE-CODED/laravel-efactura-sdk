<?php

declare(strict_types=1);

use BeeCoded\EFacturaSdk\Contracts\AnafAuthenticatorInterface;
use BeeCoded\EFacturaSdk\Data\Auth\OAuthTokensData;
use BeeCoded\EFacturaSdk\Data\Invoice\ListMessagesParamsData;
use BeeCoded\EFacturaSdk\Data\Invoice\PaginatedMessagesParamsData;
use BeeCoded\EFacturaSdk\Data\Invoice\UploadOptionsData;
use BeeCoded\EFacturaSdk\Enums\DocumentStandardType;
use BeeCoded\EFacturaSdk\Enums\RateLimitScope;
use BeeCoded\EFacturaSdk\Enums\StandardType;
use BeeCoded\EFacturaSdk\Enums\UploadOutcomeKind;
use BeeCoded\EFacturaSdk\Enums\UploadOutcomeReason;
use BeeCoded\EFacturaSdk\Exceptions\ApiException;
use BeeCoded\EFacturaSdk\Exceptions\AuthenticationException;
use BeeCoded\EFacturaSdk\Exceptions\RequestNotSentException;
use BeeCoded\EFacturaSdk\Exceptions\ValidationException;
use BeeCoded\EFacturaSdk\Services\ApiClients\AnafDetailsClient;
use BeeCoded\EFacturaSdk\Services\ApiClients\EFacturaClient;
use BeeCoded\EFacturaSdk\Services\RateLimiter;
use BeeCoded\EFacturaSdk\Support\UploadOutcome;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;

/**
 * Test helper: EFacturaClient with short lock wait time for faster tests.
 */
class FastLockTimeoutClient extends EFacturaClient
{
    protected function getLockWaitSeconds(): int
    {
        return 1; // 1 second for fast tests
    }
}

/**
 * Build a ConnectionException shaped exactly like the one Laravel raises for a
 * real cURL failure: PendingRequest::marshalConnectionException() wraps Guzzle's
 * ConnectException, preserving its message verbatim and keeping it as $previous.
 */
function curlFailure(int $errno, string $error): ConnectionException
{
    $message = sprintf(
        'cURL error %d: %s (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://api.anaf.ro/test/FCTEL/rest/upload',
        $errno,
        $error
    );

    $guzzle = new ConnectException(
        $message,
        new Request('POST', 'https://api.anaf.ro/test/FCTEL/rest/upload'),
        null,
        ['errno' => $errno, 'error' => $error],
    );

    return new ConnectionException($message, 0, $guzzle);
}

beforeEach(function () {
    // Mock the authenticator and rate limiter
    $this->authenticator = Mockery::mock(AnafAuthenticatorInterface::class);
    $this->rateLimiter = Mockery::mock(RateLimiter::class);
    $this->rateLimiter->shouldReceive('checkGlobal')->andReturn(null)->byDefault();
    $this->rateLimiter->shouldReceive('checkRaspUpload')->andReturn(null)->byDefault();
    $this->rateLimiter->shouldReceive('checkStatusQuery')->andReturn(null)->byDefault();
    $this->rateLimiter->shouldReceive('checkDownload')->andReturn(null)->byDefault();
    $this->rateLimiter->shouldReceive('checkSimpleList')->andReturn(null)->byDefault();
    $this->rateLimiter->shouldReceive('checkPaginatedList')->andReturn(null)->byDefault();
    $this->rateLimiter->shouldReceive('ensureAvailable')->andReturn(null)->byDefault();

    app()->instance(AnafAuthenticatorInterface::class, $this->authenticator);
    app()->instance(RateLimiter::class, $this->rateLimiter);
});

describe('EFacturaClient', function () {
    describe('timeout config', function () {
        // env() hands EFACTURA_TIMEOUT over as a string: under strict_types the float|int
        // return type rejected it, and an empty value must not become Guzzle's 0 (no timeout).
        it('reads a string timeout as a number and falls back to 30 when it is empty', function (mixed $timeout, int|float $expected) {
            config()->set('efactura-sdk.http.timeout', $timeout);

            expect(EFacturaClient::getTimeoutDuration())->toBe($expected)
                ->and(AnafDetailsClient::getTimeoutDuration())->toBe($expected);
        })->with([
            'numeric string' => ['60', 60.0],
            'sub-second float' => [0.5, 0.5],
            'fractional string' => ['2.5', 2.5],
            'empty string' => ['', 30],
            'zero string' => ['0', 30],
            'null' => [null, 30],
        ]);
    });

    describe('debug request logging', function () {
        it('redacts the bearer token from the logged request headers', function () {
            config()->set('efactura-sdk.logging.debug', true);
            $logger = Mockery::spy(LoggerInterface::class);
            Log::shouldReceive('channel')->andReturn($logger);
            Http::fake(['*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="1"/>', 200)]);

            (new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'secret-access-token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            ))->getStatusMessage('12345');

            $logger->shouldHaveReceived('debug')->withArgs(
                fn (string $message, array $context) => ($context['requestHeaders']['Authorization'] ?? null) === '[redacted]'
                    && ! str_contains(json_encode($context) ?: '', 'secret-access-token')
            )->once();
        });
    });

    describe('uploadDocument validation', function () {
        it('throws ValidationException for empty XML', function () {
            Http::fake([
                '*' => Http::response('OK', 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $client->uploadDocument('');
        })->throws(ValidationException::class, 'XML content cannot be empty');

        it('throws ValidationException for whitespace-only XML', function () {
            Http::fake([
                '*' => Http::response('OK', 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $client->uploadDocument('   ');
        })->throws(ValidationException::class, 'XML content cannot be empty');
    });

    describe('getStatusMessage validation', function () {
        it('throws ValidationException for empty upload ID', function () {
            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $client->getStatusMessage('');
        })->throws(ValidationException::class, 'Upload ID cannot be empty');

        it('throws ValidationException for non-numeric upload ID', function () {
            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $client->getStatusMessage('abc123');
        })->throws(ValidationException::class, 'Upload ID must be a numeric string');

        it('surfaces an ANAF 200 + {"eroare"} body through the full client path', function () {
            // The real runtime path the wrapper polls on: JSON 200 with no stare.
            // ANAF's message must reach the caller instead of being dropped.
            Http::fake([
                '*' => Http::response(['eroare' => 'Nu exista niciun mesaj cu id-ul=12345'], 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $response = $client->getStatusMessage('12345');

            expect($response->errors)->toBe(['Nu exista niciun mesaj cu id-ul=12345']);
            expect($response->hasAnafError())->toBeTrue();
            // Still no verdict: the caller must treat this as indeterminate, not failed.
            expect($response->stare)->toBeNull();
            expect($response->isFailed())->toBeFalse();
        });
    });

    describe('downloadDocument validation', function () {
        it('throws ValidationException for empty download ID', function () {
            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $client->downloadDocument('');
        })->throws(ValidationException::class, 'Download ID cannot be empty');

        it('throws ValidationException for non-numeric download ID', function () {
            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $client->downloadDocument('invalid');
        })->throws(ValidationException::class, 'Download ID must be a numeric string');
    });

    describe('getMessages validation', function () {
        it('throws ValidationException for days below minimum', function () {
            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $params = new ListMessagesParamsData(cif: '12345678', days: 0);

            $client->getMessages($params);
        })->throws(ValidationException::class, 'Days must be between 1 and 60');

        it('throws ValidationException for days above maximum', function () {
            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $params = new ListMessagesParamsData(cif: '12345678', days: 100);

            $client->getMessages($params);
        })->throws(ValidationException::class, 'Days must be between 1 and 60');
    });

    describe('the client VAT number', function () {
        it('refuses a malformed VAT number before anything is spent', function (Closure $build) {
            Http::fake();
            $this->rateLimiter->shouldNotReceive('checkGlobal', 'checkRaspUpload', 'ensureAvailable');

            try {
                $build();
                $this->fail('Expected ValidationException');
            } catch (ValidationException $e) {
                expect($e->getMessage())->toBe('CIF is not a valid Romanian CUI or CNP')
                    ->and(UploadOutcome::fromThrowable($e)->kind)->toBe(UploadOutcomeKind::Refused)
                    ->and(UploadOutcome::fromThrowable($e)->reason)->toBe(UploadOutcomeReason::LocalRefusal);
            }
            Http::assertNothingSent();
        })->with([
            'blank' => fn () => new EFacturaClient('', 'token', 'refresh', Carbon::now()->addHour()),
            'leading zero' => fn () => new EFacturaClient('0123', 'token', 'refresh', Carbon::now()->addHour()),
            'prefix only' => fn () => new EFacturaClient('RO', 'token', 'refresh', Carbon::now()->addHour()),
            'fromTokens' => fn () => EFacturaClient::fromTokens('  ', new OAuthTokensData('token', 'refresh', Carbon::now()->addHour())),
        ]);

        it('keeps the canonical CIF', function () {
            expect((new EFacturaClient('RO 1234 5678', 'token', 'refresh', Carbon::now()->addHour()))->getVatNumber())->toBe('12345678');
        });

        it('builds the refresh lock with the SDK key and TTL', function () {
            config()->set('efactura-sdk.http.timeout', 29.5);
            $lock = Mockery::mock(Lock::class);
            Cache::shouldReceive('lock')->once()->with('efactura:token_refresh:12345678', 60)->andReturn($lock);

            expect(EFacturaClient::tokenRefreshLock('12345678'))->toBe($lock);
        });
    });

    describe('input validation before quota', function () {
        it('refuses invalid input before refreshing the token or counting quota', function (Closure $call, string $message) {
            Http::fake();
            $this->authenticator->shouldNotReceive('refreshAccessToken');
            $this->rateLimiter->shouldNotReceive('checkGlobal', 'checkRaspUpload', 'checkStatusQuery', 'checkDownload', 'checkSimpleList', 'checkPaginatedList', 'ensureAvailable');

            $client = new EFacturaClient('12345678', 'token', 'refresh', Carbon::now()->subMinute());

            expect(fn () => $call($client))->toThrow(ValidationException::class, $message);
            Http::assertNothingSent();
        })->with([
            'blank simple-list CIF' => [fn (EFacturaClient $c) => $c->getMessages(new ListMessagesParamsData(cif: '', days: 10)), 'CIF is not a valid Romanian CUI or CNP'],
            'blank paginated CIF' => [fn (EFacturaClient $c) => $c->getMessagesPaginated(new PaginatedMessagesParamsData(
                cif: '   ',
                startTime: Carbon::now()->subDay()->getTimestampMs(),
                endTime: Carbon::now()->getTimestampMs(),
            )), 'CIF is not a valid Romanian CUI or CNP'],
            'leading-zero CIF' => [fn (EFacturaClient $c) => $c->getMessages(new ListMessagesParamsData(cif: 'RO0123', days: 10)), 'CIF is not a valid Romanian CUI or CNP'],
            'blank upload' => [fn (EFacturaClient $c) => $c->uploadDocument(''), 'XML content cannot be empty'],
            'blank B2C upload' => [fn (EFacturaClient $c) => $c->uploadB2CDocument(' '), 'XML content cannot be empty'],
            'non-numeric upload id' => [fn (EFacturaClient $c) => $c->getStatusMessage('abc'), 'Upload ID must be a numeric string'],
            'non-numeric download id' => [fn (EFacturaClient $c) => $c->downloadDocument('x'), 'Download ID must be a numeric string'],
            'zero days' => [fn (EFacturaClient $c) => $c->getMessages(new ListMessagesParamsData(cif: '12345678', days: 0)), 'Days must be between 1 and 60'],
            'page zero' => [fn (EFacturaClient $c) => $c->getMessagesPaginated(new PaginatedMessagesParamsData(
                cif: '12345678',
                startTime: Carbon::now()->subDay()->getTimestampMs(),
                endTime: Carbon::now()->getTimestampMs(),
                page: 0,
            )), 'Page number must be at least 1'],
            '61-day range' => [fn (EFacturaClient $c) => $c->getMessagesPaginated(new PaginatedMessagesParamsData(
                cif: '12345678',
                startTime: Carbon::now()->subDays(61)->getTimestampMs(),
                endTime: Carbon::now()->getTimestampMs(),
            )), 'Time range cannot exceed 60 days'],
            'blank validate' => [function (EFacturaClient $c) {
                config()->set('efactura-sdk.sandbox', false);
                $c->validateXml('', DocumentStandardType::FACT1);
            }, 'XML content cannot be empty'],
            'blank PDF' => [function (EFacturaClient $c) {
                config()->set('efactura-sdk.sandbox', false);
                $c->convertXmlToPdf('', DocumentStandardType::FACT1);
            }, 'XML content cannot be empty'],
        ]);

        it('meters and queries a message list on the canonical CIF', function (Closure $call, string $check, RateLimitScope $scope, string $route) {
            Http::fake(['*' => Http::response(['mesaje' => []])]);
            $this->rateLimiter->shouldReceive($check)->once()->with('12345678');
            $this->rateLimiter->shouldReceive('ensureAvailable')->once()->with($scope, '12345678');

            $call(new EFacturaClient('12345678', 'token', 'refresh', Carbon::now()->addHour()));

            Http::assertSent(function ($request) use ($route) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

                return str_contains($request->url(), $route) && $query['cif'] === '12345678';
            });
        })->with([
            'simple list' => [fn (EFacturaClient $c) => $c->getMessages(new ListMessagesParamsData(cif: 'RO 1234 5678', days: 10)), 'checkSimpleList', RateLimitScope::SimpleList, '/listaMesajeFactura?'],
            'paginated list' => [fn (EFacturaClient $c) => $c->getMessagesPaginated(new PaginatedMessagesParamsData(
                cif: 'RO 1234 5678',
                startTime: Carbon::now()->subDay()->getTimestampMs(),
                endTime: Carbon::now()->getTimestampMs(),
            )), 'checkPaginatedList', RateLimitScope::PaginatedList, '/listaMesajePaginatieFactura?'],
        ]);
    });

    describe('getMessagesPaginated validation', function () {
        it('throws ValidationException for invalid start time', function () {
            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $params = new PaginatedMessagesParamsData(
                cif: '12345678',
                startTime: 0,
                endTime: 1000000000000,
            );

            $client->getMessagesPaginated($params);
        })->throws(ValidationException::class, 'Start time must be a positive timestamp');

        it('throws ValidationException for invalid end time', function () {
            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $params = new PaginatedMessagesParamsData(
                cif: '12345678',
                startTime: 1000000000000,
                endTime: 0,
            );

            $client->getMessagesPaginated($params);
        })->throws(ValidationException::class, 'End time must be a positive timestamp');

        it('throws ValidationException when start time is after end time', function () {
            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $params = new PaginatedMessagesParamsData(
                cif: '12345678',
                startTime: 2000000000000,
                endTime: 1000000000000,
            );

            $client->getMessagesPaginated($params);
        })->throws(ValidationException::class, 'Start time must be before end time');

        it('throws ValidationException for time range exceeding 60 days', function () {
            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $startTime = Carbon::now()->subDays(70)->getTimestampMs();
            $endTime = Carbon::now()->getTimestampMs();

            $params = new PaginatedMessagesParamsData(
                cif: '12345678',
                startTime: $startTime,
                endTime: $endTime,
            );

            $client->getMessagesPaginated($params);
        })->throws(ValidationException::class, 'Time range cannot exceed 60 days');

        it('throws ValidationException for invalid page number', function () {
            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $params = new PaginatedMessagesParamsData(
                cif: '12345678',
                startTime: Carbon::now()->subDay()->getTimestampMs(),
                endTime: Carbon::now()->getTimestampMs(),
                page: 0,
            );

            $client->getMessagesPaginated($params);
        })->throws(ValidationException::class, 'Page number must be at least 1');
    });

    it('keeps invoice XML off standalone services in sandbox before refresh, quota or HTTP', function (Closure $call, ?string $override) {
        if ($override !== null) {
            config()->set("efactura-sdk.endpoints.services.{$override}", 'https://api.anaf.ro/prod/FCTEL/rest/'.$override);
        }
        Http::fake([
            '*/transformare/*' => Http::response('%PDF-1.4'),
            '*' => Http::response(['stare' => 'ok']),
        ]);
        $this->authenticator->shouldNotReceive('refreshAccessToken');
        $this->rateLimiter->shouldNotReceive('checkGlobal');

        $client = new EFacturaClient('12345678', 'token', 'refresh', Carbon::now()->subMinute());

        expect(fn () => $call($client))->toThrow(ValidationException::class, 'sandbox');
        Http::assertNothingSent();
    })->with([
        'invoice' => [fn (EFacturaClient $c) => $c->validateXml('<Invoice/>', DocumentStandardType::FACT1), null],
        'credit note override' => [fn (EFacturaClient $c) => $c->validateXml('<CreditNote/>', DocumentStandardType::FCN), 'validate'],
        'PDF' => [fn (EFacturaClient $c) => $c->convertXmlToPdf('<Invoice/>', DocumentStandardType::FACT1), null],
        'PDF with validation' => [fn (EFacturaClient $c) => $c->convertXmlToPdf('<CreditNote/>', DocumentStandardType::FCN, validate: true), null],
        'PDF override' => [fn (EFacturaClient $c) => $c->convertXmlToPdf('<Invoice/>', DocumentStandardType::FACT1), 'transform'],
        'signature' => [fn (EFacturaClient $c) => $c->verifySignature('<Invoice/>', '<Signature/>'), null],
        'signature override' => [fn (EFacturaClient $c) => $c->verifySignature('<Invoice/>', '<Signature/>'), 'verify_signature'],
    ]);

    it('blocks a production filing base in sandbox before token refresh or quota use', function () {
        config()->set('efactura-sdk.allow_live_document_services_in_sandbox', true);
        config()->set('efactura-sdk.endpoints.api.test', 'https://api.anaf.ro/prod/FCTEL/rest');
        $this->authenticator->shouldNotReceive('refreshAccessToken');
        $this->rateLimiter->shouldNotReceive('checkGlobal');
        Http::fake();

        $client = new EFacturaClient('12345678', 'token', 'refresh', Carbon::now()->subMinute());
        expect(fn () => $client->uploadDocument('<Invoice/>'))
            ->toThrow(fn (RequestNotSentException $e) => expect(UploadOutcome::fromThrowable($e)->kind)->toBe(UploadOutcomeKind::NotSent));
        Http::assertNothingSent();
    });

    describe('service endpoint configuration', function () {
        it('refuses a missing endpoint before refreshing the token or counting quota', function (string $key, Closure $call) {
            config()->set('efactura-sdk.sandbox', false);
            config()->set("efactura-sdk.endpoints.services.{$key}", null);
            $this->authenticator->shouldNotReceive('refreshAccessToken');
            $this->rateLimiter->shouldNotReceive('checkGlobal');
            Http::fake();

            $client = new EFacturaClient('12345678', 'token', 'refresh', Carbon::now()->subMinute());

            expect(fn () => $call($client))->toThrow(ValidationException::class, 'Missing configuration');
            Http::assertNothingSent();
        })->with([
            'validateXml' => ['validate', fn (EFacturaClient $c) => $c->validateXml('<xml/>', DocumentStandardType::FACT1)],
            'verifySignature' => ['verify_signature', fn (EFacturaClient $c) => $c->verifySignature('<xml/>', '<ds:Signature/>')],
            'convertXmlToPdf' => ['transform', fn (EFacturaClient $c) => $c->convertXmlToPdf('<xml/>', DocumentStandardType::FACT1)],
        ]);
    });

    describe('RASP rate limiting', function () {
        it('checks RASP rate limit when uploading RASP documents', function () {
            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header ExecutionStatus="0" index_incarcare="12345"/>', 200),
            ]);

            // Expect checkRaspUpload to be called for RASP standard
            $this->rateLimiter->shouldReceive('checkRaspUpload')
                ->once()
                ->with('12345678');

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $options = new UploadOptionsData(standard: StandardType::RASP);

            $client->uploadDocument('<Invoice/>', $options);
        });

        it('does not check RASP rate limit for UBL documents', function () {
            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header ExecutionStatus="0" index_incarcare="12345"/>', 200),
            ]);

            // checkRaspUpload should NOT be called for UBL
            $this->rateLimiter->shouldNotReceive('checkRaspUpload');

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $options = new UploadOptionsData(standard: StandardType::UBL);

            $client->uploadDocument('<Invoice/>', $options);
        });

        it('checks RASP rate limit for B2C RASP documents', function () {
            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header ExecutionStatus="0" index_incarcare="12345"/>', 200),
            ]);

            // Expect checkRaspUpload to be called
            $this->rateLimiter->shouldReceive('checkRaspUpload')
                ->once()
                ->with('12345678');

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $options = new UploadOptionsData(standard: StandardType::RASP);

            $client->uploadB2CDocument('<Invoice/>', $options);
        });
    });

    describe('upload retry safety (duplicate filing prevention)', function () {
        // ANAF mints a distinct index_incarcare per accepted POST and honours no
        // idempotency key, so an upload retried after the body was already delivered
        // files the same invoice twice. A read timeout is the dangerous case: the
        // document may be sitting in ANAF's queue, accepted, while we see only a stall.

        beforeEach(function () {
            // Retries must not actually sleep during tests.
            config()->set('efactura-sdk.http.retry_delay', 0);
            config()->set('efactura-sdk.http.retry_times', 3);
        });

        it('does NOT retry an upload after a read timeout', function () {
            $attempts = 0;
            Http::fake(function () use (&$attempts) {
                $attempts++;
                // cURL 28: the request WAS sent; ANAF may have accepted it already.
                throw curlFailure(28, 'Operation timed out after 30001 milliseconds with 0 bytes received');
            });

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->uploadDocument('<Invoice/>'))->toThrow(ApiException::class);
            expect($attempts)->toBe(1);
        });

        it('does NOT retry an upload when the server closed without responding', function () {
            $attempts = 0;
            Http::fake(function () use (&$attempts) {
                $attempts++;
                // cURL 52: server accepted the body then hung up. Guzzle still calls
                // this a ConnectException, which is exactly why the class name cannot
                // be trusted as proof the request was never sent.
                throw curlFailure(52, 'Empty reply from server');
            });

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->uploadDocument('<Invoice/>'))->toThrow(ApiException::class);
            expect($attempts)->toBe(1);
        });

        it('does NOT retry a B2C upload after a read timeout', function () {
            $attempts = 0;
            Http::fake(function () use (&$attempts) {
                $attempts++;
                throw curlFailure(28, 'Operation timed out after 30001 milliseconds with 0 bytes received');
            });

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->uploadB2CDocument('<Invoice/>'))->toThrow(ApiException::class);
            expect($attempts)->toBe(1);
        });

        it('DOES retry an upload when DNS resolution failed (nothing was sent)', function () {
            $attempts = 0;
            Http::fake(function () use (&$attempts) {
                $attempts++;
                // cURL 6: no connection was ever established, so no filing happened.
                throw curlFailure(6, 'Could not resolve host: api.anaf.ro');
            });

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->uploadDocument('<Invoice/>'))->toThrow(ApiException::class);
            expect($attempts)->toBe(3);
        });

        it('DOES retry an upload when the connection was refused (nothing was sent)', function () {
            $attempts = 0;
            Http::fake(function () use (&$attempts) {
                $attempts++;
                throw curlFailure(7, 'Failed to connect to api.anaf.ro port 443: Connection refused');
            });

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->uploadDocument('<Invoice/>'))->toThrow(ApiException::class);
            expect($attempts)->toBe(3);
        });

        it('does NOT retry an upload on an unclassifiable transport error', function () {
            // No cURL errno to reason about => cannot prove the request was not sent
            // => must not retry. Correctness beats availability for a legal filing.
            $attempts = 0;
            Http::fake(function () use (&$attempts) {
                $attempts++;
                throw new ConnectionException('Something went wrong');
            });

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->uploadDocument('<Invoice/>'))->toThrow(ApiException::class);
            expect($attempts)->toBe(1);
        });

        it('does NOT retry an upload on a 5xx (ANAF received the document and responded)', function () {
            $attempts = 0;
            Http::fake(function () use (&$attempts) {
                $attempts++;

                return Http::response('Server Error', 500);
            });

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->uploadDocument('<Invoice/>'))->toThrow(ApiException::class);
            expect($attempts)->toBe(1);
        });

        it('still retries reads on a read timeout', function () {
            // Reads have no side effects at ANAF, so availability wins there.
            $attempts = 0;
            Http::fake(function () use (&$attempts) {
                $attempts++;
                throw curlFailure(28, 'Operation timed out after 30001 milliseconds with 0 bytes received');
            });

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->getStatusMessage('12345'))->toThrow(ApiException::class);
            expect($attempts)->toBe(3);
        });

        it('still retries reads on a 5xx', function () {
            $attempts = 0;
            Http::fake(function () use (&$attempts) {
                $attempts++;

                return Http::response('Server Error', 500);
            });

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->getStatusMessage('12345'))->toThrow(ApiException::class);
            expect($attempts)->toBe(3);
        });

        it('consumes global rate limit quota once per HTTP attempt, not once per call', function () {
            // ANAF counts every HTTP request against the global cap, so a retried
            // read must consume a unit per attempt or the SDK under-counts.
            $attempts = 0;
            Http::fake(function () use (&$attempts) {
                $attempts++;

                return Http::response('Server Error', 500);
            });

            $this->rateLimiter->shouldReceive('checkGlobal')->times(3)->andReturn(null);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->getStatusMessage('12345'))->toThrow(ApiException::class);
            expect($attempts)->toBe(3);
        });

        it('consumes the per-message status bucket once per HTTP attempt too', function () {
            // The global bucket is not the only one ANAF meters per request. Counting
            // a retried status poll once leaves status_per_day_message (50/day)
            // under-counted by the retry factor, so ANAF trips the real limit while
            // getRemainingQuota() still reports headroom.
            $attempts = 0;
            Http::fake(function () use (&$attempts) {
                $attempts++;

                return Http::response('Server Error', 500);
            });

            $this->rateLimiter->shouldReceive('checkGlobal')->times(3)->andReturn(null);
            $this->rateLimiter->shouldReceive('checkStatusQuery')->times(3)->with('12345')->andReturn(null);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->getStatusMessage('12345'))->toThrow(ApiException::class);
            expect($attempts)->toBe(3);
        });

        it('charges every HTTP attempt of a provider-limit status read against the provider limit', function () {
            // A retry is another real request on the same counter; it must not fall
            // back to the SDK's lower limit half-way through the read.
            $attempts = 0;
            Http::fake(function () use (&$attempts) {
                $attempts++;

                return Http::response('Server Error', 500);
            });

            $this->rateLimiter->shouldReceive('checkGlobal')->times(3)->andReturn(null);
            $this->rateLimiter->shouldReceive('checkStatusQuery')->times(3)->with('12345', true)->andReturn(null);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->getStatusMessage('12345', useProviderLimit: true))->toThrow(ApiException::class);
            expect($attempts)->toBe(3);
        });

        it('consumes the per-message download bucket once per HTTP attempt', function () {
            // download_per_day_message defaults to 5. Four retried downloads of one
            // message during a 5xx window are 12 real requests but would count as 4.
            $attempts = 0;
            Http::fake(function () use (&$attempts) {
                $attempts++;

                return Http::response('Server Error', 500);
            });

            $this->rateLimiter->shouldReceive('checkGlobal')->times(3)->andReturn(null);
            $this->rateLimiter->shouldReceive('checkDownload')->times(3)->with('999')->andReturn(null);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->downloadDocument('999'))->toThrow(ApiException::class);
            expect($attempts)->toBe(3);
        });

        it('consumes the per-CUI simple-list bucket once per HTTP attempt', function () {
            $attempts = 0;
            Http::fake(function () use (&$attempts) {
                $attempts++;

                return Http::response('Server Error', 500);
            });

            $this->rateLimiter->shouldReceive('checkGlobal')->times(3)->andReturn(null);
            $this->rateLimiter->shouldReceive('checkSimpleList')->times(3)->with('12345678')->andReturn(null);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $params = new ListMessagesParamsData(cif: '12345678', days: 7);

            expect(fn () => $client->getMessages($params))->toThrow(ApiException::class);
            expect($attempts)->toBe(3);
        });

        it('consumes the per-CUI paginated-list bucket once per HTTP attempt', function () {
            $attempts = 0;
            Http::fake(function () use (&$attempts) {
                $attempts++;

                return Http::response('Server Error', 500);
            });

            $this->rateLimiter->shouldReceive('checkGlobal')->times(3)->andReturn(null);
            $this->rateLimiter->shouldReceive('checkPaginatedList')->times(3)->with('12345678')->andReturn(null);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $params = new PaginatedMessagesParamsData(
                cif: '12345678',
                startTime: Carbon::now()->subDays(7)->getTimestampMs(),
                endTime: Carbon::now()->getTimestampMs(),
            );

            expect(fn () => $client->getMessagesPaginated($params))->toThrow(ApiException::class);
            expect($attempts)->toBe(3);
        });

        it('meters a retry only after an attempt that may have reached ANAF', function (array $answers, int $metered, bool $succeeds) {
            $attempt = 0;
            Http::fake(function () use (&$attempt, $answers) {
                $answer = $answers[$attempt++];
                if ($answer === 'dns') {
                    throw curlFailure(6, 'Could not resolve host: api.anaf.ro');
                }

                return $answer === 500
                    ? Http::response('Server Error', 500)
                    : Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="1"/>', 200);
            });
            $this->rateLimiter->shouldReceive('checkGlobal')->times($metered)->andReturn(null);
            $this->rateLimiter->shouldReceive('checkStatusQuery')->times($metered)->with('12345')->andReturn(null);

            $client = new EFacturaClient('12345678', 'token', 'refresh', Carbon::now()->addHour());

            if ($succeeds) {
                expect($client->getStatusMessage('12345')->idDescarcare)->toBe('1');
            } else {
                expect(fn () => $client->getStatusMessage('12345'))->toThrow(RequestNotSentException::class);
            }
            expect($attempt)->toBe(3);
        })->with([
            'dns x3' => [['dns', 'dns', 'dns'], 1, false],
            '500, dns, ok' => [[500, 'dns', 'ok'], 2, true],
        ]);

        it('does not leak one call\'s endpoint bucket into the next call\'s retries', function () {
            config()->set('efactura-sdk.sandbox', false);
            // The retry hook has to be re-armed per logical call. A status poll that
            // retried must not keep charging checkStatusQuery while a later
            // validateXml (a global-only endpoint) retries.
            Http::fake(fn () => Http::response('Server Error', 500));

            $this->rateLimiter->shouldReceive('checkGlobal')->andReturn(null);
            // Exactly the 3 attempts of the FIRST call - never re-armed for the second.
            $this->rateLimiter->shouldReceive('checkStatusQuery')->times(3)->andReturn(null);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->getStatusMessage('12345'))->toThrow(ApiException::class);
            expect(fn () => $client->validateXml('<Invoice/>', DocumentStandardType::FACT1))
                ->toThrow(ApiException::class);
        });
    });

    describe('BOM-prefixed XML answers', function () {
        it('reads the index from a BOM-prefixed XML upload answer', function () {
            Http::fake(['*' => Http::response("\u{FEFF}<?xml version=\"1.0\"?><header ExecutionStatus=\"0\" index_incarcare=\"12345\"/>", 200)]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect($client->uploadDocument('<Invoice/>')->indexIncarcare)->toBe('12345');
        });

        it('reads a BOM-prefixed XML status answer', function () {
            Http::fake(['*' => Http::response("\u{FEFF}<?xml version=\"1.0\"?><header stare=\"ok\" id_descarcare=\"12345\"/>", 200)]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect($client->getStatusMessage('12345')->idDescarcare)->toBe('12345');
        });

        it('parses a JSON status answer through a subclass\'s decodeJson override', function () {
            Http::fake(['*' => Http::response('not json', 200)]);

            $client = new class(vatNumber: '12345678', accessToken: 'token', refreshToken: 'refresh', expiresAt: Carbon::now()->addHour()) extends EFacturaClient
            {
                protected static function decodeJson(Response $response): mixed
                {
                    return ['stare' => 'ok', 'id_descarcare' => '9'];
                }
            };

            expect($client->getStatusMessage('12345')->idDescarcare)->toBe('9');
        });
    });

    describe('upload answer with an unrecognised ExecutionStatus', function () {
        it('returns the index with a null status', function (mixed $body) {
            Http::fake(['*' => Http::response($body, 200)]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $result = $client->uploadDocument('<Invoice/>');

            expect($result->executionStatus)->toBeNull();
            expect($result->isSuccessful())->toBeFalse();
            expect($result->isFailed())->toBeFalse();
            expect($result->indexIncarcare)->toBe('12345');
        })->with([
            'XML header without ExecutionStatus' => '<?xml version="1.0"?><header index_incarcare="12345"/>',
            'XML header with ExecutionStatus 9' => '<?xml version="1.0"?><header ExecutionStatus="9" index_incarcare="12345"/>',
            'JSON without ExecutionStatus' => [['index_incarcare' => '12345']],
            // Was read as Success through an (int) cast.
            'JSON with non-numeric ExecutionStatus' => [['ExecutionStatus' => 'abc', 'index_incarcare' => '12345']],
        ]);
    });

    describe('authentication error context preservation', function () {
        it('preserves API exception context when converting to AuthenticationException', function (Closure $request) {
            // Create a mock that throws ApiException with context on 401
            Http::fake([
                '*' => Http::response(['error' => 'Unauthorized'], 401),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            try {
                $request($client);
                $this->fail('Expected AuthenticationException');
            } catch (AuthenticationException $e) {
                // The previous exception should be the ApiException
                expect($e->getPrevious())->toBeInstanceOf(ApiException::class)
                    // The message should indicate auth failure
                    ->and($e->getMessage())->toContain('Authentication failed')
                    ->and($e->getCode())->toBe(401)
                    ->and($e->context)->toBe($e->getPrevious()->context)
                    ->and($e->context)->toHaveKey('route');
            }
        })->with([
            'status (call)' => [fn (EFacturaClient $client) => $client->getStatusMessage('12345')],
            'upload (callRaw)' => [fn (EFacturaClient $client) => $client->uploadDocument('<Invoice/>')],
            'validate (callRaw to a URL)' => [function (EFacturaClient $client) {
                config()->set('efactura-sdk.sandbox', false);
                config()->set('efactura-sdk.endpoints.services.validate', 'https://api.anaf.ro/prod/FCTEL/rest/validare');
                $client->validateXml('<Invoice/>', DocumentStandardType::FACT1);
            }],
        ]);

        it('keeps a 401 from a service that got no token as an ApiException', function () {
            config()->set('efactura-sdk.sandbox', false);
            Http::fake(['*' => Http::response(['error' => 'Unauthorized'], 401)]);

            expect(fn () => (new EFacturaClient('12345678', 'token', 'refresh', Carbon::now()->addHour()))->validateXml('<Invoice/>', DocumentStandardType::FACT1))
                ->toThrow(fn (ApiException $e) => expect($e)->not->toBeInstanceOf(AuthenticationException::class)
                    ->and($e->statusCode)->toBe(401));
        });
    });

    describe('UploadOptionsData integration', function () {
        it('sends the upload to its route with exactly the expected query', function (string $method, ?UploadOptionsData $options, string $route, array $query) {
            Http::fake(['*' => Http::response('<?xml version="1.0"?><header ExecutionStatus="0" index_incarcare="12345"/>', 200)]);

            (new EFacturaClient('12345678', 'token', 'refresh', Carbon::now()->addHour()))->{$method}('<Invoice/>', $options);

            Http::assertSent(function ($request) use ($route, $query) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $sent);

                return parse_url($request->url(), PHP_URL_PATH) === '/test/FCTEL/rest/'.$route && $sent === $query;
            });
        })->with([
            'upload, no options' => ['uploadDocument', null, 'upload', ['standard' => 'UBL', 'cif' => '12345678']],
            'B2C, no options' => ['uploadB2CDocument', null, 'uploadb2c', ['standard' => 'UBL', 'cif' => '12345678']],
            'upload, every option' => ['uploadDocument', new UploadOptionsData(standard: StandardType::RASP, extern: true, selfBilled: true, executare: true), 'upload',
                ['standard' => 'RASP', 'cif' => '12345678', 'extern' => 'DA', 'autofactura' => 'DA', 'executare' => 'DA']],
            'B2C, every option' => ['uploadB2CDocument', new UploadOptionsData(standard: StandardType::RASP, extern: true, selfBilled: true, executare: true), 'uploadb2c',
                ['standard' => 'RASP', 'cif' => '12345678', 'extern' => 'DA', 'autofactura' => 'DA', 'executare' => 'DA']],
        ]);
    });

    describe('convertXmlToPdf error handling', function () {
        beforeEach(function () {
            config()->set('efactura-sdk.sandbox', false);
        });

        it("surfaces ANAF's eroare from a non-2xx PDF answer", function () {
            // Configure the transform endpoint
            config()->set('efactura-sdk.endpoints.services.transform', 'https://api.example.com/transform');

            Http::fake([
                '*' => Http::response(
                    ['eroare' => 'Invalid XML format', 'code' => 'ERR001'],
                    400,
                    ['Content-Type' => 'application/json']
                ),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $client->convertXmlToPdf('<Invoice/>', DocumentStandardType::FACT1);
        })->throws(ApiException::class, 'Invalid XML format');

        it("reads ANAF's reason past a blank message in a 2xx JSON error", function (mixed $message) {
            config()->set('efactura-sdk.endpoints.services.transform', 'https://api.example.com/transform');
            Http::fake(['*' => Http::response(['message' => $message, 'eroare' => 'Fisierul nu este valid'], 200, ['Content-Type' => 'application/json'])]);

            expect(fn () => (new EFacturaClient('12345678', 'token', 'refresh', Carbon::now()->addHour()))->convertXmlToPdf('<Invoice/>', DocumentStandardType::FACT1))
                ->toThrow(fn (ApiException $e) => expect($e->getMessage())->toBe('Fisierul nu este valid'));
        })->with(['blank' => [''], 'false' => [false]]);

        it('throws ApiException when JSON response is invalid/null', function () {
            // Configure the transform endpoint
            config()->set('efactura-sdk.endpoints.services.transform', 'https://api.example.com/transform');

            // Return a response with 200 status, JSON content-type but empty body that json() returns null
            // The 200 status is needed so it passes BaseApiClient's success check and reaches convertXmlToPdf's null handling
            Http::fake([
                '*' => Http::response(
                    '',
                    200,
                    ['Content-Type' => 'application/json']
                ),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $client->convertXmlToPdf('<Invoice/>', DocumentStandardType::FACT1);
        })->throws(ApiException::class, 'PDF conversion failed with invalid JSON response');

        it('refuses a 2xx body that is not a PDF', function (string $body, string $contentType, string $message) {
            config()->set('efactura-sdk.endpoints.services.transform', 'https://api.example.com/transform');
            Http::fake(['*' => Http::response($body, 200, ['Content-Type' => $contentType])]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->convertXmlToPdf('<Invoice/>', DocumentStandardType::FACT1))
                ->toThrow(fn (ApiException $e) => expect($e->getMessage())->toContain($message)
                    ->and($e->statusCode)->toBe(200));
        })->with([
            'HTML maintenance page' => ['<html><body>Mentenanta</body></html>', 'text/html', 'ANAF did not return a PDF'],
            'JSON error without a JSON content type' => ['{"eroare":"XML invalid"}', 'text/plain', 'XML invalid'],
            'BOM-prefixed JSON error without a JSON content type' => ["\u{FEFF}\n{\"eroare\":\"XML invalid\"}", 'text/plain', 'XML invalid'],
        ]);

        it('returns PDF binary when response is successful', function () {
            // Configure the transform endpoint
            config()->set('efactura-sdk.endpoints.services.transform', 'https://api.example.com/transform');

            $pdfContent = '%PDF-1.4 fake pdf content';

            Http::fake([
                '*' => Http::response(
                    $pdfContent,
                    200,
                    ['Content-Type' => 'application/pdf']
                ),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $result = $client->convertXmlToPdf('<Invoice/>', DocumentStandardType::FACT1);

            expect($result)->toBe($pdfContent);
        });
    });

    describe('downloadDocument body inspection', function () {
        // ANAF is known to answer 200 + a JSON error body on other endpoints
        // (listaMesaje errors arrive as 200 + "eroare"). If /descarcare ever does
        // the same, an unchecked 2xx body means saveTo('invoice.zip') writes JSON
        // into a file every downstream consumer will treat as a ZIP.

        it('throws instead of returning a JSON error body as a ZIP', function () {
            Http::fake([
                '*' => Http::response(
                    ['eroare' => 'Nu existe niciun mesaj cu id-ul=12345'],
                    200,
                    ['Content-Type' => 'application/json']
                ),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->downloadDocument('12345'))
                ->toThrow(fn (ApiException $e) => expect($e->getMessage())->toContain('Nu existe niciun mesaj cu id-ul=12345')
                    ->and($e->statusCode)->toBe(200));
        });

        it('reads ANAF\'s message from a BOM-prefixed JSON error body', function () {
            Http::fake(['*' => Http::response("\u{FEFF}{\"eroare\":\"Id_descarcare cu BOM\"}", 200, ['Content-Type' => 'application/json'])]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $client->downloadDocument('12345');
        })->throws(ApiException::class, 'Id_descarcare cu BOM');

        it('detects a BOM-prefixed JSON error body sent as text/plain', function () {
            Http::fake(['*' => Http::response("\u{FEFF}{\"eroare\":\"Id_descarcare text cu BOM\"}", 200, ['Content-Type' => 'text/plain'])]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $client->downloadDocument('12345');
        })->throws(ApiException::class, 'Id_descarcare text cu BOM');

        it('checks a download body through a subclass\'s decodeJson override', function () {
            Http::fake(['*' => Http::response('not json', 200, ['Content-Type' => 'application/json'])]);

            $client = new class(vatNumber: '12345678', accessToken: 'token', refreshToken: 'refresh', expiresAt: Carbon::now()->addHour()) extends EFacturaClient
            {
                protected static function decodeJson(Response $response): mixed
                {
                    return ['eroare' => 'decoded by subclass'];
                }
            };

            // Without the override the guard sees no JSON and reports "did not return a ZIP archive".
            $client->downloadDocument('12345');
        })->throws(ApiException::class, 'decoded by subclass');

        it('falls back to the default message for a blank JSON error on a 2xx download', function () {
            Http::fake(['*' => Http::response('{"eroare":""}', 200, ['Content-Type' => 'application/json'])]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $client->downloadDocument('12345');
        })->throws(ApiException::class, 'No error message in API response');

        it('detects a JSON error body even without a JSON content-type', function () {
            Http::fake([
                '*' => Http::response(
                    '{"eroare":"Id_descarcare cu id=12345 nu exista"}',
                    200,
                    ['Content-Type' => 'application/octet-stream']
                ),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $client->downloadDocument('12345');
        })->throws(ApiException::class, 'Id_descarcare cu id=12345 nu exista');

        it('rejects a body that is not a ZIP archive', function () {
            // e.g. an HTML maintenance page served with a 200.
            Http::fake([
                '*' => Http::response('<html><body>Service unavailable</body></html>', 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect(fn () => $client->downloadDocument('12345'))
                ->toThrow(fn (ApiException $e) => expect($e->getMessage())->toContain('did not return a ZIP archive')
                    ->and($e->statusCode)->toBe(200));
        });

        it('returns the download when the body is a real ZIP', function () {
            // "PK\x03\x04" - the local file header signature every ZIP starts with.
            $zip = "PK\x03\x04".str_repeat("\x00", 26).'invoice-content';

            Http::fake([
                '*' => Http::response($zip, 200, [
                    'Content-Type' => 'application/zip',
                    'Content-Disposition' => 'attachment; filename="12345.zip"',
                ]),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $result = $client->downloadDocument('12345');

            expect($result->content)->toBe($zip);
            expect($result->filename)->toBe('12345.zip');
        });

        it('keeps only the base name of the suggested filename', function (string $header, ?string $expected) {
            Http::fake(['*' => Http::response("PK\x03\x04zip", 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => "attachment; filename=\"{$header}\""])]);

            expect((new EFacturaClient('12345678', 'token', 'refresh', Carbon::now()->addHour()))->downloadDocument('12345')->filename)->toBe($expected);
        })->with([
            'parent path' => ['../../.env', '.env'],
            'windows path' => ['..\\..\\x.zip', 'x.zip'],
            'dot dot' => ['..', null],
            'root' => ['/', null],
            'plain name' => ['document.zip', 'document.zip'],
        ]);

        it('reads download headers whatever their case', function (array $headers, string $property, string|int|null $expected) {
            Http::fake(['*' => Http::response("PK\x03\x04data", 200, $headers)]);

            expect((new EFacturaClient('12345678', 'token', 'refresh', Carbon::now()->addHour()))->downloadDocument('123')->{$property})->toBe($expected);
        })->with([
            'mixed-case names' => [['Content-type' => 'application/zip', 'Content-disposition' => 'attachment; filename=5001.zip'], 'filename', '5001.zip'],
            'filename* only' => [['Content-Disposition' => "attachment; filename*=UTF-8''5001.zip"], 'filename', null],
            'bad Content-Length' => [['Content-Length' => 'abc'], 'contentLength', 8],
        ]);

        it('accepts an empty ZIP archive', function () {
            // "PK\x05\x06" - end-of-central-directory, i.e. a valid empty archive.
            $emptyZip = "PK\x05\x06".str_repeat("\x00", 18);

            Http::fake([
                '*' => Http::response($emptyZip, 200, ['Content-Type' => 'application/zip']),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect($client->downloadDocument('12345')->content)->toBe($emptyZip);
        });
    });

    describe('validation failure details', function () {
        // ANAF's validare service reports *why* a document is invalid in
        // Messages[].message, with a trace_id for support tickets:
        //   {"stare":"nok","Messages":[{"message":"E: ..."}],"trace_id":...}
        // Dropping those leaves the caller knowing only that the XML is bad.

        beforeEach(function () {
            config()->set('efactura-sdk.sandbox', false);
            config()->set('efactura-sdk.endpoints.services.validate', 'https://api.example.com/validare');
            config()->set('efactura-sdk.endpoints.services.verify_signature', 'https://api.example.com/verificare');
        });

        it('maps ANAF Messages[].message into errors', function () {
            Http::fake([
                '*' => Http::response([
                    'stare' => 'nok',
                    'Messages' => [
                        ['message' => 'E: validare fisier xml: linia 12: element lipsa'],
                        ['message' => 'E: BR-CO-15: valoarea totala nu corespunde'],
                    ],
                    'trace_id' => '8321634512',
                ], 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $result = $client->validateXml('<Invoice/>', DocumentStandardType::FACT1);

            expect($result->valid)->toBeFalse();
            expect($result->errors)->toBe([
                'E: validare fisier xml: linia 12: element lipsa',
                'E: BR-CO-15: valoarea totala nu corespunde',
            ]);
        });

        it('surfaces trace_id as info for support tickets', function () {
            Http::fake([
                '*' => Http::response([
                    'stare' => 'nok',
                    'Messages' => [['message' => 'E: ceva']],
                    'trace_id' => '8321634512',
                ], 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect($client->validateXml('<Invoice/>', DocumentStandardType::FACT1)->info)->toBe('8321634512');
        });

        it('stringifies a numeric trace_id', function () {
            // Observed as both a quoted string and a bare number in the wild.
            Http::fake([
                '*' => Http::response([
                    'stare' => 'ok',
                    'trace_id' => 8321634512,
                ], 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $result = $client->validateXml('<Invoice/>', DocumentStandardType::FACT1);

            expect($result->valid)->toBeTrue();
            expect($result->info)->toBe('8321634512');
        });

        it('accepts plain-string Messages entries defensively', function () {
            Http::fake([
                '*' => Http::response([
                    'stare' => 'nok',
                    'Messages' => ['E: mesaj simplu'],
                ], 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect($client->validateXml('<Invoice/>', DocumentStandardType::FACT1)->errors)->toBe(['E: mesaj simplu']);
        });

        it('still maps the legacy Errors key', function () {
            Http::fake([
                '*' => Http::response([
                    'stare' => 'nok',
                    'Errors' => ['legacy error'],
                ], 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect($client->validateXml('<Invoice/>', DocumentStandardType::FACT1)->errors)->toBe(['legacy error']);
        });

        it('still maps the legacy eroare key', function () {
            Http::fake([
                '*' => Http::response([
                    'stare' => 'nok',
                    'eroare' => 'eroare simpla',
                ], 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            expect($client->validateXml('<Invoice/>', DocumentStandardType::FACT1)->errors)->toBe(['eroare simpla']);
        });

        it('leaves errors null on a clean validation', function () {
            Http::fake([
                '*' => Http::response(['stare' => 'ok'], 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $result = $client->validateXml('<Invoice/>', DocumentStandardType::FACT1);

            expect($result->valid)->toBeTrue();
            expect($result->errors)->toBeNull();
        });

        // ANAF documents no answer for the signature service: these bodies are made up to
        // pin the SDK's reading, not ANAF's shape.
        it('keeps the raw text of a verifySignature answer in an unknown shape', function (string $body, ?string $details) {
            Http::fake(['*' => Http::response($body, 200, ['Content-Type' => 'application/json'])]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );
            $result = $client->verifySignature('<Invoice/>', '<ds:Signature/>');

            expect([$result->valid, $result->details, $result->info, $result->errors])->toBe([false, $details, null, null]);
        })->with([
            'an unknown key' => ['{"rezultat":"Semnatura nu a putut fi validata"}', '{"rezultat":"Semnatura nu a putut fi validata"}'],
            // Cut at 500 bytes, never inside a UTF-8 character: "ș" is two bytes at 499-500.
            'a long answer' => [$long = '{"r":"'.str_repeat('a', 493).'ș'.str_repeat('b', 100).'"}', substr($long, 0, 499)],
        ]);

        it('throws for a verifySignature answer that is not a JSON object', function () {
            Http::fake(['*' => Http::response('Semnatura valida', 200, ['Content-Type' => 'text/plain'])]);

            expect(fn () => (new EFacturaClient('12345678', 'token', 'refresh', Carbon::now()->addHour()))->verifySignature('<Invoice/>', '<ds:Signature/>'))
                ->toThrow(fn (ApiException $e) => expect($e->getMessage())->toBe('Unable to parse validation response')
                    ->and($e->statusCode)->toBe(200));
        });

        it('reads a verifySignature answer in a validare shape with the validare parser', function () {
            Http::fake(['*' => Http::response(['Messages' => [['message' => 'E: semnatura invalida']]], 200)]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );
            $result = $client->verifySignature('<Invoice/>', '<ds:Signature/>');

            expect([$result->valid, $result->details, $result->errors])->toBe([false, null, ['E: semnatura invalida']]);
        });

        it('reports Messages in the convertXmlToPdf error branch', function () {
            config()->set('efactura-sdk.endpoints.services.transform', 'https://api.example.com/transformare');

            Http::fake([
                '*' => Http::response(
                    ['stare' => 'nok', 'Messages' => [['message' => 'E: XML invalid pentru transformare']]],
                    200,
                    ['Content-Type' => 'application/json']
                ),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $client->convertXmlToPdf('<Invoice/>', DocumentStandardType::FACT1);
        })->throws(ApiException::class, 'E: XML invalid pentru transformare');
    });

    describe('token refresh race condition handling', function () {
        it('throws AuthenticationException on lock timeout', function () {
            // Set up an expired token so it needs refresh
            $expiredTime = Carbon::now()->subMinutes(5);

            // Acquire the lock to simulate another process holding it
            $lockKey = 'efactura:token_refresh:12345678';
            $lock = Cache::lock($lockKey, 30);
            $lock->acquire();

            try {
                // Use FastLockTimeoutClient with 1-second lock wait for fast test
                $client = new FastLockTimeoutClient(
                    vatNumber: '12345678',
                    accessToken: 'expired-token',
                    refreshToken: 'refresh',
                    expiresAt: $expiredTime,
                );

                Http::fake([
                    '*' => Http::response('<?xml version="1.0"?><header stare="ok"/>', 200),
                ]);

                // Try to make an authenticated request which triggers token refresh
                // This should timeout quickly because the lock is held and wait time is 1 second
                $client->getStatusMessage('12345');
                $this->fail('A held refresh lock must time out with AuthenticationException.');
            } catch (AuthenticationException $e) {
                expect($e->getMessage())->toContain('Token refresh lock timeout')
                    ->and($e->getCode())->toBe(0)
                    ->and($e->getPrevious())->toBeInstanceOf(LockTimeoutException::class);
                Http::assertNothingSent();
            } finally {
                // Always release the lock
                $lock->release();
            }
        });

        it('refreshes token successfully when lock is available', function () {
            // Set up an expired token
            $expiredTime = Carbon::now()->subMinutes(5);

            // Mock the authenticator to return new tokens
            $this->authenticator->shouldReceive('refreshAccessToken')
                ->once()
                ->andReturn(new OAuthTokensData(
                    accessToken: 'new-access-token',
                    refreshToken: 'new-refresh-token',
                    expiresAt: Carbon::now()->addHour(),
                ));

            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'expired-token',
                refreshToken: 'refresh',
                expiresAt: $expiredTime,
            );

            // This should trigger token refresh and succeed
            $result = $client->getStatusMessage('12345');

            expect($client->wasTokenRefreshed())->toBeTrue();
        });

        it('refreshes a token that would expire before the last retry is sent', function () {
            // 2 retries x (60 s timeout + 5 s delay) + 30 s: a 160 s buffer.
            config()->set('efactura-sdk.http.timeout', 60);
            config()->set('efactura-sdk.http.retry_times', 3);
            config()->set('efactura-sdk.http.retry_delay', 5);
            $this->authenticator->shouldReceive('refreshAccessToken')->once()->andReturn(new OAuthTokensData('new-access-token', 'new-refresh-token', Carbon::now()->addHour()));
            Http::fake(['*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200)]);

            $client = new EFacturaClient('12345678', 'old-access-token', 'refresh', Carbon::now()->addSeconds(150));
            $client->getStatusMessage('12345');

            expect($client->wasTokenRefreshed())->toBeTrue();
            Http::assertSent(fn ($request) => $request->header('Authorization') === ['Bearer new-access-token']);
        });

        it('does not refresh when its own token is still valid', function () {
            // Was named "skips refresh when another process already refreshed token"
            // and claimed to cover the post-lock re-check -- but it passes a VALID
            // token, so getValidAccessToken() returns at the fast path and the lock
            // branch is never entered. It only ever proved "valid token => no
            // refresh". Renamed to what it actually asserts; the post-lock re-check
            // is covered by the 'concurrent token refresh' group below.
            $validTime = Carbon::now()->addHour();

            $this->authenticator->shouldNotReceive('refreshAccessToken');

            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'valid-token',
                refreshToken: 'refresh',
                expiresAt: $validTime,  // Token is valid
            );

            // This should NOT trigger refresh because token is valid
            $result = $client->getStatusMessage('12345');

            expect($client->wasTokenRefreshed())->toBeFalse();
        });
    });

    describe('concurrent token refresh (rotated refresh token)', function () {
        // ANAF rotates refresh tokens: once used, the old one is dead. Two workers
        // built from the same persisted tokens race here. A refreshes; B blocks on
        // the lock; B then wakes with only its own stale in-memory copy. Re-checking
        // $this->expiresAt at that point is a provable no-op -- nothing mutates it
        // while blocked. So B refreshes with A's already-spent refresh token, which
        // fails and can invalidate A's grant too. The client needs to re-read the
        // persisted tokens after acquiring the lock.

        it('adopts tokens another worker persisted instead of refreshing again', function () {
            $expiredTime = Carbon::now()->subMinutes(5);

            // What worker A refreshed and wrote to the store while B was blocked.
            $persisted = new OAuthTokensData(
                accessToken: 'rotated-access-token',
                refreshToken: 'rotated-refresh-token',
                expiresAt: Carbon::now()->addHour(),
            );

            // B must NOT refresh: A's rotation already produced a valid token, and
            // B's in-memory refresh token is now dead.
            $this->authenticator->shouldNotReceive('refreshAccessToken');

            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'stale-access-token',
                refreshToken: 'already-used-refresh-token',
                expiresAt: $expiredTime,
                tokenReloader: fn () => $persisted,
            );

            $client->getStatusMessage('12345');

            expect($client->getTokens()->accessToken)->toBe('rotated-access-token');
            // We adopted persisted tokens rather than minting new ones, so there is
            // nothing for the caller to write back.
            expect($client->wasTokenRefreshed())->toBeFalse();

            Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer rotated-access-token'));
        });

        it('refreshes using the reloaded refresh token, never its own stale one', function () {
            // The persisted tokens are expired too, so a refresh is still needed --
            // but it must use the freshest refresh token, not the spent in-memory one.
            $persisted = new OAuthTokensData(
                accessToken: 'newer-but-expired-access-token',
                refreshToken: 'newer-refresh-token',
                expiresAt: Carbon::now()->subMinute(),
            );

            $this->authenticator->shouldReceive('refreshAccessToken')
                ->once()
                ->with('newer-refresh-token')
                ->andReturn(new OAuthTokensData(
                    accessToken: 'final-access-token',
                    refreshToken: 'final-refresh-token',
                    expiresAt: Carbon::now()->addHour(),
                ));

            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'stale-access-token',
                refreshToken: 'already-used-refresh-token',
                expiresAt: Carbon::now()->subMinutes(5),
                tokenReloader: fn () => $persisted,
            );

            $client->getStatusMessage('12345');

            expect($client->getTokens()->accessToken)->toBe('final-access-token');
            expect($client->wasTokenRefreshed())->toBeTrue();
        });

        it('normalises an immutable expiresAt coming back from the reloader', function () {
            // Wrapper packages hydrate expires_at from the DB, which is a
            // CarbonImmutable under Date::use(CarbonImmutable::class).
            $persisted = new OAuthTokensData(
                accessToken: 'rotated-access-token',
                refreshToken: 'rotated-refresh-token',
                expiresAt: CarbonImmutable::now()->addHour(),
            );

            $this->authenticator->shouldNotReceive('refreshAccessToken');

            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'stale-access-token',
                refreshToken: 'already-used-refresh-token',
                expiresAt: Carbon::now()->subMinutes(5),
                tokenReloader: fn () => $persisted,
            );

            $client->getStatusMessage('12345');

            expect($client->getTokens()->expiresAt)->toBeInstanceOf(Carbon::class);
        });

        it('falls back to its own tokens when the reloader returns null', function () {
            $this->authenticator->shouldReceive('refreshAccessToken')
                ->once()
                ->with('own-refresh-token')
                ->andReturn(new OAuthTokensData(
                    accessToken: 'new-access-token',
                    refreshToken: 'new-refresh-token',
                    expiresAt: Carbon::now()->addHour(),
                ));

            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'stale-access-token',
                refreshToken: 'own-refresh-token',
                expiresAt: Carbon::now()->subMinutes(5),
                tokenReloader: fn () => null,
            );

            $client->getStatusMessage('12345');

            expect($client->wasTokenRefreshed())->toBeTrue();
        });

        it('refreshes nothing when the reloader throws', function () {
            // The store's tokens are unknown: our own refresh token may already be spent by another worker.
            $this->authenticator->shouldNotReceive('refreshAccessToken');
            Http::fake();

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'stale-access-token',
                refreshToken: 'own-refresh-token',
                expiresAt: Carbon::now()->subMinutes(5),
                tokenReloader: fn () => throw new RuntimeException('database is down'),
            );

            expect(fn () => $client->getStatusMessage('12345'))
                ->toThrow(fn (AuthenticationException $e) => expect($e->getCode())->toBe(0));
            Http::assertNothingSent();
            expect($client->wasTokenRefreshed())->toBeFalse();
        });

        it('does not consult the reloader when the token is still valid', function () {
            // The fast path must stay allocation-free: no store hit per API call.
            $reloaderCalls = 0;

            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'valid-token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
                tokenReloader: function () use (&$reloaderCalls) {
                    $reloaderCalls++;

                    return null;
                },
            );

            $client->getStatusMessage('12345');

            expect($reloaderCalls)->toBe(0);
        });

        it('accepts a reloader via fromTokens', function () {
            $persisted = new OAuthTokensData(
                accessToken: 'rotated-access-token',
                refreshToken: 'rotated-refresh-token',
                expiresAt: Carbon::now()->addHour(),
            );

            $this->authenticator->shouldNotReceive('refreshAccessToken');

            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200),
            ]);

            $client = EFacturaClient::fromTokens(
                '12345678',
                new OAuthTokensData(
                    accessToken: 'stale-access-token',
                    refreshToken: 'already-used-refresh-token',
                    expiresAt: Carbon::now()->subMinutes(5),
                ),
                $this->authenticator,
                fn () => $persisted,
            );

            $client->getStatusMessage('12345');

            expect($client->getTokens()->accessToken)->toBe('rotated-access-token');
        });

        it('does not clobber tokens it minted itself with the store\'s spent ones', function () {
            // The reloader reads a store the caller has NOT written back to yet: the
            // README's own pattern persists only AFTER the call returns
            // (`if ($client->wasTokenRefreshed()) { persist }`), so this window always
            // exists. A long-lived client (a batch worker) then refreshes a SECOND
            // time later in the same run -- and must not adopt the store's copy of the
            // refresh token it has already spent.
            Carbon::setTestNow(Carbon::create(2024, 6, 15, 12, 0, 0));

            // The store still holds the ORIGINAL pair. Nobody has persisted since.
            $persisted = new OAuthTokensData(
                accessToken: 'orig-access',
                refreshToken: 'orig-refresh',
                expiresAt: Carbon::now()->subMinutes(5),
            );

            // ANAF rotates refresh tokens: spending one invalidates it for good.
            $spent = [];
            $this->authenticator->shouldReceive('refreshAccessToken')
                ->andReturnUsing(function (string $refreshToken) use (&$spent) {
                    if (isset($spent[$refreshToken])) {
                        throw new AuthenticationException(
                            "invalid_grant: refresh token '{$refreshToken}' was already used"
                        );
                    }
                    $spent[$refreshToken] = true;

                    return match ($refreshToken) {
                        'orig-refresh' => new OAuthTokensData(
                            accessToken: 'new-access',
                            refreshToken: 'new-refresh',
                            expiresAt: Carbon::now()->addHour(),
                        ),
                        'new-refresh' => new OAuthTokensData(
                            accessToken: 'final-access',
                            refreshToken: 'final-refresh',
                            expiresAt: Carbon::now()->addHour(),
                        ),
                        default => throw new AuthenticationException("unknown refresh token '{$refreshToken}'"),
                    };
                });

            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'orig-access',
                refreshToken: 'orig-refresh',
                expiresAt: Carbon::now()->subMinutes(5),
                tokenReloader: fn () => $persisted,
            );

            // Call 1: in-memory token is expired, the store's is too, so this client
            // spends 'orig-refresh' itself and mints 'new-refresh'.
            $client->getStatusMessage('12345');
            expect($client->getTokens()->refreshToken)->toBe('new-refresh');
            expect($client->wasTokenRefreshed())->toBeTrue();

            // The caller has still not persisted -- it does that at the end of the batch.
            // Two hours on, the token this client minted expires and it refreshes again.
            Carbon::setTestNow(Carbon::now()->addHours(2));

            $client->getStatusMessage('12345');

            // It must have refreshed with its OWN 'new-refresh', not the store's
            // long-spent 'orig-refresh'.
            expect($client->getTokens()->accessToken)->toBe('final-access');
            expect($client->getTokens()->refreshToken)->toBe('final-refresh');

            Carbon::setTestNow();
        });

        it('still adopts a store token that is genuinely fresher than its own', function () {
            // The converse of the test above: skipping adoption outright would brick
            // the multi-worker case this feature exists for. Another worker rotating
            // AFTER us must still win.
            Carbon::setTestNow(Carbon::create(2024, 6, 15, 12, 0, 0));

            $persisted = new OAuthTokensData(
                accessToken: 'orig-access',
                refreshToken: 'orig-refresh',
                expiresAt: Carbon::now()->subMinutes(5),
            );

            $spent = [];
            $this->authenticator->shouldReceive('refreshAccessToken')
                ->andReturnUsing(function (string $refreshToken) use (&$spent, &$persisted) {
                    if (isset($spent[$refreshToken])) {
                        throw new AuthenticationException(
                            "invalid_grant: refresh token '{$refreshToken}' was already used"
                        );
                    }
                    $spent[$refreshToken] = true;

                    return new OAuthTokensData(
                        accessToken: 'new-access',
                        refreshToken: 'new-refresh',
                        expiresAt: Carbon::now()->addHour(),
                    );
                });

            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'orig-access',
                refreshToken: 'orig-refresh',
                expiresAt: Carbon::now()->subMinutes(5),
                // NB: a by-reference closure, not `fn () =>` -- an arrow function
                // captures by value and would pin the store to its original contents.
                tokenReloader: function () use (&$persisted) {
                    return $persisted;
                },
            );

            $client->getStatusMessage('12345');
            expect($client->getTokens()->refreshToken)->toBe('new-refresh');

            // Meanwhile another worker rotated again and DID persist, so the store now
            // holds a strictly fresher pair than the one we minted.
            Carbon::setTestNow(Carbon::now()->addHours(2));
            $persisted = new OAuthTokensData(
                accessToken: 'other-worker-access',
                refreshToken: 'other-worker-refresh',
                expiresAt: Carbon::now()->addHour(),
            );

            $client->getStatusMessage('12345');

            // Ours is expired and the store's is valid and later: adopt it, do not
            // spend our own now-dead refresh token.
            expect($client->getTokens()->accessToken)->toBe('other-worker-access');
        });
    });

    describe('token refresh lock and persister', function () {
        it('holds the refresh lock for the HTTP timeout plus a margin', function () {
            // A lock that expires while the refresh request is still in flight lets a
            // second worker spend the same rotating refresh token.
            config()->set('efactura-sdk.http.timeout', '60');
            $lock = app('cache')->store()->lock('efactura:token_refresh:12345678', 90);
            Cache::shouldReceive('lock')->once()->with('efactura:token_refresh:12345678', 90)->andReturn($lock);

            $this->authenticator->shouldReceive('refreshAccessToken')->once()->andReturn(new OAuthTokensData(
                accessToken: 'new-access',
                refreshToken: 'new-refresh',
                expiresAt: Carbon::now()->addHour(),
            ));
            Http::fake(['*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200)]);

            (new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'expired',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->subMinutes(5),
            ))->getStatusMessage('12345');
        });

        it('persists the rotated tokens while it still holds the refresh lock', function () {
            $this->authenticator->shouldReceive('refreshAccessToken')->once()->andReturn(new OAuthTokensData(
                accessToken: 'new-access',
                refreshToken: 'new-refresh',
                expiresAt: Carbon::now()->addHour(),
            ));
            Http::fake(['*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200)]);

            $persisted = null;
            $lockHeld = null;
            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'expired',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->subMinutes(5),
                tokenPersister: function (OAuthTokensData $tokens) use (&$persisted, &$lockHeld) {
                    $persisted = $tokens;
                    $lockHeld = ! Cache::lock('efactura:token_refresh:12345678', 5)->get();
                },
            );

            $client->getStatusMessage('12345');

            expect($persisted?->refreshToken)->toBe('new-refresh')
                ->and($lockHeld)->toBeTrue()
                ->and($client->wasTokenRefreshed())->toBeTrue()
                // Released afterwards.
                ->and(Cache::lock('efactura:token_refresh:12345678', 5)->get())->toBeTrue();
        });

        it('lets a persister failure reach the caller', function () {
            $this->authenticator->shouldReceive('refreshAccessToken')->once()->andReturn(new OAuthTokensData(
                accessToken: 'new-access',
                refreshToken: 'new-refresh',
                expiresAt: Carbon::now()->addHour(),
            ));
            Http::fake(['*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200)]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'expired',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->subMinutes(5),
                tokenPersister: fn () => throw new RuntimeException('store down'),
            );

            expect(fn () => $client->getStatusMessage('12345'))->toThrow(RuntimeException::class, 'store down')
                ->and($client->wasTokenRefreshed())->toBeTrue()
                ->and($client->getTokens()->refreshToken)->toBe('new-refresh')
                ->and(Cache::lock('efactura:token_refresh:12345678', 5)->get())->toBeTrue();
            Http::assertNothingSent();
        });

        it('lets a persister lock timeout reach the caller as itself, not as a refresh lock timeout', function () {
            // The refresh succeeded; "another process may be refreshing, retry" would send
            // the caller off to spend the now-dead refresh token still in its store.
            $this->authenticator->shouldReceive('refreshAccessToken')->once()->andReturn(new OAuthTokensData(
                accessToken: 'new-access',
                refreshToken: 'new-refresh',
                expiresAt: Carbon::now()->addHour(),
            ));
            Http::fake(['*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200)]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'expired',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->subMinutes(5),
                tokenPersister: fn () => throw new LockTimeoutException('persister lock busy'),
            );

            expect(fn () => $client->getStatusMessage('12345'))->toThrow(LockTimeoutException::class, 'persister lock busy')
                ->and($client->wasTokenRefreshed())->toBeTrue();
        });
    });

    describe('token refresh failure circuit breaker', function () {
        it('fails fast on subsequent calls after token refresh failure', function () {
            $expiredTime = Carbon::now()->subMinutes(5);

            // Mock authenticator to fail on refresh
            $this->authenticator->shouldReceive('refreshAccessToken')
                ->once()
                ->andThrow(new AuthenticationException('Refresh token revoked'));

            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header stare="ok"/>', 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'expired-token',
                refreshToken: 'revoked-refresh',
                expiresAt: $expiredTime,
            );

            // First call should fail due to refresh failure
            $firstException = null;
            try {
                $client->getStatusMessage('12345');
            } catch (AuthenticationException $e) {
                $firstException = $e;
                expect($e->getMessage())->toContain('Refresh token revoked');
            }
            expect($firstException)->not->toBeNull();

            // Second call should fail fast without attempting refresh
            $secondException = null;
            try {
                $client->getStatusMessage('67890');
            } catch (AuthenticationException $e) {
                $secondException = $e;
                expect($e->getMessage())->toContain('Token refresh previously failed');
                expect($e->getMessage())->toContain('Create a new client instance');
            }
            expect($secondException)->not->toBeNull();

            // Verify authenticator was only called once (not on second attempt)
            $this->authenticator->shouldHaveReceived('refreshAccessToken')->once();
        });

        it('keeps the original error code on the fail-fast exception', function (int $code) {
            $this->authenticator->shouldReceive('refreshAccessToken')
                ->once()
                ->andThrow(new AuthenticationException('Refresh failed', $code));
            Http::fake(['*' => Http::response('<?xml version="1.0"?><header stare="ok"/>', 200)]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'expired-token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->subMinutes(5),
            );

            foreach (['12345', '67890'] as $uploadId) {
                expect(fn () => $client->getStatusMessage($uploadId))
                    ->toThrow(fn (AuthenticationException $e) => expect($e->getCode())->toBe($code));
            }
            expect(Cache::lock('efactura:token_refresh:12345678', 5)->get())->toBeTrue();
            Http::assertNothingSent();
        })->with(['transport or configuration (0)' => [0], 'grant refused (400)' => [400]]);

        it('does not set failure flag when token is valid', function () {
            $validTime = Carbon::now()->addHour();

            // Authenticator should NOT be called
            $this->authenticator->shouldNotReceive('refreshAccessToken');

            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200),
            ]);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'valid-token',
                refreshToken: 'refresh',
                expiresAt: $validTime,
            );

            // Multiple calls should work without issue
            $client->getStatusMessage('12345');
            $client->getStatusMessage('67890');

            // No exception means success
            expect(true)->toBeTrue();
        });
    });

    describe('lazy authenticator resolution', function () {
        it('creates client without OAuth config when tokens are valid', function () {
            // Remove the mock authenticator from container to simulate no OAuth config
            app()->forgetInstance(AnafAuthenticatorInterface::class);
            app()->bind(AnafAuthenticatorInterface::class, function () {
                throw new AuthenticationException('OAuth credentials not configured');
            });

            // Should NOT throw because token is valid and authenticator is not needed yet
            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'valid-token',
                refreshToken: 'refresh',
                expiresAt: Carbon::now()->addHour(),
            );
            Http::fake(['*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200)]);

            expect($client->getVatNumber())->toBe('12345678')
                ->and($client->getStatusMessage('12345')->idDescarcare)->toBe('12345');
        });

        it('accepts explicit authenticator in constructor', function () {
            $mockAuthenticator = Mockery::mock(AnafAuthenticatorInterface::class);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'access-token',
                refreshToken: 'refresh-token',
                expiresAt: Carbon::now()->addHour(),
                authenticator: $mockAuthenticator,
            );

            expect($client->getVatNumber())->toBe('12345678');
        });

        it('accepts explicit authenticator in fromTokens', function () {
            app()->forgetInstance(AnafAuthenticatorInterface::class);
            app()->bind(AnafAuthenticatorInterface::class, fn () => throw new AuthenticationException('container used'));
            $mockAuthenticator = Mockery::mock(AnafAuthenticatorInterface::class);
            $mockAuthenticator->shouldReceive('refreshAccessToken')->once()->with('refresh-token')
                ->andReturn(new OAuthTokensData('new-access-token', 'new-refresh-token', Carbon::now()->addHour()));
            Http::fake(['*' => Http::response('<?xml version="1.0"?><header stare="ok" id_descarcare="12345"/>', 200)]);
            $tokens = new OAuthTokensData(
                accessToken: 'access-token',
                refreshToken: 'refresh-token',
                expiresAt: Carbon::now()->subMinute(),
            );

            $client = EFacturaClient::fromTokens('12345678', $tokens, $mockAuthenticator);
            $client->getStatusMessage('12345');

            expect($client->wasTokenRefreshed())->toBeTrue()
                ->and($client->getTokens()->accessToken)->toBe('new-access-token');
        });

        it('resolves authenticator lazily when token refresh is needed', function () {
            $expiredTime = Carbon::now()->subMinutes(5);

            // Mock authenticator to return new tokens
            $this->authenticator->shouldReceive('refreshAccessToken')
                ->once()
                ->andReturn(new OAuthTokensData(
                    accessToken: 'new-access-token',
                    refreshToken: 'new-refresh-token',
                    expiresAt: Carbon::now()->addHour(),
                ));

            Http::fake([
                '*' => Http::response('<?xml version="1.0"?><header stare="ok"/>', 200),
            ]);

            // Create client without explicit authenticator (will resolve from container when needed)
            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'expired-token',
                refreshToken: 'refresh',
                expiresAt: $expiredTime,
            );

            // This triggers token refresh which resolves the authenticator lazily
            $client->getStatusMessage('12345');

            expect($client->wasTokenRefreshed())->toBeTrue();
        });
    });

    describe('immutable date support', function () {
        // Apps calling Date::use(CarbonImmutable::class) hydrate expires_at as a
        // CarbonImmutable, which is NOT a Carbon subclass. It reaches this client via
        // OAuthTokensData -> fromTokens() on every single API operation.

        it('accepts an immutable expiresAt and normalises it', function () {
            $expiresAt = CarbonImmutable::create(2024, 12, 31, 23, 59, 59);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'access_token',
                refreshToken: 'refresh_token',
                expiresAt: $expiresAt,
            );

            // Round-trips as a mutable Carbon at the same instant, so the private
            // isTokenValid() expiry math never sees an immutable date.
            expect($client->getTokens()->expiresAt)->toBeInstanceOf(Carbon::class)
                ->and($client->getTokens()->expiresAt->equalTo($expiresAt))->toBeTrue();
        });

        it('preserves microseconds and timezone when normalising expiresAt', function () {
            // Carbon::instance() round-trips through 'U.u'; assert the precision rather than
            // trusting it, since a lossy conversion would shift token expiry.
            $expiresAt = CarbonImmutable::create(2024, 12, 31, 23, 59, 59, 'Europe/Bucharest')->addMicroseconds(123456);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'access_token',
                refreshToken: 'refresh_token',
                expiresAt: $expiresAt,
            );

            expect($client->getTokens()->expiresAt->format('Y-m-d H:i:s.u'))->toBe('2024-12-31 23:59:59.123456')
                ->and($client->getTokens()->expiresAt->getTimezone()->getName())->toBe('Europe/Bucharest')
                ->and($client->getTokens()->expiresAt->equalTo($expiresAt))->toBeTrue();
        });

        it('keeps a mutable Carbon expiresAt as the same instance', function () {
            // BC guard: existing callers must not silently start getting a copy.
            $expiresAt = Carbon::create(2024, 12, 31, 23, 59, 59);

            $client = new EFacturaClient(
                vatNumber: '12345678',
                accessToken: 'access_token',
                refreshToken: 'refresh_token',
                expiresAt: $expiresAt,
            );

            expect($client->getTokens()->expiresAt)->toBe($expiresAt);
        });
    });
});
