<?php

declare(strict_types=1);

namespace Anis\Partners\Operations;

use Anis\Partners\ClientOptions;
use Anis\Partners\Errors\AnisApiException;
use Anis\Partners\Errors\EmptyBodyException;
use Anis\Partners\Errors\MalformedResponseException;
use Anis\Partners\Observability\AnisPartnersTelemetry;
use Anis\Partners\Observability\Log;
use Anis\Partners\Signing\ContentDigest;
use Anis\Partners\Signing\NonceFactory;
use Anis\Partners\Signing\PartnerRequestSigner;
use Anis\Partners\Signing\RandomNonceFactory;
use Anis\Partners\Signing\RequestSigner;
use Anis\Partners\Signing\RequestSigningException;
use Anis\Partners\Signing\SignatureInputs;
use Anis\Partners\Signing\SignatureProfile;
use Anis\Partners\Verification\PartnerResponseVerifier;
use Anis\Partners\Verification\SigningKeysUnavailableException;
use Anis\Partners\Verification\VerifiableResponse;
use OpenTelemetry\API\Trace\StatusCode;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/** Freezes, signs, sends, verifies the answer on every route Anis signs, and only then decodes each partner response. */
final class PartnerTransport
{
    /** Connects the host HTTP factories and verifier to the same exact wire pipeline. */
    public function __construct(
        private readonly ClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
        private readonly ClientOptions $options,
        private readonly ?RequestSigner $signer,
        private readonly PartnerResponseVerifier $verifier,
        private readonly ClockInterface $clock,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?NonceFactory $nonceFactory = null,
    ) {}

    /**
     * Sends one signed request and parses its JSON body: verified first on a route whose answers Anis signs, passed
     * through unverified on an information route whose answers Anis does not sign (see PartnerRoutes::signsResponse()).
     */
    public function request(string $method, string $template, string $path, ?SignatureProfile $profile, ?string $body = null, ?string $operationId = null, bool $enrollment = false): TransportResponse
    {
        $startedAt = microtime(true);
        $span = AnisPartnersTelemetry::startRequest($template, $method, $operationId, $this->options->name);
        $spanScope = AnisPartnersTelemetry::activate($span);
        $statusCode = null;
        $errorType = null;
        $errorCode = null;
        $handedToHttp = false;
        try {
            $uri = rtrim($this->options->authority, '/') . '/' . ltrim($path, '/');
            $request = $this->requests->createRequest($method, $uri);
            $body ??= '';
            if ($body !== '' || ($profile !== null && $profile !== SignatureProfile::SafeRead)) {
                $request = $request->withBody($this->streams->createStream($body));
                if ($body !== '') {
                    $request = $request->withHeader('Content-Type', 'application/json');
                }
            }
            $language = $this->options->acceptLanguageHeader();
            if ($language !== null) {
                $request = $request->withHeader('Accept-Language', $language);
            }
            $cardIcons = $this->options->cardIconsHeader();
            if ($cardIcons !== null) {
                $request = $request->withHeader('X-Image-Set', $cardIcons);
            }
            if ($enrollment) {
                if ($this->enrollmentToken === null) {
                    throw new \Anis\Partners\Errors\AnisPartnersLogicException('An enrollment token is required for an enrollment request.');
                }
                $request = $request->withHeader('Authorization', 'Enrollment ' . $this->enrollmentTokenValue());
            } elseif ($profile !== null) {
                if ($this->signer === null) {
                    throw new \Anis\Partners\Errors\AnisPartnersLogicException('A request signer is required for signed partner routes.');
                }
                $nonce = $profile === SignatureProfile::SafeRead ? null : ($this->nonceFactory ?? new RandomNonceFactory())->create();
                $digest = $profile === SignatureProfile::SafeRead ? null : ContentDigest::of($body);
                $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
                $date = $now->format('Y-m-d\TH:i:s\Z');
                $requestUri = $request->getUri();
                $scheme = strtolower($requestUri->getScheme());
                $port = $requestUri->getPort();
                $omitPort = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
                $authority = strtolower($requestUri->getHost() . ($port === null || $omitPort ? '' : ':' . $port));
                $requestTarget = $requestUri->getPath() === '' ? '/' : $requestUri->getPath();
                $query = $requestUri->getQuery();
                $inputs = new SignatureInputs($method, $authority, $requestTarget, $query, $date, $digest, $nonce, $operationId);
                $created = $now->getTimestamp();
                $expires = $created + $this->options->signatureLifetimeSeconds;
                $signingStarted = microtime(true);
                $signed = (new PartnerRequestSigner($this->signer))->sign($profile, $inputs, $created, $expires);
                $request = $request->withHeader('X-Anis-Date', $date)
                    ->withHeader('Signature-Input', $signed->signatureInput)
                    ->withHeader('Signature', $signed->signature);
                if ($signed->nonce !== null) {
                    $request = $request->withHeader('Nonce', $signed->nonce);
                }
                if ($signed->contentDigest !== null) {
                    $request = $request->withHeader('Content-Digest', $signed->contentDigest);
                }
                if ($signed->idempotencyKey !== null) {
                    $request = $request->withHeader('Idempotency-Key', $signed->idempotencyKey);
                }
                Log::write($this->logger ?? new NullLogger(), 'debug', 'Anis request signed for {method} {route}', 1000, ['method' => strtoupper($method), 'route' => $template, 'profile' => $profile->value, 'key_id' => $this->signer->keyId()]);
                AnisPartnersTelemetry::signatureDuration((microtime(true) - $signingStarted) * 1000, $profile->value, $this->options->name);
            }

            $request = $request->withHeader('Accept-Encoding', 'identity')
                ->withHeader('User-Agent', 'anis-partners-php/' . \Anis\Partners\AnisPartnersClient::VERSION);

            $started = microtime(true);
            $handedToHttp = true;
            $response = $this->http->sendRequest($request);
            $statusCode = $response->getStatusCode();
            $bytes = (string) $response->getBody();
            $headers = [];
            $rawHeaders = [];
            foreach ($response->getHeaders() as $name => $values) {
                $stringValues = [];
                foreach ($values as $value) {
                    $stringValues[] = $value;
                }
                $headerName = (string) $name;
                $headers[$headerName] = implode(', ', $stringValues);
                $rawHeaders[$headerName] = $stringValues;
            }
            // Explicit per route, never "verify if present": a signed route's answer without a signature is refused, and
            // an information route's answer is not verified even if a signature header happens to be present.
            if (PartnerRoutes::signsResponse($method, $template)) {
                $sentSignatureInput = $request->getHeaderLine('Signature-Input');
                $this->verifier->verify(new VerifiableResponse($response->getStatusCode(), $headers, $bytes, $sentSignatureInput === '' ? null : $sentSignatureInput, $request->getHeaderLine('Signature') === '' ? null : $request->getHeaderLine('Signature')));
            }
            $elapsed = (microtime(true) - $started) * 1000;
            AnisPartnersTelemetry::setAttribute($span, 'http.response.status_code', $statusCode);
            $requestId = $response->getHeaderLine('X-Request-Id');
            if ($requestId !== '') {
                AnisPartnersTelemetry::setAttribute($span, 'anis.request_id', $requestId);
            }
            Log::write($this->logger ?? new NullLogger(), 'debug', sprintf('Anis %s %s response status %d in %.2f ms, request %s', strtoupper($method), $template, $response->getStatusCode(), $elapsed, $requestId), 1001, ['method' => strtoupper($method), 'route' => $template, 'status_code' => $response->getStatusCode(), 'elapsed_ms' => $elapsed, 'request_id' => $requestId]);
            if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
                $error = AnisApiException::fromResponse($response->getStatusCode(), $rawHeaders, $bytes);
                AnisPartnersTelemetry::setAttribute($span, 'anis.error.code', $error->rawCode ?? $error->errorCode->value);
                $errorCode = $error->rawCode ?? $error->errorCode->value;
                Log::write($this->logger ?? new NullLogger(), 'warning', 'Anis refused {method} {route}: {code} ({status_code}), request {request_id}, retryable {retryable}, replayed {replayed}', 1002, ['method' => strtoupper($method), 'route' => $template, 'code' => $error->rawCode, 'status_code' => $error->status, 'request_id' => $error->requestId, 'retryable' => $error->isRetryable, 'replayed' => $error->isReplayed]);
                throw $error;
            }
            if ($bytes === '') {
                throw AnisApiException::emptyBody($response->getStatusCode());
            }
            try {
                $decoded = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new MalformedResponseException('The Anis response could not be decoded.');
            }
            if ($decoded === null) {
                throw AnisApiException::emptyBody($response->getStatusCode());
            }
            if (!is_array($decoded)) {
                throw new MalformedResponseException('The Anis response must be a JSON object.');
            }

            return new TransportResponse($response->getStatusCode(), $headers, $decoded, $bytes, $rawHeaders);
        } catch (\Throwable $exception) {
            if (!$handedToHttp && !$exception instanceof RequestSigningException) {
                $exception = new RequestSigningException($exception);
            }
            if ($exception instanceof RequestSigningException) {
                $errorType = 'signing';
            } elseif ($exception instanceof AnisApiException && !$exception instanceof EmptyBodyException) {
                $errorType = null;
            } elseif ($exception instanceof EmptyBodyException) {
                $errorType = 'empty_body';
            } else {
                $errorType = self::errorType($exception);
            }
            if ($errorType !== null && !($exception instanceof AnisApiException && !$exception instanceof EmptyBodyException)) {
                $elapsed = (microtime(true) - $startedAt) * 1000;
                Log::write($this->logger ?? new NullLogger(), 'warning', 'Anis request ended without a usable answer: {method} {route} ({reason}) in {elapsed_ms} ms', 1007, ['method' => strtoupper($method), 'route' => $template, 'reason' => $errorType, 'elapsed_ms' => $elapsed]);
            }
            if ($exception instanceof AnisApiException) {
                $errorCode = $exception->rawCode ?? $exception->errorCode->value;

            }
            AnisPartnersTelemetry::setStatus($span, StatusCode::STATUS_ERROR, $errorType ?? $errorCode);
            if ($exception instanceof AnisApiException) {
                AnisPartnersTelemetry::setAttribute($span, 'anis.error.code', $exception->rawCode ?? $exception->errorCode->value);
            }
            throw $exception;
        } finally {
            AnisPartnersTelemetry::requestDuration((microtime(true) - $startedAt) * 1000, $template, $method, $statusCode, $errorCode, $errorType, $this->options->name);
            if ($spanScope !== null) {
                try {
                    $spanScope->detach();
                } catch (\Throwable) {
                }
            }
            AnisPartnersTelemetry::end($span);
        }
    }

    private ?\SensitiveParameterValue $enrollmentToken = null;

    /** Returns the configured label used on this client's telemetry. */
    public function clientName(): string
    {
        return $this->options->name;
    }

    private function enrollmentTokenValue(): string
    {
        $value = $this->enrollmentToken?->getValue();
        if (!is_string($value)) {
            throw new \Anis\Partners\Errors\AnisPartnersLogicException('An enrollment token is required for an enrollment request.');
        }

        return $value;
    }

    private static function errorType(\Throwable $exception): string
    {
        if ($exception instanceof SigningKeysUnavailableException) {
            return 'connection';
        }
        if ($exception instanceof \Psr\Http\Client\ClientExceptionInterface && str_contains(strtolower($exception::class), 'timeout')) {
            return 'timeout';
        }
        if ($exception instanceof \Psr\Http\Client\NetworkExceptionInterface || $exception instanceof \Psr\Http\Client\ClientExceptionInterface) {
            return 'connection';
        }
        if ($exception instanceof \Anis\Partners\Verification\UnverifiableResponseException || $exception instanceof MalformedResponseException) {
            return 'unverifiable';
        }

        return 'other';
    }

    /** Attaches the one-use enrollment token for an unsigned request. */
    public function withEnrollmentToken(#[\SensitiveParameter] string $token): self
    {
        $copy = clone $this;
        $copy->enrollmentToken = new \SensitiveParameterValue($token);

        return $copy;
    }

    /** Hides the one-use enrollment token from object dumps while keeping it available to send. */
    public function __debugInfo(): array
    {
        return ['enrollment token' => $this->enrollmentToken === null ? null : '<redacted>'];
    }

}
