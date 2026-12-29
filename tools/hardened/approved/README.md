# Approved native toolchain

The AMD64 and ARM64 SHA-256 manifests record reproducible binaries from the pinned upstream sources and Go dependency locks in `tools/hardened`.

The initial manifest values were established in [CI run 52424185607](https://github.com/miguel-np/fartura/actions/runs/52424185607), for commit `265529242a3d5b30ad175b4e190841eafb9e9492`. Independent native builds matched locally reproduced binary digests; both architecture-specific reports showed complete inventories with no vulnerability findings and reproduced the known vulnerable scanner fixture. The isolated native Compose stack operated successfully with the scanned database and cache images.

Gitleaks was subsequently rebuilt with Brotli v1.3.0 to address [GO-2026-6888](https://pkg.go.dev/vuln/GO-2026-6888). Both architecture digests are validated in the activation workflow, including an independent OSV query for each actual linked module version. The other toolchain binary digests remain the initial values.

When a source, Go toolchain or dependency lock changes, first verify fresh native builds on both supported architectures, including independent scanner and functional evidence. Update these manifests only from the verified builds, then run the full dependent CI workflow. A cache entry or downloaded artifact cannot modify the approved manifests. An unknown binary digest fails closed.
