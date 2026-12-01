# HTTP API: OpenAPI description

The HTTP API ([api.md](15-api.md)) is described by an OpenAPI 3.1 document, so a client, an SDK generator or a test tool can read the endpoints, scopes, parameters, response shapes and error format without reading this documentation.

## Getting it

- From a host: `GET /api/v1/openapi.json` with any valid token that has the `read` scope. It describes the API only, never the host.
- From the repository: `app/resources/api/openapi.yaml`. The endpoint serves that file as JSON.

```
curl -fsS -H "Authorization: Bearer $FLEET_TOKEN" https://fleet.example.com/api/v1/openapi.json
```

Each operation carries `x-scope`, the scope the token needs (`read`, `deploy`, `lifecycle`, `lifecycle:destroy`, or `any`; a list when the operation needs several, and for `retry` the scope of the retried job). A functional test checks the scopes against the code: a token without one of them gets 403. Every operation declares its error responses (401, 403 and 429 with `Retry-After` on all, 404, 409, 412, 422 and 428 where they apply), each as a reusable `components/responses` entry. Every error response is `application/problem+json` (the `Problem` schema).

## How it is kept true

The file is maintained by hand (Nelmio and API Platform were considered and rejected: the endpoints are job actions, not CRUD, and annotating every controller would put the same facts in two places). A contract test, `app/tests/Functional/Api/OpenApiContractTest.php`, fails when:

- a `/api/v1` route has no operation in the file, or an operation has no route;
- an operation lacks an `operationId`, a summary, an `x-scope` or responses;
- a real response (status, content type, required headers, body) does not fit its schema.

When you add or change an endpoint, change the YAML in the same commit.

## Compatibility

Inside `/api/v1` changes are additive: a new optional field, endpoint or enum value. Clients should ignore unknown fields. A breaking change would be served as `/api/v2` next to v1.

## Idempotency-Key

The single-job writes (deploy, redeploy, start, stop, destroy and retry) list the optional `Idempotency-Key` header as the shared parameter `components/parameters/IdempotencyKey`. The `Accepted` response documents the `Idempotent-Replayed` header, and the `400` (`invalid_idempotency_key`) and `422` (`idempotency_key_reused`) answers are listed on those operations. `destroy-batch` has no such parameter. The rules are in [api.md](15-api.md) ("Replays and `Idempotency-Key`").
