<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusTpayPlugin\Unit\CommandHandler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusTpayPlugin\Api\Exception\TpayApiException;
use Refberg\SyliusTpayPlugin\Api\Exception\TpayAuthenticationException;
use Refberg\SyliusTpayPlugin\Api\Exception\TpayException;
use Refberg\SyliusTpayPlugin\Api\Exception\TpayTransportException;
use Refberg\SyliusTpayPlugin\Api\Model\TpayTransaction;
use Refberg\SyliusTpayPlugin\Api\TpayClientInterface;
use Refberg\SyliusTpayPlugin\Command\NotifyPaymentRequest;
use Refberg\SyliusTpayPlugin\CommandHandler\NotifyPaymentRequestHandler;
use Refberg\SyliusTpayPlugin\Config\CredentialsResolver;
use Refberg\SyliusTpayPlugin\Config\TpayCredentials;
use Refberg\SyliusTpayPlugin\EventListener\CaptureCancelledListener;
use Refberg\SyliusTpayPlugin\Notification\Notification;
use Refberg\SyliusTpayPlugin\Notification\NotificationParserInterface;
use Refberg\SyliusTpayPlugin\Order\TpayTransactionValidator;
use Refberg\SyliusTpayPlugin\Payment\PaymentDetails;
use Refberg\SyliusTpayPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusTpayPlugin\Payment\PaymentStateApplier;
use Refberg\SyliusTpayPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusTpayPlugin\Payment\PaymentSynchronizer;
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
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Marking;
use Tests\Refberg\SyliusTpayPlugin\Support\FakeTpay;
use Tests\Refberg\SyliusTpayPlugin\Support\MemoryLogger;
use Tests\Refberg\SyliusTpayPlugin\Support\Payments;
use Tests\Refberg\SyliusTpayPlugin\Support\PaymentStateMachine;
use function array_filter;
use function array_key_first;
use function array_shift;
use function array_values;
use function count;
use function is_string;
use function str_starts_with;

final class NotifyPaymentRequestHandlerTest extends TestCase
{
    /** @var list<string> Tpay API calls as "GET transactionId" or "CANCEL transactionId" */
    private array $tpayCalls = [];

    public function test_invalid_configuration_fails_the_request(): void
    {
        $parser = $this->createMock(NotificationParserInterface::class);
        $parser->expects(self::never())->method('parseStoredPayload');
        [$handler, $paymentRequest] = $this->handler(self::createStub(PaymentSynchronizerInterface::class), $parser, ['environment' => 'sandbox']);

        $handler(new NotifyPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
        self::assertSame(['error' => 'Payment method "TPAY" is missing the Tpay "merchantId" setting.'], $paymentRequest->getResponseData());
    }

    public function test_rejected_notification_fails_the_request_without_locking_or_api_calls(): void
    {
        $synchronizer = $this->createMock(PaymentSynchronizerInterface::class);
        $synchronizer->expects(self::never())->method('synchronize');
        $synchronizer->expects(self::never())->method('synchronizeRefunds');
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::never())->method('lock');
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::parserReturning(null), locker: $locker);

        $handler(new NotifyPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
        self::assertSame(['error' => 'Invalid notification signature or body.'], $paymentRequest->getResponseData());
    }

    public function test_title_of_another_payment_is_rejected(): void
    {
        $synchronizer = $this->createMock(PaymentSynchronizerInterface::class);
        $synchronizer->expects(self::never())->method('synchronize');
        $synchronizer->expects(self::never())->method('synchronizeRefunds');
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::parserReturning(self::notification(Notification::TYPE_PAYMENT, 'TR-OTHER')));

        $handler(new NotifyPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
        self::assertSame(['error' => 'Tpay transaction is not linked to this payment.'], $paymentRequest->getResponseData());
    }

    public function test_refund_notification_synchronizes_refunds_before_the_payment(): void
    {
        $calls = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronizeRefunds')->willReturnCallback(static function (mixed $payment, string $transactionId) use (&$calls): void {
            $calls[] = 'synchronizeRefunds ' . $transactionId;
        });
        $synchronizer->method('synchronize')->willReturnCallback(static function (mixed $payment, string $transactionId) use (&$calls): string {
            $calls[] = 'synchronize ' . $transactionId;

            return PaymentStateApplierInterface::RESULT_UNCHANGED;
        });
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::parserReturning(self::notification(Notification::TYPE_REFUND, 'TR-T1')));

        $handler(new NotifyPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));

        self::assertSame(['synchronizeRefunds T1', 'synchronize T1'], $calls);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $paymentRequest->getState());
    }

    public function test_payment_notification_does_not_synchronize_refunds(): void
    {
        $synchronizer = $this->createMock(PaymentSynchronizerInterface::class);
        $synchronizer->expects(self::never())->method('synchronizeRefunds');
        $synchronizer->expects(self::once())->method('synchronize')->willReturn(PaymentStateApplierInterface::RESULT_UNCHANGED);
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::parserReturning(self::notification(Notification::TYPE_PAYMENT, 'TR-T1')));

        $handler(new NotifyPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $paymentRequest->getState());
    }

    #[TestWith([PaymentStateApplierInterface::RESULT_COMPLETED, true])]
    #[TestWith([PaymentStateApplierInterface::RESULT_UNCHANGED, false])]
    public function test_only_a_completed_payment_restores_the_paid_method(string $result, bool $restored): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturn($result);
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::once())->method('lock');
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::parserReturning(self::notification(Notification::TYPE_PAYMENT, 'TR-T1')), locker: $locker);
        $payment = $paymentRequest->getPayment();
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);

        $handler(new NotifyPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));

        self::assertSame($restored ? $paymentRequest->getMethod() : $otherMethod, $payment->getMethod());
        self::assertSame([
            'type' => Notification::TYPE_PAYMENT,
            'transaction_id' => 'T1',
            'title' => 'TR-T1',
            'result' => $result,
            'payment_state' => PaymentInterface::STATE_NEW,
        ], $paymentRequest->getResponseData());
    }

    public function test_only_capture_requests_of_the_notified_transaction_are_closed(): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $payment, string $transactionId): string {
            $details = PaymentDetails::of($payment);
            $details->recordTransactionStatus($transactionId, 'correct');
            $details->save();

            return PaymentStateApplierInterface::RESULT_UNCHANGED;
        });
        $requests = [];
        $repository = self::createStub(PaymentRequestRepositoryInterface::class);
        $repository->method('findByPaymentIdAndStates')->willReturnCallback(static function () use (&$requests): array {
            return $requests;
        });
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::parserReturning(self::notification(Notification::TYPE_PAYMENT, 'TR-T1')), paymentRequestRepository: $repository);
        $payment = $paymentRequest->getPayment();
        self::assertInstanceOf(PaymentInterface::class, $payment);
        $details = PaymentDetails::of($payment);
        $details->addTransaction('T2', 'TR-T2', 'ext-T2', FakeTpay::MERCHANT_ID, 1500, 'PLN');
        $details->recordTransactionStatus('T2', 'canceled');
        $details->save();
        $capture = self::processingRequest($paymentRequest, PaymentRequestInterface::ACTION_CAPTURE, 'T1');
        $otherTransactionCapture = self::processingRequest($paymentRequest, PaymentRequestInterface::ACTION_CAPTURE, 'T2');
        $captureWithoutTransaction = self::processingRequest($paymentRequest, PaymentRequestInterface::ACTION_CAPTURE, null);
        $refund = self::processingRequest($paymentRequest, PaymentRequestInterface::ACTION_REFUND, 'T1');
        $requests = [$otherTransactionCapture, $captureWithoutTransaction, $refund, $capture];

        $handler(new NotifyPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $otherTransactionCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $captureWithoutTransaction->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $refund->getState());
    }

    public function test_other_pending_transaction_is_cancelled_and_its_status_is_read_again(): void
    {
        [$payment, $logger] = $this->payFirstTransaction(['T2'], ['GET T2' => ['pending', 'canceled']]);

        self::assertSame(['GET T1', 'GET T2', 'CANCEL T2', 'GET T2'], $this->tpayCalls);
        self::assertSame('canceled', PaymentDetails::of($payment)->getTransactionStatus('T2'));
        self::assertSame('T1', PaymentDetails::of($payment)->getCompletedTransactionId());
        self::assertSame([], $logger->records);
    }

    /**
     * @param list<array{type: string, transaction_id: string}> $warnings
     */
    #[TestWith(['paid', 1500, [['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'transaction_id' => 'T2']]])]
    #[TestWith(['correct', 1500, [['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'transaction_id' => 'T2']]])]
    #[TestWith(['paid', 1400, []])]
    #[TestWith(['correct', 1400, []])]
    #[TestWith(['refund', 1500, []])]
    #[TestWith(['refund', 1400, []])]
    #[TestWith(['canceled', 1500, []])]
    #[TestWith(['canceled', 1400, []])]
    public function test_other_transaction_with_a_final_status_is_never_cancelled(string $status, int $amount, array $warnings): void
    {
        [$payment, $logger] = $this->payFirstTransaction(['T2'], ['GET T2' => [$status]], $amount);

        self::assertNotContains('CANCEL T2', $this->tpayCalls);
        self::assertSame($status, PaymentDetails::of($payment)->getTransactionStatus('T2'));
        self::assertSame($warnings, PaymentDetails::of($payment)->warnings());
        self::assertSame([], $logger->records);
    }

    public function test_other_transaction_with_another_amount_is_cancelled_without_an_error(): void
    {
        [$payment, $logger] = $this->payFirstTransaction(['T2'], ['GET T2' => ['pending', 'canceled']], 1400);

        self::assertContains('CANCEL T2', $this->tpayCalls);
        self::assertSame('canceled', PaymentDetails::of($payment)->getTransactionStatus('T2'));
        self::assertSame([], $logger->records);
    }

    #[TestWith(['paid'])]
    #[TestWith(['correct'])]
    public function test_other_transaction_paid_just_before_the_refused_cancel_request_is_a_duplicate_payment(string $status): void
    {
        [$payment, $logger] = $this->payFirstTransaction(['T2'], ['GET T2' => ['pending', $status], 'CANCEL T2' => [new TpayApiException('refused', 409)]]);

        self::assertSame(['GET T1', 'GET T2', 'CANCEL T2', 'GET T2', 'GET T2'], $this->tpayCalls);
        self::assertSame([['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'transaction_id' => 'T2']], PaymentDetails::of($payment)->warnings());
        self::assertSame('T1', PaymentDetails::of($payment)->getCompletedTransactionId());
        self::assertSame([], $logger->records);
    }

    #[TestWith(['canceled'])]
    #[TestWith(['refund'])]
    public function test_other_transaction_finished_before_the_refused_cancel_request_is_not_an_error(string $status): void
    {
        [$payment, $logger] = $this->payFirstTransaction(['T2'], ['GET T2' => ['pending', $status], 'CANCEL T2' => [new TpayApiException('refused', 409)]]);

        self::assertSame($status, PaymentDetails::of($payment)->getTransactionStatus('T2'));
        self::assertSame([], PaymentDetails::of($payment)->warnings());
        self::assertSame([], $logger->records);
    }

    #[TestWith([null, 'Tpay transaction "T3" has the status "pending".'])]
    #[TestWith([new TpayApiException('refused', 409), 'Tpay transaction "T3" has the status "pending". refused'])]
    public function test_other_transaction_still_pending_after_the_cancel_request_is_logged_and_the_next_one_is_cancelled(?TpayException $refusal, string $reason): void
    {
        [$payment, $logger] = $this->payFirstTransaction(['T2', 'T3'], ['GET T3' => ['pending'], 'CANCEL T3' => [$refusal ?? ''], 'GET T2' => ['pending', 'canceled']]);

        self::assertSame(['GET T1', 'GET T3', 'CANCEL T3', 'GET T3', 'GET T2', 'CANCEL T2', 'GET T2'], $this->tpayCalls);
        self::assertSame('pending', PaymentDetails::of($payment)->getTransactionStatus('T3'));
        self::assertSame('canceled', PaymentDetails::of($payment)->getTransactionStatus('T2'));
        self::assertSame([self::cancelError('T3', 'pending', $reason)], $logger->records);
    }

    /**
     * @param array<string, list<string|TpayException>> $answers
     * @param list<string> $calls
     */
    #[TestWith([['GET T3' => ['error']], ['GET T3'], 'Tpay transaction "T3" has the status "error".'])]
    #[TestWith([['GET T3' => ['pending', 'error']], ['GET T3', 'CANCEL T3', 'GET T3'], 'Tpay transaction "T3" has the status "error".'])]
    #[TestWith([['GET T3' => ['pending', 'error'], 'CANCEL T3' => [new TpayApiException('refused', 409)]], ['GET T3', 'CANCEL T3', 'GET T3'], 'Tpay transaction "T3" has the status "error". refused'])]
    public function test_other_transaction_with_an_unknown_status_is_logged_and_the_next_one_is_cancelled(array $answers, array $calls, string $reason): void
    {
        [$payment, $logger] = $this->payFirstTransaction(['T2', 'T3'], $answers + ['GET T2' => ['pending', 'canceled']]);

        self::assertSame(['GET T1', ...$calls, 'GET T2', 'CANCEL T2', 'GET T2'], $this->tpayCalls);
        self::assertSame('canceled', PaymentDetails::of($payment)->getTransactionStatus('T2'));
        self::assertSame([self::cancelError('T3', 'error', $reason)], $logger->records);
    }

    #[TestWith([new TpayApiException('failed', 503)])]
    #[TestWith([new TpayApiException('failed', 429)])]
    #[TestWith([new TpayApiException('failed', 401)])]
    #[TestWith([new TpayApiException('failed', 403)])]
    #[TestWith([new TpayAuthenticationException('failed')])]
    public function test_tpay_error_for_one_transaction_is_logged_and_the_next_one_is_cancelled(TpayException $exception): void
    {
        [$payment, $logger, $paymentRequest] = $this->payFirstTransaction(['T2', 'T3'], ['GET T3' => ['pending'], 'CANCEL T3' => [$exception], 'GET T2' => ['pending', 'canceled']]);

        self::assertSame(['GET T1', 'GET T3', 'CANCEL T3', 'GET T2', 'CANCEL T2', 'GET T2'], $this->tpayCalls);
        self::assertSame('canceled', PaymentDetails::of($payment)->getTransactionStatus('T2'));
        self::assertSame([self::cancelError('T3', 'pending', 'failed')], $logger->records);
        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $paymentRequest->getState());
    }

    /**
     * @param array<string, list<string|TpayException>> $answers
     * @param list<string> $calls
     */
    #[DataProvider('unreachableTpay')]
    public function test_unreachable_tpay_stops_cancelling_and_the_unchecked_transactions_are_logged(array $answers, array $calls, ?string $knownStatus): void
    {
        [$payment, $logger, $paymentRequest] = $this->payFirstTransaction(['T2', 'T3', 'T4'], $answers);

        self::assertSame(['GET T1', ...$calls], $this->tpayCalls);
        self::assertSame([self::cancelError('T4', $knownStatus, 'unreachable'), self::uncheckedError(['T3', 'T2'])], $logger->records);
        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $paymentRequest->getState());
    }

    /**
     * @return iterable<string, array{array<string, list<string|TpayException>>, list<string>, string|null}>
     */
    public static function unreachableTpay(): iterable
    {
        $exception = new TpayTransportException('unreachable');

        yield 'first read' => [['GET T4' => [$exception]], ['GET T4'], null];
        yield 'cancel' => [['GET T4' => ['pending'], 'CANCEL T4' => [$exception]], ['GET T4', 'CANCEL T4'], 'pending'];
        yield 'read after the cancel' => [['GET T4' => ['pending', $exception]], ['GET T4', 'CANCEL T4', 'GET T4'], 'pending'];
        yield 'read after the refused cancel' => [['GET T4' => ['pending', $exception], 'CANCEL T4' => [new TpayApiException('refused', 409)]], ['GET T4', 'CANCEL T4', 'GET T4'], 'pending'];
    }

    public function test_paid_transaction_that_cannot_be_verified_is_logged_and_keeps_the_recorded_payment_details(): void
    {
        [$payment, $logger] = $this->payFirstTransaction(['T2', 'T3', 'T4'], [
            'GET T4' => ['correct'],
            'GET T3' => ['correct', new TpayTransportException('unreachable')],
        ]);

        $details = PaymentDetails::of($payment);
        self::assertSame('T1', $details->getCompletedTransactionId());
        self::assertSame('correct', $details->getTransactionStatus('T3'));
        self::assertSame('pending', $details->getTransactionStatus('T2'));
        self::assertSame([['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'transaction_id' => 'T4']], $details->warnings());
        self::assertSame([
            [
                'level' => 'error',
                'message' => 'Another Tpay transaction of a paid payment is paid too, but it could not be verified; refund it manually in the Tpay panel.',
                'context' => ['payment_id' => 42, 'tpay_transaction_id' => 'T3', 'tpay_status' => 'correct', 'reason' => 'unreachable'],
            ],
            self::uncheckedError(['T2']),
        ], $logger->records);
    }

    /**
     * @param array<string, list<string|TpayException>> $answers
     */
    #[TestWith([['GET T2' => ['correct']], 1400])]
    #[TestWith([['GET T2' => ['correct', new TpayTransportException('unreachable')]], 1500])]
    #[TestWith([['GET T2' => ['pending', 'canceled']], 1400])]
    #[TestWith([['GET T2' => ['pending', 'paid'], 'CANCEL T2' => [new TpayApiException('refused', 409)]], 1400])]
    #[TestWith([['GET T2' => ['refund']], 1500])]
    public function test_capture_cancelled_after_the_paid_method_is_restored_does_not_cancel_a_finished_transaction(array $answers, int $amount): void
    {
        [$payment, , $paymentRequest] = $this->payFirstTransaction(['T2'], $answers, $amount);
        $capture = self::processingRequest($paymentRequest, PaymentRequestInterface::ACTION_CAPTURE, 'T2');
        $capture->setState(PaymentRequestInterface::STATE_CANCELLED);
        self::assertSame($payment, $capture->getPayment());
        $client = $this->createMock(TpayClientInterface::class);
        $client->expects(self::never())->method('cancelTransaction');

        (new CaptureCancelledListener(new CredentialsResolver(), $client))(new CompletedEvent($capture, new Marking()));
    }

    public function test_only_the_three_newest_other_transactions_are_cancelled_and_the_rest_is_logged(): void
    {
        [$payment, $logger] = $this->payFirstTransaction(['T2', 'T3', 'T4', 'T5', 'T6'], [
            'GET T6' => ['pending', 'canceled'],
            'GET T5' => ['pending', 'canceled'],
            'GET T4' => ['pending', 'canceled'],
        ]);

        self::assertSame(['CANCEL T6', 'CANCEL T5', 'CANCEL T4'], array_values(array_filter($this->tpayCalls, static fn (string $call): bool => str_starts_with($call, 'CANCEL'))));
        self::assertSame(['T3', 'T2'], PaymentDetails::of($payment)->getOpenTransactionIds());
        self::assertSame([self::uncheckedError(['T3', 'T2'])], $logger->records);
    }

    public function test_other_transactions_are_cancelled_with_the_method_that_created_them(): void
    {
        $unconfiguredMethod = self::tpayMethod('TPAY3');
        $unconfiguredMethod->getGatewayConfig()?->setConfig(['environment' => 'sandbox']);
        $methods = ['TPAY2' => self::tpayMethod('TPAY2', '2020'), 'TPAY3' => $unconfiguredMethod];
        $repository = self::createStub(PaymentMethodRepositoryInterface::class);
        $repository->method('findOneBy')->willReturnCallback(static fn (array $criteria): ?PaymentMethod => is_string($criteria['code']) ? $methods[$criteria['code']] ?? null : null);
        $merchantIds = [];
        $client = self::createStub(TpayClientInterface::class);
        $client->method('getTransaction')->willReturn(new TpayTransaction('T', 'TR-T', 'pending', 1500, 'PLN', null));
        $client->method('cancelTransaction')->willReturnCallback(static function (TpayCredentials $credentials, string $transactionId) use (&$merchantIds): void {
            $merchantIds[$transactionId] = $credentials->merchantId;
        });
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $transactionId): string {
            $details = PaymentDetails::of($synchronized);
            $details->recordTransactionStatus($transactionId, TpayTransaction::STATUS_CORRECT);
            $details->save();

            return PaymentStateApplierInterface::RESULT_COMPLETED;
        });
        $logger = new MemoryLogger();
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::parserReturning(self::notification(Notification::TYPE_PAYMENT, 'TR-T1')), logger: $logger, paymentMethodRepository: $repository, client: $client);
        $payment = $paymentRequest->getPayment();
        self::assertInstanceOf(PaymentInterface::class, $payment);
        $details = PaymentDetails::of($payment);
        $details->addTransaction('T2', 'TR-T2', 'ext-T2', '2020', 1500, 'PLN', 'TPAY2');
        $details->addTransaction('T3', 'TR-T3', 'ext-T3', FakeTpay::MERCHANT_ID, 1500, 'PLN');
        $details->addTransaction('T4', 'TR-T4', 'ext-T4', FakeTpay::MERCHANT_ID, 1500, 'PLN', 'TPAY3');
        $details->save();

        $handler(new NotifyPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));

        self::assertSame(['T3' => FakeTpay::MERCHANT_ID, 'T2' => '2020'], $merchantIds);
        self::assertSame(self::cancelError('T4', null, 'Payment method "TPAY3" is missing the Tpay "merchantId" setting.'), $logger->records[0]);
    }

    #[TestWith([PaymentStateApplierInterface::RESULT_UNCHANGED])]
    #[TestWith([PaymentStateApplierInterface::RESULT_WARNING])]
    #[TestWith([PaymentSynchronizerInterface::RESULT_INVALID])]
    public function test_other_transactions_are_cancelled_only_when_the_notified_transaction_completes_the_payment(string $result): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturn($result);
        $client = $this->createMock(TpayClientInterface::class);
        $client->expects(self::never())->method('getTransaction');
        $client->expects(self::never())->method('cancelTransaction');
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::parserReturning(self::notification(Notification::TYPE_PAYMENT, 'TR-T1')), client: $client);

        $handler(new NotifyPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $paymentRequest->getState());
    }

    /**
     * Handles the notification of the paid T1 for a payment that also has the given pending transactions.
     *
     * @param list<string> $otherTransactionIds
     * @param array<string, list<string|TpayException>> $answers Tpay answers by "GET transactionId" or "CANCEL transactionId", the last one is repeated
     *
     * @return array{PaymentInterface, MemoryLogger, PaymentRequestInterface}
     */
    private function payFirstTransaction(array $otherTransactionIds, array $answers, int $otherTransactionAmount = 1500): array
    {
        $answers['GET T1'] = ['correct'];
        $answer = function (string $call) use (&$answers): string {
            $this->tpayCalls[] = $call;
            $queue = $answers[$call] ?? [''];
            $next = $queue[array_key_first($queue)] ?? '';
            if (count($queue) > 1) {
                array_shift($answers[$call]);
            }

            return $next instanceof TpayException ? throw $next : $next;
        };
        $client = self::createStub(TpayClientInterface::class);
        $client->method('getTransaction')->willReturnCallback(static fn (TpayCredentials $credentials, string $transactionId): TpayTransaction => new TpayTransaction($transactionId, 'TR-' . $transactionId, $answer('GET ' . $transactionId), 'T1' === $transactionId ? 1500 : $otherTransactionAmount, 'PLN', 'ext-' . $transactionId));
        $client->method('cancelTransaction')->willReturnCallback(static function (TpayCredentials $credentials, string $transactionId) use ($answer): void {
            $answer('CANCEL ' . $transactionId);
        });
        $synchronizer = new PaymentSynchronizer($client, new TpayTransactionValidator(), new PaymentStateApplier(new PaymentStateMachine()));
        $logger = new MemoryLogger();
        [$handler, $paymentRequest] = $this->handler($synchronizer, self::parserReturning(self::notification(Notification::TYPE_PAYMENT, 'TR-T1')), logger: $logger, client: $client);
        $payment = $paymentRequest->getPayment();
        self::assertInstanceOf(PaymentInterface::class, $payment);
        $details = PaymentDetails::of($payment);
        foreach ($otherTransactionIds as $transactionId) {
            $details->addTransaction($transactionId, 'TR-' . $transactionId, 'ext-' . $transactionId, FakeTpay::MERCHANT_ID, 1500, 'PLN');
        }
        $details->save();

        $handler(new NotifyPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));

        return [$payment, $logger, $paymentRequest];
    }

    /**
     * @return array{level: string, message: string, context: array<string, mixed>}
     */
    private static function cancelError(string $transactionId, ?string $status, string $reason): array
    {
        return [
            'level' => 'error',
            'message' => 'Could not cancel another Tpay transaction of a paid payment; check it in the Tpay panel.',
            'context' => ['payment_id' => 42, 'tpay_transaction_id' => $transactionId, 'tpay_status' => $status, 'reason' => $reason],
        ];
    }

    /**
     * @param list<string> $transactionIds
     *
     * @return array{level: string, message: string, context: array<string, mixed>}
     */
    private static function uncheckedError(array $transactionIds): array
    {
        return [
            'level' => 'error',
            'message' => 'Other open Tpay transactions of a paid payment were not checked; check them in the Tpay panel.',
            'context' => ['payment_id' => 42, 'tpay_transaction_ids' => $transactionIds],
        ];
    }

    private static function processingRequest(PaymentRequestInterface $notifyRequest, string $action, ?string $transactionId): PaymentRequestInterface
    {
        $request = new PaymentRequest($notifyRequest->getPayment(), $notifyRequest->getMethod());
        $request->setAction($action);
        $request->setState(PaymentRequestInterface::STATE_PROCESSING);
        if (null !== $transactionId) {
            $request->setResponseData(['transaction_id' => $transactionId]);
        }

        return $request;
    }

    private static function parserReturning(?Notification $notification): NotificationParserInterface
    {
        $parser = self::createStub(NotificationParserInterface::class);
        $parser->method('parseStoredPayload')->willReturn($notification);

        return $parser;
    }

    private static function notification(string $type, string $title): Notification
    {
        return new Notification($type, FakeTpay::MERCHANT_ID, $title, 'ext-T1', Notification::TYPE_REFUND === $type ? Notification::STATUS_CHARGEBACK : Notification::STATUS_TRUE, 1500, 'PLN');
    }

    /**
     * @param array<string, string>|null $config
     * @param PaymentRequestRepositoryInterface<PaymentRequestInterface>|null $paymentRequestRepository
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     *
     * @return array{NotifyPaymentRequestHandler, PaymentRequestInterface}
     */
    private function handler(
        PaymentSynchronizerInterface $synchronizer,
        NotificationParserInterface $parser,
        ?array $config = null,
        ?PaymentLockerInterface $locker = null,
        ?PaymentRequestRepositoryInterface $paymentRequestRepository = null,
        LoggerInterface $logger = new NullLogger(),
        ?PaymentMethodRepositoryInterface $paymentMethodRepository = null,
        ?TpayClientInterface $client = null,
    ): array {
        $method = self::tpayMethod();
        if (null !== $config) {
            $method->getGatewayConfig()?->setConfig($config);
        }

        $payment = Payments::payment();
        $payment->setMethod($method);
        $details = PaymentDetails::of($payment);
        $details->addTransaction('T1', 'TR-T1', 'ext-T1', FakeTpay::MERCHANT_ID, 1500, 'PLN');
        $details->save();

        $paymentRequest = new PaymentRequest($payment, $method);
        $paymentRequest->setAction(PaymentRequestInterface::ACTION_NOTIFY);
        $paymentRequest->setPayload(['http_request' => ['content' => 'signed body', 'headers' => []]]);

        $paymentRequestProvider = self::createStub(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn($paymentRequest);

        $handler = new NotifyPaymentRequestHandler(
            $paymentRequestProvider,
            new CredentialsResolver(),
            $parser,
            $synchronizer,
            $locker ?? self::createStub(PaymentLockerInterface::class),
            new PaymentStateMachine(),
            $logger,
            $paymentRequestRepository,
            $paymentMethodRepository,
            $client,
        );

        return [$handler, $paymentRequest];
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
