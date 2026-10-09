# Protocolo de validación de journeys críticos

## Regla de evidencia
Cada escenario debe ejecutarse contra un commit SHA concreto y registrar resultado, rol, estado inicial, viewport, pasos, resultado esperado/real, duración, errores y artefactos. Un test definido o aprobado estáticamente no equivale a un journey validado en navegador; esta revisión deja la ejecución como **pendiente** al no disponer de CI ni de una instancia local conectada al repositorio.

## Journeys y criterios observables

| Journey | Contexto inicial | Criterio de éxito | Recuperación/errores que comprobar | Estado de evidencia |
|---|---|---|---|---|
| Descubrir una receta | Anónimo, Home | La búsqueda devuelve una receta publicada y el enlace abre su ficha | Cero resultados, consulta preservada al volver, título e idioma coherentes | E2E añadido; pendiente de ejecutar |
| Guardar y organizar | Usuario autenticado | La tarjeta refleja guardado/no guardado tras recargar; colección visible tras crearla | Doble envío, error de red y estado persistente; coordinación con #165 | Cubierto parcialmente por suite E2E; pendiente de ejecutar |
| Cocinar | Ficha publicada, móvil | Se inicia el modo cocina, se puede marcar un paso y salir sin perder el contexto de la receta | Teclado, pasos extensos, progreso y salida clara | Hay cobertura en la suite crítica existente; pendiente de ejecutar |
| Cuenta | Anónimo | Acceso incorrecto muestra una explicación localizada y conserva un camino de recuperación | No filtrar existencia de la cuenta; errores sin excepción interna ni bucle | E2E añadido; pendiente de ejecutar |
| Crear/publicar | Editor | Crear borrador, editar versión y publicar mantiene el contenido esperado | Validación, conflicto de publicación, traducción y listas extensas | Suite crítica existente; pendiente de ejecutar |
| Moderar una opinión | Admin/autor | Encontrar contenido, entender estado y ejecutar acción autorizada | Acceso denegado, CSRF, acción destructiva/reversible, feedback | Suite crítica existente; pendiente de ejecutar |
| Cambiar idioma | Cualquier rol | Conservar ruta y query si existe equivalente; fallback seguro si no | Teclado, enlaces localizados rotos y pérdida de contexto | PR #216 añade cobertura; pendiente de ejecutar |

## Métricas para evaluación con personas
Para tareas moderadas/no moderadas, anotar tasa de finalización (éxito solo si se alcanza el resultado), tiempo hasta completar, pasos innecesarios, retrocesos, errores, solicitudes de ayuda y dudas expresadas. No fijar un umbral de tiempo sin medir una primera muestra. Separar observación de usuario, evaluación heurística y verificación automatizada.

## Priorización de hallazgos
- **Bloqueante:** impide completar un journey, expone datos o permite una acción no autorizada.
- **Alta:** induce una decisión errónea o deja un estado irrecuperable.
- **Media:** fricción recurrente con alternativa disponible.
- **Baja:** inconsistencia cosmética sin impacto funcional demostrable.

Todo defecto debe contener repro, severidad, superficie/rol/viewport, evidencia, decisión de producto y regresión añadida cuando sea reproducible.
