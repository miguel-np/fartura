#!/bin/sh
set -eu

expected=${1:?Expected Docker Engine version required}

engine_ready() {
    sudo systemctl is-active --quiet docker.service || return 1
    versions=$(timeout 5 docker --host unix:///var/run/docker.sock version --format '{{.Client.Version}} {{.Server.Version}}' 2>/dev/null) || return 1
    [ "$versions" = "$expected $expected" ]
}

wait_for_engine() {
    for probe in 1 2 3 4 5 6; do
        if engine_ready; then
            return 0
        fi
        if [ "$probe" -lt 6 ]; then sleep 2; fi
    done
    return 1
}

print_diagnostics() {
    sudo systemctl status --no-pager -l docker.service containerd.service >&2 || true
    sudo journalctl --no-pager -n 100 -u docker.service >&2 || true
}

# The signed package installation may already have activated the pinned daemon.
if wait_for_engine; then
    printf 'Docker Engine client and local daemon %s verified.\n' "$expected"
    exit 0
fi

for attempt in 1 2; do
    printf 'Docker Engine not ready at the pinned version; recovery attempt %s/2.\n' "$attempt" >&2
    if sudo systemctl reset-failed docker.service && sudo systemctl restart docker.service && wait_for_engine; then
        printf 'Docker Engine client and local daemon %s verified.\n' "$expected"
        exit 0
    fi
    print_diagnostics
    if [ "$attempt" -lt 2 ]; then sleep 2; fi
done

printf 'Docker Engine client and local daemon did not reach required version %s.\n' "$expected" >&2
exit 1
