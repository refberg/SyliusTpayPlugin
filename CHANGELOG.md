# Changelog

All notable changes to this project are documented in this file.
Versioning follows [Semantic Versioning](https://semver.org/): deprecations are added in 1.x minor releases,
deprecated code is removed in 2.0.

## Unreleased

## 0.9.2 (2026-12-30)

### Fixed

- A `status` payment request created through the API with a different payment method than the one that created
  the paid Tpay transaction completes the payment and restores the paid method also when the customer had switched
  the order to another payment method. In 0.9.1 the API answered with HTTP 422 and the payment stayed `new`.
  The customer's return to the shop was not affected.
- When a Tpay transaction completes the payment, the plugin asks Tpay to cancel the other pending Tpay transactions
  of that payment (at most the three newest) and reads their status again, to reduce the risk that the customer pays
  twice. In 0.9.1, when the payment had two pending Tpay transactions (for example after two capture requests through
  the API, or after a payment method switch when the cancellation of the old transaction failed, which was logged) and
  one was paid, the other could still be paid, and nothing was logged about it when the payment was completed.
  A Tpay error does not block the paid payment and is logged as an error.
- The status check continues with the older open Tpay transactions of the payment when reading a newer one fails with an
  API error. In 0.9.1 a paid older transaction waited for its notification. A connection failure or an unavailable
  Tpay OAuth endpoint still ends the check.

## 0.9.1 (2026-12-21)

### Changed

- Requires `sylius/sylius` 2.2.12+ or 2.3.2+ (0.9.0 required 2.2.15+ or 2.3.5+). Use the latest 2.2.x or 2.3.x release:
  releases before 2.2.13 and 2.3.3 lack the fixes for the Sylius security advisories GHSA-qf53-r587-295p,
  GHSA-vhpc-rcxq-vfgr and GHSA-fpgw-g9hj-m43q of 2026-11-18, releases before 2.2.15 and 2.3.5 lack the fix for
  GHSA-rqvj-fxpc-7jc4 of 2026-12-17, and Composer refuses to install them unless its security blocking is disabled.

## 0.9.0 (2026-12-21)

First release.

- Tpay OpenAPI gateway (`refberg_tpay`) built on Sylius Payment Requests, without Payum.
- Shop and API checkout with redirect to the Tpay payment page; `continue_url` payload for API clients.
- Status check after the customer returns, based on the Tpay API; thank-you page for a pending transaction
  when the customer comes back through the success URL.
- Notification endpoint: `md5sum` and `X-JWS-Signature` verification (in the notify payment provider and again
  in the handler), merchant, transaction, `hiddenDescription`, amount and currency checks; idempotent and
  order-independent; `TRUE` response, HTTP 400/404/503 and 5xx for retries.
- The capture payment request is completed or failed when the notification or the status check finds its Tpay
  transaction paid, refunded or canceled, so paying again after a canceled Tpay transaction creates a new Tpay
  transaction instead of reusing the dead payment page.
- Refunds from the admin panel: full refund, or the amount not yet refunded in the Tpay panel.
- Refunds made in the Tpay panel are recorded as external refunds; a full one marks the payment as refunded.
- Cancelling a payment in Sylius cancels pending Tpay transactions.
- Restoring the paid Tpay method when the customer switched the payment method after the redirect
  (`paid_with_previous_payment_method` warning). A Tpay transaction paid after the Sylius payment was already
  completed by another transaction, failed or cancelled is logged as `critical`.
- A canceled Tpay transaction does not fail a payment that was switched to another payment method (outside Tpay
  or another Tpay method, also when the customer later switched back) once its capture request was cancelled.
- When Sylius cancels the capture payment request of a Tpay transaction that is still `pending` (e.g. the customer
  switched the payment method), the plugin asks Tpay to cancel that transaction. The result is only logged;
  a refusal from Tpay is logged as `critical`, because the transaction may have been paid.
- The status check and the cancellation read and cancel each Tpay transaction with the credentials of the Tpay
  method that created it, and a paid transaction restores that method on the payment. Transactions whose method
  is unknown (deleted method) are handled with the method of the payment request. A transaction whose method is no
  longer a configured Tpay method is skipped by the status check with a warning in the log, and is not cancelled by
  the cancellation, which logs an error and fails.
- Cancelling a Tpay payment in Sylius while a Tpay notification changes the same payment does not overwrite the
  state written by the notification: the transition fails with `Doctrine\ORM\OptimisticLockException` (HTTP 409 in
  the API) and nothing is saved. `sylius:cancel-unpaid-orders` stops on this exception; some orders of its batch
  cancelled before the conflict may already be saved, the others (including the conflicting order) are not, and the
  next run finishes them. Only a paid payment protects the order from that run: otherwise the order stays in
  `awaiting_payment`, so the next run cancels it. A refund in Sylius racing the `CHARGEBACK` notification of a full
  refund made in the Tpay panel fails the same way (HTTP 409); the payment stays `refunded`.
- Applications without the Sylius shop, admin panel or Twig Hooks.
- `refberg_tpay.http_timeout` container parameter, `refberg_tpay.http_client` and `refberg_tpay.cache` services.
- Support for Sylius 2.2.15+ and 2.3.5+, PHP 8.2 to 8.5 and Symfony 6.4, 7.4 and 8.x. Sylius 2.2.15 and 2.3.5 are
  the first versions with the fixes for the Sylius security advisories GHSA-qf53-r587-295p, GHSA-vhpc-rcxq-vfgr and
  GHSA-fpgw-g9hj-m43q of 2026-11-18 and GHSA-rqvj-fxpc-7jc4 of 2026-12-17 (Composer refuses to install the
  vulnerable versions).
- Conflicts with `api-platform/metadata` 5.1+, which every API Platform 5.1 component requires: API Platform 5.1
  (released 2026-12-19) is not supported yet. With Sylius 2.3.5 the `ApiPlatform\Metadata\UriVariablesFromIriInterface`
  alias of API Platform 5.1 points to the Sylius `IriConverter`, which does not implement that interface, and with
  Sylius 2.3.6 a mix of `api-platform/metadata` 5.1 with `api-platform/symfony` 5.0 makes the alias point to a class
  that does not implement it; in both cases the service container is invalid (`lint:container` fails).
