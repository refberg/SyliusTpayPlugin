<?php

declare(strict_types=1);

namespace Refberg\SyliusTpayPlugin\EventListener;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Refberg\SyliusTpayPlugin\Config\CredentialsResolverInterface;
use Sylius\Bundle\PaymentBundle\Announcer\PaymentRequestAnnouncerInterface;
use Sylius\Component\Payment\Factory\PaymentRequestFactoryInterface;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;
use function sprintf;

/**
 * Turns a completed "sylius_payment" transition of a Tpay payment into a payment request
 * (e.g. "refund" → ACTION_REFUND, "cancel" → ACTION_CANCEL) and dispatches it.
 *
 * Saving the request flushes the transitioned payment, so the stored state is compared first under a row lock:
 * otherwise a stale transition would overwrite a state written meanwhile by a Tpay notification.
 */
final readonly class PaymentTransitionListener
{
    /**
     * @param PaymentRequestFactoryInterface<PaymentRequestInterface> $paymentRequestFactory
     * @param PaymentRequestRepositoryInterface<PaymentRequestInterface> $paymentRequestRepository
     */
    public function __construct(
        private CredentialsResolverInterface $credentialsResolver,
        private PaymentRequestFactoryInterface $paymentRequestFactory,
        private PaymentRequestRepositoryInterface $paymentRequestRepository,
        private PaymentRequestAnnouncerInterface $paymentRequestAnnouncer,
        private string $action,
        private ?EntityManagerInterface $entityManager = null,
    ) {
    }

    public function __invoke(CompletedEvent $event): void
    {
        $payment = $event->getSubject();
        if (!$payment instanceof PaymentInterface) {
            return;
        }

        $method = $payment->getMethod();
        if (!$method instanceof PaymentMethodInterface || !$this->credentialsResolver->supports($method)) {
            return;
        }

        $existing = $this->paymentRequestRepository->findOneByActionPaymentAndMethod($this->action, $payment, $method);
        if ($existing instanceof PaymentRequestInterface) {
            return;
        }

        if (!$this->entityManager instanceof EntityManagerInterface || !$this->entityManager->contains($payment)) {
            $this->createRequest($payment, $method);

            return;
        }

        $this->entityManager->wrapInTransaction(function (EntityManagerInterface $entityManager) use ($payment, $method): void {
            $storedState = $entityManager
                ->createQuery(sprintf('SELECT p.state FROM %s p WHERE p.id = :id', $entityManager->getClassMetadata($payment::class)->getName()))
                ->setParameter('id', $payment->getId())
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getSingleScalarResult();
            if ($storedState !== ($entityManager->getUnitOfWork()->getOriginalEntityData($payment)['state'] ?? null)) {
                throw OptimisticLockException::lockFailed($payment);
            }

            $this->createRequest($payment, $method);
        });
    }

    private function createRequest(PaymentInterface $payment, PaymentMethodInterface $method): void
    {
        $paymentRequest = $this->paymentRequestFactory->create($payment, $method);
        $paymentRequest->setAction($this->action);
        $this->paymentRequestRepository->add($paymentRequest);

        $this->paymentRequestAnnouncer->dispatchPaymentRequestCommand($paymentRequest);
    }
}
