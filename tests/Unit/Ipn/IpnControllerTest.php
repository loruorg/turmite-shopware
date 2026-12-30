<?php

declare(strict_types=1);

namespace Turmite\ShopwarePayment\Tests\Unit\Ipn;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Turmite\Payment;
use Turmite\ShopwarePayment\Ipn\IpnController;
use Turmite\ShopwarePayment\Ipn\TransactionUpdater;
use Turmite\ShopwarePayment\Settings;

final class IpnControllerTest extends TestCase
{
    private const TRANSACTION = '0190a0f2c4a57d3e8c1b2a3f4d5e6f70';
    private const PAYMENT = '{"payment_id":5077125051,"purchase_id":"6084815412","invoice_id":4522625843,"payment_status":"finished","pay_address":"bc1q",'
        . '"price_amount":49.9,"price_currency":"usd","pay_amount":0.00123,"actually_paid":0.00123,"pay_currency":"btc","order_id":"10042","order_description":null,'
        . '"outcome_amount":null,"outcome_currency":"btc","network":"btc","network_precision":8,"smart_contract":null,"payin_hash":null,"payout_hash":null,'
        . '"payment_url":"https://pay.example.com/pay/a","created_at":"2026-10-23T12:00:00.000Z","updated_at":"2026-10-23T12:14:03.512Z",'
        . '"expiration_estimate_date":"2026-10-23T13:00:00.000Z"}';

    /**
     * The vectors come from the signing code of the Turmite server. Their time is over, so each one gets 401,
     * and the same body with a new signature does not.
     *
     * @param array{body: string, secret: string, signature_v1: string, timestamp: int} $vector
     */
    #[DataProvider('vectors')]
    public function testSignatureVectors(array $vector): void
    {
        $time = (string) $vector['timestamp'];

        self::assertSame($vector['signature_v1'], self::sign($vector['body'], $time, $vector['secret']));
        self::assertSame(401, $this->send($vector['body'], $vector['secret'], $time, $vector['signature_v1']));
        self::assertContains($this->send($vector['body'], $vector['secret']), [200, 400]);
    }

    /**
     * @return iterable<string, array{array{body: string, secret: string, signature_v1: string, timestamp: int}}>
     */
    public static function vectors(): iterable
    {
        /** @var list<array{name: string, body: string, secret: string, signature_v1: string, timestamp: int}> $vectors */
        $vectors = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/signatures.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($vectors as $vector) {
            yield $vector['name'] => [$vector];
        }
    }

    public function testTheAnswers(): void
    {
        self::assertSame(200, $this->send(self::PAYMENT, 's'));
        self::assertSame(404, $this->send(self::PAYMENT, 's', update: false));
        self::assertSame(500, $this->send(self::PAYMENT, 's', update: new \RuntimeException('Deadlock')));
        self::assertSame(400, $this->send('payment_id=1', 's'));
        self::assertSame(401, $this->send(self::PAYMENT, 's', signature: 'v1=' . str_repeat('0', 64)));
        self::assertSame(401, $this->send(self::PAYMENT, 's', signature: ''));
        self::assertSame(401, $this->send(self::PAYMENT, ''));
        self::assertSame(404, $this->send(self::PAYMENT, 's', transaction: 'x'));
    }

    private function send(string $body, string $secret, ?string $time = null, ?string $signature = null, bool|\Throwable $update = true, string $transaction = self::TRANSACTION): int
    {
        $time ??= (string) time();
        $updater = $this->createStub(TransactionUpdater::class);
        $updater->method('salesChannelId')->willReturn('0190a0f2c4a57d3e8c1b2a3f4d5e6f71');
        $updater->method('update')->willReturnCallback(static function (string $id, Payment $payment) use ($update): bool {
            self::assertSame([self::TRANSACTION, '5077125051'], [$id, $payment->paymentId]);

            return $update instanceof \Throwable ? throw $update : $update;
        });
        $settings = $this->createStub(Settings::class);
        $settings->method('ipnSecret')->willReturn($secret);
        $request = new Request(content: $body);
        $request->headers->set('x-turmite-timestamp', $time);
        $request->headers->set('x-turmite-signature', $signature ?? self::sign($body, $time, $secret));

        return (new IpnController($updater, $settings, new NullLogger()))->ipn($transaction, $request)->getStatusCode();
    }

    private static function sign(string $body, string $time, string $secret): string
    {
        return 'v1=' . hash_hmac('sha256', $time . '.' . $body, $secret);
    }
}
