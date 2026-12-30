<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusTpayPlugin\Unit\CommandHandler;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusTpayPlugin\Api\Exception\TpayApiException;
use Refberg\SyliusTpayPlugin\Api\Exception\TpayAuthenticationException;
use Refberg\SyliusTpayPlugin\Api\Exception\TpayException;
use Refberg\SyliusTpayPlugin\Api\Exception\TpayTransportException;
use Refberg\SyliusTpayPlugin\Api\Model\TpayTransaction;
use Refberg\SyliusTpayPlugin\Api\TpayClientInterface;
use Refberg\SyliusTpayPlugin\Command\StatusPaymentRequest;
use Refberg\SyliusTpayPlugin\CommandHandler\StatusPaymentRequestHandler;
use Refberg\SyliusTpayPlugin\Config\CredentialsResolver;
use Refberg\SyliusTpayPlugin\Config\TpayCredentials;
use Refberg\SyliusTpayPlugin\Payment\PaymentDetails;
use Refberg\SyliusTpayPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusTpayPlugin\Payment\PaymentStateApplier;
use Refberg\SyliusTpayPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusTpayPlugin\Payment\PaymentSynchronizerInterface;
use Refberg\SyliusTpayPlugin\TpayGateway;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use Tests\Refberg\SyliusTpayPlugin\Support\FakeTpay;
use Tests\Refberg\SyliusTpayPlugin\Support\MemoryLogger;
use Tests\Refberg\SyliusTpayPlugin\Support\Payments;
use Tests\Refberg\SyliusTpayPlugin\Support\PaymentStateMachine;
use function array_filter;
use function array_values;
use function in_array;

final class StatusPaymentRequestHandlerTest extends TestCase
{
    /** @var list<array{string, string|null}> request state and payment method code at each save */
    private array $saved = [];

    #[TestWith(['paid', PaymentRequestInterface::STATE_COMPLETED])]
    #[TestWith(['correct', PaymentRequestInterface::STATE_COMPLETED])]
    #[TestWith(['refund', PaymentRequestInterface::STATE_COMPLETED])]
    #[TestWith(['canceled', PaymentRequestInterface::STATE_FAILED])]
    #[TestWith(['pending', PaymentRequestInterface::STATE_PROCESSING])]
    public function test_capture_request_of_the_checked_tpay_transaction_is_closed_by_its_final_status(string $tpayStatus, string $expectedState): void
    {
        $method = self::tpayMethod();
        $payment = self::payment($method, ['T1']);

        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'T1');
        $otherTransactionCapture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'T2');
        $cancelledCapture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_CANCELLED, 'T1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $requests = [$capture, $otherTransactionCapture, $cancelledCapture, $statusRequest];

        $this->handle($statusRequest, $requests, $tpayStatus);

        self::assertSame($expectedState, $capture->getState());
        self::assertSame(['redirect_url' => 'https://secure.sandbox.tpay.com/?title=TR-T1&uid=fake', 'transaction_id' => 'T1', 'title' => 'TR-T1'], $capture->getResponseData());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $otherTransactionCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_CANCELLED, $cancelledCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    #[TestWith(['correct', PaymentRequestInterface::STATE_COMPLETED])]
    #[TestWith(['refund', PaymentRequestInterface::STATE_COMPLETED])]
    #[TestWith(['canceled', PaymentRequestInterface::STATE_FAILED])]
    public function test_capture_request_left_processing_for_an_already_finished_tpay_transaction_is_closed(string $tpayStatus, string $expectedState): void
    {
        $method = self::tpayMethod();
        $payment = self::payment($method, ['T1']);
        $details = PaymentDetails::of($payment);
        $details->recordTransactionStatus('T1', $tpayStatus);
        $details->save();

        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'T1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$capture, $statusRequest], 'pending');

        self::assertSame($expectedState, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    public function test_api_error_fails_the_request_and_keeps_the_payment(): void
    {
        $method = self::tpayMethod();
        $payment = self::payment($method, ['T1']);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'T1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willThrowException(new TpayApiException('Retrieving Tpay transaction failed (HTTP 503).', 503));
        $logger = new MemoryLogger();

        $this->invoke($statusRequest, [$capture, $statusRequest], $synchronizer, $logger);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => 'Retrieving Tpay transaction failed (HTTP 503).'], $statusRequest->getResponseData());
        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $capture->getState());
        self::assertSame('warning', $logger->records[0]['level'] ?? null);
        self::assertSame(['payment_id' => 42, 'reason' => 'Retrieving Tpay transaction failed (HTTP 503).'], $logger->records[0]['context']);
    }

    #[TestWith([new TpayApiException('failed', 503)])]
    #[TestWith([new TpayAuthenticationException('failed')])]
    public function test_older_paid_transaction_completes_the_payment_when_reading_the_newest_one_fails(TpayException $exception): void
    {
        $method = self::tpayMethod();
        $payment = self::payment($method, ['T1', 'T2']);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'T1');
        $newestCapture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'T2');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static fn (PaymentInterface $synchronized, string $transactionId): string => 'T2' === $transactionId
            ? throw $exception
            : (new PaymentStateApplier(new PaymentStateMachine()))->apply($synchronized, new TpayTransaction($transactionId, 'TR-' . $transactionId, TpayTransaction::STATUS_CORRECT, 1500, 'PLN', null)));

        $this->invoke($statusRequest, [$capture, $newestCapture, $statusRequest], $synchronizer);

        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame('T1', PaymentDetails::of($payment)->getCompletedTransactionId());
        self::assertSame($method, $payment->getMethod());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $newestCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => 'failed'], $statusRequest->getResponseData());
    }

    /**
     * @param list<string> $expectedChecks
     */
    #[TestWith([new TpayApiException('T3 failed', 503), ['T3', 'T2', 'T1'], 'T3 failed'])]
    #[TestWith([new TpayTransportException('unreachable'), ['T3'], 'unreachable'])]
    public function test_only_an_unreachable_tpay_stops_the_check_and_the_first_error_is_reported(TpayException $exception, array $expectedChecks, string $expectedReason): void
    {
        $method = self::tpayMethod();
        $payment = self::payment($method, ['T1', 'T2', 'T3']);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $checked = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $transactionId) use (&$checked, $exception): string {
            $checked[] = $transactionId;

            throw 'T3' === $transactionId ? $exception : new TpayApiException($transactionId . ' failed', 404);
        });
        $logger = new MemoryLogger();

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, $logger);

        self::assertSame($expectedChecks, $checked);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => $expectedReason], $statusRequest->getResponseData());
        self::assertSame([[
            'level' => 'warning',
            'message' => 'Could not check Tpay transaction status.',
            'context' => ['payment_id' => 42, 'reason' => $expectedReason],
        ]], $logger->records);
        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
    }

    public function test_paid_method_is_restored_when_reading_an_older_transaction_fails(): void
    {
        $method = self::tpayMethod();
        $payment = self::payment($method, ['T1', 'T2']);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static fn (PaymentInterface $synchronized, string $transactionId): string => 'T2' === $transactionId
            ? PaymentStateApplierInterface::RESULT_COMPLETED
            : throw new TpayApiException('Retrieving Tpay transaction failed (HTTP 503).', 503));

        $this->invoke($statusRequest, [$statusRequest], $synchronizer);

        self::assertSame($method, $payment->getMethod());
        self::assertSame([[PaymentRequestInterface::STATE_FAILED, 'BANK_TRANSFER']], $this->saved);
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'transaction_id' => 'T2']], PaymentDetails::of($payment)->warnings());
    }

    #[TestWith([false, PaymentRequestInterface::STATE_COMPLETED])]
    #[TestWith([true, PaymentRequestInterface::STATE_FAILED])]
    public function test_paid_transaction_cancels_the_other_pending_transaction_before_the_paid_method_is_restored(bool $olderTransactionFails, string $expectedState): void
    {
        $method = self::tpayMethod();
        $payment = self::payment($method, ['T1', 'T2']);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $transactionId) use ($olderTransactionFails): string {
            if ('T1' === $transactionId) {
                return $olderTransactionFails ? throw new TpayApiException('Retrieving Tpay transaction failed (HTTP 503).', 503) : PaymentStateApplierInterface::RESULT_UNCHANGED;
            }
            $details = PaymentDetails::of($synchronized);
            $details->recordTransactionStatus($transactionId, TpayTransaction::STATUS_CORRECT);
            $details->save();

            return PaymentStateApplierInterface::RESULT_COMPLETED;
        });
        $canceled = [];
        $client = self::createStub(TpayClientInterface::class);
        $client->method('cancelTransaction')->willReturnCallback(static function (TpayCredentials $credentials, string $transactionId) use (&$canceled, $payment): void {
            $canceled[] = [$transactionId, $payment->getMethod()?->getCode()];
        });
        $client->method('getTransaction')->willReturnCallback(static function (TpayCredentials $credentials, string $transactionId) use (&$canceled): TpayTransaction {
            return new TpayTransaction($transactionId, 'TR-' . $transactionId, [] === $canceled ? TpayTransaction::STATUS_PENDING : TpayTransaction::STATUS_CANCELED, 1500, 'PLN', null);
        });

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, client: $client);

        self::assertSame([['T1', 'BANK_TRANSFER']], $canceled);
        self::assertSame(TpayTransaction::STATUS_CANCELED, PaymentDetails::of($payment)->getTransactionStatus('T1'));
        self::assertSame($method, $payment->getMethod());
        self::assertSame($expectedState, $statusRequest->getState());
    }

    public function test_other_transactions_are_not_cancelled_when_no_transaction_completes_the_payment(): void
    {
        $method = self::tpayMethod();
        $payment = self::payment($method, ['T1', 'T2']);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturn(PaymentStateApplierInterface::RESULT_UNCHANGED);
        $client = $this->createMock(TpayClientInterface::class);
        $client->expects(self::never())->method('getTransaction');
        $client->expects(self::never())->method('cancelTransaction');

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, client: $client);

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    public function test_paid_transaction_of_the_current_method_does_not_save_the_request(): void
    {
        $method = self::tpayMethod();
        $payment = self::payment($method, ['T1']);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturn(PaymentStateApplierInterface::RESULT_COMPLETED);

        $this->invoke($statusRequest, [$statusRequest], $synchronizer);

        self::assertSame([], $this->saved);
        self::assertSame([], PaymentDetails::of($payment)->warnings());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    public function test_invalid_configuration_fails_the_request(): void
    {
        $method = self::tpayMethod();
        $method->getGatewayConfig()?->setConfig(['environment' => 'sandbox']);
        $payment = self::payment($method, ['T1']);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = $this->createMock(PaymentSynchronizerInterface::class);
        $synchronizer->expects(self::never())->method('synchronize');

        $this->invoke($statusRequest, [$statusRequest], $synchronizer);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => 'Payment method "TPAY" is missing the Tpay "merchantId" setting.'], $statusRequest->getResponseData());
        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
    }

    public function test_three_newest_open_transactions_are_checked_and_only_a_completed_one_restores_the_paid_method(): void
    {
        $method = self::tpayMethod();
        $payment = self::payment($method, ['T1', 'T2', 'T3', 'T4']);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $checked = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $transactionId) use (&$checked): string {
            $checked[] = $transactionId;

            return 'T3' === $transactionId ? PaymentStateApplierInterface::RESULT_COMPLETED : PaymentStateApplierInterface::RESULT_UNCHANGED;
        });
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::once())->method('lock')->with($payment);

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, locker: $locker);

        self::assertSame(['T4', 'T3', 'T2'], $checked);
        self::assertSame($method, $payment->getMethod());
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'transaction_id' => 'T3']], PaymentDetails::of($payment)->warnings());
        self::assertSame(['payment_state' => PaymentInterface::STATE_NEW, 'transaction_id' => 'T4', 'tpay_status' => 'pending'], $statusRequest->getResponseData());
    }

    public function test_each_open_transaction_is_checked_with_the_method_that_created_it_and_that_method_is_restored(): void
    {
        $paidMethod = self::tpayMethod();
        $method = self::tpayMethod('TPAY2', '2020');
        $payment = self::payment($method, []);
        $details = PaymentDetails::of($payment);
        $details->addTransaction('T1', 'TR-T1', 'ext-T1', FakeTpay::MERCHANT_ID, 1500, 'PLN', 'TPAY');
        $details->addTransaction('T2', 'TR-T2', 'ext-T2', '2020', 1500, 'PLN', 'TPAY2');
        $details->save();
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->expects(self::once())->method('findOneBy')->with(['code' => 'TPAY'])->willReturn($paidMethod);
        $checkedWithMerchantIds = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $transactionId, TpayCredentials $credentials) use (&$checkedWithMerchantIds): string {
            $checkedWithMerchantIds[$transactionId] = $credentials->merchantId;

            return 'T1' === $transactionId ? PaymentStateApplierInterface::RESULT_COMPLETED : PaymentStateApplierInterface::RESULT_UNCHANGED;
        });

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, paymentMethodRepository: $paymentMethodRepository);

        self::assertSame(['T2' => '2020', 'T1' => FakeTpay::MERCHANT_ID], $checkedWithMerchantIds);
        self::assertSame($paidMethod, $payment->getMethod());
        self::assertSame([[PaymentRequestInterface::STATE_COMPLETED, 'TPAY2']], $this->saved);
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'transaction_id' => 'T1']], PaymentDetails::of($payment)->warnings());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    #[TestWith([null, true])]
    #[TestWith(['TPAY', false])]
    #[TestWith(['UNKNOWN', true])]
    public function test_transaction_without_a_known_creating_method_is_checked_with_the_request_method(?string $methodCode, bool $withRepository): void
    {
        $method = self::tpayMethod('TPAY2', '2020');
        $payment = self::payment($method, []);
        $details = PaymentDetails::of($payment);
        $details->addTransaction('T1', 'TR-T1', 'ext-T1', FakeTpay::MERCHANT_ID, 1500, 'PLN', $methodCode);
        $details->save();
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $paymentMethodRepository = null;
        if ($withRepository) {
            $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
            $paymentMethodRepository->method('findOneBy')->willReturn(null);
        }
        $checkedWithMerchantIds = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $transactionId, TpayCredentials $credentials) use (&$checkedWithMerchantIds): string {
            $checkedWithMerchantIds[$transactionId] = $credentials->merchantId;

            return PaymentStateApplierInterface::RESULT_COMPLETED;
        });

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, paymentMethodRepository: $paymentMethodRepository);

        self::assertSame(['T1' => '2020'], $checkedWithMerchantIds);
        self::assertSame($method, $payment->getMethod());
    }

    public function test_open_transaction_of_an_unconfigured_method_is_skipped_and_the_other_transactions_are_checked(): void
    {
        $unconfiguredMethod = self::tpayMethod();
        $unconfiguredMethod->getGatewayConfig()?->setConfig(['environment' => 'sandbox']);
        $method = self::tpayMethod('TPAY2', '2020');
        $payment = self::payment($method, []);
        $details = PaymentDetails::of($payment);
        $details->addTransaction('T1', 'TR-T1', 'ext-T1', '2020', 1500, 'PLN', 'TPAY2');
        $details->addTransaction('T2', 'TR-T2', 'ext-T2', FakeTpay::MERCHANT_ID, 1500, 'PLN', 'TPAY');
        $details->save();
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->method('findOneBy')->willReturn($unconfiguredMethod);
        $checkedTransactionIds = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $transactionId) use (&$checkedTransactionIds): string {
            $checkedTransactionIds[] = $transactionId;

            return PaymentStateApplierInterface::RESULT_UNCHANGED;
        });
        $logger = new MemoryLogger();

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, $logger, paymentMethodRepository: $paymentMethodRepository);

        self::assertSame(['T1'], $checkedTransactionIds);
        self::assertSame([[
            'level' => 'warning',
            'message' => 'Skipped Tpay transaction status check: the payment method that created the transaction is not usable.',
            'context' => ['payment_id' => 42, 'tpay_transaction_id' => 'T2', 'reason' => 'Payment method "TPAY" is missing the Tpay "merchantId" setting.'],
        ]], $logger->records);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
        self::assertSame($method, $payment->getMethod());
    }

    /**
     * @param list<PaymentRequestInterface> $requests
     */
    private function handle(PaymentRequestInterface $statusRequest, array $requests, string $tpayStatus): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $transactionId) use ($tpayStatus): string {
            $details = PaymentDetails::of($synchronized);
            $details->recordTransactionStatus($transactionId, $tpayStatus);
            $details->save();

            return PaymentStateApplierInterface::RESULT_UNCHANGED;
        });

        $this->invoke($statusRequest, $requests, $synchronizer);
    }

    /**
     * @param list<PaymentRequestInterface> $requests
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    private function invoke(PaymentRequestInterface $statusRequest, array $requests, PaymentSynchronizerInterface $synchronizer, MemoryLogger $logger = new MemoryLogger(), ?PaymentLockerInterface $locker = null, ?PaymentMethodRepositoryInterface $paymentMethodRepository = null, ?TpayClientInterface $client = null): void
    {
        $paymentRequestProvider = self::createStub(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn($statusRequest);

        $paymentRequestRepository = self::createStub(PaymentRequestRepositoryInterface::class);
        $paymentRequestRepository->method('findByPaymentIdAndStates')->willReturnCallback(
            static fn (mixed $paymentId, array $states): array => array_values(array_filter($requests, static fn (PaymentRequestInterface $request): bool => in_array($request->getState(), $states, true))),
        );
        $paymentRequestRepository->method('add')->willReturnCallback(function (PaymentRequestInterface $request): void {
            $this->saved[] = [$request->getState(), $request->getPayment()->getMethod()?->getCode()];
        });

        $handler = new StatusPaymentRequestHandler(
            $paymentRequestProvider,
            new CredentialsResolver(),
            $synchronizer,
            $locker ?? self::createStub(PaymentLockerInterface::class),
            new PaymentStateMachine(),
            $logger,
            $paymentRequestRepository,
            $paymentMethodRepository,
            $client,
        );

        $handler(new StatusPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));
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

    /**
     * @param list<string> $transactionIds
     */
    private static function payment(PaymentMethod $method, array $transactionIds): PaymentInterface
    {
        $payment = Payments::payment();
        $payment->setMethod($method);
        $details = PaymentDetails::of($payment);
        foreach ($transactionIds as $transactionId) {
            $details->addTransaction($transactionId, 'TR-' . $transactionId, 'ext-' . $transactionId, FakeTpay::MERCHANT_ID, 1500, 'PLN');
        }
        $details->save();

        return $payment;
    }

    private static function request(PaymentInterface $payment, PaymentMethod $method, string $action, string $state, ?string $transactionId): PaymentRequestInterface
    {
        $request = new PaymentRequest($payment, $method);
        $request->setAction($action);
        $request->setState($state);
        if (null !== $transactionId) {
            $request->setResponseData(['redirect_url' => 'https://secure.sandbox.tpay.com/?title=TR-' . $transactionId . '&uid=fake', 'transaction_id' => $transactionId, 'title' => 'TR-' . $transactionId]);
        }

        return $request;
    }
}
