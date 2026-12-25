<?php

declare(strict_types=1);

namespace Anis\Partners\Tests\Operations;

use Anis\Partners\AnisPartnersClient;
use Anis\Partners\ClientOptions;
use Anis\Partners\Errors\AnisApiException;
use Anis\Partners\Errors\AnisPartnersInvalidArgumentException;
use Anis\Partners\Errors\MalformedResponseException;
use Anis\Partners\Models\OperatorExchange;
use Anis\Partners\Models\OperatorExchangesQuery;
use Anis\Partners\Models\OperatorExchangeStatus;
use Anis\Partners\Models\OperatorRefundStatus;
use Anis\Partners\Models\OperatorRefundType;
use Anis\Partners\Models\RequestOperatorRefundRequest;
use Anis\Partners\Tests\Support\SignedFakeWire;
use GuzzleHttp\Psr7\HttpFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The calls of a transfer operator through the real pipeline: what is sent, what is read, and every refusal. */
final class OperatorExchangeOperationsTest extends TestCase
{
    private const EXCHANGE = '7d4e1a90-5b2c-4e7f-8a13-0c9d6e2b4f81';
    private const TRANSFER = 'e7c2a9d4-1b3f-4a85-9c60-8d2e4f7b1a93';
    private const REQUEST = '3f0a5c1e-8d27-4b96-9e42-71c5d8a6b013';
    private const KEY = '11111111-1111-4111-8111-111111111111';
    private const REASON = 'The order cannot be delivered';
    private const ACCEPTED = '{"exchangeId":"' . self::EXCHANGE . '","requestId":"' . self::REQUEST . '","exchangeStatus":"refundAwaitingApproval"}';

    #[Test]
    public function it_sends_every_filter_and_keeps_the_page_cursor(): void
    {
        $wire = self::answering(200, (string) json_encode(['items' => [self::exchange()], 'nextCursor' => null]));
        $query = new OperatorExchangesQuery(self::TRANSFER, OperatorExchangeStatus::RefundAwaitingApproval, new \DateTimeImmutable('2030-01-01T00:00:00Z'), new \DateTimeImmutable('2030-01-08T00:00:00Z'), 'n+1/=', 100);
        $seen = iterator_to_array(self::client($wire)->operatorExchanges()->getOperatorExchanges($query), false);

        self::assertCount(1, $seen);
        $uri = $wire->requests[0]->getUri();
        self::assertSame('/v1/operator/exchanges', $uri->getPath());
        parse_str($uri->getQuery(), $sent);
        self::assertSame([self::TRANSFER, 'refundAwaitingApproval', 'n+1/=', '100'], [$sent['transferId'] ?? null, $sent['status'] ?? null, $sent['cursor'] ?? null, $sent['pageSize'] ?? null]);
        self::assertStringStartsWith('2030-01-01T00:00:00', is_string($sent['from'] ?? null) ? $sent['from'] : '');
        self::assertStringStartsWith('2030-01-08T00:00:00', is_string($sent['to'] ?? null) ? $sent['to'] : '');
    }

    #[Test]
    public function it_reads_an_empty_optional_value_and_the_decision(): void
    {
        $read = self::client(self::answering(200, (string) json_encode(self::exchange())))->operatorExchanges()->get(self::EXCHANGE);

        self::assertSame(['amount' => '1320.000', 'currency' => 'LYD'], $read->total->jsonSerialize());
        self::assertSame(['demo-account', ''], [$read->recipient[0]->value, $read->recipient[1]->value]);
        self::assertSame(OperatorRefundStatus::Rejected, $read->refundRequests[0]->status);
        self::assertSame('Already on its way', $read->refundRequests[0]->rejectionReason);
        self::assertNull($read->completedAt);
    }

    #[Test]
    public function it_keeps_an_exchange_whose_state_is_newer_than_this_sdk(): void
    {
        self::assertSame(OperatorExchangeStatus::Unknown, OperatorExchange::fromArray(['status' => 'aStateFromTheFuture'] + self::exchange())->status);
    }

    #[Test]
    public function it_refuses_an_answer_about_another_exchange(): void
    {
        $this->expectException(MalformedResponseException::class);
        self::client(self::answering(200, (string) json_encode(self::exchange())))->operatorExchanges()->get(self::TRANSFER);
    }

    /** @return iterable<string, array{RequestOperatorRefundRequest, string}> */
    public static function refunds(): iterable
    {
        yield 'full' => [self::full(), '{"type":"full","reason":"' . self::REASON . '"}'];
        yield 'partial' => [new RequestOperatorRefundRequest(OperatorRefundType::Partial, self::REASON, '12.500'), '{"type":"partial","reason":"' . self::REASON . '","refundedPayout":"12.500"}'];
    }

    #[Test]
    #[DataProvider('refunds')]
    public function it_asks_for_a_refund_once_under_the_saved_key(RequestOperatorRefundRequest $refund, string $body): void
    {
        $wire = self::answering(202, self::ACCEPTED);
        $accepted = self::client($wire)->operatorExchanges()->requestRefund(self::EXCHANGE, self::KEY, $refund);

        self::assertSame(self::REQUEST, $accepted->requestId);
        self::assertSame(OperatorExchangeStatus::RefundAwaitingApproval, $accepted->exchangeStatus);
        $sent = $wire->requests[0];
        self::assertSame('/v1/operator/exchanges/' . self::EXCHANGE . '/refund-requests', $sent->getUri()->getPath());
        self::assertSame(self::KEY, $sent->getHeaderLine('Idempotency-Key'));
        self::assertStringContainsString('"idempotency-key"', $sent->getHeaderLine('Signature-Input'));
        self::assertSame($body, (string) $sent->getBody());
    }

    /** @return iterable<string, array{int, string}> */
    public static function refusals(): iterable
    {
        yield 'already waiting' => [409, 'refund_request_pending'];
        yield 'not allowed' => [409, 'refund_not_allowed'];
        yield 'key reused' => [409, 'idempotency_conflict'];
        yield 'unavailable' => [503, 'dependency_unavailable'];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function it_throws_the_typed_refusal_and_never_resends(int $status, string $code): void
    {
        $wire = self::answering($status, '{"type":"about:blank","title":"t","status":' . $status . ',"code":"' . $code . '"}');
        try {
            self::client($wire)->operatorExchanges()->requestRefund(self::EXCHANGE, self::KEY, self::full());
            self::fail('The refusal must be thrown.');
        } catch (AnisApiException $refusal) {
            self::assertSame($code, $refusal->rawCode);
        }
        self::assertCount(1, array_filter($wire->requests, static fn($request): bool => $request->getMethod() === 'POST'));
    }

    #[Test]
    public function it_refuses_a_refund_answer_that_is_not_the_acknowledgement(): void
    {
        $this->expectException(MalformedResponseException::class);
        self::client(self::answering(200, self::ACCEPTED))->operatorExchanges()->requestRefund(self::EXCHANGE, self::KEY, self::full());
    }

    /** @return iterable<string, array{OperatorRefundType, string, ?string}> */
    public static function impossibleRefunds(): iterable
    {
        yield 'no type' => [OperatorRefundType::Unknown, 'r', null];
        yield 'no reason' => [OperatorRefundType::Full, '', null];
        yield 'a long reason' => [OperatorRefundType::Full, str_repeat('ر', 101), null];
        yield 'an amount on a full refund' => [OperatorRefundType::Full, 'r', '1.000'];
        yield 'no amount on a partial refund' => [OperatorRefundType::Partial, 'r', null];
        yield 'one decimal' => [OperatorRefundType::Partial, 'r', '12.5'];
    }

    #[Test]
    #[DataProvider('impossibleRefunds')]
    public function it_stops_a_refund_that_anis_would_refuse(OperatorRefundType $type, string $reason, ?string $amount): void
    {
        $this->expectException(AnisPartnersInvalidArgumentException::class);
        new RequestOperatorRefundRequest($type, $reason, $amount);
    }

    private static function full(): RequestOperatorRefundRequest
    {
        return new RequestOperatorRefundRequest(OperatorRefundType::Full, self::REASON);
    }

    /** @return array<string, mixed> */
    private static function exchange(): array
    {
        $lyd = static fn(string $amount): array => ['amount' => $amount, 'currency' => 'LYD'];

        return [
            'exchangeId' => self::EXCHANGE, 'number' => 4021, 'status' => 'refundAwaitingApproval',
            'transfer' => ['id' => self::TRANSFER, 'title' => 'Demo transfer'],
            'payout' => ['amount' => '250.000', 'currency' => ['name' => 'USD']],
            'price' => $lyd('1310.000'), 'extraFee' => $lyd('0.000'), 'commission' => $lyd('10.000'), 'total' => $lyd('1320.000'),
            'location' => ['id' => '4b9e1a52-6c3d-4e07-8f21-9a0b1c2d3e4f'],
            'recipient' => [['key' => 'account', 'value' => 'demo-account'], ['key' => 'nickname', 'value' => '']],
            'requestedAt' => '2030-01-01T10:00:00Z', 'refundedPayout' => '0.000',
            'refundRequests' => [[
                'requestId' => self::REQUEST, 'type' => 'full', 'reason' => self::REASON, 'status' => 'rejected',
                'requestedAt' => '2030-01-02T08:30:00Z', 'decidedAt' => '2030-01-02T09:00:00Z', 'rejectionReason' => 'Already on its way',
            ]],
        ];
    }

    private static function answering(int $status, string $body): SignedFakeWire
    {
        $wire = new SignedFakeWire();
        $wire->status = $status;
        $wire->body = $body;

        return $wire;
    }

    private static function client(SignedFakeWire $wire): AnisPartnersClient
    {
        $http = new HttpFactory();

        return AnisPartnersClient::create(new ClientOptions('https://partners.test'), $wire->requestSigner(), $wire, $http, $http);
    }
}
