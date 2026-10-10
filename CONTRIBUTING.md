# Contribuir a Fartura

## Flujo de trabajo

1. Crear o localizar una Issue que describa el cambio.
2. Actualizar main local y crear una rama de trabajo con un nombre descriptivo.
3. Mantener el alcance acotado y evitar cambios funcionales no relacionados.
4. Implementar y actualizar tests y documentación afectados.
5. Ejecutar el quality gate local.
6. Abrir una PR que vincule la Issue con Closes #N o Fixes #N.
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

La descripción debe enlazar la Issue relacionada:

    Closes #123

La plantilla de PR del repositorio sirve como lista de comprobación mínima.

## Quality gate

El comando recomendado para validar una contribución es:

    make ci

Cuando un cambio solo afecta documentación o configuración no ejecutable, deben ejecutarse al menos los checks que puedan verse afectados y validarse los enlaces, rutas y ejemplos modificados.

## Recuperación de imágenes

La generación de variantes se ejecuta en el transporte asíncrono de Messenger. Si una carga permanece pendiente porque no se pudo publicar su mensaje, el comando siguiente reclama y reencola cargas pendientes cuyo último intento supera el umbral indicado:

    php bin/console media:recover-pending --older-than=15 --limit=100

El comando limita cada ejecución a 500 elementos como máximo y actualiza la marca temporal al reclamar cada carga para evitar reencolarla en ejecuciones consecutivas. Repite la ejecución tras resolver un fallo de transporte. Para mensajes que ya terminaron en el transporte de fallos, inspecciona primero el motivo y utiliza los comandos de Messenger:

    php bin/console messenger:failed:show
    php bin/console messenger:failed:retry

No elimines el registro ni el original manualmente para resolver un procesamiento atascado: la generación usa rutas deterministas y puede reintentarse sin crear variantes con nombres nuevos.

## Main

La rama main está protegida:

- los cambios entran mediante pull request;
- el check requerido es quality;
- no se permiten force-push ni borrado de main;
- la protección también se aplica a administradores según la política vigente del repositorio.

Las aprobaciones de revisores y Code Owners no son requisitos globales actualmente. Si cambia el modelo de mantenimiento, esta política debe revisarse.

## Seguridad

No publiques vulnerabilidades explotables en Issues. Sigue [.github/SECURITY.md](.github/SECURITY.md).

## Cambios de documentación

Si un cambio modifica comportamiento, contratos, comandos, variables de entorno, despliegues o políticas, la documentación correspondiente debe actualizarse en la misma PR.
