# Contribuir a Fartura

## Régimen de contribución

Fartura mantiene su código propio bajo el [aviso propietario](LICENSE). Las contribuciones deben respetar los derechos de terceros: aporta únicamente material del que tengas autorización suficiente, identifica componentes externos y conserva sus avisos. La entrega de una PR no convierte el proyecto en código abierto ni implica por sí sola una cesión general de derechos; cuando sea necesario, acuerda de forma expresa las condiciones de incorporación con los mantenedores.

## Flujo de trabajo

1. Localizar la incidencia relacionada. Para cambios funcionales, crea una si aún no existe.
2. Actualizar main local y crear una rama de trabajo con un nombre descriptivo.
3. Mantener el alcance acotado y evitar cambios funcionales no relacionados.
4. Implementar y actualizar tests y documentación afectados.
5. Ejecutar los controles locales que correspondan al cambio.
6. Abrir una PR con la [plantilla del repositorio](.github/PULL_REQUEST_TEMPLATE.md) y vincular la incidencia cuando corresponda.
7. Esperar a que el check obligatorio quality termine en verde antes de fusionar.

Convenciones de ramas recomendadas:

- feat/<tema>
- fix/<tema>
- docs/<tema>
- refactor/<tema>
- chore/<tema>
- security/<tema>

## Commits

Usar Conventional Commits. Ejemplo:

    feat(recipe): add structured recipe aggregate

Los commits deben describir una única intención. No incluir secretos, datos personales ni artefactos generados innecesarios.

## Pull requests

Toda PR debe explicar, como mínimo:

- problema y contexto;
- solución implementada;
- alcance e impacto;
- migraciones o cambios de configuración;
- riesgos de seguridad y privacidad;
- tests ejecutados;
- impacto en SEO, accesibilidad o rendimiento cuando proceda;
- documentación actualizada.

Cuando la PR resuelve una incidencia, vincúlala con una palabra clave de cierre:

    Closes #123

La plantilla de PR del repositorio sirve como lista de comprobación mínima.

## Verificación

Consulta [calidad y pruebas](docs/quality.md) para ejecutar los controles de PHP y de navegador. En cambios de documentación, verifica los enlaces, las rutas y los ejemplos modificados. Antes de fusionar, comprueba el resultado de `quality` en la PR. Las reglas de integración se describen en la [guía de CI/CD](docs/ci-cd.md).

## Seguridad

No publiques vulnerabilidades explotables en Issues. Sigue [.github/SECURITY.md](.github/SECURITY.md).

## Cambios de documentación

Si un cambio modifica comportamiento, contratos, comandos, variables de entorno o políticas, la documentación correspondiente debe actualizarse en la misma PR.
