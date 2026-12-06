# H3 and GMP provisioning path

Historical note: deployment is outside this H3 effort by user direction on
2026-12-04. The former approval and source-layout gates are superseded.
Focused H3 and numeric capability tests remain in P0.2.

Observed: 2026-12-03. Path specification only. Nothing was installed,
linked, or deployed.

P0.2 is planned, not blocked on deployment approval. The implementation
acceptance gate requires focused capability checks in the supported runtime.
This historical path does not authorize installation, reload, or deployment.

## What is already on the host

- CLI PHP 8.3.36 has FFI loaded and does not have the GMP extension.
- Apache loads `libphp8.3.so`. Both CLI and Apache conf.d contain an FFI
  ini. Apache has no GMP ini. A web request was not used as proof that the
  running workers have FFI enabled.
- `libgmp10` is installed. `php8.3-gmp` is not. The candidate package is
  `8.3.37-2+ubuntu24.04.1+deb.sury.org+1`. Installing it would change the
  shared PHP runtime and is out of scope.
- System `libh3-1` is `4.1.0-2build1`. Its soname is `libh3.so.1`.
  `/usr/include/h3api.h` declares `H3Error` as `uint32_t` and exports
  `gridDisk` and `cellToBoundary`.
- `H3SpatialHelper::getH3Ffi` loads the soname `libh3.so.1` and declares
  `H3Error` as `int`. That is the live helper, not the pinned contract.
- The isolated qualification built official H3 4.6.0 without installing it.
  Its artifact hash is in `H3_SPATIAL_NATIVE_QUALIFICATION.md`. The system
  library hash stayed `8ec387882926914152862a4d264dd605be71d49d8694234de13ae638a119b6c7`.
- `copilot-hq/h3-geolocation` is an unrelated Python pipeline. It is not a
  PHP extension, not libh3 4.6.0, and not a provisioning source.

## Selected path

1. Keep a pinned H3 4.6.0 shared library and its generated `h3api.h` outside
   the system library directory. Do not replace `/lib/x86_64-linux-gnu/libh3.so.1`
   and do not `cmake --install` into the default prefix.
2. The PHP helper must open that artifact by absolute path. It must cdef from
   the matching generated header, including `uint32_t H3Error`, and must check
   the artifact hash before use. A soname lookup is not acceptable once this
   path is active.
3. If the hash, ABI, or a required symbol check fails, fail the spatial
   operation. Do not fall back to system H3 4.1.0, the experimental fill
   APIs, or a PHP reimplementation.
4. GMP is required for the certified envelope arithmetic, not for H3 indexing.
   Enable the distro `php8.3-gmp` package for both CLI and Apache SAPIs, then
   reload Apache. There is no php-fpm service to restart on this host.
   Package install and reload remain a separate approved change.
5. Forward recovery is fail closed. Retain the last hash-verified artifact.
   A bad new artifact does not become active. There is no downgrade to the
   Ubuntu 4.1.0 package and no in-request repair.
6. `h3-geolocation/**` is not this dependency. P0.1 and deployment are outside
   this effort; neither is a prerequisite for H3 planning.

## V19 checks still required

Run these only in isolation, or against a disposable PHP process pointed at
the pinned library. Do not point the live helper at a new library first.

- CLI and Apache-SAPI `extension_loaded('ffi')` and `extension_loaded('gmp')`.
- Loaded library path and SHA-256 equal the approved artifact, not the system
  soname.
- `H3Error` width is 4 bytes. `latLngToCell`, `cellToBoundary`, and `gridDisk`
  round-trip the qualification vectors.
- A deliberately bad hash or missing symbol fails with no system-library
  fallback.
- Apache reload is recorded. An already-running worker is not assumed to see
  a new ini or library until it is reloaded.

These checks have not been run. N01 remains design evidence for the isolated
4.6.0 build, not web/CLI acceptance.
