# AGENTS.md — Fartura

## Propósito

Fartura es una plataforma profesional de recetas. Estas reglas son obligatorias para agentes y automatizaciones que modifiquen el repositorio.

## Regla principal

Inspeccionar antes de modificar. Revisar arquitectura, dependencias, código relacionado, issues/PRs relevantes y contratos antes de realizar cambios funcionales o de infraestructura.

## Idioma y documentación

- Código, clases, métodos, variables y nombres técnicos: inglés.
- Documentación operativa, gobernanza y textos de producto: español.
- Un documento debe mantener un idioma consistente. Los contratos técnicos establecidos en inglés pueden conservarlo cuando resulte más claro para sus consumidores.
- No mezclar idiomas en un mismo documento sin una razón técnica o de producto.
- Las traducciones de producto se gestionan con Symfony Translation.
- La documentación debe reflejar el estado real del repositorio; si código y documentación divergen, corrige ambos en el mismo cambio cuando sea posible.
- Las referencias a Issues/PRs son útiles para trazabilidad histórica, pero las guías normativas no deben describir como pendientes tareas ya cerradas.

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

- PHP 8.5.14.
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

## Entorno de producción

- Mantener sesiones, caché, colas y medios fuera del sistema de archivos local de los procesos de aplicación.
- Compartir el estado HTTP en Redis y mantener el bloqueo nativo de sesiones de PHP.
- Ejecutar Messenger en un proceso separado con transporte Doctrine sobre PostgreSQL, reintentos y cola de fallos.
- Publicar únicamente Caddy en los puertos 80/443 de la aplicación. Mantener PostgreSQL y Redis en la red interna de Docker.
- Identificar cada release con un SHA inmutable y validar readiness y las comprobaciones de arranque antes de darla por desplegada.
- Comprobar la compatibilidad con el esquema PostgreSQL antes de revertir una release de aplicación.

## Pruebas

Pruebas unitarias para el dominio. Pruebas de integración para persistencia, Messenger, Redis y adaptadores. Pruebas funcionales para HTTP, autenticación y flujos críticos.

## Git / PR

- Usar Conventional Commits.
- No hacer commits funcionales directamente sobre main.
- Crear una rama de trabajo desde main.
- Toda PR funcional debe estar asociada a una Issue y usar Closes #N o Fixes #N cuando resuelva una Issue.
- La plantilla de PR es obligatoria salvo que el cambio sea puramente administrativo y GitHub no la permita aplicar.
- No ocultar fallos ni borrar tests para hacer pasar CI.

## Documentación

Cuando un cambio altera comportamiento, contratos, operaciones, seguridad, UX o comandos de desarrollo:
1. identificar la documentación afectada;
2. actualizar rutas, nombres de variables, comandos y ejemplos;
3. revisar enlaces relativos;
4. eliminar referencias a trabajos ya cerrados;
5. añadir documentación si el comportamiento es nuevo.

Los ejemplos deben ser ejecutables o marcarse explícitamente como pseudocódigo. Nunca inventar comandos, variables, endpoints o resultados no verificados.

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
