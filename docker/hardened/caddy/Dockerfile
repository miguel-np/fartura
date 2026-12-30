FROM golang:1.27.5-alpine@sha256:8a75a689dd0c842764e6df05ff6d8a06fd2c2824f3668352f747bef28e6b39fa AS build
ENV CGO_ENABLED=0 GOTOOLCHAIN=local
RUN apk upgrade --no-cache && apk add --no-cache git ca-certificates \
    && git clone --depth 1 --branch v2.11.9 https://github.com/caddyserver/caddy.git /src \
    && test "$(git -C /src rev-parse HEAD)" = '0d98caea58f794f88e709b1bef2880996a471bca'
WORKDIR /src
COPY go.mod go.sum ./
RUN printf '%s  %s\n' 'b6eb419793c0989bf8a33793068558a0f47875ccd79a12a3afd01cc4d0a41d35' go.mod '67f902238136ae2e394287f2f97e8c388ece47333e228bebe7249f81413f3c5c' go.sum > /tmp/lock.sha256 \
    && sha256sum -c /tmp/lock.sha256
RUN test -z "$(grep -F 'github.com/go-jose/go-jose/v3 ' go.mod || true)" \
    && go mod download \
    && go mod verify \
    && go build -mod=readonly -trimpath \
       -ldflags '-X github.com/caddyserver/caddy/v2.CustomVersion=v2.11.9+fartura.2' \
       -o /out/caddy ./cmd/caddy \
    && sha256sum -c /tmp/lock.sha256 \
    && go version -m /out/caddy

FROM caddy:2.11.9-alpine@sha256:003a97808e781aa9f7e75cc2f43d34d461099031faf5e20faefb9f61126836f0
RUN apk upgrade --no-cache
COPY --from=build --chmod=0755 /out/caddy /usr/bin/caddy
# Preserve the capability configured by the upstream Caddy image.
RUN setcap cap_net_bind_service=+p /usr/bin/caddy \
    && caddy version
LABEL org.opencontainers.image.version="v2.11.9+fartura.2" \
      org.opencontainers.image.revision="0d98caea58f794f88e709b1bef2880996a471bca"
