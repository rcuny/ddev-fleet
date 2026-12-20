# HTTP API: tokens and authentication

New to the API? Start with the guide: [use the API](../guides/09-use-the-api.md).

The API lives under `/api/v1/` on the same host name as the web interface and answers JSON. This page covers the foundation: how a caller authenticates and what a token may do. The endpoints are added release by release: the read endpoints are below (`GET` only, scope `read`) and so are the write endpoints.

> **Status:** the firewall, the token store and the checks described here are in the app, and Caddy lets `/api/v1/*` through the login gate (see "Network path" below).

## Network path

Caddy skips the Authelia login for `/api/v1/*` and for nothing else under `/api/`, because the callers are machines. The route is the same host name and certificate as the web interface:

- **Identity headers are stripped first.** Every `Remote-*` and `Remote_*` request header is removed on every path before the gate and before the app, so a forged `Remote-User: admin` never reaches PHP. On the straight `/api/v1/` path the `api` firewall also has no proxy-identity authenticator, a second guard; on odd spellings (upper case, doubled slash) the Caddy strip is the only layer, and a test sends them through a real Caddy. A test runs the rendered Caddyfile against a real Caddy (`app/tests/Repo/RenderedCaddyApiRouteTest.php`, needs `FLEET_CADDY_STOCK_BIN`).
- **TLS only.** The site address is HTTPS; Caddy redirects plain HTTP itself and no extra listener or firewall rule is added.
- **Limits.** Request bodies are capped at 1 MB (`413` above), the upstream read and write timeout is 30 seconds, and responses carry `Cache-Control: no-store`. No CORS header is sent: the API is not called from a browser.
- During setup (before the wizard is finished) the setup gate redirects everything but the wizard, so the API is closed until then (a test pins that the setup gate does not list `/api`).

## Authenticating

Send the token in the `Authorization` header, nothing else:

```
Authorization: Bearer flt_svc_...
```

A token in the query string, in the body or in another header is never read. The Authelia identity headers (`Remote-User` and friends) are ignored on `/api/`: the API has its own firewall with no proxy-identity authenticator, so a forged header is not an identity.

Every failed authentication answers the same `401` whatever the reason (missing, malformed, unknown, expired, revoked, or sent from an address outside the allow-list). The reason goes to the audit log as `api.denied`.

## The token

| Part | Value |
|---|---|
| Format | `flt_svc_` + 43 random Base62 characters + 6 Base62 characters of CRC32 checksum |
| Stored | Only the SHA-256 of the whole token. It is shown once, when issued. |
| Expiry | Required. At most 365 days (7 days with `terminal:write`). Defaults: 90 days (`read`, `deploy`), 30 days (`lifecycle`), 1 day (`terminal:*`). |
| Projects | A list of project names. `*` (every project) is allowed for a read-only token only. |
| IP allow-list | Optional CIDR ranges or addresses, checked against the connection's address (a forwarding header is not consulted). Required with `terminal:write`. |
| Instance patterns | `*`/`?` patterns of instance ids a terminal scope may reach. |

The prefix and the checksum let secret scanners find a leaked token and let the app turn typos away without a database lookup.

### Scopes

| Scope | Meaning |
|---|---|
| `read` | List and read. |
| `deploy` | Create and redeploy instances of the listed projects. |
| `lifecycle` | Start, stop and retry on the listed projects. |
| `lifecycle:destroy` | A flag on top of `lifecycle`: destroy instances. |
| `terminal:read`, `terminal:write` | `terminal:read` reads an agent's pane (see "Terminal read"); typing into it needs `terminal:write` (see "Terminal write"). `terminal:write` cannot be combined with `deploy` or `lifecycle`. |

There is no wildcard scope and no scope implies another. Settings, secrets, users and tokens are never reachable with a token.

## Managing tokens

Tokens are service tokens: they belong to no person and outlive anyone's access. Only an admin makes them, from the CLI on the host or from **API tokens** in the web interface. Nothing in the API itself can create, change or list tokens.

### CLI

```
sudo fleet token:create orchestrator --scope=read --scope=lifecycle --project=blog --ip=203.0.113.0/24 [--expires-in=DAYS]
sudo fleet token:list [--all] [--json]
sudo fleet token:rotate <id> [--grace=SECONDS] [--expires-in=DAYS]
sudo fleet token:revoke <id>
```

`create` and `rotate` print the secret as the only line on stdout (or the `secret` field with `--json`); everything else goes to stderr. It is shown once. Store it as a secret, never in a repository. **`--json` output contains the secret**: keep it out of CI logs, shell history and job output (capture it into a secret store, not a build log). The audit actor of CLI changes is `cli`.

`rotate` makes a successor with the same scopes and restrictions and a new default lifetime (or `--expires-in`). The old token is revoked at once; with `--grace` (at most 3600 seconds) it keeps working that long, so a client can switch without downtime. A revoked or expired token cannot be rotated: issue a new one. A token that was already rotated (its successor exists, so it is in or past its grace period) cannot be rotated again: rotate the successor, or revoke the old one. `token:list` hides revoked and expired tokens unless you pass `--all`, and flags tokens that **expire within 14 days** (`EXPIRING`) or were **not used for 60 days** (`UNUSED`, counted from creation for a token never used).

### Web interface

**API tokens** (`/admin/api-tokens`, admins only) lists the tokens (prefix hint, scopes, projects, state, expiry, last use time and address; never the secret), the "Needs attention" panel with the expiring and unused tokens, and the create, rotate and revoke forms. The rotate form sets the grace period and, optionally, the successor's lifetime in days. Every change asks for your password again (re-auth) and is audited. The new secret appears once, in the page that the change returns, with a copy button.

### Token profiles and member minting

An administrator defines **token profiles** on `/admin/api-token-profiles` (re-auth, audited): one project, a set of scopes, optional instance patterns and a lifetime (30 days by default, 1 to 90). `terminal:write` and `lifecycle:destroy` are never part of a profile, and the profile is checked by the same policy as any token.

A project member opens **My API tokens** (`/account/tokens`), picks a profile of one of their projects, confirms their password and receives the token once. A member holds at most 5 active tokens per profile and can revoke the tokens they minted, and only those. The token records its owner and profile; the audit log shows the member as the actor of `api_token.create` and `api_token.revoke`, with the profile in the subject. Defining and removing a profile is audited as `api_token.profile.create` and `api_token.profile.delete`. Removing a profile does not revoke tokens already minted from it. Anything beyond a profile (deploy and destroy outside it, terminal input) stays with administrators.

## Limits

| Limit | Value |
|---|---|
| Reads | 120 per minute per token |
| Writes | 30 per minute per token |
| Failed authentications | 10 per 15 minutes per client address; beyond that the address gets `429` before its token is looked at |

The failed-authentication limit is **per client address**, not per token. Callers behind one shared address (a NAT, an office or a CI runner pool) share the same 10 attempts: one misconfigured client can lock out the others on that address for up to 15 minutes. Give each calling host its own address, or its own token with an `--ip` allow-list so a wrong token fails fast and is easy to find in the `api.denied` rows.

A `429` carries `Retry-After`.

## Responses

Every response carries `X-Request-Id` and `Cache-Control: no-store`. Errors are `application/problem+json` (RFC 9457): `type`, `title`, `status`, `detail`, `code` and `request_id`. Codes so far: `unauthorized`, `forbidden`, `scope_missing`, `project_not_allowed`, `rate_limited`, `not_found`, `method_not_allowed`, `invalid_idempotency_key`, `idempotency_key_reused`, `invalid_limit`, `invalid_cursor`, `invalid_filter`, `invalid_offset`, `internal_error`. An unauthenticated caller gets `401` for every path under `/api/`, existing or not.

## Machine-readable description

The API is described by an OpenAPI 3.1 document: `GET /api/v1/openapi.json` (any valid `read` token) and [openapi.md](16-openapi.md).

## `GET /api/v1/tokens/self`

Any valid token. Returns its own `id`, `name`, `description`, `prefix_hint`, `scopes`, `projects`, `instance_globs`, `ip_allow`, `created_by`, `created_at`, `expires_at`, `expires_in_seconds`, `last_used_at`, `last_used_ip` and `rotated_from`, so a client can check its health before it expires. The secret and its hash are never returned. `last_used_at` is written at most once a minute.

## Read endpoints

All need the `read` scope and answer JSON, except the job log. A token limited to some projects sees those projects only: lists leave the others out, and naming another project (path or `project=` filter) answers `403 project_not_allowed`, whether or not it exists. A job without a project (a host job) is visible to a read-only `*` token only.

| Endpoint | Returns |
|---|---|
| `GET /api/v1/host` | Host name, installed version, generation (major version), instance counts (host-wide tokens), visible project count. |
| `GET /api/v1/host/capacity` | The schema-1 document of `fleet host:capacity --json` ([capacity](10-capacity.md)). Host-wide: a token limited to some projects gets `403 host_wide_not_allowed` (as for `host` and `upgrade`) unless it passes `?project=P` for one of its own projects (another project: `403 project_not_allowed`). It then gets the scoped document `{schema, scope: "project", project, verdict, instances: {project_count, remaining}}`: the verdict (`ok`, `reasons[]`, `slots`, `cores`) and the figures of that project only, and the instance-cap headroom as a remaining count; no other project, no host totals. `?project=P[&template=T]` adds `verdict`: `{project, template, ok, reasons[], slots, cores, instances}`. `reasons` holds `template_slots_full`, `project_slots_full`, `cpu_full`, `instance_cap`; the template defaults to the project's default template. The gate is the one the `ddev-fleet` skill applies: dispatch only while `ok`. |
| `GET /api/v1/projects`, `/projects/{p}` | The project as `fleet project:show --json` shows it. |
| `GET /api/v1/projects/{p}/templates`, `/templates/{p}/{t}` | Templates as `fleet template:show --json` shows them. No secret value: environment entries are the placeholders the template holds. |
| `GET /api/v1/instances` | `id`, `project`, `label`, `state`, `branch` (the live checkout, reconciled by a background pass every 5 minutes, never by the request itself; so a `git checkout` made inside the instance shows up), `deployed_branch` (the branch of the last deploy), `detached` (boolean, detached HEAD), `template`, `head`, `ram_mib`, `requested_by`, `url`, `created_at`, `deployed_at`, `last_observed_at`, `protected` (boolean, read-only: an admin locked it against destroy), `busy` (`{job_id}` of the queued or running job, else `null`). Filters: `project`, `branch`, `state`, `label`. |
| `GET /api/v1/instances/{id}` | The same row plus `jobs`, the instance's last five. |
| `GET /api/v1/jobs`, `/jobs/{id}` | `id`, `type`, `status`, `final`, `trigger`, `requested_by`, `project`, `instance`, `batch_id`, `retry_of`, `exit_code`, `error`, `created_at`, `started_at`, `finished_at`. Never the job parameters. Filters on the list: `status`, `trigger`, `type`, `project`, `instance`. |
| `GET /api/v1/jobs/{id}/log?offset=N` | `text/plain`: the masked log from byte `offset` (default 0), whole lines only. Headers `X-Next-Offset` (continue here), `X-Job-State` (the status) and `X-Log-Done` (`1` when the job is final and the log is read to its end). Poll every 2 to 5 seconds to tail. |
| `POST /api/v1/jobs/{id}/stream-token` | Optional live feed. Scope `read`, same project rules as the log, audited as `api.write`. Answers `{token, topic, hub_url, expires_at}`: a Mercure subscriber JWT that may subscribe to the one private topic `/jobs/{id}` and nothing else (no publish grant), valid for 10 minutes or until the calling API token expires, whichever comes first. Open an SSE connection to `hub_url` with `?topic=<topic>` and `Authorization: Bearer <token>`; updates carry `id`, `status` and `size`, never the text, so read the text from the log endpoint. `503 streaming_unavailable` when the host has no hub: keep polling. Polling stays the supported baseline. |
| `GET /api/v1/upgrade` | `installed`, `latest`, `behind`, `engine`, `catalog_failed`, `pending_migrations`. Offline: it reports what the host last saw and never asks the release source. |
| `GET /api/v1/webhooks/log` | Recent deliveries (subject, rule, decision, outcome, job id), newest first. Filters: `project`, `result`, `hide_ignored=1`. No request body and no secret. |

Not in this release: the `agent` object on instances (running, foreground command, idle time).

## Write endpoints

Every write answers `202 Accepted` with `{"job": {"id", "state", "url"}}` and a `Location` header; poll `GET /api/v1/jobs/{id}` until the job is final (see "Read endpoints"). Bodies are JSON objects; a refused value is `422 validation_failed` with an `errors` map (field to message). A token is limited to its listed projects: another project's instance answers `403 project_not_allowed`, an unknown one `404`. There is no dispatch endpoint: dispatching a ticket stays the Jira webhook.

| Request | Scope | Notes |
|---|---|---|
| `POST /api/v1/instances` | `deploy` | Body `{project, template?, branch?, label?}`; defaults come from the project. Refused with `429 capacity_full` (and the verdict in `verdict`) while the server-side capacity gate says the host or project is full; nothing is gated when the host reports no CPU allotment. |
| `POST /api/v1/instances/{id}/redeploy` | `deploy` | Optional body `{template?, branch?, force?}`; without `branch` it deploys the branch checked out now (`branch` in the instance row); a `branch` is checked with the same rule as a deploy (`422` on `-x`, spaces, `..`). `409 instance_busy` while a job is queued or running on it. |
| `POST /api/v1/instances/{id}/start`, `/stop` | `lifecycle` | `409 instance_busy` as above. |
| `DELETE /api/v1/instances/{id}` | `lifecycle` and `lifecycle:destroy` | `409 protected_instance` for a project's `main` instance, `409 instance_protected` for an instance an admin locked on its page. `If-Match: "<created_at>"` (the instance's `created_at`) is required: without it `428 if_match_required`, with a different value `412 stale_if_match`, and nothing is destroyed, so a stale id never removes a newer instance that reused it. |
| `POST /api/v1/instances:destroy-batch` | `lifecycle` and `lifecycle:destroy` | Body `{ids: [...], if_match: {"<id>": "<created_at>"}}`, at most 20 ids; an id without its `if_match` entry is refused with `428` in its result. One job per id; the answer is `207` with a `results` entry per id: `{id, accepted: true, job}` or `{id, accepted: false, status, code, detail}`. A refused id (a protected one answers `409 instance_protected` in its result) does not stop the others. |
| `POST /api/v1/jobs/{id}/retry` | the scope the repeated work needs | `deploy` for a deploy or redeploy (a failed deploy is retried as a redeploy), `lifecycle` for start and stop, `lifecycle` and `lifecycle:destroy` for a destroy. Only a failed or interrupted job. Retrying a destroy applies the destroy rules again: the `main` protection, the instance protection (`409 instance_protected`) and the required `If-Match` header. |

### Terminal read

`GET /api/v1/instances/{id}/terminal?pane=tty2&lines=40` needs `terminal:read`, the instance's project in the token's project list **and** an instance pattern of the token that matches the id (`403 instance_not_allowed` otherwise; a token without patterns reaches none). `pane` is `tty1` or `tty2` (default `tty2`, the agent's pane); anything else, the sidebar and the `general` window included, is `400 invalid_pane`, and `general` is not an instance id. `lines` is 1 to 200 (default 40). The answer is JSON `{instance, pane, lines, truncated, captured_at, text, input, usage_limited, usage_limit_resets_at}`. `input` is `{text, suggestion}` or `null`: the agent's input box (the last `❯` line, read with `capture-pane -e`), where `suggestion: true` means the text is drawn dim or grey, which is Claude Code's greyed prompt suggestion and not text anyone typed (a plain capture shows both the same). It is a heuristic on the colour codes. `usage_limited` is `true` when the pane shows Claude Code's usage-limit dialog ("What do you want to do?" with "Stop and wait for limit to reset" and "Wait here, then continue automatically"; text that only mentions a usage limit does not count). `usage_limit_resets_at` is the reset time the dialog prints, as an ISO-8601 time when it can be parsed (a time of day that has passed means tomorrow), else the text as printed, else `null`. Both fields are on this endpoint only, not on the instance JSON, and Fleet never answers the dialog. The instance page shows a "Usage limit reached (resets ...)" badge for the same state. Text: terminal escapes and control characters are removed, registered secret values are masked, and the text is capped at 64 KiB (the end is kept, `truncated: true`). Reads have their own limit of 30 per minute per token on top of the read pool (`429` with `Retry-After`). Each read is audited as `api.terminal.read` with the instance, pane, line and byte counts and the client address, never the text. `404` when the instance or its window has no such pane.

### Terminal write

`POST /api/v1/instances/{id}/terminal` with `{"pane":"tty2","text":"...","enter":true}` types one line of text into the agent of an instance. This is the most sensitive call of the API: the text reaches an agent that acts with the instance's privileges (push key, tokens). It is a message to an agent, never a command for the host, and every gate below must pass or nothing is typed.

| Gate | Refusal |
|---|---|
| Token holds `terminal:write`, and the stored token still obeys the issue rules, checked again on every call (never combined with `deploy`/`lifecycle`, a non-empty IP allow-list that matches the client, 7 days at most from creation, a non-empty instance-pattern list; 1 day by default) | `403 token_not_permitted` (a row edited in the database stops working) |
| The instance exists, its project is in the token and an instance pattern matches the id. These three cases answer identically, so a token cannot probe which instances exist | `404 not_found`, `"No such instance."` |
| The project's **Terminal input over the API** switch is on (Project, Keys & secrets; off by default, admin only, asks for the password again, audited as `project.api-terminal`). It is not part of the CLI, the export or the import, so no script turns it on | `409 terminal_write_disabled` |
| The instance is running | `409 instance_not_running` |
| `pane` is `tty1` or `tty2` (the sidebar and the `general` window cannot be named); the pane is found by its `tty1`/`tty2` tag, or by position only in a window with exactly two untagged shells; a split window without tags has no addressable pane | `400 invalid_pane`, `404` |
| `text` is one line of plain text: valid UTF-8, at most 4096 bytes, no control, format (bidi, zero-width), separator or unassigned character (so no newline and no escape), and it does not start with `!`, `/` or `#` (the agent reads those as a shell command, a slash command or a memory note). Key names such as `C-c` are plain text, never keys | `422` |
| Rate limit: one call per 2 seconds and 6 per minute per token, and 10 per minute per instance across all tokens | `429` with `Retry-After` |
| The pane's foreground command is the agent (`claude`), read twice: when the call is accepted and again immediately before the keys are sent. An agent started with `ddev exec` (what a Fleet agent pane runs) shows `ddev` on the host, so it is recognised by looking into the instance container (`ddev-<instance>-<service>`): the host command must be `ddev exec [-s/--service, -d/--dir, --raw] claude ...`, exactly one terminal session of the container must carry that command, and every foreground leaf process of its terminal must be `claude` or descend from `claude` inside that process group (the agent's own background shells and subagent commands stay in its group; so does a program whose parent exited, while the agent is in the group, unless a shell is on its chain), and a shell among those leaves must be running a command (`-c`), not an interactive one; any other flag, zero or several sessions, or a failed lookup fails closed. A shell, an editor, `ssh`, `sudo` or anything else is refused; so is a pane that is no longer in the instance's own window | `409 pane_not_agent` (the problem carries `detected`: `pane_command` and a `reason`, so a caller can tell a shell from a false negative), `409 pane_changed` |
| The agent pane does not show the usage-limit dialog (see "Terminal read"): typing into it would answer the dialog. Nothing is typed; the problem document carries `usage_limit_resets_at` | `409 usage_limited` |
| The call is recorded first, as `pending`, and finished as `sent` or `failed`: a row in `api_call` (token, client address, pane, foreground command, length, sha256 of the original text and the text up to 4 KiB with token-like secrets masked) and an `api.terminal.write` audit entry. If either cannot be written, nothing is sent | `503 audit_unavailable` |

The answer is `{instance, pane, foreground, length, sha256, enter, call}`. `enter` presses Enter after the text; without it the text only lands in the agent's input line. Denials are audited as `api.denied` with their reason, at most 20 rows a minute per token (further refusals are answered without a row). `api_call` rows are deleted with the job retention (`FLEET_JOB_RETENTION_DAYS`, 90 days). The admin Audit log page lists the latest terminal calls with their text. Enter is sent only if the agent is still in the foreground after the text was typed.

**Nudging reliably.** The text is typed with `send-keys -l`, then after a short pause (300 ms) Enter goes as a separate keystroke, so Claude Code does not take text plus Enter for a paste (where Enter is a newline). Fleet then reads the input box back: if the text is still there it sends Enter once more. Before each Enter (the first and the retry) it checks again that the pane still runs the agent; if the agent went away during a pause, no Enter is sent, the call is refused as `409 pane_not_agent`, and the typed text is left in the pane (it is not cleared). The pauses add about 0.9 s to a call with `enter`. The answer carries `submit`: `submitted`, `retried` (second Enter was needed), `unconfirmed` (still in the box after the retry: read the pane and decide), or `typed` (`enter` was false). A greyed suggestion is never counted as typed text. The documented SSH fallback does the same by hand: `tmux -L fleet send-keys -t fleet:<win>.2 -l "<text>"`, wait a second, `tmux -L fleet send-keys -t fleet:<win>.2 Enter`, then read the pane (and check `input.suggestion` through the API) before sending again. Pane times such as `done 9:06 AM` are UTC.

**Starting an agent so terminal input works.** Detection reads the live process tree of the pane only; the template, and the command it declares for `tty2`, play no part. What is recognised:

- `claude` as the pane's foreground command;
- `ddev exec [-s/--service, -d/--dir, --raw] claude ...` (the form a Fleet agent pane runs).

What is not recognised: a DDEV custom command such as `ddev claude`, `ddev ssh` followed by `claude`, or any other wrapper. The host sees `ddev claude ...`, not `ddev exec ...`, so the lookup into the container stops and fails closed with `409 pane_not_agent`; `detected.reason` then reads "the pane foreground is not a ddev exec of the agent". A hand-started agent under the `default` template (where `tty2` is an interactive shell) works the same as one under an agent template, as long as it is launched with `ddev exec claude ...` (plus any flags or environment your own `ddev claude` command adds). The SSH fallback below has no such check. The host command must appear in full in the container's session line (DDEV's `bash -c set -eu && ( ... )` wrapper is fine).

**What this does not prevent.** The foreground check reduces host takeover to agent takeover; it does not remove it: an agent told to run commands can run them with its own privileges, and the check and the keystroke are two tmux calls, so a pane that changes in those few milliseconds is a residual race (the re-check narrows it, the evidence row shows what was sent). Accepted residual risks: a process that renames itself `claude` passes the check; an open permission prompt in the agent receives the text as an answer; a `!` bash mode left in the agent's input buffer by an earlier input turns the next line into a command. A program the agent started in its own process group that reads the terminal (rare: an agent's commands normally get no terminal input) would receive the text instead of the agent. Turn the switch on only for projects whose agents an orchestrator must nudge, keep the token's IP list and instance patterns tight, and revoke it when the work is done.


Each accepted write is audited as `api.write` (actor `token:<id>:<name>`, subject: the operation, the target, the job and the client address). The jobs record the trigger `api`. The token id is the stable identifier; the name is informational and can be reused. Names cannot contain `:`, so the actor splits unambiguously into `token`, id and name.

**Replays and `Idempotency-Key`.** Without the header nothing is deduplicated. Repeating a redeploy, start, stop or retry while the first job is queued or running answers `409 instance_busy`; after it finished, the write runs again. Repeating a destroy answers `409` while its job is active and then `404` (the `If-Match` header stops a stale id from hitting a newer instance). **Repeating a deploy always deploys another instance** (`label-1`, whether the first job is queued, running or finished): a lost response or a timeout therefore leaves a deploy the caller cannot name, and a blind retry deploys a second one.

Send the optional `Idempotency-Key` header on deploy, redeploy, start, stop, destroy and retry to make them safe to repeat (draft-ietf-httpapi-idempotency-key-header, Stripe-style):

| Rule | Behaviour |
|---|---|
| Value | 1 to 128 characters of `A-Z a-z 0-9 . _ : -`, bare or in double quotes (a Structured Field String). A UUID is recommended. Anything else is `400 invalid_idempotency_key`. |
| Scope and lifetime | Per token, 24 hours. Another token with the same key is an independent request. After 24 hours the key is ignored (and its row purged daily) and the write runs again. A rotated token has a new id, so keys do not carry over. |
| Same key, same request | `202` with the **first** job (same id and `Location`), the header `Idempotent-Replayed: true`, and the job's *current* state: no response body is stored, it is rebuilt from the job. A failed job is replayed as it is: a new attempt needs a new key, or the retry endpoint. |
| Same key, another request | `422 idempotency_key_reused`, nothing done. "Another" means a different operation, path id, body field (as sent) or `If-Match`. |
| Order of checks | Authentication, scope and project first, then the key, **before** the capacity gate and the busy check: a replay answers `202` where it would otherwise get `429 capacity_full` (its own instance fills the slot) or `409 instance_busy` (its own job is running). |
| What is remembered | Only an **accepted** write. A refused request (`4xx`, `429`) stores nothing, so the same key works once the cause is gone. Two requests with one key at once: one wins, the other answers like a replay. |
| Not covered | `POST /api/v1/instances:destroy-batch` ignores the header (each id has its own `If-Match`), as do the terminal write and the stream token. |
| Rate limit | A replay counts in the write limit (30 per minute per token). |

A replay is audited as `api.replay` (the operation, the job, the first 8 characters of the key and the client address) and creates no job, so one `api.write` row still means one job; the first request's `api.write` subject carries the same key hint. Webhook deliveries (Jira, Bitbucket) have their own deduplication and do not use this header.

### Pagination

Lists take `?limit=` (1 to 200, default 50) and an opaque `?cursor=`; the response carries `next_cursor`, `null` on the last page. A cursor not issued by the API answers `400 invalid_cursor`.

## Audit

`api_token.create` and `api_token.revoke` record a new and a revoked token. `api_token.rotate` records the successor, and the old token's end is audited too: `api_token.revoke` when it dies at once, `api_token.expire` (with the grace in seconds) when it gets a grace period; `api.denied` records refused calls (authentication, scope, project, address). The actor of a token's calls is `token:<id>:<name>`. A secret is never written to the log. `api.terminal.write` records each terminal input that was carried out (instance, pane, foreground command, byte count, the `api_call` evidence row id; the text itself is in `api_call`); `project.api-terminal` records an admin turning the project switch on or off.
