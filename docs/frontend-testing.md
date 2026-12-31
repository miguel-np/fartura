# Pruebas frontend

Fartura mantiene comprobaciones automatizadas de navegador en una instancia de Symfony con PostgreSQL y Redis de test. Los tests no se ejecutan contra producción ni contra servicios externos.

## Suites

- **Accesibilidad base**: `tests/E2E/accessibility.spec.js` comprueba landmarks, idioma, etiquetas de formulario, IDs únicos, texto alternativo, jerarquía de encabezados, foco inicial, navegación móvil y estados de interacción.
- **Resiliencia responsive**: `tests/E2E/responsive-resilience.spec.js` verifica overflow accidental en cinco anchos y estresa texto largo y texto ampliado.
- **Auditoría de superficies y evidencia visual**: `tests/E2E/surface-quality.spec.js` captura las superficies públicas, autenticación, ficha de receta cuando hay una receta publicada, espacio personal, seguridad de cuenta, editorial, verificación 2FA y backoffice.
- **Regresión visual de rutas públicas**: `tests/E2E/visual-regression.spec.js` captura la portada y la búsqueda.
- **Microinteracciones / reduced motion**: `tests/E2E/motion-accessibility.spec.js`.
- **Recorridos críticos**: `tests/E2E/critical-flows.spec.js` valida creación/publicación editorial, búsqueda, modo cocina, favoritos, colecciones, opiniones, moderación y autorización.
- **Verificación y recuperación por correo**: `tests/E2E/auth-mail-journey.spec.js` usa enlaces reales de la aplicación con un buzón sintético privado, sin entrega externa.
- **Regresión de recorridos**: `tests/E2E/user-journey-regression.spec.js` comprueba retorno a búsqueda con contexto y errores de autenticación.

- **Navegación e idioma**: `tests/E2E/navigation-language.spec.js`.
- **Favoritos y portada**: `tests/E2E/favorite-card-state.spec.js` y `tests/E2E/home-experience.spec.js`.
- **Rendimiento de laboratorio**: `tests/E2E/performance.spec.js`.

## Ejecutar localmente

Desde la raíz, con las dependencias PHP instaladas y los servicios locales iniciados, prepara una base de pruebas dedicada. Usa el mismo `APP_SECRET` durante la carga de datos y el arranque del servidor.

```bash
npm ci
npx playwright install chromium

export APP_ENV=test
export E2E_MAILBOX_DIR="$(mktemp -d)"
chmod 700 "$E2E_MAILBOX_DIR"
export FARTURA_PUBLISHER_USER_ID=00000000-0000-7000-8000-000000000042
export APP_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
export DATABASE_URL='postgresql://fartura:fartura@127.0.0.1:5432/fartura_e2e?serverVersion=17&charset=utf8'
make db-create
make migrate
php tests/E2E/prepare.php
php bin/console asset-map:compile
php -S 127.0.0.1:8000 -t public public/index.php
```

En otra terminal, ejecuta:

```bash
E2E_MAILBOX_DIR="<ruta privada creada en la primera terminal>" BASE_URL=http://127.0.0.1:8000 npm run test:e2e
```

El buzón de correo debe ser el mismo directorio temporal privado en ambas terminales y permanecer fuera del árbol público. Solo existe con `APP_ENV=test`, acepta destinatarios sintéticos `@example.test` y nunca se publica como artefacto. Elimina el directorio al detener el servidor. CI lo crea y limpia automáticamente; no conectes ningún servicio de correo real para estas pruebas.

Si usas credenciales `E2E_*` personalizadas, expórtalas tanto al preparar los usuarios como al ejecutar Playwright. El UUID sintético anterior debe coincidir entre la preparación del fixture y el arranque de Symfony: se crea un único editor autorizado. Las otras cuentas con rol editorial y los lectores prueban la denegación. La suite usa un solo worker para compartir los datos de prueba. Los recorridos de administración consumen códigos de recuperación de un solo uso. Prepara los usuarios en una base desechable y repón los códigos antes de repetir esos recorridos.

El comando de suite completa falla ante casos inestables; en CI se ejecuta el reporter estricto y no pasan resultados omitidos ni suites vacías. Para ejecutar solo las superficies de auditoría UX/UI, usa `BASE_URL=http://127.0.0.1:8000 npm run test:ux-audit`.

Para seleccionar superficies y conservar capturas e informes, sigue el [procedimiento de auditoría UX/UI](ux-audit-runbook.md).

## Evidencia visual

La suite de superficies captura pantalla completa y adjunta un informe geométrico para cada ruta/viewport; comprueba respuesta HTTP, landmark principal, idioma, IDs únicos, alt de imágenes y overflow del documento y del body. Los anchos son 320, 375, 768, 1280 y 1440 CSS px; el backoffice usa móvil pequeño, tablet y escritorio.

Estas capturas no son una comparación pixel a pixel con una baseline aprobada. Tampoco certifican contraste real, orden completo de teclado, comportamiento con lector de pantalla o comprensión humana de la jerarquía. La revisión visual, accesible y manual debe realizarse sobre los artefactos del run y documentar defectos con commit, ruta, rol, estado, viewport y captura.

## Presupuestos de rendimiento

`tests/E2E/performance.spec.js` registra LCP y CLS y mide la duración máxima de los eventos que expone la API Event Timing después de una interacción sintética. Los umbrales de laboratorio son **LCP ≤ 2,5 s**, **CLS ≤ 0,10** y **duración máxima observada de evento ≤ 200 ms** cuando el navegador ofrece muestras.

La duración máxima observada es una métrica proxy, no INP de Core Web Vitals. No debe comunicarse como INP ni como datos de usuarios reales. INP requiere interacción representativa y medición con la implementación/captura correspondiente; el rendimiento de laboratorio debe complementarse con datos de campo cuando existan. La suite controla los recursos JS permitidos y los presupuestos de transferencia y crecimiento de CSS definidos en [CI/CD](ci-cd.md#controles-obligatorios). Para reproducir las transferencias comprimidas de CI utiliza el proxy dedicado `tests/E2E/Caddyfile.performance` con `E2E_PERFORMANCE_BASE_URL`. La prueba registra las hojas CSS presentes y falla si Home, búsqueda o receta descargan `auth.css` o `backoffice.css`, que ahora se cargan solo en las vistas que los usan.

La suite crea una receta de test para medir la ficha de receta y recorre Home, búsqueda y receta contra el runtime de test. Las medidas de laboratorio pueden variar según la máquina/CI y no sustituyen pruebas de carga ni presupuestos de capacidad de backend.

### Latencia HTTP en CI

La prueba de rutas públicas de `tests/E2E/performance.spec.js` usa la receta `tortilla-e2e` de los datos de prueba. Mide seis respuestas por ruta, descarta la primera y comprueba la mediana de las cinco restantes, en milisegundos. Exige respuestas 200 directas y adjunta las muestras como `http-latencies.json` al informe de Playwright. Los límites son 1.000 ms para portada y ficha, 1.200 ms para búsqueda y 500 ms para sugerencias. Esta comprobación local de regresiones se complementa con las [pruebas de carga](load-testing.md) para medir percentiles bajo concurrencia.

## Aislamiento de la prueba de opiniones

El recorrido móvil sin JavaScript de `review-feedback.spec.js` usa el lector sintético `review-feedback` y una dirección de prueba por intento. Preparar los usuarios con `tests/E2E/prepare.php` para separar el estado de las opiniones y los contadores de las pruebas de comunidad.
