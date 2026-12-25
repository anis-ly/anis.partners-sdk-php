<?php

declare(strict_types=1);

namespace Anis\Partners\Errors;

use Anis\Partners\AnisPartnersException;
use Anis\Partners\Internal\RetryAfter;
use Anis\Partners\Models\Problem;

/** Represents an Anis refusal (verified first on every route whose answers Anis signs); branch on its machine code, not localized message text. */
class AnisApiException extends \RuntimeException implements AnisPartnersException
{
    public readonly ErrorCode $errorCode;
    public readonly ?string $rawCode;
    public readonly int $status;
    public readonly ?string $requestId;
    public readonly ?string $typeUri;
    public readonly ?int $retryAfter;
    public readonly bool $isReplayed;
    public readonly bool $isRetryable;
    public readonly OrderRefusalOutcome $orderOutcome;
    public readonly Problem $problem;

    /**
     * Builds a refusal from its body (verified on a signed route) and semantic response headers.
     *
     */
    public function __construct(Problem $problem, int $status, ?int $retryAfter = null, bool $isReplayed = false)
    {
        $this->problem = $problem;
        $this->errorCode = ErrorCode::parse($problem->code);
        $this->rawCode = $problem->code;
        $this->status = $status;
        $this->requestId = $problem->requestId;
        $this->typeUri = $problem->type;
        $this->retryAfter = $retryAfter;
        $this->isReplayed = $isReplayed;
        $this->isRetryable = $this->errorCode->isRetryable();
        $this->orderOutcome = $isReplayed ? OrderRefusalOutcome::NotPlaced : OrderRefusals::outcomeOf($this->errorCode);

        parent::__construct(self::buildMessage($problem, $status, $isReplayed), $status);
    }

    /**
     * Reads the per-field messages Anis may attach to a validation refusal, ignoring any shape it does not recognise.
     *
     * The raw `$problem->extensions` stays untouched. Messages are meant for display to the operator, never for
     * branching, and should not be written to logs wholesale because they can echo recipient details.
     *
     * @return array<string, string>
     */
    public function fieldErrors(): array
    {
        $extensions = $this->problem->extensions;
        $fields = match (true) {
            $extensions instanceof \stdClass => $extensions->fields ?? null,
            is_array($extensions) => $extensions['fields'] ?? null,
            default => null,
        };
        if ($fields instanceof \stdClass) {
            $fields = get_object_vars($fields);
        }
        if (!is_array($fields) || array_is_list($fields)) {
            return [];
        }
        $messages = [];
        foreach ($fields as $key => $message) {
            if (is_string($message)) {
                $messages[(string) $key] = $message;
            }
        }

        return $messages;
    }

    /**
     * Names the cards that caused the refusal of a bulk order, each with its own code.
     *
     * Empty when the refusal is about the whole order (a balance, for example) and on every other call. A line that
     * cannot be read is left out: the refusal itself stands either way.
     *
     * @return list<RefusedOrderLine>
     */
    public function refusedLines(): array
    {
        $extensions = $this->problem->extensions;
        $lines = match (true) {
            $extensions instanceof \stdClass => $extensions->lines ?? null,
            is_array($extensions) => $extensions['lines'] ?? null,
            default => null,
        };
        $refused = [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            $line = $line instanceof \stdClass ? get_object_vars($line) : $line;
            $cardId = is_array($line) ? $line['cardId'] ?? null : null;
            $code = is_array($line) ? $line['code'] ?? null : null;
            if (is_string($cardId) && is_string($code) && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/Di', $cardId) === 1) {
                $refused[] = new RefusedOrderLine(strtolower($cardId), ErrorCode::parse($code), $code);
            }
        }

        return $refused;
    }

    /** Returns the typed Anis problem code while getCode() retains the HTTP status. */
    public function errorCode(): ErrorCode
    {
        return $this->errorCode;
    }

    /**
     * Parses refusal data (verified on a signed route), falling back to internal_error when its problem fields are unreadable.
     * @param array<string, mixed> $headers
     */
    public static function fromResponse(int $status, array $headers, string $body): self
    {
        try {
            $decoded = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
            $data = $decoded instanceof \stdClass ? get_object_vars($decoded) : null;
        } catch (\JsonException) {
            $data = null;
        }
        try {
            $problem = is_array($data)
                ? Problem::fromArray($data)
                : new Problem('about:blank', 'Unreadable problem', $status, ErrorCode::InternalError->value);
        } catch (\UnexpectedValueException) {
            $problem = new Problem('about:blank', 'Unreadable problem', $status, ErrorCode::InternalError->value);
        }

        $replayed = false;
        $retryAfter = null;
        foreach ($headers as $name => $values) {
            if (strtolower($name) !== 'idempotency-replayed') {
                continue;
            }
            foreach (is_array($values) ? $values : [$values] as $value) {
                if (is_string($value)) {
                    foreach (explode(',', $value) as $individualValue) {
                        if (strtolower(trim($individualValue)) === 'true') {
                            $replayed = true;
                        }
                    }
                }
            }
        }
        foreach ($headers as $name => $values) {
            if (strtolower($name) !== 'retry-after') {
                continue;
            }
            foreach (is_array($values) ? $values : [$values] as $value) {
                if (is_string($value)) {
                    $retryAfter = RetryAfter::parse(trim($value));
                    break;
                }
            }
        }

        $exception = match ($problem->code === null ? ErrorCode::Unknown : ErrorCode::parse($problem->code)) {
            ErrorCode::InsufficientBalance => InsufficientBalanceException::class,
            ErrorCode::PriceChanged => PriceChangedException::class,
            ErrorCode::QuantityUnavailable, ErrorCode::CardUnavailable => OutOfStockException::class,
            ErrorCode::IdempotencyConflict => IdempotencyConflictException::class,
            ErrorCode::RateLimited => RateLimitedException::class,
            ErrorCode::OwnerLimitExceeded, ErrorCode::DailyLimitExceeded, ErrorCode::SpendingLimitExceeded => LimitExceededException::class,
            ErrorCode::InvalidCredentials, ErrorCode::SignatureExpired => InvalidCredentialsException::class,
            ErrorCode::ReplayDetected => ReplayDetectedException::class,
            ErrorCode::InsufficientScope,
            ErrorCode::SourceIpNotAllowed,
            ErrorCode::BindingNotAuthorized,
            ErrorCode::AccountInactive,
            ErrorCode::BusinessSubscriptionRequired,
            ErrorCode::WalletDisabled,
            ErrorCode::WalletExpired,
            ErrorCode::PurchaseNotAllowed,
            ErrorCode::RevealNotAllowed => AuthorizationException::class,
            ErrorCode::ResourceNotFound, ErrorCode::CardNotFound, ErrorCode::WalletNotGranted => ResourceNotFoundException::class,
            ErrorCode::ValidationFailed, ErrorCode::CurrencyNotSupported => ValidationFailedException::class,
            ErrorCode::DependencyUnavailable, ErrorCode::RequestTimeout, ErrorCode::InternalError => DependencyUnavailableException::class,
            ErrorCode::InvitationInvalid, ErrorCode::ChallengeExpired, ErrorCode::KeyProofInvalid, ErrorCode::KeyDuplicate => EnrollmentRefusedException::class,
            default => self::class,
        };

        return new $exception($problem, $status, $retryAfter, $replayed);
    }

    /** Represents a success (verified on a signed route) that supplied no JSON body, whose result cannot be safely inferred. */
    public static function emptyBody(int $status): self
    {
        return new EmptyBodyException($status);
    }

    private static function buildMessage(Problem $problem, int $status, bool $isReplayed): string
    {
        return 'Anis returned ' . $status . ' ' . ($problem->code ?? '')
            . ($isReplayed ? ' (the recorded answer of an earlier attempt with this operation id)' : '')
            . ($problem->requestId === null ? '' : ' (request ' . $problem->requestId . ')')
            . ($status >= 200 && $status < 300 && $problem->code === ErrorCode::InternalError->value ? ' Empty body.' : '')
            . '. Branch on the code, not on this message.';
    }
}
