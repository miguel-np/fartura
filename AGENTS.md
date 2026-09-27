# AGENTS.md — Fartura

## Propósito

Fartura es una plataforma profesional de recetas. Estas reglas son obligatorias para agentes y automatizaciones.

## Regla principal

Inspeccionar antes de modificar. Revisar arquitectura, dependencias, issues y contratos antes de cambios funcionales.

## Idioma

- Documentación y textos de usuario: español.
- Gallego preparado mediante Symfony Translation.
- Código, clases, métodos y variables: inglés.

## Arquitectura

Monolito modular Symfony.

Capas:
- Domain
- Application
- Infrastructure
- UI

Reglas:
- Domain no depende de Symfony, Doctrine ni infraestructura.
- Application orquesta casos de uso.
- Infrastructure implementa adaptadores y persistencia.
- UI expone HTTP, CLI y Messenger.
- Shared debe ser pequeño.
- Las entidades Doctrine no son contratos API.
- Usar DTOs, Commands, Queries y Responses cuando proceda.
- Deptrac protege las dependencias.

## PHP / Symfony

- PHP 8.3+.
- Symfony 7.4 LTS.
- declare(strict_types=1).
- Doctrine ORM con atributos.
- Inyección por constructor.
- Sin service locator.
- Controllers delgados.
- Symfony Validator y Security/Voters.
- UUID/ULID para identificadores públicos.

## Dominio de recetas

Las recetas son estructuradas: ingrediente, cantidad, unidad, preparación, posición y opcionalidad.

Las recetas publicadas son versionables. Los cambios de slug publicado mantienen redirecciones.

## Seguridad

Nunca:
- commitear secretos;
- desactivar controles para pasar CI;
- confiar en permisos del frontend;
- publicar originales sin control;
- registrar contraseñas, tokens o cookies.

## Runtime

- Production runtime must not use local filesystem state for sessions, cache, queues or business media.
- Shared HTTP state uses Redis with native PHP session locking enabled.
- MVP asynchronous messages use PostgreSQL Doctrine Messenger with retries and a failure transport; workers run as a separate process.
- The production VPS exposes only Caddy on ports 80/443; PostgreSQL and Redis stay on the internal Docker network.
- Production releases are immutable commit SHAs and must pass readiness/smoke checks before the release is considered successful.
- Application rollback must never assume that PostgreSQL schema can be rolled back automatically.

## Testing

Unit para dominio; Integration para persistencia, Messenger, Redis y adaptadores; Functional para HTTP, auth y flujos críticos.

## Git / PR

Usar Conventional Commits. No hacer commits funcionales directamente sobre main.

Toda PR funcional debe estar asociada a una Issue y documentarlo mediante Closes/Fixes #N.

## Definition of Done

Implementación, tests, PHPStan, PHP-CS-Fixer, Deptrac cuando aplique, lint, migraciones cuando proceda, revisión de seguridad, documentación y CI verde.

## Uso de agentes

1. Inspeccionar antes de modificar.
2. Cambios pequeños y reversibles.
3. Reutilizar abstracciones.
4. No duplicar servicios/repositorios/DTOs/utilidades.
5. No cambiar contratos sin documentar impacto.
6. No esconder errores ni borrar tests.
7. No degradar seguridad o análisis estático.
8. Ejecutar validaciones afectadas.
9. Registrar problemas fuera de alcance como Issues.
10. No inventar APIs, paquetes, configuraciones o resultados no verificados.
