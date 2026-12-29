# ============================================================================
# Fartura — Makefile
#
# Comandos de desarrollo, calidad, tests y operaciones del proyecto.
# Todos los objetivos están autodocumentados: ejecuta `make help`.
#
# Variables sobreescribibles (make <objetivo> VAR=valor):
#   PHP=/ruta/a/php            Binario de PHP (por defecto: php)
#   COMPOSER=/ruta/a/composer  Binario de Composer (por defecto: composer)
#   S=<servicio>               Servicio para logs (database, redis, app, ...)
#   CMD="<comando>"            Comando para `make console`
#   SUITE=unit|integration|functional   Suite de PHPUnit para `make test`
#   FILTER=<filtro>            Filtro --filter de PHPUnit
#   PKG=<paquete>              Paquete(s) para `make update`
#   SHA=<commit-sha>           Commit SHA para `make deploy`
#   YES=1                      Omite las confirmaciones interactivas
# ============================================================================

.DEFAULT_GOAL := help
SHELL := /bin/bash

# ---- Herramientas -----------------------------------------------------------
PHP            ?= php
COMPOSER       ?= composer
CONSOLE        := $(PHP) bin/console
PHPUNIT        := $(PHP) vendor/bin/phpunit
PHPSTAN        := $(PHP) vendor/bin/phpstan
CS_FIXER       := $(PHP) vendor/bin/php-cs-fixer
DEPTRAC        := $(PHP) vendor/bin/deptrac

DOCKER_COMPOSE := sh scripts/run_hardened_tool.sh docker-compose
COMPOSE_DEV    := $(DOCKER_COMPOSE) --file compose.yaml
FARTURA_IMAGE  ?= fartura:local
COMPOSE_PROD   := FARTURA_IMAGE="$(FARTURA_IMAGE)" $(DOCKER_COMPOSE) --project-name fartura-prod --file compose.prod.yaml

# ---- Colores ----------------------------------------------------------------
BOLD   := \033[1m
RESET  := \033[0m
GREEN  := \033[32m
YELLOW := \033[33m
RED    := \033[31m

# ---- Confirmación interactiva (omitir con YES=1) ----------------------------
define ask_confirm
@if [ "$(YES)" != "1" ]; then \
	printf "$(YELLOW)⚠ %s [s/N]:$(RESET) " "$(1)"; \
	read -r ans; \
	case "$$ans" in s|S|y|Y) : ;; *) echo "Cancelado."; exit 1 ;; esac; \
fi
endef

# ---- Dependencias PHP (instalación automática cuando falta vendor) ----------
vendor/autoload.php: composer.json composer.lock
	$(COMPOSER) install --no-interaction --prefer-dist --no-progress
	@touch $@

##@ Ayuda

.PHONY: help
help: ## Muestra esta ayuda
	@awk ' \
		BEGIN { FS = ":.*## "; printf "\n$(BOLD)Fartura$(RESET) — plataforma profesional de recetas\n\nUso: make $(YELLOW)<objetivo>$(RESET) [VAR=valor]\n" } \
		/^##@/ { printf "\n$(BOLD)%s$(RESET)\n", substr($$0, 5); next } \
		/^[a-zA-Z][a-zA-Z0-9_-]*:.*## / { printf "  $(GREEN)%-20s$(RESET) %s\n", $$1, $$2 } \
	' $(MAKEFILE_LIST)
	@printf "\n$(BOLD)Ejemplos$(RESET)\n"
	@printf "  make setup                 Instalación completa del entorno de desarrollo\n"
	@printf "  make ci                    Replica el pipeline de CI en local\n"
	@printf "  make console CMD=\"debug:router\"\n"
	@printf "  make test SUITE=unit FILTER=SmokeTest\n"
	@printf "  make deploy SHA=<commit-sha>\n\n"

##@ Entorno e instalación

.PHONY: setup env install update outdated tools
setup: env install tools up db-wait db-create migrate ## Instalación completa del entorno de desarrollo
	@printf "$(GREEN)✔ Entorno listo.$(RESET) Ejecuta 'make test' para verificarlo.\n"

tools: ## Prepara Compose y el escáner verificados del proyecto
	sh scripts/install_hardened_tools.sh

env: ## Crea .env.local a partir de .env.example si no existe
	@test -f .env.local || { cp .env.example .env.local; printf "$(GREEN)✔ .env.local creado.$(RESET) Revisa sus valores.\n"; }

install: ## Instala las dependencias de Composer
	$(COMPOSER) install --no-interaction --prefer-dist --no-progress

update: ## Actualiza dependencias (make update PKG="symfony/*")
	$(COMPOSER) update $(PKG) --with-all-dependencies --no-interaction

outdated: ## Lista las dependencias directas desactualizadas
	$(COMPOSER) outdated --direct

##@ Docker (desarrollo)

.PHONY: up down restart ps logs clean db-wait
up: tools ## Levanta PostgreSQL y Redis en segundo plano
	$(COMPOSE_DEV) build --pull database redis
	sh scripts/scan_hardened_images.sh postgres redis
	$(COMPOSE_DEV) up -d --no-build --pull never --wait

down: ## Detiene los servicios de desarrollo
	$(COMPOSE_DEV) down

restart: down up ## Reinicia los servicios de desarrollo

ps: ## Muestra el estado de los servicios de desarrollo
	$(COMPOSE_DEV) ps

logs: ## Logs en vivo de un servicio: make logs S=database
	$(COMPOSE_DEV) logs --follow $(S)

db-wait: ## Espera a que PostgreSQL acepte conexiones (máx. 30 s)
	@for i in $$(seq 1 30); do \
		if $(COMPOSE_DEV) exec -T database pg_isready -U fartura -d fartura >/dev/null 2>&1; then \
			printf "$(GREEN)✔ PostgreSQL listo.$(RESET)\n"; exit 0; \
		fi; \
		sleep 1; \
	done; \
	printf "$(RED)PostgreSQL no responde tras 30 s.$(RESET)\n"; exit 1

clean: ## Detiene los servicios y elimina los volúmenes de datos
	$(call ask_confirm,Se eliminarán los volúmenes de PostgreSQL y Redis de desarrollo.)
	$(COMPOSE_DEV) down --volumes --remove-orphans

##@ Base de datos

.PHONY: db-create db-drop db-reset migrate migration-diff migrations-list schema-validate db-shell
db-create: vendor/autoload.php ## Crea la base de datos si no existe
	$(CONSOLE) doctrine:database:create --if-not-exists

db-drop: vendor/autoload.php ## Elimina la base de datos
	$(CONSOLE) doctrine:database:drop --force --if-exists

db-reset: vendor/autoload.php ## Recrea la base de datos y ejecuta las migraciones
	$(call ask_confirm,Se eliminará y recreará la base de datos de desarrollo.)
	$(CONSOLE) doctrine:database:drop --force --if-exists
	$(CONSOLE) doctrine:database:create
	$(CONSOLE) doctrine:migrations:migrate --no-interaction

migrate: vendor/autoload.php ## Ejecuta las migraciones pendientes
	$(CONSOLE) doctrine:migrations:migrate --no-interaction

migration-diff: vendor/autoload.php ## Genera una migración a partir del mapping actual
	$(CONSOLE) doctrine:migrations:diff

migrations-list: vendor/autoload.php ## Lista las migraciones y su estado
	$(CONSOLE) doctrine:migrations:list

schema-validate: vendor/autoload.php ## Valida el mapping de Doctrine
	$(CONSOLE) doctrine:schema:validate --skip-sync

db-shell: ## Abre psql en el contenedor de PostgreSQL
	$(COMPOSE_DEV) exec database psql -U fartura -d fartura

##@ Symfony y consola

.PHONY: console about cache-clear router
console: vendor/autoload.php ## Ejecuta bin/console: make console CMD="debug:router"
	$(CONSOLE) $(CMD)

about: vendor/autoload.php ## Muestra información del entorno Symfony
	$(CONSOLE) about

cache-clear: vendor/autoload.php ## Limpia la caché (APP_ENV=prod make cache-clear para prod)
	$(CONSOLE) cache:clear

router: vendor/autoload.php ## Lista las rutas registradas
	$(CONSOLE) debug:router

##@ Messenger y Redis

.PHONY: worker messenger-failed messenger-retry redis-cli
worker: vendor/autoload.php ## Consumidor Messenger (async) con keepalive
	$(CONSOLE) messenger:consume async --keepalive --time-limit=3600 --memory-limit=256M

messenger-failed: vendor/autoload.php ## Lista los mensajes fallidos del transporte
	$(CONSOLE) messenger:failed:show

messenger-retry: vendor/autoload.php ## Reencola los mensajes fallidos
	$(CONSOLE) messenger:failed:retry

redis-cli: ## Abre redis-cli en el contenedor de Redis
	$(COMPOSE_DEV) exec redis redis-cli

##@ Tests

.PHONY: test test-unit test-integration test-functional test-coverage
test: vendor/autoload.php ## Ejecuta PHPUnit (SUITE=..., FILTER=...)
	$(PHPUNIT) $(if $(SUITE),--testsuite $(SUITE)) $(if $(FILTER),--filter $(FILTER))

test-unit: vendor/autoload.php ## Tests unitarios de dominio
	$(PHPUNIT) --testsuite unit

test-integration: vendor/autoload.php ## Tests de integración (requiere make up y migrate)
	$(PHPUNIT) --testsuite integration

test-functional: vendor/autoload.php ## Tests funcionales HTTP (requiere make up y migrate)
	$(PHPUNIT) --testsuite functional

test-coverage: vendor/autoload.php ## Cobertura HTML en var/coverage (requiere Xdebug o PCOV)
	XDEBUG_MODE=coverage $(PHPUNIT) --coverage-html var/coverage

##@ Calidad y análisis estático

.PHONY: qa validate-composer audit lint lint-yaml lint-twig lint-container cs cs-fix stan deptrac legacy-guard
qa: validate-composer audit lint cs stan deptrac legacy-guard ## Ejecuta todos los checks de calidad (sin tests)
	@printf "$(GREEN)✔ Quality gate superado.$(RESET)\n"

validate-composer: ## Valida composer.json y composer.lock
	$(COMPOSER) validate --strict --no-check-publish

audit: ## Audita vulnerabilidades conocidas en dependencias
	$(COMPOSER) audit --no-interaction

lint: lint-yaml lint-twig lint-container ## Lint de YAML, Twig y contenedor de servicios

lint-yaml: vendor/autoload.php ## Lint de los YAML de config/
	$(CONSOLE) lint:yaml config

lint-twig: vendor/autoload.php ## Lint de las plantillas Twig
	$(CONSOLE) lint:twig templates

lint-container: vendor/autoload.php ## Lint del contenedor de servicios
	$(CONSOLE) lint:container

cs: vendor/autoload.php ## PHP-CS-Fixer en modo dry-run
	$(CS_FIXER) fix --dry-run --diff

cs-fix: vendor/autoload.php ## Aplica PHP-CS-Fixer al código
	$(CS_FIXER) fix

stan: vendor/autoload.php ## PHPStan (nivel 8 general, nivel 10 progresivo)
	$(PHPSTAN) analyse --no-progress
	$(PHPSTAN) analyse --configuration=phpstan-strict.neon --no-progress

deptrac: vendor/autoload.php ## Verifica las reglas de arquitectura (Deptrac)
	$(DEPTRAC) analyse --config-file=deptrac.yaml
	$(DEPTRAC) analyse --config-file=deptrac-domain.yaml

legacy-guard: ## Detecta referencias legacy prohibidas en el código
	@if grep -RniE 'FIRMS|PostGIS|lumes_galicia|CitizenReport|FireDetection' src config templates composer.json 2>/dev/null; then \
		printf "$(RED)Referencias legacy de Lumes Galicia detectadas en runtime/configuración.$(RESET)\n"; \
		exit 1; \
	fi

##@ Producción y despliegue

.PHONY: prod-build prod-up prod-down prod-ps prod-logs deploy rollback
prod-build: tools ## Construye las imágenes del stack de producción
	$(COMPOSE_PROD) build --pull app web database redis
	docker pull amazon/aws-cli:2.44.9@sha256:3bf049eeb7a834034d466c5b3ccd7e7bd77a59ccbb6b47d1ddae058296bd01f1

prod-up: prod-build ## Levanta el stack de producción en local (proyecto fartura-prod)
	APP_IMAGE="$(FARTURA_IMAGE)" sh scripts/scan_hardened_images.sh app caddy postgres redis aws
	$(COMPOSE_PROD) up -d --no-build --pull never --wait

prod-down: ## Detiene el stack de producción
	$(COMPOSE_PROD) down

prod-ps: ## Estado del stack de producción
	$(COMPOSE_PROD) ps

prod-logs: ## Logs de producción en vivo: make prod-logs S=app
	$(COMPOSE_PROD) logs --follow $(S)

deploy: ## Despliega un release en el VPS: make deploy SHA=<commit-sha>
	@test -n "$(SHA)" || { printf "$(RED)Falta SHA.$(RESET) Uso: make deploy SHA=<commit-sha>\n"; exit 2; }
	sh ops/deploy.sh "$(SHA)"

rollback: ## Rollback de aplicación al release anterior (no revierte el schema)
	$(call ask_confirm,Se restaurará el release anterior en producción.)
	sh ops/rollback.sh

##@ CI local

.PHONY: ci
ci: up db-wait validate-composer audit lint migrate schema-validate legacy-guard cs stan test deptrac ## Replica el pipeline de CI en local (requiere Docker)
	@printf "$(GREEN)✔ Pipeline local completado.$(RESET)\n"
