# Integration tests

These tests use a real WordPress, WooCommerce and MariaDB or MySQL. The BTG API is a fake HTTP server, so timeouts are real. Each concurrent step runs in its own PHP process.

## How to run

You need Docker and Composer.

```sh
composer install
docker compose -f tests/docker/compose.yml up -d
docker compose -f tests/docker/compose.yml exec -T store sh tests/docker/setup.sh
docker compose -f tests/docker/compose.yml exec -T store php vendor/bin/phpunit --testdox
```

To test MySQL and the old WooCommerce order storage at the same time, use a second project name:

```sh
export COMPOSE_PROJECT_NAME=inky-pix-mysql DB_IMAGE=mysql:8.4
docker compose -f tests/docker/compose.yml up -d
docker compose -f tests/docker/compose.yml exec -T -e ORDER_STORAGE=posts store sh tests/docker/setup.sh
docker compose -f tests/docker/compose.yml exec -T store php vendor/bin/phpunit --testdox
```

To remove everything:

```sh
docker compose -f tests/docker/compose.yml down -v
```

## Groups

- `HealthyFlowTest`: the normal flow and short API failures.
- `LockTest`: two processes that work on the same order.
- `LatePaymentTest`: a payment that the store finds after the charge expired.
- `LostChargeTest`: the bank creates the charge, but the store does not get the answer.
- `WebhookRecoveryTest`: a webhook that the bank sends again.

## Limits

- The fake API follows the fields that the plugin uses today. It does not prove how the real BTG API behaves.
- Tests can stop or kill a process at an exact point (`tests/support/mu-plugin.php`), to make a rare race happen every time.
