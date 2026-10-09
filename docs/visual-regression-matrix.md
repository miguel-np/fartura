# Matriz de regresión visual — Fartura

## Propósito y estado

Esta matriz define una línea base reproducible para inspeccionar la experiencia visual y el comportamiento responsive. Distingue entre cobertura automatizada, inspección manual y evidencia realmente producida. **Las filas marcadas como pendientes no se consideran verificadas por la existencia de CSS compartido ni por haber añadido un test.**

- Viewports de referencia: 320, 375, 768, 1280 y 1440 CSS px.
- Entornos: Chromium automatizado para checks geométricos; revisión manual con teclado y tecnologías de asistencia antes de aprobar cambios visuales.
- Evidencia automatizada: capturas emitidas por `tests/E2E/visual-regression.spec.js` como artefactos del test. Estas capturas no se comparan por píxel con una baseline versionada.
- Baseline visual aprobada y capturas antes/después: **pendiente de ejecutar y revisar**.

## Matriz de superficies

| Superficie | Rol | Estados mínimos | Viewports | Cobertura de este PR | Evidencia/estado |
|---|---|---|---|---|---|
| Home | Anónimo / autenticado | normal, imágenes ausentes, listas vacías, carga y error de red | 320, 375, 768, 1280, 1440 | captura + overflow automatizados en Home normal | Implementado; pendiente de ejecución y revisión visual |
| Búsqueda | Anónimo / autenticado | vacía, resultados, cero resultados, autocomplete cargando/vacío/error | todos | captura + overflow para query vacía y sin coincidencias | Implementado; pendiente de ejecución y revisión visual |
| Ficha de receta | Anónimo / autenticado | con/sin portada, texto largo, pasos extensos, feedback de acción | todos | revisión manual definida; no se automatiza en este PR | Pendiente |
| Favoritos y colecciones | Autenticado | vacío, con resultados, filtro sin coincidencias, quitar/guardar | todos | cubierta por pruebas de flujo específicas | Pendiente de ejecución |
| Perfil y cuenta | Anónimo / autenticado | login incorrecto, formularios inválidos, recuperación, 2FA, privacidad | todos | revisión manual por rol | Pendiente |
| Editorial | Editor | listado/filtros, crear/editar/traducir, muchos ingredientes/pasos, validación | todos | reutiliza E2E existente; requiere ejecución | Pendiente de ejecución |
| Backoffice | Admin | colas vacías/llenas, filtros, tablas anchas, fallo/éxito de moderación | todos | revisión por rol; no simulada como anónimo | Pendiente |
| Navegación e idioma | Todos | foco, ruta equivalente, fallback, estado activo móvil y desktop | 320, 375, 768, 1280 | prueba E2E independiente en PR #216 | Pendiente de ejecución |
| Opiniones | Anónimo / autor / moderador | vacío, contenido largo, cuerpo inválido, moderación y denuncia | todos | pruebas funcionales y E2E existentes/ampliadas | Pendiente de ejecución |
| Media | Editor / admin | ausente, pendiente, procesando, disponible y fallido | todos | la UI se valida en su flujo; storage real requiere runbook #92 | Pendiente |

## Checklist de revisión por captura

Para cada superficie/estado/viewport, registrar URL exacta, rol de prueba, commit SHA, navegador, fecha y captura original. Revisar:

- jerarquía de contenido, alineación, espaciado, densidad, escala tipográfica y consistencia entre superficies;
- contraste de texto/controles, foco visible, nombres accesibles, orden de teclado y área táctil;
- overflow horizontal, texto cortado, controles superpuestos, tablas extensas, menús y diálogos;
- imagen cargada/ausente/error, ratio reservado y saltos de layout (CLS);
- estados vacío, carga, éxito y error; acciones recuperables y mensajes localizados;
- movimiento con preferencia normal y `prefers-reduced-motion: reduce`;
- titulares largos, sin imagen, descripciones extensas, grandes listas y zoom.

Cada defecto debe registrarse con severidad, ruta, rol, estado, viewport, pasos reproducibles, evidencia y issue de seguimiento. No aceptar capturas solo en escritorio ni usar snapshots de DOM como sustituto de revisión visual.

## Uso

Ejecutar la suite de Playwright existente y conservar los artefactos con el informe del run. Comparar manualmente con la baseline aprobada y añadir regresión automática solo después de revisar estabilidad de la superficie. No actualizar una baseline para hacer desaparecer un defecto sin una decisión explícita.
