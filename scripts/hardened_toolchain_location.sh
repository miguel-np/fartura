#!/bin/sh
# Private toolchain path contract for scripts that supply HARDENED_ROOT.
# shellcheck shell=sh
hardened_toolchain_location() {
  case "$(uname -m)" in
    x86_64) HARDENED_ARCH=amd64 ;;
    aarch64) HARDENED_ARCH=arm64 ;;
    *) echo 'Unsupported hardened toolchain architecture.' >&2; return 2 ;;
  esac
  case "$(uname -s)" in Linux) ;; *) echo 'Use a supported Linux environment.' >&2; return 2 ;; esac
  HARDENED_MANIFEST="$HARDENED_ROOT/tools/hardened/approved/$HARDENED_ARCH.sha256"
  [ -f "$HARDENED_MANIFEST" ] || return 1
  policy="$(sha256sum "$HARDENED_MANIFEST" | cut -d ' ' -f 1)" || return 1
  case "$policy" in *[!0-9a-f]*|'') return 1 ;; esac
  [ "${#policy}" -eq 64 ] || return 1
  HARDENED_HOME="${FARTURA_TOOLCHAIN_HOME:-$HARDENED_ROOT/var/hardened-tools}"
  HARDENED_DIRECTORY="${FARTURA_TOOLCHAIN_DIR:-$HARDENED_HOME/$HARDENED_ARCH-$policy}"
  case "$HARDENED_HOME:$HARDENED_DIRECTORY" in /*:/*) ;; *) echo 'Toolchain paths must be absolute.' >&2; return 1 ;; esac
}
