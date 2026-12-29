# Approved native toolchain

The AMD64 and ARM64 SHA-256 manifests record reproducible binaries from the pinned upstream sources and Go dependency locks in `tools/hardened`.

The initial manifests were established in [CI run 52424185607](https://github.com/miguel-np/fartura/actions/runs/52424185607), for commit `265529242a3d5b30ad175b4e190841eafb9e9492`. Independent native builds matched locally reproduced binary digests; both architecture-specific reports showed complete inventories with no vulnerability findings and reproduced the known vulnerable scanner fixture. The isolated native Compose stack operated successfully with the scanned database and cache images.

When a source, Go toolchain or dependency lock changes, first verify fresh native builds on both supported architectures, including independent scanner and functional evidence. Update these manifests only from the verified builds, then run the full dependent CI workflow. A cache entry or downloaded artifact cannot modify the approved manifests. An unknown binary digest fails closed.
