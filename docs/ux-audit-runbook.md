# Procedimiento de auditoría UX/UI

Usa este procedimiento para revisar capturas, accesibilidad y recorridos de producto. El seguimiento transversal está en [#187](https://github.com/miguel-np/fartura/issues/187).

## 1. Entorno y datos de prueba

Usa una instancia local o staging aislada, con una base de datos que pueda reiniciarse y sin datos personales reales. Ejecuta el SHA exacto que se va a auditar y anota versión de navegador y sistema operativo.

La cobertura pública no necesita credenciales. Las superficies personales, editoriales y administrativas se omiten explícitamente si no se configuran las cuentas aisladas correspondientes; un test omitido no cuenta como superficie aprobada.

Prepara la base y el servidor según la [guía de pruebas frontend](frontend-testing.md#ejecutar-localmente). Exporta las variables siguientes al preparar los usuarios y al ejecutar Playwright. Usa códigos dedicados al entorno de pruebas.

```sh
export BASE_URL=http://127.0.0.1:8000
export E2E_COMMUNITY_EMAIL=ux-community@example.test
export E2E_COMMUNITY_PASSWORD='<secreto-local>'
export FARTURA_PUBLISHER_USER_ID=00000000-0000-7000-8000-000000000042
export E2E_EDITOR_EMAIL=ux-editor@example.test
export E2E_EDITOR_PASSWORD='<secreto-local>'
export E2E_ADMIN_EMAIL=ux-admin@example.test
export E2E_ADMIN_PASSWORD='<secreto-local>'
export E2E_ADMIN_RECOVERY_CODES='<códigos de recuperación de test separados por coma>'
npm run check:css-contracts
npm run test:ux-audit -- --reporter=./scripts/playwright-sensitive-reporter.cjs,list,html
```

Los secretos y códigos son solo de test: no se añaden al repositorio, logs, issues ni artefactos compartidos. Para la cuenta admin se necesitan códigos de recuperación válidos, dedicados al fixture, porque el flujo consume uno. Restaura el fixture antes de reintentar; no reutilices códigos ya consumidos.

La suite adjunta capturas e informes geométricos al resultado de Playwright. Conserva `playwright-report/` y `test-results/` como artefactos de la ejecución. Un test omitido, un fallo de navegación, una ruta que redirige, un viewport no ejecutado o un fixture ausente deben quedar explícitos en el registro.

El CI conserva `ux-explore-evidence` para exploración y `ux-surface-evidence` para las capturas y los JSON geométricos de `surface-quality.spec.js`, vinculados al SHA del run. Esta segunda evidencia incluye superficies públicas, personales, editoriales y administrativas con fixtures sintéticos. Las capturas de configuración 2FA enmascaran el código QR, el secreto y la URI de aprovisionamiento. La prueba decodifica el QR en memoria, compara su contenido con los datos manuales y confirma la activación sin servicio externo. Los casos con credenciales usan el reporter de diagnóstico sensible: desactivan trazas, vídeo y capturas automáticas, y omiten la instantánea de página de un error conservando la aserción, ubicación y estado. Los artefactos de fallo excluyen los archivos de contexto sin procesar; el informe HTML conserva los diagnósticos no sensibles. Si no se puede sanear una instantánea sensible en disco, el reporter conserva únicamente el texto genérico en memoria y hace fallar el run. No compartas artefactos producidos con un reporter que ignore esa protección. Revisa las capturas además del resultado automatizado, sin confundirlas con aprobación visual o verificación con lector de pantalla. Consulta la [matriz de formularios](form-journey-audit.md) para delimitar los estados aún pendientes.

El servidor HTTP de navegador en CI se inicia con `APP_ENV=test`, `APP_DEBUG=0` y `variables_order=EGPCS`, para que Symfony Runtime importe los valores declarados. La prueba de errores comprueba el 404 en ES/GL y el 410 de un token inválido. El smoke de la imagen productiva aislada verifica también el 404 sin renderer de depuración ni indexación, sin tocar producción.

## 2. Matriz de revisión humana

Revisa cada superficie para los viewports 320, 375, 768, 1280 y 1440 CSS px, cuando aplique. Para backoffice y 2FA, la suite captura 320, 768 y 1440; amplía a 375 y 1280 durante la revisión manual si el layout cambia en esos rangos.

En cada captura, comprobar:

- Jerarquía y lectura: el propósito, el contenido principal y la acción siguiente se entienden sin buscar.
- Diseño editorial: la composición es adecuada a la tarea; no fuerza el patrón de Home a receta, búsqueda, cuenta o administración.
- Responsive: texto, controles, menús, tablas y diálogos no se solapan ni se cortan; el zoom de 200 % mantiene el uso posible.
- Estados: normal, hover, focus, pressed, disabled, loading, vacío, error y éxito según aplique.
- Contenido: título y descripción largos, listas extensas, imagen ausente/rota y contenido en español/gallego.
- Accesibilidad: teclado completo, orden lógico, foco visible, skip link, nombres/roles, labels y mensajes de error; comprobar con al menos un lector de pantalla en navegador.
- Movimiento: animación normal y `prefers-reduced-motion: reduce`; no debe ocultar contenido ni bloquear interacción.
- Confianza y seguridad: errores de acceso genéricos, permisos claros y confirmación de acciones destructivas.

No aprobar una pantalla solo por superar el check de overflow o tener un `alt` presente. Los nombres accesibles, el contraste y la comprensión semántica requieren revisión específica.

## 3. Registro por defecto

Copia este registro en la issue o en el artefacto de auditoría. Una fila por combinación de superficie/rol/estado/viewport:

| Campo | Valor obligatorio |
|---|---|
| Commit SHA / run URL | SHA auditado y URL del run de Playwright |
| Superficie y ruta | URL final, sin redirección inesperada |
| Rol / fixture | Anónimo, usuario, editor o admin; fixture aislado |
| Viewport / navegador | Dimensiones CSS, navegador y versión |
| Estado y pasos | Estado inicial y pasos reproducibles |
| Evidencia | Captura original y geometry JSON, no solo enlace a la página |
| Resultado | Aprobado / defecto / no ejecutado / omitido |
| Hallazgo | Severidad, impacto, pasos y captura cuando falla |
| Seguimiento | Issue/PR correctiva o motivo justificado de aceptación |

No inventes mediciones ni marques "aprobado" por ausencia de errores automatizados. Si la revisión manual no se realizó, marca "pendiente".

## 4. Recorridos a observar

Ejecuta con tareas, no con instrucciones que dicten dónde hacer clic:

1. Encontrar una receta concreta desde Home/búsqueda y volver conservando contexto.
2. Guardarla, encontrarla en favoritos y organizarla en una colección.
3. Entender una ficha y seguir sus pasos en móvil.
4. Recuperar acceso tras credenciales incorrectas.
5. Crear/editar/publicar contenido como editor.
6. Encontrar y moderar una opinión como admin.
7. Cambiar idioma sin perder la ruta o la búsqueda cuando exista equivalente.

Registra éxito de tarea, tiempo, retrocesos, errores, solicitudes de ayuda y comentarios espontáneos. No fijes objetivos de tiempo sin una primera medición. Obtén consentimiento para sesiones observadas y no grabes credenciales ni información personal.

## 5. Criterios de cierre

- Las superficies públicas, personales, editoriales, de cuenta y administrativas tienen evidencia visual revisada, incluyendo estados aplicables.
- No quedan defectos bloqueantes/altos conocidos sin issue y decisión explícita.
- Los recorridos críticos se completan sin callejones sin salida de severidad alta.
- Teclado y lector de pantalla se han probado en navegador; reduced-motion se ha verificado.
- Las capturas y artefactos están vinculados al SHA y al resultado de ejecución.
- Cada test omitido tiene una razón; las superficies sin evidencia siguen marcadas como pendientes.
- Las métricas de rendimiento de laboratorio se separan de los datos de campo.

La iniciativa no puede cerrarse solo por mergear issues enlazadas o por un CI verde.
