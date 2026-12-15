# Inventory concurrency tests

Each test runs two PHP processes on two database connections against a disposable MariaDB.
They are not part of the default PHPUnit suites and skip unless the database name ends in
`_concurrency`. They run `migrate:fresh` on that database.

```bash
docker run --rm -d --name agro365_concurrency -p 127.0.0.1:3391:3306 \
  -e MARIADB_DATABASE=agro365_concurrency -e MARIADB_USER=agro365 \
  -e MARIADB_PASSWORD="$DB_PASSWORD" -e MARIADB_ROOT_PASSWORD="$DB_PASSWORD" mariadb:10.11

DB_PORT=3391 DB_DATABASE=agro365_concurrency \
  php vendor/bin/phpunit -c tests/Concurrency/phpunit.xml

docker stop agro365_concurrency
```

`DB_PASSWORD` must match `.env.testing`. `CONCURRENCY_VERBOSE=1` prints each pair of results:
`ok`, `stale` (controlled rejection of an outdated snapshot), `controlled-1213` (deadlock,
rolled back with a public message), `1213` / `1205` (raw database error) or `swallowed-*`.

Test 23 of the matrix (failure in the middle of a multi-harvest operation) runs in one process:
`tests/Feature/InvoiceStockLockTest.php`.
