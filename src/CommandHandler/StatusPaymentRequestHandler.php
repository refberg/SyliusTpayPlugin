<?php

declare(strict_types=1);

namespace Refberg\SyliusTpayPlugin\CommandHandler;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusTpayPlugin\Api\Exception\TpayException;
use Refberg\SyliusTpayPlugin\Api\Exception\TpayTransportException;
use Refberg\SyliusTpayPlugin\Api\TpayClientInterface;
use Refberg\SyliusTpayPlugin\Command\StatusPaymentRequest;
use Refberg\SyliusTpayPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusTpayPlugin\Config\InvalidConfigurationException;
use Refberg\SyliusTpayPlugin\Payment\PaymentDetails;
use Refberg\SyliusTpayPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusTpayPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusTpayPlugin\Payment\PaymentSynchronizerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use function array_slice;

/**
 * Runs when the customer comes back from Tpay (after-pay) or when an API client asks for the status.
 *
 * The state is taken from GET /transactions/{transactionId}; query parameters of the return URL are ignored.
 *
 * @internal
 */
final readonly class StatusPaymentRequestHandler
{
    use PaymentRequestHandlerTrait;

    private const MAX_CHECKED_TRANSACTIONS = 3;

    /**
     * @param PaymentRequestRepositoryInterface<PaymentRequestInterface>|null $paymentRequestRepository
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    public function __construct(
        private PaymentRequestProviderInterface $paymentRequestProvider,
        private CredentialsResolverInterface $credentialsResolver,
        private PaymentSynchronizerInterface $synchronizer,
        private PaymentLockerInterface $paymentLocker,
        private StateMachineInterface $stateMachine,
        private LoggerInterface $logger = new NullLogger(),
        private ?PaymentRequestRepositoryInterface $paymentRequestRepository = null,
        private ?PaymentMethodRepositoryInterface $paymentMethodRepository = null,
        private ?TpayClientInterface $client = null,
    ) {
    }

    public function __invoke(StatusPaymentRequest $command): void
    {
        $paymentRequest = $this->paymentRequestProvider->provide($command);
        $payment = self::corePayment($paymentRequest);
        $paid = null;
        $firstError = null;

        try {
            $method = $paymentRequest->getMethod();
            $credentials = $this->credentialsResolver->resolve($method);
            $this->paymentLocker->lock($payment);

            $details = PaymentDetails::of($payment);
            foreach (array_slice($details->getOpenTransactionIds(), 0, self::MAX_CHECKED_TRANSACTIONS) as $transactionId) {
                $transactionMethod = $this->transactionMethod($this->paymentMethodRepository, $details, $transactionId, $method);

                try {
                    $transactionCredentials = $transactionMethod === $method ? $credentials : $this->credentialsResolver->resolve($transactionMethod);
                } catch (InvalidConfigurationException $exception) {
                    $this->logger->warning('Skipped Tpay transaction status check: the payment method that created the transaction is not usable.', [
                        'payment_id' => $payment->getId(),
                        'tpay_transaction_id' => $transactionId,
                        'reason' => $exception->getMessage(),
                    ]);

                    continue;
                }

                try {
                    if (PaymentStateApplierInterface::RESULT_COMPLETED === $this->synchronizer->synchronize($payment, $transactionId, $transactionCredentials)) {
                        $paid = [$transactionMethod, $transactionId];
                    }
                } catch (TpayException $exception) {
                    $firstError ??= $exception;
                    // Every further timeout would keep the payment locked longer.
                    if ($exception instanceof TpayTransportException) {
                        break;
                    }
                }
            }
            $this->closeCaptureRequests($this->paymentRequestRepository, $payment);
            if ($firstError instanceof TpayException) {
                throw $firstError;
            }
        } catch (TpayException|InvalidConfigurationException $exception) {
            $this->logger->warning('Could not check Tpay transaction status.', [
                'payment_id' => $payment->getId(),
                'reason' => $exception->getMessage(),
            ]);
            $this->failRequest($paymentRequest, $exception->getMessage());
            if (null !== $paid) {
                $this->cancelOtherTransactions($this->synchronizer, $this->client, $this->credentialsResolver, $this->paymentMethodRepository, $payment, $paymentRequest->getMethod());
                $this->saveRequestAndRestorePaidMethod($paymentRequest, $payment, ...$paid);
            }

            return;
        }

        $details = PaymentDetails::of($payment);
        $currentTransactionId = $details->getCurrentTransactionId();

        $this->completeRequest($paymentRequest, [
            'payment_state' => $payment->getState(),
            'transaction_id' => $currentTransactionId,
            'tpay_status' => null !== $currentTransactionId ? $details->getTransactionStatus($currentTransactionId) : null,
        ]);
        if (null !== $paid) {
            $this->cancelOtherTransactions($this->synchronizer, $this->client, $this->credentialsResolver, $this->paymentMethodRepository, $payment, $paymentRequest->getMethod());
            $this->saveRequestAndRestorePaidMethod($paymentRequest, $payment, ...$paid);
        }
    }

    private function saveRequestAndRestorePaidMethod(PaymentRequestInterface $paymentRequest, PaymentInterface $payment, PaymentMethodInterface $method, string $transactionId): void
    {
        if ($payment->getMethod() !== $method) {
            // On a method change Sylius cancels the requests of other methods that are open in the database, so the finished one is saved first.
            $this->paymentRequestRepository?->add($paymentRequest);
        }
        $this->restorePaidMethod($payment, $method, $transactionId);
    }
}
