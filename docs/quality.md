# Calidad

## Controles locales

Ejecuta `make ci` desde la raíz para validar Composer y sus dependencias, migrar la base de datos local, comprobar el mapeo Doctrine, ejecutar los linters de Symfony, PHP-CS-Fixer, PHPStan, PHPUnit y Deptrac. `make qa` ejecuta los controles estáticos sin PHPUnit ni migraciones.

Para cambios frontend, instala las herramientas fijadas con `npm ci` y ejecuta `npm run lint:js`, `npm run lint:css`, `npm run check:css-contracts`, `npm run test:ci-contracts` y las [pruebas de navegador](frontend-testing.md) correspondientes. El modo CI rechaza suites vacías, omisiones, avisos y resultados inestables. El [flujo de GitHub Actions](ci-cd.md) incluye controles adicionales para navegador, restauración y la imagen de producción.

## Análisis estático progresivo

`composer stan` y `make stan` ejecutan PHPStan nivel 8 en todo `src/` y nivel 10 en los ámbitos de [phpstan-strict.neon](../phpstan-strict.neon), incluidos Kernel, Discovery, Media, Privacy, Search, User, los contratos de lectura de Recetas y Comunidad, los adaptadores de Comunidad y portadas públicas, las fronteras compartidas de seguridad, sesiones y decodificación y los módulos reservados todavía vacíos. Los demás módulos conservan la puerta global y se incorporarán al nivel 10 cuando sus contratos estén resueltos, sin baselines nuevos ni supresiones de errores.

## Criterios de integración

- Mantener todos los controles obligatorios y el nivel de calidad existente; una corrección no se integra desactivando un control, reduciendo un umbral ni ocultando un fallo.
- Los cambios de comportamiento llevan una verificación de regresión relevante: caso habitual, errores, permisos y estados límite según el riesgo. Para frontend, incluir navegación por teclado, accesibilidad y diseño responsive cuando afecte a la experiencia.
- Las consultas y las integraciones respetan los límites de módulos, la integridad de datos y la política de privacidad. Los cambios de dependencias deben contar con verificación de compatibilidad y seguridad.
- Mantener la documentación alineada con el contrato real y los resultados de producción verificados. El CI de la PR debe estar en verde antes de integrarla.

## Suites PHP

| Suite | Cobertura |
| --- | --- |
| `unit` | Invariantes de dominio y lógica aislada. |
| `integration` | Persistencia, Messenger, Redis y adaptadores. |
| `functional` | HTTP, autenticación, autorización y flujos críticos. |

Las restricciones críticas de recetas y comunidad se prueban contra PostgreSQL. Revisa las migraciones desde una base limpia y desde el esquema anterior cuando el cambio pueda afectar datos existentes. Usa una base aislada para escribir datos de prueba.

En una PR de documentación, comprueba los enlaces, los comandos y las afirmaciones que cambien, y registra las comprobaciones realizadas en la descripción.
