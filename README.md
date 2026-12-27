# Inky Pix for BTG Pactual

[Português](README.pt-BR.md)

[![CI](https://github.com/Inky-Digital/inky-pix-for-btg-pactual/actions/workflows/ci.yml/badge.svg)](https://github.com/Inky-Digital/inky-pix-for-btg-pactual/actions/workflows/ci.yml)

A WooCommerce payment gateway for Pix, the Brazilian instant payment system. It uses the BTG Pactual Empresas API.

> **Beta.** This is an unofficial plugin. It is not affiliated with BTG Pactual.

## The problem

With Pix, the customer pays in a banking app, outside the store. The store needs to know when the money arrives. Without an integration, someone has to check the bank statement and update each order by hand.

This plugin creates the charge, shows the QR code, and updates the order when the bank confirms the payment.

## How it works

```mermaid
sequenceDiagram
    participant C as Customer
    participant W as WooCommerce
    participant B as BTG Pactual
    C->>W: Places the order
    W->>B: Creates the Pix charge
    B-->>W: txId and Pix code
    W-->>C: QR code and copy-and-paste code
    C->>B: Pays in the banking app
    B->>W: Webhook: charge paid
    W->>W: Checks the secret, status and txId
    W->>W: Marks the order as paid
    Note over W,B: Scheduled checks run as a fallback
```

- **Checkout:** works with the classic checkout and the block checkout.
- **Confirmation:** the BTG webhook confirms the payment. Scheduled checks also ask the API for the charge status.
- **Connection:** uses OAuth 2.0 (Authorization Code) and renews the token.
- **Environments:** sandbox and production have separate credentials and tokens. A sandbox order is never marked as paid.

## Requirements

- WordPress 6.2+, WooCommerce, and PHP 8.1+ with OpenSSL
- MySQL 5.7+ or MariaDB 10.0.2+, with one primary database server
- A store with HTTPS, for the OAuth return and the webhook
- A BTG Pactual Empresas account and an app in the bank's developer portal, with the scope `empresas.btgpactual.com/pix-cash-in`

## Installation

The plugin interface is in Portuguese, so the menu names below are too.

1. Download the `.zip` file from the [latest release](../../releases) and install it in WordPress.
2. Open **WooCommerce > PIX BTG Pactual > Conexão**. The first environment is sandbox.
3. Copy the redirect URL and add it to your app in the BTG portal.
4. Enter the Client ID, the Client Secret and the Pix key.
5. Click **Conectar** and authorize the account.
6. For production, add the URL from the **Webhook** tab in the BTG portal. Select the events `instant-collection.paid` and `instant-collection.unlinked`. Then save the webhook secret in the plugin.

Pix does not appear at checkout until the setup is complete.

## Tests

The integration tests run in Docker with a real WordPress, WooCommerce and database. The BTG API is replaced by a fake HTTP server. See [tests/README.md](tests/README.md) to run them.

They cover repeated and lost webhooks, API timeouts, HTTP 429 and 500, and two processes that create a charge, confirm a payment or renew the token at the same time.

GitHub Actions runs the PHP syntax check, PHPStan and the integration tests for each pull request.

## Decisions

- **Webhook with scheduled checks.** A webhook can be lost. The checks start 1 minute after the charge is created, and the interval grows up to 30 minutes. They continue for 7 days after the due date, less often. See [the decision record](docs/decisions/0002-late-payment-checks.md).
- **Charge creation is not retried automatically.** After a timeout, the plugin cannot know if the bank created the charge. A retry could create a second one. When the customer tries again, the plugin first looks for the lost charge. See [the decision record](docs/decisions/0003-lost-charge-answer.md).
- **Database locks (`GET_LOCK`) protect charge creation, payment confirmation and token renewal.** The database releases the lock if the process stops. See [the decision record](docs/decisions/0001-lock-strategy.md).
- **Credentials are encrypted with a key that belongs to the plugin.** It uses AES-256-CBC with an HMAC. If the WordPress salts change, the store does not lose the connection.

## Limitations

- If charge creation times out, the next try looks for the lost charge in the first page of the BTG list. This was tested only with a fake API. If the plugin does not find it, it creates a new charge and adds a note to the order.
- Scheduled checks stop 7 days after the charge expires. After that, use **Verificar pagamento agora** in the plugin settings.
- The plugin answers the webhook before it processes the event. If the processing fails, it does not try the event again by itself. A scheduled check or a new delivery confirms the order.
- By default, the encryption key is stored in the same database as the encrypted data. To keep it outside the database, define `INKY_BTG_ENCRYPTION_KEY` in `wp-config.php`.
- The BTG sandbox returns static responses. Test with a small real payment before you use the plugin in production.

### Not confirmed with the real API

The public BTG documentation does not answer these questions, so the plugin makes a choice for each one. The choices are in `includes/api/class-api-contract.php`, and filters can change most of them.

- **Fields to create a charge:** the full schema is not public. The plugin sends the fields from the integration examples.
- **Location first:** the plugin creates a location before the charge.
- **Idempotency header:** the name is not documented, so the plugin does not send one.
- **Tags in the paid event:** they may be missing. The plugin then uses the `txId` to find the order.
- **Format of the charge list:** the search for a lost charge accepts different formats.

## Security

- The webhook requires a Bearer token, compared in constant time.
- An order is confirmed only when the `txId` matches the charge and the status is `PAID`.
- The repository has no credentials.

## License

[GPL v2 or later](LICENSE). Built by [Inky Digital](https://inkydigital.com.br).
