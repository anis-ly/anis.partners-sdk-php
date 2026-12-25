<?php

declare(strict_types=1);

namespace Anis\Partners\Tests\Models;

use Anis\Partners\Models\CreateDirectRechargeRequest;
use Anis\Partners\Models\DirectRecharge;
use Anis\Partners\Models\DirectRechargeRecipientInput;
use Anis\Partners\Models\Money;
use Anis\Partners\Models\OperatorExchange;
use Anis\Partners\Models\Order;
use Anis\Partners\Models\OrderCompleted;
use Anis\Partners\Models\RevealedCredential;
use Anis\Partners\Models\RevealedCredentialCollection;
use Anis\Partners\Signing\SignedRequestHeaders;
use Anis\Partners\Tests\Support\ProductPayloads as P;
use Anis\Partners\Verification\VerifiableResponse;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SecretRedactionTest extends TestCase
{
    #[Test]
    public function it_hides_a_malformed_nested_credential_from_exception_traces(): void
    {
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            try {
                Order::fromArray([
                    'operationId' => '9b2e4f17-3c6a-4d58-b0e1-7a5c8d2f6b34',
                    'soldCards' => [[
                        'soldCardId' => '4a6c2e81-7b39-4d15-a2f8-3e7b9c1d5046',
                        'voucher' => 'trace-malformed-voucher',
                        'revealedAt' => 17,
                    ]],
                ]);
                self::fail('The malformed credential timestamp must be rejected.');
            } catch (\Throwable $exception) {
                self::assertStringNotContainsString('trace-malformed-voucher', print_r($exception->getTrace(), true));
            }
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    #[Test]
    public function it_omits_raw_response_bytes_from_native_diagnostic_output(): void
    {
        $response = new VerifiableResponse(200, ['Content-Type' => 'application/json'], '{"voucher":"debug-response-voucher"}', null, null);

        ob_start();
        var_dump($response);
        $diagnostics = (string) ob_get_clean() . print_r($response, true);

        self::assertStringNotContainsString('debug-response-voucher', $diagnostics);
        self::assertStringNotContainsString('body', $diagnostics);
        self::assertStringNotContainsString('request-signature-secret', $diagnostics);
    }

    #[Test]
    public function it_redacts_credentials_nested_in_an_order_and_invoice_collection(): void
    {
        $credential = new RevealedCredential('4a6c2e81-7b39-4d15-a2f8-3e7b9c1d5046', 'serial-private', 'voucher-private');
        $order = new Order('9b2e4f17-3c6a-4d58-b0e1-7a5c8d2f6b34', soldCards: [$credential]);
        $result = new OrderCompleted($order);
        $collection = new RevealedCredentialCollection([$credential]);

        ob_start();
        var_dump($result, $collection);
        $dump = (string) ob_get_clean();
        $printed = print_r([$result, $collection], true);

        self::assertStringContainsString('<redacted>', $dump . $printed);
        self::assertStringNotContainsString('voucher-private', $dump . $printed);
        self::assertStringNotContainsString('serial-private', $dump . $printed);
    }

    #[Test]
    public function it_keeps_credentials_available_for_partner_storage_and_redacts_debug_output(): void
    {
        $credential = new RevealedCredential('4a6c2e81-7b39-4d15-a2f8-3e7b9c1d5046', 'serial-private', 'voucher-private');

        $json = json_encode($credential, JSON_THROW_ON_ERROR);
        $diagnostics = var_export($credential, true) . (string) $credential;

        self::assertStringContainsString('voucher-private', $json);
        self::assertStringContainsString('voucher-private', serialize($credential));
        self::assertStringContainsString('voucher-private', $diagnostics);
        self::assertFalse($credential->voucher === '');
        self::assertTrue(isset($credential->voucher));
        self::assertSame('voucher-private', (clone $credential)->voucher);

        $order = new Order('9b2e4f17-3c6a-4d58-b0e1-7a5c8d2f6b34', soldCards: [$credential]);
        self::assertEquals($order, unserialize(serialize($order), ['allowed_classes' => true]));
    }

    #[Test]
    public function it_redacts_signature_fields_from_native_inspection_and_string_conversion(): void
    {
        $headers = new SignedRequestHeaders('input-private', 'signature-private', '2026-10-05T00:00:00Z', null, 'nonce-private', null, 'base-private');
        ob_start();
        var_dump($headers);
        $dump = (string) ob_get_clean();
        $printed = print_r($headers, true) . (string) $headers;

        self::assertStringContainsString('<redacted>', $dump . $printed);
        self::assertStringNotContainsString('signature-private', $dump . $printed);
        self::assertStringNotContainsString('input-private', $dump . $printed);
        self::assertStringNotContainsString('nonce-private', $dump . $printed);
        self::assertStringNotContainsString('base-private', $dump . $printed);
    }

    #[Test]
    public function it_hides_the_personal_data_of_a_direct_recharge_and_an_operated_exchange(): void
    {
        $money = ['amount' => '10.000', 'currency' => 'LYD'];
        $personal = ['note' => 'private-note', 'recipient' => [['key' => 'AccountNumber', 'value' => 'private-account', 'valueName' => 'private-name']]];
        $recharge = DirectRecharge::fromArray(P::directRecharge('completed', ['contactPhone' => 'private-phone'] + $personal));
        $exchange = OperatorExchange::fromArray($personal + [
            'exchangeId' => '7d4e1a90-5b2c-4e7f-8a13-0c9d6e2b4f81', 'number' => 1, 'status' => 'completed',
            'transfer' => ['id' => 'e7c2a9d4-1b3f-4a85-9c60-8d2e4f7b1a93', 'title' => 'Demo'],
            'payout' => P::directRecharge()['payout'], 'price' => $money, 'extraFee' => $money, 'commission' => $money, 'total' => $money,
            'location' => ['id' => '3f0a5c1e-8d27-4b96-9e42-71c5d8a6b013', 'name' => 'Demo'],
            'requestedAt' => '2030-01-01T00:00:00Z', 'refundedPayout' => '0.000', 'refundRequests' => [],
        ]);
        $create = new CreateDirectRechargeRequest('7d4e1a90-5b2c-4e7f-8a13-0c9d6e2b4f81', '10.000', Money::fromArray($money), [new DirectRechargeRecipientInput('AccountNumber', 'private-account')], 'private-note', null, 'private-phone');

        ob_start();
        var_dump($recharge, $exchange, $create);
        $diagnostics = (string) ob_get_clean() . print_r([$recharge, $exchange, $create], true);

        self::assertStringContainsString('AccountNumber', $diagnostics);
        self::assertStringContainsString('<redacted>', $diagnostics);
        self::assertStringNotContainsString('private-', $diagnostics);
        self::assertSame(['private-phone', 'private-account'], [$recharge->contactPhone, $exchange->recipient[0]->value]);
    }
}
