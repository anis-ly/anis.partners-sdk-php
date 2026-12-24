<?php

declare(strict_types=1);

namespace Anis\Partners\Operations;

use Anis\Partners\Errors\MalformedResponseException;
use Anis\Partners\Internal\Uuid;
use Anis\Partners\Models\OperatorExchange;
use Anis\Partners\Models\OperatorExchangesQuery;
use Anis\Partners\Models\OperatorRefundAccepted;
use Anis\Partners\Models\Page;
use Anis\Partners\Models\RequestOperatorRefundRequest;
use Anis\Partners\Signing\RequestSigningException;
use Anis\Partners\Signing\SignatureProfile;

/** Serves a company that operates a transfer for Anis: every exchange on it, and refund requests. */
final class OperatorExchangeOperations extends AbstractOperations
{
    public function __construct(private readonly PartnerTransport $transport) {}

    /**
     * Reads one page; without a window it covers the last 7 days.
     * @return Page<OperatorExchange>
     */
    public function getOperatorExchangesPage(?OperatorExchangesQuery $query = null): Page
    {
        $query ??= new OperatorExchangesQuery();
        $path = $this->withQuery('v1/operator/exchanges', [
            'transferId' => $query->transferId === null ? null : Uuid::canonical($query->transferId, 'transfer id'),
            'status' => $query->status?->value,
            'from' => self::utc($query->from),
            'to' => self::utc($query->to),
            'cursor' => $query->cursor,
            'pageSize' => self::pageSize($query->pageSize),
        ]);

        return $this->fetchPage($this->transport, '/v1/operator/exchanges', $path, [OperatorExchange::class, 'fromArray'], true);
    }

    /**
     * Walks every page with the same filters; the cursor in the query only sets where the walk starts.
     * @return \Generator<int, OperatorExchange>
     */
    public function getOperatorExchanges(?OperatorExchangesQuery $query = null): \Generator
    {
        $query ??= new OperatorExchangesQuery();

        return $this->walk(fn(?string $cursor): Page => $this->getOperatorExchangesPage(new OperatorExchangesQuery($query->transferId, $query->status, $query->from, $query->to, $cursor, $query->pageSize)), $query->cursor);
    }

    /** Reads one exchange with the decisions on the refunds this application asked for. */
    public function get(string $exchangeId): OperatorExchange
    {
        $id = Uuid::canonical($exchangeId, 'exchange id');
        $response = $this->transport->request('GET', '/v1/operator/exchanges/{exchangeId}', 'v1/operator/exchanges/' . $id, SignatureProfile::SafeRead);
        try {
            $exchange = OperatorExchange::fromArray($response->json);
        } catch (\Throwable) {
            throw new MalformedResponseException('The verified exchange answer does not match the model.');
        }
        self::requireSame($id, $exchange->exchangeId);

        return $exchange;
    }

    /**
     * Asks Anis to refund an exchange, once.
     *
     * The answer means the request waits for a decision, not that money moved. After a timeout, a connection failure,
     * `request_timeout` or `dependency_unavailable`, call it again with the same key and the same request: it answers
     * the same request id.
     */
    public function requestRefund(string $exchangeId, string $idempotencyKey, RequestOperatorRefundRequest $request): OperatorRefundAccepted
    {
        $id = Uuid::canonical($exchangeId, 'exchange id');
        $key = Uuid::canonical($idempotencyKey, 'idempotency key');
        try {
            $body = $request->toJson();
        } catch (\Throwable $exception) {
            throw new RequestSigningException($exception);
        }
        $response = $this->transport->request('POST', '/v1/operator/exchanges/{exchangeId}/refund-requests', 'v1/operator/exchanges/' . $id . '/refund-requests', SignatureProfile::OrderMutation, $body, $key);
        if ($response->status !== 202) {
            throw new MalformedResponseException('A refund request must be answered with 202.');
        }
        try {
            $accepted = OperatorRefundAccepted::fromArray($response->json);
        } catch (\Throwable) {
            throw new MalformedResponseException('The verified refund answer does not match the model.');
        }
        self::requireSame($id, $accepted->exchangeId);

        return $accepted;
    }

    private static function requireSame(string $asked, string $answered): void
    {
        if ($answered !== $asked) {
            throw new MalformedResponseException('The verified answer names another exchange than the one asked for.');
        }
    }
}
