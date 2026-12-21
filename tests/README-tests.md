# Tests

## PHPUnit rate limiters and parallel lanes (FLE-409)

CI runs one PHPUnit process per suite in parallel (`ci/run-gates.sh`, `app/composer.json` `gates`). Since Symfony 8.2 each
kernel test clears the rate-limiter cache pool at shutdown, and the lanes share one pool directory (`var/share`), so a
clear from one lane reset another lane's attempt count (`SetupWiringTest::testTheLimiterAllowsTenAttemptsPerAddress`
accepted an 11th attempt).

Rule: **in the `test` environment every rate limiter uses the in-memory `fleet.test.reveal_storage`** (see
`app/config/packages/rate_limiter.yaml`, `when@test`). A new limiter must be added there too, or it will race the same way.
