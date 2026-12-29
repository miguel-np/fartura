# Matriz de revisión visual

Usa esta matriz para decidir qué superficies, estados y anchos deben revisarse en una entrega. Los anchos de referencia son 320, 375, 768, 1280 y 1440 CSS px. Los casos automatizados de administración y 2FA usan 320, 768 y 1440 CSS px.

## Superficies

| Superficie | Rol | Estados que conviene revisar | Cobertura automatizada |
| --- | --- | --- | --- |
| Portada | Anónimo o autenticado | Normal, imágenes ausentes, listas vacías, carga y error de red | Capturas, estructura y desbordamiento en `surface-quality.spec.js` y `visual-regression.spec.js`. |
| Búsqueda | Anónimo o autenticado | Consulta vacía, resultados, cero resultados y estados del autocompletado | Capturas de consulta vacía y sin resultados. |
| Ficha de receta | Anónimo o autenticado | Con y sin portada, texto largo, pasos extensos y estado de las acciones | Capturas de una receta publicada si hay datos de prueba. |
| Favoritos y colecciones | Usuario autenticado | Vacío, resultados, filtro sin coincidencias, guardar y quitar | Capturas y geometría con una sesión de prueba. |
| Perfil y cuenta | Anónimo o autenticado | Acceso incorrecto, formularios inválidos, recuperación, sesiones y 2FA | Capturas de autenticación, perfil y seguridad con los datos correspondientes. |
| Editorial | Usuario verificado (propias), editor (catálogo) | Listado, filtros, alta, edición, traducción y validación | Capturas de listado y alta. Los recorridos y pruebas funcionales también comprueban edición, publicación y límites de autoría; la edición de traducciones se comprueba por separado. |
| Administración | Admin | Colas vacías y llenas, filtros, tablas anchas, éxito y fallo de moderación | Capturas de administración y 2FA con una cuenta de prueba y códigos de recuperación. |
| Navegación e idioma | Todos | Foco, ruta equivalente, retorno seguro y estado activo | `navigation-language.spec.js` verifica la navegación y el cambio de idioma. |
| Opiniones | Anónimo, autor o moderador | Vacío, contenido largo, datos inválidos, moderación y denuncia | Pruebas funcionales y recorridos de navegador. |
| Imágenes | Editor o admin | Ausente, pendiente, procesando, disponible y fallida | La validación del almacenamiento requiere el [procedimiento operativo de imágenes](media-production-validation.md). |

## Revisión por captura

Registra la URL, el rol, el SHA, el navegador, el ancho de pantalla y la fecha. Revisa:

- Jerarquía, alineación, tipografía y consistencia.
- Contraste, foco, nombres accesibles, orden de teclado y área táctil.
- Desbordamiento horizontal, texto cortado, superposiciones y zoom.
- Imágenes ausentes o rotas, espacio reservado y saltos de composición.
- Estados de espera, error, éxito y vacío con textos localizados.
- Movimiento con la preferencia normal y con `prefers-reduced-motion: reduce`.

Conserva las capturas y sus comprobaciones geométricas siguiendo el [procedimiento de auditoría UX/UI](ux-audit-runbook.md). Playwright adjunta los artefactos para revisión manual. Registra el alcance revisado, las pruebas omitidas y los defectos con sus pasos y evidencia.
