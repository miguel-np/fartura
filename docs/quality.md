# Calidad

## Controles locales

Ejecuta `make ci` desde la raíz para validar Composer y sus dependencias, migrar la base de datos local, comprobar el mapeo Doctrine, ejecutar los linters de Symfony, PHP-CS-Fixer, PHPStan, PHPUnit y Deptrac. `make qa` ejecuta los controles estáticos sin PHPUnit ni migraciones.

Para cambios frontend, instala las herramientas fijadas con `npm ci` y ejecuta `npm run lint:js`, `npm run lint:css`, `npm run check:css-contracts`, `npm run test:ci-contracts` y las [pruebas de navegador](frontend-testing.md) correspondientes. El modo CI rechaza suites vacías, omisiones, avisos y resultados inestables. El [flujo de GitHub Actions](ci-cd.md) incluye controles adicionales para navegador, restauración y la imagen de producción.

## Suites PHP

| Suite | Cobertura |
| --- | --- |
| `unit` | Invariantes de dominio y lógica aislada. |
| `integration` | Persistencia, Messenger, Redis y adaptadores. |
| `functional` | HTTP, autenticación, autorización y flujos críticos. |

Las restricciones críticas de recetas y comunidad se prueban contra PostgreSQL. Revisa las migraciones desde una base limpia y desde el esquema anterior cuando el cambio pueda afectar datos existentes. Usa una base aislada para escribir datos de prueba.

En una PR de documentación, comprueba los enlaces, los comandos y las afirmaciones que cambien, y registra las comprobaciones realizadas en la descripción.
