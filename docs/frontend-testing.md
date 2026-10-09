# Frontend testing

Fartura mantiene dos niveles de comprobación de navegador:

- **Accesibilidad/responsive**: `tests/E2E/accessibility.spec.js` and `tests/E2E/responsive-resilience.spec.js`.
- **Auditoría de superficies / evidencia visual**: `tests/E2E/surface-quality.spec.js` captures public, authentication, recipe, personal-space, account-security and editorial screens at 320, 375, 768, 1280 and 1440 CSS px. It attaches full-page screenshots and geometry reports to the Playwright result; it does not perform pixel-diff comparison or replace a human visual review.
- **Flujos E2E**: `tests/E2E/critical-flows.spec.js`, con los recorridos de registro/login/logout, búsqueda/receta, editorial crear/editar/publicar, favoritos, colecciones, opiniones, moderación y fallos de autorización.

Los tests se ejecutan contra una instancia real de Symfony y PostgreSQL/Redis del CI, nunca contra producción ni servicios externos.

## Ejecutar localmente

Con PostgreSQL y Redis disponibles y el esquema de test migrado:

```bash
npm install
npx playwright install chromium
php tests/E2E/prepare.php
BASE_URL=http://127.0.0.1:8000 npx playwright test
```

La aplicación debe estar escuchando en `BASE_URL`. En CI se levanta automáticamente con PHP built-in server.

## Criterios cubiertos por la auditoría de accesibilidad

Los tests comprueban:

- `lang` del documento y landmark principal.
- navegación inicial por teclado.
- controles de formulario etiquetados.
- IDs únicos.
- imágenes con `alt`.
- jerarquía de headings sin saltos.
- ausencia de overflow horizontal.
- layouts en 375px, 768px y 1440px.
- pantalla editorial con sus grupos de ingredientes y pasos.

Los tests de navegador se ejecutan de forma serial para aislar fixtures compartidos. Conservan trace, screenshot y vídeo cuando fallan; CI publica el diagnóstico como artifact.


## Flujos funcionales E2E

La suite crítica se ejecuta contra el mismo runtime real que el CI, con fixtures aislados y un único worker, y valida:

- registro, login y logout;
- búsqueda y navegación a una receta publicada;
- creación, edición versionada y publicación editorial;
- favoritos y colecciones;
- creación de una opinión pendiente;
- moderación administrativa;
- rechazo de acceso de un usuario normal a rutas editoriales y administrativas.

La edición editorial crea una nueva versión de la receta en lugar de mutar una versión publicada.


## Presupuestos de rendimiento

Las páginas públicas críticas se comprueban de forma determinista con Playwright en Chromium mediante las APIs nativas de Performance. El test registra LCP, CLS e INP y falla si supera los presupuestos de referencia: **LCP 2.5 s**, **CLS 0.10** e **INP 200 ms**. También comprueba que las páginas públicas no carguen JavaScript global y que la hoja CSS principal permanezca por debajo de 20 KiB.

Las mediciones se ejecutan contra el mismo Symfony + PostgreSQL + Redis del CI, sin servicios externos. La prueba crea su propia receta publicada para medir también /receitas/{slug} y mide Home, Search y Recipe con la misma preparación.

No se añaden atributos de carga diferida ni URLs responsive artificiales mientras no haya imágenes públicas renderizadas por estas plantillas. Las imágenes responsive, formatos y dimensiones explícitas quedan coordinados con el pipeline de media y sus variantes de object storage.
