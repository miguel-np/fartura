FROM redis:7.4.12-alpine@sha256:7f7d30b7fdd09467bac58198a1f166dd69789d348d4fe859cccb20e0cf287fbe
# Retain the current data-format major until an isolated upgrade/rollback drill.
RUN apk upgrade --no-cache && redis-server --version
LABEL org.opencontainers.image.version="7.4.12+fartura.1"
