# Protocolo de validación de recorridos críticos

## Regla de evidencia
Cada escenario debe ejecutarse contra un commit SHA concreto y registrar resultado, rol, estado inicial, viewport, pasos, resultado esperado/real, duración, errores y artefactos. Registra la revisión de la evidencia de navegador en cada auditoría.

## Recorridos y criterios observables

| Recorrido | Contexto inicial | Criterio de éxito | Recuperación/errores que comprobar | Cobertura automatizada |
|---|---|---|---|---|
| Descubrir una receta | Anónimo, Home | La búsqueda devuelve una receta publicada y el enlace abre su ficha | Cero resultados, consulta preservada al volver, título e idioma coherentes | `user-journey-regression.spec.js` |
| Guardar y organizar | Usuario autenticado | La tarjeta refleja guardado/no guardado tras recargar; colección visible tras crearla | Doble envío, error de red y estado persistente | `critical-flows.spec.js`, `favorite-card-state.spec.js` y `community-forms.spec.js` |
| Cocinar | Ficha publicada, móvil | Se inicia el modo cocina, se puede marcar un paso y salir sin perder el contexto de la receta | Teclado, pasos extensos, progreso y salida clara | `critical-flows.spec.js` |
| Cuenta | Anónimo | Acceso incorrecto muestra una explicación localizada y conserva un camino de recuperación | No filtrar existencia de la cuenta; errores sin excepción interna ni bucle | `user-journey-regression.spec.js` |
| Crear/publicar | Único autor designado, verificado y con permiso editorial | Crear borrador, editar versión y publicar mantiene el contenido esperado | Validación, conflicto de publicación, traducción y listas extensas | `critical-flows.spec.js` |
| Moderar una opinión | Admin/autor | Encontrar contenido, entender estado y ejecutar acción autorizada | Acceso denegado, CSRF, acción destructiva/reversible, feedback | `critical-flows.spec.js` y `community-moderation.spec.js` |
| Cambiar idioma | Cualquier rol | Conservar ruta y query si existe equivalente; fallback seguro si no | Teclado, enlaces localizados rotos y pérdida de contexto | `navigation-language.spec.js` |

## Límite de la evidencia automatizada

Los tests E2E verifican contratos observables y regresiones reproducibles, pero no demuestran por sí solos que una persona entienda la jerarquía, el lenguaje o la siguiente acción. Para la revisión con participantes, registra fecha, tareas, roles, ancho de pantalla, resultados y evidencias. Consulta el [procedimiento de auditoría UX/UI](ux-audit-runbook.md).

## Métricas para evaluación con personas
Para tareas moderadas/no moderadas, anotar tasa de finalización (éxito solo si se alcanza el resultado), tiempo hasta completar, pasos innecesarios, retrocesos, errores, solicitudes de ayuda y dudas expresadas. No fijar un umbral de tiempo sin medir una primera muestra. Separar observación de usuario, evaluación heurística y verificación automatizada.

## Priorización de hallazgos
- **Bloqueante:** impide completar un journey, expone datos o permite una acción no autorizada.
- **Alta:** induce una decisión errónea o deja un estado irrecuperable.
- **Media:** fricción recurrente con alternativa disponible.
- **Baja:** inconsistencia cosmética sin impacto funcional demostrable.

Todo defecto debe contener repro, severidad, superficie/rol/viewport, evidencia, decisión de producto y regresión añadida cuando sea reproducible.
