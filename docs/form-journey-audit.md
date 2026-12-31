# Matriz de auditoría de formularios y recorridos

Punto de partida: `v1.0.0` (`bce41f92c19505aafbc75dae2a29f3dc6b0dadff`). Inventario estático: 43 plantillas Twig, 30 plantillas de página que extienden una base y 42 elementos `<form>` en 25 plantillas. El recuento incluye formularios repetidos en componentes, operaciones GET y ramas condicionales; no equivale a 42 flujos distintos. La auditoría transversal se sigue en #187.

## Matriz de revisión

Cada fila identifica la pantalla, la acción principal y cómo se verifica. **Navegador** significa que existe un recorrido Playwright con fixture aislado; **superficie** significa captura y geometría (no una prueba de todos los controles); **funcional** significa HTTP/servicios con PostgreSQL y Redis de prueba. Consultar el resultado del SHA auditado antes de marcar una fila como superada.

| Pantalla / estado | Propósito y criterio de recuperación | Evidencia automatizada | Pendiente o límite |
| --- | --- | --- | --- |
| Inicio | Descubrir recetas y buscar sin obligación de iniciar sesión | Navegador: catálogo, búsqueda, navegación; superficie ES/GL | Comprensión con usuarios, contraste exhaustivo |
| Explorar (sin consulta) | Mostrar catálogo y permitir abrir una receta directamente | Navegador: acceso y retorno a catálogo; superficie ES/GL | Datos reales y volumen representativo |
| Explorar (resultados) | Conservar consulta, idioma, sugerencias y retorno | Navegador: autocompletado, teclado, consulta y favorito persistido | Red lenta y lector de pantalla |
| Explorar (sin resultados) | Explicar que no hay coincidencias y permitir reformular | Navegador y superficie | Comprensión con usuarios |
| Ficha de receta | Mostrar ingredientes, pasos, tiempos, autor y estado público; conservar retorno | Navegador: detalle, modo cocina, favoritos, titularidad; superficie y portada sintética | Compartir en dispositivos reales, red, lector de pantalla |
| Opiniones, valoraciones y denuncias en ficha | Valorar por separado, enviar, modificar, eliminar, denunciar o reintentar sin perder el contexto; respetar opiniones cerradas | Navegador: opinión inválida/válida, estado efectivo, duplicados, feedback contextual sin JS; funcional: permisos y CSRF | Texto largo y concurrencia con interacción humana |
| Perfil público del autor | Acceder a las recetas públicas del autor, sin exponer borradores | Superficie; funcional: visibilidad y localización | Lector de pantalla y catálogo representativo |
| Acceso | Entrar; explicar credenciales incorrectas sin filtrar cuentas; retornar al destino original | Navegador ES/GL, teclado, sin JS y navegación personal; funcional: retorno tras 2FA | Pruebas con lector de pantalla |
| Registro | Crear cuenta, identificar campo inválido y conservar únicamente datos no secretos | Navegador ES/GL: errores, valores, salida a explorar y enlace de buzón privado de test; funcional: creación | Entrega a proveedor real (staging) |
| Aviso de correo y correo verificado | Explicar siguiente paso, reintento o acceso | Navegador ES/GL: registro, reenvío, enlace sustituido/reutilizado 410 y verificación válida con buzón privado; funcional: tokens de un uso | Entrega a proveedor real (staging) |
| Solicitud de recuperación | Distinguir formato inválido de respuesta genérica por privacidad | Navegador ES/GL: solicitud, recepción sintética y apertura del enlace válido; funcional: protección de enumeración y límites | Entrega a proveedor real (staging) |
| Restablecer contraseña | Validar contraseña y segundo factor sin conservar secretos | Navegador ES/GL: token válido/reutilizado, error de contraseña, cambio y acceso; ES: 2FA, consumo de código de recuperación y revocación de sesión; funcional: credenciales y recuperación | Dispositivo autenticador real y entrega a proveedor real (staging) |
| Solicitud de verificación | Explicar formato y respuesta genérica | Navegador ES/GL: solicitud y reenvío en buzón privado de prueba; funcional: reenvío y token | Entrega a proveedor real (staging) |
| Error 404 / enlace 410 | Explicar el estado y ofrecer una salida segura, sin indexar tokens | Navegador: HTTP esperado y geometría ES/GL; smoke aislado de 404 | Revisión con lector de pantalla |
| Favoritos | Guardar, quitar, comprobar persistencia y navegar a la ficha | Navegador: alta/baja, recarga y retorno; funcional: titularidad y visibilidad | Red intermitente y datos representativos |
| Colecciones | Priorizar crear, explicar campos inválidos y atajos | Navegador: vacío, inválido, creación, contadores y navegación ES/GL | Listas muy extensas y recuperación de texto largo |
| Detalle de colección | Añadir/quitar recetas y conocer el estado vacío | Navegador: alta/baja, persistencia y detalle; funcional: permisos y concurrencia | Volumen representativo |
| Mi perfil | Editar nombre público y acceder a las acciones de cuenta | Navegador: guardado, persistencia, navegación y superficie ES/GL | Semántica de ayuda/error con lector de pantalla |
| Mis opiniones | Entender estado público/retirado y volver a la receta | Navegador: creada, editada, retirada y borrada; funcional: titularidad | Listas extensas |
| Seguridad de la cuenta | Cambiar credenciales y gestionar sesiones sin filtrar secretos | Navegador: cambio de contraseña/correo, error, revocación individual y global; funcional: transacciones | Entrega de correo real y lector de pantalla |
| Configurar 2FA | Escanear QR local o copiar secreto manualmente; validar código | Navegador: QR decodificado en memoria, errores, activación y captura enmascarada | Dispositivo autenticador real y lector de pantalla |
| Verificar 2FA / códigos de recuperación | Permitir recuperación, rechazar código erróneo y no reutilizarlo | Navegador: desafío y baja; funcional: reintento, retorno y consumo de códigos | Dispositivo real y lectores de pantalla |
| Privacidad | Exportar datos y cerrar cuenta con confirmación de credenciales | Navegador: exportación y cierre descartable; funcional: aislamiento, transacciones y permisos | No probar cuentas reales, backups ni datos productivos |
| Listado editorial | Mostrar borradores/publicadas del único autor y acciones autorizadas | Navegador: lista, edición, publicación y retirada confirmada ES/GL sin JS; funcional: denegación de lectores y otros editores | Catálogo representativo |
| Alta editorial | Crear borrador y validar campos, ingredientes y pasos | Navegador: alta y campos dinámicos; superficie con texto largo | Todas las variantes de validación y lector de pantalla |
| Editar receta | Guardar cambios y publicar versión correcta sin sobrescribir concurrentemente | Navegador: edición/publicación, conflicto de dos pestañas con HTTP 409, datos conservados, comparación de versión vigente y retirada ES/GL; funcional: integridad y concurrencia PostgreSQL | Interacción con lector de pantalla y dispositivos reales |
| Traducción | Editar y publicar los valores visibles en el idioma seleccionado | Navegador: publicación con cambios; funcional: versión de origen y estados | Todas las variantes de idioma y conflicto concurrente en UI |
| Portada editorial | Subir opcionalmente, previsualizar, esperar, reintentar, aplicar o retirar sin perder el borrador | Navegador ES/GL con/sin JS, PNG sintético grande y procesamiento real del worker; funcional: permiso/propiedad/CSRF | Almacenamiento real (#92) y dispositivos; no probar R2 productivo |
| Panel de administración | Acceder solo con rol y segundo factor correspondientes | Navegador: desafío, denegación y superficie | Datos representativos |
| Cola de opiniones | Entender estado y ejecutar moderación autorizada | Navegador: autorización, moderación y superficie; funcional: conteos/filtros | Listas muy extensas en navegador |
| Cola de denuncias | Filtrar y resolver, mantener u ocultar contenido correctamente | Navegador: denuncia duplicada, revisión, ocultación y visibilidad pública/autor; funcional: motivos, permisos y concurrencia | Datos representativos y lector de pantalla |

## Rendimiento por pantalla

La matriz `surface-quality.spec.js` genera un JSON de geometría y tiempos por superficie/idioma/ancho (320, 375, 768, 1280 y 1440 px, más anchos específicos para el editor). `private-surface-timing.spec.js` compara caché de navegador nueva/repetida; `account-forms`, `community-forms` y `community-moderation` miden acciones hasta su confirmación. Las portadas aportan evidencia específica de geometría y procesamiento sintético. No confundir tiempo de navegación de laboratorio con duración de carga en campo ni con tiempo humano de tarea. Comparar únicamente ejecuciones equivalentes, con SHA, entorno y estado de caché identificados; los presupuestos públicos se verifican con el proxy de compresión de CI, sin relajarlos si la ejecución local no dispone de él.

## Evidencia y límites

- La matriz de superficies genera capturas `ux-surface-*.png` y geometría `ux-surface-*-geometry.json` con HTTP esperado, tamaño, idioma, landmarks, identificadores repetidos, imágenes sin alt y recuento de formularios/controles visibles. El CI conserva ese conjunto separado de los diagnósticos; las capturas 2FA enmascaran secreto y URI. La geometría no demuestra por sí sola conformidad de accesibilidad.
- Revisar resultados por ancho de referencia y rol conforme al [runbook](ux-audit-runbook.md). Las variantes gallegas seleccionadas se capturan a 320/768/1440; no presumir equivalencia visual para todas las rutas o tamaños no ejecutados. No considerar aprobados los flujos anotados como pendientes ni cerrar #187 por el mero resultado de CI.
- Entorno de pruebas aislado. La prueba de almacenamiento real de imágenes, carga representativa, backup/restore y alertas en staging permanece fuera de esta auditoría de formularios; nunca se utilizan cuentas reales.
