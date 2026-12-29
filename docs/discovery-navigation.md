# Descubrimiento y continuidad de navegación

## Objetivo

La navegación debe mantener una arquitectura mental estable entre descubrimiento, búsqueda, receta y espacio personal, tanto en escritorio como en móvil.

## Contrato de navegación

- Inicio es la entrada al descubrimiento de recetas.
- Explorar representa el catálogo y la búsqueda.
- Buscar aparece donde ayuda a iniciar o continuar una tarea y no sustituye la navegación primaria.
- Favoritos, Colecciones y Perfil pertenecen al espacio personal autenticado; las personas anónimas reciben una entrada útil a acceso en lugar de enlaces muertos.
- Más contiene acciones secundarias, editoriales y administrativas.
- En móvil, la navegación persistente es Inicio | Explorar | Favoritos | Crear | Perfil. Crear permite iniciar una receta propia y lleva al acceso si la persona no ha iniciado sesión.
- Una receta pertenece al contexto de Explorar en la navegación móvil; no marca Inicio simultáneamente.

## Continuidad de contexto

Los enlaces a una receta desde Home, resultados de búsqueda y recetas relacionadas incluyen un parámetro `from` con la URL interna desde la que se abrió la receta.

La ficha de receta:

- conserva ese contexto en el CTA de vuelta;
- distingue el retorno desde resultados de búsqueda del retorno al descubrimiento;
- acepta únicamente rutas internas con prefijo `/es` o `/gl`;
- muestra breadcrumbs Inicio → Explorar → receta como orientación adicional.

Las acciones de favorito ya utilizan la URL actual como retorno, por lo que no se crea un segundo mecanismo paralelo.

## Descubrimiento y ranking

La portada combina últimas recetas, mejor valoradas y propuestas variadas con la búsqueda explícita. Consulta la [política de ranking](ranking.md) y el [contrato de analítica](product-analytics.md) para ver cómo se ordenan y miden estas superficies.

## Búsqueda

Los puntos de entrada de búsqueda mantienen autocomplete y estados de vacío/error. Cuando existe una consulta, la página ofrece una acción de Nueva búsqueda para reiniciar el recorrido sin depender del botón atrás del navegador.

## Verificación

La cobertura funcional verifica que las rutas de descubrimiento conservan el origen al abrir una receta y que la arquitectura móvil diferencia Inicio de Explorar en una receta. El CI debe validar además Twig, análisis estático, pruebas funcionales y E2E existentes.
