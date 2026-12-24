<?php

declare(strict_types=1);

namespace Anis\Partners\Tests\Operations;

use Anis\Partners\AnisPartnersClient;
use Anis\Partners\ClientOptions;
use Anis\Partners\Errors\AnisApiException;
use Anis\Partners\Errors\AnisPartnersInvalidArgumentException;
use Anis\Partners\Errors\ErrorCode;
use Anis\Partners\Errors\RefusedOrderLine;
use Anis\Partners\Models\BulkOrderLineRequest;
use Anis\Partners\Models\CreateBulkOrderRequest;
use Anis\Partners\Models\Money;
use Anis\Partners\Models\OrderCompleted;
use Anis\Partners\Models\OrderLine;
use Anis\Partners\Models\OrderNotPlaced;
use Anis\Partners\Models\OrderOutcomeUnknown;
use Anis\Partners\Models\OrderReplayed;
use Anis\Partners\Models\Problem;
use Anis\Partners\Models\RevealedCredential;
use Anis\Partners\Tests\Support\SignedFakeWire;
use GuzzleHttp\Psr7\HttpFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Several cards in one order, through the real pipeline: what is sent, every outcome, and what never leaves. */
final class BulkOrderTest extends TestCase
{
    private const WALLET = '2f1c8a94-6d37-4e52-b8a1-0c9e5d3f7b26';
    private const OPERATION = '9b2e4f17-3c6a-4d58-b0e1-7a5c8d2f6b34';
    private const INVOICE = 'c1a7e2d9-5b64-4f18-9e03-2d7a6c4b8f51';
    private const GOOGLE = '8d4b1e73-9a25-4c60-8f37-6b2e9d5a1c48';
    private const ITUNES = '5e7c2a91-4f38-4d06-9b1a-8c3d6e0f2b57';

    #[Test]
    public function it_sends_the_lines_exactly_as_the_request_vector_writes_them(): void
    {
        $wire = self::answering(201, self::completedBody());
        self::client($wire)->orders()->createBulk(self::WALLET, self::OPERATION, self::order());

        $request = $wire->requests[0];
        self::assertSame('/v1/wallets/' . self::WALLET . '/bulk-orders', $request->getUri()->getPath());
        self::assertSame(self::OPERATION, $request->getHeaderLine('Idempotency-Key'));
        $vector = (string) file_get_contents(dirname(__DIR__) . '/vectors/request/RQ-10-bulk-order-mutation.json');
        $strings = [];
        $decoded = (array) json_decode($vector, true, 512, JSON_THROW_ON_ERROR);
        array_walk_recursive($decoded, static function (mixed $value) use (&$strings): void {
            $strings[] = $value;
        });
        self::assertContains((string) $request->getBody(), $strings);
    }

    /** @return iterable<string, array{bool, int}> */
    public static function completions(): iterable
    {
        yield 'fresh' => [false, 201];
        yield 'recovered' => [true, 200];
    }

    #[Test]
    #[DataProvider('completions')]
    public function it_completes_with_one_invoice_its_lines_and_every_code(bool $resuming, int $status): void
    {
        $orders = self::client(self::answering($status, self::completedBody()))->orders();
        $result = $resuming
            ? $orders->resumeBulk(self::WALLET, self::OPERATION, self::order())
            : $orders->createBulk(self::WALLET, self::OPERATION, self::order());

        self::assertInstanceOf(OrderCompleted::class, $result);
        self::assertSame(self::INVOICE, $result->order->invoiceId);
        self::assertNull($result->order->cardId);
        self::assertNull($result->order->quantity);
        self::assertSame(
            [[self::GOOGLE, 2, '21.000'], [self::ITUNES, 1, '22.000']],
            array_map(static fn(OrderLine $line): array => [$line->cardId, $line->quantity, $line->total?->amount()], $result->order->lines ?? []),
        );
        self::assertSame(
            [self::GOOGLE, self::GOOGLE, self::ITUNES],
            array_map(static fn(RevealedCredential $credential): ?string => $credential->card?->id, $result->credentials),
        );
    }

    #[Test]
    public function it_keeps_the_invoice_and_lines_on_a_replay_without_codes(): void
    {
        $wire = self::answering(201, json_encode([
            'operationId' => self::OPERATION,
            'status' => 'completed',
            'invoiceId' => self::INVOICE,
            'lines' => [['cardId' => self::GOOGLE, 'quantity' => 2]],
        ], JSON_THROW_ON_ERROR));
        $wire->responseHeaders['Idempotency-Replayed'] = 'true';
        $result = self::client($wire)->orders()->resumeBulk(self::WALLET, self::OPERATION, self::order());

        self::assertInstanceOf(OrderReplayed::class, $result);
        self::assertSame(self::INVOICE, $result->order->invoiceId);
        self::assertEquals([new OrderLine(self::GOOGLE, 2)], $result->order->lines);
    }

    #[Test]
    public function it_names_every_card_that_caused_a_refusal_with_its_own_code(): void
    {
        $wire = self::answering(409, json_encode([
            'status' => 409,
            'code' => 'card_unavailable',
            'extensions' => ['lines' => [
                ['cardId' => self::GOOGLE, 'code' => 'card_unavailable'],
                ['cardId' => self::ITUNES, 'code' => 'a_code_from_the_future'],
            ]],
        ], JSON_THROW_ON_ERROR));
        $result = self::client($wire)->orders()->createBulk(self::WALLET, self::OPERATION, self::order());

        self::assertInstanceOf(OrderNotPlaced::class, $result);
        self::assertEquals([
            new RefusedOrderLine(self::GOOGLE, ErrorCode::parse('card_unavailable'), 'card_unavailable'),
            new RefusedOrderLine(self::ITUNES, ErrorCode::Unknown, 'a_code_from_the_future'),
        ], $result->refusal->refusedLines());
    }

    /** @return iterable<string, array{mixed}> */
    public static function unreadableExtensions(): iterable
    {
        yield 'none' => [null];
        yield 'a number' => [7];
        yield 'lines that are text' => [['lines' => 'none']];
        yield 'lines without a card or code' => [['lines' => [1, null, ['cardId' => 'x', 'code' => 'y'], ['cardId' => self::GOOGLE]]]];
    }

    #[Test]
    #[DataProvider('unreadableExtensions')]
    public function it_keeps_a_refusal_that_names_no_readable_card(mixed $extensions): void
    {
        $refusal = new AnisApiException(Problem::fromArray(['status' => 409, 'code' => 'insufficient_balance', 'extensions' => $extensions]), 409);

        self::assertSame([], $refusal->refusedLines());
        self::assertSame('insufficient_balance', $refusal->rawCode);
    }

    #[Test]
    public function it_leaves_the_outcome_unknown_when_anis_is_unavailable(): void
    {
        $wire = self::answering(503, '{"status":503,"code":"dependency_unavailable"}');

        self::assertInstanceOf(OrderOutcomeUnknown::class, self::client($wire)->orders()->createBulk(self::WALLET, self::OPERATION, self::order()));
    }

    /** @return iterable<string, array{CreateBulkOrderRequest}> */
    public static function mistakes(): iterable
    {
        $many = [];
        for ($index = 0; $index < 21; ++$index) {
            $many[] = self::line(sprintf('00000000-0000-4000-8000-%012d', $index), 1, '1');
        }
        yield 'no lines' => [self::of('1')];
        yield '21 lines' => [self::of('21', ...$many)];
        yield '101 cards' => [self::of('101', self::line(self::GOOGLE, 100, '1'), self::line(self::ITUNES, 1, '1'))];
        yield 'quantities that would overflow' => [self::of('1', self::line(self::GOOGLE, PHP_INT_MAX, '1'), self::line(self::ITUNES, PHP_INT_MAX, '1'))];
        yield 'a zero quantity' => [self::of('1', self::line(self::GOOGLE, 0, '1'), self::line(self::ITUNES, 1, '1'))];
        yield 'a zero price' => [self::of('1', self::line(self::GOOGLE, 1, '0'), self::line(self::ITUNES, 1, '1'))];
        yield 'one card twice' => [self::of('2', self::line(self::GOOGLE, 1, '1'), self::line(strtoupper(self::GOOGLE), 1, '1'))];
        yield 'two currencies' => [self::of('2', self::line(self::GOOGLE, 1, '1'), self::line(self::ITUNES, 1, '1', 'USD'))];
        yield 'a wrong total' => [self::of('43.001', ...self::order()->lines)];
    }

    #[Test]
    #[DataProvider('mistakes')]
    public function it_refuses_a_mistake_in_the_lines_before_sending(CreateBulkOrderRequest $order): void
    {
        $wire = new SignedFakeWire();
        try {
            self::client($wire)->orders()->createBulk(self::WALLET, self::OPERATION, $order);
            self::fail('The mistake was sent.');
        } catch (AnisPartnersInvalidArgumentException) {
            self::assertSame([], $wire->requests);
        }
    }

    #[Test]
    public function it_reads_a_recorded_request_back_and_adds_lines_up_exactly(): void
    {
        $recorded = (array) json_decode(self::order()->toJson(), true, 512, JSON_THROW_ON_ERROR);
        self::assertEquals(self::order(), CreateBulkOrderRequest::fromArray($recorded));
        self::assertSame('0.010', CreateBulkOrderRequest::totalOf([self::line(self::GOOGLE, 3, '0.001'), self::line(self::ITUNES, 1, '0.007')])->amount());
        $this->expectException(AnisPartnersInvalidArgumentException::class);
        CreateBulkOrderRequest::totalOf([]);
    }

    /** @param numeric-string $price */
    private static function line(string $card, int $quantity, string $price, string $currency = 'LYD'): BulkOrderLineRequest
    {
        return new BulkOrderLineRequest($card, $quantity, Money::of($price, $currency));
    }

    /** @param numeric-string $total */
    private static function of(string $total, BulkOrderLineRequest ...$lines): CreateBulkOrderRequest
    {
        return new CreateBulkOrderRequest($lines, Money::of($total, 'LYD'));
    }

    private static function order(): CreateBulkOrderRequest
    {
        $lines = [self::line(self::GOOGLE, 2, '10.500'), self::line(self::ITUNES, 1, '22.000')];

        return new CreateBulkOrderRequest($lines, CreateBulkOrderRequest::totalOf($lines), 'DEMO-000001');
    }

    private static function completedBody(): string
    {
        $vector = json_decode((string) file_get_contents(dirname(__DIR__) . '/vectors/response/RS-011-bulk-order-201-created.json'), false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $vector);
        self::assertInstanceOf(\stdClass::class, $vector->response);
        self::assertIsString($vector->response->bodyUtf8);

        return $vector->response->bodyUtf8;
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
        $factory = new HttpFactory();

        return AnisPartnersClient::create(new ClientOptions('https://partners.example'), $wire->requestSigner(), $wire, $factory, $factory);
    }
}
