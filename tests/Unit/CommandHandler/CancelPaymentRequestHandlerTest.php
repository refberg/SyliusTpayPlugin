<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusTpayPlugin\Unit\CommandHandler;

use PHPUnit\Framework\TestCase;
use Refberg\SyliusTpayPlugin\Api\Exception\TpayException;
use Refberg\SyliusTpayPlugin\Api\Model\TpayTransaction;
use Refberg\SyliusTpayPlugin\Api\TpayClientInterface;
use Refberg\SyliusTpayPlugin\Command\CancelPaymentRequest;
use Refberg\SyliusTpayPlugin\CommandHandler\CancelPaymentRequestHandler;
use Refberg\SyliusTpayPlugin\Config\CredentialsResolver;
use Refberg\SyliusTpayPlugin\Config\TpayCredentials;
use Refberg\SyliusTpayPlugin\Payment\PaymentDetails;
use Refberg\SyliusTpayPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusTpayPlugin\TpayGateway;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use Tests\Refberg\SyliusTpayPlugin\Support\FakeTpay;
use Tests\Refberg\SyliusTpayPlugin\Support\MemoryLogger;
use Tests\Refberg\SyliusTpayPlugin\Support\Payments;
use Tests\Refberg\SyliusTpayPlugin\Support\PaymentStateMachine;

final class CancelPaymentRequestHandlerTest extends TestCase
{
    public function test_each_open_transaction_is_canceled_with_the_method_that_created_it(): void
    {
        $calls = [];
        $client = self::createStub(TpayClientInterface::class);
        $client->method('cancelTransaction')->willReturnCallback(static function (TpayCredentials $credentials, string $transactionId) use (&$calls): void {
            $calls[] = [$transactionId, $credentials->merchantId];
        });
        $paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->expects(self::once())->method('findOneBy')->with(['code' => 'TPAY2'])->willReturn(self::tpayMethod('TPAY2', '2020'));

        [, $request] = $this->handle($client, ['T1' => 'TPAY2', 'T2' => 'TPAY'], paymentMethodRepository: $paymentMethodRepository);

        self::assertSame([['T2', FakeTpay::MERCHANT_ID], ['T1', '2020']], $calls);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $request->getState());
        self::assertSame(['canceled_transaction_ids' => ['T2', 'T1']], $request->getResponseData());
    }

    public function test_unconfigured_method_of_one_transaction_does_not_stop_canceling_the_others(): void
    {
        $client = $this->createMock(TpayClientInterface::class);
        $client->expects(self::once())->method('cancelTransaction')->with(self::anything(), 'T2');
        $unconfiguredMethod = self::tpayMethod('TPAY2', '2020');
        $unconfiguredMethod->getGatewayConfig()?->setConfig(['environment' => 'sandbox']);
        $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->method('findOneBy')->willReturn($unconfiguredMethod);
        $logger = new MemoryLogger();

        [$payment, $request] = $this->handle($client, ['T1' => 'TPAY2', 'T2' => null], $logger, $paymentMethodRepository);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Payment method "TPAY2" is missing the Tpay "merchantId" setting.'], $request->getResponseData());
        $details = PaymentDetails::of($payment);
        self::assertSame(TpayTransaction::STATUS_PENDING, $details->getTransactionStatus('T1'));
        self::assertSame(TpayTransaction::STATUS_CANCELED, $details->getTransactionStatus('T2'));
        self::assertSame('error', $logger->records[0]['level'] ?? null);
        self::assertSame(['payment_id' => 42, 'tpay_transaction_id' => 'T1', 'reason' => 'Payment method "TPAY2" is missing the Tpay "merchantId" setting.'], $logger->records[0]['context']);
    }

    public function test_tpay_error_for_one_transaction_does_not_stop_canceling_the_others(): void
    {
        $client = self::createStub(TpayClientInterface::class);
        $client->method('cancelTransaction')->willReturnCallback(static function (TpayCredentials $credentials, string $transactionId): void {
            if ('T1' === $transactionId) {
                throw new TpayException('Canceling Tpay transaction failed (HTTP 503).');
            }
        });
        $logger = new MemoryLogger();

        [$payment, $request] = $this->handle($client, ['T1' => null, 'T2' => null], $logger);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Canceling Tpay transaction failed (HTTP 503).'], $request->getResponseData());
        $details = PaymentDetails::of($payment);
        self::assertSame(TpayTransaction::STATUS_PENDING, $details->getTransactionStatus('T1'));
        self::assertSame(TpayTransaction::STATUS_CANCELED, $details->getTransactionStatus('T2'));
        self::assertSame(['payment_id' => 42, 'tpay_transaction_id' => 'T1', 'reason' => 'Canceling Tpay transaction failed (HTTP 503).'], $logger->records[0]['context'] ?? null);
    }

    public function test_payment_completed_while_waiting_for_the_lock_is_not_canceled_in_tpay(): void
    {
        $client = $this->createMock(TpayClientInterface::class);
        $client->expects(self::never())->method('cancelTransaction');
        // A notification completes the payment while the cancel waits for the lock.
        $paymentLocker = self::createStub(PaymentLockerInterface::class);
        $paymentLocker->method('lock')->willReturnCallback(static function (PaymentInterface $locked): void {
            $locked->setState(PaymentInterface::STATE_COMPLETED);
        });

        [, $request] = $this->handle($client, ['T1' => null], paymentLocker: $paymentLocker);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Payment in state "completed" cannot be cancelled.'], $request->getResponseData());
    }

    /**
     * @param array<string, string|null> $transactionMethodCodes
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     *
     * @return array{PaymentInterface, PaymentRequestInterface}
     */
    private function handle(
        TpayClientInterface $client,
        array $transactionMethodCodes,
        MemoryLogger $logger = new MemoryLogger(),
        ?PaymentMethodRepositoryInterface $paymentMethodRepository = null,
        ?PaymentLockerInterface $paymentLocker = null,
    ): array {
        $method = self::tpayMethod();
        $payment = Payments::payment(state: PaymentInterface::STATE_CANCELLED);
        $payment->setMethod($method);
        $details = PaymentDetails::of($payment);
        foreach ($transactionMethodCodes as $transactionId => $methodCode) {
            $details->addTransaction($transactionId, 'TR-' . $transactionId, 'ext-' . $transactionId, FakeTpay::MERCHANT_ID, 1500, 'PLN', $methodCode);
        }
        $details->save();

        $request = new PaymentRequest($payment, $method);
        $request->setAction(PaymentRequestInterface::ACTION_CANCEL);
        $paymentRequestProvider = self::createStub(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn($request);

        $handler = new CancelPaymentRequestHandler(
            $paymentRequestProvider,
            new CredentialsResolver(),
            $client,
            $paymentLocker ?? self::createStub(PaymentLockerInterface::class),
            new PaymentStateMachine(),
            $logger,
            $paymentMethodRepository,
        );

        $handler(new CancelPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));

        return [$payment, $request];
    }

    private static function tpayMethod(string $code = 'TPAY', string $merchantId = FakeTpay::MERCHANT_ID): PaymentMethod
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName(TpayGateway::FACTORY_NAME);
        $gatewayConfig->setConfig([
            'environment' => 'sandbox',
            'merchant_id' => $merchantId,
            'client_id' => FakeTpay::CLIENT_ID,
            'client_secret' => FakeTpay::CLIENT_SECRET,
            'security_code' => FakeTpay::SECURITY_CODE,
        ]);
        $method = new PaymentMethod();
        $method->setCode($code);
        $method->setGatewayConfig($gatewayConfig);

        return $method;
    }
}
