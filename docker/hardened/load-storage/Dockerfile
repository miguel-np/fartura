FROM python:3.13-alpine3.25@sha256:2dafa4c95926379dcc636436837cce19e084c7c42cf65f141e011529febca06e
# CI-only disposable S3 emulator; do not inherit outdated editable upstream builds.
RUN apk upgrade --no-cache \
    && python -c 'import sys; assert sys.version_info[:3] == (3, 13, 18)'
WORKDIR /opt/fartura-load-storage
COPY requirements.lock ./
RUN python -m pip install --no-cache-dir --only-binary=:all: --require-hashes -r requirements.lock \
    && python -m pip check \
    && python -c 'from importlib.metadata import version; assert version("moto") == "5.2.7"' \
    && python -m pip uninstall -y setuptools wheel pip
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1
USER 65534:65534
EXPOSE 5000
ENTRYPOINT ["moto_server", "-H", "0.0.0.0"]
LABEL org.opencontainers.image.version="5.2.7+fartura.1"
