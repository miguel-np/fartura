# CI/CD

## Quality barrier

CI runs on pull requests, pushes to `main`, manual dispatch and a weekly security recheck. Repository checks run in parallel with both native toolchain jobs. Jobs that use the toolchain wait for both architectures and verify the binaries for that workflow attempt. The required `quality` check reports success only when every job succeeds, including both native hardened-image and toolchain proof builds.

| Job | Checks |
| --- | --- |
| Repository checks | ESLint and Stylelint with zero warnings, CSS contracts, JavaScript contract tests, Python tests for CI and operations scripts, locked npm dependency audit and independent OSV checks for Composer/npm locks, ShellCheck 0.12.0, shell syntax and observability scripts, and the legacy domain guard. |
| PHP quality and database tests | Composer lockfile validation and audit, clean dependency installation, locally built and freshly scanned PostgreSQL/Redis images, Symfony linting, Doctrine mapping, fresh migrations, a legacy schema upgrade, a PostgreSQL backup and restore drill, PHP syntax, PHP-CS-Fixer, PHPStan level 8, PHPUnit (all issues fail the check) with coverage and JUnit reports, and Deptrac. |
| Browser tests | Locked npm install and audit, freshly scanned hardened PostgreSQL, Redis and Caddy images, dedicated users and a published recipe fixture, compiled AssetMapper resources and one Playwright run of the full suite. Skips, expected failures, flaky cases and empty suites cannot pass CI. |
| Production image and smoke test | Production Compose validation, actual service image builds and scans before use, application image build, Trivy 0.77 OS and library audit blocking every severity (including vulnerabilities without a fix), with exact image identity and package inventory verification, full stack startup, checks through Caddy for `/health/ready` and the homepage, and a shared runtime probe. |
| Hardened service images | Native AMD64 and ARM64 builds of pinned Caddy, PostgreSQL and Redis recipes, and pinned AWS CLI image; fresh all-severity vulnerability scans check actual image identities and inventories. Isolated PostgreSQL privilege-drop/backup/restore, Redis authentication/persistence, and Caddy config/TLS/proxy/compression proofs. |
| Hardened CI toolchain | Native AMD64 and ARM64 builds of Compose, actionlint, Gitleaks and Trivy from pinned upstream source and dependency locks with Go 1.27.5. Pinned native binary SHA-256 verification, a fresh full-severity inventory scan and independent OSV check of actual linked Go modules, a known-vulnerable binary fixture that is scanned but never executed, GitHub Actions workflow linting with actionlint and ShellCheck, full Git history scanning with Gitleaks, positive detection tests, and an isolated PostgreSQL/Redis Compose smoke test. |

PHP publishes coverage and JUnit reports. Failed browser and production runs publish diagnostics when artifact storage is available and retain them for seven days. The production job also prints service status and recent logs. Artifact upload errors appear as warnings alongside the primary job failure.

Node 26 LTS is pinned by `.node-version` and npm by `packageManager` in `package.json`; use these exact versions and install the locked tools with `npm ci`. Run `npm run lint:js`, `npm run lint:css`, and `npm run test:ci-contracts` locally. JavaScript complexity, nesting and function-length budgets bound new code; the broader limit for serial browser fixtures accommodates their existing multi-step journeys. The PHP line-coverage gate requires at least 71.5% of executable statements on the full suite (measured 72.05%); review and raise the threshold as coverage improves. Deptrac enforces module dependencies; SOLID and Clean Code design decisions also require code review, not just numerical metrics.

The public performance suite measures cold CSS/JS requests through the dedicated Caddy compression proxy used in CI (`E2E_PERFORMANCE_BASE_URL`), reproducing production compression. The original 20 KiB app CSS and 12 KiB script transfer budgets remain, with an additional 24 KiB total CSS transfer bound and a non-growth check on uncompressed `app.css`. For an equivalent local performance test, run `tests/E2E/Caddyfile.performance` with Caddy alongside the PHP development server.

For local browser tests, run `php tests/E2E/prepare.php` with `APP_ENV=test` and an isolated, migrated database.

Use the **CI** workflow's **Run workflow** control on `main` to verify its current HEAD on demand. Check the run's commit SHA and the result of `quality` when recording release evidence.

The CI production stack uses `compose.ci.yaml` only in GitHub Actions to bind temporary loopback ports. The real production Compose configuration is validated separately; the isolated override changes only the published ports. CI checks the Caddy readiness and homepage both from inside its container and through the published runner HTTP port.

The production image is built from `Dockerfile` using the committed `composer.lock`, the same build entry point used by the VPS release procedure. The build applies package updates from the base image's Alpine release before installing PHP build dependencies.

The hardened service recipes in `docker/hardened` are used in development, CI and production Compose. The auxiliary toolchain recipes in `tools/hardened` supply the patched executables used by CI. Independent validation established the approved binary digests; the workflow verifies these digests and the native architecture before execution. Both native toolchain jobs perform fresh scans and behavior checks regardless of a cache hit. Dependent jobs import a same-attempt artifact, verifying its commit, run, attempt, architecture and exact binary digests. The original vulnerable scanner is only a positive fixture and is no longer executed by CI. OSV is queried independently for the actual linked Go module versions of all scanned tools and images; any advisory or incomplete query blocks verification. The original vulnerable fixture must produce a positive OSV result as well as a positive Trivy result. A partial retry from another attempt cannot reuse an old tool artifact; rerun the entire workflow when necessary. Local and VPS scripts also use the project-approved Compose and Trivy binaries; they never fall back to a globally installed or upstream vulnerable executable. `make tools` prepares the local bundle; before switching a release, `ops/deploy.sh` verifies or builds the matching bundle under the VPS project directory. Cached bundles are keyed by the exact approved manifest and must pass checksum and native architecture verification. Tool preparation checks a freshly downloaded Trivy database and independent OSV results before accepting the installed bundle. Read-only operations use the individually verified selected binary, so an unavailable scanner cannot silently bypass a scan or prevent preservation of a dump already produced. Missing or modified binaries fail closed. Docker Engine and the host OS remain externally maintained; their security status must be checked on the actual host, not inferred from repository scans. ShellCheck remains independently checksum-verified; lack of a Go package inventory is not evidence that its dependencies are vulnerability-free. The service image recipes pin source and base digests, lock Go dependencies, and require zero detected vulnerability records across all severities. PostgreSQL remains on the supported 17 release line and Redis on the 7.4 extended-support release line (security maintenance through December 2029), preserving existing data formats. Each runner’s own service image is scanned before startup, independently of the two native proof jobs. A future major database upgrade requires an isolated compatibility and recovery proof before changing runtime references. Repository integration does not deploy to a VPS.

## Main branch protection

The `main` branch is protected by repository rules. The current policy requires:

- all changes to enter through a pull request;
- the `quality` GitHub Actions status check to pass before merging;
- no bypass of the configured protection rules, including for administrators;
- force-pushes to `main` are disabled;
- deletion of `main` is disabled.

Pull-request approvals and Code Owners are not required by the current policy. This is intentional for the current maintainer workflow. The protection policy should be reviewed if the project adds additional maintainers or contributors.

## Production deployment

.github/workflows/deploy-production.yml is a manual deployment gate.

The workflow:

1. can only run when selected from main;
2. accepts an exact 40-character commit SHA;
3. checks out the full history of current `main` and verifies that the supplied SHA identifies a commit in that history;
4. verifies an exact successful post-merge CI run for that commit and checks that its latest main CI execution has every required job green;
5. targets the GitHub production environment;
6. connects to the VPS with an SSH key and pinned known-hosts file;
7. executes ops/deploy.sh <sha> on the server.

The deployment workflow does not contain application secrets. The VPS remains the source of runtime configuration through /opt/fartura/.env.

### Required deployment secrets

The production environment must provide:

- PRODUCTION_SSH_HOST;
- PRODUCTION_SSH_USER;
- PRODUCTION_SSH_PRIVATE_KEY;
- PRODUCTION_SSH_KNOWN_HOSTS;
- optional PRODUCTION_ROOT when the server does not use /opt/fartura.

For a protected production environment, configure the appropriate GitHub environment approval rules before enabling use. The workflow itself requires the selected commit to be in main with a complete successful CI execution. It does not replace the production environment approval policy or the fresh runtime image scans on the server.

## Rollback

ops/deploy.sh switches current only after preparing the release and preserving a pre-release database backup when an existing installation is present. If startup fails after the switch, the failure trap reports the error and retains the backup; it does not automatically start older images. Follow the recovery procedure before deciding whether to roll back.

ops/rollback.sh is the explicit manual rollback path. The rollback rejects legacy or vulnerable images and releases that would re-enable an older toolchain policy, and never downloads or rebuilds an unverified image. If the previous release has a different toolchain policy, prepare a verified recovery release and follow the recovery guide rather than bypassing the gate. Neither workflow nor script automatically rolls PostgreSQL backwards; schema recovery must use the tested backup/restore procedure documented in docs/recovery.md.

## Scope

The CI/CD work validates the release artifact and the release procedure. It does not claim that a real VPS deployment has occurred; that requires the production environment, SSH secrets, DNS and server to be configured.

Dependabot monitors Composer, npm, GitHub Actions, pinned Docker bases and the remote backup CLI image. The separate weekly Go lock inventory checks the six checked-in external-source dependency graphs with `go list -m -u`, without `go mod tidy` or modifying the snapshots. A source-free Dependabot update can remove all requirements; reject such updates and resolve the intended change in the actual pinned upstream source instead. The inventory includes unlinked/test-only modules, so newer versions are candidates for compatibility review rather than evidence of runtime vulnerabilities. It also queries OSV for the resolved source graph and records the graph advisories separately; actual linked binary advisories remain blocking in the required CI and release scans. Locally built Compose service tags are not registry images and are excluded from Compose version discovery. A Go lock update must be reviewed together with the corresponding Dockerfile SHA-256 lock checks and expected binary inventory; a database major upgrade requires explicit compatibility and recovery evidence. The full vulnerability and runtime controls remain mandatory for these updates.
