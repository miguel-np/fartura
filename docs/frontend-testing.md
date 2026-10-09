# Pruebas frontend

Fartura mantiene comprobaciones automatizadas de navegador en una instancia de Symfony con PostgreSQL y Redis de test. Los tests no se ejecutan contra producción ni contra servicios externos.

## Suites

- **Accesibilidad base**: `tests/E2E/accessibility.spec.js` comprueba landmarks, idioma, etiquetas de formulario, IDs únicos, texto alternativo, jerarquía de encabezados, foco inicial, navegación móvil y estados de interacción.
- **Resiliencia responsive**: `tests/E2E/responsive-resilience.spec.js` verifica overflow accidental en cinco anchos y estresa texto largo y texto ampliado.
- **Auditoría de superficies y evidencia visual**: `tests/E2E/surface-quality.spec.js` captura las superficies públicas, autenticación, ficha de receta cuando hay una receta publicada, espacio personal, seguridad de cuenta, editorial, verificación 2FA y backoffice.
- **Regresión visual de rutas públicas**: `tests/E2E/visual-regression.spec.js` captura Home y búsqueda.
- **Microinteracciones / reduced motion**: `tests/E2E/motion-accessibility.spec.js`.
- **Recorridos críticos**: `tests/E2E/critical-flows.spec.js` valida creación/publicación editorial, búsqueda, modo cocina, favoritos, colecciones, opiniones, moderación y autorización.
- **Regresión de journeys**: `tests/E2E/user-journey-regression.spec.js` comprueba retorno a búsqueda con contexto y errores de autenticación.

## Ejecutar localmente

Con PostgreSQL y Redis disponibles y el esquema de test migrado:

```bash
npm install
npx playwright install chromium
php tests/E2E/prepare.php
BASE_URL=http://127.0.0.1:8000 npm run test:e2e
```

La aplicación debe estar escuchando en `BASE_URL`. En CI se levanta automáticamente con PHP built-in server. Los tests usan un solo worker porque comparten fixtures; el flujo admin usa códigos de recuperación de test y selecciona un código distinto en cada reintento. Para ejecutar solo el conjunto de auditoría UX/UI: `BASE_URL=http://127.0.0.1:8000 npm run test:ux-audit`.

## Evidencia visual: qué demuestra y qué no

La suite de superficies captura pantalla completa y adjunta un informe geométrico para cada ruta/viewport; comprueba respuesta HTTP, landmark principal, idioma, IDs únicos, alt de imágenes y overflow del documento y del body. Los anchos son 320, 375, 768, 1280 y 1440 CSS px; el backoffice usa móvil pequeño, tablet y escritorio.

Estas capturas no son una comparación pixel a pixel con una baseline aprobada. Tampoco certifican contraste real, orden completo de teclado, comportamiento con lector de pantalla o comprensión humana de la jerarquía. La revisión visual, accesible y manual debe realizarse sobre los artefactos del run y documentar defectos con commit, ruta, rol, estado, viewport y captura. Hasta ejecutarlo y revisar los resultados, la auditoría se considera pendiente.

## Presupuestos de rendimiento

`tests/E2E/performance.spec.js` registra LCP y CLS y mide la duración máxima de los eventos que expone la API Event Timing después de una interacción sintética. Los umbrales de laboratorio son **LCP ≤ 2,5 s**, **CLS ≤ 0,10** y **duración máxima observada de evento ≤ 200 ms** cuando el navegador ofrece muestras.

La duración máxima observada es una métrica proxy, no INP de Core Web Vitals. No debe comunicarse como INP ni como datos de usuarios reales. INP requiere interacción representativa y medición con la implementación/captura correspondiente; el rendimiento de laboratorio debe complementarse con datos de campo cuando existan. La suite también controla los recursos JS permitidos y el tamaño transferido de la hoja CSS principal. La prueba registra las hojas CSS presentes y falla si Home, búsqueda o receta descargan `auth.css` o `backoffice.css`, que ahora se cargan solo en las vistas que los usan.

La suite crea una receta de test para medir la ficha de receta y recorre Home, búsqueda y receta contra el runtime de test. Las medidas de laboratorio pueden variar según la máquina/CI y no sustituyen pruebas de carga ni presupuestos de capacidad de backend.
