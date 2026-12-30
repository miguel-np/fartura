# Matriz de revisión visual

Usa esta matriz para decidir qué superficies, estados y anchos deben revisarse en una entrega. Los anchos de referencia son 320, 375, 768, 1280 y 1440 CSS px. Los casos automatizados de administración y 2FA usan 320, 768 y 1440 CSS px.

## Superficies

| Superficie | Rol | Estados que conviene revisar | Cobertura automatizada |
| --- | --- | --- | --- |
| Portada | Anónimo o autenticado | Normal, imágenes ausentes, listas vacías, carga y error de red | Capturas, estructura y desbordamiento en `surface-quality.spec.js` y `visual-regression.spec.js`. |
| Búsqueda | Anónimo o autenticado | Consulta vacía, resultados, cero resultados y estados del autocompletado | Capturas de consulta vacía, resultados y sin resultados; variantes gallegas. |
| Ficha de receta | Anónimo o autenticado | Con y sin portada, texto largo, pasos extensos y estado de las acciones | Capturas de una receta publicada si hay datos de prueba. |
| Favoritos y colecciones | Usuario autenticado | Vacío, resultados, filtro sin coincidencias, guardar y quitar | Capturas y geometría con una sesión de prueba, incluido el detalle de una colección creada desde el formulario. |
| Perfil y cuenta | Anónimo o autenticado | Acceso incorrecto, formularios inválidos, recuperación, sesiones y 2FA | Capturas de autenticación, perfil, opiniones propias, privacidad, seguridad y configuración 2FA (QR, secreto y URI enmascarados; decodificación local y activación verificada). |
| Editorial | Único autor designado (propias) | Listado, filtros, alta, edición, traducción y validación | Capturas de listado, alta, edición y formulario de traducción; perfil público del autor a partir de una receta del fixture. Los recorridos y pruebas funcionales también comprueban publicación y límites de autoría. |
| Administración | Admin | Colas vacías y llenas, filtros, tablas anchas, éxito y fallo de moderación | Capturas del panel, colas de opiniones y denuncias y verificación 2FA con cuenta aislada. |
| Errores HTTP | Anónimo | 404 y token inválido/expirado (410) | Capturas y geometría con el estado HTTP esperado. |
| Navegación e idioma | Todos | Foco, ruta equivalente, retorno seguro y estado activo | `navigation-language.spec.js` verifica la navegación y el cambio de idioma. |
| Opiniones | Anónimo, autor o moderador | Vacío, contenido largo, datos inválidos, moderación y denuncia | Pruebas funcionales y recorridos de navegador. |
| Imágenes | Único autor designado | Ausente, pendiente, procesando, disponible y fallida | La validación del almacenamiento requiere el [procedimiento operativo de imágenes](media-production-validation.md). |

## Revisión por captura

Registra la URL, el rol, el SHA, el navegador, el ancho de pantalla y la fecha. Revisa:

- Jerarquía, alineación, tipografía y consistencia.
- Contraste, foco, nombres accesibles, orden de teclado y área táctil.
- Desbordamiento horizontal, texto cortado, superposiciones y zoom.
- Imágenes ausentes o rotas, espacio reservado y saltos de composición.
- Estados de espera, error, éxito y vacío con textos localizados.
- Movimiento con la preferencia normal y con `prefers-reduced-motion: reduce`.

Conserva las capturas y sus comprobaciones geométricas siguiendo el [procedimiento de auditoría UX/UI](ux-audit-runbook.md). Playwright adjunta los artefactos para revisión manual. Registra el alcance revisado, las pruebas omitidas y los defectos con sus pasos y evidencia.
