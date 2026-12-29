FROM golang:1.27.5-alpine@sha256:8a75a689dd0c842764e6df05ff6d8a06fd2c2824f3668352f747bef28e6b39fa AS build
ENV CGO_ENABLED=0 GOTOOLCHAIN=local
RUN apk upgrade --no-cache && apk add --no-cache git ca-certificates \
    && git clone --depth 1 --branch 1.20 https://github.com/tianon/gosu.git /src \
    && test "$(git -C /src rev-parse HEAD)" = '29b939aa5bd4dc588af765b8248f6e39150d2565'
WORKDIR /src
COPY go.mod go.sum ./
RUN printf '%s  %s\n' '2b18e2c1c41497b0d066bf6b3812dd78e12df658a9d7b49fa60b2237d4368382' go.mod '358ab3f209401976fd7cd657b1a8f10a5070d242331e5f1ec47c8968dd83d290' go.sum > /tmp/lock.sha256 \
    && sha256sum -c /tmp/lock.sha256
RUN go mod download \
    && go mod verify \
    && go build -mod=readonly -trimpath -o /out/gosu . \
    && sha256sum -c /tmp/lock.sha256 \
    && go version -m /out/gosu

FROM postgres:17.12-alpine@sha256:84962f84a57fd2e6333de040999ad81cb6497e10bbf428579955fec06c5db325
RUN apk upgrade --no-cache
COPY --from=build --chmod=0755 /out/gosu /usr/local/bin/gosu
# Keep the upstream entrypoint and prove that the replacement drops privileges.
RUN gosu --version \
    && test "$(id -u)" = 0 \
    && test "$(gosu postgres id -u)" = "$(id -u postgres)" \
    && test "$(gosu postgres id -g)" = "$(id -g postgres)" \
    && test "$(gosu postgres id -u)" != 0
LABEL org.opencontainers.image.version="17.12+fartura.1" \
      org.opencontainers.image.revision="29b939aa5bd4dc588af765b8248f6e39150d2565"
