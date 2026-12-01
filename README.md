# Order Processing System

A Symfony 7.2 / PHP 8.3 order processing REST API using SQLite, a transactional outbox, RabbitMQ (`orders_queue`), and stateless Bearer token authentication.

## Overview & Architecture

- **Storage (SQLite)**: Doctrine ORM persists `orders`, `order_items`, and `outbox_events` in SQLite (`var/data_<env>.db`), alongside the Doctrine-backed Messenger failed queue (`failed`).
- **Transactional Outbox & Async Processing**:
  - `POST /api/orders` creates the order, its line items, and an `OutboxEvent` atomically inside a single database transaction.
  - Published `App\Message\OrderMessage` jobs are routed to the `amqp` Messenger transport (`orders_queue` in RabbitMQ).
  - Any unpublished outbox records can be replayed with `app:outbox:relay`.
  - Failed consumer messages are retried up to 3 times (`delay: 1000ms`, `multiplier: 2`, `max_delay: 60000ms`) before moving to the `failed` dead-letter transport (`doctrine://default?queue_name=failed`).
- **Order Lifecycle (`OrderStatus`)**:
  - `pending` -> `processing` -> `processed` or `failed`
  - `pending` / `processing` -> `cancelled`
  - Terminal states: `processed`, `failed`, `cancelled` (no further transitions allowed).
- **Authentication**: Stateless Bearer token authentication configured via `API_TOKENS`, with owner-vs-admin authorization checks.

## Database Setup (SQLite, No Migrations)

This project uses SQLite without Doctrine Migrations.

Default environment configuration:
- `.env`: `DATABASE_URL="sqlite:///%kernel.project_dir%/var/data_%kernel.environment%.db"`
- `.env.test`: `DATABASE_URL="sqlite:///%kernel.project_dir%/var/data_test.db"`

Create or update the database schema directly:

```bash
php bin/console doctrine:schema:update --force
php bin/console doctrine:schema:validate
```

For the `test` environment:

```bash
php bin/console --env=test doctrine:schema:update --force
php bin/console --env=test doctrine:schema:validate
```

## Authentication (`API_TOKENS`)

All `/api/*` endpoints require an `Authorization: Bearer <token>` header (`GET /health` is public).

`API_TOKENS` is a comma-separated list of `token:userId:ROLE_1|ROLE_2` entries:

- **Dev (`.env.dev`)**: `dev-user-token:user-1:ROLE_USER,dev-admin-token:admin:ROLE_ADMIN`
- **Test (`.env.test`)**: `test-user-1-token:user-1:ROLE_USER,test-user-2-token:user-2:ROLE_USER,test-admin-token:admin:ROLE_ADMIN`

Authorization scoping:
- **`ROLE_USER`**: `GET /api/orders` lists only orders owned by that `userId`; `GET /api/orders/{id}` and `POST /api/orders/{id}/cancel` return `403` for orders owned by another user.
- **`ROLE_ADMIN`**: Can list, view, and cancel orders belonging to any user.

## API Endpoints & `curl` Examples

> **Note:** In local Docker Compose with Caddy (`SERVER_NAME=localhost`), HTTP requests redirect to HTTPS (`https://localhost`); pass `-k` (or `-kL` for `http://`) to `curl` for the self-signed dev TLS certificate.

### `GET /health` (Public)

Verifies application and SQLite database connectivity (`200 OK` or `503 Service Unavailable`).

```bash
curl -sk https://localhost/health
```

```json
{
  "status": "ok",
  "database": "ok"
}
```

### `POST /api/orders`

Creates a new order. Supports an optional `Idempotency-Key` header (max 128 characters).

Request body fields:
- `customerName` (string, required, max 255)
- `email` (valid email, required, max 255)
- `address` (string, required, max 255)
- `currency` (3 uppercase letters, e.g. `USD`, default `USD`)
- `products` (array of 1..100 items): `id` (positive int), `quantity` (positive int), `unitPrice` (non-negative int)

Responses:
- `201 Created` with `Location: /api/orders/{id}` header on creation
- `200 OK` on idempotent replay for the same owner and `Idempotency-Key`
- `422 Unprocessable Entity` on validation errors (`{"error":"Validation failed","violations":[...]}`)

```bash
curl -sk -i -X POST https://localhost/api/orders \
  -H "Authorization: Bearer dev-user-token" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-req-001" \
  -d '{
    "customerName": "Jane Doe",
    "email": "jane@example.com",
    "address": "123 Main St, Springfield",
    "currency": "USD",
    "products": [
      { "id": 101, "quantity": 2, "unitPrice": 1500 }
    ]
  }'
```

### `GET /api/orders`

Lists orders visible to the authenticated user (own orders for `ROLE_USER`, all orders for `ROLE_ADMIN`).

Query parameters:
- `page` (int, default `1`, min `1`; returns `404` if out of range)
- `limit` (int, default `10`, clamped to `1..100`)
- `status` (optional: `pending`, `processing`, `processed`, `failed`, `cancelled`; `400` if invalid)

Response contains `data` (array of orders) and `meta` (`currentPage`, `totalPages`, `totalItems`, `itemsPerPage`).

```bash
curl -sk "https://localhost/api/orders?page=1&limit=10&status=pending" \
  -H "Authorization: Bearer dev-user-token"
```

### `GET /api/orders/{id}`

Returns a single order (`200 OK`, `403 Forbidden`, or `404 Not Found`).

```bash
curl -sk https://localhost/api/orders/<order-id> \
  -H "Authorization: Bearer dev-user-token"
```

### `POST /api/orders/{id}/cancel`

Cancels a non-terminal order (`200 OK` with `"status": "cancelled"`), or returns `409 Conflict` if the order is already in a terminal state (`processed`, `failed`, `cancelled`).

```bash
curl -sk -X POST https://localhost/api/orders/<order-id>/cancel \
  -H "Authorization: Bearer dev-admin-token"
```

## Workers & Outbox Relay

Messenger transport configuration (`.env`):

```dotenv
MESSENGER_TRANSPORT_DSN=amqp://app:!ChangeMe!@rabbitmq:5672/%2f/messages
```

- **Run the RabbitMQ consumer worker** (runs automatically as the `messenger-worker` service in Docker Compose):

  ```bash
  php bin/console messenger:consume amqp --time-limit=60 --memory-limit=128M
  ```

- **Relay unpublished outbox events** to RabbitMQ:

  ```bash
  php bin/console app:outbox:relay --limit=100
  ```

- **Inspect and retry failed DLQ messages** (`failed` transport):

  ```bash
  php bin/console messenger:failed:show
  php bin/console messenger:failed:retry
  ```

## Running with Docker Compose & Running Tests

### Docker Compose

See [How to use Docker](docker.md) for general Symfony Docker usage.

`compose.yaml` defines three services:
- `php` (FrankenPHP + Caddy, `pdo_sqlite`, `ext-amqp`)
- `messenger-worker` (`php bin/console messenger:consume amqp --time-limit=3600 --memory-limit=128M`)
- `rabbitmq` (`rabbitmq:4.0.5-management`; in dev `compose.override.yaml` binds `127.0.0.1:5672` and `127.0.0.1:15672`)

Both `php` and `messenger-worker` share the `app_var:/app/var` volume so they access the same SQLite database. `AUTO_UPDATE_SCHEMA` defaults to `1` on `php` in dev (running `php bin/console doctrine:schema:update --force` on container startup in `frankenphp/docker-entrypoint.sh`) and is forced to `0` on `messenger-worker`, in `compose.prod.yaml`, and in the `frankenphp_prod` image stage.

```bash
docker compose up --build -d --wait
docker compose logs -f php messenger-worker
```

### Running Tests

The `test` environment uses SQLite (`var/data_test.db`) and `in-memory://` Messenger transports for `amqp` and `failed` (`config/packages/messenger.yaml`), so no running RabbitMQ broker is required.

```bash
# On hosts without ext-amqp installed locally:
composer install --ignore-platform-req=ext-amqp

php bin/console --env=test doctrine:schema:update --force
php bin/console --env=test doctrine:schema:validate
vendor/bin/phpunit
```

Or inside the Docker `php` container:

```bash
docker compose exec -T php php bin/console --env=test doctrine:schema:update --force
docker compose exec -T php vendor/bin/phpunit
```
