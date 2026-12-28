# Changelog

All notable changes to the AxiTrace PHP SDK are documented in this file.
This project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.13.0]

### Added

- Value basis fields on `TransactionEvent`, for a shop whose revenue is not what the buyer paid:
  `setValueBasis()` (`VALUE_BASIS_*`: which amount the revenue is), `setLinePriceBasis()`
  (`LINE_PRICE_BASIS_*`: whether product prices include tax), `setGrossTotal()` (what the buyer
  paid) and `setShippingNet()` (shipping without tax, sent together with `setShipping()`). They
  are sent as `valueBasis`, `linePriceBasis`, `grossTotal` and `shippingNet`, and profit tracking
  restores the order value from them. Revenue in reports and ROAS stays the amount you send. Each
  is sent only when set; an unknown value or a negative amount throws `ValidationException`.

## [1.12.2]

### Fixed

- A `CustomEvent` without properties now sends `"properties":{}` instead of `"properties":[]`.
  PHP encodes an empty array as a JSON array, and the ingestion API rejected the event with
  `400 Bad request` (`cannot unmarshal array`), so such an event was never recorded. The
  ingestion API accepts `[]` from 2026-11-27 as well, so older SDK releases recover without
  an upgrade.

## [1.12.1]

### Fixed

- `formSubmit()` and `transaction()` now send the user ID set with `setUserId()` (or
  `withContext()`) as a root `user_id`. Both helpers bypass `track()`, so the value was dropped
  and the visitor ID in `client.customId` became the event's user ID - the Meta Conversions API
  `external_id` - instead of the user you identified. `client.customId` still carries the
  visitor ID, so the event keeps joining the browsing history. Needs the ingestion API that
  reads the root `user_id` on `/v1/form/submit` and `/v1/transaction`; an older one ignores it.

## [1.12.0]

### Added

- Products on lead events: `FormSubmitEvent`, `SubscribeEvent`, `StartTrialEvent` and
  `CustomEvent` gain `addProduct()` and `setProducts()` with the `TransactionEvent` signatures,
  accepting an `AxiTrace\Model\Product` or a plain array in the transaction line shape. They are
  sent as a root `products` array on `/v1/form/submit`, `/v1/subscribe`, `/v1/start_trial` and
  `/v1/custom-events`.
- `FormSubmitEvent::setValue()` and `SubscribeEvent::setValue()` send a root `value` and
  `currency` (context for the Leads workspace, never revenue).
- `SubscribeEvent::setEventSalt()` and `StartTrialEvent::setEventSalt()`: a retried submission
  with the same salt is stored once.
- The `formSubmit()`, `subscribe()` and `startTrial()` helpers read `products` and `eventSalt`
  (and on `formSubmit()` / `subscribe()` `value` with `currency`) from their existing `$params`.
- Lead message: `setMessage()` / `getMessage()` on `FormSubmitEvent`, `SubscribeEvent`,
  `StartTrialEvent` and `CustomEvent` send the visitor's inquiry text as a root `message`
  (plain text, normalized by `AxiTrace\Model\MessageNormalizer`, at most 5000 characters,
  a longer one is cut with an ellipsis). The `formSubmit()`, `subscribe()` and `startTrial()`
  helpers take a string `message` from `$params`; a non-string `message` stays in params.

### Notes

- Products are always optional and never stop a lead: a line without `sku`, `name`, a readable
  `finalUnitPrice` or a `quantity` above 0, or in another currency than the event value (or,
  without one, than the first priced line), is dropped while the event is still sent.
  `unitCost` is never sent on a lead event.
- `TransactionEvent` behavior is unchanged; product normalization moved into the shared
  `AxiTrace\Model\ProductNormalizer`.
- Calls that do not use the new methods send exactly the same payload as before.

## [1.11.0]

### Added

- The click ids the AxiTrace JavaScript SDK persists since 0.24.0 are read from their
  first-party cookies when the current URL does not carry them, in the same
  `v2|<firstSeenMs>|<id>` format and with the same windows: `_axi_msclkid` -> `msclkid`,
  `_axi_twclid` -> `twclid` (90 days), `_axi_epik` -> `epik` (60 days), `_axi_li_fat_id`
  -> `li_fat_id` (30 days), `_axi_sccid` -> `sccid` (28 days).
- When neither the URL nor the AxiTrace cookie has the click id, the ad platform's own
  cookie is read (never written): `_uetmsclkid` (Microsoft UET, the `_uet` prefix is
  removed), `_twclid` (X, JSON or the bare id), `_epik` (Pinterest) and `li_fat_id`
  (LinkedIn). A value that is empty or longer than 500 characters is ignored.
- Snapchat's click id is read from its own URL parameter `ScCid` as well as `sccid`;
  `ScCid` wins when both are present.

## [1.10.0]

### Fixed

- Ad click ids persisted by the AxiTrace JavaScript SDK are read from their first-party
  cookies when the current URL does not carry them: `_ttclid` -> `ttclid`, `_gclid` ->
  `gclid`, `_gbraid` -> `gbraid`, `_wbraid` -> `wbraid` (90 days) and `_rdt_cid` ->
  `rdt_cid`, `_oppref` -> `oppref` (28 days). Before, only `$_GET` was read, so a conversion
  sent from a request without the click id in its URL (a form POST, a checkout step) left
  without it and TikTok, Google Ads, Reddit and OpenAI Ads could not attribute it.
- The click id in the URL still wins over the cookie, a value passed in the event params or
  through `setAttributionParams()` wins over both, and a cookie that is not in the
  `v2|<firstSeenMs>|<id>` format or is older than its window is ignored, exactly as the
  JavaScript SDK does.
- `oppref` (OpenAI Ads click id) is now read from the URL as well.

### Added

- Reddit Pixel `_rdt_uuid` and OpenAI Ads pixel `__obref` cookies are sent as `rdt_uuid` and
  `obref`.

## [1.9.0]

### Added

- Profit tracking cost fields on `TransactionEvent`: `setTax()`, `setShipping()` (shipping the
  buyer paid, tax included), `setTaxesIncluded()` and `setCosts($shipping, $paymentFee,
  $handling)` for what the order cost you. They are sent as `tax`, `shipping`, `taxesIncluded`
  and `costs` on `/v1/transaction`.
- Per product: `unitCost` (what one unit cost you) and `externalId` (the product id in your store
  platform), as array keys or through `Product::setUnitCost()` and `Product::setExternalId()`.
- Costs in another currency than the revenue, or below 0, throw `ValidationException` before
  sending.
- `AxiTrace::refund()` and `AxiTrace\Model\Event\RefundEvent` send a refund or a cancellation to
  `POST /v1/refund` (secret key only): order id, refund id, time, amount, currency, cancellation
  flag and refunded lines. A refund reduces profit and POAS; ROAS is not changed.
- Guide: README section "Profit tracking: cost fields and refunds".

### Notes

- A transaction that uses none of the new setters is sent exactly as in 1.8.0.
- `Product::toArray()`, used by cart and catalog events, never includes `unitCost` or
  `externalId`.

## [1.8.0]

### Added

- `TransactionEvent::setRecordedAt(\DateTimeInterface)` and the `recorded_at` (or
  `recordedAt`) key of `transaction()` params: the time the order was placed, sent as
  `recordedAt` in UTC. Set it whenever a transaction is sent later than it happened (a
  queue, a cron re-send of failed deliveries, a backfill); without it the order is dated
  at the moment it reaches AxiTrace.
- `transaction()` accepts a `DateTimeInterface` or an ISO 8601 string and throws
  `ValidationException` for anything it cannot read, before sending.
- Guide: https://axitrace.com/docs/troubleshooting/server-side-sending

## [1.7.0]

### Added

- `AxiTrace\Model\Event\CustomEvent` sends a workspace-defined custom event to
  `POST /v1/custom-events`. Define the event key first in the AxiTrace admin panel
  (workspace Settings, Advanced, Custom Events); an undefined key is rejected.
- Constructor: event key, properties, optional value, currency, transaction id and
  event id. When no event id is passed, a UUID v4 is generated, so the request can be
  retried safely: the endpoint deduplicates on `event_id` for 5 minutes.
- `setClientId()` and `setSessionId()` link the event to the visitor (the `vt_vid` and
  `vt_sid` cookie values).
- Guide: https://axitrace.com/docs/events/custom-events

## [1.6.0]

### Added

- `withContext()` accepts a `consent` key carrying the visitor's marketing consent
  state: `granted`, `denied` or `unknown`. The value travels as `params.consent` on
  every event sent afterwards, including `/v1/transaction` and `/v1/page/view`, and
  tells AxiTrace whether the conversion may be forwarded to your ad platforms.
- Any other consent value throws `AxiTrace\Exception\ValidationException`, so a typo
  fails on your side instead of silently disabling the consent signal.

### Notes

- Omitting the `consent` key keeps the previous behaviour: no `params.consent` is sent
  and the server treats the event as having an unknown consent state.
- A purchase from a visitor who refused marketing cookies is still recorded in your
  AxiTrace reports, but it is stripped of ad identifiers and never forwarded to an ad
  platform.
