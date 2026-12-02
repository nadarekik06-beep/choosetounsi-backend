# Smart exchange: audit and plan (2026-12-02)

## 1. What exists today

* **Case record:** `complaints` + `complaint_items` + `complaint_events` (timeline) + `complaint_costs` (after-sale money) + `seller_adjustments` (settlement debits). An exchange is a complaint with `resolution_type = exchange`.
* **Old exchange rules:** same product only, same price only, fee per parcel size (`delivery_size_rates.exchange_fee`), the seller accepts or refuses first, the admin approves, the replacement is reserved and the Intigo parcel is booked synchronously at approval. Statuses: `requested → seller_accepted/seller_rejected/escalated → admin_approved → exchange_in_transit → exchanged → exchange_completed` (+ `exchange_failed`).
* **Pages:** storefront `ComplaintRequestForm` (shared by `/complaints/new`, the order drawer and the guest tracking page), `/complaints`, seller `/seller/complaints`, admin `/complaints` + `ReturnDrawer`. PDF `pdf/exchange-slip`.
* **Window:** `Complaint::COMPLAINT_WINDOW_HOURS = 48` (constant, not configurable).
* **Settings pattern:** `platform_settings` key/JSON (e.g. `returns.policy`) and `delivery_settings` / `delivery_size_rates`.

## 2. Order flow

Only an admin confirms (`seller_orders.admin_confirmed_at`, `ParcelStatus::ADMIN_ONLY_TARGETS`). The seller's "prepared" queues `SendIntigoParcel` → `ParcelSender`.

## 3. Intigo

`IntigoClient` (fake / live by `INTIGO_MODE`). **A real exchange mechanism already exists:** `POST /parcels/exchange` (`old_parcel_nid`, `exchange_price`, `package_size`, `description`, `note`, `can_open`, `pickup_index`), used by `ExchangeSender`. Webhooks (HMAC verified) are routed to `ExchangeStatusSync` when the nid belongs to a complaint. The parcel has no client reference (cid) at Intigo, so an unanswered call must never be re-sent automatically.

## 4. Prices

`PricingService` (client price: seller price + included fee, or the seller price for separate-fee sellers) over `PromotionService` (promotions / flash / admin promotions). Order lines freeze `display_unit_price`, `included_fee_total`. Commission: `CommissionService::rateFor()` (product override > seller override > plan > bracket).

## 5. Stock

`product_variants.stock` or `products.stock`; `OrderStock::reserve()` (locked decrement); releases are stamped.

## 7. Problems / inconsistencies against the target flow

* Replacement limited to the same product at exactly the same price (compared on seller base prices).
* The seller decides before the admin; nothing waits for the seller to prepare the parcel.
* The Intigo call is synchronous inside the admin approval: no queue, no retry on a rate limit.
* A failed exchange kept the replacement stock held.
* Exchange window not configurable.
* A return could still be opened on the other units of a line with an exchange in progress.
* Reference price ignored delivery-fee modes.

## Plan

* Extend the complaint case (same timeline, costs, adjustments, webhook routing, guest access) with `complaints.exchange_flow = 2` and a 1:1 `exchange_requests` table holding the choice and every frozen amount. **No existing row changes:** exchanges filed before this release finish on the old flow.
* One status set (`complaints.status`), exposed to every screen as a `stage`: requested, approved, rejected, cancelled, preparing, shipped, exchanged, returned_to_seller, completed, exchange_failed.
* `App\Services\Exchanges`: `ExchangeSettings`, `ExchangeCatalog` (eligibility and suggestions, using `PricingService`), `ExchangeService` (every transition: history, stock, money, notifications).
* `SendExchangeParcel` job over the existing `POST /parcels/exchange`.
* New client / guest / seller / admin endpoints, admin "Exchanges" page, seller "Exchanges" page, storefront exchange flow, contact block.
* New exchanges through the old `POST /complaints` are closed (`config/exchanges.php: legacy_intake`).
