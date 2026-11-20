<?php

declare(strict_types=1);

namespace AxiTrace\Tests\Unit;

use AxiTrace\AxiTrace;
use AxiTrace\Config;
use AxiTrace\Exception\ValidationException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * formSubmit/subscribe/startTrial read products, value, currency, eventSalt and message from $params.
 *
 * @covers \AxiTrace\AxiTrace
 */
final class AxiTraceLeadProductsTest extends TestCase
{
    /**
     * @var array<int, array<string, mixed>>
     */
    private array $requestHistory = [];

    public function testExistingHelperCallsAreByteIdentical(): void
    {
        $axiTrace = $this->createAxiTrace();
        $axiTrace->formSubmit('contact-form', ['email' => 'user@example.com', 'message' => 'Hi'], ['utm_source' => 'google', 'extra' => 'x']);
        $axiTrace->subscribe('user@example.com', ['subscription_type' => 'newsletter', 'extra' => 'x']);
        $axiTrace->startTrial('Pro', ['trial_period_days' => 14, 'trial_value' => 49, 'trial_currency' => 'EUR', 'email' => 'a@example.com', 'extra' => 'x']);

        // Captured from the SDK before lead products existed.
        self::assertSame([
            '{"label":"contact-form","client":{"customId":"visitor-1","email":"user@example.com"},"params":{"email":"user@example.com","message":"Hi","utm_source":"google","extra":"x"},"sessionId":"sess-1"}',
            '{"client_id":"visitor-1","session_id":"sess-1","email":"user@example.com","subscription_type":"newsletter","params":{"extra":"x"}}',
            '{"client_id":"visitor-1","session_id":"sess-1","plan_name":"Pro","trial_period_days":14,"trial_value":49,"trial_currency":"EUR","email":"a@example.com","params":{"extra":"x"}}',
        ], $this->sentBodies());
    }

    public function testFormSubmitReadsLeadFieldsFromParams(): void
    {
        $this->createAxiTrace()->formSubmit('quote-request', ['email' => 'user@example.com'], [
            'eventSalt' => 'salt-1',
            'value' => 149,
            'currency' => 'eur',
            'products' => [
                ['sku' => 'CHAIR', 'name' => 'Chair', 'quantity' => 1, 'finalUnitPrice' => 149, 'unitCost' => 50],
                ['sku' => 'NO-NAME', 'quantity' => 1, 'finalUnitPrice' => 1],
            ],
            'extra' => 'x',
        ]);

        $body = json_decode($this->sentBodies()[0], true);
        self::assertSame('salt-1', $body['eventSalt']);
        self::assertSame(149, $body['value']);
        self::assertSame('EUR', $body['currency']);
        self::assertSame([
            ['sku' => 'CHAIR', 'name' => 'Chair', 'quantity' => 1, 'finalUnitPrice' => ['amount' => 149, 'currency' => 'EUR']],
        ], $body['products']);
        self::assertSame(['email' => 'user@example.com', 'extra' => 'x'], $body['params']);
    }

    public function testSubscribeReadsLeadFieldsFromParams(): void
    {
        $this->createAxiTrace()->subscribe('user@example.com', [
            'eventSalt' => 'salt-2',
            'value' => 49.5,
            'currency' => 'EUR',
            'products' => [['sku' => 'PLAN', 'name' => 'Plan', 'quantity' => 1, 'finalUnitPrice' => 49.5]],
        ]);

        $body = json_decode($this->sentBodies()[0], true);
        self::assertSame('salt-2', $body['eventSalt']);
        self::assertSame(49.5, $body['value']);
        self::assertSame('EUR', $body['currency']);
        self::assertSame(['PLAN'], array_column($body['products'], 'sku'));
        self::assertArrayNotHasKey('params', $body);
    }

    public function testStartTrialReadsProductsAndEventSaltFromParams(): void
    {
        $this->createAxiTrace()->startTrial('Pro', [
            'trial_value' => 49,
            'trial_currency' => 'EUR',
            'eventSalt' => 'salt-3',
            'products' => [['sku' => 'PLAN', 'name' => 'Plan', 'quantity' => 1, 'finalUnitPrice' => 49]],
        ]);

        $body = json_decode($this->sentBodies()[0], true);
        self::assertSame('salt-3', $body['eventSalt']);
        self::assertSame([['sku' => 'PLAN', 'name' => 'Plan', 'quantity' => 1, 'finalUnitPrice' => ['amount' => 49, 'currency' => 'EUR']]], $body['products']);
        self::assertArrayNotHasKey('params', $body);
    }

    public function testProductsThatAreNotAListAreRejectedBeforeSending(): void
    {
        $axiTrace = $this->createAxiTrace();

        try {
            $axiTrace->subscribe('user@example.com', ['products' => 'SKU-1']);
            self::fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            self::assertStringContainsString('Invalid products', $e->getMessage());
        }

        self::assertSame([], $this->requestHistory);
    }

    public function testHelpersSendAStringMessageAtTheRoot(): void
    {
        $axiTrace = $this->createAxiTrace();
        $axiTrace->formSubmit('inquiry', ['email' => 'user@example.com', 'message' => 'form field'], ['message' => "Is it pink?\r\nThanks"]);
        $axiTrace->subscribe('user@example.com', ['message' => 'Weekly please']);
        $axiTrace->startTrial('Pro', ['message' => '  Call me  ']);

        $bodies = array_map(static function (string $body): array {
            return json_decode($body, true);
        }, $this->sentBodies());

        self::assertSame("Is it pink?\nThanks", $bodies[0]['message']);
        self::assertSame('form field', $bodies[0]['params']['message'], 'formData is sent as it is');
        self::assertSame('Weekly please', $bodies[1]['message']);
        self::assertArrayNotHasKey('params', $bodies[1]);
        self::assertSame('Call me', $bodies[2]['message']);
    }

    public function testANonStringMessageParamStaysInParams(): void
    {
        $this->createAxiTrace()->subscribe('user@example.com', ['message' => ['nested' => true]]);

        $body = json_decode($this->sentBodies()[0], true);
        self::assertArrayNotHasKey('message', $body);
        self::assertSame(['message' => ['nested' => true]], $body['params']);
    }

    public function testSetUserIdReachesFormSubmitAndTransaction(): void
    {
        // form.submit and transaction keep the visitor ID in client.customId
        // and bypass track(), so setUserId() was silently dropped and the
        // visitor ID became the event's user_id (Meta external_id).
        $axiTrace = $this->createAxiTrace();
        $axiTrace->setUserId('user@example.com');
        $axiTrace->formSubmit('contact-form', ['email' => 'user@example.com']);
        $axiTrace->transaction('ORDER-1', 10.0, 10.0, 'USD', 'CARD', [
            ['sku' => 'SKU-1', 'name' => 'Product 1', 'finalUnitPrice' => 10.0, 'quantity' => 1],
        ]);

        foreach ($this->sentBodies() as $sent) {
            $body = json_decode($sent, true);
            self::assertSame('user@example.com', $body['user_id']);
            self::assertSame('visitor-1', $body['client']['customId']);
        }
    }

    public function testNoUserIdLeavesFormSubmitWithoutOne(): void
    {
        $this->createAxiTrace()->formSubmit('contact-form', ['email' => 'user@example.com']);

        self::assertArrayNotHasKey('user_id', json_decode($this->sentBodies()[0], true));
    }

    private function createAxiTrace(): AxiTrace
    {
        $this->requestHistory = [];
        $responses = [];
        for ($i = 0; $i < 3; $i++) {
            $responses[] = new Response(202, ['Content-Type' => 'application/json'], (string) json_encode(['success' => true]));
        }
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requestHistory));

        $axiTrace = new AxiTrace(
            new Config('sk_test_dummy_key', ['base_url' => 'https://stat.axitrace.com']),
            new Client(['handler' => $stack])
        );
        $axiTrace->setClientId('visitor-1');
        $axiTrace->setSessionId('sess-1');

        return $axiTrace;
    }

    /**
     * @return array<int, string>
     */
    private function sentBodies(): array
    {
        return array_map(static function (array $entry): string {
            return (string) $entry['request']->getBody();
        }, $this->requestHistory);
    }
}
