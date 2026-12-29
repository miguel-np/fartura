FROM redis:8.12.2-alpine@sha256:7c001f908c1ff6b7cb87fabf75dce17abea4de0f4a4a1e26d94a43a7c2a4ddb2
# Retain the current data-format major until an isolated upgrade/rollback drill.
RUN apk upgrade --no-cache && redis-server --version
LABEL org.opencontainers.image.version="7.4.12+fartura.1"
