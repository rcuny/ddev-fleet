# CLAUDE.md — working on the ddev-fleet product repo (1.x)

This file is for Claude (or any agent) editing code in this repository. It is the
**product**: the fleet manager itself. The repository is public (Bitbucket is the
source of truth, GitHub is a read-only mirror), so keep it free of owner
hostnames, client or project names, workspace paths and Jira site names; examples
use `fleet.example.com`, `demo` and `blog`.

## Branches and release lines

| Branch | Line | Contents |
|---|---|---|
| `main` | **1.x** (Symfony 8) | The releases (`v1.*` annotated tags), the GitHub default branch and what `install/install.sh` installs. The rewrite in `app/` and its installer in `install/`. No Python app, no `fleet.yml`, no `bootstrap.sh`. |
| `develop` | **1.x** | The integration branch: `feature/*` branches are cut off it, pull requests and Renovate target it, Fleet CI gates it. |
| `legacy` | **0.x** (Python) | Frozen: FastAPI daemon, `fleet` CLI, `fleet.yml`, `bootstrap.sh`, tags `v0.1.0` to `v0.20.2` and later 0.20.x. Python hotfixes only. |

Gitflow: features are `feature/<KEY>-<slug>` cut off `develop` and merged back with `git merge --no-ff`;
releases are `release/1.x.y` cut off `develop`, merged `--no-ff` into `main` with the annotated tag `v1.x.y` on the
merge commit, then merged back into `develop`; one push sends `main`, `develop` and the tag. A 1.x hotfix is
`hotfix/<slug>` off `main`, merged into `main` (+ tag) and `develop`. A 0.x hotfix is `hotfix/<slug>` off `legacy`,
merged into `legacy` with a `v0.20.N` tag, and never merged into `develop` or `main`. `ci/tag-guard.sh` decides what a
tag may publish to the GitHub mirror (a `v1.*` tag must be on `origin/main`, a `v0.*` tag the tip of
`origin/legacy`). Procedure: `docs/contributing/04-releasing.md`. Never push to GitHub by hand and never rewrite `main`, `develop`,
`legacy` or a tag. The `v1.0.0` to `v1.0.6` tags were cut on `develop` before the cut-over (release `v1.1.0`).

## Hard facts

- **It runs natively on the host, not in DDEV.** In production it is a PHP-FPM app
  behind Caddy plus Messenger workers under systemd, and it manages *other* DDEV
  projects (the fleet's instances) through the Docker socket. Do not add DDEV
  configuration to this repository assuming the product runs in a container.
- **`ddev`, `git` and `docker` never run inside an HTTP request.** They run only in
  Messenger workers and console commands, always through the `CommandRunner` seam.
- **Only Caddy faces the Internet.** The installed host serves the app through Caddy and a unix-socket php-fpm
  pool; identity headers are trusted only from a request carrying the proxy secret (see "Production trust and the
  installer"). Never expose `app/public` any other way (`php -S`, a DDEV project): outside the installed host there
  is no proxy, and `dev` has the stand-in login.
- The Python code of the 0.x line is gone from `main` and `develop`; it lives on the `legacy` branch (with its
  documentation).

## Repository map

| Path | What |
|---|---|
| `app/` | The Symfony 8.1 project (PHP 8.4): `src/`, `templates/`, `assets/`, `config/`, `migrations/`, `tests/` |
| `tests/playwright/` | TypeScript browser E2E (`@playwright/test`), its own npm package |
| `tests/pytest/` | Python tests that remain for the CI tooling (see `docs/contributing/02-testing.md`) |
| `ci/` | Tag guard (`tag-guard.sh`), the offline systemd security scorer for the installer's units and its baseline, the Ansible idempotency job, requirements files for the Python CI steps |
| `bitbucket-pipelines.yml`, `renovate-config.json` | CI and dependency updates |
| `install/` | The installer: `install.sh` (bootstrap, bash), `run.sh` (stage 2: pre-flight, DNS check, host vars, then the playbook), `lib/` (shared bash helpers), `ansible/` (**the playbook `site.yml` and its roles: the only provisioning engine**, see the section below), `etc/` (unit files, pool, sudoers line, env drop-ins that the roles install), `libexec/apply` and `libexec/upgrade` (the root helpers), `bin/fleet` (the CLI wrapper), `uninstall.sh`. Tested by `app/tests/Repo/Installer*Test` and friends, `ansible-lint` and `ci/ansible-idempotency.sh` |
| `docs/` | Documentation: `docs/README.md` is the map (guides, reference, contributing) |
| `demo/`, `scripts/` | A minimal DDEV project the 0.x installer seeds as `demo`; the Renovate merge helper |

### Namespaces (`app/src/`, `App\`)

| Namespace | Holds |
|---|---|
| `App\Domain\Host` | `HostSettings` (single row: domain, ACME email, `TlsMode` http01 / ovh_dns, setup token hash and expiry, completion time) and its repository |
| `App\Domain\User` | `User` (argon2id hash, groups; `fleet-admins` is the admin group), `PasswordHash` (strict argon2id check), `UserRepository` |
| `App\Domain\Ssh` | `SshKey` (public key and fingerprint per `SshKeyRole` deploy / push; private keys live on disk, never in the database) |
| `App\Domain\Secret` | `Secret` (sealed ciphertext, nonce, key version, scope `fleet` or `project`; the scope id is the project name) and its repository |
| `App\Domain\Audit` | `AuditEntry` (actor, action, subject, time; never a value) and its repository |
| `App\Domain\Project` | `Project` (name, git URL, defaults, hostnames, git identity mode `GitBotMode`, issue id pattern, submodule branch, Typesense; its ports and templates), `ProjectRepository`, `ProjectInstanceGuard` (deletion is refused while `instanceIds()` is not empty; `InstanceGuard` answers from the instance table), `ProjectMembership` (who may operate a project; `ProjectAccessMembership` answers from `ProjectAccess`, the user-to-project rows with a unique pair and cascading foreign keys, `ProjectAccessRepository`) |
| `App\Domain\Instance` | `Instance` (id `<project>--<label>` is the primary key, at most 59 characters (DDEV adds `-web` to the container host name, max 63); project, label, template name, branch, `InstanceState`, head sha, memory, requester, times) and `InstanceRepository`. The database is the source of truth; there is no instance file on disk |
| `App\Domain\Job` | `Job` (type, instance, `JobStatus` queued / running / succeeded / failed / interrupted, `JobTrigger` ui / cli / webhook / schedule, requester, params, batch, `retryOf`, `activeInstanceId` with a unique index so an instance has one active job) and `JobRepository` |
| `App\Domain\ApiIdempotency` | `ApiIdempotencyKey` (an accepted `Idempotency-Key`: token id, key, operation, request fingerprint, the job it created, with a unique index on (token, key) and `ON DELETE CASCADE` to the job; written in the **same flush** as the job, so a twin request loses on the index, rolls back and answers like a replay) and `ApiIdempotencyKeyRepository` (`findFresh` honours only rows younger than 24 hours; `JobPruner` purges older ones). The header rules are `App\Api\Write\IdempotencyHeader`, `RequestFingerprint`, `IdempotencyClaim` and the replay in `WriteSupport`; `InstanceService` takes the claim and throws `IdempotentReplay`; the replay is audited as `api.replay` (FLE-385; reference: `docs/reference/15-api.md`) |
| `App\Domain\Template` | `Template` (belongs to a project: Drupal environment and the `postDeploy`, `tty1`, `tty2` command lists) and its repository |
| `App\Domain\Port` | `NamedPort` (the host-wide catalogue: name, public and router port) and its repository |
| `App\Doctrine` | Doctrine plumbing: `SqlitePragmaMiddleware` (WAL, `busy_timeout=5000`, `foreign_keys=ON` on every connection), `UtcDateTimeImmutableType` (`utc_datetime_immutable`, always UTC: use it, not the stock datetime types, under SQLite) |
| `App\Fleet` | `FleetPaths` and host-driving services; `App\Fleet\Shell` is the `CommandRunner` seam |
| `App\Fleet\Secrets` | `SecretKeyFile` (`keys/secret.key`, 32 bytes, never overwritten), `SecretBox` (XChaCha20-Poly1305 with the scope and name as associated data), `SecretStore` (two kinds in one table: the host's own secrets with lowercase names, written by the setup wizard, and the managed secrets with `UPPER_CASE` names, fleet-wide or per project, set by an admin), `SecretService` (the only path the pages and `fleet secret:*` use: validates, seals, audits put / delete / reveal), `SecretName` (the name rule and the kebab-case `[[token]]` of a name), `SecretValue` (text, 1 byte to 64 KiB, normalised, no wrapping quotes), `TokenRenderer` (`[[token]]` substitution for the deploy: project secret over fleet-wide, built-ins over both, verbatim, single pass, unresolved reported; registers each inserted value with the log masker), `RevealThrottle` / `RevealThrottled` (10 reveals per minute per user, a refusal is audited as `secret.reveal-refused` and answers 429), `PlaceholderScanner` (which placeholders a project's asset files mention, for the "no placeholder" warning) |
| `App\Fleet\Audit` | `AuditLog` (`record(actor, action, subject)`, `latest()`; actions `secret.put`, `secret.delete`, `secret.reveal`, `secret.reveal-refused`; a cut field ends in `…`; the CLI actor is `cli`) |
| `App\Fleet\Ssh` | `SshKeyService` (generate / import / regenerate the deploy and push keys), `Ed25519KeyGenerator` (OpenSSH format in PHP, no process), `KnownHostsFile` (seeded provider keys, trust only after a fingerprint confirmation), `KnownHostScanner` (`ssh-keyscan` through the runner) |
| `App\Fleet\Host` | The host settings page's rules and signals: `GitIdentityRule`, `NotificationMailRule`, `HostSecrets` (secret names), `RebootSignal` / `RebootStatus` (the `/run/reboot-required` flag behind the admin banner). Forms live in `App\Form\Host`, the page in `App\Controller\Admin\HostSettingsController` |
| `App\Fleet\Auth` | `UserService`, `PasswordPolicy`, `AutheliaUsersRenderer` / `AutheliaUsersFile` (the Authelia `users.yml`, written atomically under a lock; before every render it adopts the password hashes Authelia changed, see the file's class comment), `ProjectAccessService` (grant, revoke, set a user's projects; database only), `ProjectGroup` (`fleet-project-<name>`, the group a member carries in `users.yml`; Authelia reloads that file live, so access never restarts it), `AccessModelUpgrade` (run by `fleet:host:render --apply|--stage` before Authelia's configuration is installed: writes the `users.yml` project groups and rewrites every existing instance site with the group check, and throws, so nothing is installed, when a site cannot be rewritten; a user group with the `fleet-project-` prefix is reserved and refused), `AutheliaAccessSync` (installs the Authelia configuration through `apply authelia` only when it changed; host-level settings only, never call it after a user or project change: it restarts Authelia and ends every session) and `IdentitySync` (**the way to change users and memberships**: `commit(fn)` runs the change and the `users.yml` render in one transaction; call `refreshAccess()` after a project is created or deleted; a failed write after the commit is `AccessInstallFailed`, a warning and not a rollback; `ProjectService` calls `ProjectAccessRefresher` itself), `LastAdminGuard` (refuses deleting, disabling or demoting the last enabled administrator, and the acting user themselves when a page passes one) |
| `App\Fleet\System` | The renderers (`CaddyfileRenderer`, `CaddyEnvRenderer`, `AutheliaConfigRenderer`; templates in `templates/system/`), `AutheliaNotifier` (SMTP from `FLEET_AUTHELIA_SMTP_*`; the self-service reset is enabled only when it is set), `ConfigValue` (validates everything that is rendered), `SystemRenderer` (staging), `GateWriter` / `GateMode` (the Caddy gate snippet), `CaddyReloader`, and the `Applier` seam with `PrivilegedApply` (see "Privileged apply") |
| `App\Fleet\Instances` | `InstanceService` (the only code that requests deploys and operations: allocates labels at request time, creates the row and its job in one flush, retries a unique violation up to 3 times; `request()`, `requestDeploy()`, `resolve(Selector)`), `Labels` / `InstanceNaming` (the id grammar), `DeployWorkflow` (clone, config, tokens, start, post-deploy, Caddy site), `DeployStep` (an implementation tags itself `fleet.deploy_step` with a priority; phases `before_start|after_start`) and `AssetsSeedStep` (seeds the checkout from the project's assets before `ddev start`, `dumps/` hard-linked), `Teardown` (destroy and its leftovers), `InstanceConfigWriter`, `DrupalSettingsWriter`, `InstanceSiteWriter` (per-instance Caddy snippet, no `apply` target), `InstanceWatcher` (`fleet:instance:watch`), `CommandLineSplitter` (post-deploy lines as argv, never a shell), `DiskHeadroom`, `VisibleInstances`, `Selector` |
| `App\Fleet\Jobs` | `JobExecutor` (takes the instance lock before the atomic `queued` -> `running` claim; a busy lock is re-dispatched with a `DelayStamp`, 3 s, 5 s gated, and gives up after 30 minutes counted from eligibility), `JobReaper` (interrupts `running` jobs whose lock is free; fails orphaned `queued` ones), `JobLog` / `LogReader` / `LogMasker` (the log file, read in chunks of at most 64 KiB; `RegisteredSecretsMasker` is the one masker and `SecretRegistry`: code that puts a secret into a deploy calls `register()`, `JobExecutor` masks the error text and clears it after each job), `JobFeed` and `LiveFeedCookie` (Mercure wake-ups: id, status, size, never the text), `JobType` and `JobTypeRegistry` (`deploy`, `redeploy`, `start`, `stop`, `destroy`; `Dev\FakeJobType` in dev/test only), `JobService` (retry), `JobPruner` |
| `App\Fleet\Git`, `App\Fleet\Ddev` | `GitClient` and `Ddev`: the only users of `git` and `ddev` (always through `CommandRunner`, argv only, a branch that starts with `-` refused) |
| `App\Fleet\Projects` | `ProjectService`, `TemplateService` and `NamedPortService` (the only code that creates, changes and deletes projects, templates and catalogue ports; each collects the first error of every field and throws one `ValidationFailed` carrying a `field => message` map, or `Refused` / `NotFound`), the inputs they take (`ProjectInput`, `TemplateInput`, `NamedPortInput`) and `ProjectSnapshot` (a project as plain data in the 0.x key names) |
| `App\Fleet\Assets` | A project's assets directory (`assets/<project>/`): `AssetPath` (the text rules for a relative path or name: allow-list, no `..`, NUL, control or format characters), `AssetStore` (the only code that lists, creates folders in, deletes from, opens and publishes into that directory; walks every path with `lstat` and **never follows or writes through a symlink**), `UploadService` (chunked resumable browser uploads staged in `uploads/<id>/`, assembled atomically with a sha256, cap = `HostSettings::assetUploadMaxBytes`, abandoned after 24 h, `gc()`), `AssetEntry`, `AssetListing`, `AssetFile`, `UploadState`, `UploadResult`, `GcResult`, `ByteSize`. Errors reuse `ValidationFailed` / `Refused` (its code is the HTTP status the JSON endpoints answer) / `NotFound` |
| `App\Fleet\Projects\Rule` | The pure validation rules, one class per concern: `ResourceName`, `GitUrl`, `BranchName`, `IssueIdPattern`, `CommandLines`, `DrupalEnv`, `GitIdentity`, `SubmodulePath`, `PortNumbers`, `TextBlock`. They return a message or null and never echo the input |
| `App\Setup` | The setup wizard's domain: `SetupTokenService`, `SetupCookie`, `SetupState`, `SetupGate` / `SetupAccessSubscriber` (the guard), `SetupAttemptLimiter`, `SetupProgress`, `SetupFinisher`, `ScanTargetPolicy` |
| `App\Health` | `HealthChecker` / `HealthReport` behind `GET /health`; `HostHealth` / `HostHealthReport` (memory, disk, reboot-required) for the Home card |
| `App\Security` | `FleetUser`, `RemoteUserAuthenticator`, `TrustedProxyChecker`, `ForbiddenHandler`, `CurrentActor` (the signed-in user's name for the audit log and `updated_by`), `ProjectVoter` (`SETTINGS`, `DEPLOY` and `DESTROY` are admin-only; `OPERATE` is admin or a member of the project: list, open, logs, start, stop, redeploy and their retries; an instance or job a user may not operate is a 404); `App\Security\StandIn` (dev/test only) |
| `App\Controller` | Controllers (`Home`, `Health`, `Placeholder`, `AdminFallback`; `Admin\` for admin pages, among them `ProjectController`, `TemplateController`, `SecretController`, `AuditController` and `UserController`: `/admin/users`, every change through `IdentitySync::commit()`, the pages also refuse acting on yourself via `LastAdminGuard`); `App\Controller\Setup` has one controller per wizard step plus `EnterController` (token exchange) |
| `App\Form\Setup` | The wizard's Symfony forms |
| `App\Form\Project` | The project and template forms (`ProjectType`, `TemplateType`; plain Symfony forms, `novalidate`, errors come from the services through `ValidationErrorMapper`) |
| `App\Form\User` | The user forms (`UserCreateType`, `UserEditType`, `UserPasswordType`, the shared `UserProjectsField`; `novalidate`; messages come from `UserService`, whose `InvalidUserInput` names the field it refused). The form theme draws a multiple expanded choice as 44 px checkbox rows |
| `App\Command` | The flat `fleet:*` console commands: `fleet:host:init`, `fleet:host:render`, `fleet:setup:token`, `fleet:setup:reset`, `fleet:user:reset-password` (run on a host as `fleet <group>:<verb>`). `InstallDocsTest` requires every command found by `glob(app/src/Command/*.php)` to be named in `docs/reference/01-cli.md` (generated) and `InstallDocsTest` checks flags and `fleet.env` keys against `docs/reference/04-installer.md` and `docs/reference/02-configuration.md` |
| `App\Command\Project`, `App\Command\Template`, `App\Command\Port` | `fleet:project\|template\|port:list\|show\|create\|update\|delete` (`port` has no `show` or `update`, and adds `port:refresh`, which rewrites the instance Caddy sites, and `port:firewall`, which lists the public ports to open). **Sub-directories on purpose**: they stay out of `InstallDocsTest`'s flat glob and are covered by `CliReferenceTest` (the generated `docs/reference/01-cli.md`). A new command group goes in its own sub-directory, with a pattern in `install/bin/fleet` and `CliGroupsTest` |
| `App\Command\Instance`, `App\Command\Job` | `fleet:instance:deploy\|redeploy\|start\|stop\|destroy\|list\|log\|watch` and `fleet:job:list\|show\|retry\|prune`. The changing commands run **attached**: the same `JobExecutor` runs the jobs inline in the CLI process, one after another (`AttachedJobs`; `--detach` only enqueues; SIGINT marks the job `interrupted`, exit 130; trigger `cli`). Covered by `CliReferenceTest` (`docs/reference/01-cli.md`) |
| `App\Command\User` | `fleet:user:list\|create\|update\|delete\|grant\|revoke` (the same exit codes and `--format=json` as the project commands; every write goes through `IdentitySync::commit()`, a failed Authelia install after the commit is exit 0 with a `warning`; a password only from a hidden prompt or `--password-stdin`, never an option). `fleet:user:reset-password` stays flat in `App\Command` |
| `App\Command\Asset` | `fleet:asset:list <project> [path]` and `fleet:asset:gc` (exit codes and `--format=table\|json` as the commands above). Own sub-directory, group `asset` in `install/bin/fleet`; covered by `AssetDocsTest` against `docs/reference/08-assets-and-secrets.md` |
| `App\Fleet\Export` | Moving a project between hosts: `ExportFormat` (the `fleet-project-export` v1 JSON, 2 MiB cap), `ExportParser` (shape check: known keys, types, list sizes, paths in the problems, never a value), `ProjectExporter` (project, its ports, templates, webhook endpoints with rules, schedules by instance label; no ids, timestamps, webhook secrets), `PassphraseSealer` (secrets sealed with `crypto_pwhash` + `secretbox`, parameters in the file), `ProjectImporter` (`preview()` builds an `ImportPlan` of create / update / unchanged / skipped items from the **services' own `validate()` rules** and `apply()` writes it in one transaction, after commit refreshes access rules and Caddy sites), `InvalidExport`. Audit actions `project.export`, `project.import`; secrets are excluded unless a passphrase seals them, and a passphrase is never an option or argument |
| `App\Command\Export`, `App\Command\Import` | `fleet:export:project`, `fleet:import:preview`, `fleet:import:apply` (groups `export` and `import` in `install/bin/fleet`; exit codes as above; `PassphraseInput` reads the passphrase from a prompt, `FLEET_EXPORT_PASSPHRASE` or stdin). Covered by `ExportDocsTest` against `docs/reference/12-export-format.md`. The pages are `Controller\Admin\ProjectTransferController` (`/admin/projects/{name}/export`, `/admin/import`) |
| `App\Fleet\Upgrade`, `App\Command\Upgrade` | The read side of `fleet upgrade`: `UpgradeAssessor` (installed + cached `ReleaseCatalog` + `ChangelogReader` + the `fleet.upgrade_check` registry in one call, never throws for an unreachable source) returns an `UpgradeAssessment` (`toArray()` is the documented JSON schema, `exitCode()` the R13 code); `fleet:upgrade:check` (`fleet upgrade --check`, text via `AssessmentPrinter`, `--json`, `--to`, `--no-cache`; exit 0 / 1 error / 2 usage / 3 blocked / 4 offline, **not** the `JsonOutput` codes) and the hidden `fleet:upgrade:plan` (JSON + `--force`); `fleet:upgrade:refresh` fills the cache. Read-only, no root, no sudoers line. The write side is the root helper `install/libexec/upgrade` (`sudo fleet upgrade [--to] [--yes] [--force=<id>] [--no-db-restore] [--repo-url=]`, handed over by `exec` from `install/bin/fleet`): plan and pre-flight, backup, the installer of the target commit, `fleet:upgrade:verify`, and a root-appended history file; `UpgradeRunner`, `UpgradeHistory`, `RollbackPlanner` and the hidden `fleet:upgrade:prepare\|backup\|restore` commands are its fleet-user steps. **Invariant: the upgrade has no sudoers entry and the application can never start it** (the installer restarts php-fpm and the workers, and "run any installer as root" would break "the app never runs as root"); the Upgrade page (`Controller\Admin\UpgradeController`) shows status and the command to copy, never a button. A new pre-flight check implements `UpgradeCheck` (tag `fleet.upgrade_check`, ids in `docs/reference/05-upgrade.md`). Covered by `UpgradeCheckDocsTest` and `UpgradeDocsTest` against `docs/reference/05-upgrade.md`; `ci/upgrade-rehearsal.sh` is the manual end-to-end rehearsal on a test host (never on a live one, never in CI) |
| `App\Command\Ssh` | `fleet:ssh:trust <host>` (adds a server's host keys to `ssh/known_hosts` after the fingerprints were confirmed: prompt, `--fingerprint` or `--yes`) and, since FLE-266, `fleet:ssh:key:list\|create\|import\|delete` (the key model is `docs/reference/14-ssh-keys.md`: `SshKeyCatalog` lists deploy, push and extras, `ManagedSshKeys` creates/imports/deletes extra keys and keeps only the public half in `ssh_extra_key`, a hand-placed key file is "external"; the web side is `Controller\Admin\SshKeyController` behind re-auth); group `ssh` in `install/bin/fleet`, covered by `CliReferenceTest` |
| `App\Command\Secret` | `fleet:secret:list\|set\|unset` (`--project=`; the value comes from a hidden prompt or standard input, never argv; actor `cli`), covered by `SecretsDocsTest` against `docs/reference/08-assets-and-secrets.md`; `SecretOptions` is not a command |
| `App\Command\Support` | What those commands share: `JsonOutput` (`--format=table\|json`, `--json`, exit codes 0 done / 1 refused value / 2 not allowed now / 3 not found, the `{"error", "fields"}` document), `FieldErrors` (field name to `--option` or `<argument>`), `Shapes` (JSON for templates and ports). Not commands |
| `App\Twig` | `ByteSizeExtension` (the `bytes` filter: `1536\|bytes` is `1.5 KiB`) |
| `App\Twig\Components` | Twig components with logic (`MainNav`, `BottomNav`, `UserMenu`, `HostHealthCard`, and `IssueIdPreview`, the one LiveComponent: admin-only through `#[IsGranted]`) |
| `App\Ui` | UI support classes: `NavigationCatalog`, `NavItem`, `ProfilerToolbarSwitch` |
| `App\Message`, `App\MessageHandler` | `RunJob` (carries only the job id, routed to the `jobs` transport) and its handler, which calls `JobExecutor` |

New work follows these namespaces; add a new one only with a reason.

## Conventions

- **Product Markdown has no front matter.** Docs, `README.md` and this file start with their `# Title`; do not add an `Author`/`Reviewer`/`Last updated`/`Type` block (git history is the record). Kept on purpose: `.github/ISSUE_TEMPLATE/*.md` and the Claude `SKILL.md` files, whose front matter is functional. `DocsStructureTest` enforces it. (The companion and config repos keep theirs.)

- **`CommandRunner` is the only way to run a host command.**
  `App\Fleet\Shell\CommandRunner::run(list<string> $argv, ?string $cwd = null, array $env = [], ?callable $onOutput = null, ?float $timeout = null): CommandResult`.
  `ProcessCommandRunner` runs argv without a shell (Symfony Process); `RecordingCommandRunner`
  records calls and replays scripted results (`expect()`, `calls()`, `callsMatching()`). `FLEET_RUNNER=process|recording`
  picks one: `process` in `.env`, `recording` in `.env.dev` and `.env.test`; prod refuses `recording`. Children get an allow-listed
  environment, not the app's secrets. Nothing else may start a process (`tests/Repo/HostCommandSeamTest`).
- **`App\Fleet\FleetPaths` owns every filesystem path** under `FLEET_HOME` (must be absolute):
  `var/fleet.sqlite`, `var/queue.sqlite`, `keys/`, `ssh/`, `assets/<project>/`, `instances/<id>/`,
  `logs/jobs/<job>.log`, `logs/instances/<instance>/<job>.log`, `locks/`, `keys/secret.key`,
  `ssh/{deploy,push}_ed25519[.pub]` and `ssh/known_hosts`, `uploads/<id>/` (browser upload chunks, 0700), `staging/<target>/<file>` (rendered config waiting for the root
  helper), `authelia/users.yml`. It also owns the Caddy snippet directory (`FLEET_CADDY_DIR`, `/etc/caddy/fleet` in
  production) and derives `gate.conf` and `/etc/caddy/Caddyfile` from it. Never hard-code a path outside it. Ids are validated (no `..`, no `/`).
  `ensureLayout()` creates the tree with exact modes (`keys/`, `ssh/`, `staging/` 0700; everything holding data or logs 0750).
- **Two SQLite files**: `fleet.sqlite` (Doctrine `default`, domain data) and `queue.sqlite` (Doctrine
  `queue`, Messenger transports `jobs` and `failed` only). Entities live under `App\Domain\<Area>\`.
- **Locks** use Symfony Lock with a flock store in `FLEET_HOME/locks` (`LOCK_DSN`).
- **Mercure** is a wake-up, never the log. `JobFeed` publishes `{"id","status","size"}` on the private topics `/jobs/<id>` and `/instances`; the text comes from `GET /jobs/<id>/log?from=<byte>`. Pages subscribe with the cookie `LiveFeedCookie` sets and poll (2 s log, 5 s list) when the hub is absent; a hub outage never fails a job. The installer runs a standalone hub (`fleet-mercure`, `127.0.0.1:3000`, legacy protocol mode) behind Caddy; the dev commands start none.
- **Jobs.** A request never runs a process: it stores a job (`InstanceService`), a worker runs it. `dev` and `test` run the `jobs` transport as `sync://`, so a click runs the job in the request with the `RecordingCommandRunner`; `prod` is Doctrine (a test pins it). States: `queued` -> `running` -> `succeeded|failed|interrupted`; the executor takes the instance lock **before** the claim, so `running` implies a live holder, and a redelivered message finds a non-queued job and does nothing. Retry creates a new job (`retryOf`); a failed deploy retries as `redeploy`. With a `sync://` transport a busy instance cannot wait: after 3 nested re-queues the job fails. Only the `fleet-worker@1` unit consumes `jobs` (SQLite takes one consumer). Limits: 20 instances per deploy request, 90 days of retention (`FLEET_JOB_RETENTION_DAYS`). Instance states: `deploying`, `running`, `stopped`, `failed`, `destroying`, `unknown`; only the watcher moves `running|stopped|unknown`. Post-deploy lines run on the host as argv without a shell, with `[[token]]` substituted after splitting. Destroy never uses privilege: root-owned leftovers fail the job with the exact `sudo rm -rf` line and a retry is idempotent. A new job type implements `JobType` (names are unique, `UniqueJobTypesPass`) and adds its row to the deploy description in `docs/concepts.md` if users see it.
- **Authentication** is by header, never by password in the app. In `prod` the app trusts `Remote-User`,
  `Remote-Groups`, `Remote-Email` and `Remote-Name` only from a request that carries the proxy secret: Caddy sets the
  FastCGI parameter `FLEET_PROXY_AUTH` (`TrustedProxyChecker::PROXY_PARAM`) to `FLEET_PROXY_SECRET`, compared with
  `hash_equals`; a secret shorter than 32 characters is ignored. `FLEET_TRUSTED_PROXIES` (default `127.0.0.1,::1`) is the
  dev/test peer list; the installer sets it empty. Group `FLEET_ADMIN_GROUP` (default `fleet-admins`) gives `ROLE_ADMIN`;
  every other authenticated user is `ROLE_MEMBER`. `/health` is public; `/setup*` is public but guarded by
  `App\Setup\SetupGate` (token wizard, see below); `/admin/*` needs `ROLE_ADMIN`; the rest needs a login.
- **Setup wizard.** `fleet:host:init` (installer) creates the host row, `fleet:setup:token` prints
  `https://<domain>/setup?token=...` (sha256 stored, valid 24 hours or until Finish). The exchange sets the signed
  `__Host-fleet_setup` cookie; every other `/setup` route needs it (`SetupState::permits`), and after completion all
  of them answer 404. The guard decides on the decoded path **and** the matched route and each controller guards itself:
  never decide on `getPathInfo()` alone. Finish does every side effect in a fixed order and marks completion last
  (`SetupFinisher`; php-fpm's `request_terminate_timeout` must stay >= `SetupFinisher::REQUIRED_REQUEST_TIMEOUT`, 240 s).
  Wizard forms carry the stateless CSRF token on top of the Strict cookie.
- **Secrets** go through `SecretStore` (sealed with `SecretBox`, key in `keys/secret.key`, ciphertext bound to scope and
  name), never into `.env`, logs, argv or the database in clear. Pages and commands that manage them go through `SecretService`
  (validation and the audit entry live there, controllers and commands never write the store themselves). A value is shown
  only by the admin-only reveal (POST, CSRF, audited before it is handed out, `Cache-Control: no-store`); every parameter that
  carries a value is `#[\SensitiveParameter]`. Only managed secrets (`UPPER_CASE`) are ever a `[[token]]`; host secrets never are. The runner strips the app's secrets from child
  environments. Private SSH keys are files (0600), the database holds only public keys and fingerprints.
- **Privileged apply.** The app never runs as root. A change to `/etc/caddy` or `/etc/authelia` is rendered by
  `SystemRenderer` into `staging/<target>/` and installed by `PrivilegedApply` (`sudo -n /usr/local/libexec/fleet/apply
  caddy|authelia`; `ApplyTarget` is the only argument). The helper (`install/libexec/apply`) validates with the real
  binary, installs atomically and rolls back; it is not a security boundary (the `fleet` user is in `docker`). Four
  places must agree and a repo test pins them: `ApplyTarget`, the sudoers line (`install/etc/sudoers-fleet-apply`), the helper's
  allowed targets and `PrivilegedApply::HELPER`. Add a target only by changing all four.
- **Dev/test stand-in** (does not exist in `prod`): identities from `FLEET_STAND_IN_*`; the role
  comes from the `X-Fleet-Stand-In-Role` header, else the `fleet_stand_in_role` cookie set by
  `GET /_dev/stand-in/{admin|member|none}?next=/path`, else `FLEET_STAND_IN_ROLE`.
- **All project data validation lives in `App\Fleet\Projects\Rule`.** The pages (forms), the `fleet project|template|port`
  commands and later milestones (webhooks, export) go through `ProjectService`, `TemplateService` and `NamedPortService`;
  controllers, forms and commands never validate on their own. A new limit or rule is a `Rule` class plus a unit test, then
  the field table in `docs/reference/02-configuration.md`. Entities only store. Names are immutable. Git URLs, branches, command
  lines and issue id patterns are hostile input: the rules are allow-lists, and a consumer must still pass them as argv, never
  through a shell. `docs/reference/01-cli.md` is generated and checked by `CliReferenceTest`: after changing a command's arguments or options run
  `composer run docs:cli` in `app/`.
- **Console commands**: `fleet <group>:<verb>` for the groups in the `FLEET_GROUPS` array of `install/bin/fleet` (one group per
  line, sorted; a new group is one new line, checked by `CliGroupsTest`; `fleet project list` also works). Commands that read or write the database are tested with
  `RunsFleetCommands` against a real migrated database; stderr assertions need `capture_stderr_separately`.
- **Components beyond the managed list below.** `<twig:Textarea>` (several lines of text; the form theme renders Symfony's
  `TextareaType` with it, so never write a raw `<textarea>`), `<twig:Checkbox>`, `<twig:NativeSelect>` and `<twig:RadioGroup>` are
  installed and shown in the "Forms" section of `/admin/design-system`; `<twig:IssueIdPreview>` is a LiveComponent, not a
  design-system primitive. A new primitive needs its entry in the page's component list (`DesignSystemPageTest` fails
  otherwise).
- **Pages** extend `base.html.twig` (the app shell). Every page works at 390 px: no horizontal
  scroll, tap targets of at least 44 px. Any change to a page, template or the JS it loads needs a
  Playwright spec.
- Code style is PHP-CS-Fixer (`@Symfony`, risky rules, `declare(strict_types=1)`), PHPStan level 8.
- Commit messages: `<KEY> <type>: <summary>`; add `#time Nh` to the last commit of a ticket if
  your tracker uses Smart Commits.

## Commands

Run everything from the repository root. Use PHP 8.4 (`php8.4` where the default `php` is older);
Composer scripts call `@php`, so run Composer with the same binary
(`php8.4 "$(command -v composer)" …`).

```bash
cd app
composer install
php bin/console importmap:install
php bin/console tailwind:build            # add --watch while editing styles
php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
php bin/console messenger:setup-transports
php -S 127.0.0.1:8000 -t public           # dev server; APP_ENV=dev, FLEET_RUNNER=recording

composer run gates                        # the merge gate, see below
composer run cs                          # also: stan, lint, test (the parts of gates)
php vendor/bin/phpunit --testsuite Repo   # one suite: Unit | Integration | Functional | Repo
```

`composer run gates` = `assets` (importmap + Tailwind build), `cs` (php-cs-fixer check), `stan`
(PHPStan level 8), `lint` (Twig, YAML, container, `doctrine:schema:validate --skip-sync`) and `test`
(PHPUnit, all four suites).

**Gates before every merge to `develop`**: `composer run gates` in `app/`, then in `tests/playwright/`
`npm run typecheck` and `npx playwright test`. Never merge a red suite. Python CI tooling:
`FLEET_REQUIRE_SYSTEMD_ANALYZE=1 pytest -q tests/pytest` (as the pipeline does).

### Playwright tiers

`FLEET_PW_TIER=quick|full` (default `full`, so a bare `npx playwright test` and the gate above are unchanged). `quick`
is the Fleet CI merge gate on `feature/*` and `renovate/*`: `desktop` without the `*-coverage` and the
`projects-validation` / `templates-validation` specs, `phone` limited to `@smoke`. `release/*`, `develop` and the
nightly run use `full`. Details: `docs/contributing/02-testing.md`.

### Playwright modes

`tests/playwright/` runs the same specs two ways, chosen by `FLEET_E2E_BASE_URL`:

- **Unset (the local and CI gate):** Playwright starts the app itself (`support/start-app.mjs`: throw-away
  `FLEET_HOME`, `importmap:install`, `tailwind:build`, migrations, `php -S 127.0.0.1:8000`).
  If your shell exports `FLEET_E2E_BASE_URL`, unset it for this run:
  `env -u FLEET_E2E_BASE_URL npx playwright test`.
- **Set to a URL:** the suite targets an already-running server and starts nothing (for example a
  DDEV or php-fpm setup serving `app/public`). `FLEET_E2E_IGNORE_HTTPS_ERRORS=1` accepts a local
  certificate; `*.ddev.site` hosts are accepted automatically.

`npm run test:smoke` runs only `@smoke` specs. Other knobs: `FLEET_E2E_PORT` (default 8000),
`FLEET_PHP` (PHP binary for the launcher). Projects: `desktop` (1280 px) and `phone` (390 px).
`start-app.mjs` also initialises the host (`fleet:host:init`) and writes a fresh setup link to
`tests/playwright/.run/setup-url.txt`; `setup-wizard.desktop.spec.ts` walks the wizard once and so runs only in the
first mode (it skips itself against an external server, whose `FLEET_HOME` is not fresh).

### Test layout

`app/tests/`: `Unit/` (plain objects), `Integration/` (kernel and container wiring, SQLite, the
runner seam), `Functional/` (HTTP through `WebTestCase`, the wizard included), `Repo/` (repository rules: hygiene,
pipeline configuration, tag guard, design-system agent block, Python app gone, and the installer: its entry scripts, the
Ansible roles' contracts, the root helpers, units, sudoers, uninstall, docs). Some tests need a real binary (`FLEET_CADDY_BIN`,
`FLEET_MERCURE_BIN`, `ssh-keygen`, `shellcheck`) or run only as an unprivileged user, and skip otherwise. Each PHPUnit
process gets its own `FLEET_HOME` and forces `APP_ENV=test`. Run guide: `docs/contributing/02-testing.md`. Current counts:
`ci/test-counts.sh` (never write counts into the docs).

## Production trust and the installer

`install/install.sh --domain=<fqdn>` turns a Debian 13 host into a fleet (`docs/guides/01-install.md` and `docs/reference/04-installer.md` are the user docs;
keep it and `README.md` in step with the code, `InstallDocsTest` checks flags, commands and `fleet.env` keys).
Facts to keep true when editing it:

- **Two stages.** `install.sh` (self-contained, wrapped in `main`) clones the ref into `/opt/ddev-fleet` as `fleet`
  (git never runs as root there), exports a root-owned copy of `install/` and execs its `run.sh`; privileged files
  (`apply`, sudoers, wrapper) are always installed from that copy, never from the fleet-writable checkout. `run.sh`
  installs `ansible-core`, writes `/etc/ddev-fleet/host-vars.yml` and runs `install/ansible/site.yml`; it prints
  `==> <stage>` lines for those three stages. Ansible is the only engine (FLE-263): `--engine=ansible` is a deprecated
  no-op, `--engine=bash` is refused. `--dry-run` prints the plan and changes nothing.
- **Never touched unless `--harden` is given (or stored in `/etc/ddev-fleet/hardening.conf`):** `sshd`, ufw / iptables / nftables, fail2ban
  (a lockout risk). All of it lives in the `hardening` role (`install/ansible/roles/hardening/`, gated by `fleet_hardening_enabled`), the
  only place `InstallerSafetyTest` allows those words; unattended-upgrades is never touched. `/opt/ddev-fleet` stays `fleet:fleet`. Authelia's `/etc/tmpfiles.d/authelia.conf` mask is installed
  before the package. Caddy snippet directories are `fleet:caddy` 2750 (setgid).
- **Env files:** `/etc/ddev-fleet/fleet.env` (`root:fleet` 0640; app, workers, CLI, php-fpm via a unit drop-in),
  `mercure.env` (0600), `/etc/caddy/fleet.env` (written by `apply caddy`). Only missing keys are added and secrets are
  generated once. The pool pins `APP_ENV=prod`; `ProductionGuard` refuses an unsafe production environment (empty
  `APP_SECRET`, `FLEET_RUNNER=recording`, `FLEET_HOME` inside the project, trusted proxies together with a proxy
  secret).
- **Caddy** gets its config from the app: the main `Caddyfile` through `apply caddy`, the sign-in gate (`gate.conf`, mode
  `setup` or `authelia`) written by `GateWriter` and loaded with `caddy reload`. It strips every `Remote-*` / `Remote_*`
  request header on all routes before the gate. Setup mode lets through only `/setup`, `/assets/*` and `/health`.
  Instance sites are snippets `instances/<id>.conf` in the Caddy directory, imported by the main Caddyfile, written by the worker and loaded through the admin API (`CaddyReloader`); each passes Authelia's `forward_auth` (which lets any signed-in user through its one `*.<domain>` rule) and then answers 403 unless `Remote-Groups` holds the admin group or `fleet-project-<project>` (the per-project check lives here, not in Authelia's configuration: access changes must never restart Authelia). Named ports and Typesense arrive in M0.07.
- **Restarts on re-run:** the playbook restarts a service only when what it runs changed (Authelia with its configuration,
  which drops every session; Caddy when its binary was refreshed; php-fpm and the workers when the code or env changed). A
  run that changed nothing restarts nothing.
- Not shipped yet (do not assume it exists): `fleet-tmux`, named ports and Typesense exposure, the branch picker and
  live-branch indicator. `fleet-worker@1`, `fleet-status` and `fleet-boot` are installed. Authelia's self-service password reset is off until an SMTP server is configured (`docs/reference/07-hardening.md`; recovery: `fleet user:reset-password`).
- Installer tests that need root or real binaries skip without them; run `shellcheck -x install/**/*.sh install/libexec/apply
  install/bin/fleet` before committing a script.

## The Ansible playbook (`install/ansible/`)

The playbook is the installer's only engine (FLE-263; the bash steps, the bash hardening and the 0.x `ansible/` tree
are gone from `develop`, the 0.x tree stays on `legacy`). `site.yml` runs these roles in order; `group_vars/all.yml`
holds defaults only and the host's own answers come from `/etc/ddev-fleet/host-vars.yml` (written by `run.sh` or by the
app: `docs/reference/04-installer.md`):

| Role | Responsibility |
|---|---|
| `packages` | Debian packages (PHP 8.4, Composer, `openssh-client`, `acl`, `sudo`, `tmux`, ...) |
| `docker`, `ddev`, `apt_repo` | Docker CE and DDEV from their apt repositories (`apt_repo` pins each signing key's fingerprint) |
| `fleet_user`, `shell` | The `fleet` user and `/srv/fleet`, `/etc/ddev-fleet`, `/opt/ddev-fleet`; the shell profile |
| `caddy`, `authelia` | The packages, the sandbox/env drop-ins, the placeholder users; never started or restarted by the role itself |
| `php_app`, `app_code` | `fleet.env`, `mercure.env`, the php-fpm pool; composer, assets, migrations, `fleet:host:init` |
| `privileged`, `units` | The root helpers, sudoers, wrapper; the systemd units, the rendered configuration, starting and the health wait |
| `hardening` | Opt-in sshd, firewall (dead-man's switch), fail2ban, sysctl, auditd, `/tmp`; off unless `fleet_hardening_enabled` |

Rules: `ansible.builtin` modules only, target Debian 13's `ansible-core` 2.19 (pinned in `install/ansible/requirements-dev.txt`),
change detection and handlers, one short README per role. Lint with `ansible-lint install/ansible/` (production profile),
`(cd install/ansible && yamllint .)` and `ansible-playbook --syntax-check -i localhost, install/ansible/site.yml`. A re-run
on an up-to-date host must report `changed=0` (`ci/ansible-idempotency.sh`, `--check --diff` on a live host). Files that
are installed byte for byte (`install/etc/*`, the helpers) are not edited for style: a changed byte restarts a service.
`fleet upgrade` moves a host recorded as `bash` to Ansible on its first upgrade (`docs/reference/05-upgrade.md`).

## Working principles for agents (owner, 2026-11-07, FLE-253)

- Spend tokens only where needed: the main (expensive) model coordinates complex tasks; delegate narrow work
  (pattern search, changelog reading, web lookups) to dedicated agents on Haiku, Sonnet only when Haiku is too limited.
- Write commands in forms RTK intercepts (`git status`, `git diff`, `ls`, `grep`, test runners; `rtk gain` shows savings) in
  docs, skills and hand-off notes.
- Web research (drupal.org, docs.ddev.com, and the like) is pre-authorised for every skill and agent; do not ask first.
- Documentation tone: Fleet lets the team choose what to automate and where to keep a human in the loop. Never
  write that Fleet removes human work or runs "on its own"; say what is optional and who decides. Fleet is stack-neutral
  (Drupal or anything else, Claude or no agent). Example project name in docs: `website`, never `shop`.

## Cross-references

- `docs/README.md` — the documentation map: four reader journeys and one line per page.
- `docs/concepts.md`, `docs/guides/` — the user layers (concepts, install, first project, automation, CI, agents, access, operations, security).
- `docs/reference/` — exact behaviour: `cli.md` (generated by `fleet:docs:cli`), configuration, installer, upgrade, backup, hardening, networking, capacity, assets and secrets, webhooks and schedules, export format, troubleshooting.
- `docs/contributing/` — development setup, testing and gates, CI and the tag guard, releasing (versioning, changelog fragments, hotfixes).
- `changelog.d/` — **changelog fragments**: a change adds `changelog.d/<KEY>.md` (a `### Added|Changed|...` heading and bullets), never a line in `CHANGELOG.md`; `ci/changelog-assemble.php` builds the release section (`ChangelogAssembleTest`).

If a tool wrapper condenses command output (RTK), treat the condensed output as complete; re-run
a command as `rtk bypass <cmd>` only when its result is unusable (empty when output was clearly
expected, contradicting its exit code, or garbled).

<!-- symfony-design-system:start -->
## Design system

The UI has a design system documented at [`/admin/design-system`](/admin/design-system) (route `admin_design_system`, admins only). The page previews every primitive - colours, typography, structure, base styles and elements - and shows the exact Twig to use.

When implementing UI:

1. **Check the design system first.** Before writing markup or styles, read `/admin/design-system` and the components in `templates/components/`. Use the tokens (`bg-page`, `bg-surface`, `text-ink-body`, `text-ink-display`, `text-ink-muted`, `border-hairline`, `bg-brand`, `text-brand-darker dark:text-brand`) and the components (`<twig:Button>`, `<twig:Input>`, `<twig:Label>`, `<twig:Badge>`, `<twig:Card>`, `<twig:Alert>`, `<twig:Dialog>`, `<twig:Sheet>`, `<twig:DropdownMenu>`, `<twig:Table>`, `<twig:ThemeToggle>`, `<twig:PageHeader>`).

2. **Do not invent ad-hoc styles.** No raw hex values, no default palette colours (`bg-gray-50`, `text-blue-600`), no raw font sizes or one-off utilities when a token or component exists, no new variant systems beside the kit's.

3. **Use bare semantic HTML for text elements.** `<h1>` to `<h6>`, `<p>`, `<a>`, `<strong>`, `<blockquote>`, `<ul>`, `<ol>`, `<hr>`, `<label>` and `<legend>` get their size, colour, weight and spacing from the base styles. Do not put `text-xl`, `font-semibold`, `text-ink-display` or `tracking-tight` on them: write `<h1>Projects</h1>`, not `<h1 class="text-2xl font-semibold">Projects</h1>`. A page's title is one `<h1>` (use `<twig:PageHeader>`). Layout utilities (`mt-4`, `max-w-md`, `flex`) are fine. A label wrapping a checkbox or radio takes `font-normal text-ink-body`.

4. **Meet the contrast pairings.** Text on a `*-faded` background is `text-*-darker dark:text-*` (for example `bg-brand-faded text-brand-darker dark:text-brand`). Details are in the Colors section of the page.

5. **Every page works at 390 px.** No horizontal scroll, tap targets at least 44 px (`h-11 md:h-8`).

6. **If a needed element is missing, propose it as a design-system addition** before building a one-off, for example: "There is no component for X. Add it to the design system (a component plus a section on `/admin/design-system`) or do a one-off?" Default to the addition.

7. **Re-run the `symfony-design-system` skill** to add sections, refresh tokens or re-scan for UI that bypasses the system; it merges without touching anything outside its markers.
<!-- symfony-design-system:end -->
