# Keepz saved customer cards

In the customer order checkout an authenticated customer can pay normally, opt in to saving a new card, select and pay with a saved card, or remove a card. Guest, wallet, and automated billing flows do not use this feature.

Keepz documents `saveCard: true` together with `directLinkProvider: CREDO`. The backend queues a token lookup by the original Keepz order UUID after verified settlement. It persists an encrypted token plus the brand, last four digits, and expiry, scoped to the customer and the gateway environment and account. The storefront only receives the app's card ID and display metadata. Selecting a saved card confirms the displayed order total and uses a fresh payment attempt with the existing Keepz creation lock. An uncertain result is reconciled by status before another attempt can start.

Run the `create_keepz_saved_cards_table` migration before enabling `KEEPZ_SAVED_CARDS_ENABLED=true`. Confirm the Keepz account has both permissions in the intended environment. Configure any Keepz-confirmed direct checkout hosts through the existing `KEEPZ_CHECKOUT_ALLOWED_HOSTS` allowlist. The flag defaults to false. For rollout, exercise a successful CREDO save, a subsequent saved-card purchase, a decline, and removal in the Keepz sandbox before enabling production.

[Keepz eCommerce API](https://www.developers.keepz.me/#ec-create) · [Keepz saved card lookup](https://www.developers.keepz.me/#ec-cards)
