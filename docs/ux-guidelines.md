# Guías de experiencia de usuario

## Recorridos principales

Desde la portada, la persona usuaria puede buscar o descubrir una receta, abrirla y actuar sobre ella antes de seguir explorando. Desde su perfil puede volver directamente a favoritos, colecciones y recetas propias. Cada enlace debe llevar al destino de la tarea con el menor número de pasos posible.

## Navegación y búsqueda

La [navegación](navigation.md) prioriza el catálogo público y los destinos personales. Los estados activos usan `aria-current` y los controles conservan el foco visible en escritorio y móvil.

Los formularios de búsqueda de cabecera y portada admiten envío nativo. A partir de dos caracteres, el autocompletado presenta como máximo seis sugerencias. Debe permitir elegir por teclado o puntero, enviar la consulta completa con Intro cuando no haya una opción activa y cerrar el desplegable con Escape o al pulsar fuera. Usa la semántica `combobox` y `listbox` y comunica la opción activa.

En móvil, la barra inferior se oculta durante la edición de la búsqueda y mientras hay sugerencias abiertas. La lista se desplaza dentro de la pantalla. Las sugerencias priorizan los títulos que empiezan por la consulta, destacan la coincidencia y permiten volver desde la ficha a la búsqueda escrita.

Si el autocompletado falla o no encuentra coincidencias, muestra el aviso junto al campo y permite enviar la consulta completa.

Al abrir Explorar sin consulta, la página muestra una selección pública de descubrimiento (la misma selección acotada y localizada de portada, sin repetir recetas) que no se contabiliza como búsqueda ni altera el ranking de las consultas. La API JSON y el autocompletado mantienen resultados vacíos sin consulta. El estado sin recetas ofrece volver a Inicio; la navegación hacia la ficha conserva el origen de exploración.

## Portada

Prioriza la búsqueda y el descubrimiento de recetas publicadas. Facilita volver al catálogo, guardar una receta o gestionar una colección. Cada sección presenta contenido público o un estado vacío con una acción pertinente. Consulta la [composición de portada](home-experience.md).

## Ficha de receta

La cabecera identifica la receta, la autoría, la duración, las raciones y la dificultad. El enlace de retorno precede al título. Guardar y compartir acompañan a la acción principal de empezar el modo cocina. Cuando el perfil público de la persona autora está disponible, la ficha permite abrirlo y consultar sus recetas publicadas.

La ficha muestra el resultado de compartir o copiar el enlace. Al cambiar de paso en modo cocina, el inicio de la nueva instrucción debe quedar a la vista.

Ingredientes y preparación son el contenido principal. Las opiniones permanecen en la ficha. Las recetas relacionadas ofrecen una continuación del recorrido.

## Espacio personal

El perfil reúne los accesos a la actividad y a la configuración de identidad. Favoritos y colecciones ofrecen enlaces directos a las fichas y al catálogo.

## Modo cocina

El modo cocina se activa desde la ficha y conserva su URL canónica.

- Al ajustar raciones, recalcula las cantidades desde el original. Por debajo de una unidad conserva hasta seis cifras significativas para evitar redondear a cero. La lista del diálogo refleja las mismas cantidades al desplegarla o volver a entrar.
- Presenta un paso por vez en un diálogo modal. Permite consultar los ingredientes ajustados sin salir.
- Distingue la posición guardada de las marcas de la página actual. Escape conserva la posición y devuelve el foco. Terminar reinicia el recorrido.
- Permite completar pasos con teclado y comunicar su estado y el progreso mediante una región de estado.
- Reduce los controles a los que se usan durante la preparación y respeta `prefers-reduced-motion`.
- Devuelve a la persona usuaria al contexto de la ficha al salir.

## Edición y moderación

La lista editorial prioriza las acciones sobre las métricas desplegables. Retirar exige desplegar la confirmación con el título y enviarla expresamente. En móvil, cada fila conserva las etiquetas de sus columnas junto a los valores. Las denuncias muestran el contenido disponible y las decisiones conservan los filtros de la cola.

## Estados y accesibilidad

Define [estados de interacción](frontend-interaction-states.md) de carga, vacío, error, éxito, espera y acciones deshabilitadas. Conserva el foco visible, la jerarquía de encabezados y los nombres accesibles de los controles.

Mantén objetivos táctiles de al menos 44 CSS px según el patrón. La navegación y la búsqueda deben poder usarse sin hover y en los anchos de la [matriz visual](visual-regression-matrix.md).

## Rendimiento

Renderiza el contenido principal en el servidor. Usa JavaScript para mejorar interacciones como el autocompletado, conservando el acceso al catálogo y la búsqueda mediante formularios y enlaces.

## Guardado y publicación de traducciones

El formulario de traducción conserva la versión de origen que se muestra. Guardar borrador es la acción implícita segura; guardar y publicar envía los campos visibles en una única operación atómica. Si la receta de origen cambia, se muestra un conflicto y se mantiene el texto para compararlo con la versión actual sin aplicar el formulario antiguo. Un fallo conserva el borrador anterior y los datos introducidos; una pestaña antigua con la acción de publicación que solo enviaba el token recibe un aviso sin publicar. Una traducción publicada no se puede modificar en la misma versión. Las rutas y cuerpos JSON no cambian.

El alta y la edición de una receta también sitúan Guardar borrador o Guardar nueva versión como primera acción de envío: pulsar Intro en un campo no publica. La publicación requiere activar de forma explícita el botón correspondiente; se conserva el flujo con teclado, sin JavaScript y con feedback de envío.
