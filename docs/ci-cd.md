# CI/CD

## Quality barrier

Every pull request runs the production-oriented quality path:

1. Composer validation, clean dependency installation and vulnerability audit.
2. Symfony YAML, container and Twig linting.
3. Fresh PostgreSQL migration and Doctrine schema validation.
4. Upgrade test from the pre-runtime schema, including legacy recipe author conversion.
5. PHP-CS-Fixer, PHPStan, PHPUnit and Deptrac.
6. Production Docker Compose validation and the real production image build.
7. Trivy scan of the built application image for HIGH/CRITICAL OS and library vulnerabilities.
8. Full production Compose smoke test with PostgreSQL, Redis, PHP-FPM, Messenger worker and Caddy.
9. /health/ready and the public homepage are exercised through Caddy.
10. Container diagnostics are uploaded as a workflow artifact when the production smoke test fails.

The production image is built from Dockerfile using the committed composer.lock, the same build entry point used by the VPS release procedure.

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
3. verifies that the SHA is the checked-out commit and an ancestor of the current main;
4. targets the GitHub production environment;
5. connects to the VPS with an SSH key and pinned known-hosts file;
6. executes ops/deploy.sh <sha> on the server.

The deployment workflow does not contain application secrets. The VPS remains the source of runtime configuration through /opt/fartura/.env.

### Required deployment secrets

The production environment must provide:

- PRODUCTION_SSH_HOST;
- PRODUCTION_SSH_USER;
- PRODUCTION_SSH_PRIVATE_KEY;
- PRODUCTION_SSH_KNOWN_HOSTS;
- optional PRODUCTION_ROOT when the server does not use /opt/fartura.

For a protected production environment, configure the appropriate GitHub environment approval rules before enabling use. The workflow itself only ensures that the selected commit is already in main.

## Rollback

ops/deploy.sh switches current only after preparing the release. Its failure trap restores the previous application release and re-runs the production stack before returning the original error.

ops/rollback.sh is the explicit manual rollback path. Neither workflow nor script automatically rolls PostgreSQL backwards; schema recovery must use the tested backup/restore procedure documented in docs/recovery.md.

## Scope

The CI/CD work validates the release artifact and the release procedure. It does not claim that a real VPS deployment has occurred; that requires the production environment, SSH secrets, DNS and server to be configured.
