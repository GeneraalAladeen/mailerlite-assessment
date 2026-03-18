# MailerLite Assessment — Order Sync

A Laravel-based technical assessment. It features an asynchronous order sync pipeline that fetches paginated orders from an external API, stores them with their items, and tracks sync progress — all processed via background jobs.

---

## Features

- **Async Order Sync** — an Artisan command dispatches a background job that paginates through all orders from the external API
- **Chunked Processing** — the orchestrator job fans out one `ProcessOrdersChunkJob` per page, keeping each unit of work small and independently retriable
- **Bulk Upsert** — orders and order items are stored using a single upsert per chunk; re-running a sync never creates duplicate records
- **Order Items** — each order's items are stored relationally in `order_items`, linked via `order_id`
- **Sync Progress Tracking** — every sync run creates a `SyncProgress` record tracking status (`pending → running → completed / failed`), `total_records`, and `synced_count` with atomic DB-level increments
- **Unique Job Deduplication** — `ProcessOrdersChunkJob` implements `ShouldBeUnique`, keyed by sync session + page number, preventing double-processing of the same chunk
- **Exponential Backoff** — chunk jobs retry up to 5 times with delays of 10 → 30 → 60 → 120 → 300 seconds before being permanently failed
- **Data Mapping** — `OrderMapper` transforms raw API responses (string prices, unix timestamps, nested customer/items) into typed, DB-ready arrays

---

## Tech Stack

| Layer | Technology |
|---|---|
| Backend | PHP 8.4, Laravel 12 |
| Auth | Laravel Sanctum |
| Database | MySQL 8.4 |
| Cache / Sessions | Redis 7 |
| Queue | Laravel Queue (Redis) |
| Testing | PHPUnit 11 |
| Containerisation | Docker, Docker Compose |

---

## Requirements

- [Docker](https://docs.docker.com/get-docker/) & Docker Compose

> No local PHP, Composer, or Node installation is required — everything runs inside the containers.

---

## Installation & Setup

### 1. Clone the repository

```bash
git clone git@github.com:GeneraalAladeen/mailerlite-test-laravel.git
cd mailerlite-test-laravel
```

### 2. Configure environment

```bash
cp .env.example .env
cp .env.example .env.testing
```

The external orders API URL is already pre-configured in `.env.example`:

```env
ORDERS_API_BASE_URL=https://68777325dba809d901ef6548.mockapi.io/api/v1/Orders
```

The database, Redis, and Docker port settings are also pre-configured. The defaults are:

```env
DOCKER_DB_PORT=3308         # MySQL exposed on host port 3308
DOCKER_SERVER_PORT=8001     # App exposed on host port 8001
DOCKER_CONFIG_FOLDER=./storage/app/mailerlite-test-laravel   # Docker volumes stored inside the project
```

### 3. Build the Docker containers

```bash
docker compose build
```

### 4. Install PHP dependencies

Run this before starting the containers — the webserver will crash-loop on startup without `vendor/`:

```bash
docker compose run --rm webserver composer install
```

### 5. Start the containers

```bash
docker compose up -d
```

This starts:
- `webserver` — PHP app server (`php artisan serve`)
- `queue` — Laravel queue worker (`php artisan queue:listen`)
- `database_server` — MySQL 8.4
- `redis` — Redis 7


### 6. Generate the application key

```bash
docker compose exec webserver php artisan key:generate
```

### 7. Run database migrations

```bash
docker compose exec webserver php artisan migrate
```

The app is now available at [http://localhost:8001](http://localhost:8001).

---

## Usage

### Run the order sync

```bash
docker compose exec webserver php artisan orders:sync
```

This dispatches `SyncOrdersJob` to the queue. The `queue` container picks it up, paginates through all pages of the external API, and fans out a `ProcessOrdersChunkJob` per page. Each chunk job bulk-upserts its orders and items, then atomically increments the sync progress.

### Monitor sync progress

```bash
docker compose exec webserver php artisan tinker

>>> App\Models\SyncProgress::latest()->first()
>>> App\Models\Order::count()
>>> App\Models\OrderItem::count()
>>> App\Models\Order::with('items')->first()
```

---

## Testing

> **Prerequisites:** ensure you have copied `.env.example` to `.env.testing` (see step 2 of Installation). `.env.testing` is gitignored and must be created manually.

### Default: SQLite in-memory (no extra database required)

Uncomment the two SQLite lines in `phpunit.xml` to use a fast, self-contained in-memory database:

```xml
<env name="DB_CONNECTION" value="sqlite"/>
<env name="DB_DATABASE" value=":memory:"/>
```

Then just run:

```bash
docker compose exec webserver php artisan test
```

### Alternative: dedicated MySQL test database

If you want the tests to run against a real MySQL database instead:

**1. Create the test database inside the running MySQL container:**

```bash
docker compose exec database_server mysql -uroot -psecret -e \
  "CREATE DATABASE IF NOT EXISTS mailerlite_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```

**2. Update `.env.testing` with the following values:**

```env
APP_ENV=testing

DB_CONNECTION=mysql
DB_HOST=database_server   # use the Docker service name, not 127.0.0.1
DB_PORT=3306
DB_DATABASE=mailerlite_test
DB_USERNAME=root
DB_PASSWORD=secret

SESSION_DRIVER=array
QUEUE_CONNECTION=sync
CACHE_STORE=array
BROADCAST_CONNECTION=null
MAIL_MAILER=array
```

**3. Keep the SQLite overrides in `phpunit.xml` commented out.**

**4. Run migrations against the test database:**

```bash
docker compose exec webserver php artisan migrate --env=testing
```

### Running tests

```bash
# Run all tests
docker compose exec webserver php artisan test

# Run a specific suite
docker compose exec webserver php artisan test --testsuite=Unit
docker compose exec webserver php artisan test --testsuite=Feature

# Run a specific test file
docker compose exec webserver php artisan test tests/Feature/ProcessOrdersChunkJobTest.php
```

---

## License

MIT
