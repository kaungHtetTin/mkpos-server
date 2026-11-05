# Business setup (large-screen application)

New business owners see three animated setup slides after registration: business name, optional phone/address, currency/time zone and optional logo; payment methods; and adding a product. Phone and address use the existing `shop_phone` and `shop_address` profile settings shared with Settings and receipts. Phone is text (up to 50 characters) so leading zeroes and international prefixes are preserved; address supports multiple lines (up to 1000 characters). Omitting these fields in older clients preserves existing contact details. The final screen opens Sell when products exist, or Products when the inventory is empty. Core POS setup does not require online-shop configuration, customers, suppliers, staff, printers, or receipt customization.

Registration creates a `business_setup_v1` JSON setting and enables Cash. Setup is onboarding for the registering business owner, with no link in the main navigation drawer. Existing businesses without pending setup and businesses that have already completed setup do not open the wizard, including through an old direct link. Staff do not load or see setup. Mobile uses dedicated `/setup/business`, `/setup/payments`, `/setup/product` and `/setup/complete` pages backed by the same pending onboarding state, with no drawer entry.

Completed slides are saved on the server. Finish later preserves the mounted source workspace and its search, pagination and scroll state. A scoped session-only deferral avoids reopening setup on each refresh; reopening the app can resume pending setup. Browser Back/Forward follows the slides. Reduced-motion preferences disable slide and completion animations.

Step changes use a short fade-out followed by a directional slide-in: advancing moves left, while Back reverses the motion. Only one form is mounted at a time, and controls are disabled during the outgoing transition. Browser navigation cancels an interrupted animation before applying the latest destination. Reduced motion changes steps immediately; entered values remain in the wizard's existing state.

The first-product form reuses stock/purchase-unit conversions. Cost is optional and stock can be zero. The third slide contains only the add-product form; import and skip choices are excluded. Product creation stores its ID under the locked business setup record, allowing completion retries without duplicate inventory or opening-stock movements. Businesses without product-management access can finish without adding a product. Owners can use Finish later to pause setup.

## API

- `GET /api/business-setup`: owner-only state, saved basics, payment methods, product count and capability flags.
- `PUT /api/business-setup`: owner + subscription; actions `start`, `basics`, `payments`, `finish`.
- `POST /api/business-setup/product`: owner + subscription + products permission; creates the first product once.

All state uses the existing business-scoped settings table. No schema migration is needed. Currency is protected after sales or purchases have been recorded. Retail pricing and existing pricing rules are preserved.

## Validation

- `npm test -- src/components/BusinessSetup.test.jsx src/components/AuthScreen.test.jsx src/useModuleNavigation.test.jsx src/translations.test.js` in `frontend/`.
- `php artisan test --filter=BusinessSetupTest` in `laravel/`, using a dedicated test database and its configured credentials.
- `node scripts/check-business-setup.cjs` with the frontend dev server running. `SETUP_ORIGIN` overrides the default `http://127.0.0.1:5174`.

The browser test intercepts every API call. It verifies desktop light/dark themes, narrow reflow, Myanmar labels, reduced motion, resume after refresh, Back/Forward, one-time product creation after completion failure, existing-business exclusion, the absence of a drawer link, pending-onboarding source-state retention, staff exclusion, optional logo controls, and the add-product-only layout. Screenshots and results are written to `artifacts/business-setup/`.
