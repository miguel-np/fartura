# Frontend testing

Fartura mantiene dos niveles de comprobación de navegador:

- **Accesibilidad/responsive**: `tests/E2E/accessibility.spec.js`.
- **Flujos E2E**: `tests/E2E/critical-flows.spec.js` cuando esté implementado #50.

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

Los tests de navegador conservan trace, screenshot y vídeo cuando fallan; CI publica el diagnóstico como artifact.
