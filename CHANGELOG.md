# Changelog

All notable changes to this project are documented in this file.
Versioning follows [Semantic Versioning](https://semver.org/): deprecations are added in 1.x minor releases,
deprecated code is removed in 2.0.

## Unreleased

### Added

- Tpay OpenAPI gateway (`refberg_tpay`) built on Sylius Payment Requests, without Payum.
- Shop and API checkout with redirect to the Tpay payment page; `continue_url` payload for API clients.
- Status check after the customer returns, based on the Tpay API; thank-you page for a pending transaction
  when the customer comes back through the success URL.
- Notification endpoint: `md5sum` and `X-JWS-Signature` verification (in the notify payment provider and again
  in the handler), merchant, transaction, `hiddenDescription`, amount and currency checks; idempotent and
  order-independent; `TRUE` response, HTTP 400/404/503 and 5xx for retries.
- Refunds from the admin panel: full refund, or the amount not yet refunded in the Tpay panel.
- Refunds made in the Tpay panel are recorded as external refunds; a full one marks the payment as refunded.
- Cancelling a payment in Sylius cancels pending Tpay transactions.
- Restoring the paid Tpay method when the customer switched the payment method after the redirect
  (`paid_with_previous_payment_method` warning).
- When Sylius cancels the capture payment request of a Tpay transaction that is still `pending` (e.g. the customer
  switched the payment method), the plugin asks Tpay to cancel that transaction. The result is only logged;
  a refusal from Tpay is logged as `critical`, because the transaction may have been paid.
- Applications without the Sylius shop, admin panel or Twig Hooks.
- `refberg_tpay.http_timeout` container parameter, `refberg_tpay.http_client` and `refberg_tpay.cache` services.
- Support for Sylius 2.2.15+ and 2.3.5+, PHP 8.2 to 8.5 and Symfony 6.4, 7.4 and 8.x.

### Changed

- Requires `sylius/sylius` 2.2.15+ or 2.3.5+, the first versions with the fixes for the Sylius security advisories
  GHSA-qf53-r587-295p, GHSA-vhpc-rcxq-vfgr and GHSA-fpgw-g9hj-m43q of 2026-11-18 and GHSA-rqvj-fxpc-7jc4 of 2026-12-17
  (Composer refuses to install the vulnerable versions).
- A Tpay transaction paid after the Sylius payment was already completed by another transaction, failed or cancelled
  is logged as `critical` instead of `error`. The warning names in the payment details are unchanged.
- New optional last constructor arguments: `PaymentStateApplier` (`CredentialsResolverInterface`,
  `PaymentRequestRepositoryInterface`), `NotifyPaymentRequestHandler` and `StatusPaymentRequestHandler` (`PaymentRequestRepositoryInterface`),
  `PaymentTransitionListener` (`EntityManagerInterface`; without it the stored payment state is not checked),
  `StatusPaymentRequestHandler` and `CancelPaymentRequestHandler` (`PaymentMethodRepositoryInterface`; without it every
  Tpay transaction is checked and cancelled with the method of the payment request).
- `PaymentDetails::addTransaction()` has a new optional last argument `?string $methodCode`, stored as `method_code`
  of the Tpay transaction and read by `PaymentDetails::getTransactionMethodCode()`.
- Conflicts with `api-platform/symfony` 5.1+. With API Platform 5.1.0 (released 2026-12-19) and Sylius 2.3.5, the
  `ApiPlatform\Metadata\UriVariablesFromIriInterface` alias points to the Sylius `IriConverter`, which does not
  implement that interface, so the service container is invalid (`lint:container` fails). The conflict will be removed
  once Sylius ships a fix.

### Deprecated

- Nothing yet.

### Fixed

- The capture payment request is completed or failed when the notification or the status check finds its Tpay
  transaction paid, refunded or canceled (the status check also closes capture requests left processing for Tpay transactions
  that were already finished), so paying again after a canceled Tpay transaction creates a new Tpay transaction
  instead of reusing the dead payment page.
- A canceled Tpay transaction no longer fails a payment that was switched to another payment method (outside Tpay
  or another Tpay method, also when the customer later switched back) once its capture request was cancelled.
- Cancelling a Tpay payment in Sylius while a Tpay notification changes the same payment no longer overwrites the
  state written by the notification (e.g. a paid payment saved as `cancelled`, with no Tpay transaction cancelled and
  no warning). The transition fails with `Doctrine\ORM\OptimisticLockException` (HTTP 409 in the API) and nothing is
  saved. `sylius:cancel-unpaid-orders` stops on this exception; some orders of its batch cancelled before the conflict
  may already be saved, the others (including the conflicting order) are not, and the next run finishes them. Only
  a paid payment protects the order from that run: otherwise the order stays in `awaiting_payment`, so the next run
  cancels it. A refund in Sylius racing the `CHARGEBACK` notification of a full refund made in the Tpay panel may now
  fail the same way (HTTP 409) instead of completing without calling Tpay; the payment stays `refunded` either way.
- The status check (the customer's return from Tpay or the `status` payment request through the API) and the
  cancellation read and cancel each Tpay transaction with the credentials of the Tpay method that created it, and a
  paid transaction restores that method on the payment. Before, the method of the payment request was used for all
  transactions of the payment, so after a switch between two Tpay methods a paid transaction of the first method was
  not completed (another merchant) or was completed without restoring its method and without the
  `paid_with_previous_payment_method` warning (the same merchant), and the cancellation could not reach it. Tpay
  transactions created before the plugin stored their method, and transactions whose method was deleted, are handled
  as before. A transaction whose method is no longer a configured Tpay method is skipped by the status check with a
  warning in the log, and is not cancelled by the cancellation, which logs an error and fails.

### Removed

- Nothing yet.
