<?php

declare(strict_types=1);

namespace Refberg\SyliusTpayPlugin\CommandHandler;

use LogicException;
use Psr\Log\LoggerInterface;
use Refberg\SyliusTpayPlugin\Api\Exception\TpayApiException;
use Refberg\SyliusTpayPlugin\Api\Exception\TpayException;
use Refberg\SyliusTpayPlugin\Api\Exception\TpayTransportException;
use Refberg\SyliusTpayPlugin\Api\Model\TpayTransaction;
use Refberg\SyliusTpayPlugin\Api\TpayClientInterface;
use Refberg\SyliusTpayPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusTpayPlugin\Config\InvalidConfigurationException;
use Refberg\SyliusTpayPlugin\Payment\PaymentDetails;
use Refberg\SyliusTpayPlugin\Payment\PaymentSynchronizerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use function array_shift;
use function array_slice;
use function in_array;
use function is_string;
use function sprintf;

/**
 * @internal
 *
 * @property StateMachineInterface $stateMachine
 * @property LoggerInterface $logger
 */
trait PaymentRequestHandlerTrait
{
    /**
     * @param array<string, mixed> $responseData
     */
    private function completeRequest(PaymentRequestInterface $paymentRequest, array $responseData): void
    {
        $paymentRequest->setResponseData($responseData);
        $this->transitionRequest($paymentRequest, PaymentRequestTransitions::TRANSITION_COMPLETE);
    }

    private function failRequest(PaymentRequestInterface $paymentRequest, string $reason): void
    {
        $paymentRequest->setResponseData(['error' => $reason]);
        $this->transitionRequest($paymentRequest, PaymentRequestTransitions::TRANSITION_FAIL);
    }

    private function transitionRequest(PaymentRequestInterface $paymentRequest, string $transition): void
    {
        if ($this->stateMachine->can($paymentRequest, PaymentRequestTransitions::GRAPH, $transition)) {
            $this->stateMachine->apply($paymentRequest, PaymentRequestTransitions::GRAPH, $transition);
        }
    }

    /**
     * Sylius reuses a capture request that is not final, so a finished Tpay transaction would send the customer back to a dead payment page.
     *
     * @param PaymentRequestRepositoryInterface<PaymentRequestInterface>|null $paymentRequestRepository
     * @param string|null $transactionId null closes the capture requests of every Tpay transaction with a final status
     */
    private function closeCaptureRequests(?PaymentRequestRepositoryInterface $paymentRequestRepository, PaymentInterface $payment, ?string $transactionId = null): void
    {
        if (!$paymentRequestRepository instanceof PaymentRequestRepositoryInterface) {
            return;
        }

        $details = PaymentDetails::of($payment);
        foreach ($paymentRequestRepository->findByPaymentIdAndStates($payment->getId(), [PaymentRequestInterface::STATE_PROCESSING]) as $captureRequest) {
            $captureTransactionId = $captureRequest->getResponseData()['transaction_id'] ?? null;
            if (
                !is_string($captureTransactionId) ||
                (null !== $transactionId && $transactionId !== $captureTransactionId) ||
                !in_array($captureRequest->getAction(), [PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::ACTION_AUTHORIZE], true)
            ) {
                continue;
            }

            $status = $details->getTransactionStatus($captureTransactionId);
            $transition = match (true) {
                TpayTransaction::isPaidStatus($status), TpayTransaction::STATUS_REFUND === $status => PaymentRequestTransitions::TRANSITION_COMPLETE,
                TpayTransaction::STATUS_CANCELED === $status => PaymentRequestTransitions::TRANSITION_FAIL,
                default => null,
            };
            if (null !== $transition) {
                $this->transitionRequest($captureRequest, $transition);
            }
        }
    }

    /**
     * The method that created the Tpay transaction; transactions saved without its code fall back to the given method.
     *
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    private function transactionMethod(?PaymentMethodRepositoryInterface $paymentMethodRepository, PaymentDetails $details, string $transactionId, PaymentMethodInterface $fallback): PaymentMethodInterface
    {
        $code = $details->getTransactionMethodCode($transactionId);
        if (null === $code || $code === $fallback->getCode() || !$paymentMethodRepository instanceof PaymentMethodRepositoryInterface) {
            return $fallback;
        }

        $method = $paymentMethodRepository->findOneBy(['code' => $code]);

        return $method instanceof PaymentMethodInterface ? $method : $fallback;
    }

    /**
     * The customer switched to another payment method after being redirected to Tpay, then paid the old
     * Tpay transaction anyway. Refunds from Sylius use the payment's method, so it must be the Tpay method that was paid.
     */
    private function restorePaidMethod(PaymentInterface $payment, PaymentMethodInterface $method, string $transactionId): void
    {
        if ($payment->getMethod() === $method) {
            return;
        }

        $previousMethod = $payment->getMethod();
        $payment->setMethod($method);

        // The applier saved its own details; a fresh read keeps completed_transaction_id.
        $details = PaymentDetails::of($payment);
        $details->addWarning(PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, $transactionId);
        $details->save();
        $this->logger->warning('Tpay paid the payment after the customer switched to another payment method; the Tpay method was restored.', [
            'payment_id' => $payment->getId(),
            'tpay_transaction_id' => $transactionId,
            'switched_to_method' => $previousMethod?->getCode(),
        ]);
    }

    /**
     * CaptureCancelledListener cannot be relied on for these transactions: what it can read depends on the Sylius encryption settings and on the order in which entities are loaded.
     *
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    private function cancelOtherTransactions(PaymentSynchronizerInterface $synchronizer, ?TpayClientInterface $client, CredentialsResolverInterface $credentialsResolver, ?PaymentMethodRepositoryInterface $paymentMethodRepository, PaymentInterface $payment, PaymentMethodInterface $fallback): void
    {
        if (!$client instanceof TpayClientInterface) {
            return;
        }

        $uncheckedTransactionIds = PaymentDetails::of($payment)->getOpenTransactionIds();
        foreach (array_slice($uncheckedTransactionIds, 0, 3) as $transactionId) {
            array_shift($uncheckedTransactionIds);
            $status = null;
            $refusal = '';
            $reason = null;
            $unreachable = false;

            try {
                $credentials = $credentialsResolver->resolve($this->transactionMethod($paymentMethodRepository, PaymentDetails::of($payment), $transactionId, $fallback));
                $status = $client->getTransaction($credentials, $transactionId)->status;
                if (TpayTransaction::STATUS_PENDING === $status) {
                    try {
                        $client->cancelTransaction($credentials, $transactionId);
                    } catch (TpayApiException $exception) {
                        if ($exception->isTransient() || $exception->isAuthorizationError()) {
                            throw $exception;
                        }
                        // Tpay refuses to cancel a transaction that has just been paid, so the status is read again.
                        $refusal = ' ' . $exception->getMessage();
                    }
                    $status = $client->getTransaction($credentials, $transactionId)->status;
                }

                if (TpayTransaction::isPaidStatus($status)) {
                    $synchronizer->synchronize($payment, $transactionId, $credentials);
                } elseif (!in_array($status, [TpayTransaction::STATUS_REFUND, TpayTransaction::STATUS_CANCELED], true)) {
                    $reason = sprintf('Tpay transaction "%s" has the status "%s".%s', $transactionId, $status, $refusal);
                }
            } catch (TpayException|InvalidConfigurationException $exception) {
                $reason = $exception->getMessage();
                $unreachable = $exception instanceof TpayTransportException;
            }

            if (null !== $status) {
                $details = PaymentDetails::of($payment);
                $details->recordTransactionStatus($transactionId, $status);
                $details->save();
            }
            if (null === $reason) {
                continue;
            }

            $message = TpayTransaction::isPaidStatus($status)
                ? 'Another Tpay transaction of a paid payment is paid too, but it could not be verified; refund it manually in the Tpay panel.'
                : 'Could not cancel another Tpay transaction of a paid payment; check it in the Tpay panel.';
            $this->logger->error($message, [
                'payment_id' => $payment->getId(),
                'tpay_transaction_id' => $transactionId,
                'tpay_status' => $status,
                'reason' => $reason,
            ]);
            if ($unreachable) {
                break;
            }
        }

        if ([] !== $uncheckedTransactionIds) {
            $this->logger->error('Other open Tpay transactions of a paid payment were not checked; check them in the Tpay panel.', [
                'payment_id' => $payment->getId(),
                'tpay_transaction_ids' => $uncheckedTransactionIds,
            ]);
        }
    }

    private static function corePayment(PaymentRequestInterface $paymentRequest): PaymentInterface
    {
        $payment = $paymentRequest->getPayment();
        if (!$payment instanceof PaymentInterface) {
            throw new LogicException('Tpay payment requests require a Sylius Core payment.');
        }

        return $payment;
    }
}
