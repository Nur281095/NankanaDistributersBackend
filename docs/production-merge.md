# Production merge decisions

"Selected main" and "main kept" describe the merge choice. Files changed after that are listed under "Files differing from main".

- `app/Filament/Resources/OrderResource/RelationManagers/ItemsRelationManager.php`: selected main because the live file matches a blob in main history.
- `app/Http/Resources/OrderResource.php`: selected main because the live file matches a blob in main history.
- `app/Services/NotificationService.php`: selected main because the live file matches a blob in main history.
- `app/Services/OrderSlipBuilder.php`: selected main because the live file matches a blob in main history.
- `resources/views/orders/slip.blade.php`: selected main because the live file matches a blob in main history.
- `tests/Feature/Api/AuthAndAddressTest.php`: selected main because the live file matches a blob in main history.
- `tests/Feature/Payments/PaymentGatewayTest.php`: selected main because the live file matches a blob in main history.
- `app/Filament/Resources/SettingResource/Pages/EditSetting.php`: selected main after the live-to-main diff showed no deleted production lines.
- `app/Filament/Resources/UserResource.php`: selected main after the live-to-main diff showed no deleted production lines.
- `app/Filament/Resources/UserResource/Pages/ViewUser.php`: selected main after the live-to-main diff showed no deleted production lines.
- `app/Filament/Support/SettingsFormHelper.php`: selected main after the live-to-main diff showed no deleted production lines.
- `app/Http/Controllers/Api/V1/SettingController.php`: selected main after the live-to-main diff showed no deleted production lines.
- `app/Http/Resources/UserResource.php`: selected main after the live-to-main diff showed no deleted production lines.
- `app/Models/Offer.php`: selected main after the live-to-main diff showed no deleted production lines.
- `app/Models/User.php`: selected main after the live-to-main diff showed no deleted production lines.
- `app/Policies/UserPolicy.php`: selected main after the live-to-main diff showed no deleted production lines.
- `app/Providers/Filament/AdminPanelProvider.php`: selected main after the live-to-main diff showed no deleted production lines.
- `app/Services/Auth/AccountDeletionService.php`: selected main after the live-to-main diff showed no deleted production lines.
- `app/Services/SettingsService.php`: selected main after the live-to-main diff showed no deleted production lines.
- `resources/views/legal/terms-of-service.blade.php`: selected main after the live-to-main diff showed no deleted production lines.

## Conflicted files (main side kept in every hunk)

Method: in each conflict hunk the production side was a strict subset of main (older pricing, shop/customer, loyalty, delivery-zone, phone-verification code). Main's side was kept; no production-only line was lost in a hunk. Production lines that merged cleanly outside hunks were kept except where noted.

- `app/Filament/Forms/ProductForm.php`: main kept. Removed `required()`/`visible()` on `customer_price` that production's change auto-merged onto the wrong field (main's customer price is optional and always visible). File equals main.
- `app/Filament/Resources/OrderResource.php`, `OrderResource/Pages/ListOrders.php`, `ViewOrder.php`, `app/Filament/Resources/ProductResource.php`: main kept (account type, loyalty section, cancel action, remembered dates, map action, customer price entries).
- `app/Http/Requests/Api/Auth/RegisterRequest.php`, `app/Services/Auth/AuthService.php`: main kept (`account_type`, `shop_name` required for shops, `setTemporaryPassword`).
- `app/Http/Resources/ProductResource.php`, `app/Services/HomeService.php`, `CatalogService.php`, `CartService.php`, `CheckoutService.php`, `OfferPricingService.php`, `OfferService.php`, `OrderTotalsCalculator.php`, `app/Jobs/AnnounceOfferJob.php`, `app/Models/Product.php`: main kept (price audience for shop vs customer, delivery/COD rules).
- `app/Models/Order.php`: main kept (`points_redeemed` fillable and cast, `releaseDeletedOrder` inside a transaction).
- `app/Services/OrderService.php`: main kept (loyalty return/cap, discount amount, totals with delivery correction, expected delivery date).
- `database/seeders/SettingsSeeder.php`: main kept (`delivery_charges` 0, `tax_percent` 0.50). Production seeded 150. Production's live value is in its settings table, so the seeder only affects fresh installs.
- `resources/views/legal/privacy-policy.blade.php`: main kept (adds account type, delivery location, shop verification sections).
- `routes/web.php`: main kept (`View` import; same routes as production).
- `tests/Feature/Api/HomeTest.php`: equals main (production deleted it). Staged.

Settings, casts and routes: all of main's are kept. No production-only settings, casts or routes were found in the conflicted files.

## Uncertainties

- Production snapshot lacks the migrations listed below. Running them on the production database is the real deployment step.
- Pricing: main's `OfferPricingService` rounds with `roundPaisa` (scale 1). Production truncated `0.5` to scale 0. Results should match; the full test suite has not been run on the final files.
- No released-app source matches version 1.0.4+7. The compatibility tests take request and response shapes from `prod-snapshot` and an earlier mobile commit.

## Files differing from main

- Release fixes: `app/Services/OrderService.php`, `PaymentGatewayService.php`, `phpunit.xml`, `tests/Feature/Admin/OrderEditTest.php`, `tests/Feature/Payments/PaymentGatewayTest.php`.
- Guest order setting: `app/Services/CheckoutService.php`, `SettingsService.php`, `app/Filament/Support/SettingsFormHelper.php`, `database/seeders/SettingsSeeder.php`, the `_001400_add_block_guest_orders_setting` migration, `tests/Feature/Api/CartAndCheckoutTest.php`, `CustomerOrderRulesTest.php`, `OfferPricingTest.php`, `ShopVerificationOrderTest.php`.
- New: `tests/Feature/Api/ReleasedAppCompatibilityTest.php`, `LegacyAndroidCompatibilityTest.php`, this document.
- From production: `public/images/bill/footer-urdu.jpg`.

The main-branch test suite, including the tests the production snapshot had dropped, is present.

## Migrations absent from prod-snapshot

2026_12_20_000000_create_delivery_coverage_tables, 2026_12_20_000000_create_delivery_zone_candidate_imports_table, 2026_12_20_000100_add_delivery_zone_drafts, 2026_12_26_000100_add_shop_verification, _000200_add_shop_verification_setting, _000300_add_account_type_to_users, _000400_add_customer_pricing, _000500_add_customer_order_rules, _000600_create_point_transactions_table, _000700_add_loyalty_settings, _000800_create_rewards_tables, _000900_add_delivery_area_setting, _001000_add_expected_delivery_date, _001100_add_phone_verification_to_users_table, _001200_create_phone_verifications_table, _001300_add_phone_verification_setting, _001400_add_block_guest_orders_setting.

All except _001400 are in main. Production has no migration that this branch lacks. No existing migration differs from main. The integration remains subject to rehearsal and final review.

## Guest orders

Setting `block_guest_orders`, default off.

- Off: guests order without an account, as on `prod-snapshot`. Phone, shop verification and delivery area checks do not apply to them. With shop verification on, guests pay customer prices, but the customer minimum order and COD maximum are not applied.
- On: placing a guest order returns 403 `login_required`. The checkout summary still works.
- This differs from `ACCOUNTS.md` ("Guests cannot order"), which holds only with the setting on.

## Release fixes

- Delivered order deletion leaves consumed stock unchanged.
- A successful payment received after cancellation is recorded once and flagged as refund due for manual review. The order remains cancelled.
- PHPUnit runs with a 1 GB memory limit.

## Deferred: items 3 and 4 of the review (payment callbacks)
